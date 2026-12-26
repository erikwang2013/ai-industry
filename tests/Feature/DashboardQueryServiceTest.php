<?php

namespace Tests\Feature;

use App\Domain\Auth\Rbac\RbacAccessDeniedException;
use App\Domain\Dashboard\DashboardException;
use App\Domain\Dashboard\DashboardQueryService;
use App\Domain\Query\QueryException;
use App\Domain\Query\QueryService;
use App\Models\OperationLog;
use App\Models\SysUser;
use Tests\Support\AgentDashboardFixtures;
use Tests\Support\RbacFixtures;
use Tests\Support\RecordServiceTestCase;
use Tests\Support\RecordTestKit;

require_once __DIR__.'/../Support/AgentDashboardFixtures.php';

class DashboardQueryServiceTest extends RecordServiceTestCase
{
    use AgentDashboardFixtures;
    use RbacFixtures;

    private QueryService $queries;

    private DashboardQueryService $dashboards;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureDemoManifest();
        $this->addAgentColumns($this->tenant->id);
        $this->queries = $this->app->make(QueryService::class);
        $this->dashboards = $this->app->make(DashboardQueryService::class);
    }

    public function test_query_dsl_aggregates_filters_date_order_limit(): void
    {
        $user = $this->executive('R1');
        $this->seedDataset();

        $result = $this->queries->run($this->tenant->id, 'demo_item', [
            'group_by' => ['status'],
            'aggregates' => [
                ['fn' => 'count', 'as' => 'cnt'],
                ['fn' => 'sum', 'field' => 'qty', 'as' => 'sum_qty'],
                ['fn' => 'avg', 'field' => 'price', 'as' => 'avg_price'],
                ['fn' => 'min', 'field' => 'price', 'as' => 'min_price'],
                ['fn' => 'max', 'field' => 'price', 'as' => 'max_price'],
            ],
            'filters' => [
                ['field' => 'qty', 'op' => 'gte', 'value' => 2],
                ['field' => 'status', 'op' => 'in', 'value' => ['draft', 'done']],
            ],
            'time_field' => 'created_at',
            'date_from' => '2026-01-01',
            'date_to' => '2026-02-28',
            'order_by' => [['sum_qty', 'desc']],
            'limit' => 10,
        ], ['user' => $user]);

        $this->assertSame('demo_item', $result['entity']);
        $this->assertSame(2, $result['total']);
        $this->assertSame(['status'], $result['group_by']);
        $this->assertCount(2, $result['rows']);

        $done = $result['rows'][0];
        $draft = $result['rows'][1];
        $this->assertSame('done', $done['status']);
        $this->assertSame(2, $done['cnt']);
        $this->assertSame(12, $done['sum_qty']);
        $this->assertEquals(30.0, $done['avg_price']);
        $this->assertEquals(30.0, $done['min_price']);
        $this->assertEquals(30.0, $done['max_price']);

        $this->assertSame('draft', $draft['status']);
        $this->assertSame(2, $draft['cnt']);
        $this->assertSame(5, $draft['sum_qty']);
        $this->assertEquals(15.0, $draft['avg_price']);
        $this->assertEquals(10.0, $draft['min_price']);
        $this->assertEquals(20.0, $draft['max_price']);

        // Deleted row is excluded by the default record_status=active filter.
        $this->assertNotContains('deleted', array_column($result['rows'], 'status'));

        // Limit is applied and validated against maxLimit.
        $limited = $this->queries->run($this->tenant->id, 'demo_item', [
            'group_by' => ['status'],
            'aggregates' => [['fn' => 'count', 'as' => 'cnt']],
            'order_by' => [['cnt', 'desc']],
            'limit' => 1,
        ], ['user' => $user]);
        $this->assertSame(1, $limited['total']);
        $this->assertSame(1, $limited['limit']);

        // Date range excludes the February rows.
        $ranged = $this->queries->run($this->tenant->id, 'demo_item', [
            'aggregates' => [['fn' => 'count', 'as' => 'cnt']],
            'time_field' => 'created_at',
            'date_from' => '2026-01-01',
            'date_to' => '2026-01-31',
        ], ['user' => $user]);
        $this->assertSame(2, $ranged['rows'][0]['cnt']);

        // All filter operators.
        $filtered = $this->queries->run($this->tenant->id, 'demo_item', [
            'aggregates' => [['fn' => 'count', 'as' => 'cnt']],
            'filters' => [
                ['field' => 'status', 'op' => 'ne', 'value' => 'done'],
                ['field' => 'qty', 'op' => 'between', 'value' => [2, 3]],
                ['field' => 'qty', 'op' => 'gte', 'value' => 2],
                ['field' => 'code', 'op' => 'not_in', 'value' => ['NOPE']],
                ['field' => 'note', 'op' => 'like', 'value' => '备注%'],
                ['field' => 'active', 'op' => 'eq', 'value' => true],
                ['field' => 'level', 'op' => 'lt', 'value' => 'normal'],
                ['field' => 'price', 'op' => 'gt', 'value' => 5],
                ['field' => 'price', 'op' => 'lte', 'value' => 15],
                ['field' => 'closed_at', 'op' => 'is_null', 'value' => true],
            ],
        ], ['user' => $user]);
        $this->assertSame(1, $filtered['rows'][0]['cnt']);

        $notNull = $this->queries->run($this->tenant->id, 'demo_item', [
            'aggregates' => [['fn' => 'count', 'as' => 'cnt']],
            'filters' => [['field' => 'closed_at', 'op' => 'is_null', 'value' => false]],
        ], ['user' => $user]);
        $this->assertSame(1, $notNull['rows'][0]['cnt']);

        // Aggregates without group_by return a single row.
        $total = $this->queries->run($this->tenant->id, 'demo_item', [
            'aggregates' => [['fn' => 'count', 'field' => 'id', 'as' => 'cnt']],
        ], ['user' => $user]);
        $this->assertSame(1, $total['total']);
        $this->assertSame(4, $total['rows'][0]['cnt']);
    }

    public function test_query_dsl_rejects_injection_and_invalid_inputs_with_422(): void
    {
        $user = $this->executive('R1');
        $this->seedDataset();

        $base = ['aggregates' => [['fn' => 'count', 'as' => 'cnt']]];
        $cases = [
            'unknown query key' => array_merge($base, ['raw_sql' => 'select 1']),
            'bad group_by identifier' => array_merge($base, ['group_by' => ['status; DROP TABLE x']]),
            'unknown group_by field' => array_merge($base, ['group_by' => ['password']]),
            'json group_by field' => array_merge($base, ['group_by' => ['meta']]),
            'bad aggregate alias' => ['aggregates' => [['fn' => 'count', 'as' => 'cnt; DROP TABLE x']]],
            'bad aggregate fn' => ['aggregates' => [['fn' => 'execute', 'field' => 'id', 'as' => 'x']]],
            'sum on string' => ['aggregates' => [['fn' => 'sum', 'field' => 'title', 'as' => 'x']]],
            'min on json' => ['aggregates' => [['fn' => 'min', 'field' => 'meta', 'as' => 'x']]],
            'alias collides with group_by' => array_merge($base, ['group_by' => ['status'], 'aggregates' => [['fn' => 'count', 'as' => 'status']]]),
            'empty aggregates' => ['aggregates' => []],
            'bad filter op' => array_merge($base, ['filters' => [['field' => 'status', 'op' => 'raw', 'value' => 'x']]]),
            'bad filter field' => array_merge($base, ['filters' => [['field' => 'password', 'op' => 'eq', 'value' => 'x']]]),
            'injection field' => array_merge($base, ['filters' => [['field' => 'id) OR 1=1 --', 'op' => 'eq', 'value' => 1]]]),
            'empty in list' => array_merge($base, ['filters' => [['field' => 'status', 'op' => 'in', 'value' => []]]]),
            'bad between' => array_merge($base, ['filters' => [['field' => 'qty', 'op' => 'between', 'value' => [1]]]]),
            'time field not date' => array_merge($base, ['time_field' => 'status', 'date_from' => '2026-01-01']),
            'malformed date' => array_merge($base, ['date_from' => '2026-13-40']),
            'reversed range' => array_merge($base, ['date_from' => '2026-02-01', 'date_to' => '2026-01-01']),
            'limit too large' => array_merge($base, ['limit' => 1001]),
            'limit zero' => array_merge($base, ['limit' => 0]),
            'unknown order field' => array_merge($base, ['order_by' => [['missing', 'asc']]]),
            'bad order direction' => array_merge($base, ['order_by' => [['cnt', 'sideways']]]),
        ];

        foreach ($cases as $label => $dsl) {
            $caught = null;
            try {
                $this->queries->run($this->tenant->id, 'demo_item', $dsl, ['user' => $user]);
            } catch (QueryException $exception) {
                $caught = $exception;
            }
            $this->assertInstanceOf(QueryException::class, $caught, "Case [{$label}] did not throw QueryException.");
            $this->assertSame('VALIDATION_FAILED', $caught->errorCode, $label);
            $this->assertSame(422, $caught->httpStatus, $label);
            $this->assertNotEmpty($caught->errors, $label);
        }

        foreach (['demo_item; DROP TABLE x', 'ghost', '../demo_item'] as $badEntity) {
            try {
                $this->queries->run($this->tenant->id, $badEntity, $base, ['user' => $user]);
                $this->fail("Entity [{$badEntity}] was accepted.");
            } catch (QueryException $exception) {
                $this->assertSame('VALIDATION_FAILED', $exception->errorCode);
                $this->assertSame(422, $exception->httpStatus);
            }
        }

        // Parameterized values: injection payload is treated as a literal value.
        RecordTestKit::seedDemo($this->tenant, [
            'code' => "x' OR 1",
            'title' => '注入',
            'qty' => 1,
            'price' => '1.00',
            'status' => 'draft',
        ]);
        $injected = $this->queries->run($this->tenant->id, 'demo_item', [
            'aggregates' => [['fn' => 'count', 'as' => 'cnt']],
            'filters' => [['field' => 'code', 'op' => 'eq', 'value' => "' OR '1'='1"]],
        ], ['user' => $user]);
        $this->assertSame(0, $injected['rows'][0]['cnt']);

        $literal = $this->queries->run($this->tenant->id, 'demo_item', [
            'aggregates' => [['fn' => 'count', 'as' => 'cnt']],
            'filters' => [['field' => 'code', 'op' => 'eq', 'value' => "x' OR 1"]],
        ], ['user' => $user]);
        $this->assertSame(1, $literal['rows'][0]['cnt']);
    }

    public function test_query_service_data_scope_field_masking_and_sensitive_audit(): void
    {
        $executive = $this->executive('R1');
        $selfUser = $this->makeUserWithRole($this->tenant, 'domain_admin', [
            'role_code' => 'R9',
            'data_scope' => ['type' => 'self'],
            'permissions' => [
                'dashboards' => ['DB1'],
                'field_masks' => ['demo_item' => ['price' => 'allow']],
            ],
        ])[0];
        $other = RecordTestKit::createUser($this->tenant);

        $ownId = RecordTestKit::seedDemo($this->tenant, [
            'title' => '自己的',
            'price' => '10.00',
            'secret' => 'SEC-OWN-1234',
            'created_by' => $selfUser->id,
        ]);
        RecordTestKit::seedDemo($this->tenant, [
            'title' => '别人的',
            'price' => '20.00',
            'secret' => 'SEC-OTHER-12',
            'created_by' => $other->id,
        ]);

        $selfResult = $this->queries->records($this->tenant->id, 'demo_item', [
            'fields' => ['id', 'title', 'price', 'secret', 'created_by'],
        ], ['user' => $selfUser]);
        $this->assertSame(1, $selfResult['total']);
        $this->assertSame($ownId, $selfResult['items'][0]['id']);
        $this->assertArrayHasKey('price', $selfResult['items'][0]);
        $this->assertSame('10.00', $selfResult['items'][0]['price']);
        $this->assertArrayNotHasKey('secret', $selfResult['items'][0]);

        $allResult = $this->queries->records($this->tenant->id, 'demo_item', [
            'fields' => ['id', 'title', 'price', 'secret'],
        ], ['user' => $executive]);
        $this->assertSame(2, $allResult['total']);
        $this->assertArrayNotHasKey('price', $allResult['items'][0]);
        $this->assertArrayNotHasKey('secret', $allResult['items'][0]);

        $logs = OperationLog::query()
            ->where('action', 'read_sensitive')
            ->where('object_type', 'demo_item')
            ->orderBy('id')
            ->get();
        $this->assertGreaterThanOrEqual(2, $logs->count());
        $secretLog = $logs->first(fn (OperationLog $log): bool => is_array($log->after_json)
            && ($log->after_json['fields'] ?? null) === ['secret']);
        $this->assertNotNull($secretLog);
        $this->assertSame('human', $secretLog->actor_type);
        $this->assertSame((int) $selfUser->id, $secretLog->actor_id);
        $encoded = (string) json_encode($secretLog->after_json);
        $this->assertStringNotContainsString('SEC-OWN-1234', $encoded);
        $this->assertStringNotContainsString('SEC-OTHER-12', $encoded);
    }

    public function test_dashboard_data_roles_visibility_cache_and_audit(): void
    {
        $executive = $this->executive('R1');
        $this->seedDataset();
        $this->installDashboard($this->tenant->id, 'DB1', $this->dashboardBody(['R1']));
        $this->installDashboard($this->tenant->id, 'DB2', ['name' => '无角色限制', 'widgets' => [
            ['key' => 'total', 'type' => 'stat', 'title' => '总数', 'query' => [
                'entity' => 'demo_item',
                'aggregates' => [['fn' => 'count', 'as' => 'cnt']],
            ]],
        ]]);

        $list = $this->dashboards->listFor($executive, $this->tenant->id);
        $this->assertSame(['DB1', 'DB2'], array_column($list, 'code'));
        $this->assertSame('生产看板', $list[0]['name']);
        $this->assertSame(['cols' => 2], $list[0]['layout']);

        $data = $this->dashboards->data($executive, $this->tenant->id, 'DB1', [], 'req-dash-1');
        $this->assertStringContainsString('T', $data['generated_at']);
        $this->assertCount(2, $data['widgets']);
        $widget = $data['widgets'][0];
        $this->assertSame('by_status', $widget['key']);
        $this->assertSame('bar', $widget['type']);
        $this->assertSame('按状态统计', $widget['title']);
        $this->assertSame(['done', 'draft'], $widget['data']['labels']);
        $this->assertSame('cnt', $widget['data']['series'][0]['name']);
        $this->assertSame([2, 2], $widget['data']['series'][0]['data']);
        $this->assertSame([12, 5], $widget['data']['series'][1]['data']);
        $this->assertSame(['route' => '/records/demo_item', 'params' => ['status' => '$status']], $widget['drilldown']);
        $this->assertSame(2, $widget['total']);

        $totalWidget = $data['widgets'][1];
        $this->assertSame(['items'], array_keys($totalWidget['data']));
        $this->assertSame(4, $totalWidget['data']['items'][0]['cnt']);

        $empty = $this->dashboards->data($executive, $this->tenant->id, 'DB1', [
            'date_from' => '2030-01-01',
            'date_to' => '2030-01-31',
        ]);
        $this->assertSame([], $empty['widgets'][0]['data']['labels']);
        $this->assertSame([], $empty['widgets'][0]['data']['series'][0]['data']);
        $this->assertSame(0, $empty['widgets'][0]['total']);

        // Cache hit: new rows are not visible until the 60s TTL expires.
        $first = $this->dashboards->data($executive, $this->tenant->id, 'DB1');
        $this->assertSame(4, $first['widgets'][1]['data']['items'][0]['cnt']);
        RecordTestKit::seedDemo($this->tenant, ['title' => '新增', 'status' => 'draft']);
        $cached = $this->dashboards->data($executive, $this->tenant->id, 'DB1');
        $this->assertSame(4, $cached['widgets'][1]['data']['items'][0]['cnt']);
        $this->assertSame($first['generated_at'], $cached['generated_at']);

        $this->travel(61)->seconds();
        $refreshed = $this->dashboards->data($executive, $this->tenant->id, 'DB1');
        $this->assertSame(5, $refreshed['widgets'][1]['data']['items'][0]['cnt']);
        $this->assertNotSame($first['generated_at'], $refreshed['generated_at']);
        $this->travelBack();

        $audit = OperationLog::query()
            ->where('action', 'dashboard.data')
            ->where('object_type', 'dashboard')
            ->where('object_id', 'DB1')
            ->orderBy('id')
            ->get();
        $this->assertGreaterThanOrEqual(3, $audit->count());
        $reqLog = $audit->first(fn (OperationLog $log): bool => $log->request_id === 'req-dash-1');
        $this->assertNotNull($reqLog);
        $this->assertSame('human', $reqLog->actor_type);
        $this->assertSame((int) $executive->id, $reqLog->actor_id);
        $this->assertSame('DEMO', $reqLog->pack_id);

        // Role mismatch (R2 is not in DB1 roles) is rejected with a denied audit.
        $domainAdmin = $this->makeUserWithRole($this->tenant, 'domain_admin', [
            'role_code' => 'R2',
            'permissions' => ['dashboards' => ['DB2']],
        ])[0];
        $this->assertSame(['DB2'], array_column($this->dashboards->listFor($domainAdmin, $this->tenant->id), 'code'));
        try {
            $this->dashboards->data($domainAdmin, $this->tenant->id, 'DB1');
            $this->fail('Role mismatch was not rejected.');
        } catch (DashboardException $exception) {
            $this->assertSame('FORBIDDEN', $exception->errorCode);
            $this->assertSame(403, $exception->httpStatus);
        }
        $denied = OperationLog::query()
            ->where('action', 'access')
            ->where('result', 'denied')
            ->where('object_type', 'dashboard')
            ->where('object_id', 'DB1')
            ->where('actor_id', $domainAdmin->id)
            ->first();
        $this->assertNotNull($denied);
        $this->assertSame('role_not_allowed', $denied->reason);

        // Operator has no dashboard permission at all.
        $operator = $this->makeUserWithRole($this->tenant, 'operator', ['role_code' => 'R3'])[0];
        $this->assertSame([], $this->dashboards->listFor($operator, $this->tenant->id));
        try {
            $this->dashboards->data($operator, $this->tenant->id, 'DB2');
            $this->fail('Operator dashboard access was not rejected.');
        } catch (RbacAccessDeniedException $exception) {
            $this->assertSame('FORBIDDEN', $exception->errorCode);
            $this->assertSame(403, $exception->httpStatus);
        }
    }

    private function executive(string $roleCode): SysUser
    {
        return $this->makeUserWithRole($this->tenant, 'executive', ['role_code' => $roleCode])[0];
    }

    /**
     * @return array<string, int>
     */
    private function seedDataset(): array
    {
        $base = [
            'active' => true,
            'secret' => null,
            'closed_at' => null,
            'level' => 'low',
            'note' => '备注一',
        ];

        $a = RecordTestKit::seedDemo($this->tenant, array_merge($base, [
            'code' => 'DRAFT-A',
            'title' => '测试A',
            'qty' => 2,
            'price' => '10.00',
            'status' => 'draft',
            'created_at' => '2026-01-05 08:00:00',
            'updated_at' => '2026-01-05 08:00:00',
        ]));
        $b = RecordTestKit::seedDemo($this->tenant, array_merge($base, [
            'code' => 'DRAFT-B',
            'title' => '测试B',
            'qty' => 3,
            'price' => '20.00',
            'status' => 'draft',
            'level' => 'normal',
            'note' => '备注二',
            'closed_at' => '2026-02-01 10:00:00',
            'created_at' => '2026-01-10 08:00:00',
            'updated_at' => '2026-01-10 08:00:00',
        ]));
        $c = RecordTestKit::seedDemo($this->tenant, array_merge($base, [
            'code' => 'DONE-C',
            'title' => '测试C',
            'qty' => 5,
            'price' => '30.00',
            'status' => 'done',
            'level' => 'high',
            'note' => '其它',
            'created_at' => '2026-02-01 08:00:00',
            'updated_at' => '2026-02-01 08:00:00',
        ]));
        $d = RecordTestKit::seedDemo($this->tenant, array_merge($base, [
            'code' => 'DONE-D',
            'title' => '测试D',
            'qty' => 7,
            'price' => null,
            'status' => 'done',
            'level' => 'high',
            'note' => null,
            'created_at' => '2026-02-05 08:00:00',
            'updated_at' => '2026-02-05 08:00:00',
        ]));
        RecordTestKit::seedDemo($this->tenant, array_merge($base, [
            'code' => 'DEL-E',
            'title' => '删除',
            'qty' => 100,
            'price' => '99.00',
            'status' => 'draft',
            'record_status' => 'deleted',
            'created_at' => '2026-02-02 08:00:00',
            'updated_at' => '2026-02-02 08:00:00',
        ]));

        return ['a' => $a, 'b' => $b, 'c' => $c, 'd' => $d];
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
}
