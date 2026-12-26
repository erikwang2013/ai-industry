<?php

namespace Tests\Feature;

use App\Domain\Auth\Rbac\PermissionService;
use App\Domain\Auth\Rbac\RbacAccessDeniedException;
use App\Domain\Auth\Rbac\RolePermissionMatcher;
use App\Models\OperationLog;
use App\Models\SysOrg;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Tests\Support\RbacFixtures;
use Tests\Support\TenantAuthenticatable;
use Tests\TestCase;

require_once __DIR__.'/../Support/RbacFixtures.php';

class RbacGateTest extends TestCase
{
    use RbacFixtures, RefreshDatabase;

    public function test_gate_evaluates_entity_abilities_with_record_scope(): void
    {
        $tenant = $this->makeTenant();
        $dept = SysOrg::create([
            'tenant_id' => $tenant->id, 'code' => 'D', 'name' => 'D', 'path' => '/', 'status' => 'enabled',
        ]);
        $otherOrg = SysOrg::create([
            'tenant_id' => $tenant->id, 'code' => 'O', 'name' => 'O', 'path' => '/', 'status' => 'enabled',
        ]);

        [$allScopeUser] = $this->makeUserWithRole($tenant, 'domain_admin', [
            'permissions' => ['entities' => ['mold_project' => ['read', 'update']]],
            'data_scope' => ['type' => 'all'],
        ]);
        $record = ['id' => 10, 'tenant_id' => $tenant->id, 'owner_id' => 9999, 'org_id' => $otherOrg->id];

        $gate = Gate::forUser($allScopeUser);
        $this->assertTrue($gate->allows('entity:mold_project:read', $record));
        $this->assertTrue($gate->allows('entity:mold_project:read', (object) $record));
        $this->assertTrue($gate->allows('entity:mold_project:read'));
        $this->assertFalse($gate->allows('entity:mold_project:delete', $record));
        $this->assertFalse($gate->allows('entity:mold_project:read', [
            'tenant_id' => $tenant->id + 100,
            'owner_id' => 9999,
        ]));

        [$operator] = $this->makeUserWithRole($tenant, 'operator', [
            'permissions' => ['entities' => ['mold_project' => ['read']], 'forms' => ['F1']],
            'data_scope' => ['type' => 'self'],
        ]);
        $operatorGate = Gate::forUser($operator);
        $own = ['id' => 11, 'tenant_id' => $tenant->id, 'owner_id' => $operator->id, 'org_id' => $dept->id];
        $other = ['id' => 12, 'tenant_id' => $tenant->id, 'owner_id' => $operator->id + 100, 'org_id' => $dept->id];

        $this->assertTrue($operatorGate->allows('entity:mold_project:read', $own));
        $this->assertFalse($operatorGate->allows('entity:mold_project:read', $other));
        $this->assertTrue($operatorGate->allows('form:F1:submit'));
        $this->assertFalse($operatorGate->allows('entity:mold_project:create'));
        $this->assertTrue($operatorGate->denies('entity:mold_project:create'));

        [$platformAdmin] = $this->makeUserWithRole($tenant, 'system_admin', [
            'role_code' => RolePermissionMatcher::BASE_PLATFORM_ADMIN,
        ]);
        $this->assertTrue(Gate::forUser($platformAdmin)->allows('admin:pack:publish'));
        $this->assertFalse(Gate::forUser($platformAdmin)->allows('entity:mold_project:read'));
    }

    public function test_gate_falls_through_for_non_rbac_abilities_and_non_sys_user(): void
    {
        $tenant = $this->makeTenant();
        $noRoleUser = $this->makeUser($tenant);

        Gate::define('custom.ability', static fn (): bool => true);
        Gate::define('plain-ability', static fn (): bool => true);
        Gate::define('entity:mold_project:read', static fn (): bool => true);

        $this->assertTrue(Gate::forUser($noRoleUser)->allows('custom.ability'));
        $this->assertTrue(Gate::forUser($noRoleUser)->allows('plain-ability'));
        $this->assertFalse(Gate::forUser($noRoleUser)->allows('entity:mold_project:read'));

        $nonSysUser = new TenantAuthenticatable(1, $tenant->id);
        $this->assertTrue(Gate::forUser($nonSysUser)->allows('entity:mold_project:read'));

        [$domainAdmin] = $this->makeUserWithRole($tenant, 'domain_admin');
        $this->assertTrue(Gate::forUser($domainAdmin)->allows('approval.approve'));
    }

    public function test_authorize_exception_renders_forbidden_envelope(): void
    {
        $tenant = $this->makeTenant();
        [$operator] = $this->makeUserWithRole($tenant, 'operator', [
            'permissions' => ['entities' => ['mold_project' => ['read']]],
            'data_scope' => ['type' => 'self'],
        ]);
        $service = $this->app->make(PermissionService::class);

        try {
            $service->authorize($operator, 'entity:mold_project:create', 'mold_project', ['id' => 5]);
            $this->fail('Expected RbacAccessDeniedException.');
        } catch (RbacAccessDeniedException $e) {
            $this->assertSame('FORBIDDEN', $e->errorCode);
            $this->assertSame(403, $e->httpStatus);
            $this->assertSame('operator_entry_restricted', $e->reason);
        }

        Route::get('/api/v1/_test/rbac-denied', function () use ($operator, $service): void {
            $service->authorize($operator, 'entity:mold_project:delete', 'mold_project', ['id' => '99']);
        });

        $this->getJson('/api/v1/_test/rbac-denied')
            ->assertStatus(403)
            ->assertJsonPath('code', 'FORBIDDEN')
            ->assertJsonPath('message', '无权限');

        $denied = OperationLog::query()->where('action', 'access')->where('object_id', '99')->first();
        $this->assertInstanceOf(OperationLog::class, $denied);
        $this->assertSame('denied', $denied->result);
        $this->assertSame('GET /api/v1/_test/rbac-denied', $denied->after_json['route'] ?? null);
    }
}
