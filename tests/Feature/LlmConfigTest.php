<?php

namespace Tests\Feature;

use App\Domain\Config\ConfigService;
use App\Domain\Config\ConfigValidationException;
use App\Domain\Llm\LlmConfigService;
use App\Domain\Llm\LlmException;
use App\Domain\Llm\LlmSecretCipher;
use App\Models\OperationLog;
use App\Models\SysConfig;
use App\Models\SysTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RbacFixtures;
use Tests\TestCase;

class LlmConfigTest extends TestCase
{
    use RbacFixtures;
    use RefreshDatabase;

    private LlmConfigService $llm;

    private ConfigService $config;

    protected function setUp(): void
    {
        parent::setUp();
        $this->llm = $this->app->make(LlmConfigService::class);
        $this->config = $this->app->make(ConfigService::class);
    }

    public function test_get_config_returns_empty_masked_view_and_runtime_defaults(): void
    {
        $tenant = $this->makeTenant();
        $view = $this->llm->getConfig($tenant->id);
        $this->assertNull($view['default_provider']);
        $this->assertSame([], $view['providers']);
        $this->assertSame(['timeout_seconds' => 30, 'max_tokens' => 1024], $view['defaults']);
    }

    public function test_save_config_encrypts_key_masks_view_and_audits_without_plaintext(): void
    {
        $tenant = $this->makeTenant();
        $view = $this->llm->saveConfig($tenant->id, [
            'default_provider' => 'openai',
            'providers' => ['openai' => ['api_key' => 'sk-api-secret-1234']],
        ], 7);
        $this->assertSame('openai', $view['default_provider']);
        $this->assertSame([
            'protocol' => 'openai',
            'base_url' => 'https://api.openai.com/v1',
            'model' => 'gpt-4o',
            'enabled' => true,
            'has_api_key' => true,
            'api_key_masked' => '****1234',
            'is_custom' => false,
        ], $view['providers']['openai']);
        $encoded = (string) json_encode($view);
        $this->assertStringNotContainsString('sk-api-secret-1234', $encoded);
        $this->assertStringNotContainsString('enc:v1:', $encoded);
        $row = $this->providerRow($tenant);
        $stored = $row->value_json['openai']['api_key'] ?? null;
        $this->assertIsString($stored);
        $this->assertStringStartsWith('enc:v1:', $stored);
        $raw = $row->getRawOriginal('value_json');
        $this->assertIsString($raw);
        $this->assertStringContainsString('enc:v1:', $raw);
        $this->assertStringNotContainsString('sk-api-secret-1234', $raw);
        $logs = OperationLog::query()->where('action', 'config.set')->where('object_type', 'sys_config')->get();
        $this->assertGreaterThanOrEqual(2, $logs->count());
        $hasRedactedKey = false;
        foreach ($logs as $log) {
            $payload = (string) json_encode([$log->before_json, $log->after_json]);
            $this->assertStringNotContainsString('sk-api-secret-1234', $payload);
            $this->assertStringNotContainsString('enc:v1:', $payload);
            $after = $log->after_json;
            $value = is_array($after) ? ($after['value_json'] ?? null) : null;
            if (is_array($value) && isset($value['openai']) && is_array($value['openai'])) {
                $this->assertSame('[REDACTED]', $value['openai']['api_key'] ?? null);
                $hasRedactedKey = true;
            }
        }

        $this->assertTrue($hasRedactedKey);
    }

