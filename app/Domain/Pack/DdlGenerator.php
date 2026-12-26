<?php

namespace App\Domain\Pack;

use App\Domain\Meta\FieldTypeMapper;
use App\Domain\Tenancy\EntityDefinition;
use App\Domain\Tenancy\SchemaManager;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Deterministic PostgreSQL DDL generator for tenant business tables (design 00 §3.3).
 *
 * Input is a validated PackManifest plus a target schema name. Tenant schemas
 * (tenant_<id>) and preview schemas (preview_<id>_<token>) are accepted; every
 * identifier is re-validated and quoted, and generated index/constraint names
 * are deterministic and fitted into PostgreSQL's 63-byte limit.
 *
 * Statements are ordered: all create table statements (manifest order), then
 * foreign keys, then indexes. Same-pack references become foreign keys without
 * ON DELETE CASCADE; sys_/core_ references get an index only. Statement
 * execution is left to the caller's transaction via execute().
 *
 * @phpstan-type EntityPlan array{
 *     key: string,
 *     table: string,
 *     physicalTable: string,
 *     fields: list<array{key: string, field: array<string, mixed>}>,
 *     columns: array<string, true>,
 *     indexes: list<mixed>,
 *     uniqueKeys: list<mixed>
 * }
 */
class DdlGenerator
{
    private readonly DdlConstraintPlanner $constraints;

    private readonly FieldTypeMapper $fieldTypes;

    public function __construct(?FieldTypeMapper $fieldTypes = null, ?DdlConstraintPlanner $constraints = null)
    {
        $this->fieldTypes = $fieldTypes ?? new FieldTypeMapper;
        $this->constraints = $constraints ?? new DdlConstraintPlanner;
    }

    public static function previewSchemaName(int $tenantId, ?string $token = null): string
    {
        return SqlNaming::previewSchemaName($tenantId, $token);
    }

    /**
     * @return list<string>
     */
    public function generate(PackManifest $manifest, string $schema, ?string $connection = null): array
    {
        return $this->plan($manifest, $schema, $connection)->statements;
    }

    public function plan(PackManifest $manifest, string $schema, ?string $connection = null): DdlPlan
    {
        SqlNaming::assertSchemaName($schema);

        $quotedSchema = SqlNaming::quote($schema);
        $entities = $this->resolveEntities($manifest, $connection);
        $byKey = [];
        $byTable = [];

        foreach ($entities as $entity) {
            $byKey[$entity['key']] = $entity;
            $byTable[$entity['table']] = $entity;
        }

        $recordStatusCheck = $this->recordStatusCheck($manifest);
        $usedNames = [];
        $createTables = [];
        $foreignKeys = [];
        $indexes = [];
        $tables = [];

        foreach ($entities as $entity) {
            $uniqueDefs = $this->constraints->planUniqueConstraints($entity, $usedNames);
            $planned = $this->constraints->planIndexesAndReferences(
                $entity,
                $byKey,
                $byTable,
                $uniqueDefs,
                $usedNames,
                $quotedSchema,
            );

            $createTables[] = $this->createTableStatement($quotedSchema, $entity, $uniqueDefs, $recordStatusCheck);
            array_push($foreignKeys, ...$planned['foreignKeys']);
            array_push($indexes, ...$planned['statements']);
            $tables[] = [
                'name' => $entity['physicalTable'],
                'columns' => count($entity['fields']) + count(EntityDefinition::SYSTEM_COLUMNS),
                'indexes' => $planned['count'],
                'unique' => count($uniqueDefs),
            ];
        }

        return new DdlPlan($schema, [...$createTables, ...$foreignKeys, ...$indexes], $tables);
    }

    /**
     * Executes every statement in order on the given connection (caller owns the transaction).
     */
    public function execute(DdlPlan $plan, ?string $connection = null): void
    {
        $db = DB::connection($connection);

        foreach ($plan->statements as $statement) {
            $db->statement($statement);
        }
    }

