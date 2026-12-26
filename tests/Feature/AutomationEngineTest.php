<?php

namespace Tests\Feature;

use App\Domain\Automation\AutomationEngine;
use App\Domain\Flow\DomainEvent;
use App\Models\JobRunState;
use App\Models\OperationLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\AutomationTestCase;
use Tests\Support\RecordTestKit;

require_once __DIR__.'/../Support/AutomationTestCase.php';

class AutomationEngineTest extends AutomationTestCase
{
    public function test_event_rule_creates_record_notifies_invokes_agent_and_audits(): void
    {
        $itemId = RecordTestKit::seedDemo($this->tenant, [
            'code' => 'C-SRC1',
            'title' => '源记录',
            'qty' => 4,
            'status' => 'draft',
        ]);

        $this->installAutomation('A1', $this->baseRule(
            'A1',
            ['type' => 'event', 'event' => 'demo_item.updated'],
            [
                [
                    'type' => 'create_record',
                    'entity' => 'demo_item',
                    'data' => [
                        'code' => 'A-${record.id}',
                        'title' => '自动',
                        'qty' => '${record.qty}',
                        'status' => 'draft',
                    ],
                ],
                [
                    'type' => 'notify',
                    'rule_node' => 'demo.updated',
                    'recipients' => ['R1', 'user:5'],
                    'vars' => ['item_id' => '${record.id}', 'summary' => 'updated ${record.code}'],
                ],
                [
                    'type' => 'invoke_agent',
                    'agent' => 'G1',
                    'context' => ['item_id' => '${record.id}', 'note' => 'auto'],
                ],
            ],
        ));

        $updated = $this->service->update($this->user, 'demo_item', $itemId, ['title' => '改'], 1);
        $this->assertSame(2, $updated['record']['version']);

        $created = DB::table('tenant_'.$this->tenant->id.'.demo_item')->where('code', 'A-'.$itemId)->first();
        $this->assertNotNull($created);
        $this->assertSame(4, (int) $created->qty);
        $this->assertSame('自动', $created->title);
        $this->assertSame('draft', $created->status);

        $this->assertCount(1, $this->notifications->calls);
        $notify = $this->notifications->calls[0];
        $this->assertSame($this->tenant->id, $notify['tenantId']);
        $this->assertSame('demo.updated', $notify['ruleNode']);
        $this->assertSame([
            ['type' => 'role', 'role_code' => 'R1'],
            ['type' => 'user', 'user_id' => 5],
        ], $notify['recipients']);
        $this->assertSame($itemId, $notify['vars']['item_id']);
        $this->assertSame('updated C-SRC1', $notify['vars']['summary']);
        $this->assertSame(['code' => 'A1', 'name' => 'Rule A1'], $notify['vars']['rule']);
        $this->assertSame('demo_item', $notify['vars']['entity']);
        $this->assertSame($itemId, $notify['vars']['record']['id']);
        $this->assertSame('A1', $notify['context']['rule_code']);
        $this->assertSame('event:demo_item.updated', $notify['context']['trigger']);
        $this->assertSame('demo_item', $notify['context']['entity']);
        $this->assertSame($itemId, $notify['context']['record_id']);
        $requestId = $notify['context']['request_id'];
        $this->assertIsString($requestId);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/', $requestId);

        $this->assertCount(1, $this->agents->calls);
        $agent = $this->agents->calls[0];
        $this->assertSame($this->tenant->id, $agent['tenantId']);
        $this->assertSame('G1', $agent['agentCode']);
        $this->assertSame('A1', $agent['context']['rule_code']);
        $this->assertSame($itemId, $agent['context']['record_id']);
        $this->assertSame('demo_item', $agent['context']['entity']);
        $this->assertSame($requestId, $agent['context']['request_id']);
        $this->assertSame($itemId, $agent['context']['item_id']);
        $this->assertSame('auto', $agent['context']['note']);

        $run = JobRunState::query()
            ->where('tenant_id', $this->tenant->id)
            ->where('idempotency_key', 'A1:demo_item:'.$itemId.':v2')
            ->sole();
        $this->assertSame('automation:A1', $run->job_key);
        $this->assertSame('succeeded', $run->status);
        $this->assertSame(0, $run->retries);
        $this->assertNull($run->lock_owner);
        $this->assertSame('A1', $run->response_json['rule_code']);
        $this->assertCount(3, $run->response_json['actions']);

        $audit = $this->automationLogs()->where('action', 'automation.execute')->sole();
        $this->assertSame('success', $audit->result);
        $this->assertSame('automation', $audit->actor_type);
        $this->assertNull($audit->actor_id);
        $this->assertSame('service', $audit->terminal);
        $this->assertSame($requestId, $audit->request_id);
        $this->assertSame('DEMO', $audit->pack_id);
        $this->assertSame('1.0.0', $audit->pack_version);
        $this->assertSame('demo_item', $audit->object_type);
        $this->assertSame((string) $itemId, $audit->object_id);
        $this->assertSame('A1', $audit->after_json['rule_code']);
        $this->assertSame('event:demo_item.updated', $audit->after_json['trigger']);

        $createLog = OperationLog::query()->where('action', 'record.create')->where('object_id', (string) $created->id)->sole();
        $this->assertSame('automation', $createLog->actor_type);
        $this->assertNull($createLog->actor_id);
        $this->assertSame($requestId, $createLog->request_id);
        $this->assertSame('service', $createLog->terminal);
    }

