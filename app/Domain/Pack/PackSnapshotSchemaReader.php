<?php

namespace App\Domain\Pack;

use App\Domain\Tenancy\SchemaManager;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use JsonException;

/**
 * Reads tenant business schema tables, columns, rows, constraints and indexes
 * into snapshot payload arrays.
 *
 * @phpstan-type ColumnDef array{name: string, type: string, not_null: bool, default_expr: string|null, identity: string}
 * @phpstan-type RowData array<string, mixed>
 * @phpstan-type IndexDef array{name: string, table: string, definition: string}
 * @phpstan-type ConstraintDef array{name: string, table: string, type: string, definition: string}
 * @phpstan-type TableDef array{columns: list<ColumnDef>, rows: list<RowData>, indexes: list<IndexDef>, constraints: list<ConstraintDef>}
 */
final class PackSnapshotSchemaReader
{
    public function __construct(private readonly SchemaManager $schemas) {}

    /**
     * @return array{schema_exists: bool, tables: array<string, TableDef>}
     */
    public function capture(int $tenantId, string $schema, ?string $connection = null): array
    {
        $db = DB::connection($connection);

        if (! $this->schemas->schemaExists($schema)) {
            return ['schema_exists' => false, 'tables' => []];
        }

        $columnsByTable = $this->columnsByTable($db, $schema);
        $indexesByTable = $this->indexesByTable($db, $schema);
        $constraintsByTable = $this->constraintsByTable($db, $schema);
        $tables = [];

        foreach ($this->schemas->listTables($schema) as $table) {
            SchemaManager::assertIdentifier($table);
            $columns = array_values($columnsByTable[$table] ?? []);
            /** @var list<RowData> $rows */
            $rows = [];

            foreach ($db->select('select * from '.$this->qualified($schema, $table)) as $row) {
                if (! is_object($row)) {
                    continue;
                }
                $values = [];
                foreach (get_object_vars($row) as $column => $value) {
                    $values[(string) $column] = $this->normalizeValue($value);
                }
                $rows[] = $values;
            }

            $tables[$table] = [
                'columns' => $columns,
                'rows' => $rows,
                'indexes' => $indexesByTable[$table] ?? [],
                'constraints' => $constraintsByTable[$table] ?? [],
            ];
        }

        return ['schema_exists' => true, 'tables' => $tables];
    }

    /**
     * @return array<string, array<string, ColumnDef>>
     */
    public function columnsByTable(Connection $db, string $schema): array
    {
        $rows = $db->select(
            "select c.relname as table_name, a.attname as name,
                    pg_catalog.format_type(a.atttypid, a.atttypmod) as type,
                    a.attnotnull as not_null,
                    pg_catalog.pg_get_expr(d.adbin, d.adrelid) as default_expr,
                    a.attidentity as identity
             from pg_catalog.pg_attribute a
             join pg_catalog.pg_class c on c.oid = a.attrelid
             join pg_catalog.pg_namespace n on n.oid = c.relnamespace
             left join pg_catalog.pg_attrdef d on d.adrelid = a.attrelid and d.adnum = a.attnum
             where n.nspname = ? and c.relkind = 'r' and a.attnum > 0 and not a.attisdropped
             order by c.relname, a.attnum",
            [$schema],
        );
        $columns = [];

        foreach ($rows as $row) {
            if (! is_object($row)) {
                continue;
            }
            $table = $row->table_name ?? null;
            $name = $row->name ?? null;
            $type = $row->type ?? null;
            if (! is_string($table) || ! is_string($name) || ! is_string($type)) {
                continue;
            }
            SchemaManager::assertIdentifier($table);
            SchemaManager::assertColumnIdentifier($name);
            $columns[$table][$name] = [
                'name' => $name,
                'type' => $type,
                'not_null' => self::asBool($row->not_null ?? false),
                'default_expr' => is_string($row->default_expr ?? null) ? $row->default_expr : null,
                'identity' => is_string($row->identity ?? null) ? $row->identity : '',
            ];
        }

        return $columns;
    }

    /**
     * @return array<string, list<IndexDef>>
     */
    private function indexesByTable(Connection $db, string $schema): array
    {
        $rows = $db->select(
            'select idx.relname as name, tbl.relname as table_name, pg_catalog.pg_get_indexdef(i.indexrelid) as definition
             from pg_catalog.pg_index i
             join pg_catalog.pg_class idx on idx.oid = i.indexrelid
             join pg_catalog.pg_class tbl on tbl.oid = i.indrelid
             join pg_catalog.pg_namespace n on n.oid = tbl.relnamespace
             where n.nspname = ?
               and not i.indisprimary
               and not exists (select 1 from pg_catalog.pg_constraint con where con.conindid = i.indexrelid)
             order by tbl.relname, idx.relname',
            [$schema],
        );
        $indexes = [];

        foreach ($rows as $row) {
            if (! is_object($row)) {
                continue;
            }
            $name = $row->name ?? null;
            $table = $row->table_name ?? null;
            $definition = $row->definition ?? null;
            if (! is_string($name) || ! is_string($table) || ! is_string($definition)) {
                continue;
            }
            SchemaManager::assertIdentifier($table);
            $indexes[$table][] = ['name' => $name, 'table' => $table, 'definition' => $definition];
        }

        return $indexes;
    }

    /**
     * @return array<string, list<ConstraintDef>>
     */
    private function constraintsByTable(Connection $db, string $schema): array
    {
        $rows = $db->select(
            "select con.conname as name, rel.relname as table_name, con.contype as type,
                    pg_catalog.pg_get_constraintdef(con.oid) as definition
             from pg_catalog.pg_constraint con
             join pg_catalog.pg_class rel on rel.oid = con.conrelid
             join pg_catalog.pg_namespace n on n.oid = rel.relnamespace
             where n.nspname = ? and con.contype <> 'n'
             order by rel.relname, con.conname",
            [$schema],
        );
        $constraints = [];

        foreach ($rows as $row) {
            if (! is_object($row)) {
                continue;
            }
            $name = $row->name ?? null;
            $table = $row->table_name ?? null;
            $type = $row->type ?? null;
            $definition = $row->definition ?? null;
            if (! is_string($name) || ! is_string($table) || ! is_string($type) || ! is_string($definition)) {
                continue;
            }
            SchemaManager::assertIdentifier($table);
            $constraints[$table][] = ['name' => $name, 'table' => $table, 'type' => $type, 'definition' => $definition];
        }

        return $constraints;
    }

    public static function asBool(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 't';
    }

    public static function qualified(string $schema, string $table): string
    {
        return SqlNaming::quote($schema).'.'.SqlNaming::quote($table);
    }

    private function normalizeValue(mixed $value): mixed
    {
        if (is_array($value) || is_object($value)) {
            try {
                return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                return null;
            }
        }

        if (is_resource($value)) {
            return null;
        }

        return $value;
    }
}
