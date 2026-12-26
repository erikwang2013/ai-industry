<?php

namespace Tests\Feature;

use App\Models\OperationLog;
use App\Models\SysUser;
use Tests\Support\AgentDashboardFixtures;
use Tests\Support\RbacFixtures;
use Tests\Support\RecordServiceTestCase;
use Tests\Support\RecordTestKit;

require_once __DIR__.'/../Support/AgentDashboardFixtures.php';

class DashboardApiTest extends RecordServiceTestCase
{
    use AgentDashboardFixtures;
    use RbacFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureDemoManifest();
        $this->addAgentColumns($this->tenant->id);
    }

    public function test_dashboard_endpoints_require_authentication(): void
    {
        $this->getJson('/api/v1/dashboards')
            ->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
        $this->getJson('/api/v1/dashboards/DB1/data')
            ->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
    }

    public function test_list_and_data_endpoints_with_dates_empty_params_and_audit(): void
    {
        $executive = $this->makeUserWithRole($this->tenant, 'executive', ['role_code' => 'R1'])[0];
        $this->seedRows();
        $this->installDashboard($this->tenant->id, 'DB1', $this->dashboardBody(['R1']));
        $this->installDashboard($this->tenant->id, 'DB2', [
            'name' => '公共看板',
            'widgets' => [[
                'key' => 'total',
                'type' => 'stat',
                'title' => '总数',
                'query' => ['entity' => 'demo_item', 'aggregates' => [['fn' => 'count', 'as' => 'cnt']]],
            ]],
        ]);

        $list = $this->asUser($executive)
            ->withHeader('X-Request-Id', 'dash-list-1')
            ->getJson('/api/v1/dashboards');
        $list->assertOk()
            ->assertHeader('X-Request-Id', 'dash-list-1')
            ->assertJsonPath('code', 0)
            ->assertJsonPath('message', 'ok')
            ->assertJsonPath('request_id', 'dash-list-1')
            ->assertJsonPath('data.items.0.code', 'DB1')
            ->assertJsonPath('data.items.0.name', '生产看板')
            ->assertJsonPath('data.items.0.layout', ['cols' => 2])
            ->assertJsonPath('data.items.1.code', 'DB2')
            ->assertJsonPath('data.items.1.name', '公共看板');

        $data = $this->asUser($executive)
            ->withHeader('X-Request-Id', 'dash-req-1')
            ->getJson('/api/v1/dashboards/DB1/data');
        $data->assertOk()
            ->assertHeader('X-Request-Id', 'dash-req-1')
            ->assertJsonPath('code', 0)
            ->assertJsonPath('request_id', 'dash-req-1')
            ->assertJsonPath('data.widgets.0.key', 'by_status')
            ->assertJsonPath('data.widgets.0.type', 'bar')
            ->assertJsonPath('data.widgets.0.title', '按状态统计')
            ->assertJsonPath('data.widgets.0.data.labels', ['done', 'draft'])
            ->assertJsonPath('data.widgets.0.data.series.0.name', 'cnt')
            ->assertJsonPath('data.widgets.0.data.series.0.data', [2, 2])
            ->assertJsonPath('data.widgets.0.total', 2)
            ->assertJsonPath('data.widgets.0.drilldown.route', '/records/demo_item')
            ->assertJsonPath('data.widgets.1.key', 'total')
            ->assertJsonPath('data.widgets.1.data.items.0.cnt', 4)
            ->assertJsonPath('data.widgets.1.total', 1);
        $this->assertIsString($data->json('data.generated_at'));

        // Empty date params behave like no date filter.
        $this->asUser($executive)
            ->getJson('/api/v1/dashboards/DB1/data?date_from=&date_to=')
            ->assertOk()
            ->assertJsonPath('data.widgets.1.data.items.0.cnt', 4);

        // A date range overrides the widget date window (defaults to created_at).
        $this->asUser($executive)
            ->getJson('/api/v1/dashboards/DB1/data?date_from=2026-01-01&date_to=2026-01-31')
            ->assertOk()
            ->assertJsonPath('data.widgets.1.data.items.0.cnt', 2);

        // Empty result set keeps labels/series shape.
        $this->asUser($executive)
            ->getJson('/api/v1/dashboards/DB1/data?date_from=2030-01-01&date_to=2030-01-31')
            ->assertOk()
            ->assertJsonPath('data.widgets.0.data.labels', [])
            ->assertJsonPath('data.widgets.0.data.series.0.data', [])
            ->assertJsonPath('data.widgets.0.total', 0);

        $log = OperationLog::query()
            ->where('action', 'dashboard.data')
            ->where('object_type', 'dashboard')
            ->where('object_id', 'DB1')
            ->where('request_id', 'dash-req-1')
            ->first();
        $this->assertNotNull($log);
        $this->assertSame('human', $log->actor_type);
        $this->assertSame((int) $executive->id, $log->actor_id);
        $this->assertSame('DEMO', $log->pack_id);
        $this->assertSame('1.0.0', $log->pack_version);
        $this->assertSame(2, $log->after_json['widgets'] ?? null);
    }

    public function test_dashboard_permissions_role_mismatch_and_unknown_code(): void
    {
        $operator = $this->makeUserWithRole($this->tenant, 'operator', ['role_code' => 'R3'])[0];
        $domainAdmin = $this->makeUserWithRole($this->tenant, 'domain_admin', [
            'role_code' => 'R2',
            'permissions' => ['dashboards' => ['DB2']],
        ])[0];
        $executive = $this->makeUserWithRole($this->tenant, 'executive', ['role_code' => 'R1'])[0];
        $this->seedRows();
        $this->installDashboard($this->tenant->id, 'DB1', $this->dashboardBody(['R1']));
        $this->installDashboard($this->tenant->id, 'DB2', [
            'name' => '公共看板',
            'widgets' => [[
                'key' => 'total',
                'query' => ['entity' => 'demo_item', 'aggregates' => [['fn' => 'count', 'as' => 'cnt']]],
            ]],
        ]);

        // List filters by visibility instead of failing.
        $this->asUser($operator)->getJson('/api/v1/dashboards')
            ->assertOk()
            ->assertJsonPath('data.items', []);
        $this->asUser($domainAdmin)->getJson('/api/v1/dashboards')
            ->assertOk()
            ->assertJsonPath('data.items.0.code', 'DB2')
            ->assertJsonCount(1, 'data.items');

        // Data access is rejected with 403.
        $this->asUser($operator)->getJson('/api/v1/dashboards/DB2/data')
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asUser($domainAdmin)->getJson('/api/v1/dashboards/DB1/data')
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');

        $denied = OperationLog::query()
            ->where('action', 'access')
            ->where('result', 'denied')
            ->where('object_type', 'dashboard')
            ->where('object_id', 'DB1')
            ->where('actor_id', $domainAdmin->id)
            ->first();
        $this->assertNotNull($denied);
        $this->assertSame('role_not_allowed', $denied->reason);

        $this->asUser($executive)->getJson('/api/v1/dashboards/DB404/data')
            ->assertStatus(404)->assertJsonPath('code', 'NOT_FOUND');
        $this->asUser($executive)->getJson('/api/v1/dashboards/db1/data')
            ->assertStatus(404)->assertJsonPath('code', 'NOT_FOUND');
    }

    public function test_dashboard_invalid_date_and_invalid_widget_dsl_return_422(): void
    {
        $executive = $this->makeUserWithRole($this->tenant, 'executive', ['role_code' => 'R1'])[0];
        $this->seedRows();
        $this->installDashboard($this->tenant->id, 'DB6', [
            'name' => '日期看板',
            'widgets' => [[
                'key' => 'total',
                'query' => ['entity' => 'demo_item', 'aggregates' => [['fn' => 'count', 'as' => 'cnt']]],
            ]],
        ]);
        $this->installDashboard($this->tenant->id, 'DB5', [
            'name' => '坏查询',
            'widgets' => [[
                'key' => 'bad',
                'query' => [
                    'entity' => 'demo_item; DROP TABLE x',
                    'aggregates' => [['fn' => 'count', 'as' => 'cnt']],
                ],
            ]],
        ]);

        $badDate = $this->asUser($executive)->getJson('/api/v1/dashboards/DB6/data?date_from=2026-13-40');
        $badDate->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->assertArrayHasKey('date_from', (array) $badDate->json('errors'));

        $reversed = $this->asUser($executive)->getJson('/api/v1/dashboards/DB6/data?date_from=2026-02-01&date_to=2026-01-01');
        $reversed->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->assertArrayHasKey('date_to', (array) $reversed->json('errors'));

        $badWidget = $this->asUser($executive)->getJson('/api/v1/dashboards/DB5/data');
        $badWidget->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->assertArrayHasKey('entity', (array) $badWidget->json('errors'));
        $this->assertStringNotContainsString('DROP TABLE', (string) $badWidget->getContent());
    }

    public function test_dashboard_tenant_isolation_and_role_visibility_on_api(): void
    {
        $tenant2 = $this->createSecondTenant();
        $tenant1User = $this->makeUserWithRole($this->tenant, 'executive', ['role_code' => 'R1'])[0];
        $tenant2User = $this->makeUserWithRole($tenant2, 'executive', ['role_code' => 'R1'])[0];
        $this->seedRows();
        $this->installDashboard($this->tenant->id, 'DB1', $this->dashboardBody(['R1']));
        $this->installDashboard($tenant2->id, 'DB9', [
            'name' => '租户2看板',
            'widgets' => [[
                'key' => 'total',
                'query' => ['entity' => 'demo_item', 'aggregates' => [['fn' => 'count', 'as' => 'cnt']]],
            ]],
        ]);

        $this->asUser($tenant2User)->getJson('/api/v1/dashboards')
            ->assertOk()
            ->assertJsonPath('data.items.0.code', 'DB9')
            ->assertJsonCount(1, 'data.items');
        $this->asUser($tenant2User)->getJson('/api/v1/dashboards/DB1/data')
            ->assertStatus(404)->assertJsonPath('code', 'NOT_FOUND');
        $this->asUser($tenant1User)->getJson('/api/v1/dashboards/DB9/data')
            ->assertStatus(404)->assertJsonPath('code', 'NOT_FOUND');
        $this->asUser($tenant2User)->getJson('/api/v1/dashboards/DB9/data')
            ->assertOk()
            ->assertJsonPath('data.widgets.0.data.items.0.cnt', 0);
    }

    private function seedRows(): void
    {
        $base = ['active' => true, 'level' => 'low', 'note' => '备注'];
        RecordTestKit::seedDemo($this->tenant, array_merge($base, [
            'code' => 'DRAFT-A',
            'title' => '测试A',
            'qty' => 2,
            'price' => '10.00',
            'status' => 'draft',
            'created_at' => '2026-01-05 08:00:00',
            'updated_at' => '2026-01-05 08:00:00',
        ]));
        RecordTestKit::seedDemo($this->tenant, array_merge($base, [
            'code' => 'DRAFT-B',
            'title' => '测试B',
            'qty' => 3,
            'price' => '20.00',
            'status' => 'draft',
            'created_at' => '2026-01-10 08:00:00',
            'updated_at' => '2026-01-10 08:00:00',
        ]));
        RecordTestKit::seedDemo($this->tenant, array_merge($base, [
            'code' => 'DONE-C',
            'title' => '测试C',
            'qty' => 5,
            'price' => '30.00',
            'status' => 'done',
            'created_at' => '2026-02-01 08:00:00',
            'updated_at' => '2026-02-01 08:00:00',
        ]));
        RecordTestKit::seedDemo($this->tenant, array_merge($base, [
            'code' => 'DONE-D',
            'title' => '测试D',
            'qty' => 7,
            'price' => null,
            'status' => 'done',
            'created_at' => '2026-02-05 08:00:00',
            'updated_at' => '2026-02-05 08:00:00',
        ]));
    }

    /**
     * @param  list<string>  $roles
     * @return array<string, mixed>
     */
    private function dashboardBody(array $roles): array
    {
        return [
            'name' => '生产看板',
            'roles' => $roles,
            'layout' => ['cols' => 2],
            'widgets' => [
                [
                    'key' => 'by_status',
                    'type' => 'bar',
                    'title' => '按状态统计',
                    'query' => [
                        'entity' => 'demo_item',
                        'group_by' => ['status'],
                        'filters' => [['field' => 'status', 'op' => 'in', 'value' => ['draft', 'done']]],
                        'aggregates' => [['fn' => 'count', 'as' => 'cnt']],
                        'order_by' => [['status', 'asc']],
                    ],
                    'drilldown' => ['route' => '/records/demo_item', 'params' => ['status' => '$status']],
                ],
                [
                    'key' => 'total',
                    'type' => 'stat',
                    'title' => '总数',
                    'query' => [
                        'entity' => 'demo_item',
                        'aggregates' => [['fn' => 'count', 'as' => 'cnt']],
                    ],
                ],
            ],
        ];
    }

    private function asUser(SysUser $user): self
    {
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('dashboard-test')->plainTextToken);
    }
}
