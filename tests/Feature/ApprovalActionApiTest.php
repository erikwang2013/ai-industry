<?php

namespace Tests\Feature;

use App\Domain\Approval\ApprovalService;
use App\Domain\Approval\ApprovalSubjectStore;
use App\Domain\Approval\RecordApprovalSubjectStore;
use App\Domain\Pack\SqlNaming;
use App\Models\ApprovalRecord;
use App\Models\OperationLog;
use App\Models\SysTenant;
use App\Models\SysUser;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ApprovalFixtures;
use Tests\Support\RecordTestKit;
use Tests\TestCase;

require_once __DIR__.'/../Support/ApprovalSubjectStoreFake.php';
require_once __DIR__.'/../Support/ApprovalFixtures.php';
require_once __DIR__.'/../Support/RecordTestKit.php';

class ApprovalActionApiTest extends TestCase
{
    use ApprovalFixtures;
    use RefreshDatabase;

    /** @var list<int> */
    private array $tenantIds = [];

    private SysTenant $tenant;

    private SysUser $approver;

    private SysUser $approver2;

    private SysUser $submitter;

    private SysUser $selfApprover;

    private SysUser $outsider;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-26 10:00:00');
        CarbonImmutable::setTestNow('2026-12-26 10:00:00');
        $this->setUpApproval();
        $this->tenant = $this->makeApprovalTenant();
        $perms = ['archetype_defaults' => false, 'actions' => ['approval.read', 'approval.approve']];
        [$this->approver] = $this->makeRoleUser($this->tenant, 'R_APPROVER', ['permissions' => $perms]);
        [$this->approver2] = $this->makeRoleUser($this->tenant, 'R_APPROVER2', ['permissions' => $perms]);
        [$this->selfApprover] = $this->makeRoleUser($this->tenant, 'R_SELF', ['permissions' => $perms]);
        [$this->submitter] = $this->makeRoleUser($this->tenant, 'R_SUBMITTER', [
            'permissions' => ['archetype_defaults' => false, 'actions' => ['approval.read']],
        ]);
        $otherTenant = $this->makeApprovalTenant();
        [$this->outsider] = $this->makeRoleUser($otherTenant, 'R_OUT', [
            'permissions' => ['archetype_defaults' => false, 'actions' => ['approval.read', 'approval.approve']],
        ]);
        $this->setRoute($this->tenant->id, 'change_order', [
            'routes' => [['default' => true, 'approvers' => ['role:R_APPROVER'], 'fallback' => 'user:'.$this->approver->id]],
            'allow_transfer' => true,
            'allow_withdraw' => true,
        ]);
        $this->setRoute($this->tenant->id, 'no_flags', [
            'routes' => [['default' => true, 'approvers' => ['user:'.$this->approver->id]]],
            'allow_transfer' => false,
            'allow_withdraw' => false,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        RecordTestKit::dropTenantSchemas($this->tenantIds);
        parent::tearDown();
    }

    public function test_approve_reject_idempotency_conflicts_and_outbox_processed(): void
    {
        $this->seedPending($this->tenant, 'change_order', 1, $this->submitter, $this->approver);

        $first = $this->data($this->asUser($this->approver)->postJson('/api/v1/approvals/change_order/1/approve', [
            'comment' => '同意', 'request_id' => 'req-approve-1',
        ])->assertOk());
        $this->assertFalse($first['idempotent']);
        $this->assertSame(['approved', (int) $this->approver->id], [
            $first['subject']['approval_status'], $first['subject']['approver_id'],
        ]);
        $record = $first['record'];
        $this->assertIsArray($record);
        $this->assertSame([
            'approve', (int) $this->approver->id, null, '同意', 'req-approve-1', (int) $this->tenant->id, 'change_order', 1,
        ], [
            $record['action'], $record['approver_id'], $record['original_approver_id'], $record['comment'],
            $record['request_id'], $record['tenant_id'], $record['business_type'], $record['business_id'],
        ]);
        $recordId = (int) $record['id'];
        $this->assertSame(1, ApprovalRecord::query()->count());
        $log = $this->lastLog('approval.approve');
        $this->assertSame([
            'change_order', '1', 'human', (int) $this->approver->id, 'req-approve-1', $recordId,
            'pending', 'approved',
        ], [
            $log->object_type, $log->object_id, $log->actor_type, (int) $log->actor_id, $log->request_id,
            (int) $log->related_approval_id, $log->before_json['approval_status'] ?? null, $log->after_json['approval_status'] ?? null,
        ]);
        $this->assertNotNull($log->after_json['decided_at'] ?? null);

        $replay = $this->data($this->asUser($this->approver)->postJson('/api/v1/approvals/change_order/1/approve', [
            'request_id' => 'req-approve-1',
        ])->assertOk());
        $this->assertTrue($replay['idempotent']);
        $replayRecord = $replay['record'];
        $this->assertIsArray($replayRecord);
        $this->assertSame($recordId, $replayRecord['id']);
        $this->assertSame(['approved', (int) $this->approver->id], [
            $replay['subject']['approval_status'], $replay['subject']['approver_id'],
        ]);
        $this->assertSame(1, ApprovalRecord::query()->count());
        $this->assertSame(1, OperationLog::query()->where('action', 'approval.approve')->count());

        $this->asUser($this->approver)->postJson('/api/v1/approvals/change_order/1/reject', [
            'comment' => '重复', 'request_id' => 'req-approve-1',
        ])->assertStatus(409)->assertJsonPath('code', 'APPROVAL_CONFLICT')->assertJsonPath('errors.request_id', 'reused');

        $terminal = $this->data($this->asUser($this->approver)->postJson('/api/v1/approvals/change_order/1/approve', [])->assertOk());
        $this->assertSame([true, null, 'approved'], [$terminal['idempotent'], $terminal['record'], $terminal['subject']['approval_status']]);
        $this->asUser($this->approver)->postJson('/api/v1/approvals/change_order/1/reject', ['comment' => '反悔'])
            ->assertStatus(409)->assertJsonPath('code', 'APPROVAL_NOT_PENDING')->assertJsonPath('errors.current_status', 'approved');

        $this->seedPending($this->tenant, 'change_order', 2, $this->submitter, $this->approver);
        $this->asUser($this->approver2)->postJson('/api/v1/approvals/change_order/2/approve', [])
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asUser($this->approver)->postJson('/api/v1/approvals/change_order/2/reject', [])
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')->assertJsonStructure(['errors' => ['comment']]);
        $rejected = $this->data($this->asUser($this->approver)->postJson('/api/v1/approvals/change_order/2/reject', [
            'comment' => '资料不全', 'request_id' => 'req-reject-2',
        ])->assertOk());
        $this->assertSame(['rejected', 'reject'], [$rejected['subject']['approval_status'], $rejected['record']['action']]);
        $this->assertSame(1, OperationLog::query()->where('action', 'approval.reject')->count());
        $rejectTerminal = $this->data($this->asUser($this->approver)->postJson('/api/v1/approvals/change_order/2/reject', ['comment' => '重复驳回'])->assertOk());
        $this->assertSame([true, null, 'rejected'], [$rejectTerminal['idempotent'], $rejectTerminal['record'], $rejectTerminal['subject']['approval_status']]);
        $this->asUser($this->approver)->postJson('/api/v1/approvals/change_order/2/approve', [])
            ->assertStatus(409)->assertJsonPath('code', 'APPROVAL_NOT_PENDING')->assertJsonPath('errors.current_status', 'rejected');

        $this->asUser($this->approver)->postJson('/api/v1/approvals/change_order/2/approve', [1])
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')->assertJsonStructure(['errors' => ['body']]);
        $this->asUser($this->approver)->postJson('/api/v1/approvals/change_order/1/approve', ['request_id' => 'bad id'])
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')->assertJsonPath('errors.request_id', 'invalid');
        $this->asUser($this->approver)->postJson('/api/v1/approvals/Bad-Type/1/approve', [])
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')->assertJsonPath('errors.business_type', 'invalid');
        $this->asUser($this->approver)->postJson('/api/v1/approvals/change_order/0/approve', [])
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')->assertJsonPath('errors.business_id', 'invalid');
        $this->asUser($this->approver)->postJson('/api/v1/approvals/change_order/999/approve', [])
            ->assertStatus(404)->assertJsonPath('code', 'APPROVAL_NOT_FOUND');

        $outbox = $this->data($this->asUser($this->approver)->getJson('/api/v1/approvals/outbox')->assertOk());
        $this->assertSame(0, $outbox['total']);
        $processed = $outbox['processed'];
        $this->assertIsArray($processed);
        $this->assertCount(2, $processed);
        $actions = [];
        foreach ($processed as $item) {
            $this->assertIsArray($item);
            $this->assertSame((int) $this->approver->id, $item['approver_id']);
            $actions[$item['action']] = $item['business_id'];
        }
        ksort($actions);
        $this->assertSame(['approve' => 1, 'reject' => 2], $actions);
        $filtered = $this->data($this->asUser($this->approver)->getJson('/api/v1/approvals/outbox?business_type=change_order&status=approved')->assertOk());
        $this->assertIsArray($filtered['processed']);
        $this->assertCount(2, $filtered['processed']);
        $this->asUser($this->outsider)->postJson('/api/v1/approvals/change_order/1/approve', [])
            ->assertStatus(404)->assertJsonPath('code', 'APPROVAL_NOT_FOUND');
    }

    public function test_self_approval_is_forbidden_even_when_assigned_approver(): void
    {
        $this->seedPending($this->tenant, 'change_order', 30, $this->selfApprover, $this->selfApprover);
        $this->asUser($this->selfApprover)->postJson('/api/v1/approvals/change_order/30/approve', [
            'request_id' => 'req-self-1',
        ])->assertStatus(422)->assertJsonPath('code', 'SELF_APPROVAL_FORBIDDEN')->assertJsonPath('errors.reason', 'self_approval');
        $this->asUser($this->selfApprover)->postJson('/api/v1/approvals/change_order/30/reject', [
            'comment' => 'no',
        ])->assertStatus(422)->assertJsonPath('code', 'SELF_APPROVAL_FORBIDDEN');
        $this->assertSame(0, ApprovalRecord::query()->count());
        $detail = $this->data($this->asUser($this->selfApprover)->getJson('/api/v1/approvals/change_order/30')->assertOk());
        $this->assertSame('pending', $detail['subject']['approval_status']);
    }

    public function test_transfer_flow_validations_replay_and_audit(): void
    {
        $this->seedPending($this->tenant, 'change_order', 10, $this->submitter, $this->approver);
        $inactive = $this->makeApprovalUser($this->tenant, ['status' => 'disabled']);

        $this->asUser($this->approver)->postJson('/api/v1/approvals/change_order/10/transfer', [])
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')->assertJsonStructure(['errors' => ['transfer_to_user_id']]);
        $cases = [
            [(int) $this->approver->id, 'self'],
            [(int) $this->submitter->id, 'submitter'],
            [(int) $inactive->id, 'inactive'],
            [(int) $this->outsider->id, 'not_found'],
            [987654321, 'not_found'],
        ];
        foreach ($cases as [$targetId, $reason]) {
            $this->asUser($this->approver)->postJson('/api/v1/approvals/change_order/10/transfer', [
                'transfer_to_user_id' => $targetId,
            ])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')
                ->assertJsonPath('errors.transfer_to_user_id', $reason);
        }
        $this->asUser($this->approver2)->postJson('/api/v1/approvals/change_order/10/transfer', [
            'transfer_to_user_id' => (int) $this->approver->id,
        ])->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asUser($this->submitter)->postJson('/api/v1/approvals/change_order/10/transfer', [
            'transfer_to_user_id' => (int) $this->approver2->id,
        ])->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $denied = $this->lastLog('access', 'denied');
        $this->assertSame(['permission_missing', 'approval.approve'], [
            $denied->reason, $denied->after_json['permission'] ?? null,
        ]);

        $this->seedPending($this->tenant, 'no_flags', 11, $this->submitter, $this->approver);
        $this->asUser($this->approver)->postJson('/api/v1/approvals/no_flags/11/transfer', [
            'transfer_to_user_id' => (int) $this->approver2->id,
        ])->assertStatus(403)->assertJsonPath('code', 'TRANSFER_NOT_ALLOWED');

        $moved = $this->data($this->asUser($this->approver)->postJson('/api/v1/approvals/change_order/10/transfer', [
            'transfer_to_user_id' => (int) $this->approver2->id,
            'comment' => '请处理',
            'request_id' => 'req-transfer-1',
        ])->assertOk());
        $this->assertFalse($moved['idempotent']);
        $this->assertSame([(int) $this->approver2->id, 'pending'], [
            $moved['subject']['approver_id'], $moved['subject']['approval_status'],
        ]);
        $record = $moved['record'];
        $this->assertIsArray($record);
        $this->assertSame([
            'transfer', (int) $this->approver->id, (int) $this->approver->id, '请处理', 'req-transfer-1',
            ['from_approver_id' => (int) $this->approver->id, 'to_approver_id' => (int) $this->approver2->id],
        ], [
            $record['action'], $record['approver_id'], $record['original_approver_id'], $record['comment'],
            $record['request_id'], $record['related_ids'],
        ]);
        $transferId = (int) $record['id'];
        $log = $this->lastLog('approval.transfer');
        $this->assertSame([
            'change_order', '10', (int) $this->approver->id, 'req-transfer-1', $transferId,
            (int) $this->approver->id, (int) $this->approver2->id,
        ], [
            $log->object_type, $log->object_id, (int) $log->actor_id, $log->request_id, (int) $log->related_approval_id,
            $log->before_json['approver_id'] ?? null, $log->after_json['approver_id'] ?? null,
        ]);
        $this->assertSame(1, ApprovalRecord::query()->count());

        $replay = $this->data($this->asUser($this->approver)->postJson('/api/v1/approvals/change_order/10/transfer', [
            'transfer_to_user_id' => (int) $this->approver2->id,
            'request_id' => 'req-transfer-1',
        ])->assertOk());
        $this->assertTrue($replay['idempotent']);
        $this->assertIsArray($replay['record']);
        $this->assertSame([$transferId, 1], [$replay['record']['id'], ApprovalRecord::query()->count()]);
        $this->assertSame(1, OperationLog::query()->where('action', 'approval.transfer')->count());

        $this->asUser($this->approver)->postJson('/api/v1/approvals/change_order/10/approve', [])
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $approved = $this->data($this->asUser($this->approver2)->postJson('/api/v1/approvals/change_order/10/approve', [
            'comment' => '转交后同意',
        ])->assertOk());
        $this->assertSame('approved', $approved['subject']['approval_status']);
        $this->assertSame((int) $this->approver2->id, $approved['record']['approver_id']);
        $this->assertSame((int) $this->approver2->id, (int) $this->lastLog('approval.approve')->actor_id);

        $this->seedPending($this->tenant, 'change_order', 12, $this->submitter, $this->approver);
        $this->asUser($this->approver)->postJson('/api/v1/approvals/change_order/12/approve', [])->assertOk();
        $this->asUser($this->approver)->postJson('/api/v1/approvals/change_order/12/transfer', [
            'transfer_to_user_id' => (int) $this->approver2->id,
        ])->assertStatus(409)->assertJsonPath('code', 'APPROVAL_NOT_PENDING')->assertJsonPath('errors.current_status', 'approved');
    }

    public function test_withdraw_flow_idempotency_header_audit_and_route_flag(): void
    {
        $this->seedPending($this->tenant, 'change_order', 20, $this->submitter, $this->approver);
        $this->seedPending($this->tenant, 'change_order', 21, $this->submitter, $this->approver);

        $this->asUser($this->approver)->postJson('/api/v1/approvals/change_order/20/withdraw', [])
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asUser($this->approver)->postJson('/api/v1/approvals/change_order/999/withdraw', [])
            ->assertStatus(404)->assertJsonPath('code', 'APPROVAL_NOT_FOUND');

        $withdrawn = $this->data($this->asUser($this->submitter)
            ->withHeader('Idempotency-Key', 'hdr-withdraw-1')
            ->postJson('/api/v1/approvals/change_order/20/withdraw', ['comment' => '不需要了'])->assertOk());
        $this->assertFalse($withdrawn['idempotent']);
        $this->assertSame(['withdrawn', (int) $this->approver->id], [
            $withdrawn['subject']['approval_status'], $withdrawn['subject']['approver_id'],
        ]);
        $record = $withdrawn['record'];
        $this->assertIsArray($record);
        $this->assertSame([
            'withdraw', (int) $this->submitter->id, null, '不需要了', 'hdr-withdraw-1',
            ['current_approver_id' => (int) $this->approver->id],
        ], [
            $record['action'], $record['approver_id'], $record['original_approver_id'], $record['comment'],
            $record['request_id'], $record['related_ids'],
        ]);
        $recordId = (int) $record['id'];
        $log = $this->lastLog('approval.withdraw');
        $this->assertSame([
            'change_order', '20', 'human', (int) $this->submitter->id, 'hdr-withdraw-1', $recordId,
            'pending', 'withdrawn',
        ], [
            $log->object_type, $log->object_id, $log->actor_type, (int) $log->actor_id, $log->request_id,
            (int) $log->related_approval_id, $log->before_json['approval_status'] ?? null, $log->after_json['approval_status'] ?? null,
        ]);
        $this->assertNotNull($log->after_json['decided_at'] ?? null);

        $replay = $this->data($this->asUser($this->submitter)
            ->withHeader('Idempotency-Key', 'hdr-withdraw-1')
            ->postJson('/api/v1/approvals/change_order/20/withdraw', [])->assertOk());
        $this->assertTrue($replay['idempotent']);
        $this->assertIsArray($replay['record']);
        $this->assertSame($recordId, $replay['record']['id']);
        $this->assertSame(1, ApprovalRecord::query()->count());
        $this->assertSame(1, OperationLog::query()->where('action', 'approval.withdraw')->count());

        $terminal = $this->data($this->asUser($this->submitter)->postJson('/api/v1/approvals/change_order/20/withdraw', [])->assertOk());
        $this->assertSame([true, null, 'withdrawn'], [$terminal['idempotent'], $terminal['record'], $terminal['subject']['approval_status']]);
        $this->asUser($this->approver)->postJson('/api/v1/approvals/change_order/20/approve', [])
            ->assertStatus(409)->assertJsonPath('code', 'APPROVAL_NOT_PENDING')->assertJsonPath('errors.current_status', 'withdrawn');

        $this->setRoute($this->tenant->id, 'no_withdraw', [
            'routes' => [['default' => true, 'approvers' => ['user:'.$this->approver->id]]],
            'allow_withdraw' => false,
        ]);
        $this->seedPending($this->tenant, 'no_withdraw', 22, $this->submitter, $this->approver);
        $this->asUser($this->submitter)->postJson('/api/v1/approvals/no_withdraw/22/withdraw', [])
            ->assertStatus(403)->assertJsonPath('code', 'WITHDRAW_NOT_ALLOWED');

        $this->asUser($this->approver)->postJson('/api/v1/approvals/change_order/21/approve', [])->assertOk();
        $this->asUser($this->submitter)->postJson('/api/v1/approvals/change_order/21/withdraw', [])
            ->assertStatus(409)->assertJsonPath('code', 'APPROVAL_NOT_PENDING')->assertJsonPath('errors.current_status', 'approved');
    }

    public function test_record_approval_subject_store_end_to_end(): void
    {
        $realTenant = $this->makeApprovalTenant();
        $this->tenantIds[] = (int) $realTenant->id;
        $perms = ['archetype_defaults' => false, 'actions' => ['approval.read', 'approval.approve']];
        [$realApprover] = $this->makeRoleUser($realTenant, 'R_REAL_APPROVER', ['permissions' => $perms]);
        [$realSubmitter] = $this->makeRoleUser($realTenant, 'R_REAL_SUBMITTER', [
            'permissions' => ['archetype_defaults' => false, 'actions' => ['approval.read']],
        ]);
        RecordTestKit::installPack($realTenant);
        $moldTable = SqlNaming::quote('tenant_'.$realTenant->id).'.'.SqlNaming::quote(SqlNaming::physicalTable('mold_project'));
        DB::statement("alter table {$moldTable} add column approval_status varchar(32) not null default 'draft', add column approver_id bigint, add column submitted_at timestamptz, add column decided_at timestamptz");
        $moldId = RecordTestKit::seedMold($realTenant, ['created_by' => (int) $realSubmitter->id]);
        $withdrawId = RecordTestKit::seedMold($realTenant, ['created_by' => (int) $realSubmitter->id]);
        $demoId = RecordTestKit::seedDemo($realTenant, ['created_by' => (int) $realSubmitter->id]);
        $this->setRoute($realTenant->id, 'mold_project', [
            'routes' => [['default' => true, 'approvers' => ['user:'.$realApprover->id]]],
            'allow_transfer' => true,
            'allow_withdraw' => true,
        ]);

        $this->app->forgetInstance(ApprovalSubjectStore::class);
        $this->app->forgetInstance(ApprovalService::class);
        $store = $this->app->make(ApprovalSubjectStore::class);
        $this->assertInstanceOf(RecordApprovalSubjectStore::class, $store);
        $service = $this->app->make(ApprovalService::class);

        $submitted = $service->submit($realSubmitter, 'mold_project', $moldId);
        $this->assertSame(['pending', (int) $realApprover->id, 2], [
            $submitted['subject']['approval_status'], $submitted['subject']['approver_id'], $submitted['subject']['version'],
        ]);
        $row = (array) DB::table('tenant_'.$realTenant->id.'.mold_project')->where('id', $moldId)->first();
        $this->assertSame(['pending', (int) $realApprover->id, 2], [
            $row['approval_status'], (int) $row['approver_id'], (int) $row['version'],
        ]);
        $this->assertNotNull($row['submitted_at']);
        $this->assertNull($row['decided_at']);
        $submitLog = $this->lastLog('approval.submit', 'success', (int) $realTenant->id);
        $this->assertSame(['mold_project', (string) $moldId, (int) $realSubmitter->id], [
            $submitLog->object_type, $submitLog->object_id, (int) $submitLog->actor_id,
        ]);

        $inbox = $this->data($this->asUser($realApprover)->getJson('/api/v1/approvals/inbox')->assertOk());
        $this->assertSame(1, $inbox['total']);
        $this->assertIsArray($inbox['items'][0]);
        $this->assertSame(['mold_project', $moldId, null], [
            $inbox['items'][0]['business_type'], $inbox['items'][0]['business_id'], $inbox['items'][0]['timeout_state'],
        ]);

        $detail = $this->data($this->asUser($realApprover)->getJson('/api/v1/approvals/mold_project/'.$moldId)->assertOk());
        $this->assertSame('pending', $detail['subject']['approval_status']);
        $summary = $detail['business_summary'];
        $this->assertIsArray($summary);
        $this->assertSame($moldId, $summary['id']);
        $this->assertSame('原始模具', $summary['name']);
        $this->assertSame(['approve', 'reject', 'transfer'], $detail['available_actions']);

        $approved = $this->data($this->asUser($realApprover)->postJson('/api/v1/approvals/mold_project/'.$moldId.'/approve', [
            'comment' => '通过', 'request_id' => 'real-approve-1',
        ])->assertOk());
        $this->assertSame('approved', $approved['subject']['approval_status']);
        $this->assertIsArray($approved['record']);
        $this->assertSame(['approve', (int) $realApprover->id], [
            $approved['record']['action'], $approved['record']['approver_id'],
        ]);
        $row = (array) DB::table('tenant_'.$realTenant->id.'.mold_project')->where('id', $moldId)->first();
        $this->assertSame(['approved', 3], [$row['approval_status'], (int) $row['version']]);
        $this->assertNotNull($row['decided_at']);
        $this->assertSame(1, ApprovalRecord::query()->where('tenant_id', $realTenant->id)->count());
        $this->assertSame(1, OperationLog::query()->where('tenant_id', $realTenant->id)->where('action', 'approval.approve')->count());

        $submitterView = $this->data($this->asUser($realSubmitter)->getJson('/api/v1/approvals/mold_project/'.$moldId)->assertOk());
        $this->assertSame([], $submitterView['available_actions']);
        $history = $submitterView['history'];
        $this->assertIsArray($history);
        $this->assertCount(1, $history);
        $this->assertIsArray($history[0]);
        $this->assertSame(['approve', '通过'], [$history[0]['action'], $history[0]['comment']]);

        $service->submit($realSubmitter, 'mold_project', $withdrawId);
        $withdrawn = $this->data($this->asUser($realSubmitter)->postJson('/api/v1/approvals/mold_project/'.$withdrawId.'/withdraw', [
            'comment' => '撤回',
        ])->assertOk());
        $this->assertSame('withdrawn', $withdrawn['subject']['approval_status']);
        $row = (array) DB::table('tenant_'.$realTenant->id.'.mold_project')->where('id', $withdrawId)->first();
        $this->assertSame(['withdrawn', 3], [$row['approval_status'], (int) $row['version']]);
        $this->assertNotNull($row['decided_at']);
        $this->assertSame(1, OperationLog::query()->where('tenant_id', $realTenant->id)->where('action', 'approval.withdraw')->count());

        $outbox = $this->data($this->asUser($realSubmitter)->getJson('/api/v1/approvals/outbox')->assertOk());
        $this->assertSame(2, $outbox['total']);
        $processed = $outbox['processed'];
        $this->assertIsArray($processed);
        $this->assertCount(1, $processed);
        $this->assertIsArray($processed[0]);
        $this->assertSame(['withdraw', (int) $realSubmitter->id, $withdrawId], [
            $processed[0]['action'], $processed[0]['approver_id'], $processed[0]['business_id'],
        ]);

        $this->asUser($realApprover)->getJson('/api/v1/approvals/demo_item/'.$demoId)
            ->assertStatus(404)->assertJsonPath('code', 'APPROVAL_NOT_FOUND');
        $this->asUser($realApprover)->postJson('/api/v1/approvals/demo_item/'.$demoId.'/approve', [])
            ->assertStatus(404)->assertJsonPath('code', 'APPROVAL_NOT_FOUND');
        $this->assertApprovalError('APPROVAL_NOT_FOUND', 404, fn () => $service->submit($realSubmitter, 'demo_item', $demoId));
    }

    private function asUser(SysUser $user): self
    {
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('approval-action-api-test')->plainTextToken);
    }

    private function lastLog(string $action, string $result = 'success', ?int $tenantId = null): OperationLog
    {
        $log = OperationLog::query()
            ->where('tenant_id', $tenantId ?? $this->tenant->id)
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
}