    /**
     * @return list<EntityPlan>
     */
    private function resolveEntities(PackManifest $manifest, ?string $connection = null): array
    {
        $entities = [];
        $keys = [];
        $tables = [];

        foreach ($manifest->entities() as $index => $raw) {
            $key = $raw['key'] ?? null;

            if (! is_string($key)) {
                throw new InvalidArgumentException("Entity at index [{$index}] must declare a string key.");
            }

            SchemaManager::assertIdentifier($key, 'entity key');

            if (isset($keys[$key])) {
                throw new InvalidArgumentException("Duplicate entity key [{$key}].");
            }

            $table = array_key_exists('table_name', $raw) ? $raw['table_name'] : $key;

            if (! is_string($table)) {
                throw new InvalidArgumentException("Entity [{$key}] table_name must be a string.");
            }

            SchemaManager::assertIdentifier($table, 'table name');
            $physicalTable = SqlNaming::assertTableFits($table, $connection);

            if (isset($tables[$table])) {
                throw new InvalidArgumentException("Duplicate table name [{$table}].");
            }

            $primaryKey = $raw['primary_key'] ?? $raw['pk'] ?? 'id';

            if ($primaryKey !== 'id') {
                throw new InvalidArgumentException(
                    "Entity [{$key}] declares a custom primary key; DDL generation requires the standard id primary key."
                );
            }

            $rawFields = $raw['fields'] ?? null;

            if (! is_array($rawFields) || ! array_is_list($rawFields)) {
                throw new InvalidArgumentException("Entity [{$key}] fields must be a list.");
            }

            $fields = [];
            $seenFields = [];

            foreach ($rawFields as $fieldIndex => $field) {
                if (! is_array($field)) {
                    throw new InvalidArgumentException(
                        "Entity [{$key}] field at index [{$fieldIndex}] must be an array."
                    );
                }

                $column = $field['key'] ?? null;

                if (! is_string($column)) {
                    throw new InvalidArgumentException(
                        "Entity [{$key}] field at index [{$fieldIndex}] must declare a string key."
                    );
                }

                SchemaManager::assertColumnIdentifier($column);

                if (isset($seenFields[$column])) {
                    throw new InvalidArgumentException("Duplicate field [{$column}] in entity [{$key}].");
                }

                $seenFields[$column] = true;

                if (in_array($column, EntityDefinition::SYSTEM_COLUMNS, true)) {
                    // System columns are always appended once; ignore duplicate declarations.
                    continue;
                }

                if (! $this->fieldTypes->isPersisted($field)) {
                    if (($field['unique'] ?? false) === true) {
                        throw new InvalidArgumentException("Field [{$column}] of type [computed] cannot be unique.");
                    }

                    continue;
                }

                $type = $field['type'] ?? null;

                if (! is_string($type)) {
                    throw new InvalidArgumentException("Field [{$column}] type must be a string.");
                }

                if (array_key_exists('unique', $field) && ! is_bool($field['unique'])) {
                    throw new InvalidArgumentException("Field [{$column}] unique must be a boolean.");
                }

                if (($field['unique'] ?? false) === true && in_array($type, ['json', 'attachment'], true)) {
                    throw new InvalidArgumentException("Field [{$column}] of type [{$type}] cannot be unique.");
                }

                $this->fieldTypes->columnDefinition($column, $field);

                $fields[] = ['key' => $column, 'field' => $field];
            }

            $columns = [];

            foreach ($fields as $field) {
                $columns[$field['key']] = true;
            }

            foreach (EntityDefinition::SYSTEM_COLUMNS as $systemColumn) {
                $columns[$systemColumn] = true;
            }

            $rawIndexes = $raw['indexes'] ?? [];

            if (! is_array($rawIndexes) || ! array_is_list($rawIndexes)) {
                throw new InvalidArgumentException("Entity [{$key}] indexes must be a list.");
            }

            $rawUniqueKeys = $raw['unique_keys'] ?? [];

            if (! is_array($rawUniqueKeys) || ! array_is_list($rawUniqueKeys)) {
                throw new InvalidArgumentException("Entity [{$key}] unique_keys must be a list.");
            }

            $keys[$key] = true;
            $tables[$table] = true;
            $entities[] = [
                'key' => $key,
                'table' => $table,
                'physicalTable' => $physicalTable,
                'fields' => $fields,
                'columns' => $columns,
                'indexes' => $rawIndexes,
                'uniqueKeys' => $rawUniqueKeys,
            ];
        }

        return $entities;
    }

