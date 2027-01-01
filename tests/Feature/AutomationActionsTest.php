<?php

namespace Tests\Feature;

use App\Domain\Approval\ApprovalService;
use App\Domain\Approval\ApprovalSubjectStore;
use App\Domain\Config\ConfigService;
use App\Models\JobRunState;
use App\Models\OperationLog;
use App\Models\SysRole;
use Illuminate\Support\Facades\DB;
use Tests\Support\ApprovalSubjectStoreFake;
use Tests\Support\AutomationTestCase;
use Tests\Support\RecordTestKit;

require_once __DIR__.'/../Support/AutomationTestCase.php';
require_once __DIR__.'/../Support/ApprovalSubjectStoreFake.php';

class AutomationActionsTest extends AutomationTestCase
{
    public function test_update_ai_field_allows_prefix_and_schema_declared_ai_fields_only(): void
    {
        $this->addDemoItemField('summary_ai', ['type' => 'text', 'ai' => true], 'text');
        $this->addDemoItemField('ai_note', ['type' => 'text'], 'text');
        $itemId = RecordTestKit::seedDemo($this->tenant, ['code' => 'C-AI1']);

        $this->installAutomation('A1', $this->baseRule(
            'A1',
            ['type' => 'event', 'event' => 'demo_item.updated'],
            [
                ['type' => 'update_ai_field', 'entity' => 'demo_item', 'field' => 'summary_ai', 'value' => 'auto-${record.code}'],
                ['type' => 'update_ai_field', 'entity' => 'demo_item', 'field' => 'ai_note', 'value' => 'note-${record.id}'],
            ],
        ));

        $this->service->update($this->user, 'demo_item', $itemId, ['title' => '触发'], 1);

        $row = DB::table('tenant_'.$this->tenant->id.'.demo_item')->where('id', $itemId)->first();
        $this->assertSame('auto-C-AI1', $row->summary_ai);
        $this->assertSame('note-'.$itemId, $row->ai_note);
        $this->assertSame(4, (int) $row->version);

        $aiLogs = OperationLog::query()->where('action', 'record.update')->where('actor_type', 'automation')->get();
        $this->assertCount(2, $aiLogs);
        $this->assertSame(1, $this->automationLogs()->where('action', 'automation.execute')->where('result', 'success')->count());

        $this->removeAutomations();
        $this->installAutomation('A2', $this->baseRule(
            'A2',
            ['type' => 'event', 'event' => 'demo_item.updated'],
            [['type' => 'update_ai_field', 'entity' => 'demo_item', 'field' => 'title', 'value' => '非法']],
        ));
        $this->service->update($this->user, 'demo_item', $itemId, ['title' => '保持'], 4);

        $after = DB::table('tenant_'.$this->tenant->id.'.demo_item')->where('id', $itemId)->first();
        $this->assertSame('保持', $after->title);
        $denied = $this->automationLogs()->where('action', 'automation.denied')->sole();
        $this->assertSame('denied', $denied->result);
        $this->assertStringContainsString('AUTOMATION_AI_FIELD_FORBIDDEN', (string) $denied->reason);
        $failed = JobRunState::query()->where('tenant_id', $this->tenant->id)->where('job_key', 'automation:A2')->sole();
        $this->assertSame('failed', $failed->status);
        $this->assertStringStartsWith('AUTOMATION_AI_FIELD_FORBIDDEN', (string) $failed->error);
    }

    public function test_update_record_cannot_change_state_status_field(): void
    {
        $moldId = RecordTestKit::seedMold($this->tenant, ['mold_no' => 'M-UPD1', 'status' => 'designing']);
        $itemId = RecordTestKit::seedDemo($this->tenant, ['code' => 'C-UPD1']);
        $this->installAutomation('A1', $this->baseRule(
            'A1',
            ['type' => 'event', 'event' => 'demo_item.updated'],
            [['type' => 'update_record', 'entity' => 'mold_project', 'id' => $moldId, 'data' => ['status' => 'paused']]],
        ));

        $this->service->update($this->user, 'demo_item', $itemId, ['title' => '触发'], 1);

        $row = DB::table('tenant_'.$this->tenant->id.'.mold_project')->where('id', $moldId)->first();
        $this->assertSame('designing', $row->status);
        $denied = $this->automationLogs()->where('action', 'automation.denied')->sole();
        $this->assertSame('denied', $denied->result);
        $this->assertStringContainsString('AUTOMATION_STATUS_REQUIRES_TRANSITION', (string) $denied->reason);
    }

