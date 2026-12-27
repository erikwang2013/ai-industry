<?php

namespace App\Domain\Llm;

use App\Domain\Config\LlmConfigValidator;
use Throwable;

/**
 * Validates and normalizes one submitted provider entry for storage:
 * fills catalog defaults, encrypts a new plaintext API key and keeps the
 * stored ciphertext when api_key is omitted or empty.
 */
final class LlmProviderConfigNormalizer
{
    private const ALLOWED_FIELDS = ['protocol', 'base_url', 'model', 'enabled', 'api_key'];

    public function __construct(
        private readonly LlmSecretCipher $cipher,
    ) {}

    /**
     * @param  array<mixed>  $entry
     * @param  array<mixed>|null  $existing
     * @return array{protocol: string, base_url: string, model: string, enabled: bool, api_key: string}
     */
    public function normalize(string $id, array $entry, ?array $existing): array
    {
        $catalog = ProviderCatalog::get($id);

        foreach (array_keys($entry) as $field) {
            if (! is_string($field) || ! in_array($field, self::ALLOWED_FIELDS, true)) {
                $label = is_string($field) ? $field : (string) $field;
                $this->fail($id, $label, "Unknown provider field [{$label}].");
            }
        }

        $protocol = $entry['protocol'] ?? $existing['protocol'] ?? $catalog['protocol'] ?? ProviderCatalog::PROTOCOL_OPENAI;

        if (! is_string($protocol) || ! in_array($protocol, ProviderCatalog::protocols(), true)) {
            $this->fail($id, 'protocol', 'protocol must be one of: '.implode(', ', ProviderCatalog::protocols()).'.');
        }

        $existingBaseUrl = is_string($existing['base_url'] ?? null) && $existing['base_url'] !== '' ? $existing['base_url'] : null;
        $baseUrl = $entry['base_url'] ?? null;

        if (! is_string($baseUrl) || $baseUrl === '') {
            $baseUrl = $existingBaseUrl ?? ($catalog['default_base_url'] ?? null);
        }

        if (! is_string($baseUrl) || ! LlmConfigValidator::isSafeBaseUrl($baseUrl, $id)) {
            $this->fail($id, 'base_url', 'base_url must be a valid public http(s) URL (max 255 chars).');
        }

        $existingModel = is_string($existing['model'] ?? null) && $existing['model'] !== '' ? $existing['model'] : null;
        $model = $entry['model'] ?? null;

        if (! is_string($model) || $model === '') {
            $model = $existingModel ?? ($catalog['default_model'] ?? null);
        }

        if (! is_string($model) || trim($model) === '' || strlen($model) > 128) {
            $this->fail($id, 'model', 'model must be a non-empty string (max 128 chars).');
        }

        $model = trim($model);
        $enabled = array_key_exists('enabled', $entry) ? $entry['enabled'] : ($existing['enabled'] ?? true);

        if (! is_bool($enabled)) {
            $this->fail($id, 'enabled', 'enabled must be a boolean.');
        }

        $existingKey = is_string($existing['api_key'] ?? null) ? $existing['api_key'] : '';
        $rawKey = array_key_exists('api_key', $entry) ? $entry['api_key'] : null;

        if ($rawKey !== null && ! is_string($rawKey)) {
            $this->fail($id, 'api_key', 'api_key must be a string.');
        }

        $plainKey = is_string($rawKey) ? trim($rawKey) : '';

        if (strlen($plainKey) > 4096) {
            $this->fail($id, 'api_key', 'api_key must not exceed 4096 characters.');
        }

        if ($plainKey !== '') {
            try {
                $storedKey = $this->cipher->encrypt($plainKey);
            } catch (Throwable) {
                throw new LlmException('LLM_CONFIG_INVALID', 'Unable to encrypt the API key.', 500);
            }
        } else {
            $storedKey = $existingKey;
        }

        $requiresKey = $catalog !== null && $catalog['requires_api_key'];

        if ($enabled && $requiresKey && $storedKey === '') {
            throw new LlmException(
                'LLM_API_KEY_REQUIRED',
                "An API key is required for provider [{$id}].",
                422,
                ["providers.{$id}.api_key" => ['An API key is required for this provider.']],
            );
        }

        return [
            'protocol' => $protocol,
            'base_url' => $baseUrl,
            'model' => $model,
            'enabled' => $enabled,
            'api_key' => $storedKey,
        ];
    }

    private function fail(string $id, string $field, string $message): never
    {
        $key = $field === '' ? "providers.{$id}" : "providers.{$id}.{$field}";

        throw new LlmException('LLM_CONFIG_INVALID', "Invalid config for provider [{$id}]: {$message}", 422, [$key => [$message]]);
    }
}
