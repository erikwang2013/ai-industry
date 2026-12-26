<?php

namespace Tests\Feature;

use App\Domain\DataRequest\DataRequestException;
use App\Domain\DataRequest\DataRequestService;
use App\Models\ApprovalRecord;
use App\Models\Attachment;
use App\Models\DataRequest;
use App\Models\OperationLog;
use App\Models\SysTenant;
use App\Models\SysUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RbacFixtures;
use Tests\TestCase;

class DataRequestServiceTest extends TestCase
{
    use RbacFixtures;
    use RefreshDatabase;

    private DataRequestService $requests;

    private SysTenant $tenant;

    private SysUser $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->requests = $this->app->make(DataRequestService::class);
        $this->tenant = $this->makeTenant();
        [$this->user] = $this->makeUserWithRole($this->tenant, 'system_admin');
    }

    public function test_create_sets_pending_with_initial_step_and_audit(): void
    {
        $approver = $this->makeUser($this->tenant);
        $result = $this->requests->create($this->user, [
            'request_type' => 'subject_access',
            'subject_ref' => '  user-42  ',
            'applicant' => ' Alice ',
            'note' => '初始说明',
            'approver_id' => $approver->id,
        ]);

        $this->assertSame($this->tenant->id, $result['tenant_id']);
        $this->assertSame('subject_access', $result['request_type']);
        $this->assertSame('user-42', $result['subject_ref']);
        $this->assertSame('Alice', $result['applicant']);
        $this->assertSame($approver->id, $result['approver_id']);
        $this->assertSame('pending', $result['status']);
        $this->assertNull($result['completed_at']);
        $this->assertNull($result['deletion_proof_attachment_id']);
        $this->assertCount(1, $result['steps']);
        $step = $result['steps'][0];
        $this->assertSame('create', $step['action']);
        $this->assertSame('human', $step['actor_type']);
        $this->assertSame($this->user->id, $step['actor_id']);
        $this->assertSame('初始说明', $step['note']);
        $this->assertSame('pending', $step['status_to']);
        $this->assertNotNull($step['at']);

        $log = OperationLog::query()->where('action', 'data_request.create')->firstOrFail();
        $this->assertSame('data_request', $log->object_type);
        $this->assertSame((string) $result['id'], $log->object_id);
        $this->assertSame('human', $log->actor_type);
        $this->assertSame($this->user->id, $log->actor_id);
        $this->assertSame($this->tenant->id, $log->tenant_id);
        $this->assertSame('success', $log->result);
        $this->assertSame($result['id'], $log->after_json['id'] ?? null);
        $this->assertSame(1, $log->after_json['steps_count'] ?? null);
    }

    public function test_create_validates_input_and_approver_tenant(): void
    {
        $otherTenant = $this->makeTenant();
        $otherUser = $this->makeUser($otherTenant);

        $error = $this->expectError('VALIDATION_FAILED', 422, fn () => $this->requests->create($this->user, [
            'request_type' => 'bogus',
            'subject_ref' => ' ',
            'applicant' => '',
            'approver_id' => $otherUser->id,
        ]));
        $this->assertArrayHasKey('request_type', $error->errors);
        $this->assertArrayHasKey('subject_ref', $error->errors);
        $this->assertArrayHasKey('applicant', $error->errors);
        $this->assertArrayHasKey('approver_id', $error->errors);
        $this->assertSame(0, DataRequest::query()->count());
    }

    public function test_list_filters_paginates_and_is_tenant_scoped(): void
    {
        $otherTenant = $this->makeTenant();
        $otherUser = $this->makeUser($otherTenant);
        $this->requests->create($otherUser, [
            'request_type' => 'subject_delete',
            'subject_ref' => 'other',
            'applicant' => 'bob',
        ]);

        $first = $this->requests->create($this->user, [
            'request_type' => 'subject_access',
            'subject_ref' => 's1',
            'applicant' => 'alice',
        ]);
        $second = $this->requests->create($this->user, [
            'request_type' => 'tenant_delete',
            'subject_ref' => 's2',
            'applicant' => 'alice',
        ]);
        $this->requests->process($this->user, $first['id'], ['action' => 'start']);

        $all = $this->requests->list($this->user);
        $this->assertSame(2, $all['pagination']['total']);
        $this->assertSame([$second['id'], $first['id']], array_column($all['items'], 'id'));

        $paged = $this->requests->list($this->user, ['page' => '2', 'per_page' => '1']);
        $this->assertSame(2, $paged['pagination']['pages']);
        $this->assertSame(2, $paged['pagination']['page']);
        $this->assertSame(1, count($paged['items']));
        $this->assertSame($first['id'], $paged['items'][0]['id']);
        $this->assertSame(100, $this->requests->list($this->user, ['per_page' => '999'])['pagination']['per_page']);
        $this->assertSame(20, $this->requests->list($this->user, ['per_page' => '0'])['pagination']['per_page']);

        $byStatus = $this->requests->list($this->user, ['status' => 'processing']);
        $this->assertSame([$first['id']], array_column($byStatus['items'], 'id'));
        $byType = $this->requests->list($this->user, ['type' => 'tenant_delete']);
        $this->assertSame([$second['id']], array_column($byType['items'], 'id'));

        $error = $this->expectError('VALIDATION_FAILED', 422, fn () => $this->requests->list($this->user, ['status' => 'bad']));
        $this->assertArrayHasKey('status', $error->errors);
        $this->expectError('VALIDATION_FAILED', 422, fn () => $this->requests->list($this->user, ['request_type' => 'bad']));
    }

    public function test_get_cross_tenant_returns_404_and_audits_denial(): void
    {
        $otherTenant = $this->makeTenant();
        $otherUser = $this->makeUser($otherTenant);
        $created = $this->requests->create($otherUser, [
            'request_type' => 'subject_access',
            'subject_ref' => 's1',
            'applicant' => 'alice',
        ]);

        $this->expectError('DATA_REQUEST_NOT_FOUND', 404, fn () => $this->requests->get($this->user, $created['id']));
        $this->expectError('DATA_REQUEST_NOT_FOUND', 404, fn () => $this->requests->get($this->user, 999999));

        $denied = OperationLog::query()->where('action', 'data_request.read')->where('result', 'denied')->firstOrFail();
        $this->assertSame('tenant_mismatch', $denied->reason);
        $this->assertSame($this->tenant->id, $denied->tenant_id);
        $this->assertSame($this->user->id, $denied->actor_id);
    }

    public function test_process_lifecycle_records_steps_and_audit_then_terminal_blocks_changes(): void
    {
        $created = $this->requests->create($this->user, [
            'request_type' => 'subject_delete',
            'subject_ref' => 'user-9',
            'applicant' => 'alice',
        ]);
        $id = $created['id'];
        $attachment = $this->attachment($this->tenant, $this->user);

        $this->expectError('DATA_REQUEST_INVALID_TRANSITION', 409, fn () => $this->requests->process($this->user, $id, ['action' => 'complete']));

        $started = $this->requests->process($this->user, $id, ['action' => 'start', 'note' => '开始处理']);
        $this->assertSame('processing', $started['status']);
        $this->assertNull($started['completed_at']);
        $this->assertCount(2, $started['steps']);
        $this->assertSame('start', $started['steps'][1]['action']);
        $this->assertSame('pending', $started['steps'][1]['status_from']);
        $this->assertSame('processing', $started['steps'][1]['status_to']);
        $this->assertSame($this->user->id, $started['steps'][1]['actor_id']);
        $this->assertSame('开始处理', $started['steps'][1]['note']);

        $this->expectError('DATA_REQUEST_INVALID_TRANSITION', 409, fn () => $this->requests->process($this->user, $id, ['action' => 'start']));

        $completed = $this->requests->process($this->user, $id, [
            'action' => 'complete',
            'note' => '已删除',
            'result' => 'deleted subject data',
            'deletion_proof_attachment_id' => $attachment->id,
        ]);
        $this->assertSame('completed', $completed['status']);
        $this->assertNotNull($completed['completed_at']);
        $this->assertSame('deleted subject data', $completed['result']);
        $this->assertSame($attachment->id, $completed['deletion_proof_attachment_id']);
        $this->assertCount(3, $completed['steps']);
        $this->assertSame('complete', $completed['steps'][2]['action']);
        $this->assertSame('processing', $completed['steps'][2]['status_from']);
        $this->assertSame('completed', $completed['steps'][2]['status_to']);
        $this->assertSame($attachment->id, $completed['steps'][2]['deletion_proof_attachment_id']);
        $this->assertSame('deleted subject data', $completed['steps'][2]['result']);

        $logs = OperationLog::query()->where('object_type', 'data_request')->where('object_id', (string) $id)->get();
        $this->assertSame(
            ['data_request.create', 'data_request.start', 'data_request.complete'],
            $logs->pluck('action')->all(),
        );

        $before = DataRequest::query()->findOrFail($id)->toArray();
        $this->expectError('DATA_REQUEST_TERMINAL', 409, fn () => $this->requests->process($this->user, $id, ['action' => 'reject']));
        $this->expectError('DATA_REQUEST_TERMINAL', 409, fn () => $this->requests->process($this->user, $id, ['action' => 'complete']));
        $after = DataRequest::query()->findOrFail($id)->toArray();
        $this->assertSame($before['status'], $after['status']);
        $this->assertSame($before['steps'], $after['steps']);
    }

    public function test_reject_works_from_pending_or_processing_and_is_terminal(): void
    {
        $pending = $this->requests->create($this->user, [
            'request_type' => 'subject_correct',
            'subject_ref' => 'a',
            'applicant' => 'alice',
        ]);
        $rejected = $this->requests->process($this->user, $pending['id'], ['action' => 'reject', 'result' => 'not applicable']);
        $this->assertSame('rejected', $rejected['status']);
        $this->assertNotNull($rejected['completed_at']);
        $this->assertSame('not applicable', $rejected['result']);
        $this->expectError('DATA_REQUEST_TERMINAL', 409, fn () => $this->requests->process($this->user, $pending['id'], ['action' => 'start']));

        $processing = $this->requests->create($this->user, [
            'request_type' => 'tenant_delete',
            'subject_ref' => 'b',
            'applicant' => 'alice',
        ]);
        $this->requests->process($this->user, $processing['id'], ['action' => 'start']);
        $rejected2 = $this->requests->process($this->user, $processing['id'], ['action' => 'reject']);
        $this->assertSame('rejected', $rejected2['status']);
        $this->assertSame('processing', $rejected2['steps'][2]['status_from']);
        $this->assertSame('rejected', $rejected2['steps'][2]['status_to']);

        $this->expectError('VALIDATION_FAILED', 422, fn () => $this->requests->process($this->user, $pending['id'], ['action' => 'bogus']));
    }

    public function test_process_validates_proof_attachment_tenant_and_status(): void
    {
        $id = $this->requests->create($this->user, [
            'request_type' => 'subject_delete',
            'subject_ref' => 'u1',
            'applicant' => 'alice',
        ])['id'];

        $error = $this->expectError('ATTACHMENT_INVALID', 422, fn () => $this->requests->process($this->user, $id, [
            'action' => 'reject',
            'deletion_proof_attachment_id' => 999999,
        ]));
        $this->assertArrayHasKey('deletion_proof_attachment_id', $error->errors);

        $deletedStatus = $this->attachment($this->tenant, $this->user, ['status' => 'deleted']);
        $this->expectError('ATTACHMENT_INVALID', 422, fn () => $this->requests->process($this->user, $id, [
            'action' => 'reject',
            'deletion_proof_attachment_id' => $deletedStatus->id,
        ]));

        $softDeleted = $this->attachment($this->tenant, $this->user);
        $softDeleted->delete();
        $this->expectError('ATTACHMENT_INVALID', 422, fn () => $this->requests->process($this->user, $id, [
            'action' => 'reject',
            'deletion_proof_attachment_id' => $softDeleted->id,
        ]));

        $otherTenant = $this->makeTenant();
        $otherUser = $this->makeUser($otherTenant);
        $foreign = $this->attachment($otherTenant, $otherUser);
        $this->expectError('ATTACHMENT_INVALID', 422, fn () => $this->requests->process($this->user, $id, [
            'action' => 'reject',
            'deletion_proof_attachment_id' => $foreign->id,
        ]));
        $denied = OperationLog::query()->where('action', 'data_request.process')->where('result', 'denied')->firstOrFail();
        $this->assertSame('tenant_mismatch', $denied->reason);
        $this->assertSame((string) $foreign->id, $denied->object_id);
        $this->assertSame($this->tenant->id, $denied->tenant_id);

        $this->assertSame('pending', DataRequest::query()->findOrFail($id)->status);
        $this->expectError('DATA_REQUEST_NOT_FOUND', 404, fn () => $this->requests->process($otherUser, $id, ['action' => 'reject']));
    }

    public function test_approval_switch_requires_latest_approved_record_for_approver(): void
    {
        config(['data_request.require_approval' => true]);
        $approver = $this->makeUser($this->tenant);
        $created = $this->requests->create($this->user, [
            'request_type' => 'subject_access',
            'subject_ref' => 'u1',
            'applicant' => 'alice',
            'approver_id' => $approver->id,
        ]);
        $id = $created['id'];

        $this->expectError('DATA_REQUEST_APPROVAL_REQUIRED', 409, fn () => $this->requests->process($this->user, $id, ['action' => 'start']));

        ApprovalRecord::create([
            'tenant_id' => $this->tenant->id,
            'business_type' => 'data_request',
            'business_id' => $id,
            'step_no' => 1,
            'approver_id' => $this->user->id,
            'action' => 'approve',
            'request_id' => 'req-1',
            'acted_at' => now(),
        ]);
        $this->expectError('DATA_REQUEST_APPROVAL_REQUIRED', 409, fn () => $this->requests->process($this->user, $id, ['action' => 'start']));

        ApprovalRecord::create([
            'tenant_id' => $this->tenant->id,
            'business_type' => 'data_request',
            'business_id' => $id,
            'step_no' => 2,
            'approver_id' => $approver->id,
            'action' => 'approve',
            'request_id' => 'req-2',
            'acted_at' => now(),
        ]);
        ApprovalRecord::create([
            'tenant_id' => $this->tenant->id,
            'business_type' => 'data_request',
            'business_id' => $id,
            'step_no' => 3,
            'approver_id' => $approver->id,
            'action' => 'reject',
            'request_id' => 'req-3',
            'acted_at' => now(),
        ]);
        $this->expectError('DATA_REQUEST_APPROVAL_REQUIRED', 409, fn () => $this->requests->process($this->user, $id, ['action' => 'start']));

        ApprovalRecord::create([
            'tenant_id' => $this->tenant->id,
            'business_type' => 'data_request',
            'business_id' => $id,
            'step_no' => 4,
            'approver_id' => $approver->id,
            'action' => 'approve',
            'request_id' => 'req-4',
            'acted_at' => now(),
        ]);
        $started = $this->requests->process($this->user, $id, ['action' => 'start']);
        $this->assertSame('processing', $started['status']);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function attachment(SysTenant $tenant, SysUser $uploader, array $overrides = []): Attachment
    {
        return Attachment::create(array_merge([
            'tenant_id' => $tenant->id,
            'business_type' => 'data_request',
            'business_id' => 1,
            'field_code' => 'proof',
            'filename' => 'proof.pdf',
            'mime' => 'application/pdf',
            'size_bytes' => 32,
            'storage_driver' => 'local',
            'storage_path' => 'attachments/proof.pdf',
            'version' => 1,
            'sha256' => str_repeat('a', 64),
            'sensitivity_level' => 'internal',
            'watermark_flag' => false,
            'uploaded_by' => $uploader->id,
            'status' => 'active',
        ], $overrides));
    }

    private function expectError(string $code, int $status, callable $callback): DataRequestException
    {
        try {
            $callback();
        } catch (DataRequestException $exception) {
            $this->assertSame([$code, $status], [$exception->errorCode, $exception->httpStatus], $exception->getMessage());

            return $exception;
        }

        $this->fail("Expected DataRequestException [{$code}] was not thrown.");
    }
}