    public function test_save_config_merges_keeps_keys_preserves_disabled_and_rotates_keys(): void
    {
        $tenant = $this->makeTenant();
        $this->llm->saveConfig($tenant->id, [
            'default_provider' => 'openai',
            'providers' => ['openai' => ['api_key' => 'sk-api-secret-1234']],
        ]);
        $firstCipher = $this->providerRow($tenant)->value_json['openai']['api_key'];
        $merged = $this->llm->saveConfig($tenant->id, [
            'providers' => ['deepseek' => ['api_key' => 'sk-ds-secret-5678']],
        ]);
        $this->assertSame('openai', $merged['default_provider']);
        $this->assertSame(['openai', 'deepseek'], array_keys($merged['providers']));
        $this->assertSame('https://api.deepseek.com/v1', $merged['providers']['deepseek']['base_url']);
        $this->assertSame('deepseek-chat', $merged['providers']['deepseek']['model']);
        $this->assertSame('****5678', $merged['providers']['deepseek']['api_key_masked']);
        $updated = $this->llm->saveConfig($tenant->id, [
            'providers' => [
                'openai' => ['model' => 'gpt-4o-mini', 'api_key' => ''],
                'deepseek' => ['enabled' => false],
            ],
        ]);
        $this->assertSame('gpt-4o-mini', $updated['providers']['openai']['model']);
        $this->assertTrue($updated['providers']['openai']['has_api_key']);
        $this->assertSame('****1234', $updated['providers']['openai']['api_key_masked']);
        $this->assertSame($firstCipher, $this->providerRow($tenant)->value_json['openai']['api_key']);
        $this->assertFalse($updated['providers']['deepseek']['enabled']);
        $this->assertTrue($updated['providers']['deepseek']['has_api_key']);
        $onlyDefault = $this->llm->saveConfig($tenant->id, ['default_provider' => 'openai']);
        $this->assertSame('openai', $onlyDefault['default_provider']);
        $this->assertFalse($onlyDefault['providers']['deepseek']['enabled']);
        $rotated = $this->llm->saveConfig($tenant->id, [
            'providers' => ['openai' => ['api_key' => 'sk-rotated-key-9999']],
        ]);
        $this->assertSame('****9999', $rotated['providers']['openai']['api_key_masked']);
        $cipher = $this->providerRow($tenant)->value_json['openai']['api_key'];
        $this->assertIsString($cipher);
        $this->assertNotSame($firstCipher, $cipher);
        $this->assertSame('sk-rotated-key-9999', $this->app->make(LlmSecretCipher::class)->decrypt($cipher));
    }

