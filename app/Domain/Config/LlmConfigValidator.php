<?php

namespace App\Domain\Config;

use App\Domain\Llm\ProviderCatalog;

/**
 * Structural validation for llm.* config values stored through B14.
 *
 * llm.default_provider is "" or a provider id; llm.providers maps provider
 * ids to objects holding only protocol, base_url, model, enabled and api_key.
 * API keys are stored as ciphertext by LlmConfigService, so this validator
 * only checks the field shape and size.
 */
final class LlmConfigValidator
{
    private const PROVIDER_FIELDS = ['protocol', 'base_url', 'model', 'enabled', 'api_key'];

    /**
     * @throws ConfigValidationException
     */
    public function validate(string $key, mixed $value): void
    {
        if ($key === 'llm.default_provider') {
            if ($value === '') {
                return;
            }

            if (! is_string($value) || ! ProviderCatalog::isValidId($value)) {
                $this->fail($key, 'llm.default_provider must be empty or a provider id matching ^[a-z][a-z0-9_]{0,31}$.');
            }

            return;
        }

        if ($key === 'llm.providers') {
            $this->validateProviders($key, $value);

            return;
        }

        $this->fail($key, 'Unknown llm config key; allowed: llm.default_provider, llm.providers.');
    }

    public static function isValidBaseUrl(mixed $value): bool
    {
        if (! is_string($value) || $value === '' || strlen($value) > 255) {
            return false;
        }

        if (preg_match('/[\s\x00-\x1f\x7f]/', $value) === 1) {
            return false;
        }

        $parts = parse_url($value);

        if (! is_array($parts)) {
            return false;
        }

        $scheme = strtolower(is_string($parts['scheme'] ?? null) ? $parts['scheme'] : '');
        $host = $parts['host'] ?? null;

        if (! in_array($scheme, ['http', 'https'], true) || ! is_string($host) || $host === '') {
            return false;
        }

        return filter_var($value, FILTER_VALIDATE_URL) !== false;
    }

    /**
     * @throws ConfigValidationException
     */
    private function validateProviders(string $key, mixed $value): void
    {
        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            $this->fail($key, 'llm.providers must be an object mapping provider ids to provider config.');
        }

        foreach ($value as $id => $provider) {
            if (! is_string($id) || ! ProviderCatalog::isValidId($id)) {
                $this->fail($key, 'llm.providers keys must match ^[a-z][a-z0-9_]{0,31}$.');
            }

            if (! is_array($provider) || ($provider !== [] && array_is_list($provider))) {
                $this->fail($key, "llm.providers.{$id} must be an object.");
            }

            foreach (array_keys($provider) as $field) {
                if (! is_string($field) || ! in_array($field, self::PROVIDER_FIELDS, true)) {
                    $label = is_string($field) ? $field : (string) $field;
                    $this->fail($key, "llm.providers.{$id} has unknown field [{$label}].");
                }
            }

            if (array_key_exists('protocol', $provider)
                && (! is_string($provider['protocol']) || ! in_array($provider['protocol'], ProviderCatalog::protocols(), true))) {
                $this->fail($key, "llm.providers.{$id}.protocol must be one of: ".implode(', ', ProviderCatalog::protocols()).'.');
            }

            if (array_key_exists('base_url', $provider) && ! self::isValidBaseUrl($provider['base_url'])) {
                $this->fail($key, "llm.providers.{$id}.base_url must be a valid http(s) URL (max 255 chars).");
            }

            if (array_key_exists('model', $provider)
                && (! is_string($provider['model']) || trim($provider['model']) === '' || strlen($provider['model']) > 128)) {
                $this->fail($key, "llm.providers.{$id}.model must be a non-empty string (max 128 chars).");
            }

            if (array_key_exists('enabled', $provider) && ! is_bool($provider['enabled'])) {
                $this->fail($key, "llm.providers.{$id}.enabled must be a boolean.");
            }

            if (array_key_exists('api_key', $provider)
                && (! is_string($provider['api_key']) || strlen($provider['api_key']) > 4096)) {
                $this->fail($key, "llm.providers.{$id}.api_key must be a string (max 4096 chars).");
            }
        }
    }

    private function fail(string $key, string $message): never
    {
        throw new ConfigValidationException("[{$key}] {$message}");
    }
}
