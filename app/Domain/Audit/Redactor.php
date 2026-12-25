<?php

namespace App\Domain\Audit;

class Redactor
{
    public const DEFAULT_REPLACEMENT = '[REDACTED]';

    /**
     * Recursively redact sensitive keys in a before/after snapshot.
     *
     * Keys are matched case- and separator-insensitively against
     * config('audit.redact_keys') as fragments, so password_confirmation,
     * apiKey and mobile all match. Values nested under list keys are recursed.
     *
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    public function redact(array $data): array
    {
        $redacted = [];

        foreach ($data as $key => $value) {
            if (is_string($key) && $this->isSensitive($key)) {
                $redacted[$key] = $this->replacement();

                continue;
            }

            $redacted[$key] = is_array($value) ? $this->redact($value) : $value;
        }

        return $redacted;
    }

    private function isSensitive(string $key): bool
    {
        $normalized = self::normalize($key);

        foreach ($this->sensitiveKeys() as $sensitive) {
            if (str_contains($normalized, $sensitive)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function sensitiveKeys(): array
    {
        $configured = config('audit.redact_keys', []);
        $keys = [];

        if (is_array($configured)) {
            foreach ($configured as $key) {
                if (is_string($key)) {
                    $normalized = self::normalize($key);

                    if ($normalized !== '') {
                        $keys[] = $normalized;
                    }
                }
            }
        }

        return $keys;
    }

    private function replacement(): string
    {
        $value = config('audit.redacted_value', self::DEFAULT_REPLACEMENT);

        return is_string($value) && $value !== '' ? $value : self::DEFAULT_REPLACEMENT;
    }

    private static function normalize(string $key): string
    {
        return strtolower(preg_replace('/[^A-Za-z0-9]+/', '', $key) ?? $key);
    }
}
