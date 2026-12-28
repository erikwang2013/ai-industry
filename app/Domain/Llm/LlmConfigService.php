<?php

namespace App\Domain\Llm;

use App\Domain\Config\ConfigService;
use App\Domain\Config\LlmConfigValidator;

/**
 * Tenant-scoped LLM provider configuration on top of B14 ConfigService.
 *
 * Stored layout (tenant scope):
 *   llm.default_provider : "" or provider id
 *   llm.providers        : map provider_id => {protocol, base_url, model, enabled, api_key}
 *
 * api_key is always AES-256-GCM ciphertext ("enc:v1:...") in storage and is
 * never returned by getConfig(); the admin view only exposes a masked hint.
 *
 * @phpstan-import-type Provider from ProviderCatalog
 *
 * @phpstan-type ResolvedProvider array{
 *     provider_id: string,
 *     name: string,
 *     protocol: string,
 *     base_url: string,
 *     model: string,
 *     api_key: string,
 *     timeout_seconds: int,
 *     max_tokens: int
 * }
 */
class LlmConfigService
{
    public const KEY_DEFAULT = 'llm.default_provider';

    public const KEY_PROVIDERS = 'llm.providers';

    public function __construct(
        private readonly ConfigService $config,
        private readonly LlmSecretCipher $cipher,
        private readonly LlmProviderConfigNormalizer $normalizer,
    ) {}

    /**
     * @return list<Provider>
     */
    public function catalog(): array
    {
        return ProviderCatalog::all();
    }

    /**
     * Admin-facing view: never exposes plaintext or stored ciphertext keys.
     *
     * @return array{
     *     default_provider: string|null,
     *     providers: array<string, array{
     *         protocol: string,
     *         base_url: string,
     *         model: string,
     *         enabled: bool,
     *         has_api_key: bool,
     *         api_key_masked: string|null,
     *         is_custom: bool
     *     }>,
     *     defaults: array{timeout_seconds: int, max_tokens: int}
     * }
     */
    public function getConfig(int $tenantId): array
    {
        $defaultRaw = $this->config->get($tenantId, self::KEY_DEFAULT, null, '');
        $default = is_string($defaultRaw) && $defaultRaw !== '' ? $defaultRaw : null;

        $providers = [];

        foreach ($this->storedProviders($tenantId) as $id => $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $storedKey = is_string($entry['api_key'] ?? null) ? $entry['api_key'] : '';
            $masked = null;

            if ($storedKey !== '') {
                $plain = $this->tryDecrypt($storedKey);
                $masked = $plain !== null && $plain !== '' ? $this->mask($plain) : '****';
            }

            $providers[$id] = [
                'protocol' => is_string($entry['protocol'] ?? null) ? $entry['protocol'] : ProviderCatalog::PROTOCOL_OPENAI,
                'base_url' => is_string($entry['base_url'] ?? null) ? $entry['base_url'] : '',
                'model' => is_string($entry['model'] ?? null) ? $entry['model'] : '',
                'enabled' => (bool) ($entry['enabled'] ?? true),
                'has_api_key' => $storedKey !== '',
                'api_key_masked' => $masked,
                'is_custom' => ! ProviderCatalog::has($id),
            ];
        }

        return [
            'default_provider' => $default,
            'providers' => $providers,
            'defaults' => [
                'timeout_seconds' => $this->timeoutSeconds(),
                'max_tokens' => $this->maxTokens(),
            ],
        ];
    }

