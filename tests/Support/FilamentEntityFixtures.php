<?php

namespace Tests\Support;

use App\Domain\Record\RecordService;
use App\Domain\Record\WriteContext;
use App\Domain\Tenancy\TenantActivationService;
use App\Models\SysRole;
use App\Models\SysTenant;
use App\Models\SysUser;

/**
 * Installs and activates the MOLD fixture tenant with role-bound admin and
 * operator users for Filament admin panel tests.
 */
trait FilamentEntityFixtures
{
    use TenantWizardFixtures;

    /**
     * @return array{tenant: SysTenant, admin: SysUser, operator: SysUser}
     */
    protected function moldEntityFixture(): array
    {
        $this->publishMoldFixture();
        $tenant = $this->wizardTenant();
        $this->installMoldDirect($tenant, 'fil-ent-'.bin2hex(random_bytes(4)), 1);
        $this->app->make(TenantActivationService::class)->activate($tenant->id, 1);

        return [
            'tenant' => $tenant->refresh(),
            'admin' => $this->moldAdmin($tenant),
            'operator' => $this->moldOperator($tenant),
        ];
    }

    /**
     * @param  array<string, mixed>  $roleOverrides
     */
    protected function moldAdmin(SysTenant $tenant, array $roleOverrides = []): SysUser
    {
        $roleCode = is_string($roleOverrides['role_code'] ?? null) ? $roleOverrides['role_code'] : 'R1';
        $role = $this->moldRole($tenant, $roleCode, 'domain_admin', array_merge([
            'name' => '项目经理',
            'permissions' => [
                'entities' => ['mold_project' => ['read', 'create', 'update', 'transition']],
                'forms' => ['F1' => ['submit', 'save']],
                'actions' => ['mold_project.create'],
            ],
            'data_scope' => ['type' => 'all'],
        ], $roleOverrides));
        $user = $this->makeUser($tenant);
        $this->assignRole($user, $role);

        return $user;
    }

    protected function moldOperator(SysTenant $tenant): SysUser
    {
        $role = $this->moldRole($tenant, 'R2', 'operator', [
            'name' => '操作工',
            'permissions' => [
                'entities' => ['mold_project' => ['read']],
                'forms' => ['F1'],
            ],
            'data_scope' => ['type' => 'self'],
        ]);
        $user = $this->makeUser($tenant);
        $this->assignRole($user, $role);

        return $user;
    }

    /**
     * Reuses the role created by pack install when it already exists; a custom
     * role code (field mask scenarios) creates a fresh role instead.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function moldRole(SysTenant $tenant, string $roleCode, string $archetype, array $attributes): SysRole
    {
        $role = SysRole::query()
            ->where('tenant_id', $tenant->id)
            ->where('role_code', $roleCode)
            ->first();

        if ($role === null) {
            $role = $this->makeRole($tenant, $archetype, array_merge($attributes, [
                'role_code' => $roleCode,
            ]));
        } else {
            $role->fill($attributes);
            $role->save();
        }

        return $role;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function moldRecord(SysTenant $tenant, int $createdBy, array $overrides = []): int
    {
        $service = $this->app->make(RecordService::class);
        $result = $service->create(
            WriteContext::system($tenant->id, 'system', $createdBy),
            'mold_project',
            array_merge([
                'mold_no' => 'M-'.bin2hex(random_bytes(3)),
                'name' => '测试模具',
                'status' => 'designing',
                'due_date' => '2026-12-31',
            ], $overrides),
        );

        return (int) $result['record']['id'];
    }
}
