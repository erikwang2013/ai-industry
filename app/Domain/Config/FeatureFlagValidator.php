<?php

namespace App\Domain\Config;

/**
 * Validates B14 feature.<key>.enabled switch values against config/features.php.
 */
final class FeatureFlagValidator
{
    /**
     * @throws ConfigValidationException
     */
    public function validate(string $key, mixed $value): void
    {
        if (preg_match('/^feature\.([a-z][a-z0-9_]*)\.enabled$/', $key, $matches) !== 1) {
            throw new ConfigValidationException("[{$key}] Feature config must match feature.<key>.enabled.");
        }

        $feature = $matches[1];
        $definitions = config('features.definitions', []);

        if (! is_array($definitions) || ! array_key_exists($feature, $definitions)) {
            throw new ConfigValidationException("[{$key}] Unknown feature kill switch [{$feature}].");
        }

        if (! is_bool($value)) {
            throw new ConfigValidationException("[{$key}] Feature kill switch value must be a boolean.");
        }
    }
}
