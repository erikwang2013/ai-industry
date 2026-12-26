<?php

namespace Tests\Feature;

use App\Domain\Config\DictionaryService;
use App\Domain\Pack\PackDriftService;
use App\Domain\Pack\PackInstallException;
use App\Domain\Pack\PackReconcileService;
use App\Domain\Pack\PackRepairService;
use App\Domain\Pack\SqlNaming;
use App\Domain\Pack\TenantOverrideService;
use App\Models\DictionaryItem;
use App\Models\OperationLog;
use App\Models\PackInstalledAsset;
use App\Models\PackInstalledDefinition;
use App\Models\SysConfig;
use App\Models\SysRole;
use App\Models\TenantPackBinding;
use App\Models\TenantPackOverride;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\PackUpgradeFixtures;
use Tests\TestCase;

class DriftRepairTest extends TestCase
{
    use PackUpgradeFixtures;
    use RefreshDatabase;

    protected function tearDown(): void
    {
        $this->cleanupWizardSchemas();
        $this->cleanupPackUpgradeFixtures();
        parent::tearDown();
    }

    private function drift(): PackDriftService
    {
        return $this->app->make(PackDriftService::class);
    }

    private function repair(): PackRepairService
    {
        return $this->app->make(PackRepairService::class);
    }

    /**
     * @param  list<array<string, mixed>>  $drifts
     * @return array<string, mixed>|null
     */
    private function findDrift(array $drifts, string $section, string $action): ?array
    {
        foreach ($drifts as $drift) {
            if (($drift['section'] ?? null) === $section && ($drift['action'] ?? null) === $action) {
                return $drift;
            }
        }

        return null;
    }

    public function test_drift_check_healthy_and_classifies_schema_and_metadata_drift(): void
    {
        [$tenant] = $this->activeMoldTenant();
        $this->insertMoldRow($tenant->id, 'DRIFT-1', 'Drift Mold');

        $healthy = $this->drift()->check($tenant->id);
        $this->assertTrue($healthy['ok']);
        $this->assertSame('ok', $healthy['severity']);
        $this->assertSame([], $healthy['drifts']);
        $this->assertSame('MOLD', $healthy['pack_id']);
        $this->assertSame('1.0.0', $healthy['pack_version']);
        $this->assertSame('active', $healthy['binding_status']);
        $this->assertSame($tenant->id, $healthy['tenant_id']);
        $this->assertIsString($healthy['checked_at']);
        $checkNames = array_column($healthy['checks'], 'name');
        $this->assertContains('config_validation', $checkNames);
        $this->assertContains('overrides', $checkNames);
        $this->assertContains('indexes', $checkNames);

        $indexName = $this->dropFirstPackIndex($tenant);
        $indexDrift = $this->findDrift($this->drift()->check($tenant->id)['drifts'], 'indexes', 'recreate_index');
        $this->assertNotNull($indexDrift);
        $this->assertSame('warning', $indexDrift['severity']);
        $this->assertTrue($indexDrift['repairable']);
        $this->assertSame($indexName, $indexDrift['target']['name'] ?? null);
        $this->assertSame(SqlNaming::physicalTable('mold_project'), $indexDrift['target']['table'] ?? null);
        $this->assertStringContainsString('Missing index', $indexDrift['message']);

        $constraint = PackInstalledAsset::query()->where('tenant_id', $tenant->id)->where('asset_type', 'constraint')->firstOrFail();
        $meta = $constraint->meta;
        DB::statement('alter table "tenant_'.$tenant->id.'"."'.$meta['table'].'" drop constraint "'.$meta['name'].'"');
        $constraintDrift = $this->findDrift($this->drift()->check($tenant->id)['drifts'], 'constraints', 'recreate_constraint');
        $this->assertNotNull($constraintDrift);
        $this->assertTrue($constraintDrift['repairable']);
        $this->assertSame($meta['name'], $constraintDrift['target']['name'] ?? null);

        SysRole::query()->where('tenant_id', $tenant->id)->where('role_code', 'R1')->update(['enabled' => false]);
        DictionaryItem::query()->where('tenant_id', $tenant->id)->where('dict_code', 'MOLD.project_status')->where('item_code', 'designing')->update(['status' => DictionaryService::STATUS_DISABLED]);
        SysConfig::query()->where('tenant_id', $tenant->id)->where('scope', 'pack')->where('config_key', 'like', 'coding.%')->update(['value_json' => json_encode(['key' => 'tampered'])]);
        PackInstalledDefinition::query()->where('tenant_id', $tenant->id)->where('def_type', 'dashboard')->where('code', 'DB1')->update(['checksum' => 'tampered']);
        PackInstalledAsset::query()->where('tenant_id', $tenant->id)->where('asset_type', 'table')->update(['checksum' => 'tampered']);

        $drifts = $this->drift()->check($tenant->id)['drifts'];
        foreach ([['roles', 'restore_metadata'], ['dictionaries', 'restore_metadata'], ['config', 'restore_metadata'], ['definitions', 'restore_metadata'], ['columns', 'restore_metadata']] as [$section, $action]) {
            $drift = $this->findDrift($drifts, $section, $action);
            $this->assertNotNull($drift, "Missing drift {$section}:{$action}");
            $this->assertSame('warning', $drift['severity']);
            $this->assertTrue($drift['repairable']);
        }

        TenantPackOverride::create([
            'tenant_id' => $tenant->id,
            'pack_id' => 'MOLD',
            'override_type' => 'enum',
            'target_ref' => 'MOLD.project_status',
            'override_json' => ['labels' => ['ghost' => '不存在的项']],
            'version' => 1,
            'status' => 'effective',
            'approved_by' => 1,
            'effective_at' => now(),
        ]);
        $check = $this->drift()->check($tenant->id);
        $overrideDrift = $this->findDrift($check['drifts'], 'overrides', 'manual_override_review');
        $this->assertNotNull($overrideDrift);
        $this->assertSame('warning', $overrideDrift['severity']);
        $this->assertFalse($overrideDrift['repairable']);
        $this->assertFalse($check['ok']);
        $checks = [];
        foreach ($check['checks'] as $entry) {
            if (is_array($entry) && is_string($entry['name'] ?? null)) {
                $checks[$entry['name']] = $entry;
            }
        }
        $configValidation = $checks['config_validation'] ?? [];
        $overridesCheck = $checks['overrides'] ?? [];
        $this->assertFalse($overridesCheck['ok'] ?? true);
        $this->assertIsBool($configValidation['ok'] ?? null);
    }

