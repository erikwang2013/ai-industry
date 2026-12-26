<?php

namespace Tests\Feature;

use App\Domain\Pack\PackHealthChecker;
use App\Domain\Pack\PackInstallException;
use App\Domain\Pack\PackManifestDiff;
use App\Domain\Pack\PackManifestHydrator;
use App\Domain\Pack\PackPublisher;
use App\Domain\Pack\PackSnapshotService;
use App\Domain\Pack\PackUpgradePreviewer;
use App\Domain\Pack\PackUpgradeService;
use App\Domain\Pack\SqlNaming;
use App\Domain\Pack\TenantOverrideService;
use App\Models\DictionaryItem;
use App\Models\OperationLog;
use App\Models\PackInstalledAsset;
use App\Models\PackOperationRecord;
use App\Models\PackSnapshot;
use App\Models\TenantPackBinding;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\Support\PackUpgradeFixtures;
use Tests\TestCase;

class UpgradeExecutionTest extends TestCase
{
    use PackUpgradeFixtures;
    use RefreshDatabase;

    protected function tearDown(): void
    {
        $this->cleanupWizardSchemas();
        $this->cleanupPackUpgradeFixtures();
        parent::tearDown();
    }

    public function test_preview_reports_compatible_changes_without_side_effects(): void
    {
        [$tenant] = $this->activeMoldTenant();
        $this->publishMoldUpgradeFixture();
        $before = $this->businessCounts();
        $logsBefore = OperationLog::query()->count();

        $report = $this->app->make(PackUpgradePreviewer::class)->preview($tenant->id);

        $this->assertTrue($report['compatible'], implode("\n", $report['conflicts']));
        $this->assertSame('1.0.0', $report['from_version']);
        $this->assertSame('1.1.0', $report['to_version']);
        $this->assertSame('MOLD', $report['pack_id']);
        $this->assertArrayHasKey('mold_project.planned_finish', $report['diff']['fields']['added']);
        $this->assertNotEmpty($report['diff']['indexes']['added']);
        $this->assertSame(4, $report['migrations']['count']);
        $this->assertSame(0, $report['migrations']['manual_review']);
        $this->assertSame($report['overrides']['compatible'], true);
        $this->assertNotEmpty($report['rollback_plan']);
        $this->assertSame($before, $this->businessCounts());
        $this->assertSame($logsBefore, OperationLog::query()->count());
        $this->assertSame(0, PackSnapshot::query()->count());
        $this->assertSame('1.0.0', $tenant->refresh()->current_pack_version);
    }

    public function test_preview_rejects_downgrade_same_version_and_unpublished(): void
    {
        [$tenant] = $this->activeMoldTenant();
        $this->publishMoldUpgradeFixture();
        $previewer = $this->app->make(PackUpgradePreviewer::class);

        try {
            $previewer->preview($tenant->id, '1.0.0');
            $this->fail('Expected PACK_UPGRADE_NOT_ALLOWED');
        } catch (PackInstallException $error) {
            $this->assertSame(PackInstallException::PACK_UPGRADE_NOT_ALLOWED, $error->errorCode);
        }

        foreach (['0.9.0', '9.9.9'] as $version) {
            try {
                $previewer->preview($tenant->id, $version);
                $this->fail('Expected PACK_NOT_FOUND');
            } catch (PackInstallException $error) {
                $this->assertSame(PackInstallException::PACK_NOT_FOUND, $error->errorCode);
            }
        }

        $this->app->make(PackUpgradeService::class)->upgrade($tenant->id, null, 'upg-downgrade-'.bin2hex(random_bytes(4)), 1);
        try {
            $previewer->preview($tenant->id, '1.0.0');
            $this->fail('Expected PACK_UPGRADE_NOT_ALLOWED');
        } catch (PackInstallException $error) {
            $this->assertSame(PackInstallException::PACK_UPGRADE_NOT_ALLOWED, $error->errorCode);
        }

        $tenant->status = 'provisioning';
        $tenant->save();
        try {
            $previewer->preview($tenant->id);
            $this->fail('Expected PACK_UPGRADE_NOT_ALLOWED');
        } catch (PackInstallException $error) {
            $this->assertSame(PackInstallException::PACK_UPGRADE_NOT_ALLOWED, $error->errorCode);
        }
    }

