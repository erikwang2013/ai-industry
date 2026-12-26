<?php

namespace App\Domain\Pack;

use App\Models\PackInstalledAsset;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Read-only database and manifest inspection helpers for PackHealthChecker.
 */
final class PackHealthInspector
{
    public function __construct(
        private readonly PackInstallSupport $support,
    ) {}

    /**
     * @return array<string, list<string>>
     */
    public function manifestTables(?PackManifest $manifest): array
    {
        if ($manifest === null) {
            return [];
        }

        $tables = [];

        foreach ($manifest->entities() as $entity) {
            if (! is_string($entity['key'] ?? null) || $entity['key'] === '') {
                continue;
            }

            $logical = is_string($entity['table_name'] ?? null) && $entity['table_name'] !== ''
                ? $entity['table_name']
                : $entity['key'];
            $table = SqlNaming::physicalTable($logical);
            $fields = $tables[$table] ?? [];
            $rawFields = $entity['fields'] ?? [];

            if (is_array($rawFields)) {
                foreach ($rawFields as $field) {
                    if (is_array($field)
                        && ($field['type'] ?? null) !== 'computed'
                        && is_string($field['key'] ?? null)
                        && $field['key'] !== '') {
                        $fields[] = $field['key'];
                    }
                }
            }

            $tables[$table] = array_values(array_unique($fields));
        }

        return $tables;
    }

    /**
     * @return array<string, array<string, true>>
     */
    public function columnsByTable(string $schema): array
    {
        $rows = DB::connection($this->support->adminConnectionName())->select(
            'select table_name, column_name from information_schema.columns where table_schema = ?',
            [$schema],
        );
        $columns = [];

        foreach ($rows as $row) {
            $table = is_object($row) ? ($row->table_name ?? null) : null;
            $column = is_object($row) ? ($row->column_name ?? null) : null;

            if (is_string($table) && is_string($column)) {
                $columns[$table][$column] = true;
            }
        }

        return $columns;
    }

    /**
     * @return array<string, bool>
     */
    public function actualIndexes(string $schema): array
    {
        $rows = DB::connection($this->support->adminConnectionName())->select(
            'select idx.relname as index_name, tbl.relname as table_name, i.indisunique as is_unique
             from pg_catalog.pg_index i
             join pg_catalog.pg_class idx on idx.oid = i.indexrelid
             join pg_catalog.pg_class tbl on tbl.oid = i.indrelid
             join pg_catalog.pg_namespace n on n.oid = tbl.relnamespace
             where n.nspname = ?',
            [$schema],
        );
        $indexes = [];

        foreach ($rows as $row) {
            if (! is_object($row)) {
                continue;
            }

            $name = $row->index_name ?? null;
            $table = $row->table_name ?? null;
            $unique = $row->is_unique ?? false;

            if (! is_string($name) || ! is_string($table)) {
                continue;
            }

            $indexes[$table.'.'.$name] = $unique === true || $unique === 1 || $unique === 't' || $unique === '1';
        }

        return $indexes;
    }

    /**
     * @return array<string, true>
     */
    public function actualConstraints(string $schema): array
    {
        $rows = DB::connection($this->support->adminConnectionName())->select(
            'select con.conname as constraint_name, rel.relname as table_name
             from pg_catalog.pg_constraint con
             join pg_catalog.pg_class rel on rel.oid = con.conrelid
             join pg_catalog.pg_namespace n on n.oid = rel.relnamespace
             where n.nspname = ?',
            [$schema],
        );
        $constraints = [];

        foreach ($rows as $row) {
            if (! is_object($row)) {
                continue;
            }

            $name = $row->constraint_name ?? null;
            $table = $row->table_name ?? null;

            if (is_string($name) && is_string($table)) {
                $constraints[$table.'.'.$name] = true;
            }
        }

        return $constraints;
    }

    public function checksumProblem(PackInstalledAsset $asset): ?string
    {
        $meta = is_array($asset->meta) ? $asset->meta : [];

        try {
            $expected = PackManifest::checksumFor($meta);
        } catch (Throwable) {
            return "Asset [{$asset->asset_type}:{$asset->asset_key}] checksum cannot be computed.";
        }

        return $asset->checksum === $expected
            ? null
            : "Asset [{$asset->asset_type}:{$asset->asset_key}] checksum mismatch.";
    }
}
