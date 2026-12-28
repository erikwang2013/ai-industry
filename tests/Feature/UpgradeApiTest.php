<?php

namespace Tests\Feature;

use App\Domain\Auth\Rbac\RolePermissionMatcher;
use App\Domain\Pack\SqlNaming;
use App\Models\OperationLog;
use App\Models\PackOperationRecord;
use App\Models\PackSnapshot;
use App\Models\SysTenant;
use App\Models\SysUser;
use App\Models\TenantPackBinding;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\PackUpgradeFixtures;
use Tests\TestCase;

class UpgradeApiTest extends TestCase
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

    public function test_preview_endpoint_permissions_audit_and_no_side_effects(): void
    {
        [$tenant] = $this->activeMoldTenant();
        $this->publishMoldUpgradeFixture();
        $admin = $this->platformAdmin();
        $owner = $this->ownerUser($tenant->id);
        $operator = $this->operatorUser($tenant);
        $url = "/api/v1/admin/tenants/{$tenant->id}/pack-upgrade/preview";

        $this->getJson($url)->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
        $this->asUser($operator)->getJson($url)->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $denied = OperationLog::query()->where('action', 'access')->where('result', 'denied')->orderByDesc('id')->firstOrFail();
        $this->assertSame($operator->id, $denied->actor_id);

        $otherTenant = $this->wizardTenant(['status' => 'active']);
        $this->asUser($this->systemAdmin($otherTenant))->getJson($url)
            ->assertStatus(404)->assertJsonPath('code', 'PACK_NOT_FOUND');

        $beforeLogs = OperationLog::query()->count();
        $response = $this->asUser($admin)->getJson($url.'?to=1.1.0');
        $response->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.tenant_id', $tenant->id)
            ->assertJsonPath('data.pack_id', 'MOLD')
            ->assertJsonPath('data.from_version', '1.0.0')
            ->assertJsonPath('data.to_version', '1.1.0')
            ->assertJsonPath('data.compatible', true)
            ->assertJsonPath('data.conflicts', [])
            ->assertJsonPath('data.migrations.count', 4)
            ->assertJsonPath('data.migrations.manual_review', 0)
            ->assertJsonPath('data.overrides.checked', 0);
        $this->assertIsArray($response->json('data.diff'));
        $this->assertIsArray($response->json('data.rollback_plan'));
        $this->assertNoInternalPaths((string) $response->getContent());
        $this->assertSame($beforeLogs + 1, OperationLog::query()->count());
        $log = $this->lastLog('pack.upgrade.preview');
        $this->assertSame('sys_tenant', $log->object_type);
        $this->assertSame((string) $tenant->id, $log->object_id);
        $this->assertSame($tenant->id, $log->after_json['tenant_id'] ?? null);
        $this->assertSame('MOLD', $log->after_json['pack_id'] ?? null);
        $this->assertSame('1.1.0', $log->after_json['to_version'] ?? null);
        $this->assertSame(true, $log->after_json['compatible'] ?? null);
        $this->assertSame($admin->id, $log->actor_id);

        // Tenant owner can preview its own tenant (admin:pack:read).
        $this->asUser($owner)->getJson($url)->assertOk()->assertJsonPath('data.compatible', true);

        $this->asUser($admin)->getJson($url)->assertOk()->assertJsonPath('data.to_version', '1.1.0');
        $this->asUser($admin)->getJson($url.'?to=1.0.0')->assertStatus(422)->assertJsonPath('code', 'PACK_UPGRADE_NOT_ALLOWED');
        $this->asUser($admin)->getJson($url.'?to=9.9.9')->assertStatus(404)->assertJsonPath('code', 'PACK_NOT_FOUND');
        $this->asUser($admin)->getJson($url.'?to[]=1')->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->asUser($admin)->getJson('/api/v1/admin/tenants/999999/pack-upgrade/preview')
            ->assertStatus(404)->assertJsonPath('code', 'PACK_NOT_FOUND');

        $this->assertSame(0, PackOperationRecord::query()->where('tenant_id', $tenant->id)->where('op_type', 'upgrade')->count());
        $this->assertSame(0, PackSnapshot::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame('1.0.0', TenantPackBinding::query()->where('tenant_id', $tenant->id)->value('pack_version'));
        $this->assertSame(0, OperationLog::query()->whereIn('action', ['pack.upgrade', 'pack.snapshot.restore'])->count());
    }

    public function test_upgrade_endpoint_permissions_idempotency_and_rollback(): void
    {
        [$tenant] = $this->activeMoldTenant();
        $this->publishMoldUpgradeFixture();
        $this->insertMoldRow($tenant->id, 'API-MOLD-1', 'Api Mold');
        $admin = $this->platformAdmin();
        $owner = $this->ownerUser($tenant->id);
        $operator = $this->operatorUser($tenant);
        $url = "/api/v1/admin/tenants/{$tenant->id}/pack-upgrade";

        $this->postJson($url, ['idempotency_key' => 'k'])->assertStatus(401);
        $this->postJson('/api/v1/admin/pack-operations/1/rollback')->assertStatus(401);
        $this->asUser($operator)->postJson($url, ['idempotency_key' => 'k'])->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asUser($owner)->postJson($url, ['idempotency_key' => 'k'])->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asUser($admin)->postJson($url, ['to' => '1.1.0'])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');

        $key = 'api-upgrade-'.bin2hex(random_bytes(4));
        $first = $this->asUser($admin)->postJson($url, ['to' => '1.1.0', 'idempotency_key' => $key]);
        $first->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.status', 'succeeded')
            ->assertJsonPath('data.tenant_id', $tenant->id)
            ->assertJsonPath('data.pack_id', 'MOLD')
            ->assertJsonPath('data.from_version', '1.0.0')
            ->assertJsonPath('data.version', '1.1.0')
            ->assertJsonPath('data.idempotency_key', $key)
            ->assertJsonPath('data.replayed', false)
            ->assertJsonPath('data.operation.status', 'succeeded')
            ->assertJsonPath('data.operation.op_type', 'upgrade')
            ->assertJsonPath('data.operation.to_version', '1.1.0')
            ->assertJsonPath('data.operation.requested_by', $admin->id)
            ->assertJsonPath('data.operation.executed_by', $admin->id);
        $opId = (int) $first->json('data.operation_id');
        $this->assertGreaterThan(0, $opId);
        $this->assertSame('1.1.0', $tenant->refresh()->current_pack_version);
        $this->assertSame('1.1.0', TenantPackBinding::query()->where('tenant_id', $tenant->id)->value('pack_version'));
        $this->assertSame(1, PackSnapshot::query()->where('tenant_id', $tenant->id)->count());
        $this->assertNoInternalPaths((string) $first->getContent());

        $replay = $this->asUser($admin)->postJson($url, ['to' => '1.1.0', 'idempotency_key' => $key]);
        $replay->assertOk()
            ->assertJsonPath('data.operation_id', $opId)
            ->assertJsonPath('data.replayed', true)
            ->assertJsonPath('data.status', 'succeeded');
        $this->assertSame(1, PackOperationRecord::query()->where('tenant_id', $tenant->id)->where('op_type', 'upgrade')->count());
        $this->assertSame(1, PackSnapshot::query()->where('tenant_id', $tenant->id)->count());

        $this->asUser($admin)->postJson($url, ['to' => '1.0.0', 'idempotency_key' => $key])
            ->assertStatus(409)->assertJsonPath('code', 'IDEMPOTENCY_CONFLICT');
        $otherTenant = $this->wizardTenant(['status' => 'active']);
        // Idempotency keys are tenant-scoped: reusing the key for another tenant is
        // not a conflict; the request proceeds to that tenant's binding check.
        $this->asUser($admin)->postJson("/api/v1/admin/tenants/{$otherTenant->id}/pack-upgrade", [
            'to' => '1.1.0',
            'idempotency_key' => $key,
        ])->assertStatus(422)->assertJsonPath('code', 'PACK_UPGRADE_NOT_ALLOWED');

        // Rollback endpoint: RBAC, visibility and response shape.
        $rollbackUrl = "/api/v1/admin/pack-operations/{$opId}/rollback";
        $this->asUser($owner)->postJson($rollbackUrl)->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asUser($operator)->postJson($rollbackUrl)->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $otherAdmin = $this->systemAdmin($otherTenant);
        $this->asUser($otherAdmin)->postJson($rollbackUrl)->assertStatus(404)->assertJsonPath('code', 'PACK_NOT_FOUND');
        $this->asUser($admin)->postJson('/api/v1/admin/pack-operations/999999/rollback')
            ->assertStatus(404)->assertJsonPath('code', 'PACK_NOT_FOUND');

        $rolled = $this->asUser($admin)->postJson($rollbackUrl);
        $rolled->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.operation_id', $opId)
            ->assertJsonPath('data.status', 'rolled_back')
            ->assertJsonPath('data.tenant_id', $tenant->id)
            ->assertJsonPath('data.pack_id', 'MOLD')
            ->assertJsonPath('data.version', '1.0.0')
            ->assertJsonPath('data.operation.status', 'rolled_back');
        $this->assertIsString($rolled->json('data.rollback_point'));
        $this->assertStringNotContainsString(base_path(), (string) $rolled->json('data.rollback_point'));
        $this->assertNoInternalPaths((string) $rolled->getContent());
        $this->assertSame('1.0.0', $tenant->refresh()->current_pack_version);
        $this->assertSame('1.0.0', TenantPackBinding::query()->where('tenant_id', $tenant->id)->value('pack_version'));
        $table = SqlNaming::physicalTable('mold_project');
        $columns = array_column(DB::select('select column_name from information_schema.columns where table_schema = ? and table_name = ?', ['tenant_'.$tenant->id, $table]), 'column_name');
        $this->assertNotContains('planned_finish', $columns);
        $this->assertSame('Api Mold', DB::selectOne('select name from "tenant_'.$tenant->id.'"."'.$table.'" where mold_no = ?', ['API-MOLD-1'])->name);
        $this->assertSame(1, OperationLog::query()->where('action', 'pack.upgrade.rollback')->count());

        $this->asUser($admin)->postJson($rollbackUrl)->assertStatus(409)->assertJsonPath('code', 'PACK_ROLLBACK_NOT_ALLOWED');
    }

    public function test_upgrade_endpoint_returns_failed_with_auto_restore_and_redacted_error(): void
    {
        [$tenant] = $this->activeMoldTenant();
        $this->publishMoldUpgradeFixture(true);
        $admin = $this->platformAdmin();
        $url = "/api/v1/admin/tenants/{$tenant->id}/pack-upgrade";
        $key = 'api-upgrade-fail-'.bin2hex(random_bytes(4));

        $response = $this->asUser($admin)->postJson($url, ['to' => '1.1.0', 'idempotency_key' => $key]);
        $response->assertStatus(500)->assertJsonPath('code', 'PACK_UPGRADE_FAILED');
        $this->assertNoInternalPaths((string) $response->getContent());

        $record = PackOperationRecord::query()->where('idempotency_key', $key)->firstOrFail();
        $this->assertSame('failed', $record->status);
        $this->assertNotNull($record->rollback_point);
        $this->assertSame('1.0.0', $tenant->refresh()->current_pack_version);
        $this->assertSame('1.0.0', TenantPackBinding::query()->where('tenant_id', $tenant->id)->value('pack_version'));
        $table = SqlNaming::physicalTable('mold_project');
        $columns = array_column(DB::select('select column_name from information_schema.columns where table_schema = ? and table_name = ?', ['tenant_'.$tenant->id, $table]), 'column_name');
        $this->assertNotContains('planned_finish', $columns);
        $this->assertSame(1, OperationLog::query()->where('action', 'pack.upgrade.failed')->count());
        $this->assertSame(1, OperationLog::query()->where('action', 'pack.snapshot.restore')->count());
    }
}
