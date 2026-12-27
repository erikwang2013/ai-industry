<?php

namespace Tests\Feature;

use App\Models\OperationLog;
use App\Models\PackInstalledDefinition;
use App\Models\SysTenant;
use App\Models\SysUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FormTestKit;
use Tests\Support\RecordTestKit;
use Tests\TestCase;

require_once __DIR__.'/../Support/RecordTestKit.php';
require_once __DIR__.'/../Support/FormTestKit.php';

class MetaApiTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<int> */
    private array $tenantIds = [];

    private SysTenant $tenant;

    private SysUser $r1;

    private SysUser $r2;

    private SysUser $r3;

    private SysUser $plain;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = RecordTestKit::createTenant();
        $this->tenantIds[] = (int) $this->tenant->id;
        RecordTestKit::installPack($this->tenant);
        $this->installForm($this->tenant, 'F1', FormTestKit::demoForm(), str_repeat('b', 64));
        $this->installForm($this->tenant, 'F2', $this->moldForm(), str_repeat('c', 64));

        [$this->r1] = RecordTestKit::createUserWithRole($this->tenant, 'domain_admin', [
            'role_code' => 'R1',
            'permissions' => [
                'archetype_defaults' => false,
                'entities' => ['demo_item' => ['*'], 'mold_project' => ['*']],
                'forms' => ['F1' => ['submit', 'save_draft', 'approve'], 'F2' => ['submit', 'start_progress']],
                'field_masks' => ['demo_item' => ['price' => 'allow']],
            ],
        ]);
        [$this->r2] = RecordTestKit::createUserWithRole($this->tenant, 'domain_admin', [
            'role_code' => 'R2',
            'permissions' => [
                'archetype_defaults' => false,
                'entities' => ['demo_item' => ['read']],
                'forms' => ['F1' => ['submit']],
            ],
        ]);
        [$this->r3] = RecordTestKit::createUserWithRole($this->tenant, 'domain_admin', [
            'role_code' => 'R3',
            'permissions' => ['archetype_defaults' => false],
        ]);
        $this->plain = RecordTestKit::createUser($this->tenant);
        $this->plain->forceFill(['username' => 'meta_plain_user', 'name' => 'Plain User'])->save();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        RecordTestKit::dropTenantSchemas($this->tenantIds);
        parent::tearDown();
    }

    public function test_meta_lookup_and_calendar_require_authentication(): void
    {
        foreach ([
            '/api/v1/meta/manifest',
            '/api/v1/meta/forms/F1',
            '/api/v1/meta/entities/demo_item',
            '/api/v1/meta/dictionaries/DEMO.status',
            '/api/v1/meta/work-calendar?from=2026-12-21&to=2026-12-25',
            '/api/v1/lookup/demo_item',
        ] as $uri) {
            $this->getJson($uri)->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
        }
    }

    public function test_manifest_reflects_pack_entities_forms_dictionaries_and_state_actions(): void
    {
        $r1 = $this->data($this->asUser($this->r1)->getJson('/api/v1/meta/manifest'));
        $this->assertSame(['DEMO', '1.0.0', 'Demo Pack', null], [$r1['pack']['pack_id'], $r1['pack']['pack_version'], $r1['pack']['name'], $r1['pack']['description']]);
        $this->assertNull($r1['main_object']);
        $entities = $this->keyBy($r1['entities'], 'key');
        $this->assertSame(['demo_item', 'mold_project'], array_keys($entities));
        $this->assertSame(['read', 'create', 'update', 'delete', 'transition', 'export'], $entities['demo_item']['actions']);
        $this->assertSame(['read', 'create', 'update', 'delete', 'transition', 'export'], $entities['mold_project']['actions']);

        $forms = $this->keyBy($r1['forms'], 'code');
        $this->assertSame(['F1', 'F2'], array_keys($forms));
        $this->assertSame('Demo Form', $forms['F1']['name']);
        $this->assertSame('demo_item', $forms['F1']['entity']);
        $this->assertSame(['submit', 'save_draft', 'approve'], array_column($forms['F1']['actions'], 'code'));
        $this->assertSame(['submit', 'draft', 'custom'], array_column($forms['F1']['actions'], 'type'));
        $this->assertSame('Mold Form', $forms['F2']['name']);
        $this->assertSame(['submit', 'start_progress'], array_column($forms['F2']['actions'], 'code'));
        $this->assertSame(['submit', 'action'], array_column($forms['F2']['actions'], 'type'));
        $this->assertSame(['DEMO.status', 'MOLD.status'], $r1['dictionaries']);

        $actions = $this->keyBy($r1['actions'], 'code');
        $this->assertCount(9, $r1['actions']);
        $this->assertTrue($actions['cancel']['requires_approval']);
        $this->assertSame(['*'], $actions['cancel']['from']);
        $this->assertSame('cancelled', $actions['cancel']['to']);
        $this->assertFalse($actions['sneaky_cancel']['requires_approval']);
        $this->assertFalse($actions['start_progress']['requires_approval']);
        $this->assertSame('mold_project', $actions['start_progress']['entity']);

        $r2 = $this->data($this->asUser($this->r2)->getJson('/api/v1/meta/manifest'));
        $r2Entities = $this->keyBy($r2['entities'], 'key');
        $this->assertSame(['demo_item'], array_keys($r2Entities));
        $this->assertSame(['read'], $r2Entities['demo_item']['actions']);
        $r2Forms = $this->keyBy($r2['forms'], 'code');
        $this->assertSame(['F1'], array_keys($r2Forms));
        $this->assertSame(['submit'], array_column($r2Forms['F1']['actions'], 'code'));
        $this->assertSame([], $r2['actions']);
        $this->assertSame(['DEMO.status', 'MOLD.status'], $r2['dictionaries']);

        $plain = $this->data($this->asUser($this->plain)->getJson('/api/v1/meta/manifest'));
        $this->assertSame('DEMO', $plain['pack']['pack_id']);
        $this->assertSame([], $plain['entities']);
        $this->assertSame([], $plain['forms']);
        $this->assertSame(['DEMO.status', 'MOLD.status'], $plain['dictionaries']);
    }

    public function test_form_meta_crops_fields_and_actions_and_audits_role_denial(): void
    {
        $r1 = $this->data($this->asUser($this->r1)->getJson('/api/v1/meta/forms/F1'));
        $this->assertSame('F1', $r1['code']);
        $this->assertSame('demo_item', $r1['entity']);
        $this->assertArrayNotHasKey('schema_name', $r1);
        $this->assertArrayNotHasKey('entity_table', $r1);
        $this->assertArrayHasKey('secret', $r1['fields']);
        $this->assertArrayHasKey('price', $r1['fields']);
        $this->assertSame(['submit', 'save_draft', 'approve'], array_column($r1['actions'], 'code'));
        $this->assertSame([], $r1['initial_values']);
        $this->assertNull($r1['record']);

        $r2 = $this->data($this->asUser($this->r2)->getJson('/api/v1/meta/forms/F1'));
        $this->assertArrayNotHasKey('secret', $r2['fields']);
        $this->assertArrayHasKey('price', $r2['fields']);
        $this->assertSame(['submit'], array_column($r2['actions'], 'code'));

        $this->asUser($this->r3)->getJson('/api/v1/meta/forms/F1')
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $log = OperationLog::query()->where('tenant_id', $this->tenant->id)->where('action', 'access')->where('result', 'denied')->orderByDesc('id')->first();
        $this->assertInstanceOf(OperationLog::class, $log);
        $this->assertSame(['form', 'form_role_denied', 'F1', (int) $this->r3->id], [$log->object_type, $log->reason, $log->object_id, (int) $log->actor_id]);
        $this->assertSame('form:F1:view', $log->after_json['permission'] ?? null);
        $this->assertSame('F1', $log->after_json['resource'] ?? null);

        $this->asUser($this->r1)->getJson('/api/v1/meta/forms/1bad')
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')->assertJsonStructure(['errors' => ['form_code']]);
        $this->asUser($this->r1)->getJson('/api/v1/meta/forms/F9')
            ->assertStatus(404)->assertJsonPath('code', 'FORM_NOT_FOUND');
    }

    public function test_form_meta_with_record_applies_masking_and_validates_id(): void
    {
        $id = RecordTestKit::seedDemo($this->tenant, ['code' => 'META-1', 'title' => '表单标题', 'price' => '33.00']);

        $r1 = $this->data($this->asUser($this->r1)->getJson('/api/v1/meta/forms/F1?id='.$id));
        $this->assertSame($id, $r1['record']['id']);
        $alias = $this->data($this->asUser($this->r1)->getJson('/api/v1/meta/forms/F1?record_id='.$id));
        $this->assertSame($id, $alias['record']['id']);
        $this->assertSame('表单标题', $alias['record']['title']);
        $this->assertSame('表单标题', $r1['record']['title']);
        $this->assertEquals(33.0, (float) $r1['record']['price']);
        $this->assertSame(1, $r1['record']['version']);
        $this->assertArrayNotHasKey('tenant_id', $r1['record']);
        $this->assertArrayNotHasKey('created_by', $r1['record']);

        $r2 = $this->data($this->asUser($this->r2)->getJson('/api/v1/meta/forms/F1?id='.$id));
        $this->assertSame('表单标题', $r2['record']['title']);
        $this->assertArrayNotHasKey('price', $r2['record']);

        $this->asUser($this->r1)->getJson('/api/v1/meta/forms/F1?id=abc')
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')->assertJsonStructure(['errors' => ['id']]);
        $this->asUser($this->r1)->getJson('/api/v1/meta/forms/F1?id=999999')
            ->assertStatus(404)->assertJsonPath('code', 'NOT_FOUND');
    }

    public function test_entity_meta_lists_visible_fields_filters_actions_and_permissions(): void
    {
        $r1 = $this->data($this->asUser($this->r1)->getJson('/api/v1/meta/entities/demo_item'));
        $this->assertSame(['demo_item', 'id'], [$r1['entity'], $r1['primary_key']]);
        $fields = $this->keyBy($r1['fields'], 'key');
        $this->assertArrayHasKey('price', $fields);
        $this->assertArrayHasKey('secret', $fields);
        $this->assertTrue($fields['total']['readonly']);
        $this->assertTrue($fields['code']['unique']);
        $this->assertFalse($fields['title']['readonly']);
        $this->assertSame('DEMO.status', $fields['status']['dictionary']);
        $this->assertSame(['low', 'normal', 'high'], $fields['level']['values']);
        $this->assertContains('price', $r1['list_columns']);
        $this->assertNotContains('tenant_id', $r1['list_columns']);
        $filters = $this->keyBy($r1['filters'], 'field');
        $this->assertArrayHasKey('status', $filters);
        $this->assertSame('DEMO.status', $filters['status']['dictionary']);
        $this->assertArrayNotHasKey('total', $filters);
        $this->assertArrayNotHasKey('meta', $filters);
        $this->assertArrayNotHasKey('tenant_id', $filters);
        $this->assertSame(
            ['read' => true, 'create' => true, 'update' => true, 'delete' => true, 'transition' => true, 'export' => true],
            $r1['permissions'],
        );
        $this->assertSame([], $r1['actions']);

        $r2 = $this->data($this->asUser($this->r2)->getJson('/api/v1/meta/entities/demo_item'));
        $r2Fields = $this->keyBy($r2['fields'], 'key');
        $this->assertArrayNotHasKey('price', $r2Fields);
        $this->assertNotContains('price', $r2['list_columns']);
        $this->assertArrayNotHasKey('price', $this->keyBy($r2['filters'], 'field'));
        $this->assertSame(
            ['read' => true, 'create' => false, 'update' => false, 'delete' => false, 'transition' => false, 'export' => false],
            $r2['permissions'],
        );

        $mold = $this->data($this->asUser($this->r1)->getJson('/api/v1/meta/entities/mold_project'));
        $moldActions = $this->keyBy($mold['actions'], 'code');
        $this->assertCount(9, $mold['actions']);
        $this->assertArrayHasKey('start_progress', $moldActions);
        $this->assertTrue($moldActions['cancel']['requires_approval']);

        $this->asUser($this->r3)->getJson('/api/v1/meta/entities/demo_item')
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $log = OperationLog::query()->where('tenant_id', $this->tenant->id)->where('action', 'access')->where('result', 'denied')->orderByDesc('id')->first();
        $this->assertInstanceOf(OperationLog::class, $log);
        $this->assertSame(['demo_item', 'permission_missing', (int) $this->r3->id], [$log->object_type, $log->reason, (int) $log->actor_id]);
        $this->assertSame('entity:demo_item:read', $log->after_json['permission'] ?? null);

        $this->asUser($this->r1)->getJson('/api/v1/meta/entities/1bad')
            ->assertStatus(422)->assertJsonPath('code', 'ENTITY_INVALID');
        $this->asUser($this->r1)->getJson('/api/v1/meta/entities/nope')
            ->assertStatus(404)->assertJsonPath('code', 'ENTITY_NOT_FOUND');
    }

    public function test_dictionary_endpoint_filters_disabled_handles_unknown_and_validates_code(): void
    {
        $data = $this->data($this->asUser($this->r2)->getJson('/api/v1/meta/dictionaries/DEMO.status'));
        $this->assertSame('DEMO.status', $data['dict_code']);
        $this->assertFalse($data['include_disabled']);
        $this->assertSame(['draft', 'paused', 'done'], array_column($data['items'], 'code'));
        $this->assertSame(
            ['code' => 'draft', 'label' => '草稿', 'item_code' => 'draft', 'item_label' => '草稿', 'sort' => 10, 'status' => 'enabled', 'source' => 'tenant_override', 'referenced_count' => 0],
            $data['items'][0],
        );

        $all = $this->data($this->asUser($this->r2)->getJson('/api/v1/meta/dictionaries/DEMO.status?include_disabled=1'));
        $this->assertTrue($all['include_disabled']);
        $this->assertSame(['draft', 'paused', 'done', 'legacy'], array_column($all['items'], 'code'));

        $unknown = $this->data($this->asUser($this->r2)->getJson('/api/v1/meta/dictionaries/DEMO.missing'));
        $this->assertSame([], $unknown['items']);

        $this->asUser($this->r2)->getJson('/api/v1/meta/dictionaries/1bad')
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')->assertJsonStructure(['errors' => ['dict_code']]);
    }

    public function test_work_calendar_defaults_to_weekdays_and_validates_range(): void
    {
        $week = $this->data($this->asUser($this->plain)->getJson('/api/v1/meta/work-calendar?from=2026-12-21&to=2026-12-25'));
        $this->assertEquals(40.0, $week['available_hours']);
        $this->assertSame(['2026-12-21', '2026-12-25', null, null, 'Asia/Shanghai'], [$week['from'], $week['to'], $week['dept_id'], $week['equipment_id'], $week['timezone']]);

        $weekend = $this->data($this->asUser($this->plain)->getJson('/api/v1/meta/work-calendar?from=2026-12-19&to=2026-12-20'));
        $this->assertEquals(0.0, $weekend['available_hours']);

        $reversed = $this->data($this->asUser($this->plain)->getJson('/api/v1/meta/work-calendar?from=2026-12-25&to=2026-12-21'));
        $this->assertEquals(0.0, $reversed['available_hours']);

        $this->asUser($this->plain)->getJson('/api/v1/meta/work-calendar?from=2026-12-21')
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')->assertJsonStructure(['errors' => ['to']]);
        $this->asUser($this->plain)->getJson('/api/v1/meta/work-calendar?from=2026-02-30&to=2026-03-05')
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')->assertJsonStructure(['errors' => ['from']]);
        $this->asUser($this->plain)->getJson('/api/v1/meta/work-calendar?from=2026-12-21&to=2026-12-25&dept_id=0')
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')->assertJsonStructure(['errors' => ['dept_id']]);
    }

    public function test_lookup_demo_item_returns_display_fields_with_masking_and_tenant_isolation(): void
    {
        $first = RecordTestKit::seedDemo($this->tenant, ['code' => 'LK-1', 'title' => '种子一']);
        RecordTestKit::seedDemo($this->tenant, ['code' => 'LK-2', 'title' => '其他']);

        $other = RecordTestKit::createTenant();
        $this->tenantIds[] = (int) $other->id;
        RecordTestKit::installPack($other);
        RecordTestKit::seedDemo($other, ['code' => 'LX-9', 'title' => '种子一']);

        $all = $this->data($this->asUser($this->r1)->getJson('/api/v1/lookup/demo_item'));
        $this->assertSame(['demo_item', 2, 20], [$all['entity'], $all['total'], $all['limit']]);
        $this->assertSame(['id', 'title', 'code', 'status', 'level', 'mode'], array_keys($all['items'][0]));
        $this->assertSame($first, $all['items'][0]['id']);
        $this->assertSame('LK-1', $all['items'][0]['code']);

        $filtered = $this->data($this->asUser($this->r1)->getJson('/api/v1/lookup/demo_item?q='.urlencode('种子一')));
        $this->assertSame(1, $filtered['total']);
        $this->assertSame('LK-1', $filtered['items'][0]['code']);

        $isolated = $this->data($this->asUser($this->r1)->getJson('/api/v1/lookup/demo_item?q=LX-9'));
        $this->assertSame([], $isolated['items']);
        $this->assertSame(0, $isolated['total']);

        $secondTenant = $this->data($this->asUser(RecordTestKit::createUserWithRole($other, 'domain_admin', [
            'role_code' => 'R1',
            'permissions' => ['archetype_defaults' => false, 'entities' => ['demo_item' => ['read']]],
        ])[0])->getJson('/api/v1/lookup/demo_item'));
        $this->assertSame(1, $secondTenant['total']);
        $this->assertSame('LX-9', $secondTenant['items'][0]['code']);

        $this->asUser($this->r3)->getJson('/api/v1/lookup/demo_item')
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asUser($this->r1)->getJson('/api/v1/lookup/demo_item?limit=0')
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')->assertJsonStructure(['errors' => ['limit']]);
        $this->asUser($this->r1)->getJson('/api/v1/lookup/demo_item?q='.str_repeat('a', 201))
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')->assertJsonStructure(['errors' => ['q']]);
        $this->asUser($this->r1)->getJson('/api/v1/lookup/demo_item?q[]=x')
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')->assertJsonStructure(['errors' => ['q']]);
    }

    public function test_lookup_sys_user_returns_active_same_tenant_users_only(): void
    {
        RecordTestKit::createUser($this->tenant, ['username' => 'alice_a', 'name' => 'Alice A']);
        RecordTestKit::createUser($this->tenant, ['username' => 'alice_off', 'name' => 'Alice Off', 'status' => 'disabled']);
        $other = RecordTestKit::createTenant();
        $this->tenantIds[] = (int) $other->id;
        RecordTestKit::createUser($other, ['username' => 'alice_b', 'name' => 'Alice B']);

        $matches = $this->data($this->asUser($this->r2)->getJson('/api/v1/lookup/sys_user?q=alice'));
        $this->assertSame(['sys_user', 1, 20], [$matches['entity'], $matches['total'], $matches['limit']]);
        $this->assertSame(['id', 'username', 'name'], array_keys($matches['items'][0]));
        $this->assertSame('alice_a', $matches['items'][0]['username']);
        $this->assertSame('Alice A', $matches['items'][0]['name']);

        $clamped = $this->data($this->asUser($this->r2)->getJson('/api/v1/lookup/sys_user?limit=999'));
        $this->assertSame(50, $clamped['limit']);
        $usernames = array_column($clamped['items'], 'username');
        $this->assertContains('alice_a', $usernames);
        $this->assertNotContains('alice_off', $usernames);
        $this->assertNotContains('alice_b', $usernames);
    }

    /**
     * @return array<string, mixed>
     */
    private function moldForm(): array
    {
        return [
            'code' => 'F2', 'name' => 'Mold Form', 'entity' => 'mold_project', 'mode' => 'edit',
            'title_field' => 'name', 'layout' => ['columns' => 1], 'roles' => ['R1'],
            'sections' => [[
                'key' => 'base', 'title' => '基本信息',
                'fields' => ['mold_no', 'name', 'status', 'amount', 'production_mode', 'due_date', 'plan_start', 'plan_finish', 'is_frozen'],
            ]],
            'fields' => [],
            'actions' => [
                ['code' => 'submit', 'label' => '提交'],
                ['code' => 'start_progress', 'label' => '开始'],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function installForm(SysTenant $tenant, string $code, array $body, string $checksum): void
    {
        PackInstalledDefinition::create([
            'tenant_id' => $tenant->id,
            'pack_id' => 'DEMO',
            'pack_version' => '1.0.0',
            'def_type' => 'form',
            'code' => $code,
            'body_json' => $body,
            'checksum' => $checksum,
        ]);
    }

    private function asUser(SysUser $user): self
    {
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('meta-api-test')->plainTextToken);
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
     * @param  array<mixed>  $rows
     * @return array<string, array<string, mixed>>
     */
    private function keyBy(array $rows, string $key): array
    {
        $map = [];
        foreach ($rows as $row) {
            if (is_array($row) && is_string($row[$key] ?? null)) {
                $map[$row[$key]] = $row;
            }
        }

        return $map;
    }
}