    public function test_unmet_condition_skips_rule_without_actions_or_audit(): void
    {
        $itemId = RecordTestKit::seedDemo($this->tenant, ['code' => 'C-COND1', 'qty' => 1]);
        $this->installAutomation('A2', $this->baseRule(
            'A2',
            ['type' => 'event', 'event' => 'demo_item.updated'],
            [['type' => 'notify', 'recipients' => ['R1']]],
            ['conditions' => ['qty >= 100']],
        ));

        $engine = $this->app->make(AutomationEngine::class);
        $event = new DomainEvent(
            entity: 'demo_item',
            action: 'updated',
            record: ['id' => $itemId, 'code' => 'C-COND1', 'qty' => 5, 'status' => 'draft', 'version' => 2],
            before: ['id' => $itemId, 'qty' => 1],
            after: ['id' => $itemId, 'qty' => 5],
            context: ['tenant_id' => $this->tenant->id, 'actor_type' => 'human', 'actor_id' => (int) $this->user->id],
        );
        $results = $engine->handleEvent($event);
        $this->assertCount(1, $results);
        $this->assertSame('skipped', $results[0]['status']);
        $this->assertSame('condition_failed', $results[0]['reason']);

        $this->service->update($this->user, 'demo_item', $itemId, ['title' => '仍不匹配'], 1);
        $this->assertSame([], $this->notifications->calls);
        $this->assertSame(0, $this->automationLogs()->count());
        $this->assertSame(0, JobRunState::query()->where('tenant_id', $this->tenant->id)->count());
    }

    public function test_duplicate_event_is_idempotent_but_new_state_executes_again(): void
    {
        $itemId = RecordTestKit::seedDemo($this->tenant, ['code' => 'C-DUP1', 'qty' => 2]);
        $this->installAutomation('A3', $this->baseRule(
            'A3',
            ['type' => 'event', 'event' => 'demo_item.updated'],
            [['type' => 'notify', 'recipients' => ['R1']]],
            ['conditions' => ['qty >= 1']],
        ));

        $this->service->update($this->user, 'demo_item', $itemId, ['title' => '一改'], 1);
        $this->assertCount(1, $this->notifications->calls);

        $duplicate = new DomainEvent(
            entity: 'demo_item',
            action: 'updated',
            record: ['id' => $itemId, 'code' => 'C-DUP1', 'qty' => 2, 'status' => 'draft', 'version' => 2],
            before: ['id' => $itemId, 'title' => '源记录'],
            after: ['id' => $itemId, 'title' => '一改'],
            context: ['tenant_id' => $this->tenant->id, 'actor_type' => 'human', 'actor_id' => (int) $this->user->id],
        );
        $results = $this->app->make(AutomationEngine::class)->handleEvent($duplicate);
        $this->assertCount(1, $results);
        $this->assertSame('skipped', $results[0]['status']);
        $this->assertSame('duplicate', $results[0]['reason']);
        $this->assertCount(1, $this->notifications->calls);
        $this->assertSame(1, JobRunState::query()->where('tenant_id', $this->tenant->id)->count());

        $this->service->update($this->user, 'demo_item', $itemId, ['title' => '二改'], 2);
        $this->assertCount(2, $this->notifications->calls);
        $this->assertSame('succeeded', JobRunState::query()->where('idempotency_key', 'A3:demo_item:'.$itemId.':v3')->sole()->status);
    }

