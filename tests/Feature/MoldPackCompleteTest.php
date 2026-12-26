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

class MoldPackCompleteTest extends TestCase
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
        $exit = Artisan::call('pack:validate', ['path' => 'MOLD']);
        $output = Artisan::output();
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Pack validation passed.', $output);
        $this->assertStringContainsString('Pack: MOLD 模具行业包 v1.0.0', $output);
        $this->assertStringContainsString('Checksum: ', $output);
        $this->assertStringContainsString('Counts: tables=16, roles=14, forms=26, automations=22, agents=8, dashboards=9', $output);
        $this->assertStringContainsString('0 error(s), 0 warning(s).', $output);

        $exit = Artisan::call('pack:validate', ['path' => 'MOLD', '--json' => true]);
        $this->assertSame(0, $exit);
        $payload = $this->decodedArtisanOutput();
        $this->assertTrue($payload['valid'] ?? null);
        $this->assertSame('MOLD', $payload['pack_id'] ?? null);
        $this->assertSame('1.0.0', $payload['version'] ?? null);
        $this->assertSame(
            ['tables' => 16, 'roles' => 14, 'forms' => 26, 'automations' => 22, 'agents' => 8, 'dashboards' => 9],
            $payload['counts'] ?? null,
        );
        $this->assertSame([], $payload['errors'] ?? null);
        $this->assertSame([], $payload['warnings'] ?? null);

        $validator = $this->app->make(PackManifestValidator::class);
        $result = $validator->validate(base_path('packs/mold'));
        $this->assertTrue($result->isValid());
        $this->assertSame([], $result->warnings);
        $manifest = $result->requireManifest();
        $this->assertSame(
            ['tables' => 16, 'roles' => 14, 'forms' => 26, 'automations' => 22, 'agents' => 8, 'dashboards' => 9],
            $manifest->counts,
        );

        $registry = $this->app->make(PackPublisher::class)
            ->publish(base_path('packs/mold'), '1.0.0')
            ->registry;
        $tenant = $this->wizardTenant();
        $installer = $this->app->make(PackInstaller::class);
        $report = $installer->preview($tenant->id, 'MOLD', '1.0.0');

        $this->assertSame(['pack_id' => 'MOLD', 'version' => '1.0.0', 'checksum' => $registry->manifest_checksum], $report['pack']);
        $this->assertTrue($report['compatible']);
        $this->assertSame([], $report['conflicts']);
        $this->assertSame('tenant_'.$tenant->id, $report['ddl']['schema']);
        $this->assertCount(16, $report['ddl']['tables']);
        $tableNames = array_column($report['ddl']['tables'], 'name');
        $this->assertContains(SqlNaming::physicalTable('mold_project'), $tableNames);
        $this->assertContains(SqlNaming::physicalTable('design_task'), $tableNames);
        $this->assertContains(SqlNaming::physicalTable('purchase_order'), $tableNames);
        $this->assertGreaterThan(0, $report['ddl']['estimated_duration_ms']);
        $this->assertSame([
            'roles' => 14,
            'forms' => 26,
            'automations' => 22,
            'agents' => 8,
            'dashboards' => 9,
            'dictionaries' => 13,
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
        $this->assertSame(['installing', 'MOLD', '1.0.0', $schema], [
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
        $this->assertCount(16, $tables);
        $this->assertContains(SqlNaming::physicalTable('mold_project'), $tables);
        $this->assertContains(SqlNaming::physicalTable('design_task'), $tables);
        $this->assertContains(SqlNaming::physicalTable('purchase_order'), $tables);

        foreach (['table' => 16, 'dictionary' => 13, 'role' => 14, 'form' => 26, 'automation' => 22, 'agent' => 8, 'dashboard' => 9] as $type => $expected) {
            $this->assertSame($expected, PackInstalledAsset::query()
                ->where('tenant_id', $tenant->id)
                ->where('asset_type', $type)
                ->count(), $type);
        }
        $this->assertGreaterThan(0, PackInstalledAsset::query()->where('tenant_id', $tenant->id)->where('asset_type', 'index')->count());
        $this->assertGreaterThan(0, PackInstalledAsset::query()->where('tenant_id', $tenant->id)->where('asset_type', 'constraint')->count());

        foreach (['state' => 1, 'role' => 14, 'form' => 26, 'automation' => 22, 'agent' => 8, 'dashboard' => 9, 'poka_yoke' => 0] as $type => $expected) {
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
        $this->assertSame(['R1', 'R10', 'R11', 'R12', 'R13', 'R14', 'R2', 'R3', 'R4', 'R5', 'R6', 'R7', 'R8', 'R9'], $roleCodes);
        $this->assertSame(14, SysRole::query()->where('tenant_id', $tenant->id)->where('enabled', true)->count());
        $this->assertSame(14, SysRole::query()->where('tenant_id', $tenant->id)->where('pack_id', 'MOLD')->count());

        $checker = $this->app->make(PackHealthChecker::class);
        $before = $checker->check($tenant->id);
        $this->assertTrue($before['ok'], implode("\n", $before['errors']));
        $this->assertSame([], $before['errors']);
        $this->assertSame('MOLD', $before['pack_id']);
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
        $this->assertSame('MOLD', $tenant->current_pack_id);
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
        $this->assertSame('MOLD', $health['pack_id'] ?? null);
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
        $this->assertSame(38, $widgetCount);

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

        $projectBase = [
            'tenant_id' => $tenant->id,
            'customer_id' => 101,
            'contract_no' => 'HT-2026-001',
            'mold_type' => '注塑模',
            'pm_id' => $user->id,
            'plan_start' => '2026-01-01',
            'plan_finish' => '2026-03-01',
        ];
        $p1 = $this->insertRow($tenant->id, 'mold_project', $projectBase + ['mold_no' => 'M-001', 'status' => 'designing']);
        $p2 = $this->insertRow($tenant->id, 'mold_project', $projectBase + ['mold_no' => 'M-002', 'status' => 'in_production', 'production_mode' => 'internal']);
        $p3 = $this->insertRow($tenant->id, 'mold_project', $projectBase + ['mold_no' => 'M-003', 'status' => 'pending_capacity_assessment', 'production_mode' => 'outsourced']);
        $p4 = $this->insertRow($tenant->id, 'mold_project', $projectBase + ['mold_no' => 'M-004', 'status' => 'completed', 'production_mode' => 'internal']);
        $p5 = $this->insertRow($tenant->id, 'mold_project', $projectBase + ['mold_no' => 'M-005', 'status' => 'in_production', 'production_mode' => 'internal']);

        $taskBase = [
            'tenant_id' => $tenant->id,
            'assignee_id' => $user->id,
            'plan_start' => '2026-01-02 08:00:00',
            'plan_finish' => '2026-01-10 18:00:00',
        ];
        $this->insertRow($tenant->id, 'design_task', $taskBase + ['project_id' => $p1, 'task_type' => 'dfm', 'is_overdue' => true]);
        $this->insertRow($tenant->id, 'design_task', $taskBase + ['project_id' => $p2, 'task_type' => 'dfm', 'is_overdue' => true]);
        $this->insertRow($tenant->id, 'design_task', $taskBase + ['project_id' => $p3, 'task_type' => 'design_3d', 'is_overdue' => true]);
        $this->insertRow($tenant->id, 'design_task', $taskBase + ['project_id' => $p4, 'task_type' => 'design_2d', 'is_overdue' => false]);

        $orderBase = [
            'tenant_id' => $tenant->id,
            'purchase_category' => 'mold_base',
            'buyer_id' => $user->id,
            'quantity' => 10,
            'unit' => '件',
            'plan_delivery_date' => '2026-02-01',
        ];
        $this->insertRow($tenant->id, 'purchase_order', $orderBase + ['order_no' => 'PO-001', 'project_id' => $p1, 'arrival_status' => 'fully_arrived']);
        $this->insertRow($tenant->id, 'purchase_order', $orderBase + ['order_no' => 'PO-002', 'project_id' => $p2, 'arrival_status' => 'fully_arrived']);
        $this->insertRow($tenant->id, 'purchase_order', $orderBase + ['order_no' => 'PO-003', 'project_id' => $p3, 'arrival_status' => 'fully_arrived']);
        $this->insertRow($tenant->id, 'purchase_order', $orderBase + ['order_no' => 'PO-004', 'project_id' => $p4, 'arrival_status' => 'not_arrived']);

        $dashboards = $this->app->make(DashboardQueryService::class);
        $result = $dashboards->data($user, $tenant->id, 'DB1', [], 'req-mold-db1');
        $this->assertStringContainsString('T', $result['generated_at']);
        $this->assertSame(
            ['project_total', 'project_status', 'production_mode', 'design_overdue', 'purchase_arrival'],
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

        $total = $widgets['project_total'];
        $this->assertSame('stat', $total['type'] ?? null);
        $this->assertSame('项目总数', $total['title'] ?? null);
        $totalData = $this->map($total['data'] ?? null, 'project_total data');
        $this->assertSame(['items'], array_keys($totalData));
        $items = $this->listOfMaps($totalData['items'] ?? null, 'project_total items');
        $this->assertCount(1, $items);
        $this->assertSame(5, $items[0]['project_count'] ?? null);
        $this->assertSame(1, $total['total'] ?? null);

        $statusWidget = $widgets['project_status'];
        $this->assertSame('bar', $statusWidget['type'] ?? null);
        $this->assertSame('项目状态分布', $statusWidget['title'] ?? null);
        $this->assertGroupedWidget($statusWidget, 'project_count', ['completed', 'designing', 'in_production', 'pending_capacity_assessment'], [1, 1, 2, 1], 4);
        $this->assertSame(['route' => '/mold/projects', 'params' => ['status' => '$status']], $statusWidget['drilldown'] ?? null);

        $modeWidget = $widgets['production_mode'];
        $this->assertSame('pie', $modeWidget['type'] ?? null);
        $this->assertSame('生产方式分布', $modeWidget['title'] ?? null);
        $this->assertGroupedWidget($modeWidget, 'project_count', ['internal', 'outsourced'], [2, 1], 2);

        $overdueWidget = $widgets['design_overdue'];
        $this->assertSame('bar', $overdueWidget['type'] ?? null);
        $this->assertSame('设计超时任务', $overdueWidget['title'] ?? null);
        $this->assertGroupedWidget($overdueWidget, 'overdue_tasks', ['dfm', 'design_3d'], [2, 1], 2);
        $drilldown = $this->map($overdueWidget['drilldown'] ?? null, 'design_overdue drilldown');
        $this->assertSame('/mold/design-tasks', $drilldown['route'] ?? null);

        $arrivalWidget = $widgets['purchase_arrival'];
        $this->assertSame('bar', $arrivalWidget['type'] ?? null);
        $this->assertSame('采购到货状态', $arrivalWidget['title'] ?? null);
        $this->assertGroupedWidget($arrivalWidget, 'order_count', ['fully_arrived', 'not_arrived'], [3, 1], 2);

        $log = OperationLog::query()
            ->where('action', 'dashboard.data')
            ->where('object_type', 'dashboard')
            ->where('object_id', 'DB1')
            ->where('request_id', 'req-mold-db1')
            ->first();
        $this->assertNotNull($log);
        $this->assertSame('human', $log->actor_type);
        $this->assertSame((int) $user->id, $log->actor_id);
        $this->assertSame($tenant->id, (int) $log->tenant_id);
        $this->assertSame('MOLD', $log->pack_id);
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
            ->publish(base_path('packs/mold'), '1.0.0')
            ->registry;
        $tenant = $this->wizardTenant();
        $record = $this->app->make(PackInstaller::class)->install(
            $tenant->id,
            'MOLD',
            '1.0.0',
            [],
            'mold-complete-'.bin2hex(random_bytes(4)),
            1,
        );
        $this->assertSame('succeeded', $record->status);
        $this->assertSame('install', $record->op_type);
        $this->assertSame('MOLD', $record->to_pack_id);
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
