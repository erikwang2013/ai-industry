<?php

namespace App\Domain\Pack;

use App\Domain\Tenancy\SchemaManager;
use InvalidArgumentException;

/**
 * Plans unique constraints, secondary indexes, reference indexes and foreign keys.
 *
 * Constraint and index names are claimed in a schema-wide registry so they are
 * deterministic, collision-free and fitted to PostgreSQL's 63-byte limit.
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
 * @phpstan-type UniqueDefinition array{name: string, columns: list<string>}
 * @phpstan-type IndexDefinition array{name: string, columns: list<string>, unique: bool}
 */
final class DdlConstraintPlanner
{
    /**
     * @param  EntityPlan  $entity
     * @param  array<string, true>  $usedNames
     * @return list<UniqueDefinition>
     */
    public function planUniqueConstraints(array $entity, array &$usedNames): array
    {
        $defs = [];
        $seen = [];

        foreach ($entity['fields'] as $item) {
            if (($item['field']['unique'] ?? false) === true) {
                $this->addUniqueConstraint($entity, [$item['key']], $defs, $seen, $usedNames);
            }
        }

        foreach ($entity['uniqueKeys'] as $index => $raw) {
            $columnsRaw = $this->isMap($raw) ? ($raw['columns'] ?? null) : $raw;

            if (! is_array($columnsRaw) || ! array_is_list($columnsRaw) || $columnsRaw === []) {
                throw new InvalidArgumentException(
                    "Unique key [{$index}] on entity [{$entity['key']}] must declare a non-empty columns list."
                );
            }

            $columns = [];

            foreach ($columnsRaw as $column) {
                $columns[] = $this->assertEntityColumn($entity, $column, 'Unique key column');
            }

            $this->addUniqueConstraint($entity, $columns, $defs, $seen, $usedNames);
        }

        return $defs;
    }

    /**
     * @param  EntityPlan  $entity
     * @param  array<string, EntityPlan>  $byKey
     * @param  array<string, EntityPlan>  $byTable
     * @param  list<UniqueDefinition>  $uniqueDefs
     * @param  array<string, true>  $usedNames
     * @return array{statements: list<string>, foreignKeys: list<string>, count: int}
     */
    public function planIndexesAndReferences(
        array $entity,
        array $byKey,
        array $byTable,
        array $uniqueDefs,
        array &$usedNames,
        string $quotedSchema,
    ): array {
        $quotedTable = SqlNaming::quote($entity['physicalTable']);
        /** @var list<IndexDefinition> $indices */
        $indices = [];
        $uniqueColumns = [];

        foreach ($uniqueDefs as $definition) {
            $uniqueColumns[implode(',', $definition['columns'])] = true;
        }

        /** @var array<string, int> $plannedByColumns */
        $plannedByColumns = [];

        foreach ($entity['indexes'] as $index => $raw) {
            $isMapping = $this->isMap($raw);
            $columnsRaw = $isMapping ? ($raw['columns'] ?? null) : $raw;
            $unique = $isMapping ? ($raw['unique'] ?? false) : false;
            $name = $isMapping ? ($raw['name'] ?? null) : null;

            if (! is_bool($unique)) {
                throw new InvalidArgumentException(
                    "Index [{$index}] on entity [{$entity['key']}] unique must be a boolean."
                );
            }

            if ($name !== null) {
                if (! is_string($name)) {
                    throw new InvalidArgumentException(
                        "Index [{$index}] on entity [{$entity['key']}] name must be a string."
                    );
                }

                SchemaManager::assertIdentifier($name, 'index name');
            }

            if (! is_array($columnsRaw) || ! array_is_list($columnsRaw) || $columnsRaw === []) {
                throw new InvalidArgumentException(
                    "Index [{$index}] on entity [{$entity['key']}] must declare a non-empty columns list."
                );
            }

            $columns = [];

            foreach ($columnsRaw as $column) {
                $columns[] = $this->assertEntityColumn($entity, $column, 'Index column');
            }

            $tuple = implode(',', $columns);

            if (isset($uniqueColumns[$tuple])) {
                // A unique constraint on the same columns already enforces this.
                continue;
            }

            if (isset($plannedByColumns[$tuple])) {
                $existing = $plannedByColumns[$tuple];

                if ($unique && ! $indices[$existing]['unique']) {
                    $indices[$existing]['unique'] = true;
                }

                continue;
            }

            $desired = is_string($name)
                ? $name
                : ($unique ? 'uq_' : 'idx_').$entity['table'].'_'.implode('_', $columns);
            $plannedByColumns[$tuple] = count($indices);
            $indices[] = [
                'name' => $this->claimName($desired, $usedNames),
                'columns' => $columns,
                'unique' => $unique,
            ];
        }

        $foreignKeys = [];

        foreach ($entity['fields'] as $item) {
            if (($item['field']['type'] ?? null) !== 'reference') {
                continue;
            }

            $column = $item['key'];
            $ref = $item['field']['ref'] ?? null;

            if (! is_string($ref) || $ref === '') {
                throw new InvalidArgumentException(
                    "Reference field [{$entity['key']}.{$column}] must declare ref."
                );
            }

            if ($this->isCoreReference($ref)) {
                if (preg_match('/^(sys|core)_[a-z][a-z0-9_]{1,62}$/', $ref) !== 1) {
                    throw new InvalidArgumentException(
                        "Reference target [{$ref}] is not a valid core table identifier."
                    );
                }
            } else {
                SchemaManager::assertIdentifier($ref, 'reference');
                $target = $byKey[$ref] ?? $byTable[$ref] ?? null;

                if ($target === null) {
                    throw new InvalidArgumentException("Reference target [{$ref}] is not declared in entities.");
                }

                $foreignKeys[] = 'alter table '.$quotedSchema.'.'.$quotedTable
                    .' add constraint '.SqlNaming::quote($this->claimName('fk_'.$entity['table'].'_'.$column, $usedNames))
                    .' foreign key ('.SqlNaming::quote($column).') references '
                    .$quotedSchema.'.'.SqlNaming::quote($target['physicalTable']).' ('.SqlNaming::quote('id').')';
            }

            if ($this->hasLeadingColumn($column, $uniqueDefs, $indices)) {
                continue;
            }

            $plannedByColumns[$column] = count($indices);
            $indices[] = [
                'name' => $this->claimName('idx_'.$entity['table'].'_'.$column, $usedNames),
                'columns' => [$column],
                'unique' => false,
            ];
        }

        if (! $this->hasLeadingColumn('record_status', $uniqueDefs, $indices)) {
            $indices[] = [
                'name' => $this->claimName('idx_'.$entity['table'].'_record_status', $usedNames),
                'columns' => ['record_status'],
                'unique' => false,
            ];
        }

        $statements = [];

        foreach ($indices as $index) {
            $statements[] = 'create '.($index['unique'] ? 'unique ' : '').'index '
                .SqlNaming::quote($index['name']).' on '.$quotedSchema.'.'.$quotedTable
                .' ('.$this->quoteList($index['columns']).')';
        }

        return ['statements' => $statements, 'foreignKeys' => $foreignKeys, 'count' => count($indices)];
    }