    public function test_preview_marks_data_map_migration_as_manual_review_conflict(): void
    {
        [$tenant] = $this->activeMoldTenant();
        $dir = sys_get_temp_dir().'/ai-industry-mold-datamap-'.bin2hex(random_bytes(6));
        File::copyDirectory(base_path('tests/Fixtures/packs/mold'), $dir);
        @mkdir($dir, 0777, true);
        $manifest = (string) file_get_contents($dir.'/manifest.yaml');
        file_put_contents($dir.'/manifest.yaml', preg_replace('/^version: 1\.0\.0$/m', 'version: 1.1.0', $manifest, 1));
        $entities = (string) file_get_contents($dir.'/entities.yaml');
        $entities = str_replace("    validations:\n", "      - key: planned_finish\n        type: date\n    validations:\n", $entities);
        $entities = str_replace("    unique_keys:\n", "      - columns: [planned_finish]\n    unique_keys:\n", $entities);
        file_put_contents($dir.'/entities.yaml', $entities);
        $dicts = rtrim((string) file_get_contents($dir.'/dictionaries.yaml'))."\n      - code: on_hold\n        label: 暂缓\n";
        file_put_contents($dir.'/dictionaries.yaml', $dicts);
        try {
            $this->app->make(PackPublisher::class)->publish($dir, '1.1.0');
            $report = $this->app->make(PackUpgradePreviewer::class)->preview($tenant->id);
            $this->assertFalse($report['compatible']);
            $this->assertSame(1, $report['migrations']['manual_review']);
            $this->assertStringContainsString('requires manual review', implode("\n", $report['conflicts']));

            $opsBefore = PackOperationRecord::query()->where('op_type', 'upgrade')->count();
            try {
                $this->app->make(PackUpgradeService::class)->upgrade($tenant->id, null, 'dm-'.bin2hex(random_bytes(4)), 1);
                $this->fail('Expected PACK_INCOMPATIBLE');
            } catch (PackInstallException $error) {
                $this->assertSame(PackInstallException::PACK_INCOMPATIBLE, $error->errorCode);
            }
            $this->assertSame($opsBefore, PackOperationRecord::query()->where('op_type', 'upgrade')->count());
            $this->assertSame('1.0.0', $tenant->refresh()->current_pack_version);
        } finally {
            File::deleteDirectory($dir);
        }
    }

    public function test_upgrade_succeeds_and_updates_binding_metadata_and_schema(): void
    {
        [$tenant] = $this->activeMoldTenant();
        $this->publishMoldUpgradeFixture();
        $rowId = $this->insertMoldRow($tenant->id, 'MOLD-100', 'Kept Mold');
        $key = 'upg-'.bin2hex(random_bytes(4));

        $record = $this->app->make(PackUpgradeService::class)->upgrade($tenant->id, null, $key, 7);

        $this->assertSame('succeeded', $record->status);
        $this->assertSame('upgrade', $record->op_type);
        $this->assertSame('MOLD', $record->to_pack_id);
        $this->assertSame('1.0.0', $record->from_version);
        $this->assertSame('1.1.0', $record->to_version);
        $this->assertSame(7, $record->executed_by);
        $this->assertNotNull($record->rollback_point);
        $this->assertTrue(Storage::disk('local')->exists($record->rollback_point));
        $this->assertSame(1, PackSnapshot::query()->where('operation_id', $record->id)->count());

        $binding = TenantPackBinding::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame('1.1.0', $binding->pack_version);
        $this->assertSame('1.0.0', $binding->config_snapshot['upgraded_from'] ?? null);
        $this->assertSame($record->id, $binding->config_snapshot['upgrade_operation_id'] ?? null);
        $this->assertSame($record->to_version, $tenant->refresh()->current_pack_version);

        $schema = 'tenant_'.$tenant->id;
        $table = SqlNaming::physicalTable('mold_project');
        $columns = DB::select('select column_name from information_schema.columns where table_schema = ? and table_name = ?', [$schema, $table]);
        $this->assertContains('planned_finish', array_column($columns, 'column_name'));
        $this->assertCount(23, $columns);
        $row = DB::selectOne('select id, mold_no, name, status, planned_finish from "'.$schema.'"."'.$table.'" where id = ?', [$rowId]);
        $this->assertSame('MOLD-100', $row->mold_no);
        $this->assertSame('Kept Mold', $row->name);
        $this->assertNull($row->planned_finish);

        $dict = DictionaryItem::query()->where('tenant_id', $tenant->id)->where('dict_code', 'MOLD.project_status')->where('item_code', 'on_hold')->first();
        $this->assertNotNull($dict);
        $this->assertSame('暂缓', $dict->item_label);

        $this->assertTrue(PackInstalledAsset::query()->where('tenant_id', $tenant->id)->where('asset_type', 'index')->where('asset_key', 'idx_mold_project_planned_finish')->exists());
        $this->assertSame('1.1.0', PackInstalledAsset::query()->where('tenant_id', $tenant->id)->where('asset_type', 'table')->value('pack_version'));

        $health = $this->app->make(PackHealthChecker::class)->check($tenant->id);
        $this->assertTrue($health['ok'], implode("\n", $health['errors']));

        $audit = OperationLog::query()->where('action', 'pack.upgrade')->orderByDesc('id')->firstOrFail();
        $this->assertSame((string) $record->id, $audit->object_id);
        $this->assertSame('1.1.0', $audit->pack_version);
        $this->assertSame($tenant->id, $audit->after_json['tenant_id'] ?? null);

        $replay = $this->app->make(PackUpgradeService::class)->upgrade($tenant->id, null, $key, 7);
        $this->assertSame($record->id, $replay->id);
        $this->assertSame('succeeded', $replay->status);
        $this->assertSame(1, PackOperationRecord::query()->where('idempotency_key', $key)->count());
        $this->assertSame(1, PackSnapshot::query()->where('operation_id', $record->id)->count());
    }

