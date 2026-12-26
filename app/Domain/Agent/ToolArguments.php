<?php

namespace App\Domain\Agent;

/**
 * Strict argument-shape helpers for ToolGateway handlers. All failures throw
 * ToolException::invalidArguments with field-level messages and never echo
 * unbounded attacker-controlled input.
 */
final class ToolArguments
{
    public const IDENTIFIER_PATTERN = '/^[a-z][a-z0-9_]{0,62}$/';

    /**
     * @param  array<mixed>  $args
     * @param  list<string>  $allowed
     */
    public static function assertKeys(array $args, array $allowed): void
    {
        foreach (array_keys($args) as $key) {
            if (! is_string($key) || ! in_array($key, $allowed, true)) {
                $label = is_string($key) && preg_match('/^[A-Za-z0-9_.-]{1,40}$/', $key) === 1 ? $key : 'unknown';
                self::invalid('arguments', "Argument [{$label}] is not allowed.");
            }
        }
    }

    /**
     * @param  array<mixed>  $args
     */
    public static function requiredString(array $args, string $key, int $max = 200): string
    {
        $value = self::optionalString($args, $key, $max);
        if ($value === null) {
            self::invalid($key, "{$key} is required.");
        }

        return $value;
    }

    /**
     * @param  array<mixed>  $args
     */
    public static function optionalString(array $args, string $key, int $max = 200): ?string
    {
        if (! array_key_exists($key, $args) || $args[$key] === null) {
            return null;
        }

        $value = $args[$key];
        if (! is_string($value)) {
            self::invalid($key, "{$key} must be a string.");
        }
        $trimmed = trim($value);
        if ($trimmed === '' || mb_strlen($trimmed) > $max || str_contains($trimmed, "\0")) {
            self::invalid($key, "{$key} must be 1..{$max} characters.");
        }

        return $trimmed;
    }

    /**
     * @param  array<mixed>  $args
     */
    public static function identifier(array $args, string $key): string
    {
        $value = self::requiredString($args, $key, 63);
        if (preg_match(self::IDENTIFIER_PATTERN, $value) !== 1) {
            self::invalid($key, "{$key} identifier is invalid.");
        }

        return $value;
    }

    /**
     * @param  array<mixed>  $args
     */
    public static function requiredPositiveInt(array $args, string $key): int
    {
        if (! array_key_exists($key, $args)) {
            self::invalid($key, "{$key} is required.");
        }

        return self::positiveInt($args[$key], $key);
    }

    public static function positiveInt(mixed $value, string $key): int
    {
        if (! is_int($value) || $value < 1) {
            self::invalid($key, "{$key} must be a positive integer.");
        }

        return $value;
    }

    /**
     * @param  array<mixed>  $args
     */
    public static function optionalPositiveInt(array $args, string $key): ?int
    {
        if (! array_key_exists($key, $args) || $args[$key] === null) {
            return null;
        }

        return self::positiveInt($args[$key], $key);
    }

    /**
     * @param  array<mixed>  $args
     */
    public static function optionalBool(array $args, string $key): ?bool
    {
        if (! array_key_exists($key, $args) || $args[$key] === null) {
            return null;
        }
        if (! is_bool($args[$key])) {
            self::invalid($key, "{$key} must be a boolean.");
        }

        return $args[$key];
    }

    /**
     * @param  array<mixed>  $args
     */
    public static function requiredDate(array $args, string $key): string
    {
        $value = self::requiredString($args, $key, 10);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            self::invalid($key, "{$key} must use the YYYY-MM-DD format.");
        }
        [$year, $month, $day] = array_map('intval', explode('-', $value));
        if (! checkdate($month, $day, $year)) {
            self::invalid($key, "{$key} is invalid.");
        }

        return $value;
    }

    /**
     * @return never
     */
    public static function invalid(string $field, string $message): void
    {
        throw ToolException::invalidArguments([$field => [$message]]);
    }
}
