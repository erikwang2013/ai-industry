<?php

namespace App\Domain\Record;

use App\Domain\Tenancy\EntityDefinition;
use JsonException;

/**
 * Validated runtime view of one manifest entity: whitelisted fields, unique
 * keys, validation expressions and table metadata for schema-qualified writes.
 *
 * @phpstan-type FieldDef array<string, mixed>
 * @phpstan-type EntityValidation array{rule: string, expr: string|null}
 */
final class EntitySchema
{
    /**
     * @param  array<string, FieldDef>  $fields
     * @param  list<EntityValidation>  $validations
     * @param  list<list<string>>  $uniqueKeys
     * @param  list<string>  $tableColumns
     */
    public function __construct(
        public readonly int $tenantId,
        public readonly string $entityKey,
        public readonly string $schemaName,
        public readonly string $table,
        public readonly string $primaryKey,
        public readonly array $fields,
        public readonly array $validations,
        public readonly array $uniqueKeys,
        public readonly array $tableColumns,
        public readonly ?string $packId,
        public readonly ?string $packVersion,
    ) {}

    public function qualifiedTable(): string
    {
        return $this->schemaName.'.'.$this->table;
    }

    public function hasColumn(string $column): bool
    {
        return in_array($column, $this->tableColumns, true);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function field(string $key): ?array
    {
        return $this->fields[$key] ?? null;
    }

    public function fieldType(string $key): ?string
    {
        $type = $this->fields[$key]['type'] ?? null;

        return is_string($type) ? $type : null;
    }

    public function isSystemColumn(string $key): bool
    {
        return in_array($key, EntityDefinition::SYSTEM_COLUMNS, true);
    }

    /**
     * Convert a PHP-domain field value to its DB binding (jsonb is encoded).
     *
     * @throws RecordValidationException
     */
    public function toStorageValue(string $fieldKey, mixed $value): mixed
    {
        if ($value === null || $this->fieldType($fieldKey) !== 'json') {
            return $value;
        }

        if (is_string($value)) {
            return $value;
        }

        try {
            return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RecordValidationException([$fieldKey => ["Field [{$fieldKey}] must be valid JSON."]]);
        }
    }

    /**
     * Normalize a DB row for responses, events, validation and audit snapshots.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public function normalizeRow(array $row): array
    {
        foreach (['id', 'tenant_id', 'version', 'created_by', 'updated_by'] as $column) {
            if (array_key_exists($column, $row) && is_numeric($row[$column])) {
                $row[$column] = (int) $row[$column];
            }
        }

        foreach ($this->fields as $key => $field) {
            if (! array_key_exists($key, $row)) {
                continue;
            }

            $type = is_string($field['type'] ?? null) ? $field['type'] : null;
            $value = $row[$key];

            if ($type === 'json' && is_string($value) && $value !== '') {
                $decoded = json_decode($value, true);

                if (json_last_error() === JSON_ERROR_NONE) {
                    $row[$key] = $decoded;
                }
            } elseif (in_array($type, ['integer', 'bigint', 'reference', 'attachment'], true) && $value !== null) {
                if (is_int($value) || (is_string($value) && preg_match('/^-?[0-9]+$/', $value) === 1)) {
                    $row[$key] = (int) $value;
                }
            } elseif ($type === 'boolean' && $value !== null) {
                $row[$key] = match (true) {
                    is_bool($value) => $value,
                    $value === 1, $value === '1', $value === 't', $value === 'true' => true,
                    default => false,
                };
            }
        }

        return $row;
    }
}