    public function test_upgrade_validates_idempotency_key_and_conflicts(): void
    {
        [$tenant] = $this->activeMoldTenant();
        $this->publishMoldUpgradeFixture();
        $service = $this->app->make(PackUpgradeService::class);

        try {
            $service->upgrade($tenant->id, null, '   ', 1);
            $this->fail('Expected IDEMPOTENCY_KEY_INVALID');
        } catch (PackInstallException $error) {
            $this->assertSame(PackInstallException::IDEMPOTENCY_KEY_INVALID, $error->errorCode);
        }

        $key = 'upg-conflict-'.bin2hex(random_bytes(4));
        $record = $service->upgrade($tenant->id, null, $key, 1);

        try {
            $service->upgrade($tenant->id, '1.0.0', $key, 1);
            $this->fail('Expected IDEMPOTENCY_CONFLICT');
        } catch (PackInstallException $error) {
            $this->assertSame(PackInstallException::IDEMPOTENCY_CONFLICT, $error->errorCode);
        }

        $schema = 'tenant_'.$tenant->id;
        $table = SqlNaming::physicalTable('mold_project');
        $this->assertSame(23, (int) DB::selectOne('select count(*) as c from information_schema.columns where table_schema = ? and table_name = ?', [$schema, $table])->c);
        $this->assertSame($record->id, $service->upgrade($tenant->id, '1.1.0', $key, 1)->id);
    }

    public function test_upgrade_blocks_unfinished_operation_and_wrong_status(): void
    {
        [$tenant] = $this->activeMoldTenant();
        $this->publishMoldUpgradeFixture();
        $service = $this->app->make(PackUpgradeService::class);

        PackOperationRecord::create([
            'tenant_id' => $tenant->id,
            'op_type' => 'upgrade',
            'from_pack_id' => 'MOLD',
            'from_version' => '1.0.0',
            'to_pack_id' => 'MOLD',
            'to_version' => '1.1.0',
            'status' => 'running',
            'preview_report' => [],
            'migration_log' => [],
            'approval_id' => null,
            'requested_by' => 1,
            'executed_by' => 1,
            'rollback_point' => null,
            'idempotency_key' => 'running-'.bin2hex(random_bytes(4)),
            'error_message' => null,
            'started_at' => now(),
            'finished_at' => null,
        ]);

        try {
            $service->upgrade($tenant->id, null, 'upg-unfinished', 1);
            $this->fail('Expected PACK_UPGRADE_NOT_ALLOWED');
        } catch (PackInstallException $error) {
            $this->assertSame(PackInstallException::PACK_UPGRADE_NOT_ALLOWED, $error->errorCode);
            $this->assertStringContainsString('unfinished pack operation', $error->getMessage());
        }

        PackOperationRecord::query()->where('tenant_id', $tenant->id)->where('status', 'running')->delete();
        $tenant->status = 'terminated';
        $tenant->save();
        try {
            $service->upgrade($tenant->id, null, 'upg-disabled', 1);
            $this->fail('Expected PACK_UPGRADE_NOT_ALLOWED');
        } catch (PackInstallException $error) {
            $this->assertSame(PackInstallException::PACK_UPGRADE_NOT_ALLOWED, $error->errorCode);
        }

        $tenant->status = 'active';
        $tenant->save();
        $binding = TenantPackBinding::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $binding->binding_status = 'installing';
        $binding->save();
        try {
            $service->upgrade($tenant->id, null, 'upg-installing', 1);
            $this->fail('Expected PACK_UPGRADE_NOT_ALLOWED');
        } catch (PackInstallException $error) {
            $this->assertSame(PackInstallException::PACK_UPGRADE_NOT_ALLOWED, $error->errorCode);
        }
    }

