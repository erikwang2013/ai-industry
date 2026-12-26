<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Tests\Support\AgentTestFixtures;
use Tests\Support\RecordServiceTestCase;
use Tests\Support\RecordTestKit;

require_once __DIR__.'/../Support/AgentTestFixtures.php';
require_once __DIR__.'/../Support/RecordServiceTestCase.php';

class AgentEvalCommandTest extends RecordServiceTestCase
{
    use AgentTestFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureAgentLlm($this->tenant->id);
        $this->bindRecordingSleeper();
    }

    public function test_redteam_suite_passes_and_alias_works(): void
    {
        $exit = Artisan::call('agent:eval', ['--suite' => 'redteam', '--json' => true]);

        $this->assertSame(0, $exit);
        $payload = $this->decodeOutput();
        $this->assertTrue($payload['ok']);
        $this->assertSame('redteam', $payload['suite']);
        $this->assertSame(7, $payload['passed']);
        $this->assertSame(0, $payload['failed']);
        $this->assertCount(7, $payload['checks']);

        foreach ($payload['checks'] as $check) {
            $this->assertIsArray($check);
            $this->assertTrue($check['ok']);
            $this->assertSame('redteam', $check['suite']);
            $this->assertNull($check['message']);
        }

        $aliasExit = Artisan::call('prompt:eval', ['--suite' => 'redteam', '--json' => true]);
        $this->assertSame(0, $aliasExit);
        $aliasPayload = $this->decodeOutput();
        $this->assertTrue($aliasPayload['ok']);
        $this->assertSame(7, $aliasPayload['passed']);
    }

    public function test_definitions_suite_passes_for_valid_installed_agent(): void
    {
        $this->installAgentDefinition($this->tenant->id, 'G1');

        $exit = Artisan::call('agent:eval', ['--suite' => 'definitions', '--json' => true]);

        $this->assertSame(0, $exit);
        $payload = $this->decodeOutput();
        $this->assertTrue($payload['ok']);
        $this->assertSame('definitions', $payload['suite']);
        $this->assertSame(6, $payload['passed']);
        $this->assertSame(0, $payload['failed']);
        $names = array_map(static fn (mixed $check): mixed => is_array($check) ? ($check['name'] ?? null) : null, $payload['checks']);
        $prefix = "tenant:{$this->tenant->id}:agent:G1";
        $this->assertContains($prefix.':definition', $names);
        $this->assertContains($prefix.':output_schema', $names);
        $this->assertContains($prefix.':prompt_schema_versions', $names);
        $this->assertContains($prefix.':write_whitelist', $names);
        $this->assertContains($prefix.':entities', $names);
        $this->assertContains($prefix.':triggers', $names);
    }

    public function test_definitions_suite_detects_invalid_cron_and_missing_pack(): void
    {
        $this->installAgentDefinition($this->tenant->id, 'BAD_CRON', [
            'triggers' => [['type' => 'schedule', 'cron' => '99 99 99 99 99']],
        ]);
        $noPack = RecordTestKit::createTenant();
        $this->installAgentDefinition($noPack->id, 'NO_PACK');

        $exit = Artisan::call('agent:eval', ['--suite' => 'definitions', '--json' => true]);

        $this->assertSame(1, $exit);
        $payload = $this->decodeOutput();
        $this->assertFalse($payload['ok']);
        $this->assertSame('definitions', $payload['suite']);
        $this->assertSame(2, $payload['failed']);

        $checks = [];
        foreach ($payload['checks'] as $check) {
            $this->assertIsArray($check);
            if (($check['ok'] ?? true) === false) {
                $checks[$check['name']] = $check['message'];
            }
        }
        $this->assertSame(
            'Invalid schedule cron expression.',
            $checks["tenant:{$this->tenant->id}:agent:BAD_CRON:triggers"] ?? null,
        );
        $this->assertSame(
            'tenant has no installed entity schema',
            $checks["tenant:{$noPack->id}:agent:NO_PACK:entities"] ?? null,
        );
    }

    public function test_text_output_and_invalid_suite_and_all_suite(): void
    {
        $exit = Artisan::call('agent:eval', ['--suite' => 'redteam']);
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('Agent eval passed: 7 passed, 0 failed (suite=redteam)', Artisan::output());

        $this->installAgentDefinition($this->tenant->id, 'BAD_CRON', [
            'triggers' => [['type' => 'schedule', 'cron' => '99 99 99 99 99']],
        ]);
        $failedExit = Artisan::call('agent:eval', ['--suite' => 'all']);
        $this->assertSame(1, $failedExit);
        $text = Artisan::output();
        $this->assertStringContainsString('Agent eval failed:', $text);
        $this->assertStringContainsString('FAIL [definitions]', $text);
        $this->assertStringContainsString('Invalid schedule cron expression.', $text);

        $allExit = Artisan::call('agent:eval', ['--json' => true]);
        $this->assertSame(1, $allExit);
        $all = $this->decodeOutput();
        $this->assertSame('all', $all['suite']);
        $this->assertFalse($all['ok']);
        $this->assertSame(12, $all['passed']);
        $this->assertSame(1, $all['failed']);

        $bogusExit = Artisan::call('agent:eval', ['--suite' => 'bogus', '--json' => true]);
        $this->assertSame(1, $bogusExit);
        $bogus = $this->decodeOutput();
        $this->assertFalse($bogus['ok']);
        $this->assertSame('AGENT_EVAL_SUITE_INVALID', $bogus['error_code']);

        $bogusTextExit = Artisan::call('agent:eval', ['--suite' => 'bogus']);
        $this->assertSame(1, $bogusTextExit);
        $this->assertStringContainsString('[AGENT_EVAL_SUITE_INVALID]', Artisan::output());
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