    public function test_status_changed_alias_matches_real_transition_and_update_record_action(): void
    {
        $moldId = RecordTestKit::seedMold($this->tenant, ['mold_no' => 'M-ALIAS1', 'name' => '原始']);
        $otherId = RecordTestKit::seedMold($this->tenant, ['mold_no' => 'M-ALIAS2', 'name' => '另一个']);
        $this->installAutomation('A4', $this->baseRule(
            'A4',
            ['type' => 'event', 'event' => 'mold_project.status_changed'],
            [
                ['type' => 'update_record', 'entity' => 'mold_project', 'data' => ['name' => '自动-${record.mold_no}']],
                ['type' => 'notify', 'recipients' => ['R1']],
            ],
            ['idempotency' => 'status_changed'],
        ));

        $this->service->action($this->user, 'mold_project', $moldId, 'start_progress', [], 1);

        $row = DB::table('tenant_'.$this->tenant->id.'.mold_project')->where('id', $moldId)->first();
        $this->assertSame('in_progress', $row->status);
        $this->assertSame('自动-M-ALIAS1', $row->name);
        $this->assertSame(3, (int) $row->version);
        $this->assertCount(1, $this->notifications->calls);
        $this->assertSame('A4', $this->notifications->calls[0]['ruleNode']);

        $run = JobRunState::query()
            ->where('tenant_id', $this->tenant->id)
            ->where('idempotency_key', 'A4:mold_project:'.$moldId.':status_changed')
            ->sole();
        $this->assertSame('succeeded', $run->status);

        $updateLog = OperationLog::query()->where('action', 'record.update')->where('object_id', (string) $moldId)->sole();
        $this->assertSame('automation', $updateLog->actor_type);
        $this->assertNull($updateLog->actor_id);

        $this->service->update($this->user, 'mold_project', $otherId, ['name' => '手动改'], 1);
        $this->assertCount(1, $this->notifications->calls);
    }

    public function test_transition_action_runs_with_automation_actor_context(): void
    {
        $moldId = RecordTestKit::seedMold($this->tenant, ['mold_no' => 'M-AUTO1']);
        $itemId = RecordTestKit::seedDemo($this->tenant, ['code' => 'C-TR1', 'qty' => 1]);
        $this->installAutomation('A5', $this->baseRule(
            'A5',
            ['type' => 'event', 'event' => 'demo_item.updated'],
            [['type' => 'transition', 'entity' => 'mold_project', 'id' => $moldId, 'action' => 'start_progress']],
        ));

        $captured = [];
        Event::listen(DomainEvent::class, function (DomainEvent $event) use (&$captured): void {
            if ($event->name() === 'mold_project.transition') {
                $captured[] = $event;
            }
        });

        $this->service->update($this->user, 'demo_item', $itemId, ['title' => '触发'], 1);

        $row = DB::table('tenant_'.$this->tenant->id.'.mold_project')->where('id', $moldId)->first();
        $this->assertSame('in_progress', $row->status);
        $this->assertSame(2, (int) $row->version);

        $transitionLog = OperationLog::query()->where('action', 'transition')->where('object_type', 'mold_project')->sole();
        $this->assertSame('success', $transitionLog->result);
        $this->assertSame('automation', $transitionLog->actor_type);
        $this->assertNull($transitionLog->actor_id);
        $this->assertSame('DEMO', $transitionLog->pack_id);

        $this->assertCount(1, $captured);
        $this->assertSame('automation', $captured[0]->context['actor_type']);
        $this->assertNull($captured[0]->context['actor_id']);
        $this->assertSame($this->tenant->id, $captured[0]->context['tenant_id']);
    }

    public function test_event_rule_only_runs_for_its_own_tenant(): void
    {
        $second = $this->createSecondTenant();
        $secondUser = RecordTestKit::createEntityAdmin($second);
        $this->installAutomation('A6', $this->baseRule(
            'A6',
            ['type' => 'event', 'event' => 'demo_item.updated'],
            [['type' => 'notify', 'recipients' => ['R1']]],
        ));

        $foreignItem = RecordTestKit::seedDemo($second, ['code' => 'C-OTHER']);
        $this->service->update($secondUser, 'demo_item', $foreignItem, ['title' => '他租户'], 1);

        $this->assertCount(0, $this->notifications->calls);
        $this->assertSame(0, JobRunState::query()->where('tenant_id', $this->tenant->id)->count());
        $this->assertSame(0, $this->automationLogs($this->tenant)->count());

        $ownItem = RecordTestKit::seedDemo($this->tenant, ['code' => 'C-OWN']);
        $this->service->update($this->user, 'demo_item', $ownItem, ['title' => '本租户'], 1);
        $this->assertCount(1, $this->notifications->calls);
        $this->assertSame($this->tenant->id, $this->notifications->calls[0]['tenantId']);
    }
}
