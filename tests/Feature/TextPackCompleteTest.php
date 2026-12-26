<?php

namespace Tests\Feature;

use App\Domain\Dashboard\DashboardDefinitionLoader;
use App\Domain\Dashboard\DashboardQueryService;
use App\Domain\Pack\PackHealthChecker;
use App\Domain\Pack\PackInstaller;
use App\Domain\Pack\PackManifestValidator;
use App\Domain\Pack\PackPublisher;
use App\Domain\Pack\SqlNaming;
use App\Domain\Query\QueryDsl;
use App\Domain\Record\EntitySchema;
use App\Domain\Record\EntitySchemaLoader;
use App\Domain\Tenancy\SchemaManager;
use App\Models\OperationLog;
use App\Models\PackInstalledAsset;
use App\Models\PackInstalledDefinition;
use App\Models\PackOperationRecord;
use App\Models\PackRegistry;
use App\Models\SysRole;
use App\Models\SysTenant;
use App\Models\TenantPackBinding;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\PackTestHelpers;
use Tests\Support\TenantWizardFixtures;
use Tests\TestCase;

class TextPackCompleteTest extends TestCase
{
    use PackTestHelpers;
    use RefreshDatabase;
    use TenantWizardFixtures;

    protected function tearDown(): void
    {
        $this->cleanupWizardSchemas();
        parent::tearDown();
    }

