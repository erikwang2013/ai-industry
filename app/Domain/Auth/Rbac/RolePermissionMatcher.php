<?php

namespace App\Domain\Auth\Rbac;

use App\Models\SysRole;
use App\Models\SysUser;

/**
 * Matches a single role against a permission name.
 *
 * Archetype defaults follow design 02 §1.2 and can be refined or overridden
 * through role.permissions:
 *   - permissions.archetype_defaults=false disables archetype defaults;
 *   - permissions.deny lists wildcard patterns denied for that role;
 *   - entities/forms/admin/dashboards/actions add explicit grants.
 *
 * Safety floors that normal roles cannot bypass (base roles are exempt):
 *   - readonly roles (is_readonly=true or observer) never grant write actions;
 *   - operator roles never grant entity actions other than read, admin or
 *     dashboard actions; entity read stays restricted to own records by
 *     DataScope;
 *   - BASE_PLATFORM_ADMIN only grants admin actions (no tenant business data).
 */
final class RolePermissionMatcher
{
    public const BASE_PLATFORM_ADMIN = 'BASE_PLATFORM_ADMIN';

    public const BASE_TENANT_OWNER = 'BASE_TENANT_OWNER';

    /**
     * @var array<string, list<string>>
     */
    public const ARCHETYPE_DEFAULTS = [
        'executive' => [
            'entity:*:read',
            'entity:*:export',
            'dashboard.view',
            'dashboard:*:view',
            'ai.ask',
            'approval.read',
            'approval.approve',
            'admin:data:destroy',
            'admin:agent:read',
            'notification.read',
        ],
        'domain_admin' => [
            'approval.read',
            'approval.approve',
            'entity:partner_master:read',
            'entity:dictionary_item:read',
            'entity:master_data:read',
            'notification.read',
        ],
        'operator' => [
            'notification.read',
        ],
        'observer' => [
            'notification.read',
        ],
        'system_admin' => [
            'admin:config:*',
            'admin:user:*',
            'admin:role:*',
            'admin:audit:read',
            'admin:notification:*',
            'admin:data:*',
            'admin:import:*',
            'admin:export:*',
            'admin:pack:read',
            'admin:pack:install',
            'admin:pack:upgrade',
            'admin:pack:switch',
            'admin:agent:*',
            'entity:partner_master:*',
            'entity:dictionary_item:*',
            'entity:master_data:*',
            'entity:*:export',
            'approval.read',
            'notification.read',
        ],
    ];

    /**
     * @var array<string, list<string>>
     */
    public const BASE_DEFAULTS = [
        self::BASE_PLATFORM_ADMIN => [
            'admin:pack:*',
            'admin:tenant:*',
            'admin:archive:*',
            'admin:audit:read',
            'admin:audit:platform',
        ],
        self::BASE_TENANT_OWNER => [
            'admin:pack:confirm',
            'admin:pack:read',
            'admin:override:approve',
            'admin:data:destroy',
            'approval.read',
            'approval.approve',
        ],
    ];

    public const OUTCOME_GRANTED = 'granted';

    public const OUTCOME_MISSING = 'missing';

    public const OUTCOME_READONLY = 'readonly';

    public const OUTCOME_OPERATOR = 'operator';

    public const OUTCOME_BASE_RESTRICTED = 'base_restricted';

    public static function baseCode(SysRole $role): ?string
    {
        return in_array($role->role_code, [self::BASE_PLATFORM_ADMIN, self::BASE_TENANT_OWNER], true)
            ? $role->role_code
            : null;
    }

    /**
     * Enabled roles assigned to the user within the user's tenant.
     *
     * @return list<SysRole>
     */
    public static function enabledRoles(SysUser $user): array
    {
        $roles = $user->roles()
            ->wherePivot('tenant_id', $user->tenant_id)
            ->where('sys_role.enabled', true)
            ->get();

        $result = [];

        foreach ($roles as $role) {
            $result[] = $role;
        }

        return $result;
    }

    public function evaluate(SysRole $role, PermissionName $permission): string
    {
        $base = self::baseCode($role);

        if ($base === self::BASE_PLATFORM_ADMIN) {
            if ($permission->kind !== 'admin') {
                return self::OUTCOME_BASE_RESTRICTED;
            }

            if ($this->matchesDefaults($base, $permission) || $this->matchesExplicit($role, $permission)) {
                return self::OUTCOME_GRANTED;
            }

            return self::OUTCOME_MISSING;
        }

        if ($base === self::BASE_TENANT_OWNER) {
            if ($this->matchesDefaults($base, $permission) || $this->matchesExplicit($role, $permission)) {
                return self::OUTCOME_GRANTED;
            }

            return self::OUTCOME_MISSING;
        }

        if ($this->isReadonly($role) && $permission->isWrite()) {
            return self::OUTCOME_READONLY;
        }

        if ($role->archetype === 'operator') {
            if ($permission->kind === 'entity' && $permission->verb !== 'read') {
                return self::OUTCOME_OPERATOR;
            }

            if (in_array($permission->kind, ['admin', 'dashboard'], true)
                || ($permission->kind === 'generic' && $permission->target === 'dashboard')) {
                return self::OUTCOME_OPERATOR;
            }
        }

        if ($this->isDenied($role, $permission)) {
            return self::OUTCOME_MISSING;
        }

        if ($this->matchesExplicit($role, $permission)) {
            return self::OUTCOME_GRANTED;
        }

        if ($this->archetypeDefaultsEnabled($role) && $this->matchesDefaults($role->archetype, $permission)) {
            return self::OUTCOME_GRANTED;
        }

        return self::OUTCOME_MISSING;
    }

