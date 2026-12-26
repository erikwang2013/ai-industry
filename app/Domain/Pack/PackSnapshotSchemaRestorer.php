<?php

namespace App\Domain\Pack;

use App\Domain\Tenancy\SchemaManager;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * Restores a tenant schema from verified snapshot table payloads: constraints
 * are dropped, rows are replaced with snapshot data, then constraints, indexes
 * and identity sequences are recreated.
 *
 * @phpstan-import-type ColumnDef from PackSnapshotSchemaReader
 * @phpstan-import-type TableDef from PackSnapshotSchemaReader
 */
final class PackSnapshotSchemaRestorer
{
    public function __construct(
        private readonly SchemaManager $schemas,
        private readonly PackSnapshotSchemaReader $reader,
        private readonly PackSnapshotSchemaPayload $payload,
    ) {}

    /**
     * @param  array<string, mixed>  $tables
     * @return array{tables: int, rows: int}
     */
    public function restore(
        int $tenantId,
        string $schema,
        bool $schemaExists,
        array $tables,
        ?string $connection = null,
    ): array {
        if ($schema !== $this->schemas->tenantSchema($tenantId)) {
            throw new PackInstallException(
                PackInstallException::PACK_SNAPSHOT_INVALID,
                'Snapshot schema does not match the tenant schema.',
                422,
            );
        }

        $defs = $this->payload->validate($tables);
        $db = DB::connection($connection);

        if ($connection !== null) {
            return $db->transaction(fn (): array => $this->restoreOn($db, $schema, $tenantId, $schemaExists, $defs));
        }

        return $this->restoreOn($db, $schema, $tenantId, $schemaExists, $defs);
    }