    public function test_requires_api_key_custom_providers_and_default_provider_constraints(): void
    {
        $tenant = $this->makeTenant();
        $missingKey = $this->expectLlmError(fn () => $this->llm->saveConfig($tenant->id, [
            'providers' => ['openai' => ['model' => 'gpt-4o']],
        ]), 'LLM_API_KEY_REQUIRED');
        $this->assertArrayHasKey('providers.openai.api_key', $missingKey->errors);
        $this->assertSame([], $this->llm->getConfig($tenant->id)['providers']);
        $this->assertNull($this->providerRowOrNull($tenant));
        $disabled = $this->llm->saveConfig($tenant->id, [
            'providers' => ['openai' => ['enabled' => false]],
        ]);
        $this->assertFalse($disabled['providers']['openai']['enabled']);
        $this->assertFalse($disabled['providers']['openai']['has_api_key']);
        $unconfigured = $this->expectLlmError(
            fn () => $this->llm->saveConfig($tenant->id, ['default_provider' => 'openai']),
            'LLM_CONFIG_INVALID',
        );
        $this->assertArrayHasKey('default_provider', $unconfigured->errors);
        $enabledDisabled = $this->expectLlmError(fn () => $this->llm->saveConfig($tenant->id, [
            'providers' => ['openai' => ['api_key' => 'sk-disabled-0001', 'enabled' => false]],
            'default_provider' => 'openai',
        ]), 'LLM_CONFIG_INVALID');
        $this->assertArrayHasKey('default_provider', $enabledDisabled->errors);
        $noKeyLocal = $this->llm->saveConfig($tenant->id, [
            'default_provider' => 'ollama',
            'providers' => ['ollama' => ['model' => 'qwen2.5']],
        ]);
        $this->assertSame('ollama', $noKeyLocal['default_provider']);
        $this->assertFalse($noKeyLocal['providers']['ollama']['has_api_key']);
        $this->assertNull($noKeyLocal['providers']['ollama']['api_key_masked']);
        $this->assertSame('qwen2.5', $noKeyLocal['providers']['ollama']['model']);
        $custom = $this->llm->saveConfig($tenant->id, [
            'providers' => [
                'my_gateway' => [
                    'protocol' => 'anthropic',
                    'base_url' => 'https://gateway.example/v1',
                    'model' => 'claude-custom',
                    'api_key' => 'sk-custom-1111',
                ],
                'no_key_gateway' => ['base_url' => 'https://plain.example/api', 'model' => 'local-model'],
                'custom' => ['base_url' => 'https://custom.example/v1', 'model' => 'any-model'],
            ],
        ]);
        $this->assertTrue($custom['providers']['my_gateway']['is_custom']);
        $this->assertSame('anthropic', $custom['providers']['my_gateway']['protocol']);
        $this->assertSame('****1111', $custom['providers']['my_gateway']['api_key_masked']);
        $this->assertTrue($custom['providers']['no_key_gateway']['is_custom']);
        $this->assertSame('openai', $custom['providers']['no_key_gateway']['protocol']);
        $this->assertFalse($custom['providers']['no_key_gateway']['has_api_key']);
        $this->assertFalse($custom['providers']['custom']['is_custom']);
        $this->assertFalse($custom['providers']['custom']['has_api_key']);
        $this->llm->saveConfig($tenant->id, [
            'providers' => ['openai' => ['api_key' => 'sk-enabled-0002', 'enabled' => true]],
            'default_provider' => 'openai',
        ]);
        $blockedDisable = $this->expectLlmError(fn () => $this->llm->saveConfig($tenant->id, [
            'providers' => ['openai' => ['enabled' => false]],
        ]), 'LLM_CONFIG_INVALID');
        $this->assertArrayHasKey('default_provider', $blockedDisable->errors);
        $cleared = $this->llm->saveConfig($tenant->id, [
            'providers' => ['openai' => ['enabled' => false]],
            'default_provider' => null,
        ]);
        $this->assertNull($cleared['default_provider']);
        $this->assertFalse($cleared['providers']['openai']['enabled']);
    }

    public function test_provider_entry_validation_rejects_bad_ids_fields_and_values(): void
    {
        $tenant = $this->makeTenant();
        $badId = $this->expectLlmError(fn () => $this->llm->saveConfig($tenant->id, [
            'providers' => ['Bad-Id' => ['model' => 'x']],
        ]), 'LLM_CONFIG_INVALID');
        $this->assertArrayHasKey('providers.Bad-Id', $badId->errors);
        $scalar = $this->expectLlmError(fn () => $this->llm->saveConfig($tenant->id, [
            'providers' => ['openai' => 'secret-string'],
        ]), 'LLM_CONFIG_INVALID');
        $this->assertArrayHasKey('providers.openai', $scalar->errors);
        $list = $this->expectLlmError(fn () => $this->llm->saveConfig($tenant->id, [
            'providers' => ['openai'],
        ]), 'LLM_CONFIG_INVALID');
        $this->assertArrayHasKey('providers', $list->errors);
        foreach ([
            ['protocol' => 'grpc'],
            ['base_url' => 'ftp://example.com'],
            ['base_url' => 'https://exa mple.com'],
            ['model' => str_repeat('m', 129)],
            ['enabled' => 'yes'],
            ['api_key' => 123],
            ['unknown_field' => true],
        ] as $entry) {
            $error = $this->expectLlmError(fn () => $this->llm->saveConfig($tenant->id, [
                'providers' => ['openai' => $entry],
            ]), 'LLM_CONFIG_INVALID');
            $this->assertNotEmpty($error->errors);
        }

        $badDefault = $this->expectLlmError(fn () => $this->llm->saveConfig($tenant->id, [
            'default_provider' => 'Invalid Default',
        ]), 'LLM_CONFIG_INVALID');
        $this->assertArrayHasKey('default_provider', $badDefault->errors);
    }

