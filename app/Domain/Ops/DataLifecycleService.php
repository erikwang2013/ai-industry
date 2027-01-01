<?php

namespace App\Domain\Ops;

use Illuminate\Support\Facades\DB;

/**
 * Estimates size and row counts of high-growth core tables using PostgreSQL
 * catalog statistics (no full table scans), and compares them with the
 * lifecycle retention guidance in config/ops.php. Report-only: no deletes.
 */
final class DataLifecycleService
{
    /**
     * @return array{status: string, warn_table_mb: int, tables: list<array<string, mixed>>}
     */
    public function report(): array
    {
        $config = config('ops.lifecycle.tables', []);
        $tables = is_array($config) ? $config : [];
        $warnMb = max(1, (int) config('ops.lifecycle.warn_table_mb', 1024));
        $prefix = (string) DB::connection()->getTablePrefix();
        $items = [];
        $status = OpsHealthService::STATUS_OK;

        foreach ($tables as $logical => $meta) {
            if (! is_string($logical) || ! is_array($meta)) {
                continue;
            }

            $physical = $prefix.$logical;
            $row = DB::selectOne(<<<'SQL'
                select c.relkind,
                       greatest(c.reltuples, 0)::bigint as est_rows,
                       case
                           when c.relkind = 'p' then coalesce((
                               select sum(pg_total_relation_size(p.relid))
                               from pg_partition_tree(c.oid) p
                           ), 0)
                           else pg_total_relation_size(c.oid)
                       end as size_bytes
                from pg_class c
                join pg_namespace n on n.oid = c.relnamespace
                where n.nspname = 'core' and c.relname = ?
            SQL, [$physical]);

            if ($row === null) {
                $items[] = [
                    'table' => 'core.'.$logical,
                    'label' => (string) __((string) ($meta['label'] ?? $logical)),
                    'exists' => false,
                    'status' => OpsHealthService::STATUS_WARN,
                ];

                continue;
            }

            $sizeBytes = (int) ($row->size_bytes ?? 0);
            $sizeMb = round($sizeBytes / 1048576, 2);
            $itemStatus = $sizeMb > $warnMb ? OpsHealthService::STATUS_WARN : OpsHealthService::STATUS_OK;

            if ($itemStatus === OpsHealthService::STATUS_WARN) {
                $status = OpsHealthService::STATUS_WARN;
            }

            $items[] = [
                'table' => 'core.'.$logical,
                'label' => (string) __((string) ($meta['label'] ?? $logical)),
                'exists' => true,
                'partitioned' => (string) ($row->relkind ?? '') === 'p',
                'estimated_rows' => (int) ($row->est_rows ?? 0),
                'size_bytes' => $sizeBytes,
                'size_mb' => $sizeMb,
                'retention_days' => (int) ($meta['retention_days'] ?? 365),
                'status' => $itemStatus,
                'recommendation' => match (true) {
                    (string) ($row->relkind ?? '') === 'p' => __('Partitioned: follow maintenance:partitions archive/retention policy'),
                    $sizeMb > $warnMb => __('Exceeds alert threshold: evaluate archiving, partitioning or cleanup'),
                    default => __('Monitor regularly and plan cleanup by retention days'),
                },
            ];
        }

        return [
            'status' => $status,
            'warn_table_mb' => $warnMb,
            'tables' => $items,
        ];
    }
}