    /**
     * @param  array<string, TableDef>  $tables
     * @return array{tables: int, rows: int}
     */
    private function restoreOn(
        Connection $db,
        string $schema,
        int $tenantId,
        bool $schemaExists,
        array $tables,
    ): array {
        $qSchema = SqlNaming::quote($schema);

        if ($schemaExists && ! $this->schemas->schemaExists($schema)) {
            $this->schemas->createTenantSchema($tenantId);
        }

        $this->dropAllConstraints($db, $schema);
        $existingTables = $this->schemas->schemaExists($schema) ? $this->schemas->listTables($schema) : [];

        foreach ($existingTables as $table) {
            if (! isset($tables[$table])) {
                SchemaManager::assertIdentifier($table);
                $db->statement('drop table if exists '.$qSchema.'.'.SqlNaming::quote($table).' cascade');
            }
        }

        $existingColumns = $this->reader->columnsByTable($db, $schema);
        $currentNotNull = [];

        foreach ($tables as $table => $def) {
            SchemaManager::assertIdentifier($table);
            $tableQ = $qSchema.'.'.SqlNaming::quote($table);

            if (! isset($existingColumns[$table])) {
                $parts = [];
                foreach ($def['columns'] as $column) {
                    $parts[] = $this->columnDefinition($column, true);
                    $currentNotNull[$table][$column['name']] = $column['not_null'];
                }
                $db->statement('create table '.$tableQ.' ('.implode(', ', $parts).')');

                continue;
            }

            $existing = $existingColumns[$table];
            $snapshotNames = [];

            foreach ($def['columns'] as $column) {
                $snapshotNames[$column['name']] = true;
            }

            foreach (array_keys($existing) as $name) {
                if (! isset($snapshotNames[$name])) {
                    $db->statement('alter table '.$tableQ.' drop column if exists '.SqlNaming::quote($name).' cascade');
                }
            }

            foreach ($def['columns'] as $column) {
                $name = $column['name'];
                $quoted = SqlNaming::quote($name);

                if (! isset($existing[$name])) {
                    $db->statement('alter table '.$tableQ.' add column '.$this->columnDefinition($column, false));
                    $currentNotNull[$table][$name] = false;

                    continue;
                }

                $current = $existing[$name];
                $currentNotNull[$table][$name] = $current['not_null'];

                if ($current['type'] !== $column['type']) {
                    $db->statement(
                        'alter table '.$tableQ.' alter column '.$quoted.' type '.$column['type']
                        .' using '.$quoted.'::'.$column['type']
                    );
                }

                if ($column['identity'] !== '' && $current['identity'] === '') {
                    $kind = $column['identity'] === 'd' ? 'by default' : 'always';
                    $db->statement(
                        'alter table '.$tableQ.' alter column '.$quoted.' add generated '.$kind.' as identity'
                    );
                } elseif ($column['identity'] === '' && $current['identity'] !== '') {
                    $db->statement('alter table '.$tableQ.' alter column '.$quoted.' drop identity');
                }

                if ($column['identity'] === '' && $current['identity'] === '') {
                    if ($column['default_expr'] === null && $current['default_expr'] !== null) {
                        $db->statement('alter table '.$tableQ.' alter column '.$quoted.' drop default');
                    } elseif ($column['default_expr'] !== null && $column['default_expr'] !== $current['default_expr']) {
                        $db->statement(
                            'alter table '.$tableQ.' alter column '.$quoted.' set default '.$column['default_expr']
                        );
                    }
                }
            }
        }

        $restoredRows = 0;

        foreach ($tables as $table => $def) {
            $tableQ = $qSchema.'.'.SqlNaming::quote($table);
            $db->statement('delete from '.$tableQ);
            $columnNames = array_map(static fn (array $column): string => $column['name'], $def['columns']);
            $hasIdentity = false;

            foreach ($def['columns'] as $column) {
                if ($column['identity'] !== '') {
                    $hasIdentity = true;
                }
            }

            if ($columnNames !== []) {
                $quotedColumns = implode(', ', array_map([SqlNaming::class, 'quote'], $columnNames));
                $placeholders = implode(', ', array_fill(0, count($columnNames), '?'));
                $sql = 'insert into '.$tableQ.' ('.$quotedColumns.') '
                    .($hasIdentity ? 'overriding system value ' : '')
                    .'values ('.$placeholders.')';

                foreach ($def['rows'] as $row) {
                    $bindings = [];
                    foreach ($columnNames as $columnName) {
                        $bindings[] = $this->bindValue($row[$columnName] ?? null);
                    }
                    $db->statement($sql, $bindings);
                    $restoredRows++;
                }
            }

            foreach ($def['columns'] as $column) {
                $quoted = SqlNaming::quote($column['name']);
                $isNotNull = $currentNotNull[$table][$column['name']] ?? false;

                if ($column['not_null'] && ! $isNotNull) {
                    $db->statement('alter table '.$tableQ.' alter column '.$quoted.' set not null');
                } elseif (! $column['not_null'] && $isNotNull) {
                    $db->statement('alter table '.$tableQ.' alter column '.$quoted.' drop not null');
                }
            }
        }

        $this->restoreConstraints($db, $schema, $tables);
        $this->restoreIndexes($db, $schema, $tables);
        $this->resetSequences($db, $schema, $tables);

        return ['tables' => count($tables), 'rows' => $restoredRows];
    }

    private function dropAllConstraints(Connection $db, string $schema): void
    {
        if (! $this->schemas->schemaExists($schema)) {
            return;
        }

        $rows = $db->select(
            "select con.conname as name, rel.relname as table_name
             from pg_catalog.pg_constraint con
             join pg_catalog.pg_class rel on rel.oid = con.conrelid
             join pg_catalog.pg_namespace n on n.oid = rel.relnamespace
             where n.nspname = ? and con.contype <> 'n'
             order by case when con.contype = 'f' then 0 else 1 end, con.conname",
            [$schema],
        );
        $qSchema = SqlNaming::quote($schema);

        foreach ($rows as $row) {
            if (! is_object($row)) {
                continue;
            }
            $name = $row->name ?? null;
            $table = $row->table_name ?? null;
            if (! is_string($name) || ! is_string($table)) {
                continue;
            }
            SchemaManager::assertIdentifier($table);
            $db->statement(
                'alter table '.$qSchema.'.'.SqlNaming::quote($table).' drop constraint if exists '.SqlNaming::quote($name)
            );
        }
    }