    public function test_config_validator_extends_b14_for_llm_keys(): void
    {
        $tenant = $this->makeTenant();
        $validProviders = [
            'openai' => [
                'protocol' => 'openai',
                'base_url' => 'https://api.openai.com/v1',
                'model' => 'gpt-4o',
                'enabled' => true,
                'api_key' => 'enc:v1:abc',
            ],
            'ollama' => ['protocol' => 'openai', 'enabled' => false],
        ];
        $this->config->set($tenant->id, 'tenant', null, 'llm.default_provider', '');
        $this->config->set($tenant->id, 'tenant', null, 'llm.default_provider', 'openai');
        $this->config->set($tenant->id, 'tenant', null, 'llm.providers', $validProviders);
        $this->config->set($tenant->id, 'tenant', null, 'llm.providers', []);
        $invalid = [
            ['llm.default_provider', 'Bad Id'],
            ['llm.default_provider', 'UNKNOWN-A'],
            ['llm.providers', ['openai']],
            ['llm.providers', ['openai' => ['protocol' => 'grpc']]],
            ['llm.providers', ['openai' => ['base_url' => 'javascript:alert(1)']]],
            ['llm.providers', ['openai' => ['model' => '']]],
            ['llm.providers', ['openai' => ['enabled' => 1]]],
            ['llm.providers', ['openai' => ['api_key' => ['nested']]]],
            ['llm.providers', ['openai' => ['extra' => 'x']]],
            ['llm.unknown', 1],
        ];
        foreach ($invalid as [$key, $value]) {
            try {
                $this->config->set($tenant->id, 'tenant', null, $key, $value);
                $this->fail("Expected {$key} to be rejected.");
            } catch (ConfigValidationException $exception) {
                $this->assertSame('CONFIG_INVALID', $exception->errorCode);
                $this->assertStringContainsString("[{$key}]", $exception->getMessage());
            }
        }

        try {
            $this->config->set($tenant->id, 'tenant', null, 'unknown.flag', true);
            $this->fail('Expected unknown prefix to be rejected.');
        } catch (ConfigValidationException $exception) {
            $this->assertStringContainsString('llm.', $exception->getMessage());
        }
    }

    public function test_resolve_provider_selection_order_and_stored_config_errors(): void
    {
        $tenant = $this->makeTenant();
        $this->expectLlmError(fn () => $this->llm->resolveProvider($tenant->id), 'LLM_NOT_CONFIGURED');
        $this->llm->saveConfig($tenant->id, [
            'default_provider' => 'openai',
            'providers' => [
                'openai' => ['api_key' => 'sk-api-secret-1234'],
                'ollama' => ['model' => 'llama3.1'],
                'deepseek' => ['api_key' => 'sk-ds-secret-5678', 'enabled' => false],
            ],
        ]);
        config(['llm.timeout_seconds' => 12, 'llm.max_tokens' => 256]);
        $resolved = $this->llm->resolveProvider($tenant->id);
        $this->assertSame([
            'provider_id' => 'openai',
            'name' => 'OpenAI',
            'protocol' => 'openai',
            'base_url' => 'https://api.openai.com/v1',
            'model' => 'gpt-4o',
            'api_key' => 'sk-api-secret-1234',
            'timeout_seconds' => 12,
            'max_tokens' => 256,
        ], $resolved);
        $explicit = $this->llm->resolveProvider($tenant->id, 'ollama');
        $this->assertSame('ollama', $explicit['provider_id']);
        $this->assertSame('Ollama 本地模型', $explicit['name']);
        $this->assertSame('llama3.1', $explicit['model']);
        $this->assertSame('', $explicit['api_key']);
        $unknown = $this->expectLlmError(
            fn () => $this->llm->resolveProvider($tenant->id, 'moonshot'),
            'LLM_PROVIDER_NOT_CONFIGURED',
        );
        $this->assertStringContainsString('moonshot', $unknown->getMessage());
        $this->expectLlmError(
            fn () => $this->llm->resolveProvider($tenant->id, 'deepseek'),
            'LLM_PROVIDER_DISABLED',
        );
        $this->config->set($tenant->id, 'tenant', null, 'llm.default_provider', 'deepseek');
        $this->expectLlmError(fn () => $this->llm->resolveProvider($tenant->id), 'LLM_PROVIDER_DISABLED');
        $this->config->set($tenant->id, 'tenant', null, 'llm.default_provider', 'openai');
        $this->config->set($tenant->id, 'tenant', null, 'llm.providers', [
            'openai' => [
                'protocol' => 'openai',
                'base_url' => 'https://api.openai.com/v1',
                'model' => 'gpt-4o',
                'enabled' => true,
            ],
        ]);
        $this->expectLlmError(
            fn () => $this->llm->resolveProvider($tenant->id, 'openai'),
            'LLM_API_KEY_MISSING',
        );
    }

