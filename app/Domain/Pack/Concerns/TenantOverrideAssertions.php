<?php

namespace App\Domain\Pack\Concerns;

use App\Domain\Pack\PackManifest;

/**
 * Shared payload assertion and manifest lookup helpers for tenant overrides.
 */
trait TenantOverrideAssertions
{
    /**
     * @return array<string, array<string, array<string, mixed>>>
     */
    private function entities(PackManifest $manifest): array
    {
        $entities = [];

        foreach ($manifest->entities() as $entity) {
            $key = $entity['key'] ?? null;
            if (! is_string($key) || $key === '') {
                continue;
            }
            $fields = [];
            $rawFields = $entity['fields'] ?? [];
            if (is_array($rawFields)) {
                foreach ($rawFields as $field) {
                    if (is_array($field) && is_string($field['key'] ?? null)) {
                        $fields[$field['key']] = $field;
                    }
                }
            }
            $entities[$key] = $fields;
        }

        return $entities;
    }

    /**
     * @param  list<array<string, mixed>>  $records
     * @return array<string, array<string, mixed>>
     */
    private function codeMap(array $records): array
    {
        $map = [];

        foreach ($records as $record) {
            $code = $record['code'] ?? null;
            if (is_string($code) && $code !== '') {
                $map[$code] = $record;
            }
        }

        return $map;
    }

    /**
     * @param  array<mixed>  $payload
     * @param  list<string>  $allowed
     * @param  list<string>  $issues
     */
    private function assertKeys(array $payload, array $allowed, string $label, array &$issues): void
    {
        foreach (array_keys($payload) as $key) {
            if (! is_string($key) || ! in_array($key, $allowed, true)) {
                $issues[] = 'Unsupported override key ['.(is_string($key) ? $key : (string) $key)."] for {$label} overrides.";
            }
        }
    }

    /**
     * @param  array<mixed>  $payload
     * @param  list<string>  $issues
     */
    private function assertLabel(array $payload, string $key, array &$issues): void
    {
        if (! array_key_exists($key, $payload)) {
            return;
        }
        $value = $payload[$key];
        if (! is_string($value) || trim($value) === '' || mb_strlen($value) > 128) {
            $issues[] = "Override [{$key}] must be a 1..128 character string.";
        }
    }

    /**
     * @param  array<mixed>  $payload
     * @param  list<string>  $issues
     */
    private function assertOptionalString(array $payload, string $key, int $max, array &$issues): void
    {
        if (! array_key_exists($key, $payload)) {
            return;
        }
        $value = $payload[$key];
        if (! is_string($value) || mb_strlen($value) > $max) {
            $issues[] = "Override [{$key}] must be a string of at most {$max} characters.";
        }
    }
}