    /**
     * @param  array<string, TableDef>  $tables
     */
    private function restoreConstraints(Connection $db, string $schema, array $tables): void
    {
        $constraints = [];

        foreach ($tables as $table => $def) {
            foreach ($def['constraints'] as $constraint) {
                $constraints[] = $constraint + ['snapshot_table' => $table];
            }
        }

        usort($constraints, static fn (array $a, array $b): int => ($a['type'] === 'f' ? 1 : 0) <=> ($b['type'] === 'f' ? 1 : 0));
        $prefixes = ['p' => 'PRIMARY KEY', 'u' => 'UNIQUE', 'c' => 'CHECK', 'f' => 'FOREIGN KEY', 'x' => 'EXCLUDE'];

        foreach ($constraints as $constraint) {
            $expected = $prefixes[$constraint['type']] ?? null;
            if ($expected === null) {
                continue;
            }
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_$]*$/', $constraint['name']) !== 1
                || stripos(ltrim($constraint['definition']), $expected) !== 0) {
                throw new PackInstallException(
                    PackInstallException::PACK_SNAPSHOT_INVALID,
                    'Snapshot constraint definition is invalid.',
                    422,
                );
            }
            $db->statement(
                'alter table '.SqlNaming::quote($schema).'.'.SqlNaming::quote($constraint['snapshot_table'])
                .' add constraint '.SqlNaming::quote($constraint['name']).' '.$constraint['definition']
            );
        }
    }

    /**
     * @param  array<string, TableDef>  $tables
     */
    private function restoreIndexes(Connection $db, string $schema, array $tables): void
    {
        $qSchema = SqlNaming::quote($schema);
        $existing = $db->select(
            'select idx.relname as name
             from pg_catalog.pg_index i
             join pg_catalog.pg_class idx on idx.oid = i.indexrelid
             join pg_catalog.pg_class tbl on tbl.oid = i.indrelid
             join pg_catalog.pg_namespace n on n.oid = tbl.relnamespace
             where n.nspname = ?
               and not i.indisprimary
               and not exists (select 1 from pg_catalog.pg_constraint con where con.conindid = i.indexrelid)',
            [$schema],
        );

        foreach ($existing as $row) {
            if (is_object($row) && is_string($row->name ?? null)) {
                $db->statement('drop index if exists '.$qSchema.'.'.SqlNaming::quote($row->name));
            }
        }

        foreach ($tables as $def) {
            foreach ($def['indexes'] as $index) {
                if (preg_match('/^[A-Za-z_][A-Za-z0-9_$]*$/', $index['name']) !== 1
                    || preg_match('/^\s*create\s+(unique\s+)?index\s+/i', $index['definition']) !== 1
                    || str_contains($index['definition'], ';')) {
                    throw new PackInstallException(
                        PackInstallException::PACK_SNAPSHOT_INVALID,
                        'Snapshot index definition is invalid.',
                        422,
                    );
                }
                $db->statement($index['definition']);
            }
        }
    }

    /**
     * @param  array<string, TableDef>  $tables
     */
    private function resetSequences(Connection $db, string $schema, array $tables): void
    {
        foreach ($tables as $table => $def) {
            foreach ($def['columns'] as $column) {
                if ($column['identity'] === '') {
                    continue;
                }
                $seqRow = $db->selectOne('select pg_get_serial_sequence(?, ?) as seq', [$schema.'.'.$table, $column['name']]);
                $seq = is_object($seqRow) ? ($seqRow->seq ?? null) : null;
                if (! is_string($seq) || $seq === '') {
                    continue;
                }
                $maxRow = $db->selectOne(
                    'select max('.SqlNaming::quote($column['name']).') as max_value from '
                    .PackSnapshotSchemaReader::qualified($schema, $table)
                );
                $max = is_object($maxRow) ? ($maxRow->max_value ?? null) : null;
                if ($max === null) {
                    $db->selectOne('select setval(?::regclass, 1, false) as value', [$seq]);
                } else {
                    $db->selectOne('select setval(?::regclass, ?, true) as value', [$seq, (int) $max]);
                }
            }
        }
    }

    /**
     * @param  ColumnDef  $column
     */
    private function columnDefinition(array $column, bool $withNotNull): string
    {
        $sql = SqlNaming::quote($column['name']).' '.$column['type'];

        if ($column['identity'] !== '') {
            $kind = $column['identity'] === 'd' ? 'by default' : 'always';
            $sql .= ' generated '.$kind.' as identity';
        } elseif ($column['default_expr'] !== null) {
            $sql .= ' default '.$column['default_expr'];
        }

        if ($withNotNull && $column['not_null']) {
            $sql .= ' not null';
        }

        return $sql;
    }

    private function bindValue(mixed $value): mixed
    {
        if (is_bool($value)) {
            return $value ? 't' : 'f';
        }

        if (is_array($value) || is_object($value)) {
            return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return $value;
    }
}
