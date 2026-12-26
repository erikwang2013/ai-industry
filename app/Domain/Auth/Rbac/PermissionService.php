<?php

namespace App\Domain\Auth\Rbac;

use App\Domain\Audit\OperationLogger;
use App\Models\SysRole;
use App\Models\SysTenant;
use App\Models\SysUser;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Str;

/**
 * RBAC permission decisions in design 02 §1.1 order:
 *   1. user status / lock and tenant status (active, frozen, terminated);
 *   2. enabled role permissions (archetype defaults + explicit jsonb grants,
 *      multi-role union, most permissive);
 *   3. entry limits (readonly roles cannot write, operator roles cannot use
 *      generic entity write/admin/dashboard entries, base role boundaries);
 *   4. record-level data scope when a record is given (DataScope);
 *   5. field masking is applied separately by FieldMasker.
 *
 * authorize() logs a B12 denied record (action=access) before throwing
 * RbacAccessDeniedException (errorCode=FORBIDDEN, httpStatus=403).
 */
class PermissionService
{
    public function __construct(
        private readonly OperationLogger $logger,
        private readonly DataScope $dataScope,
        private readonly RolePermissionMatcher $matcher,
    ) {}

    /**
     * @param  array<mixed>|object|null  $record
     * @param  array<mixed>|null  $context
     */
    public function can(SysUser $user, string $action, string $resource, object|array|null $record = null, ?array $context = []): bool
    {
        return $this->explain($user, $action, $resource, $record, $context)['allowed'];
    }

    /**
     * @param  array<mixed>|object|null  $record
     * @param  array<mixed>|null  $context
     * @return array{allowed: bool, reason: string, matched_role: string|null}
     */
    public function explain(SysUser $user, string $action, string $resource, object|array|null $record = null, ?array $context = []): array
    {
        $context ??= [];
        $permission = PermissionName::fromAction($action, $resource, $context);

        if ($user->status !== 'active') {
            return $this->denied('user_disabled');
        }

        if ($user->locked_until !== null && $user->locked_until->isFuture()) {
            return $this->denied('account_locked');
        }

        $tenant = SysTenant::query()->find($user->tenant_id);

        if (! $tenant instanceof SysTenant) {
            return $this->denied('tenant_missing');
        }

        if ($tenant->status === 'terminated') {
            return $this->denied('tenant_terminated');
        }

        $roles = RolePermissionMatcher::enabledRoles($user);

        if ($roles === []) {
            return $this->denied('no_enabled_role');
        }

        if ($tenant->status !== 'active') {
            $blocked = $this->tenantBlocks($tenant, $permission, $roles);
            if ($blocked !== null) {
                return $this->denied($blocked);
            }
        }

        $reasons = [];

        foreach ($roles as $role) {
            $outcome = $this->matcher->evaluate($role, $permission);

            if ($outcome !== RolePermissionMatcher::OUTCOME_GRANTED) {
                $reasons[] = $outcome;

                continue;
            }

            if ($record !== null) {
                $entity = $permission->entityForScope($resource, $context);
                if ($entity !== null && ! $this->dataScope->matchesRecord($user, $entity, $record, $permission->verb)) {
                    $reasons[] = 'record_out_of_scope';

                    continue;
                }
            }

            return [
                'allowed' => true,
                'reason' => 'allowed',
                'matched_role' => $role->role_code,
            ];
        }

        return $this->denied($this->deniedReason($reasons));
    }

    /**
     * @param  array<mixed>|object|null  $record
     * @param  array<mixed>|null  $context
     */
    public function authorize(SysUser $user, string $action, string $resource, object|array|null $record = null, ?array $context = []): void
    {
        $context ??= [];
        $decision = $this->explain($user, $action, $resource, $record, $context);

        if ($decision['allowed']) {
            return;
        }

        $permission = PermissionName::fromAction($action, $resource, $context);
        $this->logDenied($user, $permission, $resource, $record, $context, $decision['reason']);

        throw new RbacAccessDeniedException(reason: $decision['reason']);
    }