    public function isReadonly(SysRole $role): bool
    {
        if (self::baseCode($role) !== null) {
            return false;
        }

        return (bool) $role->is_readonly || $role->archetype === 'observer';
    }

    private function archetypeDefaultsEnabled(SysRole $role): bool
    {
        return ($this->permissions($role)['archetype_defaults'] ?? true) !== false;
    }

    private function isDenied(SysRole $role, PermissionName $permission): bool
    {
        $deny = $this->permissions($role)['deny'] ?? null;

        if (! is_array($deny)) {
            return false;
        }

        foreach ($deny as $pattern) {
            if (is_string($pattern) && $permission->matchesPattern($pattern)) {
                return true;
            }
        }

        return false;
    }

    private function matchesDefaults(string $key, PermissionName $permission): bool
    {
        $patterns = self::BASE_DEFAULTS[$key] ?? self::ARCHETYPE_DEFAULTS[$key] ?? [];

        foreach ($patterns as $pattern) {
            if ($permission->matchesPattern($pattern)) {
                return true;
            }
        }

        return false;
    }

    private function matchesExplicit(SysRole $role, PermissionName $permission): bool
    {
        $permissions = $this->permissions($role);

        $actions = $permissions['actions'] ?? null;

        if (is_array($actions)) {
            foreach ($actions as $pattern) {
                if (is_string($pattern) && $permission->matchesPattern($pattern)) {
                    return true;
                }
            }
        }

        return match ($permission->kind) {
            'entity' => $this->matchesEntity($permissions, $permission),
            'form' => $this->matchesForm($permissions, $permission),
            'admin' => $this->matchesAdmin($permissions, $permission),
            'dashboard' => $this->matchesDashboard($permissions, $permission),
            'generic' => $this->matchesGeneric($permissions, $permission),
            default => false,
        };
    }

    /**
     * @param  array<mixed>  $permissions
     */
    private function matchesEntity(array $permissions, PermissionName $permission): bool
    {
        $entities = $permissions['entities'] ?? null;

        if (! is_array($entities)) {
            return false;
        }

        foreach ([$permission->target, '*'] as $key) {
            if (! isset($entities[$key])) {
                continue;
            }

            $verbs = $entities[$key];

            if (is_string($verbs)) {
                $verbs = [$verbs];
            }

            if (! is_array($verbs)) {
                continue;
            }

            foreach ($verbs as $verb) {
                if (is_string($verb) && ($verb === '*' || PermissionName::patternMatches($verb, $permission->verb))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  array<mixed>  $permissions
     */
    private function matchesForm(array $permissions, PermissionName $permission): bool
    {
        $forms = $permissions['forms'] ?? null;

        if (! is_array($forms)) {
            return false;
        }

        if (array_is_list($forms)) {
            foreach ($forms as $code) {
                if (is_string($code) && ($code === '*' || $code === $permission->target)) {
                    return in_array($permission->verb, ['submit', 'view'], true);
                }
            }

            return false;
        }

        foreach ([$permission->target, '*'] as $key) {
            if (! isset($forms[$key])) {
                continue;
            }

            $actions = $forms[$key];

            if (is_string($actions)) {
                $actions = [$actions];
            }

            if (! is_array($actions)) {
                continue;
            }

            foreach ($actions as $action) {
                if (is_string($action) && ($action === '*' || PermissionName::patternMatches($action, $permission->verb))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  array<mixed>  $permissions
     */
    private function matchesAdmin(array $permissions, PermissionName $permission): bool
    {
        $admin = $permissions['admin'] ?? null;

        if (! is_array($admin)) {
            return false;
        }

        foreach ([$permission->target, '*'] as $key) {
            if (! isset($admin[$key])) {
                continue;
            }

            $actions = $admin[$key];

            if (is_string($actions)) {
                $actions = [$actions];
            }

            if (! is_array($actions)) {
                continue;
            }

            foreach ($actions as $action) {
                if (is_string($action) && ($action === '*' || PermissionName::patternMatches($action, $permission->verb))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  array<mixed>  $permissions
     */
    private function matchesDashboard(array $permissions, PermissionName $permission): bool
    {
        $dashboards = $permissions['dashboards'] ?? null;

        if (! is_array($dashboards)) {
            return false;
        }

        foreach ($dashboards as $code) {
            if (is_string($code) && ($code === '*' || $code === $permission->target)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<mixed>  $permissions
     */
    private function matchesGeneric(array $permissions, PermissionName $permission): bool
    {
        if ($permission->name === 'dashboard.view') {
            $dashboards = $permissions['dashboards'] ?? null;

            if (is_array($dashboards) && $dashboards !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<mixed>
     */
    private function permissions(SysRole $role): array
    {
        return $role->permissions;
    }
}