    public function test_repair_dry_run_then_confirm_restores_safe_drift_and_preserves_data_and_overrides(): void
    {
        [$tenant] = $this->activeMoldTenant();
        $this->insertMoldRow($tenant->id, 'REPAIR-1', 'Repair Mold');
        $overrideService = $this->app->make(TenantOverrideService::class);
        $override = $overrideService->create($tenant->id, [
            'override_type' => 'enum',
            'target_ref' => 'MOLD.project_status',
            'override_json' => [
                'labels' => ['designing' => '设计中(修复)'],
                'add_items' => [['code' => 'trial', 'label' => '试产']],
            ],
        ], 1);
        $overrideService->submit($tenant->id, $override->id, 1);
        $overrideService->approve($tenant->id, $override->id, 1);

        $indexName = $this->dropFirstPackIndex($tenant);
        $constraint = PackInstalledAsset::query()->where('tenant_id', $tenant->id)->where('asset_type', 'constraint')->firstOrFail();
        $constraintMeta = $constraint->meta;
        DB::statement('alter table "tenant_'.$tenant->id.'"."'.$constraintMeta['table'].'" drop constraint "'.$constraintMeta['name'].'"');
        SysRole::query()->where('tenant_id', $tenant->id)->where('role_code', 'R1')->update(['enabled' => false]);
        DictionaryItem::query()->where('tenant_id', $tenant->id)->where('dict_code', 'MOLD.project_status')->where('item_code', 'designing')->update(['status' => DictionaryService::STATUS_DISABLED]);
        SysConfig::query()->where('tenant_id', $tenant->id)->where('scope', 'pack')->where('config_key', 'like', 'coding.%')->update(['value_json' => json_encode(['key' => 'tampered'])]);
        PackInstalledDefinition::query()->where('tenant_id', $tenant->id)->where('def_type', 'dashboard')->where('code', 'DB1')->update(['checksum' => 'tampered']);
        PackInstalledAsset::query()->where('tenant_id', $tenant->id)->where('asset_type', 'table')->update(['checksum' => 'tampered']);
        TenantPackOverride::create([
            'tenant_id' => $tenant->id,
            'pack_id' => 'MOLD',
            'override_type' => 'enum',
            'target_ref' => 'MOLD.project_status',
            'override_json' => ['labels' => ['ghost' => '不存在的项']],
            'version' => 99,
            'status' => 'effective',
            'approved_by' => 1,
            'effective_at' => now(),
        ]);

        $dry = $this->repair()->repair($tenant->id, true, 7);
        $this->assertTrue($dry['dry_run']);
        $this->assertFalse($dry['ok']);
        $this->assertSame([], $dry['applied']);
        $this->assertNull($dry['after']);
        $types = array_column($dry['actions'], 'type');
        $this->assertContains('recreate_index', $types);
        $this->assertContains('recreate_constraint', $types);
        $this->assertSame(1, count(array_keys($types, 'restore_metadata', true)));
        $this->assertNotEmpty($dry['refused']);
        $refusedByAction = array_column($dry['refused'], null, 'action');
        $this->assertArrayHasKey('manual_override_review', $refusedByAction);
        $this->assertSame('not_repairable', $refusedByAction['manual_override_review']['reason'] ?? null);
        $this->assertSame(0, OperationLog::query()->where('action', 'pack.repair')->count());
        $this->assertSame(DictionaryService::STATUS_DISABLED, DictionaryItem::query()->where('tenant_id', $tenant->id)->where('dict_code', 'MOLD.project_status')->where('item_code', 'designing')->value('status'));
        $this->assertFalse(SysRole::query()->where('tenant_id', $tenant->id)->where('role_code', 'R1')->value('enabled'));

        $result = $this->repair()->repair($tenant->id, false, 7);
        $this->assertFalse($result['dry_run']);
        $this->assertFalse($result['ok']);
        $this->assertNotEmpty($result['applied']);
        foreach ($result['applied'] as $entry) {
            $this->assertSame('applied', $entry['status'] ?? null, json_encode($entry));
        }
        $this->assertCount(count($dry['actions']), $result['applied']);
        $this->assertNotEmpty($result['refused']);
        $this->assertContains('manual_override_review', array_column($result['refused'], 'action'));
        $this->assertFalse($result['after']['ok']);
        $this->assertCount(1, $result['after']['drifts']);
        $this->assertSame('overrides', $result['after']['drifts'][0]['section'] ?? null);

        $schema = 'tenant_'.$tenant->id;
        $tables = DB::select('select tablename from pg_tables where schemaname = ?', [$schema]);
        $tableNames = array_column($tables, 'tablename');
        $this->assertContains(SqlNaming::physicalTable('mold_project'), $tableNames);
        $indexExists = DB::selectOne('select 1 from pg_indexes where schemaname = ? and indexname = ?', [$schema, $indexName]);
        $this->assertNotNull($indexExists);
        $constraintExists = DB::selectOne('select 1 from pg_constraint where conname = ?', [$constraintMeta['name']]);
        $this->assertNotNull($constraintExists);
        $role = SysRole::query()->where('tenant_id', $tenant->id)->where('role_code', 'R1')->firstOrFail();
        $this->assertTrue($role->enabled);
        $designing = DictionaryItem::query()->where('tenant_id', $tenant->id)->where('dict_code', 'MOLD.project_status')->where('item_code', 'designing')->firstOrFail();
        $this->assertSame('enabled', $designing->status);
        $this->assertSame('设计中(修复)', $designing->item_label);
        $this->assertSame(1, DictionaryItem::query()->where('tenant_id', $tenant->id)->where('dict_code', 'MOLD.project_status')->where('item_code', 'trial')->where('status', 'enabled')->count());
        $codingRows = SysConfig::query()->where('tenant_id', $tenant->id)->where('scope', 'pack')->where('config_key', 'like', 'coding.%')->get();
        $this->assertNotEmpty($codingRows);
        $this->assertNotSame(['key' => 'tampered'], $codingRows->first()->value_json);
        $dashboard = PackInstalledDefinition::query()->where('tenant_id', $tenant->id)->where('def_type', 'dashboard')->where('code', 'DB1')->firstOrFail();
        $this->assertNotSame('tampered', $dashboard->checksum);
        $asset = PackInstalledAsset::query()->where('tenant_id', $tenant->id)->where('asset_type', 'table')->firstOrFail();
        $this->assertNotSame('tampered', $asset->checksum);
        $physical = SqlNaming::physicalTable('mold_project');
        $this->assertSame('Repair Mold', DB::selectOne('select name from "'.$schema.'"."'.$physical.'" where mold_no = ?', ['REPAIR-1'])->name);
        $this->assertSame(1, TenantPackOverride::query()->where('tenant_id', $tenant->id)->where('status', 'effective')->where('version', 1)->count());

        $log = OperationLog::query()->where('action', 'pack.repair')->orderByDesc('id')->firstOrFail();
        $this->assertSame('sys_tenant', $log->object_type);
        $this->assertSame((string) $tenant->id, $log->object_id);
        $this->assertSame('error', $log->result);
        $this->assertSame('drift_remaining', $log->reason);
        $this->assertSame($tenant->id, $log->tenant_id);
        $this->assertSame(7, $log->actor_id);
        $this->assertSame(false, $log->after_json['dry_run'] ?? null);
        $this->assertSame(count($result['refused']), $log->after_json['refused_count'] ?? null);

        TenantPackOverride::query()->where('version', 99)->delete();
        $clean = $this->drift()->check($tenant->id);
        $this->assertTrue($clean['ok'], json_encode($clean['drifts']));
        $this->assertSame('ok', $clean['severity']);
        $this->assertSame([], $clean['drifts']);
    }

