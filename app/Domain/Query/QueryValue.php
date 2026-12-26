<?php

namespace App\Domain\Query;

/**
 * Boundary validation for query DSL values: filter payloads and dates.
 */
final class QueryValue
{
    public static function assertFilterValue(string $op, mixed $value, bool $hasValue, string $path): void
    {
        if ($op === 'is_null') {
            if ($hasValue && ! is_bool($value)) {
                self::fail($path, 'is_null value must be a boolean.');
            }

            return;
        }

        if (! $hasValue) {
            self::fail($path, 'Filter value is required.');
        }

        if (in_array($op, ['eq', 'ne', 'gt', 'gte', 'lt', 'lte'], true)) {
            if (! self::isScalarValue($value)) {
                self::fail($path, 'Filter value must be a scalar value.');
            }

            return;
        }

        if (in_array($op, ['in', 'not_in'], true)) {
            if (! is_array($value) || ! array_is_list($value) || $value === [] || count($value) > 200) {
                self::fail($path, 'Filter value must be a non-empty list of at most 200 scalars.');
            }
            foreach ($value as $entry) {
                if (! self::isScalarValue($entry)) {
                    self::fail($path, 'Filter list values must be scalars.');
                }
            }

            return;
        }

        if ($op === 'between') {
            if (! is_array($value) || ! array_is_list($value) || count($value) !== 2
                || ! self::isScalarValue($value[0]) || ! self::isScalarValue($value[1])) {
                self::fail($path, 'between value must be a list of exactly two scalars.');
            }

            return;
        }

        if ($op === 'like') {
            if (! is_string($value) || trim($value) === '' || mb_strlen($value) > 200 || str_contains($value, "\0")) {
                self::fail($path, 'like value must be a non-empty string of at most 200 characters.');
            }
        }
    }

    public static function normalizeDate(mixed $value, string $path): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            self::fail($path, 'Date must use the YYYY-MM-DD format.');
        }

        [$year, $month, $day] = array_map('intval', explode('-', $value));
        if (! checkdate($month, $day, $year)) {
            self::fail($path, 'Date is invalid.');
        }

        return $value;
    }

    private static function isScalarValue(mixed $value): bool
    {
        if (is_string($value)) {
            return mb_strlen($value) <= 1000 && ! str_contains($value, "\0");
        }

        return is_int($value) || is_float($value) || is_bool($value);
    }

    /**
     * @return never
     */
    private static function fail(string $field, string $message): void
    {
        throw QueryException::validation([$field => [$message]]);
    }
}
