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

class ConsPackCompleteTest extends TestCase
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
        $exit = Artisan::call('pack:validate', ['path' => 'CONS']);
        $output = Artisan::output();
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Pack validation passed.', $output);
        $this->assertStringContainsString('Pack: CONS 3C行业包 v1.0.0', $output);
        $this->assertStringContainsString('Checksum: ', $output);
        $this->assertStringContainsString('Counts: tables=25, roles=17, forms=30, automations=26, agents=9, dashboards=10', $output);
        $this->assertStringContainsString('0 error(s), 0 warning(s).', $output);

        $exit = Artisan::call('pack:validate', ['path' => 'CONS', '--json' => true]);
        $this->assertSame(0, $exit);
        $payload = $this->decodedArtisanOutput();
        $this->assertTrue($payload['valid'] ?? null);
        $this->assertSame('CONS', $payload['pack_id'] ?? null);
        $this->assertSame('1.0.0', $payload['version'] ?? null);
        $this->assertSame(
            ['tables' => 25, 'roles' => 17, 'forms' => 30, 'automations' => 26, 'agents' => 9, 'dashboards' => 10],
            $payload['counts'] ?? null,
        );
        $this->assertSame([], $payload['errors'] ?? null);
        $this->assertSame([], $payload['warnings'] ?? null);

        $validator = $this->app->make(PackManifestValidator::class);
        $result = $validator->validate(base_path('packs/cons'));
        $this->assertTrue($result->isValid());
        $this->assertSame([], $result->warnings);
        $manifest = $result->requireManifest();
        $this->assertSame(
            ['tables' => 25, 'roles' => 17, 'forms' => 30, 'automations' => 26, 'agents' => 9, 'dashboards' => 10],
            $manifest->counts,
        );

        $registry = $this->app->make(PackPublisher::class)
            ->publish(base_path('packs/cons'), '1.0.0')
            ->registry;
        $tenant = $this->wizardTenant();
        $installer = $this->app->make(PackInstaller::class);
        $report = $installer->preview($tenant->id, 'CONS', '1.0.0');

        $this->assertSame(['pack_id' => 'CONS', 'version' => '1.0.0', 'checksum' => $registry->manifest_checksum], $report['pack']);
        $this->assertTrue($report['compatible']);
        $this->assertSame([], $report['conflicts']);
        $this->assertSame('tenant_'.$tenant->id, $report['ddl']['schema']);
        $this->assertCount(25, $report['ddl']['tables']);
        $tableNames = array_column($report['ddl']['tables'], 'name');
        $this->assertContains(SqlNaming::physicalTable('work_order'), $tableNames);
        $this->assertContains(SqlNaming::physicalTable('production_task'), $tableNames);
        $this->assertContains(SqlNaming::physicalTable('incoming_inspection'), $tableNames);
        $this->assertContains(SqlNaming::physicalTable('shipment_record'), $tableNames);
        $this->assertGreaterThan(0, $report['ddl']['estimated_duration_ms']);
        $this->assertSame([
            'roles' => 17,
            'forms' => 30,
            'automations' => 26,
            'agents' => 9,
            'dashboards' => 10,
            'dictionaries' => 23,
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
        $this->assertSame(['installing', 'CONS', '1.0.0', $schema], [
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
        $this->assertCount(25, $tables);
        $this->assertContains(SqlNaming::physicalTable('work_order'), $tables);
        $this->assertContains(SqlNaming::physicalTable('production_task'), $tables);
        $this->assertContains(SqlNaming::physicalTable('incoming_inspection'), $tables);
        $this->assertContains(SqlNaming::physicalTable('shipment_record'), $tables);

        foreach (['table' => 25, 'dictionary' => 23, 'role' => 17, 'form' => 30, 'automation' => 26, 'agent' => 9, 'dashboard' => 10] as $type => $expected) {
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

        $roleCodes = SysRole::query()->where('tenant_id', $tenant->id)->pluck('role_code')->all();
        sort($roleCodes);
        $this->assertSame(['R1', 'R10', 'R11', 'R12', 'R13', 'R14', 'R15', 'R16', 'R17', 'R2', 'R3', 'R4', 'R5', 'R6', 'R7', 'R8', 'R9'], $roleCodes);
        $this->assertSame(17, SysRole::query()->where('tenant_id', $tenant->id)->where('enabled', true)->count());
        $this->assertSame(17, SysRole::query()->where('tenant_id', $tenant->id)->where('pack_id', 'CONS')->count());

        $checker = $this->app->make(PackHealthChecker::class);
        $before = $checker->check($tenant->id);
        $this->assertTrue($before['ok'], implode("\n", $before['errors']));
        $this->assertSame([], $before['errors']);
        $this->assertSame('CONS', $before['pack_id']);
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
        $this->assertSame('CONS', $tenant->current_pack_id);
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
        $this->assertSame('CONS', $health['pack_id'] ?? null);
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
        $expectedCodes = ['DB1', 'DB10', 'DB2', 'DB3', 'DB4', 'DB5', 'DB6', 'DB7', 'DB8', 'DB9'];
        $this->assertSame($expectedCodes, array_column($definitions, 'code'));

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
        $this->assertSame(58, $widgetCount);

        $role = SysRole::query()->where('tenant_id', $tenant->id)->where('role_code', 'R1')->firstOrFail();
        $user = $this->makeUser($tenant);
        $this->assignRole($user, $role);
        $list = $this->app->make(DashboardQueryService::class)->listFor($user, $tenant->id);
        $this->assertSame($expectedCodes, array_column($list, 'code'));
    }

    public function test_db1_returns_seeded_aggregates_and_writes_audit_log(): void
    {
        [$tenant] = $this->installRealPack();
        $this->app->make(PackInstaller::class)->activate($tenant->id, 1);

        $role = SysRole::query()->where('tenant_id', $tenant->id)->where('role_code', 'R1')->firstOrFail();
        $user = $this->makeUser($tenant);
        $this->assignRole($user, $role);

        $productId = $this->insertRow($tenant->id, 'product_master', [
            'tenant_id' => $tenant->id,
            'product_code' => 'P-001',
            'product_name' => '3C 主板',
        ]);
        $workOrderBase = [
            'tenant_id' => $tenant->id,
            'customer_id' => 101,
            'product_id' => $productId,
            'plan_start' => '2026-01-01',
            'plan_finish' => '2026-03-01',
        ];
        $w1 = $this->insertRow($tenant->id, 'work_order', $workOrderBase + ['work_order_no' => 'WO-001', 'work_order_type' => 'npi_trial', 'npi_stage' => 'evt', 'status' => 'pending_initiation']);
        $w2 = $this->insertRow($tenant->id, 'work_order', $workOrderBase + ['work_order_no' => 'WO-002', 'work_order_type' => 'npi_trial', 'npi_stage' => 'evt', 'status' => 'in_production']);
        $w3 = $this->insertRow($tenant->id, 'work_order', $workOrderBase + ['work_order_no' => 'WO-003', 'work_order_type' => 'npi_trial', 'npi_stage' => 'dvt', 'status' => 'in_production']);
        $w4 = $this->insertRow($tenant->id, 'work_order', $workOrderBase + ['work_order_no' => 'WO-004', 'work_order_type' => 'mass_production', 'npi_stage' => 'mp', 'status' => 'in_production']);
        $w5 = $this->insertRow($tenant->id, 'work_order', $workOrderBase + ['work_order_no' => 'WO-005', 'work_order_type' => 'mass_production', 'npi_stage' => 'mp', 'status' => 'in_production']);
        $this->insertRow($tenant->id, 'work_order', $workOrderBase + ['work_order_no' => 'WO-006', 'work_order_type' => 'mass_production', 'npi_stage' => 'mp', 'status' => 'pending_production']);
        $this->insertRow($tenant->id, 'work_order', $workOrderBase + ['work_order_no' => 'WO-007', 'work_order_type' => 'mass_production', 'npi_stage' => 'mp', 'status' => 'pending_production']);

        $taskBase = ['tenant_id' => $tenant->id];
        $this->insertRow($tenant->id, 'production_task', $taskBase + ['task_no' => 'T-001', 'work_order_id' => $w1, 'process_type' => 'smt', 'has_exception' => true]);
        $this->insertRow($tenant->id, 'production_task', $taskBase + ['task_no' => 'T-002', 'work_order_id' => $w2, 'process_type' => 'smt', 'has_exception' => true]);
        $this->insertRow($tenant->id, 'production_task', $taskBase + ['task_no' => 'T-003', 'work_order_id' => $w3, 'process_type' => 'dip', 'has_exception' => true]);
        $this->insertRow($tenant->id, 'production_task', $taskBase + ['task_no' => 'T-004', 'work_order_id' => $w4, 'process_type' => 'assembly', 'has_exception' => false]);
        $this->insertRow($tenant->id, 'production_task', $taskBase + ['task_no' => 'T-005', 'work_order_id' => $w5, 'process_type' => 'testing', 'has_exception' => false]);

        $dashboards = $this->app->make(DashboardQueryService::class);
        $result = $dashboards->data($user, $tenant->id, 'DB1', [], 'req-cons-db1');
        $this->assertStringContainsString('T', $result['generated_at']);
        $this->assertSame(
            ['work_order_total', 'work_order_status', 'work_order_type', 'npi_stage', 'task_total', 'production_exception'],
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

        $total = $widgets['work_order_total'];
        $this->assertSame('stat', $total['type'] ?? null);
        $this->assertSame('工单总数', $total['title'] ?? null);
        $totalData = $this->map($total['data'] ?? null, 'work_order_total data');
        $this->assertSame(['items'], array_keys($totalData));
        $items = $this->listOfMaps($totalData['items'] ?? null, 'work_order_total items');
        $this->assertCount(1, $items);
        $this->assertSame(7, $items[0]['work_order_count'] ?? null);
        $this->assertSame(1, $total['total'] ?? null);

        $statusWidget = $widgets['work_order_status'];
        $this->assertSame('bar', $statusWidget['type'] ?? null);
        $this->assertSame('工单状态分布', $statusWidget['title'] ?? null);
        $this->assertGroupedWidget($statusWidget, 'work_order_count', ['in_production', 'pending_production', 'pending_initiation'], [4, 2, 1], 3);
        $this->assertSame(['route' => '/cons/work-orders', 'params' => ['status' => '$status']], $statusWidget['drilldown'] ?? null);

        $typeWidget = $widgets['work_order_type'];
        $this->assertSame('pie', $typeWidget['type'] ?? null);
        $this->assertSame('工单类型分布', $typeWidget['title'] ?? null);
        $this->assertGroupedWidget($typeWidget, 'work_order_count', ['mass_production', 'npi_trial'], [4, 3], 2);

        $stageWidget = $widgets['npi_stage'];
        $this->assertSame('bar', $stageWidget['type'] ?? null);
        $this->assertSame('NPI 阶段分布', $stageWidget['title'] ?? null);
        $this->assertGroupedWidget($stageWidget, 'work_order_count', ['evt', 'dvt'], [2, 1], 2);

        $taskTotal = $widgets['task_total'];
        $this->assertSame('stat', $taskTotal['type'] ?? null);
        $this->assertSame('生产任务总数', $taskTotal['title'] ?? null);
        $taskTotalData = $this->map($taskTotal['data'] ?? null, 'task_total data');
        $this->assertSame(['items'], array_keys($taskTotalData));
        $taskItems = $this->listOfMaps($taskTotalData['items'] ?? null, 'task_total items');
        $this->assertCount(1, $taskItems);
        $this->assertSame(5, $taskItems[0]['task_count'] ?? null);
        $this->assertSame(1, $taskTotal['total'] ?? null);

        $exceptionWidget = $widgets['production_exception'];
        $this->assertSame('bar', $exceptionWidget['type'] ?? null);
        $this->assertSame('生产异常工序分布', $exceptionWidget['title'] ?? null);
        $this->assertGroupedWidget($exceptionWidget, 'task_count', ['smt', 'dip'], [2, 1], 2);

        $log = OperationLog::query()
            ->where('action', 'dashboard.data')
            ->where('object_type', 'dashboard')
            ->where('object_id', 'DB1')
            ->where('request_id', 'req-cons-db1')
            ->first();
        $this->assertNotNull($log);
        $this->assertSame('human', $log->actor_type);
        $this->assertSame((int) $user->id, $log->actor_id);
        $this->assertSame($tenant->id, (int) $log->tenant_id);
        $this->assertSame('CONS', $log->pack_id);
        $this->assertSame('1.0.0', $log->pack_version);
        $this->assertIsArray($log->after_json);
        $this->assertSame(6, $log->after_json['widgets'] ?? null);
        $this->assertSame(['date_to' => null, 'date_from' => null], $log->after_json['params'] ?? null);
    }

    /**
     * @return array{0: SysTenant, 1: PackRegistry}
     */
    private function installRealPack(): array
    {
        $registry = $this->app->make(PackPublisher::class)
            ->publish(base_path('packs/cons'), '1.0.0')
            ->registry;
        $tenant = $this->wizardTenant();
        $record = $this->app->make(PackInstaller::class)->install(
            $tenant->id,
            'CONS',
            '1.0.0',
            [],
            'cons-complete-'.bin2hex(random_bytes(4)),
            1,
        );
        $this->assertSame('succeeded', $record->status);
        $this->assertSame('install', $record->op_type);
        $this->assertSame('CONS', $record->to_pack_id);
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
