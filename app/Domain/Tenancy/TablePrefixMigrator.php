<?php

namespace App\Domain\Tenancy;

use Illuminate\Database\Connection;
use RuntimeException;

/**
 * Renames legacy unprefixed tables in core, tenant_* and archive_* schemas to
 * the configured physical table prefix. System catalogs are never touched.
 */
final class TablePrefixMigrator
{
    public const MAX_IDENTIFIER_BYTES = 63;

    /**
     * @return list<array{schema: string, from: string, to: string}>
     */
    public function migrate(Connection $connection, string $prefix): array
    {
        if ($prefix === '') {
            return [];
        }

        $schemaFilter = "(n.nspname = 'core' or n.nspname ~ '^(tenant|archive)_')";
        $tables = $connection->select(
            "select n.nspname as schema_name, c.relname as table_name
             from pg_catalog.pg_class c
             join pg_catalog.pg_namespace n on n.oid = c.relnamespace
             where c.relkind in ('r', 'p') and {$schemaFilter}
             order by n.nspname, c.relname"
        );
        $relations = $connection->select(
            "select n.nspname as schema_name, c.relname as relation_name
             from pg_catalog.pg_class c
             join pg_catalog.pg_namespace n on n.oid = c.relnamespace
             where {$schemaFilter}"
        );

        $existing = [];

        foreach ($relations as $relation) {
            $existing[(string) $relation->schema_name][(string) $relation->relation_name] = true;
        }

        $plan = [];

        foreach ($tables as $table) {
            $schema = (string) $table->schema_name;
            $from = (string) $table->table_name;

            if (str_starts_with($from, $prefix)) {
                continue;
            }

            $to = $prefix.$from;

            if (strlen($to) > self::MAX_IDENTIFIER_BYTES) {
                throw new RuntimeException(
                    "Cannot rename [{$schema}.{$from}] to [{$schema}.{$to}]: target exceeds PostgreSQL's "
                    .self::MAX_IDENTIFIER_BYTES.'-byte identifier limit.'
                );
            }

            if (isset($existing[$schema][$to])) {
                throw new RuntimeException(
                    "Cannot rename [{$schema}.{$from}] to [{$schema}.{$to}]: target relation already exists."
                );
            }

            $plan[] = ['schema' => $schema, 'from' => $from, 'to' => $to];
        }

        foreach ($plan as $item) {
            $connection->statement(
                'alter table '.$this->quote($item['schema']).'.'.$this->quote($item['from'])
                .' rename to '.$this->quote($item['to'])
            );
        }

        return $plan;
    }

    /**
     * Renames the legacy migration repository table before Laravel inspects it,
     * so existing migration records are preserved instead of rerunning old migrations.
     */
    public function renameLegacyTable(Connection $connection, string $prefix, string $schema, string $logicalTable): bool
    {
        if ($prefix === '') {
            return false;
        }

        $target = $prefix.$logicalTable;

        if (strlen($target) > self::MAX_IDENTIFIER_BYTES) {
            throw new RuntimeException("Target table name [{$target}] exceeds PostgreSQL's 63-byte identifier limit.");
        }

        $rows = $connection->select(
            "select c.relname as table_name
             from pg_catalog.pg_class c
             join pg_catalog.pg_namespace n on n.oid = c.relnamespace
             where n.nspname = ? and c.relname in (?, ?) and c.relkind in ('r', 'p')",
            [$schema, $logicalTable, $target]
        );
        $names = array_map(static fn (object $row): string => (string) $row->table_name, $rows);

        if (in_array($target, $names, true) || ! in_array($logicalTable, $names, true)) {
            return false;
        }

        $connection->statement(
            'alter table '.$this->quote($schema).'.'.$this->quote($logicalTable)
            .' rename to '.$this->quote($target)
        );

        return true;
    }

    private function quote(string $identifier): string
    {
        return '"'.str_replace('"', '""', $identifier).'"';
    }
}
