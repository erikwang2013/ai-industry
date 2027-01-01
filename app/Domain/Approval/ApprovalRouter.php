<?php

namespace App\Domain\Approval;

use App\Domain\Config\ConfigService;
use App\Models\SysRole;
use App\Models\SysTenant;
use App\Models\SysUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Resolves B14 approval.route.* config into a matched route and approver
 * (design 02 §2.1).
 *
 * Route matching walks `routes` in order and picks the first match: a route
 * with `default: true` always matches when reached; otherwise every `when`
 * field must be present in the context and match. Conditions are top-level
 * keys only (nested paths are not supported). An array condition means
 * "in list"; scalar comparison is type-safe: booleans only match booleans,
 * numbers (int/float) match numeric equality without bool coercion, strings
 * match strictly. Missing context fields never match.
 *
 * Config lookup uses ConfigService (tenant scope wins over pack scope for the
 * tenant's current pack; pass $packId to override the pack lookup).
 *
 * Approver references support `role:<role_code>` and `user:<id>` (other
 * ConfigValidator-allowed kinds such as group/dept/position are skipped as
 * unresolvable until adapters exist). Only active, unlocked users of the same
 * tenant with an enabled role qualify; the submitter is always excluded.
 * The first resolvable reference in `approvers` wins (role candidates ordered
 * by user id ascending); if none resolves, the route/top-level fallback is
 * tried. If no approver remains and the submitter was the only qualifying
 * candidate, SELF_APPROVAL_FORBIDDEN is thrown, otherwise APPROVER_UNAVAILABLE.
 *
 * @phpstan-type TimeoutConfig array{remind_after_minutes: int|float|null, escalate_after_minutes: int|float|null, escalate_to: string|null}
 * @phpstan-type RouteEntry array{when: array<string, mixed>|null, default: bool, approvers: list<string>, fallback: string|null}
 * @phpstan-type RouteConfig array{routes: list<RouteEntry>, fallback: string|null, timeout: TimeoutConfig, allow_transfer: bool, allow_withdraw: bool}
 * @phpstan-type ResolvedRoute array{business_type: string, route_index: int, approvers: list<string>, fallback: string|null, timeout: TimeoutConfig, allow_transfer: bool, allow_withdraw: bool}
 */
class ApprovalRouter
{
    private const BUSINESS_TYPE_PATTERN = '/^[a-z][a-z0-9_]{0,63}$/';

    private const USER_REF_PATTERN = '/^user:([1-9][0-9]*)$/';

    private const ROLE_REF_PATTERN = '/^role:(.+)$/';

    public function __construct(private readonly ConfigService $configs) {}

    /**
     * @throws ApprovalException
     */
    public function assertBusinessType(string $businessType): void
    {
        if (preg_match(self::BUSINESS_TYPE_PATTERN, $businessType) !== 1) {
            throw ApprovalException::validation('Invalid business_type.', ['business_type' => 'invalid']);
        }
    }

    /**
     * Normalized route config with defaults applied (allow_transfer /
     * allow_withdraw default to true when omitted). Lookup uses the given pack
     * id, or the tenant's current_pack_id when null; tenant scope wins.
     *
     * @return RouteConfig
     *
     * @throws ApprovalException
     */
    public function routeConfig(int $tenantId, string $businessType, ?string $packId = null): array
    {
        $this->assertBusinessType($businessType);
        $packId ??= $this->tenantPackId($tenantId);
        $raw = $this->configs->get($tenantId, 'approval.route.'.$businessType, $packId);

        if (! is_array($raw) || ! is_array($raw['routes'] ?? null) || $raw['routes'] === []) {
            // Tenant params seed approval.route.default; entities without a
            // dedicated route fall back to it.
            $raw = $this->configs->get($tenantId, 'approval.route.default', $packId);
        }

        if (! is_array($raw) || ! is_array($raw['routes'] ?? null) || $raw['routes'] === []) {
            throw ApprovalException::routeNotFound($businessType, 'config_missing');
        }

        $routes = [];

        foreach ($raw['routes'] as $route) {
            if (! is_array($route) || ! is_array($route['approvers'] ?? null) || $route['approvers'] === []) {
                throw ApprovalException::routeNotFound($businessType, 'invalid_route');
            }

            $approvers = [];

            foreach ($route['approvers'] as $ref) {
                if (! is_string($ref) || $ref === '') {
                    throw ApprovalException::routeNotFound($businessType, 'invalid_route');
                }

                $approvers[] = $ref;
            }

            $fallback = $route['fallback'] ?? null;

            $routes[] = [
                'when' => is_array($route['when'] ?? null) ? $route['when'] : null,
                'default' => ($route['default'] ?? false) === true,
                'approvers' => $approvers,
                'fallback' => is_string($fallback) && $fallback !== '' ? $fallback : null,
            ];
        }

        $fallback = $raw['fallback'] ?? null;

        if (! is_string($fallback) || $fallback === '') {
            $fallbackId = $raw['fallback_approver_id'] ?? null;
            $fallback = is_int($fallbackId) && $fallbackId > 0
                ? 'user:'.$fallbackId
                : (is_string($fallbackId) && $fallbackId !== '' ? $fallbackId : null);
        }

        return [
            'routes' => $routes,
            'fallback' => $fallback,
            'timeout' => $this->normalizeTimeout($raw['timeout'] ?? null),
            'allow_transfer' => is_bool($raw['allow_transfer'] ?? null) ? $raw['allow_transfer'] : true,
            'allow_withdraw' => is_bool($raw['allow_withdraw'] ?? null) ? $raw['allow_withdraw'] : true,
        ];
    }

    /**
     * Match the first route in config order. Throws APPROVAL_ROUTE_NOT_FOUND
     * when config is missing or no route matches.
     *
     * @param  array<string, mixed>  $context
     * @return ResolvedRoute
     *
     * @throws ApprovalException
     */
    public function resolve(int $tenantId, string $businessType, array $context = [], ?string $packId = null): array
    {
        $config = $this->routeConfig($tenantId, $businessType, $packId);

        foreach ($config['routes'] as $index => $route) {
            if (! $this->matches($route, $context)) {
                continue;
            }

            return [
                'business_type' => $businessType,
                'route_index' => $index,
                'approvers' => $route['approvers'],
                'fallback' => $route['fallback'] ?? $config['fallback'],
                'timeout' => $config['timeout'],
                'allow_transfer' => $config['allow_transfer'],
                'allow_withdraw' => $config['allow_withdraw'],
            ];
        }

        throw ApprovalException::routeNotFound($businessType, 'no_matching_route');
    }

    /**
     * Resolve the approver for a submitter: first available candidate in
     * route approver order, then fallback, always excluding the submitter.
     *
     * @param  array<string, mixed>  $route  resolved route (approvers + fallback)
     * @return array{approver_id: int, approver_ref: string, source: 'route'|'fallback'}
     *
     * @throws ApprovalException
     */
    public function resolveApprover(SysUser $submitter, array $route): array
    {
        $tenantId = (int) $submitter->tenant_id;
        $submitterId = (int) $submitter->id;
        $approvers = is_array($route['approvers'] ?? null) ? $route['approvers'] : [];
        $sawSelfOnly = false;

        foreach ($approvers as $ref) {
            if (! is_string($ref)) {
                continue;
            }

            [$user, $sawSelf] = $this->tryReference($tenantId, $ref, $submitterId);
            $sawSelfOnly = $sawSelfOnly || $sawSelf;

            if ($user !== null) {
                return ['approver_id' => (int) $user->id, 'approver_ref' => $ref, 'source' => 'route'];
            }
        }

        $fallback = $route['fallback'] ?? null;

        if (is_string($fallback) && $fallback !== '') {
            [$user, $sawSelf] = $this->tryReference($tenantId, $fallback, $submitterId);
            $sawSelfOnly = $sawSelfOnly || $sawSelf;

            if ($user !== null) {
                return ['approver_id' => (int) $user->id, 'approver_ref' => $fallback, 'source' => 'fallback'];
            }
        }

        if ($sawSelfOnly) {
            throw ApprovalException::selfApprovalForbidden();
        }

        throw ApprovalException::approverUnavailable(is_string($approvers[0] ?? null) ? $approvers[0] : '');
    }

    /**
     * Resolve a single approver reference to an active, unlocked tenant user,
     * optionally excluding one user id (e.g. submitter on escalation).
     */
    public function resolveReference(int $tenantId, string $ref, ?int $excludeUserId = null): ?SysUser
    {
        [$user] = $this->tryReference($tenantId, $ref, $excludeUserId ?? 0);

        return $user;
    }

    /**
     * Validate a transfer target: active, unlocked user of the same tenant,
     * not the acting approver and not the submitter.
     *
     * @throws ApprovalException
     */
    public function resolveTransferTarget(int $tenantId, int $targetUserId, int $actorId, int $submitterId): SysUser
    {
        if ($targetUserId <= 0) {
            throw ApprovalException::validation('Invalid transfer_to_user_id.', ['transfer_to_user_id' => 'invalid']);
        }

        if ($targetUserId === $actorId) {
            throw ApprovalException::validation('Cannot transfer to yourself.', ['transfer_to_user_id' => 'self']);
        }

        if ($targetUserId === $submitterId) {
            throw ApprovalException::validation('Cannot transfer to the submitter.', ['transfer_to_user_id' => 'submitter']);
        }

        $target = SysUser::query()->whereKey($targetUserId)->where('tenant_id', $tenantId)->first();

        if (! $target instanceof SysUser) {
            throw ApprovalException::validation('Transfer target was not found.', ['transfer_to_user_id' => 'not_found']);
        }

        if ($target->status !== 'active' || ($target->locked_until !== null && $target->locked_until->isFuture())) {
            throw ApprovalException::validation('Transfer target is not active.', ['transfer_to_user_id' => 'inactive']);
        }

        return $target;
    }

    private function tenantPackId(int $tenantId): ?string
    {
        $packId = SysTenant::query()->whereKey($tenantId)->value('current_pack_id');

        return is_string($packId) && $packId !== '' ? $packId : null;
    }

    /**
     * @param  RouteEntry  $route
     * @param  array<string, mixed>  $context
     */
    private function matches(array $route, array $context): bool
    {
        if ($route['default']) {
            return true;
        }

        if ($route['when'] === null) {
            return false;
        }

        foreach ($route['when'] as $field => $condition) {
            if (! array_key_exists($field, $context)) {
                return false;
            }

            $actual = $context[$field];

            if (is_array($condition)) {
                $matched = false;

                foreach ($condition as $expected) {
                    if ($this->scalarMatches($actual, $expected)) {
                        $matched = true;
                        break;
                    }
                }

                if (! $matched) {
                    return false;
                }
            } elseif (! $this->scalarMatches($actual, $condition)) {
                return false;
            }
        }

        return true;
    }

    private function scalarMatches(mixed $actual, mixed $expected): bool
    {
        if (is_bool($expected)) {
            return is_bool($actual) && $actual === $expected;
        }

        if (is_int($expected) || is_float($expected)) {
            return (is_int($actual) || is_float($actual)) && (float) $actual === (float) $expected;
        }

        if (is_string($expected)) {
            return is_string($actual) && $actual === $expected;
        }

        return false;
    }

    /**
     * @return array{0: ?SysUser, 1: bool} resolved user, and whether the submitter was the only candidate
     */
    private function tryReference(int $tenantId, string $ref, int $excludeUserId): array
    {
        if (preg_match(self::USER_REF_PATTERN, $ref, $matches) === 1) {
            return $this->userCandidate($tenantId, (int) $matches[1], $excludeUserId);
        }

        if (preg_match(self::ROLE_REF_PATTERN, $ref, $matches) === 1) {
            return $this->roleCandidate($tenantId, $matches[1], $excludeUserId);
        }

        return [null, false];
    }

    /**
     * @return array{0: ?SysUser, 1: bool}
     */
    private function userCandidate(int $tenantId, int $userId, int $excludeUserId): array
    {
        if ($userId === $excludeUserId) {
            $exists = $this->activeUsers($tenantId)->whereKey($userId)->exists();

            return [null, $exists];
        }

        $user = $this->activeUsers($tenantId)->whereKey($userId)->first();

        return [$user, false];
    }

    /**
     * @return array{0: ?SysUser, 1: bool}
     */
    private function roleCandidate(int $tenantId, string $roleCode, int $excludeUserId): array
    {
        $role = SysRole::query()
            ->where('tenant_id', $tenantId)
            ->where('role_code', $roleCode)
            ->where('enabled', true)
            ->first();

        if (! $role instanceof SysRole) {
            return [null, false];
        }

        $query = $this->activeUsers($tenantId)
            ->whereExists(function (QueryBuilder $builder) use ($role, $tenantId): void {
                $builder->select(DB::raw(1))
                    ->from('sys_user_role')
                    ->whereColumn('sys_user_role.user_id', 'sys_user.id')
                    ->where('sys_user_role.role_id', $role->id)
                    ->where('sys_user_role.tenant_id', $tenantId);
            });

        $sawSelf = $excludeUserId > 0 && (clone $query)->where('sys_user.id', $excludeUserId)->exists();
        $user = $excludeUserId > 0
            ? (clone $query)->where('sys_user.id', '!=', $excludeUserId)->orderBy('sys_user.id')->first()
            : $query->orderBy('sys_user.id')->first();

        return [$user, $sawSelf];
    }

    /**
     * @return Builder<SysUser>
     */
    private function activeUsers(int $tenantId): Builder
    {
        return SysUser::query()
            ->where('sys_user.tenant_id', $tenantId)
            ->where('sys_user.status', 'active')
            ->where(function (Builder $builder): void {
                $builder->whereNull('sys_user.locked_until')
                    ->orWhere('sys_user.locked_until', '<=', now());
            });
    }

    /**
     * @return TimeoutConfig
     */
    private function normalizeTimeout(mixed $timeout): array
    {
        $raw = is_array($timeout) ? $timeout : [];
        $remind = $raw['remind_after_minutes'] ?? null;
        $escalate = $raw['escalate_after_minutes'] ?? null;
        $escalateTo = $raw['escalate_to'] ?? null;

        return [
            'remind_after_minutes' => is_int($remind) || is_float($remind) ? $remind : null,
            'escalate_after_minutes' => is_int($escalate) || is_float($escalate) ? $escalate : null,
            'escalate_to' => is_string($escalateTo) && $escalateTo !== '' ? $escalateTo : null,
        ];
    }
}
