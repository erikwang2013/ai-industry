<?php

namespace Tests\Feature;

use App\Models\OperationLog;
use App\Models\PackInstalledDefinition;
use App\Models\SysTenant;
use App\Models\SysUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FormTestKit;
use Tests\Support\RecordTestKit;
use Tests\TestCase;

require_once __DIR__.'/../Support/RecordTestKit.php';
require_once __DIR__.'/../Support/FormTestKit.php';

class FormSubmitApiTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<int> */
    private array $tenantIds = [];

    private SysTenant $tenant;

    private SysUser $r1;

    private SysUser $r2;

    private SysUser $r3;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = RecordTestKit::createTenant();
        $this->tenantIds[] = (int) $this->tenant->id;
        RecordTestKit::installPack($this->tenant);
        $this->installForm('F1', FormTestKit::demoForm(), str_repeat('b', 64));
        $this->installForm('F2', $this->moldForm(), str_repeat('c', 64));
        $this->r1 = $this->roleUser('domain_admin', 'R1', [
            'archetype_defaults' => false,
            'entities' => ['demo_item' => ['*'], 'mold_project' => ['*']],
            'forms' => ['F1' => ['submit', 'save_draft', 'approve'], 'F2' => ['submit', 'start_progress']],
            'field_masks' => ['demo_item' => ['price' => 'allow']],
        ]);
        $this->r2 = $this->roleUser('operator', 'R2', [
            'archetype_defaults' => false,
            'forms' => ['F1' => ['submit', 'save_draft']],
        ]);
        $this->r3 = $this->roleUser('domain_admin', 'R3', ['archetype_defaults' => false]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        RecordTestKit::dropTenantSchemas($this->tenantIds);
        parent::tearDown();
    }

    public function test_form_submit_requires_authentication(): void
    {
        $this->postJson('/api/v1/forms/F1/submit', [])->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
    }

    public function test_form_access_and_request_validation(): void
    {
        $this->asUser($this->r3)->postJson('/api/v1/forms/F1/submit', ['data' => []])
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $log = $this->lastLog('access', 'denied');
        $this->assertSame(['form', 'form_role_denied', 'F1', 'form:F1:submit', 'F1', (int) $this->r3->id], [
            $log->object_type, $log->reason, $log->object_id, $log->after_json['permission'] ?? null, $log->after_json['resource'] ?? null, (int) $log->actor_id,
        ]);

        $this->asUser($this->r1)->postJson('/api/v1/forms/1bad/submit', [])
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')->assertJsonStructure(['errors' => ['form_code']]);
        $this->asUser($this->r1)->postJson('/api/v1/forms/F9/submit', [])
            ->assertStatus(404)->assertJsonPath('code', 'FORM_NOT_FOUND');
        $this->asUser($this->r1)->postJson('/api/v1/forms/F1/submit', [1, 2])
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')->assertJsonStructure(['errors' => ['body']]);
        $this->asUser($this->r1)->postJson('/api/v1/forms/F1/submit', ['action' => 'Bad Action'])
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')->assertJsonStructure(['errors' => ['action']]);
    }

    public function test_submit_creates_record_audits_and_is_idempotent(): void
    {
        $created = $this->asUser($this->r1)->postJson('/api/v1/forms/F1/submit', FormTestKit::validInput(['code' => 'A-10', 'file_id' => 7]));
        $created->assertOk()->assertJsonPath('code', 0)->assertJsonPath('data.form_code', 'F1')
            ->assertJsonPath('data.action', 'submit')->assertJsonPath('data.allowed_actions', [])
            ->assertJsonPath('data.next_actions', [])->assertJsonPath('data.idempotency_key', null);
        $data = $this->data($created);
        $record = $data['record'];
        $this->assertSame(['A-10', '测试', '12.50', 1, 6], [$record['code'], $record['title'], (string) $record['price'], $record['version'], $record['parent_ref']]);
        $this->assertArrayNotHasKey('tenant_id', $record);
        $log = $this->lastLog('record.create');
        $this->assertSame(['demo_item', (string) $record['id'], (int) $this->r1->id], [$log->object_type, $log->object_id, (int) $log->actor_id]);
        $this->assertNull($log->before_json);
        $this->assertSame('测试', $log->after_json['title'] ?? null);

        $body = ['data' => FormTestKit::validInput(['code' => 'A-102', 'file_id' => 7]), 'idempotency_key' => 'form-create-1'];
        $first = $this->asUser($this->r1)->postJson('/api/v1/forms/F1/submit', $body);
        $first->assertOk()->assertJsonPath('data.idempotency_key', 'form-create-1');
        $firstId = $this->data($first)['record']['id'];
        $replay = $this->asUser($this->r1)->postJson('/api/v1/forms/F1/submit', $body);
        $replay->assertOk()->assertJsonPath('data.record.id', $firstId);
        $this->assertSame(1, DB::table('tenant_'.$this->tenant->id.'.demo_item')->where('code', 'A-102')->count());
        $this->assertSame(1, OperationLog::query()->where('tenant_id', $this->tenant->id)->where('action', 'record.create')->where('object_id', (string) $firstId)->count());

        $this->asUser($this->r1)->postJson('/api/v1/forms/F1/submit', [
            'data' => FormTestKit::validInput(['code' => 'A-103', 'file_id' => 7]),
            'idempotency_key' => 'form-create-1',
        ])->assertStatus(422)->assertJsonPath('code', 'IDEMPOTENCY_MISMATCH');

        $dup = $this->asUser($this->r1)->postJson('/api/v1/forms/F1/submit', FormTestKit::validInput(['code' => 'A-102', 'file_id' => 7]));
        $dup->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->assertArrayHasKey('code', $this->errors($dup));

        $multi = $this->asUser($this->r1)->postJson('/api/v1/forms/F1/submit', FormTestKit::validInput(['code' => 'A-104', 'file_id' => [1, 2]]));
        $multi->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->assertArrayHasKey('file_id', $this->errors($multi));
    }

    public function test_form_validation_hidden_fields_and_readonly_inputs(): void
    {
        $bad = $this->asUser($this->r1)->postJson('/api/v1/forms/F1/submit', FormTestKit::validInput([
            'code' => 'C-1', 'title' => '123456', 'count' => 0, 'mode' => 'turbo', 'ghost' => 'x',
        ]));
        $bad->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $errors = $this->errors($bad);
        foreach (['code', 'title', 'count', 'mode', 'ghost'] as $key) {
            $this->assertArrayHasKey($key, $errors, $key);
        }

        $readonly = $this->asUser($this->r1)->postJson('/api/v1/forms/F1/submit', [
            'data' => FormTestKit::validInput(['code' => 'A-201', 'file_id' => 7, 'total' => 9, 'id' => 5]),
        ]);
        $readonly->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $roErrors = $this->errors($readonly);
        $this->assertArrayHasKey('total', $roErrors);
        $this->assertArrayHasKey('id', $roErrors);

        $hidden = $this->asUser($this->r1)->postJson('/api/v1/forms/F1/submit', FormTestKit::validInput(['code' => 'A-202', 'file_id' => 7]));
        $hidden->assertOk();
        $this->assertNull(DB::table('tenant_'.$this->tenant->id.'.demo_item')->where('code', 'A-202')->value('reason'));

        $missingReason = $this->asUser($this->r1)->postJson('/api/v1/forms/F1/submit', FormTestKit::validInput(['code' => 'A-203', 'status' => 'paused', 'file_id' => 7]));
        $missingReason->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->assertArrayHasKey('reason', $this->errors($missingReason));

        $withReason = $this->asUser($this->r1)->postJson('/api/v1/forms/F1/submit', FormTestKit::validInput([
            'code' => 'A-204', 'status' => 'paused', 'reason' => '原因', 'file_id' => 7,
        ]));
        $withReason->assertOk();
        $this->assertSame('原因', DB::table('tenant_'.$this->tenant->id.'.demo_item')->where('code', 'A-204')->value('reason'));
    }

    public function test_draft_mode_validates_client_side_without_persisting(): void
    {
        $secret = $this->asUser($this->r2)->postJson('/api/v1/forms/F1/submit', [
            'action' => 'save_draft',
            'data' => FormTestKit::validInput(['file_id' => 7, 'secret' => 'leak']),
        ]);
        $secret->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->assertArrayHasKey('secret', $this->errors($secret));

        $draft = $this->asUser($this->r2)->postJson('/api/v1/forms/F1/submit', [
            'action' => 'save_draft',
            'data' => FormTestKit::validInput(['file_id' => 7]),
        ]);
        $draft->assertOk()
            ->assertJsonPath('data.form_code', 'F1')->assertJsonPath('data.action', 'save_draft')
            ->assertJsonPath('data.draft_mode', 'client')->assertJsonPath('data.saved', false)
            ->assertJsonPath('data.record', null)->assertJsonPath('data.allowed_actions', [])
            ->assertJsonPath('data.next_actions', [])->assertJsonPath('data.idempotency_key', null);
        $this->assertSame('测试', $this->data($draft)['data']['title']);
        $this->assertSame(0, DB::table('tenant_'.$this->tenant->id.'.demo_item')->count());
        $this->assertSame(0, OperationLog::query()->where('tenant_id', $this->tenant->id)->where('action', 'record.create')->count());

        $invalid = $this->asUser($this->r2)->postJson('/api/v1/forms/F1/submit', [
            'action' => 'save_draft',
            'data' => FormTestKit::validInput(['code' => 'C-1', 'file_id' => 7]),
        ]);
        $invalid->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->assertArrayHasKey('code', $this->errors($invalid));
    }

    public function test_operator_role_cannot_persist_and_cannot_approve(): void
    {
        $submit = $this->asUser($this->r2)->postJson('/api/v1/forms/F1/submit', FormTestKit::validInput(['code' => 'A-301', 'file_id' => 7]));
        $submit->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $log = $this->lastLog('access', 'denied');
        $this->assertSame(['demo_item', 'operator_entry_restricted', (int) $this->r2->id], [$log->object_type, $log->reason, (int) $log->actor_id]);

        $id = $this->seedRow(['code' => 'OP-1', 'title' => '种子']);
        $this->asUser($this->r2)->postJson('/api/v1/forms/F1/submit', ['id' => $id, 'version' => 1, 'data' => ['title' => '改']])
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->assertSame('operator_entry_restricted', $this->lastLog('access', 'denied')->reason);

        $second = $this->seedRow(['code' => 'OP-2']);
        $approve = $this->asUser($this->r2)->postJson('/api/v1/forms/F1/submit', ['id' => $second, 'action' => 'approve']);
        $approve->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $approveLog = $this->lastLog('access', 'denied');
        $this->assertSame(['F1', 'permission_missing', null, 'form:F1:approve', 'F1'], [
            $approveLog->object_type, $approveLog->reason, $approveLog->object_id, $approveLog->after_json['permission'] ?? null, $approveLog->after_json['resource'] ?? null,
        ]);
    }

    public function test_update_through_form_honors_optimistic_locking(): void
    {
        $id = $this->seedRow(['code' => 'UP-9', 'title' => '旧标题']);
        $updated = $this->asUser($this->r1)->postJson('/api/v1/forms/F1/submit', [
            'id' => $id, 'version' => 1, 'data' => ['title' => '新标题'],
        ]);
        $updated->assertOk()->assertJsonPath('data.record.title', '新标题')->assertJsonPath('data.record.version', 2)
            ->assertJsonPath('data.record.code', 'UP-9')->assertJsonPath('data.allowed_actions', [])
            ->assertJsonPath('data.next_actions', []);

        $stale = $this->asUser($this->r1)->postJson('/api/v1/forms/F1/submit', [
            'id' => $id, 'version' => 1, 'data' => ['title' => '冲突'],
        ]);
        $stale->assertStatus(409)->assertJsonPath('code', 'CONFLICT');
        $errors = $this->errors($stale);
        $this->assertSame(['2'], $errors['current_version']);
        $this->assertSame(['2'], $errors['version']);
        $this->assertArrayNotHasKey('diff', $errors);

        $missing = $this->asUser($this->r1)->postJson('/api/v1/forms/F1/submit', [
            'id' => 999999, 'version' => 1, 'data' => ['title' => '无'],
        ]);
        $missing->assertStatus(404)->assertJsonPath('code', 'NOT_FOUND');
    }

    public function test_custom_action_and_state_machine_through_form(): void
    {
        $noId = $this->asUser($this->r1)->postJson('/api/v1/forms/F1/submit', ['action' => 'approve']);
        $noId->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->assertArrayHasKey('id', $this->errors($noId));

        $demoId = $this->seedRow(['code' => 'AP-1']);
        $this->asUser($this->r1)->postJson('/api/v1/forms/F1/submit', ['id' => $demoId, 'action' => 'approve'])
            ->assertStatus(409)->assertJsonPath('code', 'ACTION_UNSUPPORTED');

        $moldId = RecordTestKit::seedMold($this->tenant, ['status' => 'designing', 'is_frozen' => false]);
        $started = $this->asUser($this->r1)->postJson('/api/v1/forms/F2/submit', [
            'id' => $moldId, 'action' => 'start_progress', 'version' => 1,
        ]);
        $started->assertOk()->assertJsonPath('data.form_code', 'F2')->assertJsonPath('data.action', 'start_progress')
            ->assertJsonPath('data.record.status', 'in_progress')->assertJsonPath('data.record.version', 2);
        $payload = $this->data($started);
        $this->assertContains('pause', $payload['allowed_actions']);
        $this->assertNotContains('start_progress', $payload['allowed_actions']);
        $this->assertNotContains('start_progress', $payload['next_actions']);
        $log = $this->lastLog('transition');
        $this->assertSame(['mold_project', (string) $moldId, (int) $this->r1->id, 'designing', 'in_progress'], [
            $log->object_type, $log->object_id, (int) $log->actor_id, $log->before_json['status'] ?? null, $log->after_json['status'] ?? null,
        ]);

        $completed = RecordTestKit::seedMold($this->tenant, ['status' => 'completed']);
        $mismatch = $this->asUser($this->r1)->postJson('/api/v1/forms/F2/submit', [
            'id' => $completed, 'action' => 'start_progress', 'version' => 1,
        ]);
        $mismatch->assertStatus(409)->assertJsonPath('code', 'INVALID_TRANSITION');
        $errors = $this->errors($mismatch);
        $this->assertSame(['from_state_mismatch', 'completed', ['1'], ['1']], [
            $errors['reason'], $errors['current_status'], $errors['current_version'], $errors['version'],
        ]);
        $this->assertIsArray($errors['allowed_actions']);

        $fresh = RecordTestKit::seedMold($this->tenant, ['status' => 'designing', 'is_frozen' => false]);
        $stale = $this->asUser($this->r1)->postJson('/api/v1/forms/F2/submit', [
            'id' => $fresh, 'action' => 'start_progress', 'version' => 5,
        ]);
        $stale->assertStatus(409)->assertJsonPath('code', 'INVALID_TRANSITION');
        $staleErrors = $this->errors($stale);
        $this->assertSame(['version_conflict', 'designing', ['1'], ['1']], [
            $staleErrors['reason'], $staleErrors['current_status'], $staleErrors['current_version'], $staleErrors['version'],
        ]);

        $this->asUser($this->r1)->postJson('/api/v1/forms/F2/submit', [
            'id' => $fresh, 'action' => 'explode', 'version' => 1,
        ])->assertStatus(404)->assertJsonPath('code', 'ACTION_NOT_FOUND');
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function seedRow(array $overrides = []): int
    {
        return RecordTestKit::seedDemo($this->tenant, array_merge([
            'price' => '10.00',
            'start_date' => '2026-01-10',
            'end_date' => '2026-01-20',
            'plan_start' => '2026-02-01',
            'plan_finish' => '2026-02-10',
            'count' => 50,
        ], $overrides));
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
            'actions' => [['code' => 'submit', 'label' => '提交'], ['code' => 'start_progress', 'label' => '开始']],
        ];
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function installForm(string $code, array $body, string $checksum): void
    {
        PackInstalledDefinition::create([
            'tenant_id' => $this->tenant->id,
            'pack_id' => 'DEMO',
            'pack_version' => '1.0.0',
            'def_type' => 'form',
            'code' => $code,
            'body_json' => $body,
            'checksum' => $checksum,
        ]);
    }

    /**
     * @param  array<string, mixed>  $permissions
     */
    private function roleUser(string $archetype, string $roleCode, array $permissions): SysUser
    {
        [$user] = RecordTestKit::createUserWithRole($this->tenant, $archetype, [
            'role_code' => $roleCode,
            'permissions' => $permissions,
            'data_scope' => ['type' => 'all'],
        ]);

        return $user;
    }

    private function asUser(SysUser $user): self
    {
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('form-submit-api-test')->plainTextToken);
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
