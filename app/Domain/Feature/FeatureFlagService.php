<?php

namespace App\Domain\Feature;

use App\Domain\Config\ConfigService;
use InvalidArgumentException;
use Throwable;

/**
 * Tenant + environment business feature kill switches.
 *
 * Effective state = global env switch && tenant B14 feature.<key>.enabled
 * (default true). FEATURE_<KEY>_ENABLED=false is a hard emergency stop that a
 * tenant cannot bypass.
 */
final class FeatureFlagService
{
    public function __construct(private readonly ConfigService $configs) {}

    /**
     * @return array<string, array<string, mixed>>
     */
    public function definitions(): array
    {
        $definitions = config('features.definitions', []);

        return is_array($definitions) ? $definitions : [];
    }

    /**
     * @return list<string>
     */
    public function keys(): array
    {
        return array_map('strval', array_keys($this->definitions()));
    }

    public function isKnown(string $key): bool
    {
        return array_key_exists($key, $this->definitions());
    }

    public function envEnabled(string $key): bool
    {
        if (! $this->isKnown($key)) {
            return true;
        }

        $name = $this->envName($key);
        $raw = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);

        if ($raw === false) {
            return true;
        }

        if (is_bool($raw)) {
            return $raw;
        }

        if (is_int($raw)) {
            return $raw !== 0;
        }

        $normalized = strtolower(trim((string) $raw));

        return ! in_array($normalized, ['0', 'false', 'off', 'no', 'disabled'], true);
    }

    public function tenantEnabled(string $key, ?int $tenantId): bool
    {
        if (! $this->isKnown($key)) {
            throw new InvalidArgumentException("Unknown feature kill switch [{$key}].");
        }

        if ($tenantId === null || $tenantId <= 0) {
            return true;
        }

        try {
            $value = $this->configs->get($tenantId, $this->configKey($key), null, true);
        } catch (Throwable) {
            return true;
        }

        if (is_bool($value)) {
            return $value;
        }

        if (is_array($value) && array_key_exists('enabled', $value)) {
            return (bool) $value['enabled'];
        }

        return true;
    }

    public function enabled(string $key, ?int $tenantId = null): bool
    {
        if (! $this->isKnown($key)) {
            throw new InvalidArgumentException("Unknown feature kill switch [{$key}].");
        }

        if (! $this->envEnabled($key)) {
            return false;
        }

        if (! $this->tenantEnabled($key, $tenantId)) {
            return false;
        }

        return $this->inRollout($key, $tenantId);
    }

    public function rolloutPercent(string $key, ?int $tenantId): int
    {
        if (! $this->isKnown($key)) {
            throw new InvalidArgumentException("Unknown feature kill switch [{$key}].");
        }

        if ($tenantId === null || $tenantId <= 0) {
            return 100;
        }

        try {
            $value = $this->configs->get($tenantId, $this->rolloutConfigKey($key), null, true);
        } catch (Throwable) {
            return 100;
        }

        if (is_int($value) || is_numeric($value)) {
            return max(0, min(100, (int) $value));
        }

        return 100;
    }

    public function inRollout(string $key, ?int $tenantId): bool
    {
        $percent = $this->rolloutPercent($key, $tenantId);

        if ($percent >= 100) {
            return true;
        }

        if ($percent <= 0 || $tenantId === null || $tenantId <= 0) {
            return false;
        }

        $bucket = (int) (hexdec(substr(hash('sha256', $key.':'.$tenantId), 0, 8)) % 100);

        return $bucket < $percent;
    }

    public function assertEnabled(string $key, ?int $tenantId = null, ?string $message = null): void
    {
        if (! $this->enabled($key, $tenantId)) {
            throw new FeatureDisabledException($key, $message);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function describeOne(string $key, ?int $tenantId): array
    {
        if (! $this->isKnown($key)) {
            throw new InvalidArgumentException("Unknown feature kill switch [{$key}].");
        }

        $definition = $this->definitions()[$key];
        $env = $this->envEnabled($key);
        $tenant = $this->tenantEnabled($key, $tenantId);
        $rollout = $this->rolloutPercent($key, $tenantId);
        $inRollout = $this->inRollout($key, $tenantId);
        $effective = $env && $tenant && $inRollout;

        return [
            'key' => $key,
            'name' => (string) __((string) ($definition['name'] ?? $key)),
            'category' => (string) ($definition['category'] ?? 'general'),
            'description' => (string) __((string) ($definition['description'] ?? '')),
            'config_key' => $this->configKey($key),
            'env_var' => $this->envName($key),
            'env_enabled' => $env,
            'tenant_enabled' => $tenant,
            'rollout_percent' => $rollout,
            'in_rollout' => $inRollout,
            'effective' => $effective,
            'source' => ! $env ? 'env' : (! $tenant ? 'tenant' : (! $inRollout ? 'rollout' : 'default')),
            'status' => $effective ? 'enabled' : 'disabled',
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function all(?int $tenantId): array
    {
        $items = [];

        foreach ($this->keys() as $key) {
            $items[] = $this->describeOne($key, $tenantId);
        }

        return $items;
    }

    /**
     * @return array<string, mixed>
     */
    public function setTenantEnabled(int $tenantId, string $key, bool $enabled, ?int $actorId = null): array
    {
        if (! $this->isKnown($key)) {
            throw new InvalidArgumentException("Unknown feature kill switch [{$key}].");
        }

        $this->configs->set(
            $tenantId,
            ConfigService::SCOPE_TENANT,
            null,
            $this->configKey($key),
            $enabled,
            $actorId,
            $enabled ? 'Feature kill switch enabled' : 'Feature kill switch disabled',
        );

        return $this->describeOne($key, $tenantId);
    }

    /**
     * @return array<string, mixed>
     */
    public function setTenantRollout(int $tenantId, string $key, int $percent, ?int $actorId = null): array
    {
        if (! $this->isKnown($key)) {
            throw new InvalidArgumentException("Unknown feature kill switch [{$key}].");
        }

        if ($percent < 0 || $percent > 100) {
            throw new InvalidArgumentException('Rollout percent must be between 0 and 100.');
        }

        $this->configs->set(
            $tenantId,
            ConfigService::SCOPE_TENANT,
            null,
            $this->rolloutConfigKey($key),
            $percent,
            $actorId,
            'Feature rollout percent updated',
        );

        return $this->describeOne($key, $tenantId);
    }

    public function configKey(string $key): string
    {
        return 'feature.'.$key.'.enabled';
    }

    public function rolloutConfigKey(string $key): string
    {
        return 'feature.'.$key.'.rollout_percent';
    }

    public function envName(string $key): string
    {
        return 'FEATURE_'.strtoupper($key).'_ENABLED';
    }
}
