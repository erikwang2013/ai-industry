<?php

namespace Tests\Feature;

use App\Domain\Pack\SqlNaming;
use App\Models\OperationLog;
use App\Models\PackRegistry;
use App\Models\SysTenant;
use App\Models\SysUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\RecordTestKit;
use Tests\TestCase;

require_once __DIR__.'/../Support/RecordTestKit.php';

class EntityApiTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<int> */
    private array $tenantIds = [];

    private SysTenant $tenant;

    private SysUser $admin;

    private SysUser $reader;

    private SysUser $denied;

    private SysUser $observer;

    private SysUser $selfScope;

    private SysUser $exporter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = RecordTestKit::createTenant();
        $this->tenantIds[] = (int) $this->tenant->id;
        RecordTestKit::installPack($this->tenant);
        $this->admin = $this->roleUser('domain_admin', 'R1', [
            'archetype_defaults' => false,
            'entities' => ['demo_item' => ['*'], 'mold_project' => ['*']],
            'field_masks' => ['demo_item' => ['price' => 'allow', 'title' => 'allow']],
        ]);
        $this->reader = $this->roleUser('domain_admin', 'R2', [
            'archetype_defaults' => false,
            'entities' => ['demo_item' => ['read']],
        ]);
        $this->denied = $this->roleUser('domain_admin', 'R3', ['archetype_defaults' => false]);
        $this->exporter = $this->roleUser('domain_admin', 'R_EXP', [
            'archetype_defaults' => false,
            'entities' => ['demo_item' => ['read', 'export']],
        ]);
        $this->observer = $this->roleUser('observer', 'R_OBS', [
            'archetype_defaults' => false,
            'entities' => ['demo_item' => ['*'], 'mold_project' => ['*']],
            'field_masks' => ['demo_item' => ['price' => 'allow']],
        ]);
        $this->selfScope = $this->roleUser('domain_admin', 'R_SELF', [
            'archetype_defaults' => false,
            'entities' => ['demo_item' => ['read', 'update']],
            'field_masks' => ['demo_item' => ['price' => 'allow']],
        ], ['type' => 'self']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        RecordTestKit::dropTenantSchemas($this->tenantIds);
        parent::tearDown();
    }

    public function test_entity_endpoints_require_authentication(): void
    {
        $cases = [
            ['GET', '/api/v1/entities/demo_item'],
            ['POST', '/api/v1/entities/demo_item'],
            ['GET', '/api/v1/entities/demo_item/1'],
            ['PATCH', '/api/v1/entities/demo_item/1'],
            ['DELETE', '/api/v1/entities/demo_item/1'],
            ['POST', '/api/v1/entities/demo_item/1/actions/cancel'],
            ['GET', '/api/v1/entities/demo_item/export'],
        ];
        foreach ($cases as [$method, $uri]) {
            $this->json($method, $uri)->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
        }
    }

    public function test_list_supports_filters_search_range_sort_pagination_and_masking(): void
    {
        $a = RecordTestKit::seedDemo($this->tenant, ['code' => 'F-01', 'title' => 'Alpha', 'status' => 'draft', 'level' => 'low', 'mode' => 'fast', 'price' => '10.00', 'qty' => 1, 'note' => 'hello', 'start_date' => '2026-01-05']);
        $b = RecordTestKit::seedDemo($this->tenant, ['code' => 'F-02', 'title' => 'Beta', 'status' => 'done', 'level' => 'high', 'mode' => 'slow', 'price' => '20.00', 'qty' => 2, 'note' => null, 'start_date' => '2026-01-10']);
        $c = RecordTestKit::seedDemo($this->tenant, ['code' => 'F-03', 'title' => 'Gamma', 'status' => 'draft', 'level' => 'high', 'mode' => 'seed', 'price' => '30.00', 'qty' => 3, 'note' => 'world', 'start_date' => '2026-02-01']);

        $all = $this->data($this->asUser($this->admin)->getJson('/api/v1/entities/demo_item'));
        $this->assertSame([3, 1, 20], [$all['total'], $all['page'], $all['page_size']]);
        $this->assertSame([$c, $b, $a], array_column($all['items'], 'id'));
        $this->assertEquals(30.0, (float) $all['items'][0]['price']);
        $this->assertArrayNotHasKey('tenant_id', $all['items'][0]);
        $this->assertSame(['items', 'total', 'page', 'page_size'], array_keys($all));

        $draft = $this->data($this->asUser($this->admin)->getJson('/api/v1/entities/demo_item?filter[status]=draft'));
        $this->assertSame(['F-03', 'F-01'], array_column($draft['items'], 'code'));

        $lowDraft = $this->data($this->asUser($this->admin)->getJson('/api/v1/entities/demo_item?filter[level][]=low&filter[status]=draft'));
        $this->assertSame(['F-01'], array_column($lowDraft['items'], 'code'));

        $note = $this->data($this->asUser($this->admin)->getJson('/api/v1/entities/demo_item?filter[note]=hello'));
        $this->assertSame(['F-01'], array_column($note['items'], 'code'));

        $search = $this->data($this->asUser($this->admin)->getJson('/api/v1/entities/demo_item?q=Gamma'));
        $this->assertSame(['F-03'], array_column($search['items'], 'code'));

        $range = $this->data($this->asUser($this->admin)->getJson('/api/v1/entities/demo_item?time_field=start_date&date_from=2026-01-08&date_to=2026-01-12'));
        $this->assertSame(['F-02'], array_column($range['items'], 'code'));

        $sorted = $this->data($this->asUser($this->admin)->getJson('/api/v1/entities/demo_item?sort=title:asc'));
        $this->assertSame(['Alpha', 'Beta', 'Gamma'], array_column($sorted['items'], 'title'));

        $paged = $this->data($this->asUser($this->admin)->getJson('/api/v1/entities/demo_item?sort=id:asc&page=2&page_size=2'));
        $this->assertSame([$c], array_column($paged['items'], 'id'));
        $this->assertSame([3, 2, 2], [$paged['total'], $paged['page'], $paged['page_size']]);

        $clamped = $this->data($this->asUser($this->admin)->getJson('/api/v1/entities/demo_item?page_size=1000'));
        $this->assertSame(100, $clamped['page_size']);

        $masked = $this->data($this->asUser($this->reader)->getJson('/api/v1/entities/demo_item'));
        $this->assertSame(3, $masked['total']);
        $this->assertArrayNotHasKey('price', $masked['items'][0]);
        $this->assertSame('Gamma', $masked['items'][0]['title']);
    }

    public function test_list_query_validation_and_permission_denials(): void
    {
        RecordTestKit::seedDemo($this->tenant);

        foreach ([
            'filter[tenant_id]=1' => 'filter.tenant_id',
            'filter[ghost]=1' => 'filter.ghost',
            'filter[meta][a]=b' => 'filter.meta',
            'filter=abc' => 'filter',
            'sort=title:sideways' => 'sort[0]',
            'sort=-total' => 'sort[0]',
            'sort=title:asc:desc' => 'sort',
            'page=0' => 'page',
            'page_size=abc' => 'page_size',
            'q[]=x' => 'q',
        ] as $query => $key) {
            $response = $this->asUser($this->admin)->getJson('/api/v1/entities/demo_item?'.$query);
            $response->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
            $errors = $this->errors($response);
            $this->assertArrayHasKey($key, $errors, $query);
        }

        $this->asUser($this->denied)->getJson('/api/v1/entities/demo_item')
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $log = $this->lastLog('access', 'denied');
        $this->assertSame(['demo_item', 'permission_missing', (int) $this->denied->id], [$log->object_type, $log->reason, (int) $log->actor_id]);

        $plain = RecordTestKit::createUser($this->tenant);
        $this->asUser($plain)->getJson('/api/v1/entities/demo_item')
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $plainLog = OperationLog::query()->where('tenant_id', $this->tenant->id)->where('actor_id', $plain->id)->where('action', 'access')->where('result', 'denied')->first();
        $this->assertInstanceOf(OperationLog::class, $plainLog);
        $this->assertSame('no_enabled_role', $plainLog->reason);

        $this->asUser($this->admin)->getJson('/api/v1/entities/1bad')
            ->assertStatus(422)->assertJsonPath('code', 'ENTITY_INVALID');
        $this->asUser($this->admin)->getJson('/api/v1/entities/nope')
            ->assertStatus(404)->assertJsonPath('code', 'ENTITY_NOT_FOUND');
    }

    public function test_detail_masks_fields_resolves_relations_state_actions_and_tenant_isolation(): void
    {
        $id = RecordTestKit::seedDemo($this->tenant, ['code' => 'D-01', 'title' => '详情', 'owner_ref' => $this->admin->id, 'price' => '18.50']);
        $inactive = RecordTestKit::seedDemo($this->tenant, ['code' => 'D-02', 'record_status' => 'deleted']);

        $detail = $this->data($this->asUser($this->admin)->getJson('/api/v1/entities/demo_item/'.$id));
        $this->assertSame(['demo_item', 1, [], ['entity' => 'sys_user', 'id' => (int) $this->admin->id, 'label' => $this->admin->name]], [
            $detail['entity'], $detail['version'], $detail['allowed_actions'], $detail['relations']['owner_ref'],
        ]);
        $this->assertSame('详情', $detail['record']['title']);
        $this->assertEquals(18.5, (float) $detail['record']['price']);
        $this->assertArrayNotHasKey('tenant_id', $detail['record']);

        $masked = $this->data($this->asUser($this->reader)->getJson('/api/v1/entities/demo_item/'.$id));
        $this->assertArrayNotHasKey('price', $masked['record']);
        $this->assertSame('详情', $masked['record']['title']);

        $moldId = RecordTestKit::seedMold($this->tenant, ['status' => 'designing']);
        $mold = $this->data($this->asUser($this->admin)->getJson('/api/v1/entities/mold_project/'.$moldId));
        $this->assertSame([$moldId, 'designing'], [$mold['record']['id'], $mold['record']['status']]);
        $this->assertContains('start_progress', $mold['allowed_actions']);
        $this->assertContains('cancel', $mold['allowed_actions']);
        $this->assertNotContains('sneaky_cancel', $mold['allowed_actions']);
        $this->assertNotContains('pause', $mold['allowed_actions']);

        $this->asUser($this->admin)->getJson('/api/v1/entities/demo_item/'.$inactive)
            ->assertStatus(404)->assertJsonPath('code', 'NOT_FOUND');
        $this->asUser($this->admin)->getJson('/api/v1/entities/demo_item/999999')
            ->assertStatus(404)->assertJsonPath('code', 'NOT_FOUND');
        $this->asUser($this->admin)->getJson('/api/v1/entities/demo_item/0')
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')->assertJsonStructure(['errors' => ['id']]);
        $this->asUser($this->denied)->getJson('/api/v1/entities/demo_item/'.$id)
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');

        $other = RecordTestKit::createTenant();
        $this->tenantIds[] = (int) $other->id;
        RecordTestKit::installPack($other);
        $adminB = $this->roleUser('domain_admin', 'R1', [
            'archetype_defaults' => false,
            'entities' => ['demo_item' => ['*']],
            'field_masks' => ['demo_item' => ['price' => 'allow']],
        ], ['type' => 'all'], $other);
        $otherId = RecordTestKit::seedDemo($other, ['code' => 'B-01', 'title' => 'B 租户']);
        $listB = $this->data($this->asUser($adminB)->getJson('/api/v1/entities/demo_item'));
        $this->assertSame([$otherId], array_column($listB['items'], 'id'));
        $detailB = $this->data($this->asUser($adminB)->getJson('/api/v1/entities/demo_item/'.$id));
        $this->assertSame('B 租户', $detailB['record']['title']);
        $this->asUser($adminB)->getJson('/api/v1/entities/demo_item/999999')
            ->assertStatus(404)->assertJsonPath('code', 'NOT_FOUND');
        $this->asUser($this->admin)->getJson('/api/v1/entities/demo_item/999999')
            ->assertStatus(404)->assertJsonPath('code', 'NOT_FOUND');
    }

    public function test_create_audits_and_honors_idempotency(): void
    {
        $payload = RecordTestKit::validData(['code' => 'CR-01', 'title' => '创建', 'price' => '12.50']);
        $created = $this->asUser($this->admin)->postJson('/api/v1/entities/demo_item', $payload);
        $created->assertStatus(201)->assertJsonPath('code', 0)->assertJsonPath('data.allowed_actions', []);
        $data = $this->data($created);
        $record = $data['record'];
        $this->assertSame(['CR-01', '创建', 1, (int) $this->admin->id], [$record['code'], $record['title'], $record['version'], $record['created_by']]);
        $this->assertEquals(12.5, (float) $record['price']);
        $this->assertArrayNotHasKey('tenant_id', $record);
        $log = $this->lastLog('record.create');
        $this->assertSame(['demo_item', (string) $record['id'], (int) $this->admin->id], [$log->object_type, $log->object_id, (int) $log->actor_id]);
        $this->assertNull($log->before_json);
        $this->assertSame('创建', $log->after_json['title'] ?? null);

        $wrapped = $this->asUser($this->admin)->postJson('/api/v1/entities/demo_item', ['data' => RecordTestKit::validData(['code' => 'CR-02'])]);
        $wrapped->assertStatus(201)->assertJsonPath('data.record.code', 'CR-02');

        $idemPayload = RecordTestKit::validData(['code' => 'ID-01', 'title' => '幂等']);
        $first = $this->asUser($this->admin)->withHeader('Idempotency-Key', 'create-key-1')->postJson('/api/v1/entities/demo_item', $idemPayload);
        $first->assertStatus(201);
        $firstId = $this->data($first)['record']['id'];
        $replay = $this->asUser($this->admin)->withHeader('Idempotency-Key', 'create-key-1')->postJson('/api/v1/entities/demo_item', $idemPayload);
        $replay->assertStatus(201)->assertJsonPath('data.record.id', $firstId);
        $this->assertSame(1, DB::table('tenant_'.$this->tenant->id.'.demo_item')->where('code', 'ID-01')->count());
        $this->assertSame(1, OperationLog::query()->where('tenant_id', $this->tenant->id)->where('action', 'record.create')->where('object_id', (string) $firstId)->count());

        $this->asUser($this->admin)->withHeader('Idempotency-Key', 'create-key-1')
            ->postJson('/api/v1/entities/demo_item', RecordTestKit::validData(['code' => 'ID-01', 'title' => '别的']))
            ->assertStatus(422)->assertJsonPath('code', 'IDEMPOTENCY_MISMATCH');

        $this->asUser($this->admin)->postJson('/api/v1/entities/demo_item', RecordTestKit::validData(['code' => 'ID-01']))
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $dupErrors = $this->errors($this->asUser($this->admin)->postJson('/api/v1/entities/demo_item', RecordTestKit::validData(['code' => 'ID-01'])));
        $this->assertArrayHasKey('code', $dupErrors);

        $this->asUser($this->reader)->postJson('/api/v1/entities/demo_item', RecordTestKit::validData())
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->assertSame('permission_missing', $this->lastLog('access', 'denied')->reason);
        $this->asUser($this->observer)->postJson('/api/v1/entities/demo_item', RecordTestKit::validData())
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->assertSame('readonly_role', $this->lastLog('access', 'denied')->reason);
    }

    public function test_record_validation_errors_are_reported(): void
    {
        $empty = $this->asUser($this->admin)->postJson('/api/v1/entities/demo_item', []);
        $empty->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        foreach (['code', 'title', 'qty', 'status'] as $required) {
            $this->assertArrayHasKey($required, $this->errors($empty));
        }

        $bad = $this->asUser($this->admin)->postJson('/api/v1/entities/demo_item', RecordTestKit::validData([
            'code' => 'BAD-01',
            'title' => str_repeat('x', 11),
            'price' => '-1',
            'status' => 'bogus',
            'ghost' => 'x',
            'total' => 5,
        ]));
        $bad->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $errors = $this->errors($bad);
        foreach (['title', 'price', 'status', 'ghost', 'total'] as $key) {
            $this->assertArrayHasKey($key, $errors, $key);
        }

        $this->asUser($this->admin)->postJson('/api/v1/entities/demo_item', [1, 2])
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')->assertJsonStructure(['errors' => ['body']]);
    }

    public function test_update_optimistic_locking_conflict_audit_and_permissions(): void
    {
        $id = RecordTestKit::seedDemo($this->tenant, ['code' => 'UP-01', 'title' => '原']);

        $updated = $this->asUser($this->admin)->patchJson('/api/v1/entities/demo_item/'.$id, ['version' => 1, 'title' => '新']);
        $updated->assertOk()->assertJsonPath('data.record.title', '新')->assertJsonPath('data.record.version', 2)->assertJsonPath('data.allowed_actions', []);
        $log = $this->lastLog('record.update');
        $this->assertSame([(string) $id, '原', '新'], [$log->object_id, $log->before_json['title'] ?? null, $log->after_json['title'] ?? null]);

        $conflict = $this->asUser($this->admin)->patchJson('/api/v1/entities/demo_item/'.$id, ['version' => 1, 'title' => '冲突']);
        $conflict->assertStatus(409)->assertJsonPath('code', 'CONFLICT');
        $errors = $this->errors($conflict);
        $this->assertSame(['2'], $errors['current_version']);
        $this->assertSame(['2'], $errors['version']);
        $this->assertSame(['title'], $errors['diff']);
        $this->assertStringNotContainsString('原', (string) json_encode($errors));
        $this->assertStringNotContainsString('冲突', (string) json_encode($errors));

        $this->asUser($this->admin)->patchJson('/api/v1/entities/demo_item/'.$id, ['title' => '缺版本'])
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')->assertJsonStructure(['errors' => ['version']]);
        $this->asUser($this->admin)->patchJson('/api/v1/entities/demo_item/'.$id, ['version' => 'abc', 'title' => '坏版本'])
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')->assertJsonStructure(['errors' => ['version']]);

        $wrapped = $this->asUser($this->admin)->patchJson('/api/v1/entities/demo_item/'.$id, ['version' => 2, 'data' => ['title' => '包装']]);
        $wrapped->assertOk()->assertJsonPath('data.record.title', '包装')->assertJsonPath('data.record.version', 3);

        $this->asUser($this->admin)->patchJson('/api/v1/entities/demo_item/999999', ['version' => 1, 'title' => 'x'])
            ->assertStatus(404)->assertJsonPath('code', 'NOT_FOUND');
        $this->asUser($this->reader)->patchJson('/api/v1/entities/demo_item/'.$id, ['version' => 3, 'title' => 'x'])
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->assertSame('permission_missing', $this->lastLog('access', 'denied')->reason);
    }

    public function test_self_scope_filters_reads_and_blocks_cross_owner_writes(): void
    {
        $own = RecordTestKit::seedDemo($this->tenant, ['code' => 'OWN-1', 'title' => '我的', 'created_by' => $this->selfScope->id]);
        $other = RecordTestKit::seedDemo($this->tenant, ['code' => 'OTH-1', 'title' => '他人', 'created_by' => $this->admin->id]);

        $list = $this->data($this->asUser($this->selfScope)->getJson('/api/v1/entities/demo_item'));
        $this->assertSame([1, [$own]], [$list['total'], array_column($list['items'], 'id')]);

        $this->asUser($this->selfScope)->getJson('/api/v1/entities/demo_item/'.$other)
            ->assertStatus(404)->assertJsonPath('code', 'NOT_FOUND');
        $this->asUser($this->selfScope)->patchJson('/api/v1/entities/demo_item/'.$other, ['version' => 1, 'title' => '越权'])
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $log = $this->lastLog('access', 'denied');
        $this->assertSame(['demo_item', 'record_out_of_scope', (string) $other], [$log->object_type, $log->reason, $log->object_id]);

        $ok = $this->asUser($this->selfScope)->patchJson('/api/v1/entities/demo_item/'.$own, ['version' => 1, 'title' => '更新']);
        $ok->assertOk()->assertJsonPath('data.record.title', '更新')->assertJsonPath('data.record.version', 2);
    }

    public function test_state_machine_actions_success_and_rejections_are_audited(): void
    {
        $id = RecordTestKit::seedMold($this->tenant, ['status' => 'designing', 'is_frozen' => false]);
        $ok = $this->asUser($this->admin)->postJson('/api/v1/entities/mold_project/'.$id.'/actions/start_progress', ['version' => 1]);
        $ok->assertOk()->assertJsonPath('data.record.status', 'in_progress')->assertJsonPath('data.record.version', 2);
        $actions = $this->data($ok)['allowed_actions'];
        $this->assertContains('pause', $actions);
        $this->assertContains('cancel', $actions);
        $this->assertNotContains('start_progress', $actions);
        $log = $this->lastLog('transition');
        $this->assertSame(['mold_project', (string) $id, 'designing', 'in_progress', 1, 2], [
            $log->object_type, $log->object_id, $log->before_json['status'] ?? null, $log->after_json['status'] ?? null, $log->before_json['version'] ?? null, $log->after_json['version'] ?? null,
        ]);

        $stale = $this->asUser($this->admin)->postJson('/api/v1/entities/mold_project/'.$id.'/actions/pause', ['version' => 99]);
        $stale->assertStatus(409)->assertJsonPath('code', 'INVALID_TRANSITION');
        $errors = $this->errors($stale);
        $this->assertSame(['version_conflict', 'in_progress', ['2'], ['2']], [$errors['reason'], $errors['current_status'], $errors['current_version'], $errors['version']]);
        $this->assertContains('pause', $errors['allowed_actions']);

        $completed = RecordTestKit::seedMold($this->tenant, ['status' => 'completed']);
        $mismatch = $this->asUser($this->admin)->postJson('/api/v1/entities/mold_project/'.$completed.'/actions/start_progress', ['version' => 1]);
        $mismatch->assertStatus(409)->assertJsonPath('code', 'INVALID_TRANSITION');
        $this->assertSame(['from_state_mismatch', 'completed'], [$this->errors($mismatch)['reason'], $this->errors($mismatch)['current_status']]);

        $frozen = RecordTestKit::seedMold($this->tenant, ['status' => 'designing', 'is_frozen' => true]);
        $guard = $this->asUser($this->admin)->postJson('/api/v1/entities/mold_project/'.$frozen.'/actions/start_progress', ['version' => 1]);
        $guard->assertStatus(409)->assertJsonPath('code', 'INVALID_TRANSITION');
        $this->assertStringStartsWith('guard_failed', (string) $this->errors($guard)['reason']);
        $this->assertStringStartsWith('guard_failed', (string) $this->lastLog('transition', 'denied')->reason);

        $sneaky = RecordTestKit::seedMold($this->tenant, ['status' => 'designing']);
        $this->asUser($this->admin)->postJson('/api/v1/entities/mold_project/'.$sneaky.'/actions/sneaky_cancel', ['version' => 1])
            ->assertStatus(409)->assertJsonPath('code', 'INVALID_TRANSITION')->assertJsonPath('errors.reason', 'wildcard_requires_approval');
        $cancel = $this->asUser($this->admin)->postJson('/api/v1/entities/mold_project/'.$sneaky.'/actions/cancel', ['version' => 1]);
        $cancel->assertStatus(409)->assertJsonPath('code', 'INVALID_TRANSITION')->assertJsonPath('errors.reason', 'approval_required');

        $inProgress = RecordTestKit::seedMold($this->tenant, ['status' => 'in_progress']);
        $approval = $this->asUser($this->admin)->postJson('/api/v1/entities/mold_project/'.$inProgress.'/actions/submit_approval', ['version' => 1]);
        $approval->assertStatus(409)->assertJsonPath('code', 'INVALID_TRANSITION')->assertJsonPath('errors.reason', 'approval_required');

        $demo = RecordTestKit::seedDemo($this->tenant);
        $this->asUser($this->admin)->postJson('/api/v1/entities/demo_item/'.$demo.'/actions/approve', ['version' => 1])
            ->assertStatus(409)->assertJsonPath('code', 'ACTION_UNSUPPORTED');
        $this->asUser($this->admin)->postJson('/api/v1/entities/mold_project/'.$id.'/actions/BadAction', ['version' => 2])
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')->assertJsonStructure(['errors' => ['action']]);
        $this->asUser($this->observer)->postJson('/api/v1/entities/mold_project/'.$id.'/actions/cancel', ['version' => 2])
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->assertSame('readonly_role', $this->lastLog('access', 'denied')->reason);
    }

    public function test_export_returns_sanitized_masked_csv_and_audits(): void
    {
        RecordTestKit::seedDemo($this->tenant, ['code' => '=1+1', 'title' => '+cmd', 'status' => 'draft', 'note' => 'n1', 'price' => '10.00']);
        RecordTestKit::seedDemo($this->tenant, ['code' => 'N-1', 'title' => '正常', 'status' => 'done', 'price' => '20.00']);

        $response = $this->asUser($this->exporter)->withHeader('X-Request-Id', 'exp-1')
            ->get('/api/v1/entities/demo_item/export?filter[status]=draft');
        $response->assertOk();
        $response->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $this->assertStringContainsString('attachment; filename="demo_item_export_', (string) $response->headers->get('Content-Disposition'));
        $response->assertHeader('Cache-Control', 'no-store, private');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');

        $content = (string) $response->getContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $content);
        $lines = explode("\n", trim(substr($content, 3)));
        $this->assertCount(2, $lines);
        $header = str_getcsv($lines[0], ',', '"', '');
        $cells = str_getcsv($lines[1], ',', '"', '');
        $this->assertContains('id', $header);
        $this->assertContains('version', $header);
        $this->assertContains('title', $header);
        $this->assertNotContains('price', $header);
        $this->assertNotContains('total', $header);
        $this->assertNotContains('tenant_id', $header);
        $row = array_combine($header, $cells);
        $this->assertSame("'=1+1", $row['code']);
        $this->assertSame("'+cmd", $row['title']);
        $this->assertSame('draft', $row['status']);

        $log = $this->lastLog('export');
        $this->assertSame(['demo_item', null, (int) $this->exporter->id, 'exp-1'], [$log->object_type, $log->object_id, (int) $log->actor_id, $log->request_id]);
        $after = $log->after_json;
        $this->assertSame(['demo_item', 'csv', 1, ['status']], [$after['entity'], $after['format'], $after['rows'], $after['filter_fields']]);
        $this->assertNotContains('price', $after['fields']);
        $this->assertNotContains('tenant_id', $after['fields']);

        $this->asUser($this->reader)->getJson('/api/v1/entities/demo_item/export')
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->assertSame('permission_missing', $this->lastLog('access', 'denied')->reason);
    }

    public function test_export_enforces_row_limit(): void
    {
        $table = SqlNaming::quote('tenant_'.$this->tenant->id).'.'.SqlNaming::quote(SqlNaming::physicalTable('demo_item'));
        DB::statement(
            "insert into {$table} (tenant_id, code, title, qty, active, status, mode, record_status, version, created_at, updated_at) "
            ."select ?, 'B-' || lpad(g::text, 6, '0'), 'x', 1, true, 'draft', 'seed', 'active', 1, now(), now() from generate_series(1, 5001) as g",
            [$this->tenant->id],
        );
        $limit = $this->asUser($this->admin)->getJson('/api/v1/entities/demo_item/export');
        $limit->assertStatus(422)->assertJsonPath('code', 'EXPORT_ROW_LIMIT_EXCEEDED');
        $errors = $this->errors($limit);
        $this->assertSame([['5000'], ['5001']], [$errors['limit'], $errors['total']]);
    }

    public function test_sensitive_reads_are_audited_without_values(): void
    {
        $registry = PackRegistry::query()->where('pack_id', 'DEMO')->where('version', '1.0.0')->firstOrFail();
        $manifest = $registry->manifest;
        foreach ($manifest['files']['entities']['entities'] as $i => $entity) {
            if (($entity['key'] ?? null) !== 'demo_item') {
                continue;
            }
            foreach ($entity['fields'] as $j => $field) {
                if (($field['key'] ?? null) === 'title') {
                    $manifest['files']['entities']['entities'][$i]['fields'][$j]['sensitive'] = true;
                }
            }
        }
        $registry->forceFill(['manifest' => $manifest])->save();
        $id = RecordTestKit::seedDemo($this->tenant, ['code' => 'SECRET-1', 'title' => '秘密标题']);

        $list = $this->data($this->asUser($this->admin)->getJson('/api/v1/entities/demo_item')->assertOk());
        $this->assertSame('秘密标题', $list['items'][0]['title']);
        $detail = $this->data($this->asUser($this->admin)->getJson('/api/v1/entities/demo_item/'.$id)->assertOk());
        $this->assertSame('秘密标题', $detail['record']['title']);
        $this->assertSame(200, $this->asUser($this->admin)->get('/api/v1/entities/demo_item/export')->getStatusCode());

        $logs = OperationLog::query()->where('tenant_id', $this->tenant->id)->where('action', 'read_sensitive')->where('result', 'success')->orderBy('id')->get()->all();
        $operations = [];
        foreach ($logs as $log) {
            $this->assertSame(['title'], $log->after_json['fields'] ?? null);
            $this->assertSame('demo_item', $log->after_json['entity'] ?? null);
            $this->assertStringNotContainsString('秘密标题', (string) json_encode($log->after_json));
            $operations[] = $log->after_json['operation'] ?? null;
        }
        $this->assertSame(['records', 'detail', 'export'], $operations);
        $this->assertCount(3, $logs);
    }

    /**
     * @param  array<string, mixed>  $permissions
     * @param  array<string, mixed>  $dataScope
     */
    private function roleUser(string $archetype, string $roleCode, array $permissions, array $dataScope = ['type' => 'all'], ?SysTenant $tenant = null): SysUser
    {
        [$user] = RecordTestKit::createUserWithRole($tenant ?? $this->tenant, $archetype, [
            'role_code' => $roleCode,
            'permissions' => $permissions,
            'data_scope' => $dataScope,
        ]);

        return $user;
    }

    private function asUser(SysUser $user): self
    {
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('entity-api-test')->plainTextToken);
    }

    public function test_delete_requires_confirmation_and_non_super_can_only_soft_delete(): void
    {
        $id = RecordTestKit::seedDemo($this->tenant, ['code' => 'DEL-1', 'title' => '待删']);

        $this->asUser($this->admin)->deleteJson('/api/v1/entities/demo_item/'.$id)
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonStructure(['errors' => ['confirm']]);

        $this->asUser($this->admin)->deleteJson('/api/v1/entities/demo_item/'.$id, [
            'confirm' => true,
            'hard' => true,
            'reason' => '越权硬删',
        ])->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->assertNotNull(DB::table('tenant_'.$this->tenant->id.'.demo_item')->where('id', $id)->first());

        $soft = $this->asUser($this->admin)->deleteJson('/api/v1/entities/demo_item/'.$id, [
            'confirm' => true,
            'reason' => '清理',
            'record_status' => 'voided',
        ]);
        $soft->assertOk()->assertJsonPath('data.deleted', true)->assertJsonPath('data.mode', 'soft');

        $row = DB::table('tenant_'.$this->tenant->id.'.demo_item')->where('id', $id)->first();
        $this->assertNotNull($row);
        $this->assertSame(['voided', 2], [$row->record_status, (int) $row->version]);
        $this->assertSame('清理', $this->lastLog('record.delete')->reason);
        $this->asUser($this->admin)->getJson('/api/v1/entities/demo_item/'.$id)->assertStatus(404);
    }

    public function test_super_delete_hard_deletes_only_with_confirmation(): void
    {
        $super = $this->roleUser('executive', 'R_SUPER_DEL', [
            'archetype_defaults' => false,
            'admin' => ['data' => ['destroy']],
            'entities' => ['demo_item' => ['read', 'delete']],
            'field_masks' => ['demo_item' => ['price' => 'allow', 'title' => 'allow']],
        ]);

        $id = RecordTestKit::seedDemo($this->tenant, ['code' => 'DEL-2', 'title' => '硬删']);
        $this->asUser($super)->deleteJson('/api/v1/entities/demo_item/'.$id)
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->assertNotNull(DB::table('tenant_'.$this->tenant->id.'.demo_item')->where('id', $id)->first());

        $hard = $this->asUser($super)->deleteJson('/api/v1/entities/demo_item/'.$id, [
            'confirm' => true,
            'reason' => '合规删除',
        ]);
        $hard->assertOk()->assertJsonPath('data.deleted', true)->assertJsonPath('data.mode', 'hard');
        $this->assertNull(DB::table('tenant_'.$this->tenant->id.'.demo_item')->where('id', $id)->first());

        $log = $this->lastLog('record.force_delete');
        $this->assertSame('DEL-2', $log->before_json['code'] ?? null);
        $this->assertTrue($log->after_json['hard_deleted'] ?? false);
        $this->assertSame('合规删除', $log->reason);

        $second = RecordTestKit::seedDemo($this->tenant, ['code' => 'DEL-3', 'title' => '显式软删']);
        $this->asUser($super)->deleteJson('/api/v1/entities/demo_item/'.$second, [
            'confirm' => true,
            'hard' => false,
            'reason' => '软删',
        ])->assertOk()->assertJsonPath('data.mode', 'soft');
        $this->assertSame('cancelled', DB::table('tenant_'.$this->tenant->id.'.demo_item')->where('id', $second)->value('record_status'));
    }

    private function lastLog(string $action, string $result = 'success'): OperationLog
    {
        $log = OperationLog::query()
            ->where('tenant_id', $this->tenant->id)
            ->where('action', $action)
            ->where('result', $result)
            ->orderByDesc('id')
            ->first();
        $this->assertInstanceOf(OperationLog::class, $log);

        return $log;
    }

    /**
     * @param  TestResponse<Response>  $response
     * @return array<string, mixed>
     */
    private function data(TestResponse $response): array
    {
        $data = $response->json('data');
        $this->assertIsArray($data);

        /** @var array<string, mixed> $data */
        return $data;
    }

    /**
     * @param  TestResponse<Response>  $response
     * @return array<string, mixed>
     */
    private function errors(TestResponse $response): array
    {
        $errors = $response->json('errors');
        $this->assertIsArray($errors);

        /** @var array<string, mixed> $errors */
        return $errors;
    }
}
