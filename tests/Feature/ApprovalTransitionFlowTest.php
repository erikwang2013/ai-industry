<?php

namespace Tests\Feature;

use App\Domain\Config\ConfigService;
use App\Domain\Pack\SqlNaming;
use App\Models\ApprovalRecord;
use App\Models\Attachment;
use App\Models\PackInstalledDefinition;
use App\Models\SysTenant;
use App\Models\SysUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\RecordTestKit;
use Tests\TestCase;

require_once __DIR__.'/../Support/RecordTestKit.php';

class ApprovalTransitionFlowTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<int> */
    private array $tenantIds = [];

    private SysTenant $tenant;

    private SysUser $requester;

    private SysUser $approver;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = RecordTestKit::createTenant();
        $this->tenantIds[] = (int) $this->tenant->id;
        RecordTestKit::installPack($this->tenant);
        $this->addApprovalColumns();

        $this->requester = RecordTestKit::createEntityAdmin($this->tenant, ['mold_project' => ['*']], 'domain_admin', [
            'permissions' => ['entities' => ['mold_project' => ['*']], 'actions' => ['approval.read', 'form:F9:do_transition']],
        ]);
        $this->approver = RecordTestKit::createEntityAdmin($this->tenant, ['mold_project' => ['*']], 'domain_admin', [
            'permissions' => ['entities' => ['mold_project' => ['*']], 'actions' => ['approval.read', 'approval.approve']],
        ]);
    }

    protected function tearDown(): void
    {
        RecordTestKit::dropTenantSchemas($this->tenantIds);
        parent::tearDown();
    }

    public function test_request_and_approve_applies_bound_transition_and_consumes_evidence(): void
    {
        // No dedicated route: approval.route.default must be used instead.
        $this->setRoute('approval.route.default', [
            'routes' => [['default' => true, 'approvers' => ['user:'.$this->approver->id]]],
        ]);

        $id = RecordTestKit::seedMold($this->tenant, [
            'status' => 'in_progress',
            'created_by' => (int) $this->requester->id,
        ]);

        $denied = $this->asUser($this->requester)->postJson("/api/v1/entities/mold_project/{$id}/actions/submit_approval", ['version' => 1]);
        $denied->assertStatus(409)->assertJsonPath('code', 'INVALID_TRANSITION')->assertJsonPath('errors.reason', 'approval_required');

        $requested = $this->asUser($this->requester)->postJson("/api/v1/approvals/mold_project/{$id}/request", [
            'action' => 'submit_approval',
            'comment' => '请审批',
        ]);
        $requested->assertOk()
            ->assertJsonPath('data.subject.approval_status', 'pending')
            ->assertJsonPath('data.subject.approver_id', (int) $this->approver->id)
            ->assertJsonPath('data.record.action', 'submit');

        $submitRecord = ApprovalRecord::query()
            ->where('tenant_id', $this->tenant->id)
            ->where('business_type', 'mold_project')
            ->where('business_id', $id)
            ->where('action', 'submit')
            ->first();
        $this->assertInstanceOf(ApprovalRecord::class, $submitRecord);
        $this->assertSame('submit_approval', $submitRecord->related_ids['transition'] ?? null);

        $approved = $this->asUser($this->approver)->postJson("/api/v1/approvals/mold_project/{$id}/approve", ['comment' => '同意']);
        $approved->assertOk();
        $this->assertSame('not_required', $approved->json('data.subject.approval_status'));

        $row = (array) DB::table($this->table())->where('id', $id)->first();
        // version: submit (+1), approve decision (+1), transition (+1) = 4
        $this->assertSame(['pending_approval', 4, 'not_required'], [$row['status'], (int) $row['version'], $row['approval_status']]);

        $consume = ApprovalRecord::query()
            ->where('tenant_id', $this->tenant->id)
            ->where('business_type', 'mold_project')
            ->where('business_id', $id)
            ->where('action', 'consume')
            ->first();
        $this->assertInstanceOf(ApprovalRecord::class, $consume);
        $this->assertSame('submit_approval', $consume->related_ids['transition'] ?? null);
        $this->assertSame(
            (string) ApprovalRecord::query()
                ->where('tenant_id', $this->tenant->id)
                ->where('business_type', 'mold_project')
                ->where('business_id', $id)
                ->where('action', 'approve')
                ->value('id'),
            $consume->related_ids['approval_id'] ?? null,
        );

        // Repeating approve after consumption stays idempotent for the approver.
        $this->asUser($this->approver)->postJson("/api/v1/approvals/mold_project/{$id}/approve", [])
            ->assertOk()
            ->assertJsonPath('data.idempotent', true);
    }

    public function test_request_validates_transition_and_current_status(): void
    {
        $this->setRoute('approval.route.mold_project', [
            'routes' => [['default' => true, 'approvers' => ['user:'.$this->approver->id]]],
        ]);

        $designing = RecordTestKit::seedMold($this->tenant, ['status' => 'designing', 'created_by' => (int) $this->requester->id]);
        $inProgress = RecordTestKit::seedMold($this->tenant, ['status' => 'in_progress', 'created_by' => (int) $this->requester->id]);

        // Transition does not require approval.
        $this->asUser($this->requester)->postJson("/api/v1/approvals/mold_project/{$inProgress}/request", ['action' => 'start_progress'])
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')->assertJsonStructure(['errors' => ['action']]);

        // Wrong from-state for the requested transition.
        $this->asUser($this->requester)->postJson("/api/v1/approvals/mold_project/{$designing}/request", ['action' => 'submit_approval'])
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')->assertJsonStructure(['errors' => ['action']]);

        // Unknown transition.
        $this->asUser($this->requester)->postJson("/api/v1/approvals/mold_project/{$inProgress}/request", ['action' => 'nope_nope'])
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');

        // Mismatched target status inside payload.
        $this->asUser($this->requester)->postJson("/api/v1/approvals/mold_project/{$inProgress}/request", [
            'action' => 'submit_approval',
            'payload' => ['status' => 'cancelled'],
        ])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
    }

    public function test_approval_evidence_is_bound_to_transition_single_use_and_requires_approved_state(): void
    {
        $id = RecordTestKit::seedMold($this->tenant, ['status' => 'in_progress', 'created_by' => (int) $this->requester->id]);

        // An approval request bound to a different transition does not authorize submit_approval.
        $boundOther = $this->createApprovalRecord($id, 'cancel');

        $this->asUser($this->requester)->postJson("/api/v1/entities/mold_project/{$id}/actions/submit_approval", [
            'version' => 1,
            'approval_id' => $boundOther->id,
        ])->assertStatus(409)->assertJsonPath('code', 'INVALID_TRANSITION')->assertJsonPath('errors.reason', 'approval_required');

        // An unbound approval (legacy automation-created) authorizes a single transition only.
        $approval = $this->createApprovalRecord($id);
        $this->asUser($this->requester)->postJson("/api/v1/entities/mold_project/{$id}/actions/submit_approval", [
            'version' => 1,
            'approval_id' => $approval->id,
        ])->assertOk()->assertJsonPath('data.record.status', 'pending_approval');

        $row = (array) DB::table($this->table())->where('id', $id)->first();
        $this->assertSame('not_required', $row['approval_status']);

        // Same evidence cannot authorize the next approval-gated transition.
        $this->asUser($this->requester)->postJson("/api/v1/entities/mold_project/{$id}/actions/approve", [
            'version' => 2,
            'approval_id' => $approval->id,
        ])->assertStatus(409)->assertJsonPath('code', 'INVALID_TRANSITION')->assertJsonPath('errors.reason', 'approval_required');
    }

    public function test_form_approve_action_routes_through_state_machine_and_direct_status_updates_are_blocked(): void
    {
        $this->installForm('F9');

        $id = RecordTestKit::seedMold($this->tenant, ['status' => 'designing', 'created_by' => (int) $this->requester->id]);

        // Direct entity update can no longer write the state-machine status field.
        $this->asUser($this->requester)->patchJson("/api/v1/entities/mold_project/{$id}", [
            'version' => 1,
            'status' => 'in_progress',
        ])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')->assertJsonStructure(['errors' => ['status']]);

        // An approve-type form action resolves the transition by target status.
        $submitted = $this->asUser($this->requester)->postJson('/api/v1/forms/F9/submit', [
            'id' => $id,
            'version' => 1,
            'action' => 'do_transition',
            'data' => ['status' => 'in_progress'],
        ]);
        $submitted->assertOk()
            ->assertJsonPath('data.record.status', 'in_progress')
            ->assertJsonPath('data.record.version', 2);
    }

    private function installForm(string $code): void
    {
        PackInstalledDefinition::create([
            'tenant_id' => $this->tenant->id,
            'pack_id' => 'DEMO',
            'pack_version' => '1.0.0',
            'def_type' => 'form',
            'code' => $code,
            'body_json' => [
                'code' => $code,
                'name' => '状态迁移表单',
                'entity' => 'mold_project',
                'mode' => 'update',
                'roles' => [],
                'sections' => [['title' => '基本', 'fields' => ['mold_no', 'status']]],
                'fields' => [],
                'actions' => [
                    ['code' => 'do_transition', 'type' => 'approve', 'permission' => 'form:F9:do_transition'],
                ],
            ],
            'checksum' => str_repeat('f', 64),
        ]);
    }

    private function createApprovalRecord(int $businessId, ?string $boundTransition = null): ApprovalRecord
    {
        $submit = null;

        if ($boundTransition !== null) {
            $submit = ApprovalRecord::create([
                'tenant_id' => $this->tenant->id,
                'business_type' => 'mold_project',
                'business_id' => $businessId,
                'step_no' => 1,
                'approver_id' => (int) $this->approver->id,
                'action' => 'submit',
                'request_id' => Str::uuid()->toString(),
                'related_ids' => ['transition' => $boundTransition, 'payload' => []],
                'acted_at' => now(),
            ]);
        }

        DB::table($this->table())->where('id', $businessId)->update(['approval_status' => 'approved']);

        $record = ApprovalRecord::create([
            'tenant_id' => $this->tenant->id,
            'business_type' => 'mold_project',
            'business_id' => $businessId,
            'step_no' => 1,
            'approver_id' => (int) $this->approver->id,
            'action' => 'approve',
            'request_id' => Str::uuid()->toString(),
            'related_ids' => $submit !== null
                ? ['transition' => $boundTransition, 'submit_record_id' => (int) $submit->id]
                : null,
            'acted_at' => now(),
        ]);

        return $record;
    }

    /**
     * @param  array<string, mixed>  $value
     */
    private function setRoute(string $key, array $value): void
    {
        $this->app->make(ConfigService::class)->set($this->tenant->id, 'tenant', null, $key, $value);
    }

    private function addApprovalColumns(): void
    {
        $table = SqlNaming::quote('tenant_'.$this->tenant->id).'.'.SqlNaming::quote(SqlNaming::physicalTable('mold_project'));
        DB::statement("alter table {$table} add column approval_status varchar(32), add column approver_id bigint, add column submitted_at timestamptz, add column decided_at timestamptz");
    }

    private function table(): string
    {
        return 'tenant_'.$this->tenant->id.'.mold_project';
    }

    private function asUser(SysUser $user): self
    {
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('approval-transition-test')->plainTextToken);
    }

    public function test_detail_hides_sensitive_attachment_metadata_without_permission(): void
    {
        $id = RecordTestKit::seedMold($this->tenant, ['status' => 'in_progress', 'created_by' => (int) $this->requester->id]);
        DB::table($this->table())->where('id', $id)->update([
            'approval_status' => 'pending',
            'approver_id' => $this->approver->id,
        ]);

        Attachment::create([
            'tenant_id' => $this->tenant->id, 'business_type' => 'mold_project', 'business_id' => $id,
            'field_code' => 'file_id', 'filename' => 'spec.pdf', 'mime' => 'application/pdf', 'size_bytes' => 10,
            'storage_driver' => 'local', 'storage_path' => 'attachments/'.$this->tenant->id.'/mold_project/spec.pdf',
            'version' => 1, 'sha256' => str_repeat('a', 64), 'sensitivity_level' => 'internal',
            'watermark_flag' => false, 'uploaded_by' => (int) $this->requester->id, 'status' => 'active',
        ]);
        $secret = Attachment::create([
            'tenant_id' => $this->tenant->id, 'business_type' => 'mold_project', 'business_id' => $id,
            'field_code' => 'file_id', 'filename' => 'secret.pdf', 'mime' => 'application/pdf', 'size_bytes' => 10,
            'storage_driver' => 'local', 'storage_path' => 'attachments/'.$this->tenant->id.'/mold_project/secret.pdf',
            'version' => 2, 'sha256' => str_repeat('b', 64), 'sensitivity_level' => 'confidential',
            'watermark_flag' => false, 'uploaded_by' => (int) $this->requester->id, 'status' => 'active',
        ]);

        $response = $this->asUser($this->requester)->getJson("/api/v1/approvals/mold_project/{$id}");
        $response->assertOk();
        /** @var list<array<string, mixed>> $attachments */
        $attachments = $response->json('data.attachments');
        $this->assertCount(2, $attachments);
        $this->assertSame('spec.pdf', $attachments[0]['filename'] ?? null);
        $this->assertSame(['attachment_id' => (int) $secret->id, 'restricted' => true], $attachments[1]);
    }
}
