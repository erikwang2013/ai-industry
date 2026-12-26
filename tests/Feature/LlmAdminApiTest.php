<?php

namespace Tests\Feature;

use App\Domain\Llm\LlmConfigService;
use App\Models\OperationLog;
use App\Models\SysConfig;
use App\Models\SysTenant;
use App\Models\SysUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\Support\RbacFixtures;
use Tests\TestCase;

class LlmAdminApiTest extends TestCase
{
    use RbacFixtures;
    use RefreshDatabase;

    private LlmConfigService $llm;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->llm = $this->app->make(LlmConfigService::class);
    }

    public function test_llm_endpoints_require_authentication(): void
    {
        $this->getJson('/api/v1/admin/llm/providers')
            ->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
        $this->getJson('/api/v1/admin/llm/config')
            ->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
        $this->putJson('/api/v1/admin/llm/config', ['providers' => []])
            ->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
        $this->postJson('/api/v1/admin/llm/test', [])
            ->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
        $this->postJson('/api/v1/llm/chat', ['messages' => [['role' => 'user', 'content' => 'Hi']]])
            ->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
    }

    public function test_rbac_guards_admin_routes_and_chat_with_denied_audit(): void
    {
        $tenant = $this->makeTenant();
        $admin = $this->admin($tenant);
        $executive = $this->executive($tenant);
        $operator = $this->operator($tenant);

        $this->asUser($executive)->getJson('/api/v1/admin/llm/providers')
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asUser($operator)->getJson('/api/v1/admin/llm/config')
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asUser($operator)->putJson('/api/v1/admin/llm/config', ['providers' => []])
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asUser($operator)->postJson('/api/v1/admin/llm/test', [])
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
        $this->asUser($operator)->postJson('/api/v1/llm/chat', [
            'messages' => [['role' => 'user', 'content' => 'Hi']],
        ])->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');

        $this->asUser($admin)->getJson('/api/v1/admin/llm/providers')
            ->assertOk()->assertJsonPath('code', 0);
        $this->asUser($admin)->getJson('/api/v1/admin/llm/config')
            ->assertOk()->assertJsonPath('code', 0);

        $this->asUser($executive)->postJson('/api/v1/llm/chat', [
            'messages' => [['role' => 'user', 'content' => 'Hi']],
        ])->assertStatus(422)->assertJsonPath('code', 'LLM_NOT_CONFIGURED');

        $denied = OperationLog::query()->where('action', 'access')->where('result', 'denied')->get();
        $this->assertGreaterThanOrEqual(5, $denied->count());
        $this->assertTrue($denied->contains(fn (OperationLog $log): bool => $log->actor_id === $executive->id
            && is_array($log->after_json)
            && ($log->after_json['permission'] ?? null) === 'admin:config:read'));
        $this->assertTrue($denied->contains(fn (OperationLog $log): bool => $log->actor_id === $operator->id
            && is_array($log->after_json)
            && ($log->after_json['permission'] ?? null) === 'ai.ask'));
    }

    public function test_admin_can_list_providers_and_read_initial_config(): void
    {
        $tenant = $this->makeTenant();
        $admin = $this->admin($tenant);

        $providers = $this->asUser($admin)->getJson('/api/v1/admin/llm/providers');
        $providers->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.protocols', ['openai', 'anthropic', 'gemini'])
            ->assertJsonPath('data.providers.0.id', 'openai')
            ->assertJsonPath('data.providers.0.default_base_url', 'https://api.openai.com/v1')
            ->assertJsonPath('data.providers.20.id', 'custom')
            ->assertJsonCount(21, 'data.providers');

        $this->asUser($admin)->getJson('/api/v1/admin/llm/config')
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.default_provider', null)
            ->assertJsonPath('data.providers', [])
            ->assertJsonPath('data.defaults.timeout_seconds', 30)
            ->assertJsonPath('data.defaults.max_tokens', 1024);
    }

    public function test_put_config_encrypts_key_returns_masked_view_and_audits(): void
    {
        $tenant = $this->makeTenant();
        $admin = $this->admin($tenant);

        $response = $this->asUser($admin)->putJson('/api/v1/admin/llm/config', [
            'default_provider' => 'openai',
            'providers' => [
                'openai' => ['api_key' => 'sk-api-secret-1234', 'model' => 'gpt-4o-mini'],
                'deepseek' => ['api_key' => 'sk-ds-secret-5678'],
            ],
        ]);

        $response->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.default_provider', 'openai')
            ->assertJsonPath('data.providers.openai.protocol', 'openai')
            ->assertJsonPath('data.providers.openai.base_url', 'https://api.openai.com/v1')
            ->assertJsonPath('data.providers.openai.model', 'gpt-4o-mini')
            ->assertJsonPath('data.providers.openai.enabled', true)
            ->assertJsonPath('data.providers.openai.has_api_key', true)
            ->assertJsonPath('data.providers.openai.api_key_masked', '****1234')
            ->assertJsonPath('data.providers.openai.is_custom', false)
            ->assertJsonPath('data.providers.deepseek.base_url', 'https://api.deepseek.com/v1')
            ->assertJsonPath('data.providers.deepseek.model', 'deepseek-chat')
            ->assertJsonPath('data.providers.deepseek.api_key_masked', '****5678');

        $content = (string) $response->getContent();
        $this->assertStringNotContainsString('sk-api-secret-1234', $content);
        $this->assertStringNotContainsString('sk-ds-secret-5678', $content);
        $this->assertStringNotContainsString('enc:v1:', $content);

        $row = SysConfig::query()
            ->where('tenant_id', $tenant->id)
            ->where('config_key', 'llm.providers')
            ->firstOrFail();
        $stored = $row->value_json['openai']['api_key'] ?? null;
        $this->assertIsString($stored);
        $this->assertStringStartsWith('enc:v1:', $stored);
        $raw = $row->getRawOriginal('value_json');
        $this->assertIsString($raw);
        $this->assertStringContainsString('enc:v1:', $raw);
        $this->assertStringNotContainsString('sk-api-secret-1234', $raw);

        $logs = OperationLog::query()->where('action', 'config.set')->get();
        $this->assertGreaterThanOrEqual(2, $logs->count());

        foreach ($logs as $log) {
            $this->assertSame($admin->id, $log->actor_id);
            $payload = (string) json_encode([$log->before_json, $log->after_json]);
            $this->assertStringNotContainsString('sk-api-secret-1234', $payload);
            $this->assertStringNotContainsString('enc:v1:', $payload);
        }

        $this->asUser($admin)->getJson('/api/v1/admin/llm/config')
            ->assertOk()
            ->assertJsonPath('data.providers.openai.api_key_masked', '****1234')
            ->assertJsonPath('data.providers.deepseek.model', 'deepseek-chat');
    }

    public function test_put_config_merge_validation_and_disable_rules(): void
    {
        $tenant = $this->makeTenant();
        $admin = $this->admin($tenant);

        $missingKey = $this->asUser($admin)->putJson('/api/v1/admin/llm/config', [
            'providers' => ['openai' => ['model' => 'gpt-4o']],
        ])->assertStatus(422)->assertJsonPath('code', 'LLM_API_KEY_REQUIRED');
        $errors = $missingKey->json('errors');
        $this->assertIsArray($errors);
        $this->assertArrayHasKey('providers.openai.api_key', $errors);

        $badDefault = $this->asUser($admin)->putJson('/api/v1/admin/llm/config', [
            'default_provider' => 'openai',
        ])->assertStatus(422)->assertJsonPath('code', 'LLM_CONFIG_INVALID');
        $errors = $badDefault->json('errors');
        $this->assertIsArray($errors);
        $this->assertArrayHasKey('default_provider', $errors);

        $this->asUser($admin)->putJson('/api/v1/admin/llm/config', [
            'providers' => 'bad',
        ])->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_FAILED');

        $this->asUser($admin)->putJson('/api/v1/admin/llm/config', [
            'providers' => ['openai' => ['protocol' => 'grpc', 'api_key' => 'sk-x-1234']],
        ])->assertStatus(422)->assertJsonPath('code', 'LLM_CONFIG_INVALID');

        $this->asUser($admin)->putJson('/api/v1/admin/llm/config', [
            'default_provider' => 'openai',
            'providers' => ['openai' => ['api_key' => 'sk-api-secret-1234']],
        ])->assertOk();

        $this->asUser($admin)->putJson('/api/v1/admin/llm/config', [
            'providers' => [
                'deepseek' => ['api_key' => 'sk-ds-secret-5678'],
                'openai' => ['model' => 'gpt-4o-mini'],
            ],
        ])->assertOk()
            ->assertJsonPath('data.default_provider', 'openai')
            ->assertJsonPath('data.providers.openai.api_key_masked', '****1234')
            ->assertJsonPath('data.providers.openai.model', 'gpt-4o-mini')
            ->assertJsonPath('data.providers.deepseek.api_key_masked', '****5678');

        $this->asUser($admin)->putJson('/api/v1/admin/llm/config', [
            'providers' => ['openai' => ['enabled' => false]],
        ])->assertStatus(422)->assertJsonPath('code', 'LLM_CONFIG_INVALID');

        $this->asUser($admin)->putJson('/api/v1/admin/llm/config', [
            'default_provider' => null,
            'providers' => ['openai' => ['enabled' => false]],
        ])->assertOk()
            ->assertJsonPath('data.default_provider', null)
            ->assertJsonPath('data.providers.openai.enabled', false)
            ->assertJsonPath('data.providers.openai.has_api_key', true);
    }

    public function test_admin_test_endpoint_success_failure_and_audit(): void
    {
        $tenant = $this->makeTenant();
        $admin = $this->admin($tenant);
        $this->llm->saveConfig($tenant->id, [
            'default_provider' => 'openai',
            'providers' => ['openai' => ['api_key' => 'sk-ping-secret-1234']],
        ]);
        Http::fake(['*' => Http::sequence()
            ->push([
                'model' => 'gpt-4o-2026',
                'choices' => [['message' => ['content' => 'pong']]],
                'usage' => ['prompt_tokens' => 3, 'completion_tokens' => 1, 'total_tokens' => 4],
            ], 200)
            ->push(['error' => ['message' => 'bad key sk-ping-secret-1234']], 500)]);

        $response = $this->asUser($admin)->postJson('/api/v1/admin/llm/test', []);

        $response->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.ok', true)
            ->assertJsonPath('data.provider', 'openai')
            ->assertJsonPath('data.protocol', 'openai')
            ->assertJsonPath('data.model', 'gpt-4o-2026')
            ->assertJsonPath('data.content', 'pong')
            ->assertJsonPath('data.usage', ['prompt_tokens' => 3, 'completion_tokens' => 1, 'total_tokens' => 4]);
        $this->assertIsInt($response->json('data.latency_ms'));
        $this->assertStringNotContainsString('sk-ping-secret-1234', (string) $response->getContent());
        Http::assertSent(fn (HttpRequest $request): bool => $request->hasHeader('Authorization', 'Bearer sk-ping-secret-1234'));

        $successLog = OperationLog::query()->where('action', 'llm.test')->where('result', 'success')->firstOrFail();
        $this->assertSame('llm', $successLog->object_type);
        $this->assertSame($tenant->id, $successLog->tenant_id);
        $this->assertIsArray($successLog->after_json);
        $this->assertSame('openai', $successLog->after_json['provider'] ?? null);
        $this->assertSame('gpt-4o-2026', $successLog->after_json['model'] ?? null);
        $this->assertArrayHasKey('usage', $successLog->after_json);
        $this->assertArrayHasKey('latency_ms', $successLog->after_json);
        $this->assertStringNotContainsString('pong', (string) json_encode($successLog->after_json));

        $failure = $this->asUser($admin)->postJson('/api/v1/admin/llm/test', ['provider' => 'openai']);
        $failure->assertStatus(502)->assertJsonPath('code', 'LLM_PROVIDER_ERROR');
        $this->assertStringNotContainsString('sk-ping-secret-1234', (string) $failure->getContent());

        $errorLog = OperationLog::query()->where('action', 'llm.test')->where('result', 'error')->firstOrFail();
        $this->assertSame('LLM_PROVIDER_ERROR', $errorLog->reason);
        $this->assertStringNotContainsString('sk-ping-secret-1234', (string) json_encode($errorLog->after_json));

        $this->asUser($admin)->postJson('/api/v1/admin/llm/test', ['provider' => 'Bad-Id'])
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->asUser($admin)->postJson('/api/v1/admin/llm/test', ['provider' => 'moonshot'])
            ->assertStatus(422)->assertJsonPath('code', 'LLM_PROVIDER_NOT_CONFIGURED');
    }

    public function test_chat_endpoint_for_executive_returns_envelope_and_audits_without_prompt(): void
    {
        $tenant = $this->makeTenant();
        $admin = $this->admin($tenant);
        $executive = $this->executive($tenant);
        $this->llm->saveConfig($tenant->id, [
            'default_provider' => 'openai',
            'providers' => ['openai' => ['api_key' => 'sk-chat-secret-1234']],
        ]);
        Http::fake(['*' => Http::sequence()
            ->push([
                'model' => 'gpt-4o-mini',
                'choices' => [['message' => ['content' => 'Assistant reply']]],
                'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 4, 'total_tokens' => 14],
            ], 200)
            ->push(['error' => ['message' => 'upstream down']], 503)]);

        $response = $this->asUser($executive)->postJson('/api/v1/llm/chat', [
            'messages' => [
                ['role' => 'user', 'content' => 'Secret user prompt'],
                ['role' => 'assistant', 'content' => 'Secret assistant prompt'],
            ],
            'provider' => 'openai',
            'model' => 'gpt-4o-mini',
            'temperature' => 0.3,
            'max_tokens' => 100,
        ]);

        $response->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.provider', 'openai')
            ->assertJsonPath('data.protocol', 'openai')
            ->assertJsonPath('data.model', 'gpt-4o-mini')
            ->assertJsonPath('data.content', 'Assistant reply')
            ->assertJsonPath('data.usage', ['prompt_tokens' => 10, 'completion_tokens' => 4, 'total_tokens' => 14])
            ->assertJsonMissingPath('data.api_key');
        $this->assertStringNotContainsString('sk-chat-secret-1234', (string) $response->getContent());

        Http::assertSent(function (HttpRequest $request): bool {
            $body = json_decode($request->body(), true);
            $this->assertIsArray($body);

            return $request->url() === 'https://api.openai.com/v1/chat/completions'
                && $request->hasHeader('Authorization', 'Bearer sk-chat-secret-1234')
                && $body['model'] === 'gpt-4o-mini'
                && $body['max_tokens'] === 100
                && (float) $body['temperature'] === 0.3
                && count($body['messages']) === 2;
        });

        $log = OperationLog::query()->where('action', 'llm.chat')->where('result', 'success')->firstOrFail();
        $this->assertSame('llm', $log->object_type);
        $this->assertSame($executive->id, $log->actor_id);
        $this->assertIsArray($log->after_json);
        $this->assertSame('openai', $log->after_json['provider'] ?? null);
        $this->assertSame('gpt-4o-mini', $log->after_json['model'] ?? null);
        $this->assertSame(14, $log->after_json['usage']['total'] ?? null);
        $this->assertArrayHasKey('latency_ms', $log->after_json);
        $auditJson = (string) json_encode($log->after_json);
        $this->assertStringNotContainsString('Secret user prompt', $auditJson);
        $this->assertStringNotContainsString('Secret assistant prompt', $auditJson);
        $this->assertStringNotContainsString('Assistant reply', $auditJson);

        $this->asUser($executive)->postJson('/api/v1/llm/chat', [
            'messages' => [['role' => 'user', 'content' => 'Hello']],
        ])->assertStatus(502)->assertJsonPath('code', 'LLM_PROVIDER_ERROR');
        $errorLog = OperationLog::query()->where('action', 'llm.chat')->where('result', 'error')->firstOrFail();
        $this->assertSame('LLM_PROVIDER_ERROR', $errorLog->reason);
        $this->assertStringNotContainsString('Hello', (string) json_encode($errorLog->after_json));

        $this->asUser($executive)->postJson('/api/v1/llm/chat', [])
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $badRole = $this->asUser($executive)->postJson('/api/v1/llm/chat', [
            'messages' => [['role' => 'tool', 'content' => 'x']],
        ])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $errors = $badRole->json('errors');
        $this->assertIsArray($errors);
        $this->assertArrayHasKey('messages.0.role', $errors);
        $this->asUser($executive)->postJson('/api/v1/llm/chat', [
            'messages' => [['role' => 'user', 'content' => 'Hi']],
            'temperature' => 3,
        ])->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
    }

    public function test_llm_config_is_isolated_per_tenant_over_http(): void
    {
        $tenantA = $this->makeTenant();
        $tenantB = $this->makeTenant();
        $adminA = $this->admin($tenantA);
        $adminB = $this->admin($tenantB);
        $executiveB = $this->executive($tenantB);

        $this->asUser($adminA)->putJson('/api/v1/admin/llm/config', [
            'default_provider' => 'openai',
            'providers' => ['openai' => ['api_key' => 'sk-tenant-a-secret-1234']],
        ])->assertOk();

        $this->asUser($adminB)->getJson('/api/v1/admin/llm/config')
            ->assertOk()
            ->assertJsonPath('data.default_provider', null)
            ->assertJsonPath('data.providers', []);
        $this->asUser($adminB)->postJson('/api/v1/admin/llm/test', [])
            ->assertStatus(422)->assertJsonPath('code', 'LLM_NOT_CONFIGURED');
        $this->asUser($executiveB)->postJson('/api/v1/llm/chat', [
            'messages' => [['role' => 'user', 'content' => 'Hi']],
        ])->assertStatus(422)->assertJsonPath('code', 'LLM_NOT_CONFIGURED');

        $logs = OperationLog::query()->where('action', 'config.set')->get();
        $this->assertNotEmpty($logs);
        foreach ($logs as $log) {
            $this->assertSame($tenantA->id, $log->tenant_id);
        }
        $this->assertSame(1, SysConfig::query()->where('tenant_id', $tenantA->id)->where('config_key', 'llm.providers')->count());
        $this->assertSame(0, SysConfig::query()->where('tenant_id', $tenantB->id)->count());
    }

    public function test_apidoc_menus_and_detail_include_llm_endpoints(): void
    {
        $this->getJson('/apidoc/apiMenus?appKey=v1')
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.data.0.controller', 'AuthController')
            ->assertJsonFragment(['url' => '/api/v1/admin/llm/providers'])
            ->assertJsonFragment(['url' => '/api/v1/admin/llm/config'])
            ->assertJsonFragment(['url' => '/api/v1/admin/llm/test'])
            ->assertJsonFragment(['url' => '/api/v1/llm/chat'])
            ->assertJsonFragment(['controller' => 'LlmAdminController'])
            ->assertJsonFragment(['controller' => 'LlmChatController']);

        $this->getJson('/apidoc/apiDetail?'.http_build_query([
            'appKey' => 'v1',
            'path' => 'App\\Http\\Controllers\\Api\\V1\\Llm\\LlmChatController@chat',
        ]))->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.title', 'Chat Completion')
            ->assertJsonPath('data.url', '/api/v1/llm/chat')
            ->assertJsonPath('data.method', 'POST')
            ->assertJsonPath('data.header.0.name', 'Authorization');

        $this->getJson('/apidoc/apiDetail?'.http_build_query([
            'appKey' => 'v1',
            'path' => 'App\\Http\\Controllers\\Api\\V1\\Llm\\LlmAdminController@updateConfig',
        ]))->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('data.url', '/api/v1/admin/llm/config')
            ->assertJsonPath('data.method', 'PUT');
    }

    private function admin(SysTenant $tenant): SysUser
    {
        [$user] = $this->makeUserWithRole($tenant, 'system_admin');

        return $user;
    }

    private function executive(SysTenant $tenant): SysUser
    {
        [$user] = $this->makeUserWithRole($tenant, 'executive');

        return $user;
    }

    private function operator(SysTenant $tenant): SysUser
    {
        [$user] = $this->makeUserWithRole($tenant, 'operator');

        return $user;
    }

    /**
     * Authenticate each simulated request with a fresh Sanctum token and guard state.
     */
    private function asUser(SysUser $user): self
    {
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('llm-test')->plainTextToken);
    }
}
