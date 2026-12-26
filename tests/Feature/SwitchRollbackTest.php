<?php

namespace Tests\Feature;

use App\Domain\Pack\PackSwitchService;
use App\Domain\Pack\SqlNaming;
use App\Models\OperationLog;
use App\Models\PackInstalledAsset;
use App\Models\PackInstalledDefinition;
use App\Models\PackOperationRecord;
use App\Models\PackSnapshot;
use App\Models\SysRole;
use App\Models\SysTenant;
use App\Models\SysUser;
use App\Models\TenantPackBinding;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\SwitchFixtures;
use Tests\TestCase;

class SwitchRollbackTest extends TestCase
{
    use RefreshDatabase;
    use SwitchFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    protected function tearDown(): void
    {
        $this->cleanupSwitchFixtures();
        parent::tearDown();
    }

    public function test_validation_and_stage_failures_leave_old_binding_and_data_intact(): void
    {
        [$tenant] = $this->activeMoldTenant();
        $this->publishTextFixture();
        $rowId = $this->insertMoldRow((int) $tenant->id, 'MOLD-V-1', 'Validation Mold');
        $requester = $this->platformAdmin();
        $base = "/api/v1/admin/tenants/{$tenant->id}/pack-switch";
        $before = $this->businessCounts();
        $beforeOps = PackOperationRecord::query()->where('tenant_id', $tenant->id)->count();

        $this->asUser($requester)->postJson($base, [
            'target_pack_id' => 'MOLD',
            'idempotency_key' => 'val-same-pack',
        ])->assertStatus(422)->assertJsonPath('code', 'PACK_SWITCH_NOT_ALLOWED');

        $this->asUser($requester)->postJson($base, [
            'target_pack_id' => 'TEXT',
            'target_version' => '9.9.9',
            'idempotency_key' => 'val-unknown-version',
        ])->assertStatus(404)->assertJsonPath('code', 'PACK_NOT_FOUND');

        $this->asUser($requester)->postJson($base, [
            'target_pack_id' => 'TEXT',
            'idempotency_key' => 'val-bad-mapping',
            'mapping' => ['fields' => ['not-an-object']],
        ])->assertStatus(422)->assertJsonPath('code', 'PACK_MAPPING_INVALID');

        $this->assertSame($before, $this->businessCounts());
        $this->assertSame($beforeOps, PackOperationRecord::query()->where('tenant_id', $tenant->id)->count());
        $this->assertMoldIntact($tenant, $rowId);
        $this->assertNoArchiveSchemas((int) $tenant->id);

        $create = $this->asUser($requester)->postJson($base, [
            'target_pack_id' => 'TEXT',
            'idempotency_key' => 'val-stage-order',
        ])->assertOk();
        $opId = (int) $create->json('data.operation_id');

        $this->asUser($requester)->postJson($base."/{$opId}/install")
            ->assertStatus(409)->assertJsonPath('code', 'PACK_SWITCH_NOT_ALLOWED');
        $this->asUser($requester)->postJson($base."/{$opId}/activate")
            ->assertStatus(409)->assertJsonPath('code', 'PACK_SWITCH_NOT_ALLOWED');

        $record = PackOperationRecord::query()->findOrFail($opId);
        $this->assertSame('pending', $record->status);
        $this->assertMoldIntact($tenant, $rowId);
        $this->assertSame($beforeOps + 1, PackOperationRecord::query()->where('tenant_id', $tenant->id)->count());
    }

