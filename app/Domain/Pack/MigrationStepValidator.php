<?php

namespace App\Domain\Pack;

use App\Domain\Meta\FieldTypeMapper;
use App\Domain\Tenancy\EntityDefinition;
use App\Domain\Tenancy\SchemaManager;
use InvalidArgumentException;

/**
 * Strict pre-execution validation for declarative migration steps.
 *
 * Simulates column additions across blocks so later steps can reference newly
 * added columns, and rejects unknown identifiers, unknown columns and types
 * that FieldTypeMapper does not persist.
 */
final class MigrationStepValidator
{
    public function __construct(
        private readonly FieldTypeMapper $fieldTypes = new FieldTypeMapper,
    ) {}

    /**
     * @param  array<string, mixed>  $step
     * @param  array<string, string>  $tables  entity key => table name
     * @param  array<string, array<string, true>>  $columns  entity key => column set
     * @param  array<string, string>  $tablesByName  table name => entity key
     */
    public function validate(
        string $type,
        array $step,
        string $version,
        int $index,
        array $tables,
        array &$columns,
        array $tablesByName,
        string $packId,
    ): void {
        $context = "migration [{$version}] step [{$index}] ({$type})";

        if ($type === 'add_column') {
            $entityKey = $this->requireEntityKey($step, $tables, $context, $type);
            $field = $step['field'] ?? null;

            if (! $this->isMap($field)) {
                throw new InvalidArgumentException("{$context}: add_column requires a field mapping.");
            }

            $fieldKey = $field['key'] ?? null;

            if (! is_string($fieldKey)) {
                throw new InvalidArgumentException("{$context}: add_column field key must be a string.");
            }

            SchemaManager::assertColumnIdentifier($fieldKey);

            if (in_array($fieldKey, EntityDefinition::SYSTEM_COLUMNS, true)) {
                throw new InvalidArgumentException("{$context}: Field [{$fieldKey}] must not redefine a system column.");
            }

            if (isset($columns[$entityKey][$fieldKey])) {
                throw new InvalidArgumentException(
                    "{$context}: Field [{$fieldKey}] already exists on entity [{$entityKey}]."
                );
            }

            $fieldType = $field['type'] ?? null;

            if (! is_string($fieldType)) {
                throw new InvalidArgumentException("{$context}: add_column field type must be a string.");
            }

            if ($fieldType === 'computed') {
                throw new InvalidArgumentException("{$context}: Computed field [{$fieldKey}] is not persisted.");
            }

            if ($fieldType === 'reference') {
                $ref = $field['ref'] ?? null;

                if (! is_string($ref) || $ref === '') {
                    throw new InvalidArgumentException("{$context}: Reference column must declare ref.");
                }

                $this->assertReferenceTarget($ref, $tables, $tablesByName, $context);
            }

            $this->fieldTypes->columnDefinition($fieldKey, $field);
            $columns[$entityKey][$fieldKey] = true;

            return;
        }

        if ($type === 'add_index' || $type === 'create_index') {
            $entityKey = $this->requireEntityKey($step, $tables, $context, $type);
            $indexColumns = $step['columns'] ?? null;

            if (! is_array($indexColumns) || ! array_is_list($indexColumns) || $indexColumns === []) {
                throw new InvalidArgumentException("{$context}: requires a non-empty columns list.");
            }

            foreach ($indexColumns as $column) {
                if (! is_string($column)) {
                    throw new InvalidArgumentException("{$context}: Index column must be a string.");
                }

                SchemaManager::assertColumnIdentifier($column);

                if (! isset($columns[$entityKey][$column])) {
                    throw new InvalidArgumentException(
                        "{$context}: Index column [{$column}] does not exist on entity [{$entityKey}]."
                    );
                }
            }

            if (array_key_exists('name', $step)) {
                $name = $step['name'];

                if (! is_string($name)) {
                    throw new InvalidArgumentException("{$context}: Index name must be a string.");
                }

                SchemaManager::assertIdentifier($name, 'index name');
            }

            return;
        }

        if ($type === 'alter_column_nullable') {
            $entityKey = $this->requireEntityKey($step, $tables, $context, $type);
            $fieldKey = $step['field'] ?? null;

            if (! is_string($fieldKey)) {
                throw new InvalidArgumentException("{$context}: alter_column_nullable field must be a string.");
            }

            SchemaManager::assertColumnIdentifier($fieldKey);

            if (! isset($columns[$entityKey][$fieldKey])) {
                throw new InvalidArgumentException(
                    "{$context}: Field [{$fieldKey}] does not exist on entity [{$entityKey}]."
                );
            }

            if (! is_bool($step['nullable'] ?? null)) {
                throw new InvalidArgumentException("{$context}: alter_column_nullable requires a boolean nullable.");
            }

            return;
        }

        if ($type === 'add_dictionary_item') {
            $dictCode = $step['dict_code'] ?? null;

            if (! is_string($dictCode) || preg_match(PackManifestValidator::DICTIONARY_CODE_PATTERN, $dictCode) !== 1
                || strlen($dictCode) > 64) {
                throw new InvalidArgumentException("{$context}: dict_code must match <PACK>.<name> within 64 chars.");
            }

            if (! str_starts_with($dictCode, $packId.'.')) {
                throw new InvalidArgumentException("{$context}: dict_code must be namespaced under {$packId}.");
            }

            $itemCode = $step['item_code'] ?? null;

            if (! is_string($itemCode) || preg_match('/^[A-Za-z0-9_.-]+$/', $itemCode) !== 1 || strlen($itemCode) > 64) {
                throw new InvalidArgumentException("{$context}: item_code is required (max 64 chars).");
            }

            $itemLabel = $step['item_label'] ?? null;

            if (! is_string($itemLabel) || trim($itemLabel) === '' || mb_strlen($itemLabel) > 128) {
                throw new InvalidArgumentException("{$context}: item_label is required (max 128 chars).");
            }

            if (array_key_exists('sort', $step) && (! is_int($step['sort']) || $step['sort'] < 0)) {
                throw new InvalidArgumentException("{$context}: sort must be a non-negative integer.");
            }

            return;
        }

        if ($type === 'data_map') {
            if (! array_key_exists('source', $step) || ! array_key_exists('target', $step)) {
                throw new InvalidArgumentException("{$context}: data_map requires source and target.");
            }

            return;
        }

        throw new InvalidArgumentException("{$context}: Step type is not supported.");
    }

