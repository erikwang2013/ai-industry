<?php

namespace Tests\Support;

use App\Models\SysRole;
use App\Models\SysTenant;
use App\Models\SysUser;

trait RbacFixtures
{
    private int $rbacSeq = 0;

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeTenant(array $overrides = []): SysTenant
    {
        $seq = ++$this->rbacSeq;

        return SysTenant::create(array_merge([
            'tenant_code' => 'rbac_tenant_'.$seq,
            'name' => 'Rbac Tenant '.$seq,
            'status' => 'active',
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeRole(SysTenant $tenant, string $archetype, array $overrides = []): SysRole
    {
        $seq = ++$this->rbacSeq;

        return SysRole::create(array_merge([
            'tenant_id' => $tenant->id,
            'role_code' => 'ROLE_'.strtoupper($archetype).'_'.$seq,
            'name' => $archetype.' '.$seq,
            'archetype' => in_array($archetype, ['executive', 'domain_admin', 'operator', 'observer', 'system_admin'], true)
                ? $archetype
                : 'domain_admin',
            'permissions' => [],
            'data_scope' => ['type' => 'all'],
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeUser(SysTenant $tenant, array $overrides = []): SysUser
    {
        $seq = ++$this->rbacSeq;

        return SysUser::create(array_merge([
            'tenant_id' => $tenant->id,
            'username' => 'rbac_user_'.$seq,
            'name' => 'Rbac User '.$seq,
            'password_hash' => 'hash',
            'must_change_password' => false,
            'status' => 'active',
        ], $overrides));
    }

    private function assignRole(SysUser $user, SysRole $role): void
    {
        $user->roles()->attach($role->id, ['tenant_id' => $user->tenant_id]);
    }

    /**
     * @param  array<string, mixed>  $roleOverrides
     * @param  array<string, mixed>  $userOverrides
     * @return array{0: SysUser, 1: SysRole}
     */
    private function makeUserWithRole(SysTenant $tenant, string $archetype, array $roleOverrides = [], array $userOverrides = []): array
    {
        $role = $this->makeRole($tenant, $archetype, $roleOverrides);
        $user = $this->makeUser($tenant, $userOverrides);
        $this->assignRole($user, $role);

        return [$user, $role];
    }
}
