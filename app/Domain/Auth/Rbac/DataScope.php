<?php

namespace App\Domain\Auth\Rbac;

use App\Models\SysOrg;
use App\Models\SysRole;
use App\Models\SysTenant;
use App\Models\SysUser;
use Illuminate\Database\Query\Builder;

/**
 * Row-level data scope (design 02 §1.1 step 4): all, self, owner_or_org,
 * org_tree (alias own_dept), dynamic with role.dynamic_rules. Multi-role OR
 * union; readonly/operator/base-platform-admin excluded from write clauses;
 * identifiers whitelisted via COLUMN_PATTERN and values always bound.
 *
 * @phpstan-type ScopeClause array{type: string, owner_fields?: list<string>, org_field?: string, owner_field?: string, allow_self_assign?: bool}
 */
class DataScope
{
    public const DEFAULT_OWNER_FIELDS = ['created_by', 'owner_id', 'user_id', 'pm_id', 'assignee_id'];

    public const DEFAULT_ORG_FIELD = 'org_id';

    private const COLUMN_PATTERN = '/^[a-z][a-z0-9_]{1,62}$/';

    /**
     * @param  array<mixed>  $fields  Whitelisted columns available on the query/table.
     */
    public function apply(Builder $query, SysUser $user, string $entity, array $fields = [], string $action = 'read'): Builder
    {
        if (! $this->isUserScopeable($user, $action)) {
            return $query->whereRaw('1 = 0');
        }

        $fields = $this->normalizeFields($fields);

        $query->where('tenant_id', $user->tenant_id);

        $orgPrefix = $this->userOrgPrefix($user);
        $clauses = array_values(array_filter(
            $this->clauses($user, $entity, $action, $fields),
            fn (array $clause): bool => $this->clauseHasCondition($clause, $orgPrefix),
        ));

        if ($clauses === []) {
            return $query->whereRaw('1 = 0');
        }

        $userId = (int) $user->id;
        $tenantId = (int) $user->tenant_id;

        $query->where(function (Builder $group) use ($clauses, $fields, $userId, $tenantId, $orgPrefix): void {
            foreach ($clauses as $clause) {
                $group->orWhere(function (Builder $q) use ($clause, $fields, $userId, $tenantId, $orgPrefix): void {
                    $this->applyClause($q, $clause, $fields, $userId, $tenantId, $orgPrefix);
                });
            }
        });

        return $query;
    }

    /**
     * Evaluate the same rules against an in-memory record.
     *
     * @param  array<mixed>|object  $record
     */
    public function matchesRecord(SysUser $user, string $entity, object|array $record, string $action = 'read'): bool
    {
        if (! $this->isUserScopeable($user, $action)) {
            return false;
        }

        $tenantValue = ScopeRecord::value($record, 'tenant_id');
        if ($tenantValue !== null && ScopeRecord::numericId($tenantValue) !== (int) $user->tenant_id) {
            return false;
        }

        $fields = ScopeRecord::fields($record);
        $clauses = $this->clauses($user, $entity, $action, $fields);

        if ($clauses === []) {
            return false;
        }

        $orgPrefix = $this->userOrgPrefix($user);
        $userId = (int) $user->id;
        $tenantId = (int) $user->tenant_id;

        foreach ($clauses as $clause) {
            if ($this->clauseMatchesRecord($clause, $record, $fields, $userId, $tenantId, $orgPrefix)) {
                return true;
            }
        }

        return false;
    }

    private function isUserScopeable(SysUser $user, string $action): bool
    {
        if ($user->status !== 'active') {
            return false;
        }

        if ($user->locked_until !== null && $user->locked_until->isFuture()) {
            return false;
        }

        $tenant = SysTenant::query()->find($user->tenant_id);

        if (! $tenant instanceof SysTenant) {
            return false;
        }

        if (! in_array($tenant->status, ['active', 'frozen'], true)) {
            return false;
        }

        return PermissionName::isReadVerb($action) || $tenant->status === 'active';
    }

