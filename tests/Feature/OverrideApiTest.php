<?php

namespace Tests\Feature;

use App\Domain\Auth\Rbac\RolePermissionMatcher;
use App\Models\OperationLog;
use App\Models\SysTenant;
use App\Models\SysUser;
use App\Models\TenantPackOverride;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\PackUpgradeFixtures;
use Tests\TestCase;

class OverrideApiTest extends TestCase
{
    use PackUpgradeFixtures;
    use RefreshDatabase;

    protected function tearDown(): void
    {
        $this->cleanupWizardSchemas();
        $this->cleanupPackUpgradeFixtures();
        parent::tearDown();
    }

    private function ownerUser(int $tenantId): SysUser
    {
        $tenant = SysTenant::query()->findOrFail($tenantId);
        [$user] = $this->makeUserWithRole($tenant, 'system_admin', [
            'role_code' => RolePermissionMatcher::BASE_TENANT_OWNER,
        ]);

        return $user;
    }

    public function test_override_endpoints_require_auth_and_rbac_permissions(): void
    {
        [$tenant] = $this->activeMoldTenant();
        $admin = $this->platformAdmin();
        $owner = $this->ownerUser($tenant->id);
        $operator = $this->operatorUser($tenant);
        $otherTenant = $this->wizardTenant(['status' => 'active']);
        $otherAdmin = $this->systemAdmin($otherTenant);
        $base = "/api/v1/admin/tenants/{$tenant->id}/overrides";
        $payload = ['override_type' => 'field', 'target_ref' => 'mold_project.priority', 'override_json' => ['label' => '优先级']];

        $this->getJson($base)->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
        $this->postJson($base, $payload)->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');

        $this->asUser($operator)->getJson($base)->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $denied = OperationLog::query()->where('action', 'access')->where('result', 'denied')->orderByDesc('id')->firstOrFail();
        $this->assertSame($operator->id, $denied->actor_id);
        $this->assertSame($tenant->id, $denied->tenant_id);
        $this->asUser($operator)->postJson($base, $payload)->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');

        $this->asUser($otherAdmin)->getJson($base)->assertStatus(404)->assertJsonPath('code', 'PACK_NOT_FOUND');
        $this->asUser($otherAdmin)->postJson($base, $payload)->assertStatus(404)->assertJsonPath('code', 'PACK_NOT_FOUND');

        // Tenant owner can read and approve but cannot create overrides.
        $this->asUser($owner)->getJson($base)->assertOk()->assertJsonPath('data.count', 0);
        $this->asUser($owner)->postJson($base, $payload)->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');

        $created = $this->asUser($admin)->postJson($base, $payload)->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.override_type', 'field')
            ->assertJsonPath('data.target_ref', 'mold_project.priority')
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.override_json.label', '优先级');
        $overrideId = (int) $created->json('data.id');

        $this->asUser($admin)->postJson("{$base}/{$overrideId}/submit")->assertOk()
            ->assertJsonPath('data.status', 'pending_approval');
        $this->asUser($owner)->postJson("{$base}/{$overrideId}/approve")->assertOk()
            ->assertJsonPath('data.status', 'effective')
            ->assertJsonPath('data.approved_by', $owner->id);
        $this->asUser($owner)->postJson("{$base}/{$overrideId}/rollback")->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asUser($admin)->postJson("{$base}/{$overrideId}/rollback")->assertOk()
            ->assertJsonPath('data.override.status', 'rolled_back')
            ->assertJsonPath('data.restored_override_id', null);
        $this->asUser($owner)->getJson("{$base}/{$overrideId}")->assertOk()
            ->assertJsonPath('data.id', $overrideId)
            ->assertJsonPath('data.status', 'rolled_back');
    }

