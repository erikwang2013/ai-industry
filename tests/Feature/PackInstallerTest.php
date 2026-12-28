<?php

namespace Tests\Feature;

use App\Domain\Config\ConfigService;
use App\Domain\Pack\DdlGenerator;
use App\Domain\Pack\DdlPlan;
use App\Domain\Pack\PackInstaller;
use App\Domain\Pack\PackInstallException;
use App\Domain\Pack\PackManifest;
use App\Domain\Pack\PackPublisher;
use App\Domain\Pack\SqlNaming;
use App\Domain\Tenancy\SchemaManager;
use App\Models\DictionaryItem;
use App\Models\OperationLog;
use App\Models\PackInstalledAsset;
use App\Models\PackInstalledDefinition;
use App\Models\PackOperationRecord;
use App\Models\PackRegistry;
use App\Models\SysConfig;
use App\Models\SysRole;
use App\Models\SysTenant;
use App\Models\TenantPackBinding;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;
use Throwable;

// Eagerly load the local DdlGenerator class so container-bound test subclasses extend it.
require_once dirname(__DIR__, 2).'/app/Domain/Pack/DdlGenerator.php';

class PackInstallerTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<int> */
    private array $tenantIds = [];

    protected function tearDown(): void
    {
        foreach ($this->tenantIds as $tenantId) {
            $schemas = ['tenant_'.$tenantId];
            $rows = DB::select('select nspname from pg_catalog.pg_namespace where nspname like ?', ['preview_'.$tenantId.'_%']);
            foreach ($rows as $row) {
                if (is_object($row) && is_string($row->nspname ?? null)) {
                    $schemas[] = $row->nspname;
                }
            }
            foreach (array_unique($schemas) as $schema) {
                try {
                    DB::statement('drop schema if exists "'.$schema.'" cascade');
                } catch (Throwable) {
                    // Best-effort cleanup; RefreshDatabase also rolls back test transactions.
                }
            }
        }
        $this->tenantIds = [];
        parent::tearDown();
    }

    public function test_preview_returns_report_without_persistent_side_effects(): void
    {
        $row = $this->publishFixture();
        $tenant = $this->createTenant();
        $installer = $this->app->make(PackInstaller::class);
        $schemas = $this->app->make(SchemaManager::class);
        $logsBefore = OperationLog::query()->count();
        $report = $installer->preview($tenant->id, 'MOLD');
        $this->assertSame(['pack_id' => 'MOLD', 'version' => '1.0.0', 'checksum' => $row->manifest_checksum], $report['pack']);
        $this->assertTrue($report['compatible']);
        $this->assertSame([], $report['conflicts']);
        $this->assertSame('tenant_'.$tenant->id, $report['ddl']['schema']);
        $this->assertSame([['name' => SqlNaming::physicalTable('mold_project'), 'columns' => 22, 'indexes' => 4, 'unique' => 1]], $report['ddl']['tables']);
        $this->assertGreaterThan(0, $report['ddl']['estimated_duration_ms']);
        $this->assertSame([
            'roles' => 2, 'forms' => 1, 'automations' => 2, 'agents' => 1,
            'dashboards' => 1, 'dictionaries' => 1, 'seed_rows' => 0,
        ], $report['resources']);
        $this->assertSame(['timezone' => 'Asia/Shanghai', 'attachment_max_mb' => 20, 'scan_interval_min' => 10], $report['defaults']);
        $this->assertSame([], $report['fallbacks']);
        $this->assertSame(['drop_schema:tenant_'.$tenant->id, 'delete_pack_binding', 'revoke_seed'], $report['rollback_plan']);
        $this->assertFalse($schemas->schemaExists('tenant_'.$tenant->id));
        $residue = DB::select(
            'select nspname from pg_catalog.pg_namespace where nspname = ? or nspname like ?',
            ['tenant_'.$tenant->id, 'preview_'.$tenant->id.'_%'],
        );
        $this->assertSame([], $residue);
        $this->assertSame(0, TenantPackBinding::query()->count());
        $this->assertSame(0, PackOperationRecord::query()->count());
        $this->assertSame(0, PackInstalledAsset::query()->count());
        $this->assertSame(0, PackInstalledDefinition::query()->count());
        $this->assertSame(0, SysRole::query()->count());
        $this->assertSame(0, DictionaryItem::query()->count());
        $this->assertSame(0, SysConfig::query()->count());
        $this->assertSame($logsBefore, OperationLog::query()->count());
        $this->assertSame('provisioning', $tenant->refresh()->status);
        $explicit = $installer->preview($tenant->id, 'MOLD', '1.0.0');
        $this->assertSame('1.0.0', $explicit['pack']['version']);
        $missingPack = $this->expectInstallError('PACK_NOT_FOUND', 404, fn () => $installer->preview($tenant->id, 'NOPE'));
        $this->assertSame([], $missingPack->issues);
        $this->expectInstallError('PACK_NOT_FOUND', 404, fn () => $installer->preview($tenant->id, 'MOLD', '9.9.9'));
        $this->expectInstallError('PACK_NOT_FOUND', 404, fn () => $installer->preview(999999, 'MOLD'));
    }

    public function test_preview_reports_incompatibility_and_install_rejects_it(): void
    {
        $row = $this->publishFixture();
        $this->makeIncompatible($row, '>=9.0.0 <10.0.0');
        $tenant = $this->createTenant();
        $installer = $this->app->make(PackInstaller::class);
        $report = $installer->preview($tenant->id, 'MOLD');
        $this->assertFalse($report['compatible']);
        $this->assertNotEmpty($report['conflicts']);
        $this->assertStringContainsString('>=9.0.0 <10.0.0', implode(' ', $report['conflicts']));
        $this->assertSame([['name' => SqlNaming::physicalTable('mold_project'), 'columns' => 22, 'indexes' => 4, 'unique' => 1]], $report['ddl']['tables']);
        $error = $this->expectInstallError('PACK_INCOMPATIBLE', 422, fn () => $installer->install($tenant->id, 'MOLD', null, [], 'incompatible-1'));
        $this->assertNotEmpty($error->issues);
        $this->assertSame(0, PackOperationRecord::query()->count());
        $this->assertSame(0, TenantPackBinding::query()->count());
        $manifest = $row->manifest;
        $manifest['core_version'] = '>=1.0.0 <2.0.0';
        $manifest['capabilities_required'][] = 'unknown_capability';
        $row->manifest = $manifest;
        $row->core_version_range = '>=1.0.0 <2.0.0';
        $row->save();
        $capabilityReport = $installer->preview($tenant->id, 'MOLD');
        $this->assertFalse($capabilityReport['compatible']);
        $this->assertStringContainsString('unknown_capability', implode(' ', $capabilityReport['conflicts']));
    }

    public function test_install_creates_schema_metadata_and_keeps_tenant_provisioning(): void
    {
        $row = $this->publishFixture();
        $tenant = $this->createTenant();
        $installer = $this->app->make(PackInstaller::class);
        $params = ['config' => ['attachment.max_mb' => 30, 'threshold.scan_interval_min' => 15], 'custom_flag' => 'keep'];
        $record = $installer->install($tenant->id, 'MOLD', null, $params, 'install-key-1', 77);
        $schema = 'tenant_'.$tenant->id;
        $this->assertEquals([
            'status' => 'succeeded', 'op_type' => 'install', 'to_pack_id' => 'MOLD', 'to_version' => '1.0.0',
            'requested_by' => 77, 'executed_by' => 77, 'idempotency_key' => 'install-key-1', 'error_message' => null,
        ], $record->only(['status', 'op_type', 'to_pack_id', 'to_version', 'requested_by', 'executed_by', 'idempotency_key', 'error_message']));
        $this->assertNotNull($record->started_at);
        $this->assertNotNull($record->finished_at);
        $this->assertSame('MOLD', $record->preview_report['pack']['pack_id'] ?? null);
        $this->assertTrue($record->preview_report['compatible'] ?? null);
        $steps = array_column($record->migration_log, 'step');
        foreach (['create_operation', 'create_binding', 'plan_ddl', 'create_schema', 'execute_ddl', 'write_metadata', 'finalize'] as $step) {
            $this->assertContains($step, $steps);
        }
        $binding = TenantPackBinding::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame(['installing', 'MOLD', '1.0.0', $schema], [$binding->binding_status, $binding->pack_id, $binding->pack_version, $binding->schema_name]);
        $this->assertNotNull($binding->installed_at);
        $this->assertNull($binding->activated_at);
        $this->assertEquals(['manifest_checksum' => $row->manifest_checksum, 'params' => $params], $binding->config_snapshot);
        $tenant->refresh();
        $this->assertSame('provisioning', $tenant->status);
        $this->assertNull($tenant->current_pack_id);
        $this->assertNull($tenant->current_pack_version);
        $schemas = $this->app->make(SchemaManager::class);
        $this->assertTrue($schemas->schemaExists($schema));
        $this->assertSame([SqlNaming::physicalTable('mold_project')], $schemas->listTables($schema));
        $tableAsset = PackInstalledAsset::query()->where('asset_type', 'table')->firstOrFail();
        $this->assertSame(SqlNaming::physicalTable('mold_project'), $tableAsset->asset_key);
        $this->assertSame($schema, $tableAsset->schema_name);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $tableAsset->checksum);
        $this->assertEquals(['name' => SqlNaming::physicalTable('mold_project'), 'columns' => 22, 'indexes' => 4, 'unique' => 1], $tableAsset->meta);
        $indexNames = PackInstalledAsset::query()->where('asset_type', 'index')->orderBy('asset_key')->pluck('asset_key')->all();
        $this->assertSame([
            'idx_mold_project_customer_ref', 'idx_mold_project_parent_id',
            'idx_mold_project_record_status', 'idx_mold_project_status_due',
        ], $indexNames);
        $constraint = PackInstalledAsset::query()->where('asset_type', 'constraint')->firstOrFail();
        $this->assertSame('fk_mold_project_parent_id', $constraint->asset_key);
        $this->assertSame($schema, $constraint->schema_name);
        $this->assertSame('foreign_key', $constraint->meta['type'] ?? null);
        $dictAsset = PackInstalledAsset::query()->where('asset_type', 'dictionary')->firstOrFail();
        $this->assertSame('MOLD.project_status', $dictAsset->asset_key);
        $this->assertSame(6, $dictAsset->meta['items'] ?? null);
        foreach (['role' => 2, 'form' => 1, 'automation' => 2, 'agent' => 1, 'dashboard' => 1] as $type => $count) {
            $this->assertSame($count, PackInstalledAsset::query()->where('asset_type', $type)->count(), $type);
        }
        foreach (['state' => 1, 'role' => 2, 'form' => 1, 'automation' => 2, 'agent' => 1, 'dashboard' => 1, 'poka_yoke' => 3] as $type => $count) {
            $this->assertSame($count, PackInstalledDefinition::query()->where('def_type', $type)->count(), $type);
        }
        $state = PackInstalledDefinition::query()->where('def_type', 'state')->firstOrFail();
        $this->assertSame('mold_project', $state->code);
        $this->assertSame('mold_project', $state->body_json['main_entity'] ?? null);
        $this->assertSame(PackManifest::checksumFor($state->body_json), $state->checksum);
        $pokaCodes = PackInstalledDefinition::query()->where('def_type', 'poka_yoke')->orderBy('code')->pluck('code')->all();
        $this->assertSame(['PY1', 'PY2', 'PY3'], $pokaCodes);
        $formDef = PackInstalledDefinition::query()->where('def_type', 'form')->where('code', 'F1')->firstOrFail();
        $this->assertSame(PackManifest::checksumFor($formDef->body_json), $formDef->checksum);
        $roles = SysRole::query()->where('tenant_id', $tenant->id)->orderBy('role_code')->get();
        $this->assertCount(2, $roles);
        $role1 = $roles[0];
        $this->assertSame(['R1', '项目经理', 'domain_admin', 'MOLD', '1.0.0'], [$role1->role_code, $role1->name, $role1->archetype, $role1->pack_id, $role1->pack_version]);
        $this->assertSame(['type' => 'own_dept'], $role1->data_scope);
        $this->assertNull($role1->dynamic_rules);
        $this->assertFalse($role1->is_readonly);
        $this->assertTrue($role1->enabled);
        $this->assertSame(['mold_project' => ['read', 'create', 'update', 'transition']], $role1->permissions['entities'] ?? null);
        $this->assertSame('R2', $roles[1]->role_code);
        $this->assertSame('operator', $roles[1]->archetype);
        $this->assertSame(['type' => 'self'], $roles[1]->data_scope);
        $items = DictionaryItem::query()->where('tenant_id', $tenant->id)->where('dict_code', 'MOLD.project_status')->orderBy('sort')->get();
        $this->assertCount(6, $items);
        $this->assertSame('designing', $items[0]->item_code);
        $this->assertSame('设计中', $items[0]->item_label);
        $this->assertSame(0, $items[0]->sort);
        $this->assertSame('pack', $items[0]->source);
        $this->assertSame('MOLD', $items[0]->pack_id);
        $this->assertSame('enabled', $items[0]->status);
        $this->assertSame('cancelled', $items[5]->item_code);
        $this->assertSame(5, $items[5]->sort);
        $coding = SysConfig::query()->where('scope', 'pack')->where('pack_id', 'MOLD')->where('config_key', 'coding.mold_no')->firstOrFail();
        $this->assertEquals([
            'key' => 'mold_no', 'prefix' => 'M', 'date_format' => 'ym', 'sequence_length' => 4,
            'checksum' => 'mod11', 'reset_period' => 'never', 'dedupe' => 'reject',
        ], $coding->value_json);
        $this->assertSame(77, $coding->updated_by);
        $tenantConfigs = SysConfig::query()->where('tenant_id', $tenant->id)->where('scope', 'tenant')->get();
        $this->assertCount(2, $tenantConfigs);
        $this->assertTrue($tenantConfigs->every(fn (SysConfig $config): bool => $config->pack_id === null && $config->updated_by === 77));
        $configs = $this->app->make(ConfigService::class);
        $this->assertSame(30, $configs->get($tenant->id, 'attachment.max_mb', 'MOLD'));
        $this->assertSame(15, $configs->get($tenant->id, 'threshold.scan_interval_min', 'MOLD'));
    }

    public function test_install_is_idempotent_and_blocks_conflicts(): void
    {
        $this->publishFixture();
        $tenant = $this->createTenant();
        $installer = $this->app->make(PackInstaller::class);
        $record = $installer->install($tenant->id, 'MOLD', null, [], 'idem-1', 10);
        $counts = $this->tableCounts();
        $again = $installer->install($tenant->id, 'MOLD', null, [], 'idem-1', 10);
        $this->assertSame($record->id, $again->id);
        $this->assertSame('succeeded', $again->status);
        $this->assertSame($counts, $this->tableCounts());
        $this->assertSame([SqlNaming::physicalTable('mold_project')], $this->app->make(SchemaManager::class)->listTables('tenant_'.$tenant->id));
        $this->expectInstallError('IDEMPOTENCY_CONFLICT', 409, fn () => $installer->install($tenant->id, 'OTHER', null, [], 'idem-1'));
        $this->expectInstallError('IDEMPOTENCY_CONFLICT', 409, fn () => $installer->install($tenant->id, 'MOLD', '2.0.0', [], 'idem-1'));
        $this->expectInstallError('PACK_ALREADY_BOUND', 409, fn () => $installer->install($tenant->id, 'MOLD', null, [], 'idem-2'));
        $this->assertSame(0, PackOperationRecord::query()->where('idempotency_key', 'idem-2')->count());
        $this->assertSame(1, PackOperationRecord::query()->count());
        $otherTenant = $this->createTenant('active');
        $this->expectInstallError('PACK_TENANT_NOT_PROVISIONING', 409, fn () => $installer->install($otherTenant->id, 'MOLD', null, [], 'idem-3'));
        $freshTenant = $this->createTenant();
        // Idempotency keys are tenant-scoped: the same key is valid for another tenant.
        $freshRecord = $installer->install($freshTenant->id, 'MOLD', null, [], 'idem-1');
        $this->assertSame('succeeded', $freshRecord->status);
        $this->assertNotSame($tenant->id, (int) $freshRecord->tenant_id);
        $this->expectInstallError('IDEMPOTENCY_KEY_INVALID', 422, fn () => $installer->install($freshTenant->id, 'MOLD', null, [], ''));
        $this->expectInstallError('IDEMPOTENCY_KEY_INVALID', 422, fn () => $installer->install($freshTenant->id, 'MOLD', null, [], str_repeat('k', 129)));
        $this->assertSame(0, PackOperationRecord::query()->where('idempotency_key', 'idem-3')->count());
        $this->assertSame(2, PackOperationRecord::query()->count());
        PackOperationRecord::create([
            'tenant_id' => $freshTenant->id, 'op_type' => 'install', 'to_pack_id' => 'MOLD',
            'to_version' => '1.0.0', 'status' => 'running', 'requested_by' => 0, 'idempotency_key' => 'idem-running',
        ]);
        $this->expectInstallError('IDEMPOTENCY_IN_PROGRESS', 409, fn () => $installer->install($freshTenant->id, 'MOLD', null, [], 'idem-running'));
        $this->assertSame($counts['b6'] + 2, PackOperationRecord::query()->count());
    }

    public function test_failed_install_compensates_schema_binding_and_persists_failed_operation(): void
    {
        $this->publishFixture();
        $tenant = $this->createTenant();
        $this->app->bind(DdlGenerator::class, fn (): DdlGenerator => new class extends DdlGenerator
        {
            public function execute(DdlPlan $plan, ?string $connection = null): void
            {
                throw new RuntimeException('injected ddl failure');
            }
        });
        $installer = $this->app->make(PackInstaller::class);
        $error = $this->expectInstallError('PACK_INSTALL_FAILED', 500, fn () => $installer->install($tenant->id, 'MOLD', null, [], 'fail-key-1', 5));
        $this->assertInstanceOf(RuntimeException::class, $error->getPrevious());
        $this->assertStringContainsString('injected ddl failure', $error->getMessage());
        $this->assertFalse($this->app->make(SchemaManager::class)->schemaExists('tenant_'.$tenant->id));
        $this->assertSame(0, TenantPackBinding::query()->count());
        $this->assertSame(0, PackInstalledAsset::query()->count());
        $this->assertSame(0, PackInstalledDefinition::query()->count());
        $this->assertSame(0, SysRole::query()->count());
        $this->assertSame(0, DictionaryItem::query()->count());
        $this->assertSame(0, SysConfig::query()->count());
        $this->assertSame('provisioning', $tenant->refresh()->status);
        $failed = PackOperationRecord::query()->where('idempotency_key', 'fail-key-1')->firstOrFail();
        $this->assertSame(['failed', 'MOLD', '1.0.0', 5, 5], [$failed->status, $failed->to_pack_id, $failed->to_version, $failed->requested_by, $failed->executed_by]);
        $this->assertStringContainsString('injected ddl failure', (string) $failed->error_message);
        $this->assertNotNull($failed->started_at);
        $this->assertNotNull($failed->finished_at);
        $failedSteps = array_values(array_filter($failed->migration_log ?? [], static fn (array $entry): bool => ($entry['status'] ?? null) === 'failed'));
        $this->assertNotEmpty($failedSteps);
        $this->assertSame('execute_ddl', $failedSteps[0]['step'] ?? null);
        $this->assertSame('MOLD', $failed->preview_report['pack']['pack_id'] ?? null);
        $retried = $installer->install($tenant->id, 'MOLD', null, [], 'fail-key-1', 5);
        $this->assertSame($failed->id, $retried->id);
        $this->assertSame('failed', $retried->status);
        $this->assertSame(1, PackOperationRecord::query()->count());
        $this->assertSame(0, TenantPackBinding::query()->count());
        $this->assertFalse($this->app->make(SchemaManager::class)->schemaExists('tenant_'.$tenant->id));
        $this->app->bind(DdlGenerator::class, fn (): DdlGenerator => new DdlGenerator);
        $success = $this->app->make(PackInstaller::class)->install($tenant->id, 'MOLD', null, [], 'fail-key-2', 5);
        $this->assertSame('succeeded', $success->status);
        $this->assertNotSame($failed->id, $success->id);
        $this->assertSame(2, PackOperationRecord::query()->count());
        $this->assertSame(1, TenantPackBinding::query()->where('binding_status', 'installing')->count());
        $this->assertTrue($this->app->make(SchemaManager::class)->schemaExists('tenant_'.$tenant->id));
        $this->assertGreaterThan(0, PackInstalledAsset::query()->count());
    }

    public function test_invalid_install_param_rolls_back_after_ddl_executed(): void
    {
        $this->publishFixture();
        $tenant = $this->createTenant();
        $installer = $this->app->make(PackInstaller::class);
        $error = $this->expectInstallError(
            'PACK_INSTALL_FAILED',
            500,
            fn () => $installer->install($tenant->id, 'MOLD', null, ['config' => ['threshold.days' => 'not-a-number']], 'bad-param-1', 3),
        );
        $this->assertNotNull($error->getPrevious());
        $this->assertFalse($this->app->make(SchemaManager::class)->schemaExists('tenant_'.$tenant->id));
        $this->assertSame(0, TenantPackBinding::query()->count());
        $this->assertSame(0, SysRole::query()->count());
        $this->assertSame(0, DictionaryItem::query()->count());
        $this->assertSame(0, SysConfig::query()->count());
        $this->assertSame('provisioning', $tenant->refresh()->status);
        $failed = PackOperationRecord::query()->where('idempotency_key', 'bad-param-1')->firstOrFail();
        $this->assertSame('failed', $failed->status);
        $this->assertNotEmpty($failed->error_message);
        $this->assertSame('MOLD', $failed->to_pack_id);
        $this->assertSame('1.0.0', $failed->to_version);
        $this->assertNotEmpty($failed->migration_log);
    }

    public function test_activate_activates_binding_tenant_and_audits_idempotently(): void
    {
        $this->publishFixture();
        $tenant = $this->createTenant();
        $installer = $this->app->make(PackInstaller::class);
        $installer->install($tenant->id, 'MOLD', null, [], 'act-1', 7);
        $binding = TenantPackBinding::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame('installing', $binding->binding_status);
        $activated = $installer->activate($tenant->id, 9);
        $this->assertSame($binding->id, $activated->id);
        $this->assertSame('active', $activated->binding_status);
        $this->assertNotNull($activated->activated_at);
        $tenant->refresh();
        $this->assertSame('active', $tenant->status);
        $this->assertSame('MOLD', $tenant->current_pack_id);
        $this->assertSame('1.0.0', $tenant->current_pack_version);
        $logs = OperationLog::query()->where('action', 'pack.activate')->get();
        $this->assertCount(1, $logs);
        $log = $logs[0];
        $this->assertSame(
            ['tenant_pack_binding', (string) $binding->id, $tenant->id, 'MOLD', '1.0.0', 'human', 9, 'service', 'success'],
            [$log->object_type, $log->object_id, $log->tenant_id, $log->pack_id, $log->pack_version, $log->actor_type, $log->actor_id, $log->terminal, $log->result],
        );
        $this->assertSame('installing', $log->before_json['binding_status'] ?? null);
        $this->assertSame('active', $log->after_json['binding_status'] ?? null);
        $this->assertSame('active', $log->after_json['tenant_status'] ?? null);
        $again = $installer->activate($tenant->id, 11);
        $this->assertSame($binding->id, $again->id);
        $this->assertSame('active', $again->binding_status);
        $this->assertSame(1, OperationLog::query()->where('action', 'pack.activate')->count());
        $this->assertSame('active', $tenant->refresh()->status);
        $this->assertSame('MOLD', $tenant->current_pack_id);
    }

    public function test_activate_rejects_missing_binding_missing_schema_and_missing_table(): void
    {
        $this->publishFixture();
        $installer = $this->app->make(PackInstaller::class);
        $emptyTenant = $this->createTenant();
        $missing = $this->expectInstallError('PACK_SELF_CHECK_FAILED', 422, fn () => $installer->activate($emptyTenant->id));
        $this->assertNotEmpty($missing->issues);
        $this->assertSame('provisioning', $emptyTenant->refresh()->status);
        $tableTenant = $this->createTenant();
        $installer->install($tableTenant->id, 'MOLD', null, [], 'act-table', 1);
        DB::statement('drop table "tenant_'.$tableTenant->id.'"."'.SqlNaming::physicalTable('mold_project').'" cascade');
        $tableError = $this->expectInstallError('PACK_SELF_CHECK_FAILED', 422, fn () => $installer->activate($tableTenant->id));
        $this->assertStringContainsString('mold_project', implode(' ', $tableError->issues));
        $this->assertSame('installing', TenantPackBinding::query()->where('tenant_id', $tableTenant->id)->firstOrFail()->binding_status);
        $this->assertSame('provisioning', $tableTenant->refresh()->status);
        $schemaTenant = $this->createTenant();
        $installer->install($schemaTenant->id, 'MOLD', null, [], 'act-schema', 1);
        DB::statement('drop schema "tenant_'.$schemaTenant->id.'" cascade');
        $schemaError = $this->expectInstallError('PACK_SELF_CHECK_FAILED', 422, fn () => $installer->activate($schemaTenant->id));
        $this->assertStringContainsString('does not exist', implode(' ', $schemaError->issues));
        $this->assertSame('installing', TenantPackBinding::query()->where('tenant_id', $schemaTenant->id)->firstOrFail()->binding_status);
        $frozenTenant = $this->createTenant();
        TenantPackBinding::create([
            'tenant_id' => $frozenTenant->id, 'pack_id' => 'MOLD', 'pack_version' => '1.0.0',
            'binding_status' => 'frozen', 'schema_name' => 'tenant_'.$frozenTenant->id,
        ]);
        $this->expectInstallError('PACK_TENANT_NOT_PROVISIONING', 409, fn () => $installer->activate($frozenTenant->id));
    }

    public function test_install_real_mold_draft_pack_creates_all_16_tables(): void
    {
        $result = $this->app->make(PackPublisher::class)->publish(base_path('packs/mold'), '1.0.0');
        $tenant = $this->createTenant();
        $installer = $this->app->make(PackInstaller::class);
        $record = $installer->install($tenant->id, 'MOLD', null, [], 'draft-16-1', 4);
        $this->assertSame('succeeded', $record->status);
        $this->assertSame(1, SysTenant::query()->whereKey($tenant->id)->where('status', 'provisioning')->count());
        $tables = $this->app->make(SchemaManager::class)->listTables('tenant_'.$tenant->id);
        $this->assertCount(16, $tables);
        $this->assertContains(SqlNaming::physicalTable('mold_project'), $tables);
        $this->assertSame(16, PackInstalledAsset::query()->where('asset_type', 'table')->count());
        $this->assertSame(1, PackInstalledDefinition::query()->where('def_type', 'state')->where('code', 'mold_project')->count());
        $this->assertSame(14, SysRole::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame(13, PackInstalledAsset::query()->where('asset_type', 'dictionary')->count());
        $this->assertSame(13, DictionaryItem::query()->distinct()->count('dict_code'));
        $this->assertSame(5, SysConfig::query()->where('tenant_id', $tenant->id)->where('scope', 'pack')->where('pack_id', 'MOLD')->count());
        $this->assertSame($result->registry->manifest_checksum, $record->preview_report['pack']['checksum'] ?? null);
    }

    /**
     * @return array{b5: int, b6: int, assets: int, definitions: int, roles: int, dicts: int, configs: int, logs: int}
     */
    private function tableCounts(): array
    {
        return [
            'b5' => TenantPackBinding::query()->count(),
            'b6' => PackOperationRecord::query()->count(),
            'assets' => PackInstalledAsset::query()->count(),
            'definitions' => PackInstalledDefinition::query()->count(),
            'roles' => SysRole::query()->count(),
            'dicts' => DictionaryItem::query()->count(),
            'configs' => SysConfig::query()->count(),
            'logs' => OperationLog::query()->count(),
        ];
    }

    private function publishFixture(): PackRegistry
    {
        return $this->app->make(PackPublisher::class)
            ->publish(base_path('tests/Fixtures/packs/mold'), '1.0.0')
            ->registry;
    }

    private function createTenant(string $status = 'provisioning'): SysTenant
    {
        $suffix = bin2hex(random_bytes(4));
        $tenant = SysTenant::create([
            'tenant_code' => 'T'.$suffix,
            'name' => 'Installer Tenant '.$suffix,
            'status' => $status,
            'timezone' => 'Asia/Shanghai',
            'locale' => 'zh-CN',
        ]);
        $this->tenantIds[] = $tenant->id;

        return $tenant;
    }

    private function makeIncompatible(PackRegistry $row, string $range): void
    {
        $manifest = $row->manifest;
        $manifest['core_version'] = $range;
        $row->manifest = $manifest;
        $row->core_version_range = $range;
        $row->save();
    }

    private function expectInstallError(string $code, int $status, callable $callback): PackInstallException
    {
        $caught = null;
        try {
            $callback();
        } catch (PackInstallException $exception) {
            $caught = $exception;
        }
        if (! $caught instanceof PackInstallException) {
            $this->fail("Expected PackInstallException [{$code}] was not thrown.");
        }
        $this->assertSame($code, $caught->errorCode);
        $this->assertSame($status, $caught->httpStatus);

        return $caught;
    }
}