    /**
     * @param  list<SysRole>  $roles
     */
    private function tenantBlocks(SysTenant $tenant, PermissionName $permission, array $roles): ?string
    {
        if ($tenant->status === 'frozen') {
            if (! $permission->isWrite()) {
                return null;
            }

            if ($this->isFrozenPlatformAction($permission) && $this->hasPlatformAdmin($roles)) {
                return null;
            }

            return 'tenant_frozen';
        }

        if ($tenant->status === 'provisioning'
            && str_starts_with($permission->name, 'admin:tenant:')
            && $this->hasPlatformAdmin($roles)) {
            return null;
        }

        return 'tenant_inactive';
    }

    private function isFrozenPlatformAction(PermissionName $permission): bool
    {
        if ($permission->kind !== 'admin') {
            return false;
        }

        if (in_array($permission->target, ['tenant', 'archive'], true)) {
            return true;
        }

        return $permission->target === 'pack'
            && in_array($permission->verb, ['switch', 'install', 'upgrade', 'rollback'], true);
    }

    /**
     * @param  list<SysRole>  $roles
     */
    private function hasPlatformAdmin(array $roles): bool
    {
        foreach ($roles as $role) {
            if ($role->role_code === RolePermissionMatcher::BASE_PLATFORM_ADMIN) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $reasons
     */
    private function deniedReason(array $reasons): string
    {
        $priority = [
            ['record_out_of_scope', 'record_out_of_scope'],
            [RolePermissionMatcher::OUTCOME_READONLY, 'readonly_role'],
            [RolePermissionMatcher::OUTCOME_OPERATOR, 'operator_entry_restricted'],
            [RolePermissionMatcher::OUTCOME_BASE_RESTRICTED, 'base_role_restricted'],
        ];

        foreach ($priority as [$needle, $reason]) {
            if (in_array($needle, $reasons, true)) {
                return $reason;
            }
        }

        return 'permission_missing';
    }

    /**
     * @return array{allowed: bool, reason: string, matched_role: null}
     */
    private function denied(string $reason): array
    {
        return ['allowed' => false, 'reason' => $reason, 'matched_role' => null];
    }

    /**
     * @param  array<mixed>|object|null  $record
     * @param  array<mixed>  $context
     */
    private function logDenied(SysUser $user, PermissionName $permission, string $resource, object|array|null $record, array $context, string $reason): void
    {
        $recordId = $this->recordId($record);
        $route = $context['route'] ?? null;
        if (! is_string($route) || trim($route) === '') {
            $route = $this->currentRoute();
        }
        $objectType = trim($resource) !== '' ? trim($resource) : $permission->name;

        $after = [
            'permission' => $permission->name,
            'resource' => $resource,
            'record_id' => $recordId,
        ];

        if (is_string($route) && $route !== '') {
            $after['route'] = $route;
        }

        $overrides = [
            'tenant_id' => (int) $user->tenant_id,
            'actor_type' => 'human',
            'actor_id' => (int) $user->id,
        ];

        $this->logger->denied(
            action: 'access',
            objectType: Str::limit($objectType, 64, ''),
            reason: Str::limit($reason, 255, ''),
            objectId: $recordId,
            after: $after,
            overrides: $overrides,
        );
    }

    private function currentRoute(): ?string
    {
        if (! app()->bound('request')) {
            return null;
        }

        $request = app('request');
        $route = $request->route();
        if (! $route instanceof RoutingRoute) {
            return null;
        }

        return strtoupper($request->method()).' /'.ltrim($route->uri(), '/');
    }

    /**
     * @param  array<mixed>|object|null  $record
     */
    private function recordId(object|array|null $record): ?string
    {
        if ($record === null) {
            return null;
        }

        $id = null;

        if (is_array($record)) {
            $id = $record['id'] ?? $record['uuid'] ?? null;
        } elseif ($record instanceof Model) {
            $id = $record->getKey();
        } else {
            $value = property_exists($record, 'id') ? $record->id : null;
            $id = is_int($value) || is_string($value) ? $value : null;
        }

        if (is_int($id) || is_string($id)) {
            return Str::limit((string) $id, 64, '');
        }

        return null;
    }
}
