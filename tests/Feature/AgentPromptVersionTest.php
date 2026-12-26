<?php

namespace Tests\Feature;

use App\Domain\Agent\AgentAdminService;
use App\Domain\Agent\AgentException;
use App\Domain\Agent\AgentRegistry;
use App\Domain\Agent\AgentRunner;
use App\Domain\Config\ConfigService;
use App\Domain\Config\ConfigValidationException;
use App\Models\AgentRun;
use App\Models\OperationLog;
use App\Models\SysConfig;
use Tests\Support\AgentDashboardFixtures;
use Tests\Support\AgentTestFixtures;
use Tests\Support\RecordServiceTestCase;
use Tests\Support\RecordTestKit;

require_once __DIR__.'/../Support/AgentDashboardFixtures.php';
require_once __DIR__.'/../Support/AgentTestFixtures.php';
require_once __DIR__.'/../Support/RecordServiceTestCase.php';

class AgentPromptVersionTest extends RecordServiceTestCase
{
    use AgentDashboardFixtures;
    use AgentTestFixtures;

    private ConfigService $config;

    private AgentRegistry $registry;

    private AgentAdminService $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureDemoManifest();
        $this->addAgentColumns($this->tenant->id);
        $this->configureAgentLlm($this->tenant->id);
        $this->bindRecordingSleeper();
        $this->config = $this->app->make(ConfigService::class);
        $this->registry = $this->app->make(AgentRegistry::class);
        $this->admin = $this->app->make(AgentAdminService::class);
    }

    public function test_versioned_prompt_schema_resolution_activate_rollback_and_run_recording(): void
    {
        $schemaV1 = $this->summarySchema(false);
        $schemaV2 = $this->summarySchema(true);
        $this->installAgentDefinition($this->tenant->id, 'G1', [
            'prompt_version' => '1',
            'prompt_versions' => ['1' => 'BASE_PROMPT_V1', '2' => 'BASE_PROMPT_V2'],
            'schema_version' => '1',
            'schema_versions' => ['1' => $schemaV1, '2' => $schemaV2],
        ]);
        [$admin] = RecordTestKit::createUserWithRole($this->tenant, 'system_admin');
        $runner = $this->app->make(AgentRunner::class);

        $this->fakeLlmContents(['{"final":{"summary":"v1 ok"}}']);
        $first = $runner->run($this->tenant->id, 'G1', 'manual', [], $admin, 'req-v1');

        $this->assertSame('succeeded', $first->status);
        $this->assertSame('1', $first->prompt_version);
        $firstSummary = $first->input_summary;
        $this->assertSame('1', $firstSummary['schema_version']);
        $system1 = (string) ($this->requestMessages($this->llmRequests[0])[0]['content'] ?? '');
        $this->assertStringContainsString('BASE_PROMPT_V1', $system1);
        $this->assertStringNotContainsString('BASE_PROMPT_V2', $system1);
        $this->assertStringNotContainsString('"risk"', $system1);

        $activated = $this->admin->activate($admin, 'G1', '2', '2');
        $this->assertSame('2', $activated['current']['prompt_version']);
        $this->assertSame('2', $activated['current']['schema_version']);
        $this->assertSame('1', $activated['default']['prompt_version']);
        $this->assertSame(['1', '2'], $activated['available']['prompt_versions']);
        $this->assertSame(['1', '2'], $activated['available']['schema_versions']);
        $this->assertSame(
            ['G1' => ['prompt_version' => '2', 'schema_version' => '2']],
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
        $this->assertSame('2', $activateAudit->after_json['schema_version']);

        $this->fakeLlmContents(['{"final":{"summary":"v2 ok","risk":"low"}}']);
        $second = $runner->run($this->tenant->id, 'G1', 'manual', [], $admin, 'req-v2');

        $this->assertSame('succeeded', $second->status);
        $this->assertIsArray($second->output_json);
        $this->assertSame('v2 ok', $second->output_json['summary'] ?? null);
        $this->assertSame('low', $second->output_json['risk'] ?? null);
        $this->assertSame('2', $second->prompt_version);
        $secondSummary = $second->input_summary;
        $this->assertSame('2', $secondSummary['schema_version']);
        $system2 = (string) ($this->requestMessages($this->llmRequests[0])[0]['content'] ?? '');
        $this->assertStringContainsString('BASE_PROMPT_V2', $system2);
        $this->assertStringNotContainsString('BASE_PROMPT_V1', $system2);
        $this->assertStringContainsString('"risk"', $system2);

        $this->fakeLlmContents([
            '{"final":{"summary":"v2 schema enforced"}}',
            '{"final":{"summary":"v2 schema enforced"}}',
            '{"final":{"summary":"v2 schema enforced"}}',
        ]);
        $schemaFailure = $runner->run($this->tenant->id, 'G1', 'manual', [], $admin, 'req-v2-fail');

        $this->assertSame('schema_failed', $schemaFailure->status);
        $this->assertStringContainsString('$.risk', (string) $schemaFailure->error);

        $rolledBack = $this->admin->rollback($admin, 'G1');
        $this->assertSame('1', $rolledBack['current']['prompt_version']);
        $this->assertSame('1', $rolledBack['current']['schema_version']);
        $this->assertSame([], $this->config->get($this->tenant->id, 'agent.versions'));
        $rollbackAudit = OperationLog::query()
            ->where('action', 'agent.version.rollback')
            ->where('object_id', 'G1')
            ->sole();
        $this->assertSame('2', $rollbackAudit->before_json['prompt_version']);
        $this->assertSame('1', $rollbackAudit->after_json['prompt_version']);
        $this->assertSame('1', $rollbackAudit->after_json['schema_version']);

        $this->fakeLlmContents(['{"final":{"summary":"back to v1"}}']);
        $third = $runner->run($this->tenant->id, 'G1', 'manual', [], $admin, 'req-v1-again');

        $this->assertSame('succeeded', $third->status);
        $this->assertSame('1', $third->prompt_version);
        $this->assertSame(3, AgentRun::query()->where('tenant_id', $this->tenant->id)->where('status', 'succeeded')->count());
        $system3 = (string) ($this->requestMessages($this->llmRequests[0])[0]['content'] ?? '');
        $this->assertStringContainsString('BASE_PROMPT_V1', $system3);
    }

    public function test_activation_and_definition_version_validation_errors(): void
    {
        $schema = $this->summarySchema(false);
        $this->installAgentDefinition($this->tenant->id, 'G1', [
            'prompt_versions' => ['1' => 'Prompt v1', '2' => 'Prompt v2'],
            'schema_versions' => ['1' => $schema],
        ]);
        [$admin] = RecordTestKit::createUserWithRole($this->tenant, 'system_admin');

        $this->expectAgentError('AGENT_VERSION_NOT_FOUND', 422, fn () => $this->admin->activate($admin, 'G1', '9', null));
        $this->expectAgentError('AGENT_VERSION_NOT_FOUND', 422, fn () => $this->admin->activate($admin, 'G1', null, '9'));
        $this->expectAgentError('AGENT_INVALID', 422, fn () => $this->admin->activate($admin, 'G1', null, null));

        $this->installAgentDefinition($this->tenant->id, 'BAD_DEFAULT_PROMPT', [
            'prompt_version' => '9',
            'prompt_versions' => ['1' => 'Prompt v1'],
        ]);
        $this->expectAgentError('AGENT_PROMPT_INVALID', 422, fn () => $this->registry->get($this->tenant->id, 'BAD_DEFAULT_PROMPT'));

        $this->installAgentDefinition($this->tenant->id, 'BAD_DEFAULT_SCHEMA', [
            'schema_version' => '9',
            'schema_versions' => ['1' => $schema],
        ]);
        $this->expectAgentError('AGENT_SCHEMA_INVALID', 422, fn () => $this->registry->get($this->tenant->id, 'BAD_DEFAULT_SCHEMA'));

        $this->installAgentDefinition($this->tenant->id, 'BAD_PROMPT_MAP', [
            'prompt_versions' => ['v1', 'v2'],
        ]);
        $this->expectAgentError('AGENT_INVALID', 422, fn () => $this->registry->get($this->tenant->id, 'BAD_PROMPT_MAP'));

        $this->installAgentDefinition($this->tenant->id, 'BAD_PROMPT_KEY', [
            'prompt_versions' => ['bad key!' => 'Prompt'],
        ]);
        $this->expectAgentError('AGENT_INVALID', 422, fn () => $this->registry->get($this->tenant->id, 'BAD_PROMPT_KEY'));

        $this->installAgentDefinition($this->tenant->id, 'BAD_SCHEMA', [
            'output_schema' => ['type' => 'object', 'properties' => ['summary' => ['type' => 'bogus']]],
        ]);
        $invalidSchema = $this->expectAgentError('AGENT_SCHEMA_INVALID', 422, fn () => $this->registry->get($this->tenant->id, 'BAD_SCHEMA'));
        $this->assertNotEmpty($invalidSchema->errors['schema'] ?? []);

        $this->installAgentDefinition($this->tenant->id, 'TRAVERSAL', ['prompt' => '../../etc/passwd']);
        $this->expectAgentError('AGENT_ASSET_INVALID', 422, fn () => $this->registry->get($this->tenant->id, 'TRAVERSAL'));

        $this->installAgentDefinition($this->tenant->id, 'MISSING_ASSET', ['prompt' => 'prompts/missing.md']);
        $this->expectAgentError('AGENT_ASSET_NOT_FOUND', 422, fn () => $this->registry->get($this->tenant->id, 'MISSING_ASSET'));

        $this->config->set($this->tenant->id, ConfigService::SCOPE_TENANT, null, 'agent.versions', [
            'G1' => ['prompt_version' => '9'],
        ]);
        $this->registry->forget($this->tenant->id, 'G1');
        $this->expectAgentError('AGENT_VERSION_NOT_FOUND', 422, fn () => $this->registry->get($this->tenant->id, 'G1'));
    }

    public function test_agent_config_validator_rejects_invalid_values(): void
    {
        $invalid = [
            ['agent.versions', 'not-an-object'],
            ['agent.versions', ['bad code!' => ['prompt_version' => '1']]],
            ['agent.versions', ['G1' => []]],
            ['agent.versions', ['G1' => ['unknown' => '1']]],
            ['agent.versions', ['G1' => ['prompt_version' => 'bad version!']]],
            ['agent.versions', ['G1' => ['prompt_version' => 123]]],
            ['agent.overrides', 'not-an-object'],
            ['agent.overrides', ['bad code!' => ['enabled' => true]]],
            ['agent.overrides', ['G1' => ['bogus' => true]]],
            ['agent.overrides', ['G1' => ['enabled' => 'yes']]],
            ['agent.overrides', ['G1' => ['limits' => ['max_tool_rounds' => 0]]]],
            ['agent.overrides', ['G1' => ['limits' => ['timeout_seconds' => 121]]]],
            ['agent.overrides', ['G1' => ['params' => ['a', 'b']]]],
            ['agent.overrides', ['G1' => ['params' => ['blob' => str_repeat('a', 9000)]]]],
            ['agent.cost', 'not-an-object'],
            ['agent.cost', ['other' => 1]],
            ['agent.cost', ['input_per_1k' => -1]],
            ['agent.cost', ['output_per_1k' => '1']],
            ['agent.unknown', ['a' => 1]],
        ];

        foreach ($invalid as [$key, $value]) {
            $threw = false;

            try {
                $this->config->set($this->tenant->id, ConfigService::SCOPE_TENANT, null, $key, $value);
            } catch (ConfigValidationException $exception) {
                $threw = true;
                $this->assertStringContainsString("[{$key}]", $exception->getMessage());
            }

            $this->assertTrue($threw, "Expected ConfigValidationException for [{$key}] value ".json_encode($value));
        }

        $this->assertSame(0, SysConfig::query()
            ->where('tenant_id', $this->tenant->id)
            ->where('config_key', 'like', 'agent.%')
            ->count());

        $this->config->set($this->tenant->id, ConfigService::SCOPE_TENANT, null, 'agent.cost', [
            'input_per_1k' => 1.5,
            'output_per_1k' => 0,
        ]);
        $this->assertSame(
            ['input_per_1k' => 1.5, 'output_per_1k' => 0],
            $this->config->get($this->tenant->id, 'agent.cost'),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function summarySchema(bool $requireRisk): array
    {
        $schema = [
            'type' => 'object',
            'properties' => [
                'summary' => ['type' => 'string'],
            ],
            'required' => ['summary'],
        ];

        if ($requireRisk) {
            $schema['properties']['risk'] = ['type' => 'string'];
            $schema['required'][] = 'risk';
        }

        return $schema;
    }

    private function expectAgentError(string $code, int $status, callable $callback): AgentException
    {
        try {
            $callback();
        } catch (AgentException $exception) {
            $this->assertSame([$code, $status], [$exception->errorCode, $exception->httpStatus], $exception->getMessage());

            return $exception;
        }

        $this->fail("Expected AgentException [{$code}] was not thrown.");
    }
}
