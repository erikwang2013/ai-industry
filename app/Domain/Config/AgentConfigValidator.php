<?php

namespace App\Domain\Config;

/**
 * Structural validation for agent.* config values stored through B14:
 * agent.overrides (admin enable/limits/params overrides per agent code),
 * agent.versions (active prompt/schema versions per agent code) and
 * agent.cost (per-1k token unit prices used by AgentRunner).
 */
final class AgentConfigValidator
{
    private const CODE_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_.-]{0,31}$/';

    private const VERSION_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,31}$/';

    private const LIMIT_KEYS = ['max_tool_rounds', 'timeout_seconds', 'max_tokens', 'temperature'];

    /**
     * @throws ConfigValidationException
     */
    public function validate(string $key, mixed $value): void
    {
        if ($key === 'agent.overrides') {
            $this->validateOverrides($key, $value);

            return;
        }

        if ($key === 'agent.versions') {
            $this->validateVersions($key, $value);

            return;
        }

        if ($key === 'agent.cost') {
            $this->validateCost($key, $value);

            return;
        }

        $this->fail($key, 'Unknown agent config key; allowed: agent.overrides, agent.versions, agent.cost.');
    }

    private function validateOverrides(string $key, mixed $value): void
    {
        if (! $this->isObject($value)) {
            $this->fail($key, 'agent.overrides must be an object keyed by agent code.');
        }

        /** @var array<string, mixed> $map */
        $map = $value;

        foreach ($map as $code => $entry) {
            if (preg_match(self::CODE_PATTERN, (string) $code) !== 1) {
                $this->fail($key, "agent.overrides key [{$code}] is not a valid agent code.");
            }

            if (! $this->isObject($entry)) {
                $this->fail($key, "agent.overrides.{$code} must be an object.");
            }

            /** @var array<string, mixed> $fields */
            $fields = $entry;
            $allowed = ['enabled', 'limits', 'params'];

            foreach (array_keys($fields) as $field) {
                if (! in_array($field, $allowed, true)) {
                    $this->fail($key, "agent.overrides.{$code} has unknown field [{$field}]. Allowed: ".implode(', ', $allowed).'.');
                }
            }

            if (array_key_exists('enabled', $fields) && ! is_bool($fields['enabled'])) {
                $this->fail($key, "agent.overrides.{$code}.enabled must be a boolean.");
            }

            if (array_key_exists('limits', $fields)) {
                $this->validateLimits($key, "agent.overrides.{$code}.limits", $fields['limits']);
            }

            if (array_key_exists('params', $fields)) {
                if (! $this->isObject($fields['params'])) {
                    $this->fail($key, "agent.overrides.{$code}.params must be an object.");
                }

                $encoded = json_encode($fields['params'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

                if (! is_string($encoded) || strlen($encoded) > 8192) {
                    $this->fail($key, "agent.overrides.{$code}.params must be JSON-serializable and at most 8192 bytes.");
                }
            }
        }
    }

    private function validateLimits(string $key, string $label, mixed $limits): void
    {
        if (! $this->isObject($limits)) {
            $this->fail($key, "{$label} must be an object.");
        }

        /** @var array<string, mixed> $limits */
        foreach ($limits as $field => $value) {
            if (! in_array($field, self::LIMIT_KEYS, true)) {
                $this->fail($key, "{$label} has unknown field [{$field}]. Allowed: ".implode(', ', self::LIMIT_KEYS).'.');
            }

            $ok = match ($field) {
                'max_tool_rounds' => is_int($value) && $value >= 1 && $value <= 10,
                'timeout_seconds' => is_int($value) && $value >= 1 && $value <= 120,
                'max_tokens' => is_int($value) && $value >= 1 && $value <= 32768,
                'temperature' => (is_int($value) || is_float($value)) && is_finite((float) $value) && $value >= 0 && $value <= 2,
            };

            if (! $ok) {
                $this->fail($key, "{$label}.{$field} has an invalid value.");
            }
        }
    }

    private function validateVersions(string $key, mixed $value): void
    {
        if (! $this->isObject($value)) {
            $this->fail($key, 'agent.versions must be an object keyed by agent code.');
        }

        /** @var array<string, mixed> $map */
        $map = $value;

        foreach ($map as $code => $entry) {
            if (preg_match(self::CODE_PATTERN, (string) $code) !== 1) {
                $this->fail($key, "agent.versions key [{$code}] is not a valid agent code.");
            }

            if (! $this->isObject($entry) || $entry === []) {
                $this->fail($key, "agent.versions.{$code} must be a non-empty object.");
            }

            /** @var array<string, mixed> $fields */
            $fields = $entry;

            foreach ($fields as $field => $version) {
                if (! in_array($field, ['prompt_version', 'schema_version'], true)) {
                    $this->fail($key, "agent.versions.{$code} has unknown field [{$field}]. Allowed: prompt_version, schema_version.");
                }

                if (! is_string($version) || preg_match(self::VERSION_PATTERN, $version) !== 1) {
                    $this->fail($key, "agent.versions.{$code}.{$field} must be a version string (max 32 safe chars).");
                }
            }
        }
    }

    private function validateCost(string $key, mixed $value): void
    {
        if (! $this->isObject($value)) {
            $this->fail($key, 'agent.cost must be an object.');
        }

        /** @var array<string, mixed> $cost */
        $cost = $value;

        foreach ($cost as $field => $price) {
            if (! in_array($field, ['input_per_1k', 'output_per_1k'], true)) {
                $this->fail($key, "agent.cost has unknown field [{$field}]. Allowed: input_per_1k, output_per_1k.");
            }

            if ((! is_int($price) && ! is_float($price)) || ! is_finite((float) $price) || $price < 0 || $price > 1000000) {
                $this->fail($key, "agent.cost.{$field} must be a number between 0 and 1000000.");
            }
        }
    }

    private function isObject(mixed $value): bool
    {
        return is_array($value) && ($value === [] || ! array_is_list($value));
    }

    private function fail(string $key, string $message): never
    {
        throw new ConfigValidationException("[{$key}] {$message}");
    }
}
