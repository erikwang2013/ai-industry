<?php

namespace App\Domain\Config;

use App\Domain\Llm\LlmException;
use App\Domain\Llm\ProviderCatalog;
use JsonException;

/**
 * Structural validation for llm.* config values stored through B14.
 *
 * llm.default_provider is "" or a provider id; llm.providers maps provider
 * ids to objects holding only protocol, base_url, model, enabled and api_key;
 * llm.redaction holds the tenant redaction policy (non-empty object/array).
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

        if ($key === 'llm.redaction') {
            $this->validateRedaction($key, $value);

            return;
        }

        $this->fail($key, 'Unknown llm config key; allowed: llm.default_provider, llm.providers, llm.redaction.');
    }

    public static function isSafeBaseUrl(mixed $value, ?string $providerId = null): bool
    {
        if (! self::isValidBaseUrl($value)) {
            return false;
        }

        if ((bool) config('llm.allow_private_networks', false)) {
            return true;
        }

        $host = strtolower(trim((string) (parse_url((string) $value, PHP_URL_HOST) ?? ''), '[]'));
        if ($host === '') {
            return false;
        }

        $isLocalCatalogProvider = $providerId !== null
            && ProviderCatalog::get($providerId) !== null
            && ProviderCatalog::get($providerId)['category'] === 'local';

        if ($isLocalCatalogProvider && in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
            return true;
        }

        if (in_array($host, ['localhost', 'metadata.google.internal', 'metadata', 'instance-data'], true)
            || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.internal')) {
            return false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return self::isPublicIp($host);
        }

        // Reject IPv4 shorthand/octal/hex forms (127.1, 2130706433, 0177.0.0.1, 0x7f000001).
        if (preg_match('/^(?:0x[0-9a-f]+|[0-9]+)(?:\.(?:0x[0-9a-f]+|[0-9]+))*$/', $host) === 1) {
            return false;
        }

        $ips = self::resolveHostIps($host);

        if ($ips === []) {
            // Offline test suites use reserved .example hostnames; production fails closed.
            return function_exists('app') && app()->runningUnitTests();
        }

        foreach ($ips as $ip) {
            if (! self::isPublicIp($ip)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Build a CURLOPT_RESOLVE entry pinning the URL hostname to a validated
     * public IP so the HTTP client cannot be DNS-rebound to an internal
     * address between validation and connect. Returns null when no pinning is
     * required (literal IP, local catalog loopback provider, private networks
     * explicitly allowed, or unresolvable hostnames in unit tests).
     *
     * @throws LlmException when the host no longer resolves to public IPs
     */
    public static function resolvePin(string $url, ?string $providerId = null): ?string
    {
        if ((bool) config('llm.allow_private_networks', false)) {
            return null;
        }

        $parts = parse_url($url);

        if (! is_array($parts)) {
            return null;
        }

        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));

        if ($host === '' || filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return null;
        }

        $localProvider = $providerId !== null
            && ProviderCatalog::get($providerId) !== null
            && ProviderCatalog::get($providerId)['category'] === 'local';

        if ($localProvider && in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
            return null;
        }

        $ips = self::resolveHostIps($host);

        if ($ips === []) {
            if (function_exists('app') && app()->runningUnitTests()) {
                return null;
            }

            throw new LlmException(
                'LLM_PROVIDER_BLOCKED',
                'LLM provider ['.($providerId ?? $host).'] does not resolve to a public address.',
                502,
            );
        }

        foreach ($ips as $ip) {
            if (self::isPublicIp($ip)) {
                $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
                $port = is_int($parts['port'] ?? null) ? (int) $parts['port'] : ($scheme === 'http' ? 80 : 443);
                $address = str_contains($ip, ':') ? '['.$ip.']' : $ip;

                return $host.':'.$port.':'.$address;
            }
        }

        throw new LlmException(
            'LLM_PROVIDER_BLOCKED',
            'LLM provider ['.($providerId ?? $host).'] resolves to a non-public address.',
            502,
        );
    }

    /**
     * @return list<string>
     */
    private static function resolveHostIps(string $host): array
    {
        $ips = [];
        $v4 = @gethostbynamel($host);

        if (is_array($v4)) {
            foreach ($v4 as $ip) {
                $ips[] = $ip;
            }
        }

        if (function_exists('dns_get_record')) {
            $records = @dns_get_record($host, DNS_AAAA);

            if (is_array($records)) {
                foreach ($records as $record) {
                    if (is_string($record['ipv6'] ?? null)) {
                        $ips[] = $record['ipv6'];
                    }
                }
            }
        }

        return array_values(array_unique($ips));
    }

    private static function isPublicIp(string $ip): bool
    {
        $ip = trim($ip, '[]');

        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        $lower = strtolower($ip);

        if (str_starts_with($lower, '::ffff:')) {
            $mapped = substr($lower, 7);

            if (filter_var($mapped, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                return self::isPublicIp($mapped);
            }
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        if (str_starts_with($ip, '169.254.') || str_starts_with($lower, 'ff')) {
            return false;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $long = ip2long($ip);

            if ($long !== false && (($long >> 24) & 0xFF) >= 224) {
                return false;
            }
        }

        return true;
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

            if (array_key_exists('base_url', $provider) && ! self::isSafeBaseUrl($provider['base_url'], $id)) {
                $this->fail($key, "llm.providers.{$id}.base_url must be a valid public http(s) URL (max 255 chars).");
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

    private function validateRedaction(string $key, mixed $value): void
    {
        if (! is_array($value) || $value === []) {
            $this->fail($key, 'llm.redaction must be a non-empty object or array.');
        }

        $this->assertJsonSafe($key, $value, 'llm.redaction');

        try {
            json_encode($value, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $this->fail($key, 'llm.redaction must be JSON serializable.');
        }
    }

    private function assertJsonSafe(string $key, mixed $value, string $path): void
    {
        if (is_array($value)) {
            foreach ($value as $itemKey => $item) {
                $childPath = is_string($itemKey) ? "{$path}.{$itemKey}" : "{$path}[{$itemKey}]";
                $this->assertJsonSafe($key, $item, $childPath);
            }

            return;
        }

        if (is_object($value) || is_resource($value)) {
            $this->fail($key, "{$path} contains a value that is not JSON serializable.");
        }

        if (is_float($value) && ! is_finite($value)) {
            $this->fail($key, "{$path} contains a non-finite number.");
        }

        if (is_string($value) && preg_match('//u', $value) !== 1) {
            $this->fail($key, "{$path} contains invalid UTF-8.");
        }
    }

    private function fail(string $key, string $message): never
    {
        throw new ConfigValidationException("[{$key}] {$message}");
    }
}