    public function test_resolve_provider_env_fallback_and_decrypt_failure_are_explicit(): void
    {
        $tenant = $this->makeTenant();
        config(['llm.fallback' => [
            'provider' => 'openai',
            'protocol' => 'openai',
            'base_url' => 'https://fallback.example/v1',
            'api_key' => 'sk-fallback-secret-0000',
            'model' => 'gpt-4o-mini',
        ]]);
        $fallback = $this->llm->resolveProvider($tenant->id);
        $this->assertSame('openai', $fallback['provider_id']);
        $this->assertSame('https://fallback.example/v1', $fallback['base_url']);
        $this->assertSame('gpt-4o-mini', $fallback['model']);
        $this->assertSame('sk-fallback-secret-0000', $fallback['api_key']);
        $this->llm->saveConfig($tenant->id, [
            'default_provider' => 'ollama',
            'providers' => ['ollama' => ['model' => 'qwen2.5', 'base_url' => 'http://localhost:11434/v1']],
        ]);
        $storedDefault = $this->llm->resolveProvider($tenant->id);
        $this->assertSame('ollama', $storedDefault['provider_id']);
        $this->assertSame('http://localhost:11434/v1', $storedDefault['base_url']);
        config(['llm.fallback' => [
            'provider' => 'openai',
            'protocol' => 'openai',
            'base_url' => null,
            'api_key' => 'sk-x',
            'model' => 'gpt-4o',
        ]]);
        $other = $this->makeTenant();
        $this->expectLlmError(fn () => $this->llm->resolveProvider($other->id), 'LLM_NOT_CONFIGURED');
        config(['llm.fallback' => [
            'provider' => 'openai',
            'protocol' => 'openai',
            'base_url' => 'https://fallback.example/v1',
            'api_key' => null,
            'model' => 'gpt-4o',
        ]]);
        $this->expectLlmError(fn () => $this->llm->resolveProvider($other->id), 'LLM_API_KEY_MISSING');
        config(['llm.fallback' => [
            'provider' => null,
            'protocol' => 'openai',
            'base_url' => null,
            'api_key' => null,
            'model' => null,
        ]]);
        $broken = $this->makeTenant();
        $this->config->set($broken->id, 'tenant', null, 'llm.providers', [
            'openai' => [
                'protocol' => 'openai',
                'base_url' => 'https://api.openai.com/v1',
                'model' => 'gpt-4o',
                'enabled' => true,
                'api_key' => 'enc:v1:'.base64_encode('tampered-ciphertext'),
            ],
        ]);
        $decryptError = $this->expectLlmError(
            fn () => $this->llm->resolveProvider($broken->id, 'openai'),
            'LLM_CONFIG_INVALID',
            500,
        );
        $this->assertStringContainsString('decrypted', $decryptError->getMessage());
    }