    public function test_destructive_drift_is_critical_and_never_auto_repaired(): void
    {
        [$tenant] = $this->activeMoldTenant();
        $this->insertMoldRow($tenant->id, 'DESTROY-1', 'Keep Me');
        $schema = 'tenant_'.$tenant->id;
        $table = SqlNaming::physicalTable('mold_project');
        DB::statement('alter table "'.$schema.'"."'.$table.'" drop column remark');

        $drift = $this->drift()->check($tenant->id);
        $this->assertFalse($drift['ok']);
        $this->assertSame('critical', $drift['severity']);
        $columnsDrift = $this->findDrift($drift['drifts'], 'columns', 'manual_review');
        $this->assertNotNull($columnsDrift);
        $this->assertSame('critical', $columnsDrift['severity']);
        $this->assertFalse($columnsDrift['repairable']);

        $dry = $this->repair()->repair($tenant->id, true, 1);
        $this->assertSame([], $dry['actions']);
        $this->assertNotEmpty($dry['refused']);
        foreach ($dry['refused'] as $refused) {
            $this->assertSame('not_repairable', $refused['reason'] ?? null);
        }

        $result = $this->repair()->repair($tenant->id, false, 1);
        $this->assertFalse($result['ok']);
        $this->assertSame([], $result['applied']);
        $this->assertSame('critical', $result['after']['severity']);
        $this->assertTrue((bool) DB::selectOne('select 1 from pg_tables where schemaname = ? and tablename = ?', [$schema, $table]));
        $columns = array_column(DB::select('select column_name from information_schema.columns where table_schema = ? and table_name = ?', [$schema, $table]), 'column_name');
        $this->assertNotContains('remark', $columns);
        $this->assertSame('Keep Me', DB::selectOne('select name from "'.$schema.'"."'.$table.'" where mold_no = ?', ['DESTROY-1'])->name);
        $log = OperationLog::query()->where('action', 'pack.repair')->orderByDesc('id')->firstOrFail();
        $this->assertSame('error', $log->result);
        $this->assertSame('drift_remaining', $log->reason);
        $this->assertSame(0, $log->after_json['applied'] === [] ? 0 : count($log->after_json['applied']));

        try {
            $this->repair()->repair(999999, true, 1);
            $this->fail('Expected tenant not found');
        } catch (PackInstallException $error) {
            $this->assertSame(PackInstallException::PACK_NOT_FOUND, $error->errorCode);
        }
    }