    /**
     * @param  list<string>  $fields
     * @return list<ScopeClause>
     */
    private function clauses(SysUser $user, string $entity, string $action, array $fields): array
    {
        $clauses = [];
        $write = ! PermissionName::isReadVerb($action);

        foreach (RolePermissionMatcher::enabledRoles($user) as $role) {
            if (! $this->roleContributes($role, $write)) {
                continue;
            }

            $base = RolePermissionMatcher::baseCode($role);
            $scope = $role->data_scope;
            $type = $scope['type'] ?? null;
            $type = is_string($type) ? $type : null;

            if ($type === 'own_dept') {
                $type = 'org_tree';
            }

            $ownerField = $this->configuredField($scope['owner_field'] ?? null);
            $orgField = $this->configuredField($scope['org_field'] ?? null) ?? self::DEFAULT_ORG_FIELD;
            $roleClauses = [];
            $isOperator = $base === null && $role->archetype === 'operator';

            if ($isOperator) {
                $owners = $this->resolveOwnerFields($ownerField, $fields);
                if ($owners !== []) {
                    $roleClauses[] = ['type' => 'self', 'owner_fields' => $owners];
                }
            } elseif ($type === 'all') {
                $roleClauses[] = ['type' => 'all'];
            } elseif ($type === 'self') {
                $owners = $this->resolveOwnerFields($ownerField, $fields);
                if ($owners !== []) {
                    $roleClauses[] = ['type' => 'self', 'owner_fields' => $owners];
                }
            } elseif ($type === 'owner_or_org') {
                $owners = $this->resolveOwnerFields($ownerField, $fields);
                $org = in_array($orgField, $fields, true) ? $orgField : '';
                if ($owners !== [] || $org !== '') {
                    $roleClauses[] = ['type' => 'owner_or_org', 'owner_fields' => $owners, 'org_field' => $org];
                }
            } elseif ($type === 'org_tree') {
                if (in_array($orgField, $fields, true)) {
                    $roleClauses[] = ['type' => 'org_tree', 'org_field' => $orgField];
                }
            }

            foreach ($this->dynamicClauses($role, $entity, $action, $fields) as $dynamicClause) {
                $roleClauses[] = $dynamicClause;
            }

            foreach ($roleClauses as $clause) {
                $clauses[] = $clause;
            }
        }

        return $clauses;
    }

    private function roleContributes(SysRole $role, bool $write): bool
    {
        $base = RolePermissionMatcher::baseCode($role);

        if ($base === RolePermissionMatcher::BASE_PLATFORM_ADMIN) {
            return false;
        }

        if (! $write) {
            return true;
        }

        if ($base !== null) {
            return true;
        }

        if ((bool) $role->is_readonly || in_array($role->archetype, ['observer', 'operator'], true)) {
            return false;
        }

        return true;
    }

    /**
     * @param  list<string>  $fields
     * @return list<ScopeClause>
     */
    private function dynamicClauses(SysRole $role, string $entity, string $action, array $fields): array
    {
        $rules = $role->dynamic_rules;

        if (! is_array($rules)) {
            return [];
        }

        $clauses = [];
        $verb = strtolower(trim($action));

        foreach ($rules as $rule) {
            if (! is_array($rule)) {
                continue;
            }

            $ruleEntity = $rule['entity'] ?? null;
            if (! is_string($ruleEntity) || ($ruleEntity !== '*' && $ruleEntity !== $entity)) {
                continue;
            }

            $actions = $rule['actions'] ?? null;
            if (is_string($actions)) {
                $actions = [$actions];
            }
            if (! is_array($actions)) {
                continue;
            }

            $matched = false;
            foreach ($actions as $allowedAction) {
                if (is_string($allowedAction) && ($allowedAction === '*' || strtolower(trim($allowedAction)) === $verb)) {
                    $matched = true;
                    break;
                }
            }
            if (! $matched) {
                continue;
            }

            $ownerField = $this->configuredField($rule['owner_field'] ?? null);
            if ($ownerField === null || ! in_array($ownerField, $fields, true)) {
                continue;
            }

            $clauses[] = [
                'type' => 'dynamic',
                'owner_field' => $ownerField,
                'allow_self_assign' => (bool) ($rule['allow_self_assign'] ?? false),
            ];
        }

        return $clauses;
    }

    /**
     * @param  ScopeClause  $clause
     */
    private function clauseHasCondition(array $clause, ?string $orgPrefix): bool
    {
        return match ($clause['type']) {
            'all' => true,
            'self' => ($clause['owner_fields'] ?? []) !== [],
            'owner_or_org' => ($clause['owner_fields'] ?? []) !== [] || (($clause['org_field'] ?? '') !== '' && $orgPrefix !== null),
            'org_tree' => ($clause['org_field'] ?? '') !== '' && $orgPrefix !== null,
            'dynamic' => ($clause['owner_field'] ?? '') !== '',
            default => false,
        };
    }

