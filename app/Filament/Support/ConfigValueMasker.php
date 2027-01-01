<?php

namespace App\Filament\Support;

/**
 * Masks config values for admin display: LLM keys are never rendered (they are
 * managed through LlmConfigService) and audit-sensitive keys are redacted
 * recursively before reaching Blade.
 */
final class ConfigValueMasker
{
    public function mask(string $key, mixed $value): mixed
    {
        if (str_starts_with($key, 'llm.')) {
            return __('[LLM config hidden]');
        }

        return $this->redact($value);
    }

    public function redact(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $redacted = [];

        foreach ($value as $key => $item) {
            if (is_string($key) && $this->isSensitiveKey($key)) {
                $redacted[$key] = (string) config('audit.redacted_value', '[REDACTED]');

                continue;
            }

            $redacted[$key] = $this->redact($item);
        }

        return $redacted;
    }

    private function isSensitiveKey(string $key): bool
    {
        $normalized = $this->normalizeKey($key);
        $configured = config('audit.redact_keys', []);

        if (! is_array($configured)) {
            return false;
        }

        foreach ($configured as $sensitive) {
            if (! is_string($sensitive)) {
                continue;
            }

            $needle = $this->normalizeKey($sensitive);

            if ($needle !== '' && str_contains($normalized, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function normalizeKey(string $key): string
    {
        return strtolower(preg_replace('/[^A-Za-z0-9]+/', '', $key) ?? $key);
    }
}
