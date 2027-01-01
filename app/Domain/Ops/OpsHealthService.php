<?php

namespace App\Domain\Ops;

use App\Domain\Maintenance\PartitionManager;
use App\Models\NotificationOutbox;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Aggregates operational signals without external calls: database latency,
 * database queue backlog/failures, notification outbox backlog, scheduler
 * heartbeat, backup freshness, operation_log partition coverage, disk space
 * and attachment scanner mode. Used by ops:health-report, /metrics and the
 * Filament health page.
 */
final class OpsHealthService
{
    public const HEARTBEAT_CACHE_KEY = 'ops:scheduler:heartbeat';

    public const STATUS_OK = 'ok';

    public const STATUS_WARN = 'warn';

    public const STATUS_CRITICAL = 'critical';

    public const STATUS_SKIPPED = 'skipped';

    /**
     * @return array{
     *     status: string,
     *     healthy: bool,
     *     version: string,
     *     environment: string,
     *     time: string,
     *     checks: array<string, array<string, mixed>>,
     *     metrics: array<string, int|float>
     * }
     */
    public function report(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();

        $checks = [
            'database' => $this->check('database', fn (): array => $this->databaseCheck($now)),
            'queue' => $this->check('queue', fn (): array => $this->queueCheck($now)),
            'outbox' => $this->check('outbox', fn (): array => $this->outboxCheck($now)),
            'scheduler' => $this->check('scheduler', fn (): array => $this->schedulerCheck($now)),
            'backup' => $this->check('backup', fn (): array => $this->backupCheck($now)),
            'restore_drill' => $this->check('restore_drill', fn (): array => $this->restoreDrillCheck($now)),
            'archive' => $this->check('archive', fn (): array => $this->archiveCheck($now)),
            'partitions' => $this->check('partitions', fn (): array => $this->partitionCheck($now)),
            'disk' => $this->check('disk', fn (): array => $this->diskCheck()),
            'attachment_scanner' => $this->check('attachment_scanner', fn (): array => $this->scannerCheck()),
        ];

        $status = self::STATUS_OK;
        $healthy = true;

        foreach ($checks as $check) {
            if ($check['status'] === self::STATUS_CRITICAL) {
                $status = self::STATUS_CRITICAL;
                $healthy = false;
            } elseif ($check['status'] === self::STATUS_WARN && $status === self::STATUS_OK) {
                $status = self::STATUS_WARN;
            }
        }

        $metrics = [];

        foreach ($checks as $check) {
            foreach ($check['metrics'] as $metric => $value) {
                if (is_int($value) || is_float($value)) {
                    $metrics[$metric] = $value;
                }
            }
        }

        return [
            'status' => $status,
            'healthy' => $healthy,
            'version' => (string) config('app.version'),
            'environment' => (string) app()->environment(),
            'time' => $now->toIso8601String(),
            'checks' => $checks,
            'metrics' => $metrics,
        ];
    }

