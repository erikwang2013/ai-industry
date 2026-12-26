<?php

namespace Tests\Feature;

use App\Domain\Llm\LlmConfigService;
use App\Models\SysConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\Support\RbacFixtures;
use Tests\TestCase;

class LlmCommandTest extends TestCase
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

    public function test_llm_providers_command_outputs_json_and_table(): void
    {
        $exit = Artisan::call('llm:providers', ['--json' => true]);
        $payload = $this->decode(Artisan::output());

        $this->assertSame(0, $exit);
        $this->assertSame(['openai', 'anthropic', 'gemini'], $payload['protocols'] ?? null);
        $providers = $payload['providers'] ?? null;
        $this->assertIsArray($providers);
        $this->assertCount(21, $providers);
        $this->assertSame('openai', data_get($providers, '0.id'));
        $this->assertSame('deepseek', data_get($providers, '7.id'));
        $this->assertSame('custom', data_get($providers, '20.id'));
        $this->assertSame('custom', data_get($providers, '20.category'));

        $exit = Artisan::call('llm:providers');
        $output = Artisan::output();
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('openai', $output);
        $this->assertStringContainsString('通义千问', $output);
        $this->assertStringContainsString('anthropic', $output);
        $this->assertStringContainsString('Protocols: openai, anthropic, gemini', $output);
    }

    public function test_llm_configure_encrypts_masks_and_keeps_existing_keys(): void
    {
        $tenant = $this->makeTenant();

        $exit = Artisan::call('llm:configure', [
            '--tenant' => $tenant->tenant_code,
            '--provider' => 'openai',
            '--api-key' => 'sk-cli-secret-9876',
            '--model' => 'gpt-4o-mini',
            '--default' => true,
            '--json' => true,
        ]);
        $output = Artisan::output();
        $payload = $this->decode($output);

        $this->assertSame(0, $exit);
        $this->assertSame('openai', data_get($payload, 'default_provider'));
        $this->assertSame('****9876', data_get($payload, 'providers.openai.api_key_masked'));
        $this->assertSame('gpt-4o-mini', data_get($payload, 'providers.openai.model'));
        $this->assertSame('https://api.openai.com/v1', data_get($payload, 'providers.openai.base_url'));
        $this->assertTrue(data_get($payload, 'providers.openai.has_api_key'));
        $this->assertStringNotContainsString('sk-cli-secret-9876', $output);
        $this->assertStringNotContainsString('enc:v1:', $output);

        $row = SysConfig::query()
            ->where('tenant_id', $tenant->id)
            ->where('config_key', 'llm.providers')
            ->firstOrFail();
        $cipher = $row->value_json['openai']['api_key'] ?? null;
        $this->assertIsString($cipher);
        $this->assertStringStartsWith('enc:v1:', $cipher);
        $raw = $row->getRawOriginal('value_json');
        $this->assertIsString($raw);
        $this->assertStringNotContainsString('sk-cli-secret-9876', $raw);

        $exit = Artisan::call('llm:configure', [
            '--tenant' => $tenant->tenant_code,
            '--provider' => 'openai',
            '--model' => 'gpt-4o',
        ]);
        $output = Artisan::output();
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('LLM config updated for tenant ['.$tenant->tenant_code.']', $output);
        $this->assertStringContainsString('Default provider: openai', $output);
        $this->assertStringContainsString('model=gpt-4o', $output);
        $this->assertStringContainsString('api_key=****9876', $output);
        $this->assertStringNotContainsString('sk-cli-secret-9876', $output);

        $view = $this->llm->getConfig($tenant->id);
        $this->assertSame('gpt-4o', $view['providers']['openai']['model']);
        $this->assertSame('****9876', $view['providers']['openai']['api_key_masked']);
        $this->assertSame($cipher, SysConfig::query()
            ->where('tenant_id', $tenant->id)
            ->where('config_key', 'llm.providers')
            ->firstOrFail()
            ->value_json['openai']['api_key'] ?? null);
    }

    public function test_llm_configure_locates_numeric_tenant_supports_custom_and_disable(): void
    {
        $tenant = $this->makeTenant();

        $exit = Artisan::call('llm:configure', [
            '--tenant' => (string) $tenant->id,
            '--provider' => 'my_gateway',
            '--protocol' => 'anthropic',
            '--base-url' => 'https://gateway.example/v1',
            '--model' => 'claude-proxy',
            '--api-key' => 'sk-custom-1111',
            '--default' => true,
            '--json' => true,
        ]);
        $payload = $this->decode(Artisan::output());
        $this->assertSame(0, $exit);
        $this->assertSame('my_gateway', data_get($payload, 'default_provider'));
        $this->assertSame('anthropic', data_get($payload, 'providers.my_gateway.protocol'));
        $this->assertSame('https://gateway.example/v1', data_get($payload, 'providers.my_gateway.base_url'));
        $this->assertSame('claude-proxy', data_get($payload, 'providers.my_gateway.model'));
        $this->assertTrue(data_get($payload, 'providers.my_gateway.is_custom'));
        $this->assertSame('****1111', data_get($payload, 'providers.my_gateway.api_key_masked'));

        $exit = Artisan::call('llm:configure', [
            '--tenant' => $tenant->tenant_code,
            '--provider' => 'my_gateway',
            '--disable' => true,
            '--json' => true,
        ]);
        $payload = $this->decode(Artisan::output());
        $this->assertSame(0, $exit);
        $this->assertNull(data_get($payload, 'default_provider'));
        $this->assertFalse(data_get($payload, 'providers.my_gateway.enabled'));
        $this->assertSame('****1111', data_get($payload, 'providers.my_gateway.api_key_masked'));

        $exit = Artisan::call('llm:configure', [
            '--tenant' => $tenant->tenant_code,
            '--provider' => 'openai',
            '--json' => true,
        ]);
        $payload = $this->decode(Artisan::output());
        $this->assertSame(1, $exit);
        $this->assertSame(false, $payload['ok'] ?? null);
        $this->assertSame('LLM_API_KEY_REQUIRED', $payload['error_code'] ?? null);
    }

    public function test_llm_configure_fails_for_unknown_or_missing_tenant(): void
    {
        $exit = Artisan::call('llm:configure', [
            '--tenant' => 'missing_tenant',
            '--provider' => 'openai',
            '--api-key' => 'sk-x-1234',
        ]);
        $output = Artisan::output();
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('LLM_CONFIG_INVALID', $output);
        $this->assertStringContainsString('Tenant not found', $output);

        $exit = Artisan::call('llm:configure', ['--provider' => 'openai']);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('Tenant not found', Artisan::output());

        $tenant = $this->makeTenant();
        $exit = Artisan::call('llm:configure', [
            '--tenant' => $tenant->tenant_code,
            '--api-key' => 'sk-x-1234',
        ]);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('Provider id is required', Artisan::output());
    }

    public function test_llm_test_command_success_for_default_and_explicit_provider(): void
    {
        $tenant = $this->makeTenant();
        $this->llm->saveConfig($tenant->id, [
            'default_provider' => 'openai',
            'providers' => [
                'openai' => ['api_key' => 'sk-cli-test-secret-1234'],
                'ollama' => ['model' => 'llama3.1'],
            ],
        ]);
        $payload = [
            'model' => 'gpt-4o-2026',
            'choices' => [['message' => ['content' => 'pong']]],
            'usage' => ['prompt_tokens' => 3, 'completion_tokens' => 1, 'total_tokens' => 4],
        ];
        Http::fake([
            'https://api.openai.com/v1/chat/completions' => Http::response($payload, 200),
            'http://localhost:11434/v1/chat/completions' => Http::response($payload, 200),
        ]);

        $exit = Artisan::call('llm:test', ['--tenant' => $tenant->tenant_code]);
        $output = Artisan::output();
        $decoded = $this->decode($output);
        $this->assertSame(0, $exit);
        $this->assertTrue($decoded['ok'] ?? null);
        $this->assertSame('openai', $decoded['provider'] ?? null);
        $this->assertSame('openai', $decoded['protocol'] ?? null);
        $this->assertSame('gpt-4o-2026', $decoded['model'] ?? null);
        $this->assertSame('pong', $decoded['content'] ?? null);
        $this->assertSame(['prompt_tokens' => 3, 'completion_tokens' => 1, 'total_tokens' => 4], $decoded['usage'] ?? null);
        $this->assertIsInt($decoded['latency_ms'] ?? null);
        $this->assertStringNotContainsString('sk-cli-test-secret-1234', $output);

        $exit = Artisan::call('llm:test', [
            '--tenant' => (string) $tenant->id,
            '--provider' => 'ollama',
        ]);
        $decoded = $this->decode(Artisan::output());
        $this->assertSame(0, $exit);
        $this->assertSame('ollama', $decoded['provider'] ?? null);
    }

    public function test_llm_test_command_reports_failures_with_error_codes(): void
    {
        $tenant = $this->makeTenant();
        $this->llm->saveConfig($tenant->id, [
            'default_provider' => 'openai',
            'providers' => ['openai' => ['api_key' => 'sk-cli-fail-secret-1234']],
        ]);
        Http::fakeSequence()
            ->pushFailedConnection()
            ->push(['error' => ['message' => 'bad key sk-cli-fail-secret-1234']], 500);

        $exit = Artisan::call('llm:test', ['--tenant' => $tenant->tenant_code]);
        $output = Artisan::output();
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('LLM_PROVIDER_UNREACHABLE', $output);
        $this->assertStringNotContainsString('sk-cli-fail-secret-1234', $output);

        $exit = Artisan::call('llm:test', ['--tenant' => $tenant->tenant_code]);
        $output = Artisan::output();
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('LLM_PROVIDER_ERROR', $output);
        $this->assertStringContainsString('[REDACTED]', $output);
        $this->assertStringNotContainsString('sk-cli-fail-secret-1234', $output);

        $exit = Artisan::call('llm:test', ['--tenant' => 'no_such_tenant']);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('LLM_NOT_CONFIGURED', Artisan::output());

        $empty = $this->makeTenant();
        $exit = Artisan::call('llm:test', ['--tenant' => $empty->tenant_code]);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('LLM_NOT_CONFIGURED', Artisan::output());
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(string $output): array
    {
        $decoded = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}