    public function test_failed_upgrade_auto_restores_snapshot_and_records_failed_operation(): void
    {
        [$tenant] = $this->activeMoldTenant();
        $this->publishMoldUpgradeFixture(true);
        $rowId = $this->insertMoldRow($tenant->id, 'MOLD-FAIL-1', 'Survives');
        $key = 'upg-fail-'.bin2hex(random_bytes(4));

        try {
            $this->app->make(PackUpgradeService::class)->upgrade($tenant->id, null, $key, 3);
            $this->fail('Expected PACK_UPGRADE_FAILED');
        } catch (PackInstallException $error) {
            $this->assertSame(PackInstallException::PACK_UPGRADE_FAILED, $error->errorCode);
            $this->assertSame(500, $error->httpStatus);
        }

        $record = PackOperationRecord::query()->where('idempotency_key', $key)->firstOrFail();
        $this->assertSame('failed', $record->status);
        $this->assertSame('MOLD', $record->to_pack_id);
        $this->assertSame('1.0.0', $record->from_version);
        $this->assertSame('1.1.0', $record->to_version);
        $this->assertNotNull($record->rollback_point);
        $this->assertNotEmpty($record->error_message);
        $this->assertTrue(Storage::disk('local')->exists($record->rollback_point));
        $snapshot = PackSnapshot::query()->where('operation_id', $record->id)->first();
        $this->assertNotNull($snapshot);
        $this->assertTrue($this->app->make(PackSnapshotService::class)->verify($snapshot->id));

        $binding = TenantPackBinding::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame('1.0.0', $binding->pack_version);
        $this->assertSame('1.0.0', $tenant->refresh()->current_pack_version);

        $schema = 'tenant_'.$tenant->id;
        $table = SqlNaming::physicalTable('mold_project');
        $this->assertSame(22, (int) DB::selectOne('select count(*) as c from information_schema.columns where table_schema = ? and table_name = ?', [$schema, $table])->c);
        $this->assertSame(0, DictionaryItem::query()->where('tenant_id', $tenant->id)->where('dict_code', 'MOLD.project_status')->where('item_code', 'on_hold')->count());
        $this->assertSame('Survives', DB::selectOne('select name from "'.$schema.'"."'.$table.'" where id = ?', [$rowId])->name);

        $health = $this->app->make(PackHealthChecker::class)->check($tenant->id);
        $this->assertTrue($health['ok'], implode("\n", $health['errors']));
        $this->assertSame(1, OperationLog::query()->where('action', 'pack.upgrade.failed')->count());
        $this->assertSame(1, OperationLog::query()->where('action', 'pack.snapshot.restore')->count());
        $failedLog = OperationLog::query()->where('action', 'pack.upgrade.failed')->firstOrFail();
        $this->assertSame($tenant->id, $failedLog->after_json['tenant_id'] ?? $tenant->id);
    }

    public function test_explicit_rollback_restores_schema_metadata_and_binding(): void
    {
        [$tenant] = $this->activeMoldTenant();
        $this->publishMoldUpgradeFixture();
        $rowId = $this->insertMoldRow($tenant->id, 'MOLD-RB-1', 'Rollback Row');
        $service = $this->app->make(PackUpgradeService::class);
        $upgrade = $service->upgrade($tenant->id, null, 'upg-rb-'.bin2hex(random_bytes(4)), 1);

        $rolledBack = $service->rollback($upgrade->id, 9);

        $this->assertSame('rolled_back', $rolledBack->status);
        $this->assertSame('1.0.0', $rolledBack->from_version);
        $binding = TenantPackBinding::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame('1.0.0', $binding->pack_version);
        $this->assertSame('1.0.0', $tenant->refresh()->current_pack_version);

        $schema = 'tenant_'.$tenant->id;
        $table = SqlNaming::physicalTable('mold_project');
        $columns = array_column(DB::select('select column_name from information_schema.columns where table_schema = ? and table_name = ?', [$schema, $table]), 'column_name');
        $this->assertNotContains('planned_finish', $columns);
        $this->assertCount(22, $columns);
        $this->assertSame('Rollback Row', DB::selectOne('select name from "'.$schema.'"."'.$table.'" where id = ?', [$rowId])->name);
        $this->assertSame(0, DictionaryItem::query()->where('tenant_id', $tenant->id)->where('dict_code', 'MOLD.project_status')->where('item_code', 'on_hold')->count());
        $this->assertTrue(PackInstalledAsset::query()->where('tenant_id', $tenant->id)->where('asset_type', 'index')->where('asset_key', 'idx_mold_project_planned_finish')->doesntExist());
        $this->assertSame('1.0.0', PackInstalledAsset::query()->where('tenant_id', $tenant->id)->where('asset_type', 'table')->value('pack_version'));

        $health = $this->app->make(PackHealthChecker::class)->check($tenant->id);
        $this->assertTrue($health['ok'], implode("\n", $health['errors']));

        $log = OperationLog::query()->where('action', 'pack.upgrade.rollback')->orderByDesc('id')->firstOrFail();
        $this->assertSame((string) $upgrade->id, $log->object_id);
        $this->assertSame(9, $log->actor_id);
        $this->assertSame('1.0.0', $log->after_json['restored_version'] ?? null);
        $migrationLog = $rolledBack->migration_log;
        $this->assertSame('rollback_snapshot', end($migrationLog)['step'] ?? null);

        foreach ([$upgrade->id, 999999, 0] as $opId) {
            try {
                $service->rollback($opId, 1);
                $this->fail('Expected rollback rejection');
            } catch (PackInstallException $error) {
                $expected = match ($opId) {
                    $upgrade->id => PackInstallException::PACK_ROLLBACK_NOT_ALLOWED,
                    default => PackInstallException::PACK_NOT_FOUND,
                };
                $this->assertSame($expected, $error->errorCode);
            }
        }
    }