    /**
     * Records a column added in a skipped (already-applied) block for later steps.
     *
     * @param  array<string, mixed>  $step
     * @param  array<string, string>  $tables
     * @param  array<string, array<string, true>>  $columns
     */
    public function recordSkippedAddColumn(array $step, array $tables, array &$columns): void
    {
        $entityKey = $step['entity'] ?? null;

        if (! is_string($entityKey) || ! isset($tables[$entityKey])) {
            throw new InvalidArgumentException('Skipped add_column references unknown entity.');
        }

        $field = $step['field'] ?? null;

        if (! $this->isMap($field)) {
            throw new InvalidArgumentException('Skipped add_column requires a field mapping.');
        }

        $fieldKey = $field['key'] ?? null;

        if (! is_string($fieldKey)) {
            throw new InvalidArgumentException('Skipped add_column field key must be a string.');
        }

        SchemaManager::assertColumnIdentifier($fieldKey);

        if (in_array($fieldKey, EntityDefinition::SYSTEM_COLUMNS, true)
            || isset($columns[$entityKey][$fieldKey])) {
            throw new InvalidArgumentException("Column [{$fieldKey}] already exists on entity [{$entityKey}].");
        }

        $columns[$entityKey][$fieldKey] = true;
    }

    /**
     * @param  array<string, mixed>  $step
     * @param  array<string, string>  $tables
     */
    private function requireEntityKey(array $step, array $tables, string $context, string $type): string
    {
        $entityKey = $step['entity'] ?? null;

        if (! is_string($entityKey) || ! isset($tables[$entityKey])) {
            $label = is_string($entityKey) ? $entityKey : gettype($entityKey);
            throw new InvalidArgumentException("{$context}: {$type} references unknown entity [{$label}].");
        }

        return $entityKey;
    }

    /**
     * @param  array<string, string>  $tables
     * @param  array<string, string>  $tablesByName
     */
    private function assertReferenceTarget(string $ref, array $tables, array $tablesByName, string $context): void
    {
        if (! SchemaManager::isValidIdentifier($ref)) {
            throw new InvalidArgumentException("{$context}: Reference target [{$ref}] is not a valid identifier.");
        }

        if (str_starts_with($ref, 'sys_') || str_starts_with($ref, 'core_')) {
            if (preg_match('/^(sys|core)_[a-z][a-z0-9_]{1,62}$/', $ref) !== 1) {
                throw new InvalidArgumentException(
                    "{$context}: Reference target [{$ref}] must be a valid sys_/core_ identifier."
                );
            }

            return;
        }

        if (! isset($tables[$ref]) && ! isset($tablesByName[$ref])) {
            throw new InvalidArgumentException("{$context}: Reference target [{$ref}] is not declared in entities.");
        }
    }

    private function isMap(mixed $value): bool
    {
        return is_array($value) && ! array_is_list($value);
    }
}
