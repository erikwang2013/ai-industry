<?php

namespace Tests\Feature;

use App\Domain\Dashboard\DashboardException;
use App\Domain\Dashboard\DashboardQueryService;
use App\Domain\Query\QueryException;
use App\Models\SysUser;
use App\Models\TenantPackOverride;
use Tests\Support\AgentDashboardFixtures;
use Tests\Support\RbacFixtures;
use Tests\Support\RecordServiceTestCase;

require_once __DIR__.'/../Support/AgentDashboardFixtures.php';

class DashboardDefinitionTest extends RecordServiceTestCase
{
    use AgentDashboardFixtures;
    use RbacFixtures;

    private DashboardQueryService $dashboards;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureDemoManifest();
        $this->addAgentColumns($this->tenant->id);
        $this->dashboards = $this->app->make(DashboardQueryService::class);
    }

    public function test_dashboard_tenant_isolation_and_override_merge(): void
    {
        $executive = $this->executive('R1');
        $this->installDashboard($this->tenant->id, 'DB1', $this->dashboardBody(['R1']));

        $tenant2 = $this->createSecondTenant();
        $this->addAgentColumns($tenant2->id);
        $this->installDashboard($tenant2->id, 'DB1', [
            'name' => '租户2看板',
            'roles' => [],
            'widgets' => [['key' => 'total', 'query' => [
                'entity' => 'demo_item',
                'aggregates' => [['fn' => 'count', 'as' => 'cnt']],
            ]]],
        ]);
        $this->installDashboard($tenant2->id, 'DB9', [
            'name' => '仅租户2',
            'widgets' => [['key' => 'total', 'query' => [
                'entity' => 'demo_item',
                'aggregates' => [['fn' => 'count', 'as' => 'cnt']],
            ]]],
        ]);

        // Tenant 2's dashboard overrides name via effective B20 override.
        TenantPackOverride::create([
            'tenant_id' => $tenant2->id,
            'pack_id' => 'DEMO',
            'override_type' => 'dashboard',
            'target_ref' => 'DB1',
            'override_json' => ['name' => '租户2覆盖名称'],
            'version' => 1,
            'status' => 'effective',
            'effective_at' => now()->subMinute(),
        ]);

        $this->assertSame('生产看板', $this->dashboards->listFor($executive, $this->tenant->id)[0]['name']);

        $tenant2User = $this->makeUserWithRole($tenant2, 'executive', ['role_code' => 'R1'])[0];
        $tenant2List = $this->dashboards->listFor($tenant2User, $tenant2->id);
        $this->assertSame(['DB1', 'DB9'], array_column($tenant2List, 'code'));
        $this->assertSame('租户2覆盖名称', $tenant2List[0]['name']);

        // Tenant 1 cannot read tenant 2's dashboard or pass a mismatched tenant.
        $this->expectDashboardError('NOT_FOUND', 404, fn () => $this->dashboards->data($executive, $this->tenant->id, 'DB9'));
        $this->expectDashboardError('FORBIDDEN', 403, fn () => $this->dashboards->data($executive, $tenant2->id, 'DB1'));
        $this->expectDashboardError('FORBIDDEN', 403, fn () => $this->dashboards->listFor($tenant2User, $this->tenant->id));
    }

    public function test_dashboard_invalid_definition_and_invalid_date_params(): void
    {
        $executive = $this->executive('R1');
        $this->installDashboard($this->tenant->id, 'DB5', [
            'name' => '坏看板',
            'widgets' => [['key' => 'w', 'query' => ['entity' => 'demo_item; DROP', 'aggregates' => [['fn' => 'count', 'as' => 'cnt']]]]],
        ]);

        try {
            $this->dashboards->data($executive, $this->tenant->id, 'DB5');
            $this->fail('Invalid widget entity was accepted.');
        } catch (QueryException $exception) {
            $this->assertSame('VALIDATION_FAILED', $exception->errorCode);
            $this->assertSame(422, $exception->httpStatus);
        }

        $this->installDashboard($this->tenant->id, 'DB6', [
            'name' => '日期看板',
            'widgets' => [['key' => 'total', 'query' => [
                'entity' => 'demo_item',
                'aggregates' => [['fn' => 'count', 'as' => 'cnt']],
            ]]],
        ]);
        try {
            $this->dashboards->data($executive, $this->tenant->id, 'DB6', ['date_from' => '2026-99-99']);
            $this->fail('Invalid date was accepted.');
        } catch (QueryException $exception) {
            $this->assertSame('VALIDATION_FAILED', $exception->errorCode);
            $this->assertSame(422, $exception->httpStatus);
        }

        $this->expectDashboardError('NOT_FOUND', 404, fn () => $this->dashboards->data($executive, $this->tenant->id, 'DB404'));
        $this->expectDashboardError('NOT_FOUND', 404, fn () => $this->dashboards->data($executive, $this->tenant->id, 'db1'));
    }

    public function test_dashboard_definition_validation_errors(): void
    {
        $executive = $this->executive('R1');
        $this->installDashboard($this->tenant->id, 'DB7', [
            'name' => '',
            'widgets' => [['key' => 'w', 'query' => ['entity' => 'demo_item']]],
        ]);

        $this->expectDashboardError('DASHBOARD_INVALID', 500, fn () => $this->dashboards->data($executive, $this->tenant->id, 'DB7'));
    }

    private function executive(string $roleCode): SysUser
    {
        return $this->makeUserWithRole($this->tenant, 'executive', ['role_code' => $roleCode])[0];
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
                        'aggregates' => [
                            ['fn' => 'count', 'as' => 'cnt'],
                            ['fn' => 'sum', 'field' => 'qty', 'as' => 'qty_sum'],
                        ],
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

    private function expectDashboardError(string $code, int $status, callable $callback): void
    {
        try {
            $callback();
        } catch (DashboardException $exception) {
            $this->assertSame([$code, $status], [$exception->errorCode, $exception->httpStatus], $exception->getMessage());

            return;
        }

        $this->fail("Expected DashboardException [{$code}] was not thrown.");
    }
}