    public function test_call_webhook_is_rejected_and_rolls_back_earlier_actions(): void
    {
        $itemId = RecordTestKit::seedDemo($this->tenant, ['code' => 'C-HOOK1', 'note' => '原始']);
        $this->installAutomation('A1', $this->baseRule(
            'A1',
            ['type' => 'event', 'event' => 'demo_item.updated'],
            [
                ['type' => 'update_record', 'entity' => 'demo_item', 'data' => ['note' => 'changed']],
                ['type' => 'call_webhook', 'url' => 'http://example.test/hook'],
            ],
        ));

        $this->service->update($this->user, 'demo_item', $itemId, ['title' => '触发'], 1);

        $row = DB::table('tenant_'.$this->tenant->id.'.demo_item')->where('id', $itemId)->first();
        $this->assertSame('原始', $row->note);
        $this->assertSame(2, (int) $row->version);
        $this->assertSame(0, $this->automationLogs()->where('action', 'automation.execute')->count());
        $denied = $this->automationLogs()->where('action', 'automation.denied')->sole();
        $this->assertSame('denied', $denied->result);
        $this->assertStringContainsString('AUTOMATION_WEBHOOK_DISABLED', (string) $denied->reason);
        $run = JobRunState::query()->where('tenant_id', $this->tenant->id)->where('job_key', 'automation:A1')->sole();
        $this->assertSame('failed', $run->status);
        $this->assertStringStartsWith('AUTOMATION_WEBHOOK_DISABLED', (string) $run->error);
    }

    public function test_action_failure_rolls_back_writes_retries_and_alerts_admins_on_third_consecutive_failure(): void
    {
        $itemId = RecordTestKit::seedDemo($this->tenant, ['code' => 'C-FAIL1', 'title' => '原始']);
        $this->installAutomation('A1', $this->baseRule(
            'A1',
            ['type' => 'event', 'event' => 'demo_item.updated'],
            [
                [
                    'type' => 'create_record',
                    'entity' => 'demo_item',
                    'data' => ['code' => 'F-${record.id}', 'title' => '回滚', 'qty' => 1, 'status' => 'draft'],
                ],
                ['type' => 'notify', 'recipients' => []],
            ],
            ['idempotency' => 'fail_once'],
        ));

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $this->service->update($this->user, 'demo_item', $itemId, ['title' => '改'.$attempt], $attempt);
            $row = DB::table('tenant_'.$this->tenant->id.'.demo_item')->where('id', $itemId)->first();
            $this->assertSame('改'.$attempt, $row->title);
            $this->assertSame(0, DB::table('tenant_'.$this->tenant->id.'.demo_item')->where('code', 'F-'.$itemId)->count());
        }

        $run = JobRunState::query()
            ->where('tenant_id', $this->tenant->id)
            ->where('idempotency_key', 'A1:demo_item:'.$itemId.':fail_once')
            ->sole();
        $this->assertSame('failed', $run->status);
        $this->assertSame(3, $run->retries);
        $this->assertTrue($run->alert_flag);
        $this->assertStringStartsWith('AUTOMATION_INVALID_RECIPIENTS', (string) $run->error);

        $failedLogs = $this->automationLogs()->where('action', 'automation.failed')->orderBy('id')->get();
        $this->assertCount(3, $failedLogs);
        $this->assertSame(['error', 'error', 'error'], $failedLogs->pluck('result')->all());
        $this->assertSame('automation', $failedLogs[0]->actor_type);
        $this->assertNull($failedLogs[0]->actor_id);
        $this->assertSame('service', $failedLogs[0]->terminal);
        $this->assertSame([1, 2, 3], array_map(
            static fn (OperationLog $log): int => $log->after_json['retries'],
            $failedLogs->all(),
        ));

        $this->assertCount(1, $this->notifications->calls);
        $alert = $this->notifications->calls[0];
        $this->assertSame($this->tenant->id, $alert['tenantId']);
        $this->assertSame('automation.failure', $alert['ruleNode']);
        $this->assertSame([['type' => 'role', 'role_code' => 'R12']], $alert['recipients']);
        $this->assertSame('A1', $alert['vars']['rule']['code']);
        $this->assertSame(3, $alert['vars']['retries']);
        $this->assertSame('consecutive_failures', $alert['context']['alert']);