    /**
     * @param  EntityPlan  $entity
     * @param  list<array{name: string, columns: list<string>}>  $uniqueDefs
     */
    private function createTableStatement(
        string $quotedSchema,
        array $entity,
        array $uniqueDefs,
        ?string $recordStatusCheck,
    ): string {
        $lines = [];

        foreach ($entity['fields'] as $item) {
            $lines[] = '    '.$this->fieldTypes->columnDefinition($item['key'], $item['field']);
        }

        foreach ($this->systemColumnDefinitions($recordStatusCheck) as $definition) {
            $lines[] = '    '.$definition;
        }

        foreach ($uniqueDefs as $definition) {
            $lines[] = '    constraint '.SqlNaming::quote($definition['name'])
                .' unique ('.$this->quoteList($definition['columns']).')';
        }

        return 'create table '.$quotedSchema.'.'.SqlNaming::quote($entity['physicalTable'])
            ." (\n".implode(",\n", $lines)."\n)";
    }

    /**
     * @return list<string>
     */
    private function systemColumnDefinitions(?string $recordStatusCheck): array
    {
        $recordStatus = SqlNaming::quote('record_status')." varchar(16) not null default 'active'";

        if ($recordStatusCheck !== null) {
            $recordStatus .= ' '.$recordStatusCheck;
        }

        return [
            SqlNaming::quote('id').' bigint generated always as identity primary key',
            SqlNaming::quote('tenant_id').' bigint not null',
            $recordStatus,
            SqlNaming::quote('version').' integer not null default 1',
            SqlNaming::quote('created_at').' timestamptz not null default now()',
            SqlNaming::quote('created_by').' bigint',
            SqlNaming::quote('updated_at').' timestamptz not null default now()',
            SqlNaming::quote('updated_by').' bigint',
        ];
    }

    private function recordStatusCheck(PackManifest $manifest): ?string
    {
        $code = $manifest->packId.'.record_status';

        foreach ($manifest->dictionaries() as $dictionary) {
            if (($dictionary['code'] ?? $dictionary['dict_code'] ?? null) !== $code) {
                continue;
            }

            $items = $dictionary['items'] ?? null;

            if (! is_array($items) || ! array_is_list($items) || $items === []) {
                return null;
            }

            $values = [];

            foreach ($items as $item) {
                $value = is_array($item) ? ($item['code'] ?? $item['item_code'] ?? null) : null;

                if (! is_string($value) || $value === '' || mb_strlen($value) > 16 || str_contains($value, "\0")) {
                    throw new InvalidArgumentException(
                        "Dictionary [{$code}] item codes must be non-empty strings of at most 16 characters for record_status."
                    );
                }

                if (! in_array($value, $values, true)) {
                    $values[] = $value;
                }
            }

            $literals = array_map(
                static fn (string $value): string => "'".str_replace("'", "''", $value)."'",
                $values,
            );

            return 'check ('.SqlNaming::quote('record_status').' in ('.implode(', ', $literals).'))';
        }

        return null;
    }

    /**
     * @param  list<string>  $columns
     */
    private function quoteList(array $columns): string
    {
        return implode(', ', array_map(static fn (string $column): string => SqlNaming::quote($column), $columns));
    }
}