    public function test_install_failure_compensates_and_restores_archived_source(): void
    {
        [$tenant] = $this->activeMoldTenant();
        $this->publishTextFixture();
        $rowId = $this->insertMoldRow((int) $tenant->id, 'MOLD-I-1', 'Install Failure Mold');
        $requester = $this->platformAdmin();
        $approver = $this->platformAdmin();
        $owner = $this->switchOwnerUser($tenant);
        $opId = $this->advanceToArchive($tenant, $requester, $owner, $approver, 'install-failure-1');

        SysRole::create([
            'tenant_id' => $tenant->id,
            'role_code' => 'R11',
            'name' => 'Preexisting R11 role',
            'archetype' => 'operator',
            'pack_id' => 'OTHER',
            'permissions' => [],
            'data_scope' => ['type' => 'all'],
        ]);

        $response = $this->asUser($requester)->postJson(
            "/api/v1/admin/tenants/{$tenant->id}/pack-switch/{$opId}/install",
        );
        $response->assertStatus(500)->assertJsonPath('code', 'PACK_SWITCH_FAILED');
        $this->assertNoInternalPaths((string) $response->getContent());

        $record = PackOperationRecord::query()->findOrFail($opId);
        $this->assertSame('failed', $record->status);
        $this->assertNotEmpty($record->error_message);
        $this->assertNotNull($record->finished_at);
        $this->assertNotNull($record->rollback_point);
        $this->assertSame('install', $record->preview_report['failure']['step'] ?? null);
        $this->assertSame(true, $record->preview_report['failure']['flags']['compensated'] ?? null);
        $this->assertStep($record, 'install', 'failed');
        $this->assertStep($record, 'compensate_install', 'succeeded');
        $failedLog = $this->lastLog('pack.switch.failed');
        $this->assertSame('error', $failedLog->result);
        $this->assertSame($requester->id, $failedLog->actor_id);

        $this->assertMoldIntact($tenant, $rowId);
        $this->assertNoArchiveSchemas((int) $tenant->id);
        $this->assertSame(0, TenantPackBinding::query()->where('tenant_id', $tenant->id)->where('pack_id', 'TEXT')->count());
        $this->assertSame(0, PackInstalledAsset::query()->where('tenant_id', $tenant->id)->where('pack_id', 'TEXT')->count());
        $this->assertSame(0, PackInstalledDefinition::query()->where('tenant_id', $tenant->id)->where('pack_id', 'TEXT')->count());
        $this->assertSame(0, SysRole::query()->where('tenant_id', $tenant->id)->where('pack_id', 'TEXT')->count());
        $preexisting = SysRole::query()->where('tenant_id', $tenant->id)->where('role_code', 'R11')->firstOrFail();
        $this->assertSame('OTHER', $preexisting->pack_id);
        $this->assertNotNull(PackSnapshot::query()->where('operation_id', $opId)->first());
        $this->assertSame(1, TenantPackBinding::query()->where('tenant_id', $tenant->id)->where('binding_status', 'active')->where('pack_id', 'MOLD')->count());
    }

    public function test_health_check_failure_compensates_and_restores_old_pack(): void
    {
        [$tenant] = $this->activeMoldTenant();
        $this->publishTextFixture();
        $rowId = $this->insertMoldRow((int) $tenant->id, 'MOLD-H-1', 'Health Failure Mold');
        $requester = $this->platformAdmin();
        $approver = $this->platformAdmin();
        $owner = $this->switchOwnerUser($tenant);
        $opId = $this->advanceToArchive($tenant, $requester, $owner, $approver, 'health-failure-1');
        $switches = $this->app->make(PackSwitchService::class);
        $switches->install((int) $tenant->id, $opId, (int) $requester->id);

        $this->assertTrue($this->tableExists('tenant_'.$tenant->id, SqlNaming::physicalTable('text_order')));
        $asset = PackInstalledAsset::query()
            ->where('tenant_id', $tenant->id)
            ->where('pack_id', 'TEXT')
            ->where('asset_type', 'index')
            ->orderBy('asset_key')
            ->firstOrFail();
        DB::statement('drop index "tenant_'.$tenant->id.'"."'.$asset->asset_key.'"');

        $response = $this->asUser($requester)->postJson(
            "/api/v1/admin/tenants/{$tenant->id}/pack-switch/{$opId}/activate",
        );
        $response->assertStatus(422)->assertJsonPath('code', 'PACK_SELF_CHECK_FAILED');
        $this->assertNoInternalPaths((string) $response->getContent());

        $record = PackOperationRecord::query()->findOrFail($opId);
        $this->assertSame('failed', $record->status);
        $this->assertStringContainsString('self-check', (string) $record->error_message);
        $this->assertSame('activate', $record->preview_report['failure']['step'] ?? null);
        $this->assertSame('PACK_SELF_CHECK_FAILED', $record->preview_report['failure']['error_code'] ?? null);
        $this->assertSame(true, $record->preview_report['failure']['flags']['compensated'] ?? null);
        $this->assertStep($record, 'activate', 'failed');
        $this->assertStep($record, 'compensate_activate', 'succeeded');
        $this->assertSame('error', $this->lastLog('pack.switch.failed')->result);

        $this->assertMoldIntact($tenant, $rowId);
        $this->assertNoArchiveSchemas((int) $tenant->id);
        $this->assertFalse($this->tableExists('tenant_'.$tenant->id, SqlNaming::physicalTable('text_order')));
        $this->assertSame(0, TenantPackBinding::query()->where('tenant_id', $tenant->id)->where('pack_id', 'TEXT')->count());
        $this->assertSame(0, PackInstalledAsset::query()->where('tenant_id', $tenant->id)->where('pack_id', 'TEXT')->count());
        $this->assertSame(0, PackInstalledDefinition::query()->where('tenant_id', $tenant->id)->where('pack_id', 'TEXT')->count());
        $this->assertSame(0, SysRole::query()->where('tenant_id', $tenant->id)->where('pack_id', 'TEXT')->count());
    }

