<?php

namespace App\Domain\Maintenance;

use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Read-only PostgreSQL storage capacity inspection across core, tenant_* and
 * archive_<id>_<ts> schemas. Leaf relations (including partition children) are
 * measured, so partitioned parents are not double-counted.
 *
 * @phpstan-type TableUsage array{
 *     schema: string,
 *     table: string,
 *     table_bytes: int,
 *     index_bytes: int,
 *     total_bytes: int,
 *     size_mb: float,
 *     estimated_rows: int,
 *     live_tuples: int,
 *     dead_tuples: int
 * }
 * @phpstan-type SchemaUsage array{
 *     schema: string,
 *     table_count: int,
 *     table_bytes: int,
 *     index_bytes: int,
 *     total_bytes: int,
 *     total_mb: float,
 *     estimated_rows: int,
 *     live_tuples: int,
 *     dead_tuples: int
 * }
 */
class StorageReportService
{
    /**
     * @return array{
     *     generated_at: string,
     *     warn_mb: float,
     *     threshold_bytes: int,
     *     top: int,
     *     schemas: list<SchemaUsage>,
     *     totals: SchemaUsage,
     *     top_tables: list<TableUsage>,
     *     warnings: list<TableUsage>,
     *     warning_count: int
     * }
     */
    public function report(?float $warnMb = null, ?int $top = null): array
    {
        if ($warnMb === null) {
            $configuredWarn = config('maintenance.storage.warn_table_mb', 1024);
            $warnMb = is_numeric($configuredWarn) ? (float) $configuredWarn : 1024.0;
        }

        if ($top === null) {
            $configuredTop = config('maintenance.storage.top_tables', 15);
            $top = is_numeric($configuredTop) ? (int) $configuredTop : 15;
        }

        if (! is_finite($warnMb) || $warnMb < 0) {
            throw new InvalidArgumentException('warn_mb must be a non-negative finite number.');
        }

        if ($top < 1) {
            throw new InvalidArgumentException('top must be a positive integer.');
        }

        $connection = $this->connection();
        $thresholdBytes = (int) round($warnMb * 1024 * 1024);
        $tables = $this->tables($connection);
        $schemaStats = [];
        $totals = $this->emptySchemaUsage('__all__');

        foreach ($tables as $table) {
            $schema = $table['schema'];

            if (! isset($schemaStats[$schema])) {
                $schemaStats[$schema] = $this->emptySchemaUsage($schema);
            }

            $schemaStats[$schema]['table_count']++;
            $this->accumulate($schemaStats[$schema], $table);
            $this->accumulate($totals, $table);
        }

        ksort($schemaStats);
        $schemas = array_values($schemaStats);

        usort($tables, self::compareTables(...));

        $warnings = [];

        foreach ($tables as $table) {
            if ($table['total_bytes'] > $thresholdBytes) {
                $warnings[] = $table;
            }
        }

        return [
            'generated_at' => CarbonImmutable::now('UTC')->toIso8601String(),
            'warn_mb' => $warnMb,
            'threshold_bytes' => $thresholdBytes,
            'top' => $top,
            'schemas' => $schemas,
            'totals' => $totals,
            'top_tables' => array_slice($tables, 0, $top),
            'warnings' => $warnings,
            'warning_count' => count($warnings),
        ];
    }

    private function connection(): Connection
    {
        $connection = DB::connection();

        if ($connection->getDriverName() !== 'pgsql') {
            throw new RuntimeException('Storage reporting requires the PostgreSQL driver.');
        }

        return $connection;
    }

    /**
     * @return list<TableUsage>
     */
    private function tables(Connection $connection): array
    {
        $rows = $connection->select(<<<'SQL'
            select n.nspname as schema_name,
                   c.relname as table_name,
                   pg_table_size(c.oid) as table_bytes,
                   pg_indexes_size(c.oid) as index_bytes,
                   pg_total_relation_size(c.oid) as total_bytes,
                   greatest(c.reltuples, 0)::bigint as estimated_rows,
                   coalesce(s.n_live_tup, 0)::bigint as live_tuples,
                   coalesce(s.n_dead_tup, 0)::bigint as dead_tuples
            from pg_class c
            join pg_namespace n on n.oid = c.relnamespace
            left join pg_stat_all_tables s on s.relid = c.oid
            where c.relkind = 'r'
              and (
                  n.nspname = 'core'
                  or n.nspname ~ '^tenant_[1-9][0-9]{0,18}$'
                  or n.nspname ~ '^archive_[1-9][0-9]{0,18}_[0-9]{8}T[0-9]{6}Z$'
              )
        SQL);

        $tables = [];

        foreach ($rows as $row) {
            $totalBytes = (int) $row->total_bytes;

            $tables[] = [
                'schema' => (string) $row->schema_name,
                'table' => (string) $row->table_name,
                'table_bytes' => (int) $row->table_bytes,
                'index_bytes' => (int) $row->index_bytes,
                'total_bytes' => $totalBytes,
                'size_mb' => round($totalBytes / 1048576, 3),
                'estimated_rows' => (int) $row->estimated_rows,
                'live_tuples' => (int) $row->live_tuples,
                'dead_tuples' => (int) $row->dead_tuples,
            ];
        }

        return $tables;
    }

    /**
     * @param  TableUsage  $a
     * @param  TableUsage  $b
     */
    private static function compareTables(array $a, array $b): int
    {
        return [$b['total_bytes'], $a['schema'], $a['table']] <=> [$a['total_bytes'], $b['schema'], $b['table']];
    }

    /**
     * @return SchemaUsage
     */
    private function emptySchemaUsage(string $schema): array
    {
        return [
            'schema' => $schema,
            'table_count' => 0,
            'table_bytes' => 0,
            'index_bytes' => 0,
            'total_bytes' => 0,
            'total_mb' => 0.0,
            'estimated_rows' => 0,
            'live_tuples' => 0,
            'dead_tuples' => 0,
        ];
    }

    /**
     * @param  SchemaUsage  $usage
     * @param  TableUsage  $table
     */
    private function accumulate(array &$usage, array $table): void
    {
        $usage['table_bytes'] += $table['table_bytes'];
        $usage['index_bytes'] += $table['index_bytes'];
        $usage['total_bytes'] += $table['total_bytes'];
        $usage['estimated_rows'] += $table['estimated_rows'];
        $usage['live_tuples'] += $table['live_tuples'];
        $usage['dead_tuples'] += $table['dead_tuples'];
        $usage['total_mb'] = round($usage['total_bytes'] / 1048576, 3);
    }
}