    /**
     * @param  EntityPlan  $entity
     * @param  list<string>  $columns
     * @param  list<UniqueDefinition>  $defs
     * @param  array<string, true>  $seen
     * @param  array<string, true>  $usedNames
     */
    private function addUniqueConstraint(
        array $entity,
        array $columns,
        array &$defs,
        array &$seen,
        array &$usedNames,
    ): void {
        $key = implode(',', $columns);

        if (isset($seen[$key])) {
            return;
        }

        $seen[$key] = true;
        $desired = 'uq_'.$entity['table'].'_'.implode('_', $columns);
        $defs[] = ['name' => $this->claimName($desired, $usedNames), 'columns' => $columns];
    }

    /**
     * @param  list<UniqueDefinition>  $uniqueDefs
     * @param  list<IndexDefinition>  $indices
     */
    private function hasLeadingColumn(string $column, array $uniqueDefs, array $indices): bool
    {
        foreach ($uniqueDefs as $definition) {
            if (($definition['columns'][0] ?? null) === $column) {
                return true;
            }
        }

        foreach ($indices as $index) {
            if (($index['columns'][0] ?? null) === $column) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  EntityPlan  $entity
     */
    private function assertEntityColumn(array $entity, mixed $column, string $label): string
    {
        if (! is_string($column)) {
            throw new InvalidArgumentException("{$label} on entity [{$entity['key']}] must be a string.");
        }

        SchemaManager::assertColumnIdentifier($column);

        if (! isset($entity['columns'][$column])) {
            throw new InvalidArgumentException(
                "{$label} [{$column}] does not exist on entity [{$entity['key']}] or is not persisted."
            );
        }

        return $column;
    }

    /**
     * @param  array<string, true>  $usedNames
     */
    private function claimName(string $desired, array &$usedNames): string
    {
        $name = SqlNaming::fit($desired);
        $attempt = 1;

        while (isset($usedNames[$name])) {
            $suffix = '_'.substr(hash('sha256', $desired.'#'.$attempt), 0, 8);
            $name = substr($desired, 0, SqlNaming::MAX_BYTES - strlen($suffix)).$suffix;
            $attempt++;
        }

        $usedNames[$name] = true;

        return $name;
    }

    /**
     * @param  list<string>  $columns
     */
    private function quoteList(array $columns): string
    {
        return implode(', ', array_map(static fn (string $column): string => SqlNaming::quote($column), $columns));
    }

    private function isCoreReference(string $ref): bool
    {
        return str_starts_with($ref, 'sys_') || str_starts_with($ref, 'core_');
    }

    private function isMap(mixed $value): bool
    {
        return is_array($value) && ($value === [] || ! array_is_list($value));
    }
}
