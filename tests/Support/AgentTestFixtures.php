<?php

namespace Tests\Support;

use App\Domain\Agent\AgentSleeper;
use App\Domain\Llm\LlmConfigService;
use App\Models\PackInstalledDefinition;
use App\Models\SysUser;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;

require_once __DIR__.'/RecordingAgentSleeper.php';

/**
 * Shared fixtures for Agent/Prompt/QA tests: installs agent definitions into
 * B4, configures the OpenAI provider with Http::fake and records LLM requests.
 */
trait AgentTestFixtures
{
    /** @var list<array<string, mixed>> */
    protected array $llmRequests = [];

    protected RecordingAgentSleeper $sleeper;

    /** @var list<string> */
    private array $llmQueue = [];

    /** @var array<string, int> */
    private array $llmUsage = [];

    private ?int $llmFailureStatus = null;

    private bool $llmFakeInstalled = false;

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function installAgentDefinition(int $tenantId, string $code, array $overrides = []): PackInstalledDefinition
    {
        $body = array_merge([
            'code' => $code,
            'name' => 'Agent '.$code,
            'enabled' => true,
            'triggers' => [['type' => 'manual']],
            'qa_roles' => ['QA_VIEWER'],
            'read_entities' => ['demo_item'],
            'write_tools' => [],
            'write_fields' => [],
            'human_gate' => [],
            'prompt' => 'Answer from tool evidence for agent '.$code.'.',
            'output_schema' => [
                'type' => 'object',
                'properties' => [
                    'summary' => ['type' => 'string'],
                ],
                'required' => ['summary'],
            ],
        ], $overrides);

        return PackInstalledDefinition::create([
            'tenant_id' => $tenantId,
            'pack_id' => 'DEMO',
            'pack_version' => '1.0.0',
            'def_type' => 'agent',
            'code' => $code,
            'body_json' => $body,
            'checksum' => hash('sha256', (string) json_encode($body)),
        ]);
    }

    protected function configureAgentLlm(int $tenantId): void
    {
        $this->app->make(LlmConfigService::class)->saveConfig($tenantId, [
            'default_provider' => 'openai',
            'providers' => [
                'openai' => [
                    'api_key' => 'sk-agent-test-1234',
                    'model' => 'gpt-agent-test',
                    'enabled' => true,
                ],
            ],
        ]);
    }

    /**
     * Queue fake successful OpenAI chat responses from assistant contents.
     *
     * @param  list<string>  $contents
     * @param  array<string, int>  $usage
     */
    protected function fakeLlmContents(array $contents, array $usage = []): void
    {
        $this->llmQueue = $contents;
        $this->llmUsage = array_merge(['prompt_tokens' => 10, 'completion_tokens' => 5, 'total_tokens' => 15], $usage);
        $this->llmFailureStatus = null;
        $this->llmRequests = [];
        $this->installLlmFake();
    }

    protected function fakeLlmFailure(int $status = 500): void
    {
        $this->llmQueue = [];
        $this->llmUsage = [];
        $this->llmFailureStatus = $status;
        $this->llmRequests = [];
        $this->installLlmFake();
    }

    private function installLlmFake(): void
    {
        if ($this->llmFakeInstalled) {
            return;
        }

        $this->llmFakeInstalled = true;
        Http::preventStrayRequests();

        Http::fake(function (HttpRequest $request) {
            $decoded = json_decode($request->body(), true);
            /** @var array<string, mixed> $body */
            $body = is_array($decoded) ? $decoded : [];
            $this->llmRequests[] = $body;

            if ($this->llmFailureStatus !== null) {
                return Http::response(['error' => ['message' => 'provider temporarily unavailable']], $this->llmFailureStatus);
            }

            $content = array_shift($this->llmQueue);

            if (! is_string($content)) {
                return Http::response(['error' => ['message' => 'fake queue exhausted']], 500);
            }

            return Http::response([
                'id' => 'chatcmpl-agent-test',
                'model' => 'gpt-agent-test-2026',
                'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => $content]]],
                'usage' => $this->llmUsage,
            ], 200);
        });
    }

    protected function bindRecordingSleeper(): void
    {
        $this->sleeper = new RecordingAgentSleeper;
        $this->app->instance(AgentSleeper::class, $this->sleeper);
    }

    protected function asAgentUser(SysUser $user): self
    {
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('agent-test')->plainTextToken);
    }

    /**
     * @param  array<string, mixed>  $request
     * @return list<array<string, mixed>>
     */
    protected function requestMessages(array $request): array
    {
        $messages = $request['messages'] ?? [];

        if (! is_array($messages)) {
            return [];
        }

        $result = [];

        foreach ($messages as $message) {
            if (is_array($message)) {
                $result[] = $message;
            }
        }

        return $result;
    }
}