    /**
     * @param  ScopeClause  $clause
     * @param  list<string>  $fields
     */
    private function applyClause(Builder $q, array $clause, array $fields, int $userId, int $tenantId, ?string $orgPrefix): void
    {
        $type = $clause['type'];

        if ($type === 'all') {
            $q->whereRaw('1 = 1');

            return;
        }

        if ($type === 'self' || $type === 'owner_or_org') {
            foreach ($clause['owner_fields'] ?? [] as $ownerField) {
                $q->orWhere($ownerField, $userId);
            }

            $orgField = $clause['org_field'] ?? '';
            if ($type === 'owner_or_org' && $orgField !== '' && $orgPrefix !== null) {
                $this->applyOrgSubtree($q, $orgField, $tenantId, $orgPrefix, true);
            }

            return;
        }

        if ($type === 'org_tree') {
            $orgField = $clause['org_field'] ?? '';
            if ($orgField !== '' && $orgPrefix !== null) {
                $this->applyOrgSubtree($q, $orgField, $tenantId, $orgPrefix, false);
            }

            return;
        }

        if ($type === 'dynamic') {
            $ownerField = $clause['owner_field'] ?? '';
            if ($ownerField === '') {
                return;
            }
            $q->orWhere($ownerField, $userId);
            if ($clause['allow_self_assign'] ?? false) {
                $q->orWhereNull($ownerField);
            }
        }
    }

    private function applyOrgSubtree(Builder $q, string $orgField, int $tenantId, string $prefix, bool $or): void
    {
        $pattern = ScopeRecord::likePrefix($prefix);
        $callback = function (Builder $sub) use ($tenantId, $pattern): void {
            $sub->select('id')
                ->from('core.sys_org')
                ->where('tenant_id', $tenantId)
                ->where('path', 'like', $pattern);
        };

        if ($or) {
            $q->orWhereIn($orgField, $callback);
        } else {
            $q->whereIn($orgField, $callback);
        }
    }

    /**
     * @param  ScopeClause  $clause
     * @param  list<string>  $fields
     * @param  array<mixed>|object  $record
     */
    private function clauseMatchesRecord(array $clause, object|array $record, array $fields, int $userId, int $tenantId, ?string $orgPrefix): bool
    {
        $type = $clause['type'];

        if ($type === 'all') {
            return true;
        }

        if ($type === 'self' || $type === 'owner_or_org') {
            foreach ($clause['owner_fields'] ?? [] as $field) {
                if (in_array($field, $fields, true) && ScopeRecord::matchesUserId(ScopeRecord::value($record, $field), $userId)) {
                    return true;
                }
            }

            if ($type === 'self') {
                return false;
            }

            $orgField = $clause['org_field'] ?? '';

            return $orgField !== '' && $this->recordOrgMatches($record, $orgField, $tenantId, $orgPrefix);
        }

        if ($type === 'org_tree') {
            $orgField = $clause['org_field'] ?? '';

            return $orgField !== '' && $this->recordOrgMatches($record, $orgField, $tenantId, $orgPrefix);
        }

        if ($type === 'dynamic') {
            $ownerField = $clause['owner_field'] ?? '';
            if ($ownerField === '' || ! in_array($ownerField, $fields, true)) {
                return false;
            }

            $value = ScopeRecord::value($record, $ownerField);
            if (ScopeRecord::matchesUserId($value, $userId)) {
                return true;
            }

            return ($clause['allow_self_assign'] ?? false) && ($value === null || $value === '');
        }

        return false;
    }

    /**
     * @param  array<mixed>|object  $record
     */
    private function recordOrgMatches(object|array $record, string $orgField, int $tenantId, ?string $orgPrefix): bool
    {
        if ($orgPrefix === null) {
            return false;
        }

        $orgId = ScopeRecord::numericId(ScopeRecord::value($record, $orgField));
        if ($orgId === null) {
            return false;
        }

        return SysOrg::query()
            ->where('tenant_id', $tenantId)
            ->where('id', $orgId)
            ->where('path', 'like', ScopeRecord::likePrefix($orgPrefix))
            ->exists();
    }

    /**
     * @param  list<string>  $fields
     * @return list<string>
     */
    private function resolveOwnerFields(?string $configured, array $fields): array
    {
        $candidates = $configured !== null ? [$configured] : self::DEFAULT_OWNER_FIELDS;

        return array_values(array_filter($candidates, fn (string $field): bool => in_array($field, $fields, true)));
    }

    private function configuredField(mixed $value): ?string
    {
        if (! is_string($value) || preg_match(self::COLUMN_PATTERN, $value) !== 1) {
            return null;
        }

        return $value;
    }

    /**
     * @param  array<mixed>  $fields
     * @return list<string>
     */
    private function normalizeFields(array $fields): array
    {
        $normalized = [];

        foreach ($fields as $field) {
            if (is_string($field) && preg_match(self::COLUMN_PATTERN, $field) === 1) {
                $normalized[] = $field;
            }
        }

        return array_values(array_unique($normalized));
    }

    private function userOrgPrefix(SysUser $user): ?string
    {
        if ($user->org_id === null) {
            return null;
        }

        $org = SysOrg::query()
            ->where('tenant_id', $user->tenant_id)
            ->where('id', $user->org_id)
            ->first();

        if (! $org instanceof SysOrg) {
            return null;
        }

        $trimmed = trim((string) $org->path, '/');

        return $trimmed === '' ? '/' : '/'.$trimmed.'/';
    }
}