    public function test_explicit_rollback_after_success_restores_source_pack_and_audits(): void
    {
        [$tenant] = $this->activeMoldTenant();
        $this->publishTextFixture();
        $rowId = $this->insertMoldRow((int) $tenant->id, 'MOLD-R-1', 'Rollback Mold');
        $requester = $this->platformAdmin();
        $approver = $this->platformAdmin();
        $owner = $this->switchOwnerUser($tenant);
        $operator = $this->operatorUser($tenant);
        $operation = $this->fullSwitchToText($tenant, $requester, $owner, $approver, 'rollback-success-1');
        $opId = (int) $operation->id;
        $archiveSchema = (string) $this->archivedBinding($tenant)->schema_name;
        $oldBindingId = (int) $this->archivedBinding($tenant)->id;

        DB::selectOne(
            'insert into "tenant_'.$tenant->id.'"."'.SqlNaming::physicalTable('text_order').'" (tenant_id, order_no, name, status) values (?, ?, ?, ?) returning id',
            [$tenant->id, 'TEXT-RB-1', 'Post switch order', 'draft'],
        );

        $base = "/api/v1/admin/tenants/{$tenant->id}/pack-switch/{$opId}";
        $this->asUser($operator)->postJson($base.'/rollback')->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $denied = OperationLog::query()->where('action', 'access')->where('result', 'denied')->orderByDesc('id')->firstOrFail();
        $this->assertSame($operator->id, $denied->actor_id);

        $response = $this->asUser($requester)->postJson($base.'/rollback');
        $response->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.status', 'rolled_back')
            ->assertJsonPath('data.operation.status', 'rolled_back');
        $this->assertNoInternalPaths((string) $response->getContent());
        $rollbackLog = $response->json('data.operation.rollback_log');
        $this->assertIsArray($rollbackLog);
        $this->assertSame(['rollback_drop_new_schema', 'rollback_restore_archive'], array_column($rollbackLog, 'step'));

        $record = PackOperationRecord::query()->findOrFail($opId);
        $this->assertSame('rolled_back', $record->status);
        $this->assertNotNull($record->finished_at);
        $this->assertSame(true, $record->preview_report['rollback']['new_pack_data_dropped'] ?? null);
        $this->assertSame($archiveSchema, $record->preview_report['rollback']['archive_schema'] ?? null);
        $this->assertStep($record, 'rollback_drop_new_schema', 'succeeded');
        $this->assertStep($record, 'rollback_restore_archive', 'succeeded');

        $audit = $this->lastLog('pack.switch.rollback');
        $this->assertSame('success', $audit->result);
        $this->assertSame($requester->id, $audit->actor_id);
        $this->assertSame('rolled_back', $audit->after_json['status'] ?? null);

        $this->assertMoldIntact($tenant, $rowId);
        $this->assertNoArchiveSchemas((int) $tenant->id);
        $this->assertFalse($this->tableExists('tenant_'.$tenant->id, SqlNaming::physicalTable('text_order')));
        $this->assertSame(0, TenantPackBinding::query()->where('tenant_id', $tenant->id)->where('pack_id', 'TEXT')->count());
        $this->assertSame(0, PackInstalledAsset::query()->where('tenant_id', $tenant->id)->where('pack_id', 'TEXT')->count());
        $this->assertSame(0, PackInstalledDefinition::query()->where('tenant_id', $tenant->id)->where('pack_id', 'TEXT')->count());
        $this->assertSame(0, SysRole::query()->where('tenant_id', $tenant->id)->where('pack_id', 'TEXT')->count());
        $restored = TenantPackBinding::query()->findOrFail($oldBindingId);
        $this->assertSame('active', $restored->binding_status);
        $this->assertNull($restored->archived_at);
        $this->assertSame('tenant_'.$tenant->id, $restored->schema_name);

        $this->asUser($requester)->postJson($base.'/rollback')
            ->assertStatus(409)->assertJsonPath('code', 'PACK_ROLLBACK_NOT_ALLOWED');
        $deniedRollback = $this->lastLog('pack.switch.rollback');
        $this->assertSame('denied', $deniedRollback->result);
        $this->assertSame('status_rolled_back', $deniedRollback->reason);

        $otherTenant = $this->wizardTenant(['status' => 'active']);
        $this->asUser($requester)->postJson(
            "/api/v1/admin/tenants/{$otherTenant->id}/pack-switch/{$opId}/rollback",
        )->assertStatus(404)->assertJsonPath('code', 'PACK_NOT_FOUND');
        $this->assertMoldIntact($tenant, $rowId);
    }

