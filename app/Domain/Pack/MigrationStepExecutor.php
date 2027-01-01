<?php

namespace App\Domain\Pack;

use App\Domain\Meta\FieldTypeMapper;
use Illuminate\Database\Connection;
use InvalidArgumentException;

/**
 * Executes one pre-validated declarative migration step against PostgreSQL.
 */
final class MigrationStepExecutor
{
    public function __construct(
        private readonly FieldTypeMapper $fieldTypes = new FieldTypeMapper,
    ) {}

    /**
     * @param  array<string, mixed>  $step
     * @param  array<string, string>  $tables  entity key => table name
     * @param  array<string, array<string, true>>  $columns  entity key => column set
     */
    public function execute(
        array $step,
        string $type,
        string $schema,
        int $tenantId,
        string $packId,
        array $tables,
        array &$columns,
        Connection $db,
    ): string {
        $quotedSchema = SqlNaming::quote($schema);
        $context = "migration step ({$type})";
        $tablePrefix = (string) $db->getTablePrefix();

        if ($type === 'add_column') {
            $entityKey = $this->requireEntityKey($step, $tables, $context, $type);
            $field = $step['field'] ?? null;

            if (! is_array($field)) {
                throw new InvalidArgumentException("{$context}: add_column requires a field mapping.");
            }

            $fieldKey = $field['key'] ?? null;

            if (! is_string($fieldKey)) {
                throw new InvalidArgumentException("{$context}: add_column field key must be a string.");
            }

            // shortcut: add_column creates the column only; constraints/indexes need their own steps.
            $definition = $this->fieldTypes->columnDefinition($fieldKey, $field);
            $db->statement(
                'alter table '.$quotedSchema.'.'.SqlNaming::quote($tablePrefix.$tables[$entityKey]).' add column '.$definition
            );
            $columns[$entityKey][$fieldKey] = true;

            return "added column {$fieldKey}";
        }

        if ($type === 'add_index' || $type === 'create_index') {
            $entityKey = $this->requireEntityKey($step, $tables, $context, $type);
            $indexColumns = $step['columns'] ?? [];

            if (! is_array($indexColumns)) {
                throw new InvalidArgumentException("{$context}: columns must be a list.");
            }

            $quotedColumns = [];

            foreach ($indexColumns as $column) {
                $quotedColumns[] = SqlNaming::quote((string) $column);
            }

            $table = $tables[$entityKey];
            $name = $step['name'] ?? null;

            if (! is_string($name)) {
                $name = SqlNaming::fit('idx_'.$table.'_'.implode('_', array_map('strval', $indexColumns)));
            }

            // Index names are schema-global: fail with a clear message instead of
            // a raw "relation already exists" when colliding with a DDL-generated index.
            $existing = $db->selectOne(
                "select 1 as found from pg_catalog.pg_class c join pg_catalog.pg_namespace n on n.oid = c.relnamespace
                 where n.nspname = ? and c.relname = ? and c.relkind in ('i', 'I')",
                [$schema, $name],
            );

            if ($existing !== null) {
                throw new InvalidArgumentException("{$context}: index [{$name}] already exists in schema [{$schema}].");
            }

            $db->statement(
                'create index '.SqlNaming::quote($name).' on '.$quotedSchema.'.'.SqlNaming::quote($tablePrefix.$table)
                .' ('.implode(', ', $quotedColumns).')'
            );

            return "created index {$name}";
        }

        if ($type === 'alter_column_nullable') {
            $entityKey = $this->requireEntityKey($step, $tables, $context, $type);
            $fieldKey = $step['field'] ?? null;

            if (! is_string($fieldKey)) {
                throw new InvalidArgumentException("{$context}: field must be a string.");
            }

            $nullable = ($step['nullable'] ?? false) === true;
            $db->statement(
                'alter table '.$quotedSchema.'.'.SqlNaming::quote($tablePrefix.$tables[$entityKey])
                .' alter column '.SqlNaming::quote($fieldKey).' '.($nullable ? 'drop not null' : 'set not null')
            );

            return 'altered '.($nullable ? 'nullable' : 'not null')." on {$fieldKey}";
        }

        if ($type === 'add_dictionary_item') {
            $dictCode = (string) ($step['dict_code'] ?? '');
            $itemCode = (string) ($step['item_code'] ?? '');
            $itemLabel = (string) ($step['item_label'] ?? '');
            $sort = is_int($step['sort'] ?? null) ? $step['sort'] : 0;

            $inserted = $db->table('core.dictionary_item')->insertOrIgnore([
                'tenant_id' => $tenantId,
                'dict_code' => $dictCode,
                'item_code' => $itemCode,
                'item_label' => $itemLabel,
                'sort' => $sort,
                'status' => 'enabled',
                'source' => 'pack',
                'pack_id' => $packId,
                'referenced_count' => 0,
            ]);

            return $inserted > 0
                ? "added dictionary item {$dictCode}.{$itemCode}"
                : "dictionary item {$dictCode}.{$itemCode} already exists";
        }

        if ($type === 'data_map') {
            throw new UnsupportedMigrationStepException(
                'data_map',
                'Migration step [data_map] is declarative and requires manual mapping review (design 01 §1.4); automatic execution is not supported.'
            );
        }

        throw new InvalidArgumentException("{$context}: Step type is not supported.");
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
}
