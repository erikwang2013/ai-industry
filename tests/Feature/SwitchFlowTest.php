<?php

namespace Tests\Feature;

use App\Domain\Auth\Rbac\RolePermissionMatcher;
use App\Domain\Config\ConfigService;
use App\Domain\Pack\PackSnapshotService;
use App\Domain\Pack\SqlNaming;
use App\Models\ApprovalRecord;
use App\Models\Attachment;
use App\Models\OperationLog;
use App\Models\PackInstalledAsset;
use App\Models\PackOperationRecord;
use App\Models\PackRegistry;
use App\Models\PackSnapshot;
use App\Models\SysConfig;
use App\Models\SysTenant;
use App\Models\TenantPackBinding;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\SwitchFixtures;
use Tests\TestCase;

class SwitchFlowTest extends TestCase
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

    public function test_full_switch_flow_sw1_to_sw10_mold_to_text(): void
    {
        [$tenant] = $this->activeMoldTenant();
        $this->publishTextFixture();
        $moldRowId = $this->insertMoldRow((int) $tenant->id, 'MOLD-SW-1', 'Legacy Mold');
        $attachment = $this->makeAttachment($tenant);
        $requester = $this->platformAdmin();
        $approver = $this->platformAdmin();
        $owner = $this->switchOwnerUser($tenant);
        $operator = $this->operatorUser($tenant);
        $otherTenant = $this->wizardTenant(['status' => 'active']);
        $otherAdmin = $this->systemAdmin($otherTenant);
        $base = "/api/v1/admin/tenants/{$tenant->id}/pack-switch";

        $this->postJson($base, ['target_pack_id' => 'TEXT', 'idempotency_key' => 'k'])->assertStatus(401);
        $this->asUser($operator)->postJson($base, [
            'target_pack_id' => 'TEXT',
            'idempotency_key' => 'op-denied',
        ])->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $denied = OperationLog::query()->where('action', 'access')->where('result', 'denied')->orderByDesc('id')->firstOrFail();
        $this->assertSame($operator->id, $denied->actor_id);
        $this->asUser($otherAdmin)->postJson($base, [
            'target_pack_id' => 'TEXT',
            'idempotency_key' => 'op-other',
        ])->assertStatus(404)->assertJsonPath('code', 'PACK_NOT_FOUND');

        $create = $this->asUser($requester)->postJson($base, [
            'target_pack_id' => 'TEXT',
            'target_version' => '1.0.0',
            'reason' => 'controlled switch to textile',
            'idempotency_key' => 'switch-flow-1',
        ]);
        $create->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.from_pack_id', 'MOLD')
            ->assertJsonPath('data.from_version', '1.0.0')
            ->assertJsonPath('data.to_pack_id', 'TEXT')
            ->assertJsonPath('data.to_version', '1.0.0')
            ->assertJsonPath('data.approval_required', true)
            ->assertJsonPath('data.replayed', false)
            ->assertJsonPath('data.idempotency_key', 'switch-flow-1');
        $opId = (int) $create->json('data.operation_id');
        $this->assertGreaterThan(0, $opId);
        $this->assertNoInternalPaths((string) $create->getContent());
        $this->lastLog('pack.switch.create');

        $replay = $this->asUser($requester)->postJson($base, [
            'target_pack_id' => 'TEXT',
            'target_version' => '1.0.0',
            'idempotency_key' => 'switch-flow-1',
        ])->assertOk()->assertJsonPath('data.replayed', true)->assertJsonPath('data.operation_id', $opId);
        $this->assertSame(1, PackOperationRecord::query()->where('idempotency_key', 'switch-flow-1')->count());
        $this->assertSame('pending', $replay->json('data.status'));

        $beforeCounts = $this->businessCounts();
        $impact = $this->asUser($owner)->getJson($base."/{$opId}/impact");
        $impact->assertOk()
            ->assertJsonPath('data.operation_id', $opId)
            ->assertJsonPath('data.tenant_id', $tenant->id)
            ->assertJsonPath('data.from.pack_id', 'MOLD')
            ->assertJsonPath('data.to.pack_id', 'TEXT')
            ->assertJsonPath('data.compatible', true)
            ->assertJsonPath('data.old_schema.schema', 'tenant_'.$tenant->id)
            ->assertJsonPath('data.old_schema.exists', true)
            ->assertJsonPath('data.old_schema.total_rows', 1)
            ->assertJsonPath('data.old_schema.in_progress_records', 1)
            ->assertJsonPath('data.attachments.count', 1)
            ->assertJsonPath('data.retention.days', 180)
            ->assertJsonPath('data.retention.default_days', 180)
            ->assertJsonPath('data.mapping.skipped.0.scope', 'business_data')
            ->assertJsonPath('data.mapping.applied', [])
            ->assertJsonPath('data.mapping.status', 'planned');
        $this->assertGreaterThanOrEqual(1, (int) $impact->json('data.to.resources.tables'));
        $this->assertContains('tenant_will_be_frozen_during_switch', $impact->json('data.risks'));
        $this->assertNoInternalPaths((string) $impact->getContent());
        $this->lastLog('pack.switch.preview');
        $this->assertSame($beforeCounts, $this->businessCounts());
        $this->assertSame(0, PackSnapshot::query()->count());
        $this->assertSame('pending', PackOperationRecord::query()->findOrFail($opId)->status);

        $this->asUser($operator)->postJson($base."/{$opId}/approve")->assertStatus(403)
            ->assertJsonPath('code', 'PACK_SWITCH_APPROVAL_REQUIRED');
        $this->assertSame('not_authorized_approver', $this->lastLog('pack.switch.approve')->reason);

        $this->asUser($requester)->postJson($base."/{$opId}/approve", ['comment' => 'self'])
            ->assertStatus(403)->assertJsonPath('code', 'PACK_SWITCH_APPROVAL_REQUIRED');
        $selfLog = $this->lastLog('pack.switch.approve');
        $this->assertSame('denied', $selfLog->result);
        $this->assertSame('self_approval_forbidden', $selfLog->reason);
        $this->assertSame(0, ApprovalRecord::query()->count());

        $this->asUser($owner)->postJson($base."/{$opId}/approve", ['comment' => 'owner ok'])
            ->assertOk()
            ->assertJsonPath('data.role', 'tenant_owner')
            ->assertJsonPath('data.approved', false)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.remaining_roles', ['platform_admin']);

        $this->asUser($approver)->postJson($base."/{$opId}/approve", ['comment' => 'platform ok'])
            ->assertOk()
            ->assertJsonPath('data.role', 'platform_admin')
            ->assertJsonPath('data.approved', true)
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.remaining_roles', []);
        $approvedRecord = PackOperationRecord::query()->findOrFail($opId);
        $this->assertSame('approved', $approvedRecord->status);
        $this->assertNotNull($approvedRecord->approval_id);
        $b11 = ApprovalRecord::query()->where('business_type', 'pack_switch')->where('business_id', $opId)->get();
        $this->assertCount(2, $b11);
        $this->assertCount(2, $b11->pluck('approver_id')->unique());
        $this->lastLog('pack.switch.approve');

        $this->asUser($requester)->postJson($base, [
            'target_pack_id' => 'TEXT',
            'idempotency_key' => 'switch-flow-1',
        ])->assertStatus(409)->assertJsonPath('code', 'IDEMPOTENCY_IN_PROGRESS');

        $freeze = $this->asUser($requester)->postJson($base."/{$opId}/freeze");
        $freeze->assertOk()
            ->assertJsonPath('data.status', 'running')
            ->assertJsonPath('data.operation.status', 'running');
        $this->assertSame('frozen', SysTenant::query()->findOrFail($tenant->id)->status);
        $oldBinding = TenantPackBinding::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame('frozen', $oldBinding->binding_status);
        $this->assertContains('freeze', $this->stepNames($opId));
        $this->lastLog('pack.switch.freeze');

        $this->asUser($owner)->postJson($base."/{$opId}/freeze")
            ->assertStatus(423)->assertJsonPath('code', 'TENANT_FROZEN');

        $this->asUser($requester)->postJson($base."/{$opId}/freeze")->assertOk()
            ->assertJsonPath('data.status', 'running');
        $this->assertSame(1, count(array_filter($this->stepNames($opId), static fn (string $s): bool => $s === 'freeze')));

        $snapshot = $this->asUser($requester)->postJson($base."/{$opId}/snapshot");
        $snapshot->assertOk()->assertJsonPath('data.status', 'running');
        $snapshotPath = $snapshot->json('data.rollback_point');
        $this->assertIsString($snapshotPath);
        $this->assertNotSame('', $snapshotPath);
        $this->assertNoInternalPaths((string) $snapshot->getContent());
        $snapRow = PackSnapshot::query()->where('tenant_id', $tenant->id)->where('operation_id', $opId)->firstOrFail();
        $this->assertSame($snapshotPath, $snapRow->storage_path);
        $this->assertTrue($this->app->make(PackSnapshotService::class)->verify($snapRow));
        $this->assertTrue(Storage::disk('local')->exists($snapRow->storage_path));
        $report = PackOperationRecord::query()->findOrFail($opId)->preview_report;
        $this->assertSame(true, $report['snapshot']['verified'] ?? null);
        $this->assertSame(1, $report['snapshot']['attachment_count'] ?? null);
        $this->assertSame($attachment->id, $report['snapshot']['attachments'][0]['id'] ?? null);
        $this->assertSame('Legacy proof.pdf', $report['snapshot']['attachments'][0]['filename'] ?? null);
        $this->assertSame(180, $report['snapshot']['retention_days'] ?? null);
        $this->assertNotNull($report['snapshot']['expires_at'] ?? null);
        $this->lastLog('pack.switch.snapshot');

        $archive = $this->asUser($requester)->postJson($base."/{$opId}/archive");
        $archive->assertOk()->assertJsonPath('data.status', 'running');
        $this->assertFalse($this->schemaExists('tenant_'.$tenant->id));
        $archivedBinding = TenantPackBinding::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $archiveSchema = (string) $archivedBinding->schema_name;
        $this->assertMatchesRegularExpression('/^archive_'.$tenant->id.'_\d{8}T\d{6}Z$/', $archiveSchema);
        $this->assertTrue($this->schemaExists($archiveSchema));
        $this->assertSame('archived', $archivedBinding->binding_status);
        $this->assertNotNull($archivedBinding->archived_at);
        $this->assertSame($archiveSchema, $archivedBinding->config_snapshot['archive_schema'] ?? null);
        $this->assertSame(180, $archivedBinding->config_snapshot['archive_retention_days'] ?? null);
        $this->assertSame($opId, $archivedBinding->config_snapshot['archive_operation_id'] ?? null);
        $retention = $this->app->make(ConfigService::class)->get((int) $tenant->id, 'retention.archive_days', 'MOLD');
        $this->assertSame(180, $retention);
        $this->assertSame(1, SysConfig::query()->where('tenant_id', $tenant->id)->where('config_key', 'retention.archive_days')->count());
        $archiveReport = PackOperationRecord::query()->findOrFail($opId)->preview_report;
        $this->assertSame($archiveSchema, $archiveReport['archive']['schema'] ?? null);
        $this->assertSame('archive_reader', $archiveReport['archive']['read_only_role'] ?? null);
        $this->lastLog('pack.switch.archive');
        $this->assertArchiveReadOnly($archiveSchema, (int) $tenant->id, SqlNaming::physicalTable('mold_project'), $moldRowId);

        $this->asUser($requester)->postJson($base."/{$opId}/mapping-preview")
            ->assertOk()
            ->assertJsonPath('data.operation_id', $opId)
            ->assertJsonPath('data.mapping.status', 'planned')
            ->assertJsonPath('data.mapping.skipped.0.scope', 'business_data')
            ->assertJsonPath('data.mapping.applied', []);
        $this->lastLog('pack.switch.mapping_preview');

        $install = $this->asUser($requester)->postJson($base."/{$opId}/install");
        $install->assertOk()->assertJsonPath('data.status', 'running');
        $newBinding = TenantPackBinding::query()
            ->where('tenant_id', $tenant->id)
            ->where('pack_id', 'TEXT')
            ->firstOrFail();
        $this->assertSame('installing', $newBinding->binding_status);
        $this->assertSame('tenant_'.$tenant->id, $newBinding->schema_name);
        $this->assertTrue($this->schemaExists('tenant_'.$tenant->id));
        $this->assertTrue($this->tableExists('tenant_'.$tenant->id, SqlNaming::physicalTable('text_order')));
        $this->assertSame('archived', $archivedBinding->refresh()->binding_status);
        $this->assertTrue($this->schemaExists($archiveSchema));
        $textAssets = PackInstalledAsset::query()->where('tenant_id', $tenant->id)->where('pack_id', 'TEXT')->count();
        $this->assertGreaterThan(0, $textAssets);
        $this->lastLog('pack.switch.install');
        $installAgain = $this->asUser($requester)->postJson($base."/{$opId}/install")->assertOk();
        $this->assertSame($newBinding->id, $installAgain->json('data.operation.preview_report.install.binding_id'));
        $this->assertSame(1, TenantPackBinding::query()->where('tenant_id', $tenant->id)->where('pack_id', 'TEXT')->count());

        $mapping = $this->asUser($requester)->postJson($base."/{$opId}/mapping", [
            'mapping' => [
                'fields' => ['mold_project.mold_no' => 'text_order.order_no'],
                'manual_review' => ['legacy rows reviewed manually'],
                'notes' => 'explicit switch mapping',
            ],
        ]);
        $mapping->assertOk()
            ->assertJsonPath('data.mapping.status', 'completed_with_manual_review')
            ->assertJsonPath('data.mapping.skipped.0.scope', 'business_data')
            ->assertJsonPath('data.mapping.applied', []);
        $this->assertContains('mold_project.mold_no', array_column($mapping->json('data.mapping.field_mappings.explicit') ?? [], 'source'));
        $this->assertContains('legacy rows reviewed manually', $mapping->json('data.mapping.manual_review') ?? []);
        $mappingLog = $this->lastLog('pack.switch.mapping');
        $this->assertSame(false, $mappingLog->after_json['business_data_mutated'] ?? null);
        $this->assertSame($archiveSchema, TenantPackBinding::query()->where('tenant_id', $tenant->id)->where('binding_status', 'archived')->value('schema_name'));

        $activate = $this->asUser($requester)->postJson($base."/{$opId}/activate");
        $activate->assertOk()
            ->assertJsonPath('data.status', 'succeeded')
            ->assertJsonPath('data.operation.status', 'succeeded');
        $this->assertSame('active', $newBinding->refresh()->binding_status);
        $this->assertNotNull($newBinding->activated_at);
        $tenant->refresh();
        $this->assertSame('active', $tenant->status);
        $this->assertSame('TEXT', $tenant->current_pack_id);
        $this->assertSame('1.0.0', $tenant->current_pack_version);
        $this->assertSame('archived', $archivedBinding->refresh()->binding_status);
        $this->assertTrue($this->schemaExists($archiveSchema));
        $this->assertFalse($this->tableExists('tenant_'.$tenant->id, SqlNaming::physicalTable('mold_project')));
        $this->lastLog('pack.switch.activate');
        $steps = $this->stepNames($opId);
        foreach (['create', 'freeze', 'snapshot', 'archive', 'install', 'activate'] as $step) {
            $this->assertContains($step, $steps);
        }
        $record = PackOperationRecord::query()->findOrFail($opId);
        $this->assertSame('succeeded', $record->status);
        $this->assertNotNull($record->finished_at);
        $this->assertNotNull($record->rollback_point);
        $this->assertNoInternalPaths(json_encode($record->preview_report, JSON_THROW_ON_ERROR));

        $this->asUser($owner)->postJson($base."/{$opId}/freeze")->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');

        $opView = $this->asUser($requester)->getJson("/api/v1/admin/pack-operations/{$opId}");
        $opView->assertOk()
            ->assertJsonPath('data.op_type', 'switch')
            ->assertJsonPath('data.status', 'succeeded')
            ->assertJsonPath('data.rollback_log', []);
        $health = $this->asUser($requester)->getJson("/api/v1/admin/pack-operations/{$opId}/health");
        $health->assertOk()
            ->assertJsonPath('data.ok', true)
            ->assertJsonPath('data.pack_id', 'TEXT')
            ->assertJsonPath('data.binding_status', 'active');

        $newTableCount = DB::selectOne('select count(*) as c from "tenant_'.$tenant->id.'"."'.SqlNaming::physicalTable('text_order').'"');
        $this->assertSame(0, (int) ($newTableCount->c ?? 0));
        $archivedRows = DB::selectOne('select count(*) as c from "'.$archiveSchema.'"."'.SqlNaming::physicalTable('mold_project').'"');
        $this->assertSame(1, (int) ($archivedRows->c ?? 0));
    }

    public function test_sw1_validation_same_pack_idempotency_conflict_and_reject(): void
    {
        [$tenant] = $this->activeMoldTenant();
        $this->publishTextFixture();
        $requester = $this->platformAdmin();
        $owner = $this->switchOwnerUser($tenant);
        $operator = $this->operatorUser($tenant);
        $base = "/api/v1/admin/tenants/{$tenant->id}/pack-switch";

        $this->asUser($requester)->postJson($base, ['target_pack_id' => 'TEXT'])
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->asUser($requester)->postJson($base, [
            'target_pack_id' => 'MOLD',
            'idempotency_key' => 'same-pack',
        ])->assertStatus(422)->assertJsonPath('code', 'PACK_SWITCH_NOT_ALLOWED');
        $this->asUser($requester)->postJson($base, [
            'target_pack_id' => 'NOPE',
            'idempotency_key' => 'unknown-pack',
        ])->assertStatus(404)->assertJsonPath('code', 'PACK_NOT_FOUND');
        $this->asUser($requester)->postJson($base, [
            'target_pack_id' => 'TEXT',
            'target_version' => '9.9.9',
            'idempotency_key' => 'unknown-version',
        ])->assertStatus(404)->assertJsonPath('code', 'PACK_NOT_FOUND');
        $this->asUser($requester)->postJson($base, [
            'target_pack_id' => 'TEXT',
            'idempotency_key' => 'bad-mapping',
            'mapping' => ['fields' => ['not-an-object']],
        ])->assertStatus(422)->assertJsonPath('code', 'PACK_MAPPING_INVALID');
        $this->asUser($requester)->postJson('/api/v1/admin/tenants/999999/pack-switch', [
            'target_pack_id' => 'TEXT',
            'idempotency_key' => 'missing-tenant',
        ])->assertStatus(404)->assertJsonPath('code', 'PACK_NOT_FOUND');

        $draftRegistry = PackRegistry::query()->where('pack_id', 'TEXT')->firstOrFail();
        PackRegistry::create([
            'pack_id' => 'TEXT',
            'version' => '0.9.0',
            'name' => 'Draft TEXT',
            'core_version_range' => $draftRegistry->core_version_range,
            'manifest' => $draftRegistry->manifest,
            'manifest_checksum' => $draftRegistry->manifest_checksum,
            'signature' => null,
            'status' => 'draft',
            'counts' => $draftRegistry->counts,
            'published_at' => null,
        ]);
        $this->asUser($requester)->postJson($base, [
            'target_pack_id' => 'TEXT',
            'target_version' => '0.9.0',
            'idempotency_key' => 'draft-target',
        ])->assertStatus(404)->assertJsonPath('code', 'PACK_NOT_FOUND');

        $incompatible = PackRegistry::query()->where('pack_id', 'TEXT')->where('version', '1.0.0')->firstOrFail();
        $originalRange = $incompatible->core_version_range;
        $incompatible->core_version_range = '>=99.0.0';
        $incompatible->save();
        $this->asUser($requester)->postJson($base, [
            'target_pack_id' => 'TEXT',
            'target_version' => '1.0.0',
            'idempotency_key' => 'incompatible',
        ])->assertStatus(422)->assertJsonPath('code', 'PACK_INCOMPATIBLE');
        $incompatible->core_version_range = $originalRange;
        $incompatible->save();

        $created = $this->asUser($requester)->postJson($base, [
            'target_pack_id' => 'TEXT',
            'target_version' => '1.0.0',
            'idempotency_key' => 'switch-conflict-key',
        ])->assertOk();
        $opId = (int) $created->json('data.operation_id');

        $this->asUser($requester)->postJson($base, [
            'target_pack_id' => 'TEXT',
            'idempotency_key' => 'switch-second-unfinished',
        ])->assertStatus(409)->assertJsonPath('code', 'PACK_SWITCH_NOT_ALLOWED');

        $this->asUser($requester)->postJson($base, [
            'target_pack_id' => 'TEXT',
            'target_version' => '1.0.0',
            'idempotency_key' => 'switch-conflict-key',
        ])->assertOk()->assertJsonPath('data.replayed', true)->assertJsonPath('data.operation_id', $opId);

        $this->asUser($requester)->postJson($base."/{$opId}/freeze")
            ->assertStatus(403)->assertJsonPath('code', 'PACK_SWITCH_APPROVAL_REQUIRED');

        $this->asUser($operator)->postJson($base."/{$opId}/reject")->assertStatus(403)
            ->assertJsonPath('code', 'PACK_SWITCH_APPROVAL_REQUIRED');
        $reject = $this->asUser($owner)->postJson($base."/{$opId}/reject", ['comment' => 'not ready']);
        $reject->assertOk()
            ->assertJsonPath('data.rejected', true)
            ->assertJsonPath('data.approved', false)
            ->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.remaining_roles', []);
        $record = PackOperationRecord::query()->findOrFail($opId);
        $this->assertSame('failed', $record->status);
        $this->assertNotNull($record->error_message);
        $this->assertNotNull($record->finished_at);
        $this->lastLog('pack.switch.reject');

        $this->asUser($owner)->postJson($base."/{$opId}/approve")
            ->assertStatus(409)->assertJsonPath('code', 'PACK_SWITCH_NOT_ALLOWED');
        $this->asUser($requester)->postJson($base."/{$opId}/freeze")
            ->assertStatus(409)->assertJsonPath('code', 'PACK_SWITCH_NOT_ALLOWED');
        $this->asUser($requester)->postJson($base, [
            'target_pack_id' => 'TEXT',
            'idempotency_key' => 'conflicting-target-key',
        ])->assertOk();
        $this->asUser($requester)->postJson($base, [
            'target_pack_id' => 'MOLD',
            'idempotency_key' => 'switch-conflict-key',
        ])->assertStatus(409)->assertJsonPath('code', 'IDEMPOTENCY_CONFLICT');
        $this->asUser($requester)->postJson($base, [
            'target_pack_id' => 'TEXT',
            'target_version' => '1.0.0',
            'idempotency_key' => 'switch-conflict-key',
        ])->assertOk()->assertJsonPath('data.replayed', true)->assertJsonPath('data.status', 'failed');
    }

    public function test_sw3_dual_approval_roles_duplicate_and_self_approval_boundaries(): void
    {
        [$tenant] = $this->activeMoldTenant();
        $this->publishTextFixture();
        $requester = $this->platformAdmin();
        $approver = $this->platformAdmin();
        [$owner1, $ownerRole] = $this->makeUserWithRole($tenant, 'system_admin', [
            'role_code' => RolePermissionMatcher::BASE_TENANT_OWNER,
        ]);
        $owner2 = $this->makeUser($tenant);
        $this->assignRole($owner2, $ownerRole);
        $otherTenant = $this->wizardTenant(['status' => 'active']);
        $otherOwner = $this->switchOwnerUser($otherTenant);
        $base = "/api/v1/admin/tenants/{$tenant->id}/pack-switch";

        $opId = (int) $this->asUser($requester)->postJson($base, [
            'target_pack_id' => 'TEXT',
            'idempotency_key' => 'approval-roles',
        ])->assertOk()->json('data.operation_id');

        $this->asUser($otherOwner)->postJson($base."/{$opId}/approve")
            ->assertStatus(404)->assertJsonPath('code', 'PACK_NOT_FOUND');

        $first = $this->asUser($owner1)->postJson($base."/{$opId}/approve", ['comment' => 'owner approve']);
        $first->assertOk()
            ->assertJsonPath('data.role', 'tenant_owner')
            ->assertJsonPath('data.approved', false)
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.remaining_roles', ['platform_admin']);
        $approvalId = (int) $first->json('data.approval_id');

        $again = $this->asUser($owner1)->postJson($base."/{$opId}/approve");
        $again->assertOk()
            ->assertJsonPath('data.approved', false)
            ->assertJsonPath('data.approval_id', $approvalId);
        $this->assertSame(1, ApprovalRecord::query()->where('business_type', 'pack_switch')->where('business_id', $opId)->count());

        $this->asUser($owner2)->postJson($base."/{$opId}/approve")
            ->assertStatus(409)->assertJsonPath('code', 'PACK_SWITCH_NOT_ALLOWED');
        $this->assertSame('role_already_approved', $this->lastLog('pack.switch.approve')->reason);

        $platformRole = $this->makeRole($tenant, 'system_admin', [
            'role_code' => RolePermissionMatcher::BASE_PLATFORM_ADMIN,
        ]);
        $this->assignRole($owner1, $platformRole);
        $this->asUser($owner1)->postJson($base."/{$opId}/approve")
            ->assertStatus(409)->assertJsonPath('code', 'PACK_SWITCH_APPROVAL_REQUIRED');
        $this->assertSame('duplicate_approver', $this->lastLog('pack.switch.approve')->reason);

        $final = $this->asUser($approver)->postJson($base."/{$opId}/approve", ['comment' => 'platform approve']);
        $final->assertOk()
            ->assertJsonPath('data.role', 'platform_admin')
            ->assertJsonPath('data.approved', true)
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.remaining_roles', []);
        $this->assertSame('approved', PackOperationRecord::query()->findOrFail($opId)->status);
        $rows = ApprovalRecord::query()->where('business_type', 'pack_switch')->where('business_id', $opId)->get();
        $this->assertCount(2, $rows);
        $this->assertSame(2, $rows->pluck('approver_id')->unique()->count());

        $this->asUser($approver)->postJson($base."/{$opId}/approve")
            ->assertOk()->assertJsonPath('data.approved', true)->assertJsonPath('data.status', 'approved');
        $this->assertSame(2, ApprovalRecord::query()->where('business_type', 'pack_switch')->where('business_id', $opId)->count());

        $thirdAdmin = $this->platformAdmin();
        $this->asUser($thirdAdmin)->postJson($base."/{$opId}/approve")
            ->assertStatus(409)->assertJsonPath('code', 'PACK_SWITCH_NOT_ALLOWED');
        $this->assertSame('role_already_approved', $this->lastLog('pack.switch.approve')->reason);
        $this->asUser($thirdAdmin)->postJson($base."/{$opId}/reject")
            ->assertStatus(409)->assertJsonPath('code', 'PACK_SWITCH_NOT_ALLOWED');
        $this->assertSame('status_approved', $this->lastLog('pack.switch.reject')->reason);
    }

    private function makeAttachment(SysTenant $tenant): Attachment
    {
        return Attachment::create([
            'tenant_id' => $tenant->id,
            'business_type' => 'mold_project',
            'business_id' => 1,
            'field_code' => 'attachments',
            'filename' => 'Legacy proof.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => 128,
            'storage_driver' => 'local',
            'storage_path' => 'attachments/legacy-proof.pdf',
            'version' => 1,
            'sha256' => str_repeat('b', 64),
            'sensitivity_level' => 'internal',
            'watermark_flag' => false,
            'uploaded_by' => 1,
            'status' => 'active',
        ]);
    }

    private function schemaExists(string $schema): bool
    {
        return DB::selectOne('select count(*) as c from pg_catalog.pg_namespace where nspname = ?', [$schema]) !== null
            && (int) (DB::selectOne('select count(*) as c from pg_catalog.pg_namespace where nspname = ?', [$schema])->c ?? 0) > 0;
    }

    private function tableExists(string $schema, string $table): bool
    {
        $row = DB::selectOne(
            'select count(*) as c from pg_catalog.pg_class c join pg_catalog.pg_namespace n on n.oid = c.relnamespace where n.nspname = ? and c.relname = ?',
            [$schema, $table],
        );

        return (int) ($row->c ?? 0) > 0;
    }

    /**
     * @return list<string>
     */
    private function stepNames(int $opId): array
    {
        $record = PackOperationRecord::query()->findOrFail($opId);
        $names = [];
        foreach (is_array($record->migration_log) ? $record->migration_log : [] as $entry) {
            if (is_array($entry) && is_string($entry['step'] ?? null)) {
                $names[] = $entry['step'];
            }
        }

        return $names;
    }

    private function assertArchiveReadOnly(string $archiveSchema, int $tenantId, string $table, int $expectedRows): void
    {
        $qualified = '"'.$archiveSchema.'"."'.$table.'"';
        $select = DB::selectOne("select has_table_privilege('archive_reader', ?, 'SELECT') as allowed", [$qualified]);
        $this->assertTrue((bool) ($select->allowed ?? false));
        foreach (['INSERT', 'UPDATE', 'DELETE', 'TRUNCATE'] as $privilege) {
            $row = DB::selectOne("select has_table_privilege('archive_reader', ?, ?) as allowed", [$qualified, $privilege]);
            $this->assertFalse((bool) ($row->allowed ?? false), "archive_reader must not have {$privilege}");
        }

        DB::statement('set role archive_reader');
        try {
            $rows = DB::select('select count(*) as c from "'.$archiveSchema.'"."'.$table.'"');
            $this->assertSame($expectedRows, (int) ($rows[0]->c ?? 0));
            $denied = false;
            try {
                DB::transaction(function () use ($archiveSchema, $table, $tenantId): void {
                    DB::statement(
                        'insert into "'.$archiveSchema.'"."'.$table.'" (tenant_id, mold_no, name, status) values (?, ?, ?, ?)',
                        [$tenantId, 'RO-1', 'read only probe', 'designing'],
                    );
                });
            } catch (QueryException $exception) {
                $denied = str_contains($exception->getMessage(), '42501') || str_contains($exception->getMessage(), 'permission denied');
            }
            $this->assertTrue($denied, 'archive_reader write into archive schema must be denied');
        } finally {
            DB::statement('reset role');
        }
    }
}
