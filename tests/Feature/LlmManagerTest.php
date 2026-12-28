<?php

namespace Tests\Feature;

use App\Domain\Config\ConfigService;
use App\Domain\Llm\LlmConfigService;
use App\Domain\Llm\LlmException;
use App\Domain\Llm\LlmManager;
use App\Domain\Llm\LlmResponse;
use App\Models\SysTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\Support\RbacFixtures;
use Tests\TestCase;

class LlmManagerTest extends TestCase
{
    use RbacFixtures;
    use RefreshDatabase;

    private LlmManager $manager;

    private LlmConfigService $llm;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->manager = $this->app->make(LlmManager::class);
        $this->llm = $this->app->make(LlmConfigService::class);
    }

    public function test_openai_chat_sends_expected_request_and_maps_response(): void
    {
        $tenant = $this->configure('openai', ['api_key' => 'sk-openai-test-1234']);
        Http::fake([
            'https://api.openai.com/v1/chat/completions' => Http::response([
                'id' => 'chatcmpl-1',
                'model' => 'gpt-4o-2026',
                'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => 'Hi there']]],
                'usage' => ['prompt_tokens' => 7, 'completion_tokens' => 3, 'total_tokens' => 10],
            ], 200),
        ]);

        $response = $this->manager->chat($tenant->id, [
            ['role' => 'system', 'content' => 'Be brief'],
            ['role' => 'user', 'content' => 'Hello'],
        ], ['temperature' => 0.4, 'max_tokens' => 64, 'model' => 'gpt-4o-mini']);

        $this->assertInstanceOf(LlmResponse::class, $response);
        $this->assertSame('openai', $response->provider);
        $this->assertSame('openai', $response->protocol);
        $this->assertSame('gpt-4o-2026', $response->model);
        $this->assertSame('Hi there', $response->content);
        $this->assertSame(['prompt_tokens' => 7, 'completion_tokens' => 3, 'total_tokens' => 10], $response->usage);
        $this->assertSame([
            'provider' => 'openai',
            'protocol' => 'openai',
            'model' => 'gpt-4o-2026',
            'content' => 'Hi there',
            'usage' => ['prompt_tokens' => 7, 'completion_tokens' => 3, 'total_tokens' => 10],
        ], $response->toArray());

        Http::assertSent(function (HttpRequest $request): bool {
            $body = $this->body($request);

            return $request->method() === 'POST'
                && $request->url() === 'https://api.openai.com/v1/chat/completions'
                && $request->hasHeader('Authorization', 'Bearer sk-openai-test-1234')
                && $request->hasHeader('Content-Type', 'application/json')
                && $body['model'] === 'gpt-4o-mini'
                && $body['stream'] === false
                && $body['max_tokens'] === 64
                && (float) $body['temperature'] === 0.4
                && $body['messages'] === [
                    ['role' => 'system', 'content' => 'Be brief'],
                    ['role' => 'user', 'content' => 'Hello'],
                ];
        });
    }

    public function test_openai_client_handles_full_url_parts_content_and_model_fallback(): void
    {
        $tenant = $this->configure('gw', [
            'protocol' => 'openai',
            'base_url' => 'https://gw.example/api/chat/completions',
            'model' => 'my-model',
            'api_key' => 'sk-gw-secret-1234',
        ]);
        Http::fake([
            'https://gw.example/api/chat/completions' => Http::response([
                'choices' => [['message' => ['content' => [
                    ['type' => 'text', 'text' => 'A'],
                    ['type' => 'text', 'text' => 'B'],
                ]]]],
                'usage' => ['prompt_tokens' => 2, 'completion_tokens' => 3],
            ], 200),
        ]);

        $response = $this->manager->chat($tenant->id, [['role' => 'user', 'content' => 'Hi']]);

        $this->assertSame('gw', $response->provider);
        $this->assertSame('openai', $response->protocol);
        $this->assertSame('my-model', $response->model);
        $this->assertSame('AB', $response->content);
        $this->assertSame(['prompt_tokens' => 2, 'completion_tokens' => 3, 'total_tokens' => 5], $response->usage);
        Http::assertSent(fn (HttpRequest $request): bool => $request->url() === 'https://gw.example/api/chat/completions'
            && $this->body($request)['max_tokens'] === 1024
            && ! array_key_exists('temperature', $this->body($request)));
    }

    public function test_anthropic_chat_maps_system_messages_headers_url_and_usage(): void
    {
        $tenant = $this->configure('anthropic', ['api_key' => 'sk-ant-test-1234']);
        $this->llm->saveConfig($tenant->id, ['providers' => ['claude_proxy' => [
            'protocol' => 'anthropic',
            'base_url' => 'https://proxy.example/v1',
            'model' => 'claude-proxy',
            'api_key' => 'sk-proxy-1234',
        ]]]);
        $anthropicBody = [
            'model' => 'claude-sonnet-5-2026',
            'content' => [
                ['type' => 'text', 'text' => 'Part 1 '],
                ['type' => 'tool_use', 'id' => 'toolu_1'],
                ['type' => 'text', 'text' => 'Part 2'],
            ],
            'usage' => ['input_tokens' => 11, 'output_tokens' => 5],
        ];
        Http::fake([
            'https://api.anthropic.com/v1/messages' => Http::response($anthropicBody, 200),
            'https://proxy.example/v1/messages' => Http::response(array_merge($anthropicBody, ['model' => 'claude-proxy']), 200),
        ]);

        $response = $this->manager->chat($tenant->id, [
            ['role' => 'system', 'content' => 'S1'],
            ['role' => 'user', 'content' => 'U1'],
            ['role' => 'assistant', 'content' => 'A1'],
            ['role' => 'system', 'content' => 'S2'],
        ], ['system' => 'S3', 'temperature' => 0.2, 'max_tokens' => 128, 'model' => 'claude-sonnet-5']);

        $this->assertSame('anthropic', $response->provider);
        $this->assertSame('anthropic', $response->protocol);
        $this->assertSame('claude-sonnet-5-2026', $response->model);
        $this->assertSame('Part 1 Part 2', $response->content);
        $this->assertSame(['prompt_tokens' => 11, 'completion_tokens' => 5, 'total_tokens' => 16], $response->usage);

        Http::assertSent(function (HttpRequest $request): bool {
            $body = $this->body($request);

            return $request->url() === 'https://api.anthropic.com/v1/messages'
                && $request->hasHeader('x-api-key', 'sk-ant-test-1234')
                && $request->hasHeader('anthropic-version', '2023-06-01')
                && $request->hasHeader('content-type', 'application/json')
                && $body['model'] === 'claude-sonnet-5'
                && $body['max_tokens'] === 128
                && (float) $body['temperature'] === 0.2
                && $body['system'] === "S3\n\nS1\n\nS2"
                && $body['messages'] === [
                    ['role' => 'user', 'content' => 'U1'],
                    ['role' => 'assistant', 'content' => 'A1'],
                ];
        });

        $proxy = $this->manager->chat($tenant->id, [['role' => 'user', 'content' => 'Hi']], [], 'claude_proxy');
        $this->assertSame('claude-proxy', $proxy->model);
        Http::assertSent(fn (HttpRequest $request): bool => $request->url() === 'https://proxy.example/v1/messages'
            && $request->hasHeader('x-api-key', 'sk-proxy-1234'));
    }

    public function test_gemini_chat_maps_contents_system_instruction_and_usage(): void
    {
        $tenant = $this->configure('gemini', ['api_key' => 'sk-gem-test-1234']);
        $this->llm->saveConfig($tenant->id, ['providers' => [
            'gem_v1' => [
                'protocol' => 'gemini',
                'base_url' => 'https://gem2.example/v1',
                'model' => 'm1',
                'api_key' => 'sk-gem-v1-1234',
            ],
            'gem_encoded' => [
                'protocol' => 'gemini',
                'base_url' => 'https://gem.example/v1beta',
                'model' => 'tuned/abc',
                'api_key' => 'sk-gem-enc-1234',
            ],
        ]]);
        $geminiBody = [
            'candidates' => [['content' => ['parts' => [['text' => 'Gem'], ['text' => 'ini']], 'role' => 'model']]],
            'usageMetadata' => ['promptTokenCount' => 9, 'candidatesTokenCount' => 4, 'totalTokenCount' => 13],
            'modelVersion' => 'gemini-2.5-flash-001',
        ];
        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent' => Http::response($geminiBody, 200),
            'https://gem2.example/v1/models/m1:generateContent' => Http::response($geminiBody, 200),
            'https://gem.example/v1beta/models/tuned%2Fabc:generateContent' => Http::response($geminiBody, 200),
        ]);

        $response = $this->manager->chat($tenant->id, [
            ['role' => 'system', 'content' => 'Sys'],
            ['role' => 'user', 'content' => 'Hi'],
            ['role' => 'assistant', 'content' => 'Yo'],
            ['role' => 'user', 'content' => 'Again'],
        ], ['temperature' => 0.7]);

        $this->assertSame('gemini', $response->provider);
        $this->assertSame('gemini', $response->protocol);
        $this->assertSame('gemini-2.5-flash-001', $response->model);
        $this->assertSame('Gemini', $response->content);
        $this->assertSame(['prompt_tokens' => 9, 'completion_tokens' => 4, 'total_tokens' => 13], $response->usage);

        Http::assertSent(function (HttpRequest $request): bool {
            $body = $this->body($request);

            return str_starts_with($request->url(), 'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent')
                && ! str_contains($request->url(), 'sk-gem-test-1234')
                && ! str_contains($request->url(), 'key=')
                && $request->hasHeader('x-goog-api-key', 'sk-gem-test-1234')
                && $request->hasHeader('Content-Type', 'application/json')
                && $body['contents'] === [
                    ['role' => 'user', 'parts' => [['text' => 'Hi']]],
                    ['role' => 'model', 'parts' => [['text' => 'Yo']]],
                    ['role' => 'user', 'parts' => [['text' => 'Again']]],
                ]
                && $body['systemInstruction'] === ['parts' => [['text' => 'Sys']]]
                && $body['generationConfig'] === ['maxOutputTokens' => 1024, 'temperature' => 0.7];
        });

        $v1 = $this->manager->chat($tenant->id, [['role' => 'user', 'content' => 'Hi']], [], 'gem_v1');
        $this->assertSame('gem_v1', $v1->provider);
        Http::assertSent(fn (HttpRequest $request): bool => $request->url() === 'https://gem2.example/v1/models/m1:generateContent');

        $encoded = $this->manager->chat($tenant->id, [['role' => 'user', 'content' => 'Hi']], [], 'gem_encoded');
        $this->assertSame('gem_encoded', $encoded->provider);
        Http::assertSent(fn (HttpRequest $request): bool => $request->url() === 'https://gem.example/v1beta/models/tuned%2Fabc:generateContent');
    }

    public function test_provider_http_errors_redact_keys_truncate_and_reject_invalid_responses(): void
    {
        $tenant = $this->configure('openai', ['api_key' => 'sk-supersecret-9876']);
        $secret = 'sk-supersecret-9876';
        Http::fake([
            '*' => Http::sequence()
                ->push(['error' => ['message' => "Incorrect API key provided: {$secret}. ".str_repeat('x', 400)]], 401)
                ->push('gateway failure', 500)
                ->push('not-json', 200)
                ->push(['choices' => []], 200),
        ]);
        $messages = [['role' => 'user', 'content' => 'Hi']];

        $first = $this->expectLlmError(fn () => $this->manager->chat($tenant->id, $messages), 'LLM_PROVIDER_ERROR', 502);
        $this->assertStringContainsString('HTTP 401', $first->getMessage());
        $this->assertStringNotContainsString('[REDACTED]', $first->getMessage());
        $this->assertStringNotContainsString('Incorrect API key', $first->getMessage());
        $this->assertStringNotContainsString($secret, $first->getMessage());
        $this->assertLessThan(360, strlen($first->getMessage()));

        $second = $this->expectLlmError(fn () => $this->manager->chat($tenant->id, $messages), 'LLM_PROVIDER_ERROR', 502);
        $this->assertStringNotContainsString('gateway failure', $second->getMessage());
        $this->assertStringContainsString('HTTP 500', $second->getMessage());

        $this->expectLlmError(fn () => $this->manager->chat($tenant->id, $messages), 'LLM_INVALID_RESPONSE', 502);
        $this->expectLlmError(fn () => $this->manager->chat($tenant->id, $messages), 'LLM_INVALID_RESPONSE', 502);
    }

    public function test_unreachable_and_malformed_protocol_responses_are_reported(): void
    {
        $tenant = $this->configure('openai', ['api_key' => 'sk-unreachable-secret-1111']);
        Http::fakeSequence()
            ->pushFailedConnection()
            ->push(['content' => [['type' => 'tool_use', 'id' => 'x']]], 200)
            ->push(['candidates' => [['content' => ['parts' => [['text' => '']]]]]], 200);

        $unreachable = $this->expectLlmError(
            fn () => $this->manager->chat($tenant->id, [['role' => 'user', 'content' => 'Hi']]),
            'LLM_PROVIDER_UNREACHABLE',
            502,
        );
        $this->assertStringContainsString('openai', $unreachable->getMessage());
        $this->assertStringNotContainsString('sk-unreachable-secret-1111', $unreachable->getMessage());

        $this->llm->saveConfig($tenant->id, ['providers' => [
            'anthropic' => ['api_key' => 'sk-ant-1111'],
            'gemini' => ['api_key' => 'sk-gem-1111'],
        ]]);

        $this->expectLlmError(fn () => $this->manager->chat(
            $tenant->id,
            [['role' => 'user', 'content' => 'Hi']],
            [],
            'anthropic',
        ), 'LLM_INVALID_RESPONSE', 502);
        $this->expectLlmError(fn () => $this->manager->chat(
            $tenant->id,
            [['role' => 'user', 'content' => 'Hi']],
            [],
            'gemini',
        ), 'LLM_INVALID_RESPONSE', 502);

    }

    public function test_anthropic_and_gemini_require_a_non_system_message_without_http(): void
    {
        $tenant = $this->configure('openai', ['api_key' => 'sk-onlysys-1234']);
        $this->llm->saveConfig($tenant->id, ['providers' => [
            'anthropic' => ['api_key' => 'sk-ant-1234'],
            'gemini' => ['api_key' => 'sk-gem-1234'],
        ]]);
        Http::fake();

        foreach (['anthropic', 'gemini'] as $provider) {
            $error = $this->expectLlmError(fn () => $this->manager->chat(
                $tenant->id,
                [['role' => 'system', 'content' => 'Only system']],
                [],
                $provider,
            ), 'LLM_INVALID_REQUEST');
            $this->assertArrayHasKey('messages', $error->errors);
        }

        Http::assertNothingSent();
    }

    public function test_chat_validates_messages_and_options_before_http(): void
    {
        $tenant = $this->configure('openai', ['api_key' => 'sk-validate-1234']);
        Http::fake();
        $ok = [['role' => 'user', 'content' => 'Hi']];
        $invalidMessages = [
            [],
            ['hi'],
            ['first' => ['role' => 'user', 'content' => 'Hi']],
            [['role' => 'tool', 'content' => 'x']],
            [['role' => 'user', 'content' => '   ']],
            [['role' => 'user']],
        ];

        foreach ($invalidMessages as $messages) {
            $error = $this->expectLlmError(fn () => $this->manager->chat($tenant->id, $messages), 'LLM_INVALID_REQUEST');
            $this->assertNotEmpty($error->errors);

            foreach (array_keys($error->errors) as $field) {
                $this->assertStringStartsWith('messages', (string) $field);
            }
        }

        $invalidOptions = [
            ['top_p' => 0.5],
            ['temperature' => 2.5],
            ['temperature' => -0.1],
            ['temperature' => 'hot'],
            ['max_tokens' => 0],
            ['max_tokens' => 32769],
            ['max_tokens' => 1.5],
            ['timeout_seconds' => 0],
            ['timeout_seconds' => 121],
            ['timeout_seconds' => '10'],
            ['model' => ''],
            ['model' => str_repeat('m', 129)],
            ['system' => 123],
        ];

        foreach ($invalidOptions as $options) {
            $key = (string) array_key_first($options);
            $error = $this->expectLlmError(fn () => $this->manager->chat($tenant->id, $ok, $options), 'LLM_INVALID_REQUEST');
            $this->assertArrayHasKey($key, $error->errors);
        }

        Http::assertNothingSent();
    }

    public function test_resolve_errors_propagate_through_chat(): void
    {
        $empty = $this->makeTenant();
        Http::fake();
        $messages = [['role' => 'user', 'content' => 'Hi']];

        $this->expectLlmError(fn () => $this->manager->chat($empty->id, $messages), 'LLM_NOT_CONFIGURED');

        $tenant = $this->configure('openai', ['api_key' => 'sk-resolve-1234', 'enabled' => false]);
        $this->expectLlmError(fn () => $this->manager->chat($tenant->id, $messages, [], 'openai'), 'LLM_PROVIDER_DISABLED');
        $this->expectLlmError(fn () => $this->manager->chat($tenant->id, $messages, [], 'moonshot'), 'LLM_PROVIDER_NOT_CONFIGURED');

        $this->app->make(ConfigService::class)->set($tenant->id, 'tenant', null, 'llm.providers', [
            'openai' => [
                'protocol' => 'openai',
                'base_url' => 'https://api.openai.com/v1',
                'model' => 'gpt-4o',
                'enabled' => true,
            ],
        ]);
        $this->expectLlmError(fn () => $this->manager->chat($tenant->id, $messages, [], 'openai'), 'LLM_API_KEY_MISSING');
        Http::assertNothingSent();
    }

    public function test_test_helper_pings_provider_and_reports_usage_and_latency(): void
    {
        $tenant = $this->configure('openai', ['api_key' => 'sk-ping-secret-1234']);
        $this->llm->saveConfig($tenant->id, ['providers' => ['ollama' => ['model' => 'llama3.1']]]);
        $payload = [
            'model' => 'gpt-4o-2026',
            'choices' => [['message' => ['content' => 'pong']]],
            'usage' => ['prompt_tokens' => 3, 'completion_tokens' => 1, 'total_tokens' => 4],
        ];
        Http::fake(['*' => Http::sequence()
            ->push($payload, 200)
            ->push($payload, 200)
            ->push(['error' => ['message' => 'boom']], 500)]);

        $result = $this->manager->test($tenant->id);

        $this->assertTrue($result['ok']);
        $this->assertSame('openai', $result['provider']);
        $this->assertSame('openai', $result['protocol']);
        $this->assertSame('gpt-4o-2026', $result['model']);
        $this->assertSame('pong', $result['content']);
        $this->assertSame(['prompt_tokens' => 3, 'completion_tokens' => 1, 'total_tokens' => 4], $result['usage']);
        $this->assertGreaterThanOrEqual(0, $result['latency_ms']);
        Http::assertSent(fn (HttpRequest $request): bool => $request->url() === 'https://api.openai.com/v1/chat/completions'
            && $this->body($request)['max_tokens'] === 16
            && $this->body($request)['messages'] === [['role' => 'user', 'content' => 'ping']]);

        $local = $this->manager->test($tenant->id, 'ollama');
        $this->assertSame('ollama', $local['provider']);
        Http::assertSent(fn (HttpRequest $request): bool => $request->url() === 'http://localhost:11434/v1/chat/completions'
            && ! $request->hasHeader('Authorization'));

        $this->expectLlmError(fn () => $this->manager->test($tenant->id), 'LLM_PROVIDER_ERROR', 502);
    }

    public function test_system_option_is_prepended_for_openai_messages(): void
    {
        $tenant = $this->configure('openai', ['api_key' => 'sk-sys-secret-1234']);
        Http::fake(['*' => Http::response([
            'choices' => [['message' => ['content' => 'ok']]],
        ], 200)]);

        $this->manager->chat($tenant->id, [['role' => 'user', 'content' => 'Hi']], ['system' => 'Guardrails']);

        Http::assertSent(fn (HttpRequest $request): bool => $this->body($request)['messages'] === [
            ['role' => 'system', 'content' => 'Guardrails'],
            ['role' => 'user', 'content' => 'Hi'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private function configure(string $providerId, array $entry): SysTenant
    {
        $tenant = $this->makeTenant();
        $payload = ['providers' => [$providerId => $entry]];
        if (($entry['enabled'] ?? true) !== false) {
            $payload['default_provider'] = $providerId;
        }
        $this->llm->saveConfig($tenant->id, $payload);

        return $tenant;
    }

    /**
     * @return array<string, mixed>
     */
    private function body(HttpRequest $request): array
    {
        $decoded = json_decode($request->body(), true);
        $this->assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private function expectLlmError(callable $callback, string $code, int $status = 422): LlmException
    {
        try {
            $callback();
        } catch (LlmException $exception) {
            $this->assertSame($code, $exception->errorCode);
            $this->assertSame($status, $exception->httpStatus);

            return $exception;
        }

        $this->fail("Expected LlmException {$code}.");
    }
}
