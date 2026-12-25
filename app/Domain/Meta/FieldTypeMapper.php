<?php

namespace App\Domain\Meta;

use App\Domain\Tenancy\SchemaManager;
use InvalidArgumentException;

/**
 * Maps manifest field definitions to PostgreSQL column definitions (design 00 §3.3).
 *
 * String length defaults to 128 and boolean columns default to false. Decimal
 * columns require explicit precision (1-38) and scale (0-precision), matching
 * PackManifestValidator. Enum columns are varchar(32): dictionary-backed enums
 * get no DB check so items can be disabled/extended at runtime; enums with an
 * inline values whitelist get a check constraint. Computed fields are not
 * persisted and have no SQL type.
 */
final class FieldTypeMapper
{
    public const DEFAULT_STRING_LENGTH = 128;

    public const ENUM_LENGTH = 32;

    private const MAX_STRING_LENGTH = 4000;

    private const MAX_DECIMAL_PRECISION = 38;

    private const DEFAULT_FIELD_TYPES = [
        'string', 'text', 'integer', 'bigint', 'decimal', 'boolean',
        'date', 'datetime', 'enum', 'reference', 'attachment', 'json', 'computed',
    ];

    /**
     * @param  array<string, mixed>  $field
     */
    public function sqlType(array $field): string
    {
        $type = $this->type($field);

        if ($type === 'computed') {
            throw new InvalidArgumentException('Field type [computed] is not persisted and has no SQL type.');
        }

        return match ($type) {
            'string' => 'varchar('.$this->stringLength($field).')',
            'text' => 'text',
            'integer' => 'integer',
            'bigint' => 'bigint',
            'decimal' => $this->decimalType($field),
            'boolean' => 'boolean',
            'date' => 'date',
            'datetime' => 'timestamptz',
            'enum' => 'varchar('.self::ENUM_LENGTH.')',
            'reference', 'attachment' => 'bigint',
            'json' => 'jsonb',
            default => throw new InvalidArgumentException("Field type [{$type}] is not supported."),
        };
    }

    /**
     * @param  array<string, mixed>  $field
     */
    public function isPersisted(array $field): bool
    {
        return $this->type($field) !== 'computed';
    }

    /**
     * @param  array<string, mixed>  $field
     */
    public function isNullable(array $field): bool
    {
        if (array_key_exists('required', $field) && ! is_bool($field['required'])) {
            throw new InvalidArgumentException('Field [required] must be a boolean.');
        }

        return ($field['required'] ?? false) !== true;
    }

    /**
     * @param  array<string, mixed>  $field
     */
    public function defaultValue(array $field): ?string
    {
        return $this->type($field) === 'boolean' ? 'false' : null;
    }

    /**
     * Full quoted column definition (name, type, nullability, default, enum check).
     *
     * @param  array<string, mixed>  $field
     */
    public function columnDefinition(string $column, array $field): string
    {
        SchemaManager::assertColumnIdentifier($column);

        $definition = $this->quote($column).' '.$this->sqlType($field);

        if (! $this->isNullable($field)) {
            $definition .= ' not null';
        }

        $default = $this->defaultValue($field);

        if ($default !== null) {
            $definition .= ' default '.$default;
        }

        $check = $this->enumCheck($column, $field);

        if ($check !== null) {
            $definition .= ' check ('.$check.')';
        }

        return $definition;
    }

    /**
     * @param  array<string, mixed>  $field
     */
    private function type(array $field): string
    {
        $type = $field['type'] ?? null;

        if (! is_string($type) || ! in_array($type, $this->allowedTypes(), true)) {
            $label = is_string($type) ? $type : gettype($type);
            throw new InvalidArgumentException("Field type [{$label}] is not whitelisted.");
        }

        return $type;
    }

    /**
     * @return list<string>
     */
    private function allowedTypes(): array
    {
        $configured = config('pack.field_types', self::DEFAULT_FIELD_TYPES);

        if (! is_array($configured)) {
            return self::DEFAULT_FIELD_TYPES;
        }

        return array_values(array_filter($configured, 'is_string'));
    }

    /**
     * @param  array<string, mixed>  $field
     */
    private function stringLength(array $field): int
    {
        if (! array_key_exists('length', $field)) {
            return self::DEFAULT_STRING_LENGTH;
        }

        $length = $field['length'];

        if (! is_int($length) || $length < 1 || $length > self::MAX_STRING_LENGTH) {
            throw new InvalidArgumentException('string length must be an integer between 1 and 4000.');
        }

        return $length;
    }

    /**
     * @param  array<string, mixed>  $field
     */
    private function decimalType(array $field): string
    {
        $precision = $field['precision'] ?? null;
        $scale = $field['scale'] ?? null;

        if (! is_int($precision) || $precision < 1 || $precision > self::MAX_DECIMAL_PRECISION) {
            throw new InvalidArgumentException('decimal precision is required (1-38).');
        }

        if (! is_int($scale) || $scale < 0 || $scale > $precision) {
            throw new InvalidArgumentException('decimal scale is required and must be <= precision.');
        }

        return "numeric({$precision},{$scale})";
    }

    /**
     * @param  array<string, mixed>  $field
     */
    private function enumCheck(string $column, array $field): ?string
    {
        if ($this->type($field) !== 'enum') {
            return null;
        }

        $dictionary = $field['dictionary'] ?? null;

        if ($dictionary !== null) {
            if (! is_string($dictionary) || $dictionary === '') {
                throw new InvalidArgumentException('Enum field [dictionary] must be a non-empty string.');
            }

            return null;
        }

        $values = $field['values'] ?? null;

        if (! is_array($values) || ! array_is_list($values) || $values === []) {
            throw new InvalidArgumentException('Enum field must declare dictionary or values.');
        }

        $clean = [];

        foreach ($values as $value) {
            if (! is_string($value) || $value === '') {
                throw new InvalidArgumentException('Enum values must be non-empty strings.');
            }

            if (str_contains($value, "\0")) {
                throw new InvalidArgumentException('Enum values must not contain NUL bytes.');
            }

            if (mb_strlen($value) > self::ENUM_LENGTH) {
                throw new InvalidArgumentException('Enum values must be at most 32 characters.');
            }

            if (in_array($value, $clean, true)) {
                throw new InvalidArgumentException("Duplicate enum value [{$value}].");
            }

            $clean[] = $value;
        }

        $literals = array_map(
            static fn (string $value): string => "'".str_replace("'", "''", $value)."'",
            $clean,
        );

        return $this->quote($column).' in ('.implode(', ', $literals).')';
    }

    private function quote(string $identifier): string
    {
        return '"'.str_replace('"', '""', $identifier).'"';
    }
}
