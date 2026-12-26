<?php

namespace App\Domain\Auth\Rbac;

use Illuminate\Database\Eloquent\Model;

/**
 * Field and value helpers shared by DataScope query and in-memory matching.
 */
final class ScopeRecord
{
    private const COLUMN_PATTERN = '/^[a-z][a-z0-9_]{1,62}$/';

    /**
     * @param  array<mixed>|object  $record
     * @return list<string>
     */
    public static function fields(object|array $record): array
    {
        if ($record instanceof Model) {
            $keys = array_keys($record->getAttributes());
        } elseif (is_array($record)) {
            $keys = array_keys($record);
        } else {
            $keys = array_keys(get_object_vars($record));
        }

        $fields = [];

        foreach ($keys as $key) {
            if (is_string($key) && preg_match(self::COLUMN_PATTERN, $key) === 1) {
                $fields[] = $key;
            }
        }

        return array_values(array_unique($fields));
    }

    /**
     * @param  array<mixed>|object  $record
     */
    public static function value(object|array $record, string $field): mixed
    {
        if (is_array($record)) {
            return array_key_exists($field, $record) ? $record[$field] : null;
        }

        if ($record instanceof Model) {
            return $record->getAttribute($field);
        }

        return property_exists($record, $field) ? $record->{$field} : null;
    }

    public static function numericId(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/^\d+$/', $value) === 1) {
            return (int) $value;
        }

        return null;
    }

    public static function matchesUserId(mixed $value, int $userId): bool
    {
        return self::numericId($value) === $userId;
    }

    public static function likePrefix(string $prefix): string
    {
        return addcslashes($prefix, '\\%_').'%';
    }
}