    public function test_rollback_with_missing_archive_fails_without_touching_active_target(): void
    {
        [$tenant] = $this->activeMoldTenant();
        $this->publishTextFixture();
        $this->insertMoldRow((int) $tenant->id, 'MOLD-A-1', 'Missing Archive Mold');
        $requester = $this->platformAdmin();
        $approver = $this->platformAdmin();
        $owner = $this->switchOwnerUser($tenant);
        $operation = $this->fullSwitchToText($tenant, $requester, $owner, $approver, 'rollback-missing-archive');
        $opId = (int) $operation->id;
        $archiveSchema = (string) $this->archivedBinding($tenant)->schema_name;
        DB::statement('drop schema "'.$archiveSchema.'" cascade');

        $this->asUser($requester)->postJson(
            "/api/v1/admin/tenants/{$tenant->id}/pack-switch/{$opId}/rollback",
        )->assertStatus(404)->assertJsonPath('code', 'PACK_ARCHIVE_NOT_FOUND');

        $tenant->refresh();
        $this->assertSame('active', $tenant->status);
        $this->assertSame('TEXT', $tenant->current_pack_id);
        $this->assertTrue($this->tableExists('tenant_'.$tenant->id, SqlNaming::physicalTable('text_order')));
        $this->assertSame(1, TenantPackBinding::query()->where('tenant_id', $tenant->id)->where('binding_status', 'active')->where('pack_id', 'TEXT')->count());
        $this->assertSame('succeeded', PackOperationRecord::query()->findOrFail($opId)->status);
    }

    private function advanceToArchive(
        SysTenant $tenant,
        SysUser $requester,
        SysUser $owner,
        SysUser $approver,
        string $key,
    ): int {
        $switches = $this->app->make(PackSwitchService::class);
        $created = $switches->create((int) $tenant->id, [
            'target_pack_id' => 'TEXT',
            'target_version' => '1.0.0',
            'idempotency_key' => $key,
            'reason' => 'rollback test',
        ], (int) $requester->id);
        $opId = (int) $created['record']->id;
        $switches->impact((int) $tenant->id, $opId, (int) $requester->id);
        $switches->approve($owner, (int) $tenant->id, $opId);
        $switches->approve($approver, (int) $tenant->id, $opId);
        $switches->freeze((int) $tenant->id, $opId, (int) $requester->id);
        $switches->snapshot((int) $tenant->id, $opId, (int) $requester->id);
        $switches->archive((int) $tenant->id, $opId, (int) $requester->id);

        return $opId;
    }

    private function assertMoldIntact(SysTenant $tenant, int $rowId): void
    {
        $tenant->refresh();
        $this->assertSame('active', $tenant->status);
        $this->assertSame('MOLD', $tenant->current_pack_id);
        $this->assertSame('1.0.0', $tenant->current_pack_version);

        $binding = TenantPackBinding::query()
            ->where('tenant_id', $tenant->id)
            ->where('pack_id', 'MOLD')
            ->orderByDesc('id')
            ->firstOrFail();
        $this->assertSame('active', $binding->binding_status);
        $this->assertSame('tenant_'.$tenant->id, $binding->schema_name);
        $this->assertNull($binding->archived_at);
        $config = is_array($binding->config_snapshot) ? $binding->config_snapshot : [];
        $this->assertArrayNotHasKey('archive_schema', $config);

        $table = SqlNaming::physicalTable('mold_project');
        $row = DB::selectOne(
            'select id, mold_no from "tenant_'.$tenant->id.'"."'.$table.'" where id = ?',
            [$rowId],
        );
        $this->assertNotNull($row);
        $this->assertSame($rowId, (int) ($row->id ?? 0));
    }

    private function assertNoArchiveSchemas(int $tenantId): void
    {
        $rows = DB::select('select nspname from pg_catalog.pg_namespace where nspname like ?', ['archive_'.$tenantId.'_%']);
        $this->assertSame([], $rows);
    }

    private function assertStep(PackOperationRecord $record, string $step, string $status): void
    {
        $log = is_array($record->migration_log) ? $record->migration_log : [];
        foreach ($log as $entry) {
            if (is_array($entry) && ($entry['step'] ?? null) === $step && ($entry['status'] ?? null) === $status) {
                $this->assertSame($step, $entry['step']);
                $this->assertSame($status, $entry['status']);

                return;
            }
        }
        $this->fail("Missing migration_log step [{$step}] status [{$status}].");
    }

    private function tableExists(string $schema, string $table): bool
    {
        $row = DB::selectOne(
            'select 1 as found from pg_catalog.pg_tables where schemaname = ? and tablename = ?',
            [$schema, $table],
        );

        return $row !== null;
    }
}
