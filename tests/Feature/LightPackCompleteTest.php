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

class LightPackCompleteTest extends TestCase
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
        $exit = Artisan::call('pack:validate', ['path' => 'LIGHT']);
        $output = Artisan::output();
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Pack validation passed.', $output);
        $this->assertStringContainsString('Pack: LIGHT 照明灯具行业包 v1.0.0', $output);
        $this->assertStringContainsString('Checksum: ', $output);
        $this->assertStringContainsString('Counts: tables=20, roles=17, forms=30, automations=26, agents=9, dashboards=10', $output);
        $this->assertStringContainsString('0 error(s), 0 warning(s).', $output);

        $exit = Artisan::call('pack:validate', ['path' => 'LIGHT', '--json' => true]);
        $this->assertSame(0, $exit);
        $payload = $this->decodedArtisanOutput();
        $this->assertTrue($payload['valid'] ?? null);
        $this->assertSame('LIGHT', $payload['pack_id'] ?? null);
        $this->assertSame('1.0.0', $payload['version'] ?? null);
        $this->assertSame(
            ['tables' => 20, 'roles' => 17, 'forms' => 30, 'automations' => 26, 'agents' => 9, 'dashboards' => 10],
            $payload['counts'] ?? null,
        );
        $this->assertSame([], $payload['errors'] ?? null);
        $this->assertSame([], $payload['warnings'] ?? null);

        $validator = $this->app->make(PackManifestValidator::class);
        $result = $validator->validate(base_path('packs/light'));
        $this->assertTrue($result->isValid());
        $this->assertSame([], $result->warnings);
        $manifest = $result->requireManifest();
        $this->assertSame(
            ['tables' => 20, 'roles' => 17, 'forms' => 30, 'automations' => 26, 'agents' => 9, 'dashboards' => 10],
            $manifest->counts,
        );

        $registry = $this->app->make(PackPublisher::class)
            ->publish(base_path('packs/light'), '1.0.0')
            ->registry;
        $tenant = $this->wizardTenant();
        $installer = $this->app->make(PackInstaller::class);
        $report = $installer->preview($tenant->id, 'LIGHT', '1.0.0');

        $this->assertSame(['pack_id' => 'LIGHT', 'version' => '1.0.0', 'checksum' => $registry->manifest_checksum], $report['pack']);
        $this->assertTrue($report['compatible']);
        $this->assertSame([], $report['conflicts']);
        $this->assertSame('tenant_'.$tenant->id, $report['ddl']['schema']);
        $this->assertCount(20, $report['ddl']['tables']);
        $tableNames = array_column($report['ddl']['tables'], 'name');
        $this->assertContains(SqlNaming::physicalTable('lighting_order'), $tableNames);
        $this->assertContains(SqlNaming::physicalTable('lighting_design_task'), $tableNames);
        $this->assertContains(SqlNaming::physicalTable('lighting_bom'), $tableNames);
        $this->assertContains(SqlNaming::physicalTable('lighting_installation'), $tableNames);
        $this->assertGreaterThan(0, $report['ddl']['estimated_duration_ms']);
        $this->assertSame([
            'roles' => 17,
            'forms' => 30,
            'automations' => 26,
            'agents' => 9,
            'dashboards' => 10,
            'dictionaries' => 34,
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
        $this->assertSame(['installing', 'LIGHT', '1.0.0', $schema], [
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
        $this->assertCount(20, $tables);
        $this->assertContains(SqlNaming::physicalTable('lighting_order'), $tables);
        $this->assertContains(SqlNaming::physicalTable('lighting_design_task'), $tables);
        $this->assertContains(SqlNaming::physicalTable('lighting_bom'), $tables);
        $this->assertContains(SqlNaming::physicalTable('lighting_installation'), $tables);

        foreach (['table' => 20, 'dictionary' => 34, 'role' => 17, 'form' => 30, 'automation' => 26, 'agent' => 9, 'dashboard' => 10] as $type => $expected) {
            $this->assertSame($expected, PackInstalledAsset::query()
                ->where('tenant_id', $tenant->id)
                ->where('asset_type', $type)
                ->count(), $type);
        }
        $this->assertGreaterThan(0, PackInstalledAsset::query()->where('tenant_id', $tenant->id)->where('asset_type', 'index')->count());
        $this->assertGreaterThan(0, PackInstalledAsset::query()->where('tenant_id', $tenant->id)->where('asset_type', 'constraint')->count());

        foreach (['state' => 1, 'role' => 17, 'form' => 30, 'automation' => 26, 'agent' => 9, 'dashboard' => 10, 'poka_yoke' => 28] as $type => $expected) {
            $this->assertSame($expected, PackInstalledDefinition::query()
                ->where('tenant_id', $tenant->id)
                ->where('def_type', $type)
                ->count(), $type);
        }
        $this->assertSame(
            ['DB1', 'DB10', 'DB2', 'DB3', 'DB4', 'DB5', 'DB6', 'DB7', 'DB8', 'DB9'],
            PackInstalledDefinition::query()
                ->where('tenant_id', $tenant->id)
                ->where('def_type', 'dashboard')
                ->orderBy('code')
                ->pluck('code')
                ->all(),
        );
        $this->assertSame(
            ['G1', 'G2', 'G3', 'G4', 'G5', 'G6', 'G7', 'G8', 'G9'],
            PackInstalledDefinition::query()
                ->where('tenant_id', $tenant->id)
                ->where('def_type', 'agent')
                ->orderBy('code')
                ->pluck('code')
                ->all(),
        );

        $roleCodes = SysRole::query()->where('tenant_id', $tenant->id)->orderBy('role_code')->pluck('role_code')->all();
        sort($roleCodes);
        $this->assertSame(['R1', 'R10', 'R11', 'R12', 'R13', 'R14', 'R15', 'R16', 'R17', 'R2', 'R3', 'R4', 'R5', 'R6', 'R7', 'R8', 'R9'], $roleCodes);
        $this->assertSame(17, SysRole::query()->where('tenant_id', $tenant->id)->where('enabled', true)->count());
        $this->assertSame(17, SysRole::query()->where('tenant_id', $tenant->id)->where('pack_id', 'LIGHT')->count());

        $checker = $this->app->make(PackHealthChecker::class);
        $before = $checker->check($tenant->id);
        $this->assertTrue($before['ok'], implode("\n", $before['errors']));
        $this->assertSame([], $before['errors']);
        $this->assertSame('LIGHT', $before['pack_id']);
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
        $this->assertSame('LIGHT', $tenant->current_pack_id);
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
        $this->assertSame('LIGHT', $health['pack_id'] ?? null);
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
            ['DB1', 'DB10', 'DB2', 'DB3', 'DB4', 'DB5', 'DB6', 'DB7', 'DB8', 'DB9'],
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
        $this->assertSame(51, $widgetCount);

        $role = SysRole::query()->where('tenant_id', $tenant->id)->where('role_code', 'R1')->firstOrFail();
        $user = $this->makeUser($tenant);
        $this->assignRole($user, $role);
        $list = $this->app->make(DashboardQueryService::class)->listFor($user, $tenant->id);
        $this->assertSame(
            ['DB1', 'DB10', 'DB2', 'DB3', 'DB4', 'DB5', 'DB6', 'DB7', 'DB8', 'DB9'],
            array_column($list, 'code'),
        );
    }

    public function test_db1_returns_seeded_aggregates_and_writes_audit_log(): void
    {
        [$tenant] = $this->installRealPack();
        $this->app->make(PackInstaller::class)->activate($tenant->id, 1);

        $role = SysRole::query()->where('tenant_id', $tenant->id)->where('role_code', 'R1')->firstOrFail();
        $user = $this->makeUser($tenant);
        $this->assignRole($user, $role);

        $orderBase = [
            'tenant_id' => $tenant->id,
            'customer_id' => 101,
            'order_type' => 'standard_config',
            'quantity' => 100,
            'required_delivery_date' => '2026-03-01',
            'sales_followup_id' => $user->id,
        ];
        $o1 = $this->insertRow($tenant->id, 'lighting_order', $orderBase + ['order_no' => 'SO-001', 'status' => 'designing']);
        $o2 = $this->insertRow($tenant->id, 'lighting_order', $orderBase + ['order_no' => 'SO-002', 'status' => 'purchasing']);
        $o3 = $this->insertRow($tenant->id, 'lighting_order', array_merge($orderBase, ['order_no' => 'SO-003', 'status' => 'in_production', 'order_type' => 'custom_engineering']));
        $this->insertRow($tenant->id, 'lighting_order', array_merge($orderBase, ['order_no' => 'SO-004', 'status' => 'shipped', 'order_type' => 'engineering_project']));
        $this->insertRow($tenant->id, 'lighting_order', $orderBase + ['order_no' => 'SO-005', 'status' => 'completed']);
        $this->insertRow($tenant->id, 'lighting_order', array_merge($orderBase, ['order_no' => 'SO-006', 'status' => 'in_production', 'order_type' => 'custom_engineering']));

        $taskBase = [
            'tenant_id' => $tenant->id,
            'assignee_id' => $user->id,
            'plan_start' => '2026-01-02 08:00:00',
            'plan_finish' => '2026-01-10 18:00:00',
        ];
        $this->insertRow($tenant->id, 'lighting_design_task', $taskBase + ['order_id' => $o1, 'task_type' => 'optical', 'is_overdue' => true]);
        $this->insertRow($tenant->id, 'lighting_design_task', $taskBase + ['order_id' => $o2, 'task_type' => 'structural', 'is_overdue' => true]);
        $this->insertRow($tenant->id, 'lighting_design_task', $taskBase + ['order_id' => $o3, 'task_type' => 'power_driver', 'is_overdue' => true]);
        $this->insertRow($tenant->id, 'lighting_design_task', $taskBase + ['order_id' => $o1, 'task_type' => 'thermal', 'is_overdue' => false]);

        $poBase = [
            'tenant_id' => $tenant->id,
            'purchase_category' => 'led_chip',
            'buyer_id' => $user->id,
            'quantity' => 10,
            'unit' => '件',
            'plan_delivery_date' => '2026-02-01',
        ];
        $this->insertRow($tenant->id, 'lighting_purchase_order', $poBase + ['order_no' => 'PO-001', 'order_id' => $o1, 'arrival_status' => 'complete']);
        $this->insertRow($tenant->id, 'lighting_purchase_order', $poBase + ['order_no' => 'PO-002', 'order_id' => $o2, 'arrival_status' => 'complete']);
        $this->insertRow($tenant->id, 'lighting_purchase_order', $poBase + ['order_no' => 'PO-003', 'order_id' => $o3, 'arrival_status' => 'complete']);
        $this->insertRow($tenant->id, 'lighting_purchase_order', $poBase + ['order_no' => 'PO-004', 'order_id' => $o1, 'arrival_status' => 'partial']);
        $this->insertRow($tenant->id, 'lighting_purchase_order', $poBase + ['order_no' => 'PO-005', 'order_id' => $o2, 'arrival_status' => 'partial']);
        $this->insertRow($tenant->id, 'lighting_purchase_order', $poBase + ['order_no' => 'PO-006', 'order_id' => $o3, 'arrival_status' => 'not_arrived']);

        $dashboards = $this->app->make(DashboardQueryService::class);
        $result = $dashboards->data($user, $tenant->id, 'DB1', [], 'req-light-db1');
        $this->assertStringContainsString('T', $result['generated_at']);
        $this->assertSame(
            ['order_total', 'order_status', 'order_type', 'design_overdue', 'purchase_arrival'],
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

        $total = $widgets['order_total'];
        $this->assertSame('stat', $total['type'] ?? null);
        $this->assertSame('订单总数', $total['title'] ?? null);
        $totalData = $this->map($total['data'] ?? null, 'order_total data');
        $this->assertSame(['items'], array_keys($totalData));
        $items = $this->listOfMaps($totalData['items'] ?? null, 'order_total items');
        $this->assertCount(1, $items);
        $this->assertSame(6, $items[0]['order_count'] ?? null);
        $this->assertSame(1, $total['total'] ?? null);

        $statusWidget = $widgets['order_status'];
        $this->assertSame('bar', $statusWidget['type'] ?? null);
        $this->assertSame('订单状态分布', $statusWidget['title'] ?? null);
        $this->assertGroupedWidget($statusWidget, 'order_count', ['completed', 'designing', 'in_production', 'purchasing', 'shipped'], [1, 1, 2, 1, 1], 5);
        $this->assertSame(['route' => '/light/orders', 'params' => ['status' => '$status']], $statusWidget['drilldown'] ?? null);

        $typeWidget = $widgets['order_type'];
        $this->assertSame('pie', $typeWidget['type'] ?? null);
        $this->assertSame('订单类型分布', $typeWidget['title'] ?? null);
        $this->assertGroupedWidget($typeWidget, 'order_count', ['standard_config', 'custom_engineering', 'engineering_project'], [3, 2, 1], 3);

        $overdueWidget = $widgets['design_overdue'];
        $this->assertSame('stat', $overdueWidget['type'] ?? null);
        $this->assertSame('设计超时任务数', $overdueWidget['title'] ?? null);
        $overdueData = $this->map($overdueWidget['data'] ?? null, 'design_overdue data');
        $overdueItems = $this->listOfMaps($overdueData['items'] ?? null, 'design_overdue items');
        $this->assertCount(1, $overdueItems);
        $this->assertSame(3, $overdueItems[0]['task_count'] ?? null);
        $this->assertSame(1, $overdueWidget['total'] ?? null);

        $arrivalWidget = $widgets['purchase_arrival'];
        $this->assertSame('bar', $arrivalWidget['type'] ?? null);
        $this->assertSame('采购到货状态', $arrivalWidget['title'] ?? null);
        $this->assertGroupedWidget($arrivalWidget, 'order_count', ['complete', 'partial', 'not_arrived'], [3, 2, 1], 3);

        $log = OperationLog::query()
            ->where('action', 'dashboard.data')
            ->where('object_type', 'dashboard')
            ->where('object_id', 'DB1')
            ->where('request_id', 'req-light-db1')
            ->first();
        $this->assertNotNull($log);
        $this->assertSame('human', $log->actor_type);
        $this->assertSame((int) $user->id, $log->actor_id);
        $this->assertSame($tenant->id, (int) $log->tenant_id);
        $this->assertSame('LIGHT', $log->pack_id);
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
            ->publish(base_path('packs/light'), '1.0.0')
            ->registry;
        $tenant = $this->wizardTenant();
        $record = $this->app->make(PackInstaller::class)->install(
            $tenant->id,
            'LIGHT',
            '1.0.0',
            [],
            'light-complete-'.bin2hex(random_bytes(4)),
            1,
        );
        $this->assertSame('succeeded', $record->status);
        $this->assertSame('install', $record->op_type);
        $this->assertSame('LIGHT', $record->to_pack_id);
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
