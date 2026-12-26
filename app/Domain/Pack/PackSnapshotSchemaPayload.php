<?php

namespace App\Domain\Pack;

use App\Domain\Tenancy\SchemaManager;

/**
 * Structural validation of snapshot table payloads before restore executes DDL.
 *
 * @phpstan-import-type ColumnDef from PackSnapshotSchemaReader
 * @phpstan-import-type RowData from PackSnapshotSchemaReader
 * @phpstan-import-type IndexDef from PackSnapshotSchemaReader
 * @phpstan-import-type ConstraintDef from PackSnapshotSchemaReader
 * @phpstan-import-type TableDef from PackSnapshotSchemaReader
 */
final class PackSnapshotSchemaPayload
{
    private const TYPE_PATTERN = '/^[a-z][a-z0-9_ ]*(\([0-9, ]+\))?(\[\])*$/';

    /**
     * @param  array<string, mixed>  $tables
     * @return array<string, TableDef>
     */
    public function validate(array $tables): array
    {
        $defs = [];

        foreach ($tables as $table => $rawTable) {
            $table = (string) $table;
            SchemaManager::assertIdentifier($table);
            if (! is_array($rawTable)) {
                throw $this->invalid();
            }

            $columns = $this->columns($rawTable);
            $rows = $this->rows($rawTable);
            $indexes = $this->indexes($rawTable);
            $constraints = $this->constraints($rawTable);

            $defs[$table] = [
                'columns' => $columns,
                'rows' => $rows,
                'indexes' => $indexes,
                'constraints' => $constraints,
            ];
        }

        return $defs;
    }

    /**
     * @param  array<mixed>  $rawTable
     * @return list<ColumnDef>
     */
    private function columns(array $rawTable): array
    {
        $rawColumns = $rawTable['columns'] ?? null;
        if (! is_array($rawColumns)) {
            throw $this->invalid();
        }

        $columns = [];
        $seen = [];

        foreach ($rawColumns as $rawColumn) {
            if (! is_array($rawColumn)) {
                throw $this->invalid();
            }
            $name = $rawColumn['name'] ?? null;
            $type = $rawColumn['type'] ?? null;
            if (! is_string($name) || ! is_string($type) || preg_match(self::TYPE_PATTERN, $type) !== 1) {
                throw $this->invalid();
            }
            SchemaManager::assertColumnIdentifier($name);
            if (isset($seen[$name])) {
                throw $this->invalid();
            }
            $seen[$name] = true;
            $default = $rawColumn['default_expr'] ?? null;
            if ($default !== null && (! is_string($default) || str_contains($default, ';'))) {
                throw $this->invalid();
            }
            $identity = $rawColumn['identity'] ?? '';
            if (! is_string($identity) || ! in_array($identity, ['', 'a', 'd'], true)) {
                throw $this->invalid();
            }
            $columns[] = [
                'name' => $name,
                'type' => $type,
                'not_null' => ($rawColumn['not_null'] ?? false) === true,
                'default_expr' => $default,
                'identity' => $identity,
            ];
        }

        if ($columns === []) {
            throw $this->invalid();
        }

        return $columns;
    }

    /**
     * @param  array<mixed>  $rawTable
     * @return list<RowData>
     */
    private function rows(array $rawTable): array
    {
        $rawRows = $rawTable['rows'] ?? null;
        if (! is_array($rawRows)) {
            throw $this->invalid();
        }

        $rows = [];

        foreach ($rawRows as $rawRow) {
            if (! is_array($rawRow)) {
                throw $this->invalid();
            }
            $row = [];
            foreach ($rawRow as $key => $value) {
                if (! is_string($key)) {
                    throw $this->invalid();
                }
                if (! is_scalar($value) && $value !== null) {
                    throw $this->invalid();
                }
                $row[$key] = $value;
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * @param  array<mixed>  $rawTable
     * @return list<IndexDef>
     */
    private function indexes(array $rawTable): array
    {
        $rawIndexes = $rawTable['indexes'] ?? [];
        if (! is_array($rawIndexes)) {
            throw $this->invalid();
        }

        $indexes = [];

        foreach ($rawIndexes as $rawIndex) {
            if (! is_array($rawIndex)) {
                throw $this->invalid();
            }
            $name = $rawIndex['name'] ?? null;
            $table = $rawIndex['table'] ?? null;
            $definition = $rawIndex['definition'] ?? null;
            if (! is_string($name) || ! is_string($table) || ! is_string($definition)) {
                throw $this->invalid();
            }
            $indexes[] = ['name' => $name, 'table' => $table, 'definition' => $definition];
        }

        return $indexes;
    }

    /**
     * @param  array<mixed>  $rawTable
     * @return list<ConstraintDef>
     */
    private function constraints(array $rawTable): array
    {
        $rawConstraints = $rawTable['constraints'] ?? [];
        if (! is_array($rawConstraints)) {
            throw $this->invalid();
        }

        $constraints = [];

        foreach ($rawConstraints as $rawConstraint) {
            if (! is_array($rawConstraint)) {
                throw $this->invalid();
            }
            $name = $rawConstraint['name'] ?? null;
            $table = $rawConstraint['table'] ?? null;
            $type = $rawConstraint['type'] ?? null;
            $definition = $rawConstraint['definition'] ?? null;
            if (! is_string($name) || ! is_string($table) || ! is_string($type) || ! is_string($definition)) {
                throw $this->invalid();
            }
            $constraints[] = ['name' => $name, 'table' => $table, 'type' => $type, 'definition' => $definition];
        }

        return $constraints;
    }

    private function invalid(): PackInstallException
    {
        return new PackInstallException(
            PackInstallException::PACK_SNAPSHOT_INVALID,
            'Snapshot payload is invalid.',
            422,
        );
    }
}