        $this->service->update($this->user, 'demo_item', $itemId, ['title' => '改4'], 4);
        $this->assertCount(1, $this->notifications->calls);
        $this->assertSame(4, JobRunState::query()->where('id', $run->id)->sole()->retries);
    }

    public function test_create_approval_uses_approval_service_and_records_failure_for_missing_subject(): void
    {
        $store = new ApprovalSubjectStoreFake;
        $this->app->instance(ApprovalSubjectStore::class, $store);
        $this->app->forgetInstance(ApprovalService::class);
        [$approver] = RecordTestKit::createUserWithRole($this->tenant, 'domain_admin');
        $this->app->make(ConfigService::class)->set($this->tenant->id, 'tenant', null, 'approval.route.demo_item', [
            'routes' => [['default' => true, 'approvers' => ['user:'.$approver->id]]],
        ]);

        $itemId = RecordTestKit::seedDemo($this->tenant, ['code' => 'C-APP1']);
        $store->seed($this->tenant->id, 'demo_item', $itemId, (int) $this->user->id, 'draft');
        $this->installAutomation('A1', $this->baseRule(
            'A1',
            ['type' => 'event', 'event' => 'demo_item.updated'],
            [[
                'type' => 'create_approval',
                'business_type' => 'demo_item',
                'business_id' => '${record.id}',
                'comment' => '自动提交',
            ]],
        ));

        $this->service->update($this->user, 'demo_item', $itemId, ['title' => '提交'], 1);

        $subject = $store->get($this->tenant->id, 'demo_item', $itemId);
        $this->assertNotNull($subject);
        $this->assertSame('pending', $subject['approval_status']);
        $this->assertSame((int) $approver->id, $subject['approver_id']);
        $this->assertSame(1, OperationLog::query()->where('action', 'approval.submit')->count());
        $execute = $this->automationLogs()->where('action', 'automation.execute')->sole();
        $this->assertSame('success', $execute->result);
        $this->assertSame('create_approval', $execute->after_json['actions'][0]['type']);
        $this->assertSame($itemId, $execute->after_json['actions'][0]['business_id']);

        $missingId = RecordTestKit::seedDemo($this->tenant, ['code' => 'C-APP2']);
        $this->service->update($this->user, 'demo_item', $missingId, ['title' => '缺主体'], 1);

        $this->assertNull($store->get($this->tenant->id, 'demo_item', $missingId));
        $failed = $this->automationLogs()->where('action', 'automation.failed')->sole();
        $this->assertSame('error', $failed->result);
        $this->assertStringContainsString('APPROVAL_NOT_FOUND', (string) $failed->reason);
    }

    public function test_notify_rejects_empty_recipients_and_invalid_template(): void
    {
        $itemId = RecordTestKit::seedDemo($this->tenant, ['code' => 'C-RCP1']);
        $this->installAutomation('A1', $this->baseRule(
            'A1',
            ['type' => 'event', 'event' => 'demo_item.updated'],
            [['type' => 'notify', 'recipients' => ['invalid-recipient']]],
        ));

        $this->service->update($this->user, 'demo_item', $itemId, ['title' => '触发'], 1);

        $this->assertSame([], $this->notifications->calls);
        $failed = $this->automationLogs()->where('action', 'automation.failed')->sole();
        $this->assertStringContainsString('AUTOMATION_INVALID_RECIPIENTS', (string) $failed->reason);
    }

    public function test_failure_alert_uses_tenant_system_admin_role_codes(): void
    {
        SysRole::create([
            'tenant_id' => $this->tenant->id,
            'role_code' => 'R11',
            'name' => '系统管理员',
            'archetype' => 'system_admin',
            'permissions' => [],
            'data_scope' => ['type' => 'all'],
            'enabled' => true,
        ]);

        $itemId = RecordTestKit::seedDemo($this->tenant, ['code' => 'C-ALERT', 'title' => '原始']);
        $this->installAutomation('A1', $this->baseRule(
            'A1',
            ['type' => 'event', 'event' => 'demo_item.updated'],
            [['type' => 'notify', 'recipients' => []]],
            ['idempotency' => 'alert_role'],
        ));

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $this->service->update($this->user, 'demo_item', $itemId, ['title' => '改'.$attempt], $attempt);
        }

        $this->assertCount(1, $this->notifications->calls);
        $alert = $this->notifications->calls[0];
        $this->assertSame('automation.failure', $alert['ruleNode']);
        $this->assertSame([['type' => 'role', 'role_code' => 'R11']], $alert['recipients']);
    }
}