    /**
     * @param  array<string, mixed>  $report
     */
    public function toPrometheus(array $report): string
    {
        $lines = [
            '# HELP ai_industry_up 1 when overall status is not critical.',
            '# TYPE ai_industry_up gauge',
            'ai_industry_up '.($report['healthy'] ? '1' : '0'),
            '# HELP ai_industry_check_status Check status: 1 ok, 0 warn/critical, -1 skipped.',
            '# TYPE ai_industry_check_status gauge',
        ];

        /** @var array<string, array<string, mixed>> $checks */
        $checks = $report['checks'];

        foreach ($checks as $name => $check) {
            $value = match ($check['status']) {
                self::STATUS_OK => 1,
                self::STATUS_SKIPPED => -1,
                default => 0,
            };
            $lines[] = 'ai_industry_check_status{check="'.$this->metricLabel($name).'"} '.$value;
        }

        /** @var array<string, int|float> $metrics */
        $metrics = $report['metrics'];

        foreach ($metrics as $name => $value) {
            $lines[] = 'ai_industry_'.$this->metricLabel($name).' '.$this->metricValue($value);
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * @param  callable(): array<string, mixed>  $callback
     * @return array<string, mixed>
     */
    private function check(string $key, callable $callback): array
    {
        try {
            $result = $callback();
        } catch (Throwable $exception) {
            return [
                'key' => $key,
                'status' => self::STATUS_CRITICAL,
                'ok' => false,
                'message' => 'Check failed: '.$exception->getMessage(),
                'metrics' => [],
            ];
        }

        $result['key'] = $key;
        $result['ok'] = in_array($result['status'], [self::STATUS_OK, self::STATUS_SKIPPED], true);

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function databaseCheck(CarbonImmutable $now): array
    {
        $started = microtime(true);
        DB::select('select 1');
        $latencyMs = round((microtime(true) - $started) * 1000, 2);

        return [
            'status' => self::STATUS_OK,
            'message' => 'Database reachable.',
            'metrics' => ['db_latency_ms' => $latencyMs, 'timestamp' => $now->getTimestamp()],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function queueCheck(CarbonImmutable $now): array
    {
        $driver = config('queue.default');

        if ($driver !== 'database') {
            return [
                'status' => self::STATUS_SKIPPED,
                'message' => 'Queue driver is not database; pending backlog check skipped.',
                'metrics' => ['queue_pending' => 0, 'queue_oldest_seconds' => 0, 'failed_jobs_24h' => 0],
            ];
        }

        $table = (string) config('queue.connections.database.table', 'jobs');
        $failedTable = (string) config('queue.failed.table', 'failed_jobs');
        $pending = (int) DB::table($table)->count();
        $oldest = DB::table($table)->min('created_at');
        $oldestAge = is_numeric($oldest) ? max(0, $now->getTimestamp() - (int) $oldest) : 0;
        $failed24h = (int) DB::table($failedTable)->where('failed_at', '>=', now()->subDay())->count();

        $thresholds = config('ops.thresholds', []);
        $warn = $pending > (int) ($thresholds['queue_backlog'] ?? 500)
            || $oldestAge > (int) ($thresholds['queue_oldest_seconds'] ?? 600)
            || $failed24h > (int) ($thresholds['failed_jobs'] ?? 10);

        return [
            'status' => $warn ? self::STATUS_WARN : self::STATUS_OK,
            'message' => $warn ? 'Queue backlog or recent failed jobs exceed threshold.' : 'Queue backlog within thresholds.',
            'metrics' => [
                'queue_pending' => $pending,
                'queue_oldest_seconds' => $oldestAge,
                'failed_jobs_24h' => $failed24h,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function outboxCheck(CarbonImmutable $now): array
    {
        $query = NotificationOutbox::query()->whereIn('status', ['pending', 'sending']);
        $pending = (int) (clone $query)->count();
        $oldest = (clone $query)->min('created_at');
        $oldestAge = $oldest !== null ? max(0, $now->getTimestamp() - CarbonImmutable::parse((string) $oldest)->getTimestamp()) : 0;

        $thresholds = config('ops.thresholds', []);
        $warn = $pending > (int) ($thresholds['outbox_backlog'] ?? 500)
            || $oldestAge > (int) ($thresholds['outbox_oldest_seconds'] ?? 900);

        return [
            'status' => $warn ? self::STATUS_WARN : self::STATUS_OK,
            'message' => $warn ? 'Notification outbox backlog exceeds threshold.' : 'Notification outbox healthy.',
            'metrics' => [
                'outbox_pending' => $pending,
                'outbox_oldest_seconds' => $oldestAge,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function schedulerCheck(CarbonImmutable $now): array
    {
        $raw = Cache::get(self::HEARTBEAT_CACHE_KEY);
        $required = (bool) config('ops.heartbeat_required', true);

        if (! is_numeric($raw)) {
            return [
                'status' => $required ? self::STATUS_WARN : self::STATUS_SKIPPED,
                'message' => $required ? 'Scheduler heartbeat missing; ensure schedule:work and ops:heartbeat are running.' : 'Scheduler heartbeat not required.',
                'metrics' => ['heartbeat_age_seconds' => -1],
            ];
        }

        $age = max(0, $now->getTimestamp() - (int) $raw);
        $staleAfter = max(60, (int) config('ops.thresholds.heartbeat_stale_seconds', 180));

        return [
            'status' => $age > $staleAfter ? self::STATUS_WARN : self::STATUS_OK,
            'message' => $age > $staleAfter ? 'Scheduler heartbeat is stale.' : 'Scheduler heartbeat fresh.',
            'metrics' => ['heartbeat_age_seconds' => $age],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function backupCheck(CarbonImmutable $now): array
    {
        if (! (bool) config('ops.backup_required', false)) {
            return [
                'status' => self::STATUS_SKIPPED,
                'message' => 'Backup freshness check disabled (OPS_BACKUP_REQUIRED=false).',
                'metrics' => ['backup_age_seconds' => -1],
            ];
        }

        $dir = rtrim((string) config('ops.backup_dir', storage_path('app/backups')), '/');
        $candidates = is_dir($dir) ? glob($dir.'/backup_*', GLOB_ONLYDIR) : false;
        $latestMtime = 0;

        foreach ($candidates === false ? [] : $candidates as $candidate) {
            $mtime = @filemtime($candidate);

            if (is_int($mtime) && $mtime > $latestMtime) {
                $latestMtime = $mtime;
            }
        }

        if ($latestMtime === 0) {
            return [
                'status' => self::STATUS_WARN,
                'message' => 'No backup batch found in '.$dir.'.',
                'metrics' => ['backup_age_seconds' => -1],
            ];
        }

        $age = max(0, $now->getTimestamp() - $latestMtime);
        $maxAge = max(1, (int) config('ops.thresholds.backup_age_hours', 36)) * 3600;

        return [
            'status' => $age > $maxAge ? self::STATUS_WARN : self::STATUS_OK,
            'message' => $age > $maxAge ? 'Latest backup batch is older than threshold.' : 'Latest backup batch is fresh.',
            'metrics' => ['backup_age_seconds' => $age],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function restoreDrillCheck(CarbonImmutable $now): array
    {
        $required = (bool) config('ops.drill_required', false);
        $dir = rtrim((string) config('ops.drill_report_dir', storage_path('app/drills')), '/');
        $files = is_dir($dir) ? glob($dir.'/*.json') : false;
        $latest = null;
        $latestMtime = 0;

        foreach ($files === false ? [] : $files as $file) {
            $mtime = @filemtime($file);

            if (! is_int($mtime) || $mtime <= $latestMtime) {
                continue;
            }

            $decoded = json_decode((string) @file_get_contents($file), true);

            if (! is_array($decoded)) {
                continue;
            }

            $latest = $decoded;
            $latestMtime = $mtime;
        }

        if ($latest === null) {
            return [
                'status' => $required ? self::STATUS_WARN : self::STATUS_SKIPPED,
                'message' => $required ? 'No restore drill report found; schedule a periodic restore drill.' : 'Restore drill check not required.',
                'metrics' => ['restore_drill_age_seconds' => -1, 'restore_drill_success' => -1],
            ];
        }

        $success = ($latest['success'] ?? false) === true;
        $finished = $latest['finished_at'] ?? null;
        $finishedTs = is_string($finished) ? strtotime($finished) : false;
        $age = max(0, $now->getTimestamp() - (is_int($finishedTs) ? $finishedTs : $latestMtime));
        $maxAge = max(1, (int) config('ops.drill_max_age_hours', 192)) * 3600;

        if (! $success) {
            return [
                'status' => self::STATUS_WARN,
                'message' => 'Latest restore drill report is not successful.',
                'metrics' => ['restore_drill_age_seconds' => $age, 'restore_drill_success' => 0],
            ];
        }

        return [
            'status' => $age > $maxAge ? self::STATUS_WARN : self::STATUS_OK,
            'message' => $age > $maxAge ? 'Latest restore drill is older than threshold.' : 'Latest restore drill is fresh and successful.',
            'metrics' => ['restore_drill_age_seconds' => $age, 'restore_drill_success' => 1],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function partitionCheck(CarbonImmutable $now): array
    {
        $status = (new PartitionManager('core.operation_log'))->status('core.operation_log');
        $currentSuffix = '_'.$now->format('Y_m');
        $nextSuffix = '_'.$now->addMonthNoOverflow()->format('Y_m');
        $hasCurrent = false;
        $hasNext = false;

        /** @var list<array{name: string}> $partitions */
        $partitions = $status['partitions'];

        foreach ($partitions as $partition) {
            $name = (string) $partition['name'];
            $hasCurrent = $hasCurrent || str_ends_with($name, $currentSuffix);
            $hasNext = $hasNext || str_ends_with($name, $nextSuffix);
        }

        $statusValue = $hasCurrent ? ($hasNext ? self::STATUS_OK : self::STATUS_WARN) : self::STATUS_WARN;

        return [
            'status' => $statusValue,
            'message' => ! $hasCurrent
                ? 'Current month operation_log partition is missing.'
                : (! $hasNext ? 'Next month operation_log partition is not pre-created.' : 'operation_log partitions cover current and next month.'),
            'metrics' => [
                'operation_log_partition_current' => $hasCurrent ? 1 : 0,
                'operation_log_partition_next' => $hasNext ? 1 : 0,
                'operation_log_partition_rows' => (int) $status['total_estimated_rows'],
                'operation_log_partition_bytes' => (int) $status['total_size_bytes'],
            ],
        ];
    }

    /**
     * WAL archiving health (pg_stat_archiver): a failed archive newer than the
     * last success or a stale archive is warned so operator sees a filling
     * pg_wal before the postgres volume runs out of space.
     *
     * @return array<string, mixed>
     */
    private function archiveCheck(CarbonImmutable $now): array
    {
        $mode = (string) DB::scalar("select current_setting('archive_mode')");

        if (! in_array($mode, ['on', 'always'], true)) {
            return ['status' => self::STATUS_SKIPPED, 'message' => 'WAL archiving is off (archive_mode='.$mode.').', 'metrics' => []];
        }

        $row = DB::selectOne('select archived_count, failed_count, last_archived_time, last_failed_time from pg_stat_archiver');
        $archived = is_object($row) ? (int) ($row->archived_count ?? 0) : 0;
        $failed = is_object($row) ? (int) ($row->failed_count ?? 0) : 0;
        $lastArchived = is_object($row) && is_string($row->last_archived_time ?? null)
            ? CarbonImmutable::parse($row->last_archived_time) : null;
        $lastFailed = is_object($row) && is_string($row->last_failed_time ?? null)
            ? CarbonImmutable::parse($row->last_failed_time) : null;

        $failedPending = $lastFailed !== null && ($lastArchived === null || $lastFailed->greaterThan($lastArchived));
        $maxAgeSeconds = max(60, (int) config('ops.thresholds.archive_max_age_minutes', 30) * 60);
        $age = $lastArchived !== null ? max(0, $now->getTimestamp() - $lastArchived->getTimestamp()) : null;
        $stale = $archived > 0 && $age !== null && $age > $maxAgeSeconds;
        $warn = $failedPending || $stale || ($archived === 0 && $failed > 0);

        return [
            'status' => $warn ? self::STATUS_WARN : self::STATUS_OK,
            'message' => $failedPending
                ? "WAL archiving is failing (failed_count={$failed})."
                : ($stale
                    ? 'Last archived WAL segment is older than the configured threshold.'
                    : 'WAL archiving is healthy.'),
            'metrics' => [
                'archive_archived_count' => $archived,
                'archive_failed_count' => $failed,
                'archive_last_archived_age_seconds' => $age ?? -1,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function diskCheck(): array
    {
        if (! function_exists('disk_free_space') || ! function_exists('disk_total_space')) {
            return ['status' => self::STATUS_SKIPPED, 'message' => 'Disk functions unavailable.', 'metrics' => []];
        }

        $configured = config('ops.disk_paths', []);
        $paths = is_array($configured) && $configured !== [] ? $configured : [storage_path()];
        $worstPercent = null;
        $worstPath = null;
        $metrics = [];

        foreach ($paths as $path) {
            if (! is_string($path) || $path === '' || ! is_dir($path)) {
                continue;
            }

            $free = @disk_free_space($path);
            $total = @disk_total_space($path);

            if (! is_float($free) || ! is_float($total) || $total <= 0) {
                continue;
            }

            $percent = round(($free / $total) * 100, 2);
            $key = 'disk_free_percent_'.preg_replace('/[^a-zA-Z0-9]+/', '_', trim($path, '/'));

            $metrics[$key] = $percent;
            $metrics[$key.'_total_bytes'] = (int) $total;

            if ($worstPercent === null || $percent < $worstPercent) {
                $worstPercent = $percent;
                $worstPath = $path;
                $metrics['disk_free_bytes'] = (int) $free;
                $metrics['disk_total_bytes'] = (int) $total;
            }
        }

        if ($worstPercent === null) {
            return ['status' => self::STATUS_SKIPPED, 'message' => 'Unable to read disk space.', 'metrics' => []];
        }

        $metrics['disk_free_percent'] = $worstPercent;
        $warn = $worstPercent < (float) config('ops.thresholds.disk_free_percent', 10.0);

        return [
            'status' => $warn ? self::STATUS_WARN : self::STATUS_OK,
            'message' => $warn
                ? "Free disk space is below threshold on [{$worstPath}]."
                : 'Free disk space is healthy.',
            'metrics' => $metrics,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function scannerCheck(): array
    {
        $driver = (string) config('attachment.scanner.driver', 'signature');
        $ok = in_array($driver, ['signature', 'clamav'], true);

        return [
            'status' => $ok ? self::STATUS_OK : self::STATUS_WARN,
            'message' => $ok ? 'Attachment scanner driver: '.$driver.'.' : 'Attachment scanner is in noop mode; configure signature or clamav in production.',
            'metrics' => ['attachment_scanner_noop' => $ok ? 0 : 1],
        ];
    }

    private function metricLabel(string $value): string
    {
        return (string) preg_replace('/[^a-zA-Z0-9_]/', '_', $value);
    }

    private function metricValue(int|float $value): string
    {
        return is_float($value) ? rtrim(rtrim(sprintf('%.6F', $value), '0'), '.') : (string) $value;
    }
}
