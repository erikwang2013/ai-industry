<?php

namespace Tests\Feature;

use App\Domain\Agent\AgentRunner;
use App\Domain\Config\ConfigService;
use App\Models\AgentRun;
use App\Models\OperationLog;
use Tests\Support\AgentDashboardFixtures;
use Tests\Support\AgentTestFixtures;
use Tests\Support\RecordServiceTestCase;
use Tests\Support\RecordTestKit;

require_once __DIR__.'/../Support/AgentDashboardFixtures.php';
require_once __DIR__.'/../Support/AgentTestFixtures.php';
require_once __DIR__.'/../Support/RecordServiceTestCase.php';

class AgentAdminApiTest extends RecordServiceTestCase
{
    use AgentDashboardFixtures;
    use AgentTestFixtures;

    private ConfigService $config;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureDemoManifest();
        $this->addAgentColumns($this->tenant->id);
        $this->configureAgentLlm($this->tenant->id);
        $this->bindRecordingSleeper();
        $this->config = $this->app->make(ConfigService::class);
    }

    public function test_agent_endpoints_require_authentication(): void
    {
        $endpoints = [
            ['GET', '/api/v1/agents'],
            ['PATCH', '/api/v1/agents/G1'],
            ['POST', '/api/v1/agents/G1/run'],
            ['GET', '/api/v1/agents/G1/versions'],
            ['POST', '/api/v1/agents/G1/versions/activate'],
            ['POST', '/api/v1/agents/G1/versions/rollback'],
            ['GET', '/api/v1/agent-runs'],
            ['GET', '/api/v1/agent-runs/1'],
            ['POST', '/api/v1/agent-runs/1/feedback'],
            ['POST', '/api/v1/qa/ask'],
            ['POST', '/api/v1/qa/feedback'],
        ];

        foreach ($endpoints as [$method, $url]) {
            $this->json($method, $url, [])
                ->assertStatus(401)
                ->assertJsonPath('code', 'UNAUTHENTICATED');
        }
    }

    public function test_rbac_matrix_guards_agent_admin_and_run_routes(): void
    {
        $this->installAgentDefinition($this->tenant->id, 'G1');
        [$admin] = RecordTestKit::createUserWithRole($this->tenant, 'system_admin');
        [$exec] = RecordTestKit::createUserWithRole($this->tenant, 'executive');
        [$operator] = RecordTestKit::createUserWithRole($this->tenant, 'operator');
        $domainAdmin = $this->user;

        $this->asAgentUser($domainAdmin)->getJson('/api/v1/agents')
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asAgentUser($operator)->getJson('/api/v1/agent-runs')
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');

        $this->asAgentUser($exec)->getJson('/api/v1/agents')
            ->assertOk()->assertJsonPath('code', 0)->assertJsonPath('data.total', 1);
        $this->asAgentUser($exec)->getJson('/api/v1/agents/G1/versions')
            ->assertOk()->assertJsonPath('data.current.prompt_version', '1');
        $this->asAgentUser($exec)->getJson('/api/v1/agent-runs')
            ->assertOk()->assertJsonPath('code', 0);
        $this->asAgentUser($exec)->patchJson('/api/v1/agents/G1', ['enabled' => true])
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asAgentUser($exec)->postJson('/api/v1/agents/G1/run', [])
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asAgentUser($exec)->postJson('/api/v1/agents/G1/versions/activate', ['prompt_version' => '1'])
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asAgentUser($exec)->postJson('/api/v1/agents/G1/versions/rollback')
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');

        $this->asAgentUser($admin)->getJson('/api/v1/agents')
            ->assertOk()->assertJsonPath('data.total', 1);
        $this->asAgentUser($admin)->patchJson('/api/v1/agents/G1', ['enabled' => true])
            ->assertOk()->assertJsonPath('data.code', 'G1');
        $this->asAgentUser($admin)->getJson('/api/v1/agent-runs')
            ->assertOk()->assertJsonPath('data.total', 0);

        $denied = OperationLog::query()->where('action', 'access')->where('result', 'denied')->get();
        $this->assertTrue($denied->contains(fn (OperationLog $log): bool => $log->actor_id === $domainAdmin->id
            && is_array($log->after_json)
            && ($log->after_json['permission'] ?? null) === 'admin:agent:read'));
        $this->assertTrue($denied->contains(fn (OperationLog $log): bool => $log->actor_id === $operator->id
            && is_array($log->after_json)
            && ($log->after_json['permission'] ?? null) === 'admin:agent:read'));
        $this->assertTrue($denied->contains(fn (OperationLog $log): bool => $log->actor_id === $exec->id
            && is_array($log->after_json)
            && ($log->after_json['permission'] ?? null) === 'admin:agent:manage'));
        $this->assertTrue($denied->contains(fn (OperationLog $log): bool => $log->actor_id === $exec->id
            && is_array($log->after_json)
            && ($log->after_json['permission'] ?? null) === 'admin:agent:run'));
    }

    public function test_patch_agent_overrides_validates_persists_and_clears(): void
    {
        $this->installAgentDefinition($this->tenant->id, 'G1');
        [$admin] = RecordTestKit::createUserWithRole($this->tenant, 'system_admin');

        $this->asAgentUser($admin)->patchJson('/api/v1/agents/G1', [])
            ->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors(['enabled']);
        $this->asAgentUser($admin)->patchJson('/api/v1/agents/G1', ['limits' => ['max_tool_rounds' => 0]])
            ->assertStatus(422)->assertJsonPath('code', 'AGENT_INVALID');
        $this->asAgentUser($admin)->patchJson('/api/v1/agents/G1', ['params' => ['a', 'b']])
            ->assertStatus(422)->assertJsonPath('code', 'AGENT_INVALID');
        $this->asAgentUser($admin)->patchJson('/api/v1/agents/G1', ['limits' => ['bogus' => 1]])
            ->assertStatus(422)->assertJsonPath('code', 'AGENT_INVALID');

        $this->asAgentUser($admin)->patchJson('/api/v1/agents/G1', [
            'enabled' => true,
            'limits' => ['max_tool_rounds' => 2, 'temperature' => 0.2],
            'params' => ['threshold' => 5],
        ])->assertOk()
            ->assertJsonPath('data.code', 'G1')
            ->assertJsonPath('data.limits.max_tool_rounds', 2)
            ->assertJsonPath('data.params.threshold', 5);

        $stored = $this->config->get($this->tenant->id, 'agent.overrides');
        $this->assertIsArray($stored);
        $this->assertSame(2, $stored['G1']['limits']['max_tool_rounds']);
        $this->assertSame(5, $stored['G1']['params']['threshold']);

        $audit = OperationLog::query()
            ->where('action', 'agent.update')
            ->where('object_id', 'G1')
            ->sole();
        $this->assertSame('human', $audit->actor_type);
        $this->assertSame($admin->id, $audit->actor_id);
        $this->assertNull($audit->before_json);
        $this->assertSame(5, $audit->after_json['params']['threshold']);

        $this->asAgentUser($admin)->patchJson('/api/v1/agents/G1', ['limits' => null, 'params' => []])
            ->assertOk()
            ->assertJsonPath('data.limits', [])
            ->assertJsonPath('data.params', []);
        $cleared = $this->config->get($this->tenant->id, 'agent.overrides');
        $this->assertIsArray($cleared);
        $this->assertSame(['G1' => ['enabled' => true]], $cleared);

        $this->asAgentUser($admin)->patchJson('/api/v1/agents/G1', ['enabled' => false])
            ->assertOk()->assertJsonPath('data.enabled', false);
    }

    public function test_manual_run_endpoint_returns_payload_audits_and_dedupes(): void
    {
        $this->installAgentDefinition($this->tenant->id, 'G1');
        [$admin] = RecordTestKit::createUserWithRole($this->tenant, 'system_admin');
        $this->fakeLlmContents(['{"final":{"summary":"manual ok"}}']);

        $response = $this->asAgentUser($admin)->postJson('/api/v1/agents/G1/run', [
            'context' => ['note' => 'hello', 'password' => 'secret'],
            'idempotency_key' => 'cli-1',
        ])->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.agent_code', 'G1')
            ->assertJsonPath('data.status', 'succeeded')
            ->assertJsonPath('data.trigger_type', 'manual')
            ->assertJsonPath('data.trigger_source', 'user:'.$admin->id)
            ->assertJsonPath('data.total_tokens', 15)
            ->assertJsonPath('data.output_json.summary', 'manual ok')
            ->assertJsonPath('data.input_summary.context.password', '***');

        $runId = (int) $response->json('data.id');
        $this->assertSame($runId, AgentRun::query()->whereKey($runId)->value('id'));
        $audit = OperationLog::query()
            ->where('action', 'agent.manual_run')
            ->where('object_id', (string) $runId)
            ->sole();
        $this->assertSame('human', $audit->actor_type);
        $this->assertSame($admin->id, $audit->actor_id);
        $this->assertSame('G1', $audit->after_json['agent_code']);
        $this->assertSame('succeeded', $audit->after_json['status']);

        $this->asAgentUser($admin)->postJson('/api/v1/agents/G1/run', ['idempotency_key' => 'cli-1'])
            ->assertOk()->assertJsonPath('data.id', $runId);
        $this->assertCount(1, $this->llmRequests);

        $this->asAgentUser($admin)->postJson('/api/v1/agents/G1/run', ['idempotency_key' => 'bad key!'])
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');

        $this->asAgentUser($admin)->patchJson('/api/v1/agents/G1', ['enabled' => false])->assertOk();
        $this->asAgentUser($admin)->postJson('/api/v1/agents/G1/run', [])
            ->assertStatus(409)->assertJsonPath('code', 'AGENT_DISABLED');
    }

    public function test_agent_list_and_version_endpoints(): void
    {
        $schemaV1 = ['type' => 'object', 'properties' => ['summary' => ['type' => 'string']], 'required' => ['summary']];
        $schemaV2 = ['type' => 'object', 'properties' => ['summary' => ['type' => 'string'], 'risk' => ['type' => 'string']], 'required' => ['summary']];
        $this->installAgentDefinition($this->tenant->id, 'G1', [
            'prompt_version' => '1',
            'prompt_versions' => ['1' => 'Prompt v1', '2' => 'Prompt v2'],
            'schema_version' => '1',
            'schema_versions' => ['1' => $schemaV1, '2' => $schemaV2],
        ]);
        [$admin] = RecordTestKit::createUserWithRole($this->tenant, 'system_admin');

        $this->asAgentUser($admin)->getJson('/api/v1/agents')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.items.0.code', 'G1')
            ->assertJsonPath('data.items.0.prompt_versions', ['1', '2'])
            ->assertJsonPath('data.items.0.schema_versions', ['1', '2']);

        $this->asAgentUser($admin)->getJson('/api/v1/agents/G1/versions')
            ->assertOk()
            ->assertJsonPath('data.agent_code', 'G1')
            ->assertJsonPath('data.current.prompt_version', '1')
            ->assertJsonPath('data.default.prompt_version', '1')
            ->assertJsonPath('data.available.prompt_versions', ['1', '2'])
            ->assertJsonPath('data.available.schema_versions', ['1', '2']);

        $this->asAgentUser($admin)->postJson('/api/v1/agents/G1/versions/activate', [])
            ->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors(['prompt_version']);
        $this->asAgentUser($admin)->postJson('/api/v1/agents/G1/versions/activate', ['prompt_version' => '2'])
            ->assertOk()
            ->assertJsonPath('data.current.prompt_version', '2')
            ->assertJsonPath('data.current.schema_version', '1');
        $this->assertSame(
            ['G1' => ['prompt_version' => '2']],
            $this->config->get($this->tenant->id, 'agent.versions'),
        );

        $activateAudit = OperationLog::query()
            ->where('action', 'agent.version.activate')
            ->where('object_id', 'G1')
            ->sole();
        $this->assertSame('human', $activateAudit->actor_type);
        $this->assertSame($admin->id, $activateAudit->actor_id);
        $this->assertNull($activateAudit->before_json);
        $this->assertSame('2', $activateAudit->after_json['prompt_version']);
        $this->assertSame('1', $activateAudit->after_json['schema_version']);

        $this->asAgentUser($admin)->postJson('/api/v1/agents/G1/versions/activate', ['schema_version' => '9'])
            ->assertStatus(422)->assertJsonPath('code', 'AGENT_VERSION_NOT_FOUND');
        $this->asAgentUser($admin)->postJson('/api/v1/agents/G1/versions/activate', ['prompt_version' => 'bad version!'])
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');

        $this->asAgentUser($admin)->postJson('/api/v1/agents/G1/versions/rollback')
            ->assertOk()
            ->assertJsonPath('data.current.prompt_version', '1')
            ->assertJsonPath('data.current.schema_version', '1');
        $rollbackAudit = OperationLog::query()
            ->where('action', 'agent.version.rollback')
            ->where('object_id', 'G1')
            ->sole();
        $this->assertSame('2', $rollbackAudit->before_json['prompt_version']);
        $this->assertSame('1', $rollbackAudit->after_json['prompt_version']);
        $this->assertSame('1', $rollbackAudit->after_json['schema_version']);

        $this->asAgentUser($admin)->getJson('/api/v1/agents/MISSING/versions')
            ->assertStatus(404)->assertJsonPath('code', 'AGENT_NOT_FOUND');
    }

    public function test_agent_run_list_filters_pagination_and_show(): void
    {
        $this->installAgentDefinition($this->tenant->id, 'AAA');
        $this->installAgentDefinition($this->tenant->id, 'BBB');
        [$admin] = RecordTestKit::createUserWithRole($this->tenant, 'system_admin');
        $runner = $this->app->make(AgentRunner::class);

        $this->fakeLlmContents([
            '{"final":{"summary":"a1"}}',
            '{"final":{"summary":"a2"}}',
            '{"final":{"summary":"b1"}}',
        ]);
        $run1 = $runner->run($this->tenant->id, 'AAA', 'manual', [], $admin, 'req-a1');
        $run2 = $runner->run($this->tenant->id, 'AAA', 'manual', [], $admin, 'req-a2');
        $run3 = $runner->run($this->tenant->id, 'BBB', 'manual', [], $admin, 'req-b1');

        $this->asAgentUser($admin)->postJson('/api/v1/agent-runs/'.$run1->id.'/feedback', [
            'feedback_type' => 'accept',
            'note' => 'good',
        ])->assertOk()
            ->assertJsonPath('data.agent_run_id', $run1->id)
            ->assertJsonPath('data.feedback_type', 'accept')
            ->assertJsonPath('data.feedback_note', 'good');

        $this->asAgentUser($admin)->getJson('/api/v1/agent-runs?agent=AAA')
            ->assertOk()
            ->assertJsonPath('data.total', 2)
            ->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.items.0.id', $run2->id)
            ->assertJsonPath('data.items.1.id', $run1->id);
        $this->asAgentUser($admin)->getJson('/api/v1/agent-runs?agent_code=BBB')
            ->assertOk()->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.items.0.agent_code', 'BBB');
        $this->asAgentUser($admin)->getJson('/api/v1/agent-runs?status=succeeded')
            ->assertOk()->assertJsonPath('data.total', 3);
        $this->asAgentUser($admin)->getJson('/api/v1/agent-runs?status=failed')
            ->assertOk()->assertJsonPath('data.total', 0);
        $this->asAgentUser($admin)->getJson('/api/v1/agent-runs?trigger=manual')
            ->assertOk()->assertJsonPath('data.total', 3);
        $this->asAgentUser($admin)->getJson('/api/v1/agent-runs?trigger_type=qa')
            ->assertOk()->assertJsonPath('data.total', 0);
        $this->asAgentUser($admin)->getJson('/api/v1/agent-runs?feedback_type=accept')
            ->assertOk()->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.items.0.id', $run1->id);

        $today = now()->toDateString();
        $this->asAgentUser($admin)->getJson('/api/v1/agent-runs?from='.$today.'&to='.$today)
            ->assertOk()->assertJsonPath('data.total', 3);
        $this->asAgentUser($admin)->getJson('/api/v1/agent-runs?from='.now()->addDay()->toDateString())
            ->assertOk()->assertJsonPath('data.total', 0);
        $this->asAgentUser($admin)->getJson('/api/v1/agent-runs?to='.now()->subDay()->toDateString())
            ->assertOk()->assertJsonPath('data.total', 0);

        $this->asAgentUser($admin)->getJson('/api/v1/agent-runs?per_page=2&page=2')
            ->assertOk()
            ->assertJsonPath('data.total', 3)
            ->assertJsonPath('data.page', 2)
            ->assertJsonPath('data.per_page', 2)
            ->assertJsonPath('data.page_size', 2)
            ->assertJsonPath('data.last_page', 2)
            ->assertJsonCount(1, 'data.items');

        $this->asAgentUser($admin)->getJson('/api/v1/agent-runs/'.$run3->id)
            ->assertOk()
            ->assertJsonPath('data.id', $run3->id)
            ->assertJsonPath('data.output_json.summary', 'b1')
            ->assertJsonPath('data.input_summary.trigger.type', 'manual')
            ->assertJsonPath('data.total_tokens', 15);

        $this->asAgentUser($admin)->getJson('/api/v1/agent-runs/999999')
            ->assertStatus(404)->assertJsonPath('code', 'AGENT_RUN_NOT_FOUND');
        $this->asAgentUser($admin)->getJson('/api/v1/agent-runs?status=bogus')
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->asAgentUser($admin)->getJson('/api/v1/agent-runs?per_page=101')
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
    }

    public function test_cross_tenant_isolation_and_qa_http_endpoints(): void
    {
        $this->installAgentDefinition($this->tenant->id, 'MAN');
        $this->installAgentDefinition($this->tenant->id, 'QA', [
            'triggers' => [['type' => 'qa']],
            'qa_roles' => ['QA_VIEWER'],
            'read_entities' => ['demo_item'],
        ]);
        [$admin] = RecordTestKit::createUserWithRole($this->tenant, 'system_admin');
        [$exec] = RecordTestKit::createUserWithRole($this->tenant, 'executive');
        $itemId = RecordTestKit::seedDemo($this->tenant, ['code' => 'D-001', 'title' => '项目A']);

        $this->fakeLlmContents(['{"final":{"summary":"tenant1"}}']);
        $run = $this->app->make(AgentRunner::class)->run($this->tenant->id, 'MAN', 'manual', [], $admin, 'req-t1');

        $tenant2 = $this->createSecondTenant();
        [$admin2] = RecordTestKit::createUserWithRole($tenant2, 'system_admin');
        $this->asAgentUser($admin2)->getJson('/api/v1/agents')
            ->assertOk()->assertJsonPath('data.total', 0);
        $this->asAgentUser($admin2)->getJson('/api/v1/agents/MAN/versions')
            ->assertStatus(404)->assertJsonPath('code', 'AGENT_NOT_FOUND');
        $this->asAgentUser($admin2)->patchJson('/api/v1/agents/MAN', ['enabled' => true])
            ->assertStatus(404)->assertJsonPath('code', 'AGENT_NOT_FOUND');
        $this->asAgentUser($admin2)->getJson('/api/v1/agent-runs/'.$run->id)
            ->assertStatus(404)->assertJsonPath('code', 'AGENT_RUN_NOT_FOUND');
        $this->asAgentUser($admin2)->postJson('/api/v1/agent-runs/'.$run->id.'/feedback', ['feedback_type' => 'accept'])
            ->assertStatus(404)->assertJsonPath('code', 'AGENT_RUN_NOT_FOUND');

        $this->fakeLlmContents([
            '{"tool_call":{"name":"read_entity","arguments":{"entity":"demo_item","fields":["id","code","title"],"limit":5}}}',
            '{"final":{"answer":"项目A正在推进","citations":[{"entity":"demo_item","id":'.$itemId.'}],"no_evidence":false}}',
        ]);
        $ask = $this->asAgentUser($exec)->postJson('/api/v1/qa/ask', [
            'question' => '项目A是什么',
            'conversation_id' => 'conv-http-1',
        ])->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.answer', '项目A正在推进')
            ->assertJsonPath('data.conversation_id', 'conv-http-1')
            ->assertJsonPath('data.citations.0.entity', 'demo_item')
            ->assertJsonPath('data.citations.0.id', $itemId)
            ->assertJsonPath('data.citations.0.code', 'D-001')
            ->assertJsonPath('data.citations.0.label', '项目A')
            ->assertJsonPath('data.citations.0.route', '/entities/demo_item/'.$itemId);

        $qaRunId = (int) $ask->json('data.agent_run_id');
        $this->asAgentUser($exec)->postJson('/api/v1/qa/feedback', [
            'agent_run_id' => $qaRunId,
            'feedback_type' => 'accept',
            'note' => '好',
        ])->assertOk()
            ->assertJsonPath('data.agent_run_id', $qaRunId)
            ->assertJsonPath('data.feedback_type', 'accept')
            ->assertJsonPath('data.feedback_note', '好');

        $this->asAgentUser($exec)->postJson('/api/v1/qa/ask', [])
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors(['question']);
        $this->asAgentUser($exec)->postJson('/api/v1/qa/ask', ['question' => str_repeat('a', 2001)])
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->asAgentUser($exec)->postJson('/api/v1/qa/feedback', [
            'agent_run_id' => $qaRunId,
            'feedback_type' => 'like',
        ])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');

        $this->asAgentUser($admin)->postJson('/api/v1/qa/ask', ['question' => '问题'])
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
    }
}