    public function test_tenant_isolation_and_secret_cipher_round_trip(): void
    {
        $tenantA = $this->makeTenant();
        $tenantB = $this->makeTenant();
        $this->llm->saveConfig($tenantA->id, [
            'default_provider' => 'openai',
            'providers' => ['openai' => ['api_key' => 'sk-tenant-a-1234']],
        ]);
        $this->assertSame([], $this->llm->getConfig($tenantB->id)['providers']);
        $this->assertNull($this->llm->getConfig($tenantB->id)['default_provider']);
        $this->expectLlmError(fn () => $this->llm->resolveProvider($tenantB->id), 'LLM_NOT_CONFIGURED');
        $this->expectLlmError(
            fn () => $this->llm->saveConfig($tenantB->id, ['default_provider' => 'openai']),
            'LLM_CONFIG_INVALID',
        );
        $cipher = $this->app->make(LlmSecretCipher::class);
        $first = $cipher->encrypt('sk-cipher-secret-7777');
        $second = $cipher->encrypt('sk-cipher-secret-7777');
        $this->assertStringStartsWith('enc:v1:', $first);
        $this->assertNotSame($first, $second);
        $this->assertSame('sk-cipher-secret-7777', $cipher->decrypt($first));
        $this->assertTrue($cipher->isEncrypted($first));
        $this->assertFalse($cipher->isEncrypted('plain-text'));
        $this->expectLlmError(fn () => $cipher->decrypt('plain-text'), 'LLM_CONFIG_INVALID', 500);
        $this->expectLlmError(fn () => $cipher->decrypt($first.'x'), 'LLM_CONFIG_INVALID', 500);
    }

    public function test_base_url_rejects_private_loopback_and_metadata_hosts(): void
    {
        $tenant = $this->makeTenant();
        foreach ([
            'http://169.254.169.254/latest',
            'http://127.0.0.1:8080/v1',
            'http://10.0.0.5/v1',
            'http://192.168.1.20/v1',
            'http://[::1]/v1',
            'http://127.1/v1',
            'http://2130706433/v1',
            'http://0177.0.0.1/v1',
            'http://metadata.google.internal/latest',
        ] as $url) {
            $error = $this->expectLlmError(fn () => $this->llm->saveConfig($tenant->id, [
                'providers' => ['openai' => ['api_key' => 'sk-test-1234', 'base_url' => $url, 'model' => 'gpt-4o']],
            ]), 'LLM_CONFIG_INVALID');
            $this->assertArrayHasKey('providers.openai.base_url', $error->errors);
        }

        $local = $this->llm->saveConfig($tenant->id, [
            'default_provider' => 'ollama',
            'providers' => ['ollama' => ['model' => 'qwen2.5', 'base_url' => 'http://localhost:11434/v1']],
        ]);
        $this->assertSame('http://localhost:11434/v1', $local['providers']['ollama']['base_url']);

        config(['llm.allow_private_networks' => true]);
        $custom = $this->llm->saveConfig($tenant->id, [
            'providers' => ['custom' => ['model' => 'x', 'base_url' => 'http://192.168.1.20/v1']],
        ]);
        $this->assertSame('http://192.168.1.20/v1', $custom['providers']['custom']['base_url']);
    }

    private function providerRow(SysTenant $tenant): SysConfig
    {
        $row = $this->providerRowOrNull($tenant);
        if ($row === null) {
            $this->fail('Expected llm.providers config row.');
        }

        return $row;
    }

    private function providerRowOrNull(SysTenant $tenant): ?SysConfig
    {
        return SysConfig::query()
            ->where('tenant_id', $tenant->id)
            ->where('scope', 'tenant')
            ->where('config_key', 'llm.providers')
            ->first();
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