    public function test_override_workflow_crud_filters_and_validation_errors(): void
    {
        [$tenant] = $this->activeMoldTenant();
        $admin = $this->platformAdmin();
        $base = "/api/v1/admin/tenants/{$tenant->id}/overrides";

        $this->asUser($admin)->postJson($base, ['override_type' => 'unknown', 'target_ref' => 'x', 'override_json' => []])
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->asUser($admin)->postJson($base, ['override_type' => 'field', 'override_json' => []])
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->asUser($admin)->postJson($base, ['override_type' => 'field', 'target_ref' => 'mold_project.priority'])
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->asUser($admin)->postJson($base, [
            'override_type' => 'state_machine',
            'target_ref' => 'mold_project',
            'override_json' => ['states' => []],
        ])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->asUser($admin)->postJson($base, [
            'override_type' => 'field',
            'target_ref' => 'mold_project.priority',
            'override_json' => ['label' => 'x', 'transitions' => []],
        ])->assertStatus(422)->assertJsonPath('code', 'PACK_OVERRIDE_FORBIDDEN');
        $this->asUser($admin)->postJson($base, [
            'override_type' => 'field',
            'target_ref' => 'mold_project.id',
            'override_json' => ['label' => 'x'],
        ])->assertStatus(422)->assertJsonPath('code', 'PACK_OVERRIDE_FORBIDDEN')
            ->assertJsonPath('errors.issues.0', fn (mixed $issue): bool => is_string($issue) && $issue !== '');

        $created = $this->asUser($admin)->postJson($base, [
            'override_type' => 'enum',
            'target_ref' => 'MOLD.project_status',
            'override_json' => ['labels' => ['designing' => '设计中A']],
        ])->assertOk()->assertJsonPath('data.status', 'draft');
        $id = (int) $created->json('data.id');

        $this->asUser($admin)->postJson($base, [
            'override_type' => 'enum',
            'target_ref' => 'MOLD.project_status',
            'override_json' => ['labels' => ['designing' => 'dup']],
        ])->assertStatus(409)->assertJsonPath('code', 'PACK_OVERRIDE_CONFLICT');

        $this->asUser($admin)->patchJson("{$base}/{$id}", ['override_json' => ['labels' => ['designing' => '设计中B']]])
            ->assertOk()
            ->assertJsonPath('data.override_json.labels.designing', '设计中B');
        $this->asUser($admin)->patchJson("{$base}/{$id}", ['override_json' => 'bad'])
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->asUser($admin)->postJson("{$base}/{$id}/submit")->assertOk()->assertJsonPath('data.status', 'pending_approval');
        $this->asUser($admin)->postJson("{$base}/{$id}/reject")->assertOk()->assertJsonPath('data.status', 'draft');
        $this->asUser($admin)->postJson("{$base}/{$id}/submit")->assertOk();
        $this->asUser($admin)->postJson("{$base}/{$id}/activate")->assertOk()
            ->assertJsonPath('data.status', 'effective')
            ->assertJsonPath('data.effective_at', fn (mixed $at): bool => is_string($at) && $at !== '');

        $second = $this->asUser($admin)->postJson($base, [
            'override_type' => 'dashboard',
            'target_ref' => 'DB1',
            'override_json' => ['name' => '看板X'],
        ])->assertOk();
        $secondId = (int) $second->json('data.id');

        $list = $this->asUser($admin)->getJson($base.'?override_type=dashboard&status=draft')->assertOk()
            ->assertJsonPath('data.count', 1)
            ->assertJsonPath('data.overrides.0.id', $secondId);
        $this->assertIsArray($list->json('data.overrides.0'));
        $this->asUser($admin)->getJson($base.'?status=effective')->assertOk()
            ->assertJsonPath('data.count', 1)
            ->assertJsonPath('data.overrides.0.id', $id);
        $this->asUser($admin)->getJson($base.'?status=bogus')->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');

        $this->asUser($admin)->deleteJson("{$base}/{$secondId}", ['confirm' => true])->assertOk()
            ->assertJsonPath('data.deleted', true)
            ->assertJsonPath('data.id', $secondId);
        $this->asUser($admin)->deleteJson("{$base}/{$id}", ['confirm' => true])->assertStatus(409)->assertJsonPath('code', 'PACK_OVERRIDE_CONFLICT');

        $this->asUser($admin)->getJson("{$base}/999999")->assertStatus(404)->assertJsonPath('code', 'PACK_OVERRIDE_NOT_FOUND');
        $this->asUser($admin)->getJson('/api/v1/admin/tenants/999999/overrides')
            ->assertStatus(404)->assertJsonPath('code', 'PACK_NOT_FOUND');
        $this->asUser($admin)->getJson('/api/v1/admin/tenants/not-a-number/overrides')
            ->assertStatus(404);

        $otherTenant = $this->wizardTenant(['status' => 'active']);
        $otherAdmin = $this->systemAdmin($otherTenant);
        $this->asUser($otherAdmin)->getJson("{$base}/{$id}")->assertStatus(404)->assertJsonPath('code', 'PACK_NOT_FOUND');
        $this->asUser($otherAdmin)->postJson("{$base}/{$id}/approve")->assertStatus(404)->assertJsonPath('code', 'PACK_NOT_FOUND');

        $actions = OperationLog::query()->where('object_type', 'tenant_pack_override')->pluck('action')->unique()->values()->all();
        foreach (['pack.override.create', 'pack.override.update', 'pack.override.submit', 'pack.override.reject', 'pack.override.approve', 'pack.override.delete'] as $action) {
            $this->assertContains($action, $actions, $action);
        }
        $this->assertSame(1, TenantPackOverride::query()->where('tenant_id', $tenant->id)->where('status', 'effective')->count());
    }
}