    public function test_reconcile_checks_active_and_frozen_tenants_audits_and_never_mutates(): void
    {
        [$active] = $this->activeMoldTenant();
        $indexName = $this->dropFirstPackIndex($active);
        $active->refresh();

        $frozen = $this->wizardTenant();
        $this->publishMoldFixture();
        $this->installMoldDirect($frozen, 'frozen-install-'.bin2hex(random_bytes(4)), 1);
        $frozen->status = 'frozen';
        $frozen->current_pack_id = 'MOLD';
        $frozen->current_pack_version = '1.0.0';
        $frozen->save();
        TenantPackBinding::query()->where('tenant_id', $frozen->id)->update(['binding_status' => 'frozen']);

        $terminated = $this->wizardTenant(['status' => 'terminated']);
        $provisioning = $this->wizardTenant(['status' => 'provisioning']);

        $service = $this->app->make(PackReconcileService::class);
        $report = $service->reconcile();

        $this->assertFalse($report['ok']);
        $this->assertSame(2, $report['checked']);
        $this->assertSame(1, $report['drifted']);
        $this->assertIsString($report['checked_at']);
        $this->assertCount(2, $report['tenants']);
        $byId = [];
        foreach ($report['tenants'] as $summary) {
            $byId[$summary['tenant_id']] = $summary;
        }
        $this->assertArrayHasKey($active->id, $byId);
        $this->assertArrayHasKey($frozen->id, $byId);
        $this->assertArrayNotHasKey($terminated->id, $byId);
        $this->assertArrayNotHasKey($provisioning->id, $byId);

        $this->assertFalse($byId[$active->id]['ok']);
        $this->assertSame('warning', $byId[$active->id]['severity']);
        $this->assertSame(['indexes'], $byId[$active->id]['drift_sections']);
        $this->assertGreaterThanOrEqual(1, $byId[$active->id]['drift_count']);
        $this->assertNotEmpty($byId[$active->id]['drifts']);
        $this->assertTrue($byId[$frozen->id]['ok']);
        $this->assertSame('ok', $byId[$frozen->id]['severity']);
        $this->assertSame(0, $byId[$frozen->id]['drift_count']);
        $this->assertSame([], $byId[$frozen->id]['drifts']);

        $logs = OperationLog::query()->where('action', 'pack.reconcile')->orderBy('id')->get();
        $this->assertCount(2, $logs);
        $activeLog = $logs->firstWhere('object_id', (string) $active->id);
        $frozenLog = $logs->firstWhere('object_id', (string) $frozen->id);
        $this->assertSame('sys_tenant', $activeLog->object_type);
        $this->assertSame('error', $activeLog->result);
        $this->assertSame('drift_detected', $activeLog->reason);
        $this->assertSame($active->id, $activeLog->tenant_id);
        $this->assertSame('success', $frozenLog->result);
        $this->assertNull($frozenLog->reason);

        // No auto-repair happened.
        $this->assertNull(DB::selectOne('select 1 from pg_indexes where schemaname = ? and indexname = ?', ['tenant_'.$active->id, $indexName]));
        $this->assertSame(0, OperationLog::query()->where('action', 'pack.repair')->count());
        $this->assertSame('1.0.0', TenantPackBinding::query()->where('tenant_id', $active->id)->value('pack_version'));

        $single = $service->reconcile($frozen->id);
        $this->assertTrue($single['ok']);
        $this->assertSame(1, $single['checked']);
        $this->assertSame(0, $single['drifted']);
        $this->assertSame(3, OperationLog::query()->where('action', 'pack.reconcile')->count());

        try {
            $service->reconcile(999999);
            $this->fail('Expected tenant not found');
        } catch (PackInstallException $error) {
            $this->assertSame(PackInstallException::PACK_NOT_FOUND, $error->errorCode);
            $this->assertSame(404, $error->httpStatus);
        }
    }
}