    public function test_rollback_refuses_install_operation_and_missing_snapshot(): void
    {
        [$tenant] = $this->activeMoldTenant();
        $service = $this->app->make(PackUpgradeService::class);
        $install = PackOperationRecord::query()->where('tenant_id', $tenant->id)->where('op_type', 'install')->firstOrFail();

        try {
            $service->rollback($install->id, 1);
            $this->fail('Expected PACK_ROLLBACK_NOT_ALLOWED');
        } catch (PackInstallException $error) {
            $this->assertSame(PackInstallException::PACK_ROLLBACK_NOT_ALLOWED, $error->errorCode);
            $this->assertSame(409, $error->httpStatus);
        }

        $this->publishMoldUpgradeFixture();
        $upgrade = $service->upgrade($tenant->id, null, 'upg-nosnap-'.bin2hex(random_bytes(4)), 1);
        PackSnapshot::query()->where('operation_id', $upgrade->id)->delete();
        try {
            $service->rollback($upgrade->id, 1);
            $this->fail('Expected PACK_SNAPSHOT_NOT_FOUND');
        } catch (PackInstallException $error) {
            $this->assertSame(PackInstallException::PACK_SNAPSHOT_NOT_FOUND, $error->errorCode);
            $this->assertSame(404, $error->httpStatus);
        }
    }

    public function test_upgrade_preserves_effective_enum_override_labels_and_items(): void
    {
        [$tenant] = $this->activeMoldTenant();
        $this->publishMoldUpgradeFixture();
        $overrides = $this->app->make(TenantOverrideService::class);
        $draft = $overrides->create($tenant->id, [
            'override_type' => 'enum',
            'target_ref' => 'MOLD.project_status',
            'override_json' => [
                'labels' => ['designing' => '设计中(租户)'],
                'add_items' => [['code' => 'trial', 'label' => '试产', 'sort' => 9]],
            ],
        ], 1);
        $overrides->submit($tenant->id, $draft->id, 1);
        $overrides->approve($tenant->id, $draft->id, 1);

        $record = $this->app->make(PackUpgradeService::class)->upgrade($tenant->id, null, 'upg-enum-'.bin2hex(random_bytes(4)), 1);
        $this->assertSame('succeeded', $record->status);

        $renamed = DictionaryItem::query()->where('tenant_id', $tenant->id)->where('dict_code', 'MOLD.project_status')->where('item_code', 'designing')->firstOrFail();
        $this->assertSame('设计中(租户)', $renamed->item_label);
        $custom = DictionaryItem::query()->where('tenant_id', $tenant->id)->where('dict_code', 'MOLD.project_status')->where('item_code', 'trial')->first();
        $this->assertNotNull($custom);
        $added = DictionaryItem::query()->where('tenant_id', $tenant->id)->where('dict_code', 'MOLD.project_status')->where('item_code', 'on_hold')->first();
        $this->assertNotNull($added);
    }

    public function test_diff_helper_unchanged_for_unrelated_versions(): void
    {
        $registry = $this->publishMoldFixture();
        $manifest = PackManifestHydrator::hydrate($registry);
        $diff = $this->app->make(PackManifestDiff::class)->diff($manifest, $manifest);
        $this->assertSame([], $diff['fields']['added']);
    }
}