    /**
     * Merge submitted providers into the tenant's stored set (unsubmitted
     * providers are retained; an omitted or empty api_key keeps the stored key)
     * and persist through ConfigService, which writes the B12 audit rows.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed> see getConfig()
     */
    public function saveConfig(int $tenantId, array $input, ?int $updatedBy = null): array
    {
        $existing = $this->storedProviders($tenantId);
        $hasProvidersInput = array_key_exists('providers', $input) && $input['providers'] !== null;
        $submitted = $hasProvidersInput ? $input['providers'] : null;
        $final = $existing;

        if ($hasProvidersInput) {
            if (! is_array($submitted) || ($submitted !== [] && array_is_list($submitted))) {
                throw new LlmException(
                    'LLM_CONFIG_INVALID',
                    'providers must be an object mapping provider ids to provider config.',
                    422,
                    ['providers' => ['providers must be an object mapping provider ids to provider config.']],
                );
            }

            foreach ($submitted as $id => $entry) {
                $id = (string) $id;

                if (! ProviderCatalog::isValidId($id)) {
                    $this->failProvider($id, '', 'Provider id must match ^[a-z][a-z0-9_]{0,31}$.');
                }

                if (! is_array($entry) || ($entry !== [] && array_is_list($entry))) {
                    $this->failProvider($id, '', 'Provider config must be an object.');
                }

                $previous = is_array($existing[$id] ?? null) ? $existing[$id] : null;
                $final[$id] = $this->normalizer->normalize($id, $entry, $previous);
            }
        }

        $hasDefaultInput = array_key_exists('default_provider', $input);
        $currentDefault = $this->config->get($tenantId, self::KEY_DEFAULT, null, '');
        $default = is_string($currentDefault) ? $currentDefault : '';

        if ($hasDefaultInput) {
            $raw = $input['default_provider'] ?? '';

            if (! is_string($raw) || ($raw !== '' && ! ProviderCatalog::isValidId($raw))) {
                throw new LlmException(
                    'LLM_CONFIG_INVALID',
                    'default_provider must be empty or a valid provider id.',
                    422,
                    ['default_provider' => ['default_provider must be empty or a valid provider id.']],
                );
            }

            $default = $raw;
        }

        if ($default !== '') {
            $entry = $final[$default] ?? null;

            if (! is_array($entry) || ($entry['enabled'] ?? true) !== true) {
                throw new LlmException(
                    'LLM_CONFIG_INVALID',
                    "Default provider [{$default}] must be configured and enabled.",
                    422,
                    ['default_provider' => ["Default provider [{$default}] must be configured and enabled."]],
                );
            }
        }

        if ($hasProvidersInput) {
            $this->config->set(
                $tenantId,
                ConfigService::SCOPE_TENANT,
                null,
                self::KEY_PROVIDERS,
                $final,
                $updatedBy,
                'LLM provider configuration',
            );
        }

        if ($hasDefaultInput) {
            $this->config->set(
                $tenantId,
                ConfigService::SCOPE_TENANT,
                null,
                self::KEY_DEFAULT,
                $default,
                $updatedBy,
                'Default LLM provider',
            );
        }

        return $this->getConfig($tenantId);
    }

    /**
     * Runtime provider configuration including the decrypted API key.
     *
     * Selection order: explicit provider id > tenant llm.default_provider >
     * process-level env fallback.
     *
     * @return array{
     *     provider_id: string,
     *     name: string,
     *     protocol: string,
     *     base_url: string,
     *     model: string,
     *     api_key: string,
     *     timeout_seconds: int,
     *     max_tokens: int
     * }
     */
    public function resolveProvider(int $tenantId, ?string $providerId = null): array
    {
        $providers = $this->storedProviders($tenantId);
        $defaultRaw = $this->config->get($tenantId, self::KEY_DEFAULT, null, '');
        $default = is_string($defaultRaw) ? trim($defaultRaw) : '';
        $explicit = $providerId !== null ? trim($providerId) : '';
        $fallback = $this->fallback();

        $chosen = $explicit !== '' ? $explicit : $default;

        if ($chosen === '') {
            $chosen = $fallback['provider'] ?? '';
        }

        if ($chosen === '') {
            throw new LlmException('LLM_NOT_CONFIGURED', 'No LLM provider is configured for this tenant.', 422);
        }

        $entry = $providers[$chosen] ?? null;

        if (is_array($entry)) {
            return $this->resolveStored($chosen, $entry);
        }

        if (($fallback['provider'] ?? null) === $chosen) {
            return $this->resolveFallback($chosen, $fallback);
        }

        throw new LlmException('LLM_PROVIDER_NOT_CONFIGURED', "LLM provider [{$chosen}] is not configured.", 422);
    }

    /**
     * @param  array<mixed>  $entry
     * @return array{
     *     provider_id: string,
     *     name: string,
     *     protocol: string,
     *     base_url: string,
     *     model: string,
     *     api_key: string,
     *     timeout_seconds: int,
     *     max_tokens: int
     * }
     */
    private function resolveStored(string $id, array $entry): array
    {
        if (($entry['enabled'] ?? true) !== true) {
            throw new LlmException('LLM_PROVIDER_DISABLED', "LLM provider [{$id}] is disabled.", 422);
        }

        $protocol = is_string($entry['protocol'] ?? null) ? $entry['protocol'] : '';

        if (! in_array($protocol, ProviderCatalog::protocols(), true)) {
            throw new LlmException('LLM_CONFIG_INVALID', "LLM provider [{$id}] has an unsupported protocol.", 500);
        }

        $baseUrl = is_string($entry['base_url'] ?? null) ? $entry['base_url'] : '';
        $model = is_string($entry['model'] ?? null) ? $entry['model'] : '';

        if ($baseUrl === '' || $model === '') {
            throw new LlmException('LLM_CONFIG_INVALID', "LLM provider [{$id}] is missing base_url or model.", 500);
        }

        if (! LlmConfigValidator::isSafeBaseUrl($baseUrl, $id)) {
            throw new LlmException('LLM_CONFIG_INVALID', "LLM provider [{$id}] has a disallowed base_url.", 500);
        }

        $storedKey = is_string($entry['api_key'] ?? null) ? $entry['api_key'] : '';
        $apiKey = '';

        if ($storedKey !== '') {
            try {
                $apiKey = $this->cipher->decrypt($storedKey);
            } catch (LlmException $exception) {
                throw new LlmException('LLM_CONFIG_INVALID', "Stored API key for provider [{$id}] could not be decrypted.", 500, $exception->errors);
            }
        }

        $catalog = ProviderCatalog::get($id);
        $requiresKey = $catalog !== null && $catalog['requires_api_key'];

        if ($requiresKey && $apiKey === '') {
            throw new LlmException('LLM_API_KEY_MISSING', "LLM provider [{$id}] requires an API key.", 422);
        }

        return [
            'provider_id' => $id,
            'name' => $catalog['name'] ?? $id,
            'protocol' => $protocol,
            'base_url' => $baseUrl,
            'model' => $model,
            'api_key' => $apiKey,
            'timeout_seconds' => $this->timeoutSeconds(),
            'max_tokens' => $this->maxTokens(),
        ];
    }

