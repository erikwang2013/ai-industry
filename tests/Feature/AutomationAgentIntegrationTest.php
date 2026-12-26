<?php

namespace Tests\Feature;

use App\Domain\Agent\AgentRunJobDispatcher;
use App\Domain\Agent\AgentRunner;
use App\Domain\Automation\AutomationActionExecutor;
use App\Domain\Automation\AutomationEngine;
use App\Domain\Automation\Contracts\AgentRunDispatcher;
use App\Jobs\RunAgentJob;
use App\Models\AgentRun;
use App\Models\JobRunState;
use App\Models\OperationLog;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AgentDashboardFixtures;
use Tests\Support\AgentTestFixtures;
use Tests\Support\AutomationTestCase;
use Tests\Support\RecordTestKit;

require_once __DIR__.'/../Support/AgentDashboardFixtures.php';
require_once __DIR__.'/../Support/AgentTestFixtures.php';
require_once __DIR__.'/../Support/AutomationTestCase.php';

class AutomationAgentIntegrationTest extends AutomationTestCase
{
    use AgentDashboardFixtures;
    use AgentTestFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureDemoManifest();
        $this->addAgentColumns($this->tenant->id);
        $this->configureAgentLlm($this->tenant->id);
        $this->bindRecordingSleeper();
    }

    public function test_agent_service_provider_wires_production_dispatcher_and_normalizes_context(): void
    {
        $this->app->forgetInstance(AgentRunDispatcher::class);
        $dispatcher = $this->app->make(AgentRunDispatcher::class);
        $this->assertInstanceOf(AgentRunJobDispatcher::class, $dispatcher);

        Queue::fake();

        $result = $dispatcher->dispatch($this->tenant->id, ' G1 ', [
            'trigger' => 'schedule',
            'request_id' => 'req-1',
            'rule_code' => 'S1',
            'entity' => 'demo_item',
            'record_id' => 7,
        ]);

        $this->assertIsArray($result);
        $this->assertSame('queued', $result['status'] ?? null);
        $this->assertSame('schedule', $result['trigger_type'] ?? null);
        Queue::assertPushed(RunAgentJob::class, 1);
        Queue::assertPushed(RunAgentJob::class, fn (RunAgentJob $job): bool => $job->tenantId === $this->tenant->id
            && $job->agentCode === 'G1'
            && $job->triggerType === 'schedule'
            && $job->requestId === 'req-1'
            && $job->userId === null
            && ($job->context['rule_code'] ?? null) === 'S1'
            && ($job->context['trigger'] ?? null) === 'schedule'
            && ($job->context['record_id'] ?? null) === 7);

        $invalidTrigger = $dispatcher->dispatch($this->tenant->id, 'G2', ['trigger' => 'qa', 'request_id' => '']);
        $this->assertIsArray($invalidTrigger);
        $this->assertSame('event', $invalidTrigger['trigger_type'] ?? null);
        Queue::assertPushed(RunAgentJob::class, fn (RunAgentJob $job): bool => $job->agentCode === 'G2'
            && $job->triggerType === 'event'
            && $job->requestId === null
            && ($job->context['trigger'] ?? null) === 'qa');

        $missing = $dispatcher->dispatch($this->tenant->id, 'G3', []);
        $this->assertIsArray($missing);
        $this->assertSame('event', $missing['trigger_type'] ?? null);
    }

    public function test_automation_invoke_agent_rule_enqueues_run_agent_job(): void
    {
        $this->app->forgetInstance(AgentRunDispatcher::class);
        $this->app->forgetInstance(AutomationEngine::class);
        $this->app->forgetInstance(AutomationActionExecutor::class);
        Queue::fake();

        $itemId = RecordTestKit::seedDemo($this->tenant, [
            'code' => 'AG-1',
            'title' => '初始',
            'qty' => 1,
            'status' => 'draft',
        ]);
        $this->installAutomation('A1', $this->baseRule(
            'A1',
            ['type' => 'event', 'event' => 'demo_item.updated'],
            [[
                'type' => 'invoke_agent',
                'agent' => 'G1',
                'context' => ['item_id' => '${record.id}', 'note' => 'auto ${record.code}'],
            ]],
        ));

        $updated = $this->service->update($this->user, 'demo_item', $itemId, ['title' => '触发'], 1);
        $this->assertSame(2, $updated['record']['version']);

        Queue::assertPushed(RunAgentJob::class, 1);
        Queue::assertPushed(RunAgentJob::class, function (RunAgentJob $job) use ($itemId): bool {
            return $job->tenantId === $this->tenant->id
                && $job->agentCode === 'G1'
                && $job->triggerType === 'event'
                && $job->userId === null
                && is_string($job->requestId)
                && $job->requestId !== ''
                && ($job->context['rule_code'] ?? null) === 'A1'
                && ($job->context['trigger'] ?? null) === 'event:demo_item.updated'
                && ($job->context['entity'] ?? null) === 'demo_item'
                && ($job->context['record_id'] ?? null) === $itemId
                && ($job->context['event'] ?? null) === 'demo_item.updated'
                && ($job->context['item_id'] ?? null) === $itemId
                && ($job->context['note'] ?? null) === 'auto AG-1'
                && ($job->context['request_id'] ?? null) === $job->requestId;
        });

        $audit = $this->automationLogs()->where('action', 'automation.execute')->sole();
        $this->assertSame('success', $audit->result);
    }

    public function test_run_agent_job_executes_event_run_dedupes_retries_and_scopes_user(): void
    {
        $itemId = RecordTestKit::seedDemo($this->tenant, [
            'code' => 'AG-2',
            'title' => '事件记录',
            'qty' => 1,
            'status' => 'draft',
        ]);
        $this->installAgentDefinition($this->tenant->id, 'G1', [
            'triggers' => [['type' => 'event', 'event' => 'demo_item.updated']],
        ]);
        $this->fakeLlmContents(['{"final":{"summary":"automation run"}}']);

        $context = [
            'rule_code' => 'A1',
            'trigger' => 'event:demo_item.updated',
            'entity' => 'demo_item',
            'record_id' => $itemId,
            'record' => ['id' => $itemId, 'code' => 'AG-2', 'version' => 2],
            'event' => 'demo_item.updated',
            'request_id' => 'req-auto-1',
        ];
        $job = new RunAgentJob($this->tenant->id, 'G1', 'event', $context, null, 'req-auto-1');
        $runner = $this->app->make(AgentRunner::class);
        $job->handle($runner);

        $run = AgentRun::query()->where('tenant_id', $this->tenant->id)->sole();
        $this->assertSame('succeeded', $run->status);
        $this->assertSame('event', $run->trigger_type);
        $this->assertSame('automation:A1', $run->trigger_source);
        $this->assertIsArray($run->output_json);
        $this->assertSame('automation run', $run->output_json['summary'] ?? null);
        $this->assertSame('1', $run->prompt_version);

        $key = "agent:G1:event:demo_item.updated:demo_item:{$itemId}:v2";
        $state = JobRunState::query()
            ->where('tenant_id', $this->tenant->id)
            ->where('job_key', 'agent:G1')
            ->sole();
        $this->assertSame($key, $state->idempotency_key);
        $this->assertSame('succeeded', $state->status);
        $this->assertSame($run->id, $state->response_json['agent_run_id'] ?? null);

        $audit = OperationLog::query()
            ->where('tenant_id', $this->tenant->id)
            ->where('action', 'agent.run')
            ->where('result', 'success')
            ->sole();
        $this->assertSame('ai_agent', $audit->actor_type);
        $this->assertSame('G1', $audit->after_json['agent_code'] ?? null);
        $this->assertSame('event', $audit->after_json['trigger_type'] ?? null);

        // Duplicate queue delivery must return the same run without calling the LLM again.
        $job->handle($runner);
        $this->assertSame(1, AgentRun::query()->where('tenant_id', $this->tenant->id)->count());
        $this->assertCount(1, $this->llmRequests);

        // A same-tenant user id is resolved for manual runs.
        $this->fakeLlmContents(['{"final":{"summary":"manual by job user"}}']);
        $manualJob = new RunAgentJob(
            $this->tenant->id,
            'G1',
            'manual',
            ['idempotency_key' => 'job-user-1'],
            $this->user->id,
            'req-job-user',
        );
        $manualJob->handle($runner);
        $manualRun = AgentRun::query()
            ->where('tenant_id', $this->tenant->id)
            ->where('trigger_type', 'manual')
            ->sole();
        $this->assertSame('succeeded', $manualRun->status);
        $this->assertSame('user:'.$this->user->id, $manualRun->trigger_source);

        // A user from another tenant is ignored rather than trusted.
        $otherTenant = $this->createSecondTenant();
        [$otherUser] = RecordTestKit::createUserWithRole($otherTenant, 'system_admin');
        $this->fakeLlmContents(['{"final":{"summary":"manual cross tenant"}}']);
        $crossJob = new RunAgentJob(
            $this->tenant->id,
            'G1',
            'manual',
            ['idempotency_key' => 'job-user-2'],
            $otherUser->id,
            'req-job-cross',
        );
        $crossJob->handle($runner);
        $crossRun = AgentRun::query()
            ->where('tenant_id', $this->tenant->id)
            ->where('trigger_source', 'manual')
            ->sole();
        $this->assertSame('succeeded', $crossRun->status);
    }
}