    public function test_pack_validate_cli_and_preview_report(): void
    {
        $exit = Artisan::call('pack:validate', ['path' => 'TEXT']);
        $output = Artisan::output();
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Pack validation passed.', $output);
        $this->assertStringContainsString('Pack: TEXT 纺织行业包 v1.0.0', $output);
        $this->assertStringContainsString('Checksum: ', $output);
        $this->assertStringContainsString('Counts: tables=22, roles=16, forms=32, automations=24, agents=8, dashboards=9', $output);
        $this->assertStringContainsString('0 error(s), 0 warning(s).', $output);

        $exit = Artisan::call('pack:validate', ['path' => 'TEXT', '--json' => true]);
        $this->assertSame(0, $exit);
        $payload = $this->decodedArtisanOutput();
        $this->assertTrue($payload['valid'] ?? null);
        $this->assertSame('TEXT', $payload['pack_id'] ?? null);
        $this->assertSame('1.0.0', $payload['version'] ?? null);
        $this->assertSame(
            ['tables' => 22, 'roles' => 16, 'forms' => 32, 'automations' => 24, 'agents' => 8, 'dashboards' => 9],
            $payload['counts'] ?? null,
        );
        $this->assertSame([], $payload['errors'] ?? null);
        $this->assertSame([], $payload['warnings'] ?? null);

        $validator = $this->app->make(PackManifestValidator::class);
        $result = $validator->validate(base_path('packs/text'));
        $this->assertTrue($result->isValid());
        $this->assertSame([], $result->warnings);
        $manifest = $result->requireManifest();
        $this->assertSame(
            ['tables' => 22, 'roles' => 16, 'forms' => 32, 'automations' => 24, 'agents' => 8, 'dashboards' => 9],
            $manifest->counts,
        );

        $registry = $this->app->make(PackPublisher::class)
            ->publish(base_path('packs/text'), '1.0.0')
            ->registry;
        $tenant = $this->wizardTenant();
        $installer = $this->app->make(PackInstaller::class);
        $report = $installer->preview($tenant->id, 'TEXT', '1.0.0');

        $this->assertSame(['pack_id' => 'TEXT', 'version' => '1.0.0', 'checksum' => $registry->manifest_checksum], $report['pack']);
        $this->assertTrue($report['compatible']);
        $this->assertSame([], $report['conflicts']);
        $this->assertSame('tenant_'.$tenant->id, $report['ddl']['schema']);
        $this->assertCount(22, $report['ddl']['tables']);
        $tableNames = array_column($report['ddl']['tables'], 'name');
        $this->assertContains(SqlNaming::physicalTable('fabric_master'), $tableNames);
        $this->assertContains(SqlNaming::physicalTable('process_design'), $tableNames);
        $this->assertContains(SqlNaming::physicalTable('material_purchase'), $tableNames);
        $this->assertContains(SqlNaming::physicalTable('packing_inbound'), $tableNames);
        $this->assertContains(SqlNaming::physicalTable('dye_lot_roll'), $tableNames);
        $this->assertGreaterThan(0, $report['ddl']['estimated_duration_ms']);
        $this->assertSame([
            'roles' => 16,
            'forms' => 32,
            'automations' => 24,
            'agents' => 8,
            'dashboards' => 9,
            'dictionaries' => 33,
            'seed_rows' => 0,
        ], $report['resources']);
        $this->assertSame(['timezone' => 'Asia/Shanghai', 'attachment_max_mb' => 20, 'scan_interval_min' => 10], $report['defaults']);
        $this->assertSame([], $report['fallbacks']);
        $this->assertSame(['drop_schema:tenant_'.$tenant->id, 'delete_pack_binding', 'revoke_seed'], $report['rollback_plan']);

        $this->assertFalse($this->app->make(SchemaManager::class)->schemaExists('tenant_'.$tenant->id));
        $residue = DB::select(
            'select nspname from pg_catalog.pg_namespace where nspname = ? or nspname like ?',
            ['tenant_'.$tenant->id, 'preview_'.$tenant->id.'_%'],
        );
        $this->assertSame([], $residue);
        $this->assertSame(0, TenantPackBinding::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame(0, PackOperationRecord::query()->count());
        $this->assertSame(0, PackInstalledAsset::query()->count());
        $this->assertSame(0, PackInstalledDefinition::query()->count());
        $this->assertSame(0, SysRole::query()->where('tenant_id', $tenant->id)->count());
        $this->assertSame('provisioning', $tenant->refresh()->status);
    }

    public function test_install_activate_and_health_check_complete_pack(): void
    {
        [$tenant, $registry] = $this->installRealPack();
        $schema = 'tenant_'.$tenant->id;
        $schemas = $this->app->make(SchemaManager::class);

        $binding = TenantPackBinding::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame(['installing', 'TEXT', '1.0.0', $schema], [
            $binding->binding_status,
            $binding->pack_id,
            $binding->pack_version,
            $binding->schema_name,
        ]);
        $this->assertNotNull($binding->installed_at);
        $this->assertNull($binding->activated_at);
        $this->assertSame($registry->manifest_checksum, $binding->config_snapshot['manifest_checksum'] ?? null);

        $tenant->refresh();
        $this->assertSame('provisioning', $tenant->status);
        $this->assertNull($tenant->current_pack_id);
        $this->assertTrue($schemas->schemaExists($schema));
        $tables = $schemas->listTables($schema);
        $this->assertCount(22, $tables);
        $this->assertContains(SqlNaming::physicalTable('fabric_master'), $tables);
        $this->assertContains(SqlNaming::physicalTable('process_design'), $tables);
        $this->assertContains(SqlNaming::physicalTable('material_purchase'), $tables);
        $this->assertContains(SqlNaming::physicalTable('packing_inbound'), $tables);
        $this->assertContains(SqlNaming::physicalTable('dye_lot_roll'), $tables);

        foreach (['table' => 22, 'dictionary' => 33, 'role' => 16, 'form' => 32, 'automation' => 24, 'agent' => 8, 'dashboard' => 9] as $type => $expected) {
            $this->assertSame($expected, PackInstalledAsset::query()
                ->where('tenant_id', $tenant->id)
                ->where('asset_type', $type)
                ->count(), $type);
        }
        $this->assertGreaterThan(0, PackInstalledAsset::query()->where('tenant_id', $tenant->id)->where('asset_type', 'index')->count());
        $this->assertGreaterThan(0, PackInstalledAsset::query()->where('tenant_id', $tenant->id)->where('asset_type', 'constraint')->count());

        foreach (['state' => 1, 'role' => 16, 'form' => 32, 'automation' => 24, 'agent' => 8, 'dashboard' => 9, 'poka_yoke' => 0] as $type => $expected) {
            $this->assertSame($expected, PackInstalledDefinition::query()
                ->where('tenant_id', $tenant->id)
                ->where('def_type', $type)
                ->count(), $type);
        }
        $this->assertSame(
            ['DB1', 'DB2', 'DB3', 'DB4', 'DB5', 'DB6', 'DB7', 'DB8', 'DB9'],
            PackInstalledDefinition::query()
                ->where('tenant_id', $tenant->id)
                ->where('def_type', 'dashboard')
                ->orderBy('code')
                ->pluck('code')
                ->all(),
        );
        $this->assertSame(
            ['G1', 'G2', 'G3', 'G4', 'G5', 'G6', 'G7', 'G8'],
            PackInstalledDefinition::query()
                ->where('tenant_id', $tenant->id)
                ->where('def_type', 'agent')
                ->orderBy('code')
                ->pluck('code')
                ->all(),
        );

        $roleCodes = SysRole::query()->where('tenant_id', $tenant->id)->orderBy('role_code')->pluck('role_code')->all();
        sort($roleCodes);
        $this->assertSame(['R1', 'R10', 'R11', 'R12', 'R13', 'R14', 'R15', 'R16', 'R2', 'R3', 'R4', 'R5', 'R6', 'R7', 'R8', 'R9'], $roleCodes);
        $this->assertSame(16, SysRole::query()->where('tenant_id', $tenant->id)->where('enabled', true)->count());
        $this->assertSame(16, SysRole::query()->where('tenant_id', $tenant->id)->where('pack_id', 'TEXT')->count());

        $checker = $this->app->make(PackHealthChecker::class);
        $before = $checker->check($tenant->id);
        $this->assertTrue($before['ok'], implode("\n", $before['errors']));
        $this->assertSame([], $before['errors']);
        $this->assertSame('TEXT', $before['pack_id']);
        $this->assertSame('1.0.0', $before['pack_version']);
        $this->assertSame('installing', $before['binding_status']);
        $this->assertSame(
            ['tenant', 'binding', 'manifest', 'schema', 'tables', 'columns', 'indexes', 'constraints', 'roles', 'definitions', 'dictionaries', 'config'],
            array_column($before['checks'], 'name'),
        );
        foreach ($before['checks'] as $check) {
            $this->assertTrue($check['ok'], $check['name']);
        }

        $installer = $this->app->make(PackInstaller::class);
        $activated = $installer->activate($tenant->id, 9);
        $this->assertSame($binding->id, $activated->id);
        $this->assertSame('active', $activated->binding_status);
        $this->assertNotNull($activated->activated_at);
        $tenant->refresh();
        $this->assertSame('active', $tenant->status);
        $this->assertSame('TEXT', $tenant->current_pack_id);
        $this->assertSame('1.0.0', $tenant->current_pack_version);

        $logs = OperationLog::query()->where('action', 'pack.activate')->get();
        $this->assertCount(1, $logs);
        $this->assertSame('tenant_pack_binding', $logs[0]->object_type);
        $this->assertSame((string) $binding->id, $logs[0]->object_id);
        $this->assertSame('installing', $logs[0]->before_json['binding_status'] ?? null);
        $this->assertSame('active', $logs[0]->after_json['binding_status'] ?? null);

        $after = $checker->check($tenant->id);
        $this->assertTrue($after['ok'], implode("\n", $after['errors']));
        $this->assertSame([], $after['errors']);
        $this->assertSame('active', $after['binding_status']);
        $this->assertSame('status=active', $after['checks'][0]['detail'] ?? null);

        $exit = Artisan::call('pack:health', ['--tenant' => (string) $tenant->id, '--json' => true]);
        $this->assertSame(0, $exit);
        $health = $this->decodedArtisanOutput();
        $this->assertTrue($health['ok'] ?? null);
        $this->assertSame('TEXT', $health['pack_id'] ?? null);
        $this->assertSame('active', $health['binding_status'] ?? null);

        $again = $installer->activate($tenant->id, 11);
        $this->assertSame($binding->id, $again->id);
        $this->assertSame('active', $again->binding_status);
        $this->assertSame(1, OperationLog::query()->where('action', 'pack:activate')->orWhere('action', 'pack.activate')->count());
    }

    public function test_all_dashboard_widgets_normalize_against_installed_schemas(): void
    {
        [$tenant] = $this->installRealPack();
        $this->app->make(PackInstaller::class)->activate($tenant->id, 1);

        $definitions = $this->app->make(DashboardDefinitionLoader::class)->all($tenant->id);
        $this->assertSame(
            ['DB1', 'DB2', 'DB3', 'DB4', 'DB5', 'DB6', 'DB7', 'DB8', 'DB9'],
            array_column($definitions, 'code'),
        );

        $loader = $this->app->make(EntitySchemaLoader::class);
        /** @var array<string, EntitySchema> $schemas */
        $schemas = [];
        $widgetCount = 0;

        foreach ($definitions as $definition) {
            $code = (string) $definition['code'];
            $widgets = $definition['widgets'] ?? null;
            $this->assertIsArray($widgets, "dashboard {$code} widgets");
            $this->assertNotEmpty($widgets);
            $keys = [];

            foreach ($widgets as $widget) {
                $this->assertIsArray($widget);
                /** @var array<string, mixed> $widget */
                $widgetCount++;
                $key = $widget['key'] ?? null;
                $this->assertIsString($key);
                $this->assertNotContains($key, $keys, "dashboard {$code} duplicate widget {$key}");
                $keys[] = $key;

                $query = $widget['query'] ?? null;
                $this->assertIsArray($query);
                /** @var array<string, mixed> $query */
                $entity = $query['entity'] ?? null;
                $this->assertIsString($entity, "dashboard {$code}.{$key} entity");
                $schemas[$entity] ??= $loader->load($tenant->id, $entity);
                $normalized = QueryDsl::normalize($schemas[$entity], $query, 1000, $entity);
                $this->assertNotEmpty($normalized['aggregates'], "dashboard {$code}.{$key} aggregates");
                $this->assertGreaterThan(0, $normalized['limit']);
            }
        }
        $this->assertSame(39, $widgetCount);

        $role = SysRole::query()->where('tenant_id', $tenant->id)->where('role_code', 'R1')->firstOrFail();
        $user = $this->makeUser($tenant);
        $this->assignRole($user, $role);
        $list = $this->app->make(DashboardQueryService::class)->listFor($user, $tenant->id);
        $this->assertSame(['DB1', 'DB2', 'DB3', 'DB4', 'DB5', 'DB6', 'DB7', 'DB8', 'DB9'], array_column($list, 'code'));
    }

    public function test_db1_returns_seeded_aggregates_and_writes_audit_log(): void
    {
        [$tenant] = $this->installRealPack();
        $this->app->make(PackInstaller::class)->activate($tenant->id, 1);

        $role = SysRole::query()->where('tenant_id', $tenant->id)->where('role_code', 'R1')->firstOrFail();
        $user = $this->makeUser($tenant);
        $this->assignRole($user, $role);

        $fabricBase = [
            'tenant_id' => $tenant->id,
            'customer_id' => 101,
            'style_no' => 'ST-2026-001',
            'color_no' => 'C-001',
            'order_qty' => 100,
            'unit' => '米',
            'original_delivery_date' => '2026-01-01',
            'planned_delivery_date' => '2026-03-01',
        ];
        $f1 = $this->insertRow($tenant->id, 'fabric_master', $fabricBase + ['fabric_no' => 'BL-001', 'order_no' => 'DD-001', 'status' => 'process_designing', 'processing_mode' => 'internal']);
        $f2 = $this->insertRow($tenant->id, 'fabric_master', $fabricBase + ['fabric_no' => 'BL-002', 'order_no' => 'DD-002', 'status' => 'pending_schedule', 'processing_mode' => 'internal']);
        $f3 = $this->insertRow($tenant->id, 'fabric_master', $fabricBase + ['fabric_no' => 'BL-003', 'order_no' => 'DD-003', 'status' => 'sampling_confirming', 'processing_mode' => 'outsourced']);
        $this->insertRow($tenant->id, 'fabric_master', $fabricBase + ['fabric_no' => 'BL-004', 'order_no' => 'DD-004', 'status' => 'completed', 'processing_mode' => 'internal']);
        $f5 = $this->insertRow($tenant->id, 'fabric_master', $fabricBase + ['fabric_no' => 'BL-005', 'order_no' => 'DD-005', 'status' => 'weaving', 'processing_mode' => 'internal']);

        $inspectionBase = [
            'tenant_id' => $tenant->id,
            'inspection_stage' => 'finished',
            'inspection_type' => 'fabric_inspection',
            'inspected_qty' => 50,
            'judge_id' => $user->id,
            'inspection_date' => '2026-02-10',
        ];
        $this->insertRow($tenant->id, 'inspection_record', $inspectionBase + ['fabric_id' => $f1, 'grade' => 'first_grade']);
        $this->insertRow($tenant->id, 'inspection_record', $inspectionBase + ['fabric_id' => $f2, 'grade' => 'first_grade']);
        $this->insertRow($tenant->id, 'inspection_record', $inspectionBase + ['fabric_id' => $f5, 'grade' => 'second_grade']);

        $settlementBase = [
            'tenant_id' => $tenant->id,
            'fabric_id' => $f3,
            'delivery_date' => '2026-02-01',
            'shipped_qty' => 10,
            'unit' => '米',
            'sign_status' => 'signed',
        ];
        $this->insertRow($tenant->id, 'shipment_settlement', $settlementBase + ['shipment_no' => 'SP-001', 'settlement_status' => 'pending_reconciliation']);
        $this->insertRow($tenant->id, 'shipment_settlement', $settlementBase + ['shipment_no' => 'SP-002', 'settlement_status' => 'pending_reconciliation']);
        $this->insertRow($tenant->id, 'shipment_settlement', $settlementBase + ['shipment_no' => 'SP-003', 'settlement_status' => 'confirmed']);

        $dashboards = $this->app->make(DashboardQueryService::class);
        $result = $dashboards->data($user, $tenant->id, 'DB1', [], 'req-text-db1');
        $this->assertStringContainsString('T', $result['generated_at']);
        $this->assertSame(
            ['fabric_total', 'fabric_status', 'processing_mode', 'inspection_grade', 'settlement_status'],
            array_column($result['widgets'], 'key'),
        );

        /** @var array<string, array<string, mixed>> $widgets */
        $widgets = [];
        foreach ($result['widgets'] as $widget) {
            /** @var array<string, mixed> $widget */
            $key = $widget['key'] ?? null;
            $this->assertIsString($key);
            $widgets[$key] = $widget;
        }

        $total = $widgets['fabric_total'];
        $this->assertSame('stat', $total['type'] ?? null);
        $this->assertSame('布号总数', $total['title'] ?? null);
        $totalData = $this->map($total['data'] ?? null, 'fabric_total data');
        $this->assertSame(['items'], array_keys($totalData));
        $items = $this->listOfMaps($totalData['items'] ?? null, 'fabric_total items');
        $this->assertCount(1, $items);
        $this->assertSame(5, $items[0]['fabric_count'] ?? null);
        $this->assertSame(1, $total['total'] ?? null);

        $statusWidget = $widgets['fabric_status'];
        $this->assertSame('bar', $statusWidget['type'] ?? null);
        $this->assertSame('布号状态分布', $statusWidget['title'] ?? null);
        $this->assertGroupedWidget($statusWidget, 'fabric_count', ['completed', 'pending_schedule', 'process_designing', 'sampling_confirming', 'weaving'], [1, 1, 1, 1, 1], 5);
        $this->assertSame(['route' => '/text/fabrics', 'params' => ['status' => '$status']], $statusWidget['drilldown'] ?? null);

        $modeWidget = $widgets['processing_mode'];
        $this->assertSame('pie', $modeWidget['type'] ?? null);
        $this->assertSame('生产方式分布', $modeWidget['title'] ?? null);
        $this->assertGroupedWidget($modeWidget, 'fabric_count', ['internal', 'outsourced'], [3, 1], 2);

        $gradeWidget = $widgets['inspection_grade'];
        $this->assertSame('bar', $gradeWidget['type'] ?? null);
        $this->assertSame('成品检验等级分布', $gradeWidget['title'] ?? null);
        $this->assertGroupedWidget($gradeWidget, 'inspection_count', ['first_grade', 'second_grade'], [2, 1], 2);
        $drilldown = $this->map($gradeWidget['drilldown'] ?? null, 'inspection_grade drilldown');
        $this->assertSame('/text/inspections', $drilldown['route'] ?? null);

        $settlementWidget = $widgets['settlement_status'];
        $this->assertSame('bar', $settlementWidget['type'] ?? null);
        $this->assertSame('出货对账状态分布', $settlementWidget['title'] ?? null);
        $this->assertGroupedWidget($settlementWidget, 'settlement_count', ['pending_reconciliation', 'confirmed'], [2, 1], 2);

        $log = OperationLog::query()
            ->where('action', 'dashboard.data')
            ->where('object_type', 'dashboard')
            ->where('object_id', 'DB1')
            ->where('request_id', 'req-text-db1')
            ->first();
        $this->assertNotNull($log);
        $this->assertSame('human', $log->actor_type);
        $this->assertSame((int) $user->id, $log->actor_id);
        $this->assertSame($tenant->id, (int) $log->tenant_id);
        $this->assertSame('TEXT', $log->pack_id);
        $this->assertSame('1.0.0', $log->pack_version);
        $this->assertIsArray($log->after_json);
        $this->assertSame(5, $log->after_json['widgets'] ?? null);
        $this->assertSame(['date_to' => null, 'date_from' => null], $log->after_json['params'] ?? null);
    }

    /**
     * @return array{0: SysTenant, 1: PackRegistry}
     */
    private function installRealPack(): array
    {
        $registry = $this->app->make(PackPublisher::class)
            ->publish(base_path('packs/text'), '1.0.0')
            ->registry;
        $tenant = $this->wizardTenant();
        $record = $this->app->make(PackInstaller::class)->install(
            $tenant->id,
            'TEXT',
            '1.0.0',
            [],
            'text-complete-'.bin2hex(random_bytes(4)),
            1,
        );
        $this->assertSame('succeeded', $record->status);
        $this->assertSame('install', $record->op_type);
        $this->assertSame('TEXT', $record->to_pack_id);
        $this->assertSame('1.0.0', $record->to_version);

        return [$tenant, $registry];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function insertRow(int $tenantId, string $table, array $data): int
    {
        $schema = 'tenant_'.$tenantId;
        $columns = array_keys($data);
        $quoted = array_map(static fn (string $column): string => SqlNaming::quote($column), $columns);
        $placeholders = implode(', ', array_fill(0, count($columns), '?'));
        $sql = 'insert into '.SqlNaming::quote($schema).'.'.SqlNaming::quote(SqlNaming::physicalTable($table))
            .' ('.implode(', ', $quoted).') values ('.$placeholders.') returning id';
        $rows = DB::select($sql, array_values($data));
        $this->assertNotEmpty($rows);
        $row = (array) $rows[0];
        $this->assertArrayHasKey('id', $row);
        $this->assertIsNumeric($row['id']);

        return (int) $row['id'];
    }

    /**
     * @param  array<string, mixed>  $widget
     * @param  list<string>  $labels
     * @param  list<int>  $values
     */
    private function assertGroupedWidget(array $widget, string $series, array $labels, array $values, int $total): void
    {
        $data = $this->map($widget['data'] ?? null, 'grouped widget data');
        $this->assertSame($labels, $data['labels'] ?? null);
        $seriesList = $this->listOfMaps($data['series'] ?? null, 'grouped widget series');
        $this->assertCount(1, $seriesList);
        $this->assertSame($series, $seriesList[0]['name'] ?? null);
        $this->assertSame($values, $seriesList[0]['data'] ?? null);
        $this->assertSame($total, $widget['total'] ?? null);
    }
}