    /**
     * @param  array{provider: string|null, protocol: string, base_url: string|null, api_key: string|null, model: string|null}  $fallback
     * @return array{
     *     provider_id: string,
     *     name: string,
     *     protocol: string,
     *     base_url: string,
     *     model: string,
     *     api_key: string,
     *     timeout_seconds: int,
     *     max_tokens: int
     * }
     */
    private function resolveFallback(string $id, array $fallback): array
    {
        if (! ProviderCatalog::isValidId($id)) {
            throw new LlmException('LLM_CONFIG_INVALID', 'Fallback LLM provider id is invalid.', 500);
        }

        if (! in_array($fallback['protocol'], ProviderCatalog::protocols(), true)) {
            throw new LlmException('LLM_CONFIG_INVALID', 'Fallback LLM protocol is invalid.', 500);
        }

        $baseUrl = $fallback['base_url'];
        $model = $fallback['model'];

        if ($baseUrl === null || $model === null || ! LlmConfigValidator::isSafeBaseUrl($baseUrl, $id)) {
            throw new LlmException('LLM_NOT_CONFIGURED', 'No LLM provider is configured for this tenant.', 422);
        }

        $apiKey = $fallback['api_key'] ?? '';
        $catalog = ProviderCatalog::get($id);
        $requiresKey = $catalog !== null && $catalog['requires_api_key'];

        if ($requiresKey && $apiKey === '') {
            throw new LlmException('LLM_API_KEY_MISSING', "LLM provider [{$id}] requires an API key.", 422);
        }

        return [
            'provider_id' => $id,
            'name' => $catalog['name'] ?? $id,
            'protocol' => $fallback['protocol'],
            'base_url' => $baseUrl,
            'model' => $model,
            'api_key' => $apiKey,
            'timeout_seconds' => $this->timeoutSeconds(),
            'max_tokens' => $this->maxTokens(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function storedProviders(int $tenantId): array
    {
        $stored = $this->config->get($tenantId, self::KEY_PROVIDERS, null, []);

        if (! is_array($stored)) {
            return [];
        }

        $providers = [];

        foreach ($stored as $id => $entry) {
            if (is_string($id) && is_array($entry)) {
                $providers[$id] = $entry;
            }
        }

        return $providers;
    }

    /**
     * @return array{provider: string|null, protocol: string, base_url: string|null, api_key: string|null, model: string|null}
     */
    private function fallback(): array
    {
        $fallback = config('llm.fallback');

        if (! is_array($fallback)) {
            return ['provider' => null, 'protocol' => ProviderCatalog::PROTOCOL_OPENAI, 'base_url' => null, 'api_key' => null, 'model' => null];
        }

        return [
            'provider' => is_string($fallback['provider'] ?? null) && trim($fallback['provider']) !== '' ? trim($fallback['provider']) : null,
            'protocol' => is_string($fallback['protocol'] ?? null) && $fallback['protocol'] !== '' ? $fallback['protocol'] : ProviderCatalog::PROTOCOL_OPENAI,
            'base_url' => is_string($fallback['base_url'] ?? null) && $fallback['base_url'] !== '' ? $fallback['base_url'] : null,
            'api_key' => is_string($fallback['api_key'] ?? null) ? $fallback['api_key'] : null,
            'model' => is_string($fallback['model'] ?? null) && $fallback['model'] !== '' ? $fallback['model'] : null,
        ];
    }

    private function timeoutSeconds(): int
    {
        return max(1, min(120, (int) config('llm.timeout_seconds', 30)));
    }

    private function maxTokens(): int
    {
        return max(1, min(32768, (int) config('llm.max_tokens', 1024)));
    }

    private function tryDecrypt(string $stored): ?string
    {
        try {
            return $this->cipher->decrypt($stored);
        } catch (LlmException) {
            return null;
        }
    }

    private function mask(string $value): string
    {
        if (strlen($value) <= 4) {
            return '****';
        }

        return '****'.substr($value, -4);
    }

    private function failProvider(string $id, string $field, string $message): never
    {
        $key = $field === '' ? "providers.{$id}" : "providers.{$id}.{$field}";

        throw new LlmException('LLM_CONFIG_INVALID', $message, 422, [$key => [$message]]);
    }
}
