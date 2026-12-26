<?php

namespace Tests\Feature;

use App\Models\OperationLog;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\AgentDashboardFixtures;
use Tests\Support\AgentTestFixtures;
use Tests\Support\RecordServiceTestCase;

require_once __DIR__.'/../Support/AgentDashboardFixtures.php';
require_once __DIR__.'/../Support/AgentTestFixtures.php';
require_once __DIR__.'/../Support/RecordServiceTestCase.php';

class AgentCommandTest extends RecordServiceTestCase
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

    public function test_agents_run_json_success_by_tenant_id_and_code(): void
    {
        $this->installAgentDefinition($this->tenant->id, 'G1');
        $this->fakeLlmContents(['{"final":{"summary":"cli ok"}}']);

        $exit = Artisan::call('agents:run', [
            '--tenant' => (string) $this->tenant->id,
            '--agent' => 'G1',
            '--json' => true,
        ]);

        $this->assertSame(0, $exit);
        $payload = $this->decodeOutput();
        $this->assertTrue($payload['ok']);
        $this->assertSame('G1', $payload['agent_code']);
        $this->assertSame('manual', $payload['trigger_type']);
        $this->assertSame('succeeded', $payload['status']);
        $this->assertSame(['summary' => 'cli ok'], $payload['output']);
        $this->assertNull($payload['error']);
        $this->assertSame(10, $payload['token_input']);
        $this->assertSame(5, $payload['token_output']);
        $this->assertSame('0.0000', $payload['cost']);
        $this->assertSame('1', $payload['prompt_version']);
        $this->assertSame('gpt-agent-test-2026', $payload['model']);
        $this->assertGreaterThan(0, $payload['agent_run_id']);

        $audit = OperationLog::query()
            ->where('action', 'agent.run')
            ->where('object_id', (string) $payload['agent_run_id'])
            ->sole();
        $this->assertSame('success', $audit->result);
        $this->assertSame('ai_agent', $audit->actor_type);

        $this->fakeLlmContents(['{"final":{"summary":"cli by code"}}']);
        $exitByCode = Artisan::call('agents:run', [
            '--tenant' => (string) $this->tenant->tenant_code,
            '--agent' => 'G1',
            '--json' => true,
        ]);

        $this->assertSame(0, $exitByCode);
        $byCode = $this->decodeOutput();
        $this->assertTrue($byCode['ok']);
        $this->assertNotSame($payload['agent_run_id'], $byCode['agent_run_id']);
    }

    public function test_agents_run_text_output_and_failed_run_exit_codes(): void
    {
        $this->installAgentDefinition($this->tenant->id, 'G1');
        $this->fakeLlmContents(['{"final":{"summary":"text ok"}}']);

        $exit = Artisan::call('agents:run', [
            '--tenant' => (string) $this->tenant->id,
            '--agent' => 'G1',
        ]);

        $this->assertSame(0, $exit);
        $text = Artisan::output();
        $this->assertStringContainsString('Agent [G1] run #', $text);
        $this->assertStringContainsString('trigger=manual status=succeeded', $text);

        config(['agent.retry' => 0]);
        $this->fakeLlmFailure(500);
        $failedExit = Artisan::call('agents:run', [
            '--tenant' => (string) $this->tenant->id,
            '--agent' => 'G1',
            '--json' => true,
        ]);

        $this->assertSame(1, $failedExit);
        $failed = $this->decodeOutput();
        $this->assertFalse($failed['ok']);
        $this->assertSame('failed', $failed['status']);
        $this->assertSame('LLM_UNAVAILABLE: LLM_PROVIDER_ERROR', $failed['error']);
        $this->assertNull($failed['output']);
        $this->assertGreaterThan(0, $failed['agent_run_id']);
    }

    public function test_agents_run_rejects_missing_or_invalid_options(): void
    {
        $this->installAgentDefinition($this->tenant->id, 'G1');

        $cases = [
            [['--agent' => 'G1', '--json' => true], 'TENANT_REQUIRED'],
            [['--tenant' => 'NO_SUCH_TENANT', '--agent' => 'G1', '--json' => true], 'TENANT_REQUIRED'],
            [['--tenant' => (string) $this->tenant->id, '--json' => true], 'AGENT_REQUIRED'],
            [['--tenant' => (string) $this->tenant->id, '--agent' => 'G1', '--trigger' => 'qa', '--json' => true], 'AGENT_INVALID_TRIGGER'],
            [['--tenant' => (string) $this->tenant->id, '--agent' => 'MISSING', '--json' => true], 'AGENT_NOT_FOUND'],
            [['--tenant' => (string) $this->tenant->id, '--agent' => '../bad', '--json' => true], 'AGENT_NOT_FOUND'],
        ];

        foreach ($cases as [$options, $errorCode]) {
            $exit = Artisan::call('agents:run', $options);
            $this->assertSame(1, $exit, "Expected failure for {$errorCode}");
            $payload = $this->decodeOutput();
            $this->assertFalse($payload['ok']);
            $this->assertSame($errorCode, $payload['error_code']);
            $this->assertIsString($payload['message']);
        }

        $exit = Artisan::call('agents:run', ['--tenant' => (string) $this->tenant->id]);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('[AGENT_REQUIRED]', Artisan::output());
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeOutput(): array
    {
        $decoded = json_decode(trim(Artisan::output()), true);
        $this->assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}
