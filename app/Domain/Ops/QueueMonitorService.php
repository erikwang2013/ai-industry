<?php

namespace App\Domain\Ops;

use App\Domain\Audit\OperationLogger;
use App\Models\SysUser;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Read-only queue inspection for the admin queue monitor page, plus a
 * single failed-job retry that reuses Laravel's queue:retry command and B12
 * audit. Never exposes raw payloads or exception traces in listings.
 */
final class QueueMonitorService
{
    private const LIST_LIMIT = 100;

    public function __construct(
        private readonly OperationLogger $logger,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function overview(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $driver = (string) config('queue.default');
        $table = (string) config('queue.connections.database.table', 'jobs');
        $failedTable = (string) config('queue.failed.table', 'failed_jobs');
        $database = $driver === 'database';

        if (! $database) {
            return [
                'driver' => $driver,
                'available' => false,
                'status' => OpsHealthService::STATUS_SKIPPED,
                'pending' => 0,
                'oldest_seconds' => 0,
                'failed_total' => 0,
                'failed_24h' => 0,
                'failed_7d' => 0,
                'queues' => [],
                'thresholds' => $this->thresholds(),
            ];
        }

        $pending = (int) DB::table($table)->count();
        $oldest = DB::table($table)->min('created_at');
        $oldestAge = is_numeric($oldest) ? max(0, $now->getTimestamp() - (int) $oldest) : 0;
        $failedTotal = (int) DB::table($failedTable)->count();
        $failed24h = (int) DB::table($failedTable)->where('failed_at', '>=', $now->subDay()->toDateTimeString())->count();
        $failed7d = (int) DB::table($failedTable)->where('failed_at', '>=', $now->subDays(7)->toDateTimeString())->count();

        $queues = [];

        foreach (DB::table($table)->select('queue', DB::raw('count(*) as aggregate'), DB::raw('min(created_at) as oldest'))->groupBy('queue')->orderByDesc('aggregate')->get() as $row) {
            $queueOldest = is_numeric($row->oldest ?? null) ? (int) $row->oldest : null;
            $queues[] = [
                'queue' => (string) ($row->queue ?? 'default'),
                'pending' => (int) ($row->aggregate ?? 0),
                'oldest_seconds' => $queueOldest === null ? 0 : max(0, $now->getTimestamp() - $queueOldest),
            ];
        }

        $thresholds = $this->thresholds();
        $warn = $pending > $thresholds['queue_backlog']
            || $oldestAge > $thresholds['queue_oldest_seconds']
            || $failed24h > $thresholds['failed_jobs'];

        return [
            'driver' => $driver,
            'available' => true,
            'status' => $warn ? OpsHealthService::STATUS_WARN : OpsHealthService::STATUS_OK,
            'pending' => $pending,
            'oldest_seconds' => $oldestAge,
            'failed_total' => $failedTotal,
            'failed_24h' => $failed24h,
            'failed_7d' => $failed7d,
            'queues' => $queues,
            'thresholds' => $thresholds,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function failedJobs(string $filterQueue = '', int $limit = self::LIST_LIMIT): array
    {
        $failedTable = (string) config('queue.failed.table', 'failed_jobs');
        $query = DB::table($failedTable)->orderByDesc('failed_at')->orderByDesc('id');
        $queue = trim($filterQueue);

        if ($queue !== '') {
            $query->where('queue', $queue);
        }

        $rows = [];

        foreach ($query->limit(max(1, min(self::LIST_LIMIT, $limit)))->get() as $row) {
            $payload = $this->decodePayload((string) ($row->payload ?? ''));
            $rows[] = [
                'id' => (int) ($row->id ?? 0),
                'uuid' => (string) ($row->uuid ?? ''),
                'connection' => (string) ($row->connection ?? ''),
                'queue' => (string) ($row->queue ?? ''),
                'job' => $this->jobName($payload),
                'exception' => $this->exceptionSummary((string) ($row->exception ?? '')),
                'failed_at' => (string) ($row->failed_at ?? ''),
            ];
        }

        return $rows;
    }

    /**
     * @return list<string>
     */
    public function failedQueues(): array
    {
        $failedTable = (string) config('queue.failed.table', 'failed_jobs');

        return DB::table($failedTable)
            ->whereNotNull('queue')
            ->distinct()
            ->orderBy('queue')
            ->pluck('queue')
            ->map(static fn (mixed $queue): string => (string) $queue)
            ->values()
            ->all();
    }

    /**
     * Requeue one failed job through Laravel's queue:retry command and audit it.
     *
     * @return array{uuid: string, queue: string, job: string}
     */
    public function retryFailedJob(SysUser $actor, string $uuid, ?int $tenantId = null, ?string $ip = null): array
    {
        $failedTable = (string) config('queue.failed.table', 'failed_jobs');
        $uuid = trim($uuid);
        $row = $uuid === '' ? null : DB::table($failedTable)->where('uuid', $uuid)->first();

        if ($row === null) {
            throw new RuntimeException('FAILED_JOB_NOT_FOUND');
        }

        $payload = $this->decodePayload((string) ($row->payload ?? ''));
        $jobName = $this->jobName($payload);

        try {
            $exitCode = Artisan::call('queue:retry', ['id' => [$uuid]]);
        } catch (Throwable) {
            throw new RuntimeException('FAILED_JOB_RETRY_FAILED');
        }

        if ($exitCode !== 0 || DB::table($failedTable)->where('uuid', $uuid)->exists()) {
            throw new RuntimeException('FAILED_JOB_RETRY_FAILED');
        }

        $overrides = [
            'actor_type' => 'human',
            'actor_id' => (int) $actor->id,
            'terminal' => 'pc',
        ];

        if ($tenantId !== null && $tenantId > 0) {
            $overrides['tenant_id'] = $tenantId;
        }

        if ($ip !== null && $ip !== '') {
            $overrides['ip'] = $ip;
        }

        $this->logger->log(
            action: 'queue.retry',
            objectType: 'failed_job',
            objectId: $uuid,
            after: [
                'connection' => (string) ($row->connection ?? ''),
                'queue' => (string) ($row->queue ?? ''),
                'job' => $jobName,
            ],
            overrides: $overrides,
        );

        return [
            'uuid' => $uuid,
            'queue' => (string) ($row->queue ?? ''),
            'job' => $jobName,
        ];
    }

    /**
     * @return array{queue_backlog: int, queue_oldest_seconds: int, failed_jobs: int}
     */
    private function thresholds(): array
    {
        $config = config('ops.thresholds', []);
        $config = is_array($config) ? $config : [];

        return [
            'queue_backlog' => (int) ($config['queue_backlog'] ?? 500),
            'queue_oldest_seconds' => (int) ($config['queue_oldest_seconds'] ?? 600),
            'failed_jobs' => (int) ($config['failed_jobs'] ?? 10),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function decodePayload(string $payload): array
    {
        try {
            $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return [];
        }

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function jobName(array $payload): string
    {
        $display = $payload['displayName'] ?? null;

        if (is_string($display) && $display !== '') {
            return $display;
        }

        $job = $payload['job'] ?? null;

        if (is_string($job) && $job !== '') {
            return $job;
        }

        $command = data_get($payload, 'data.commandName');

        return is_string($command) && $command !== '' ? $command : '(unknown)';
    }

    private function exceptionSummary(string $exception): string
    {
        $first = strtok($exception, "\n");
        $text = is_string($first) ? $first : $exception;

        return $text === '' ? '' : mb_substr(trim($text), 0, 300);
    }
}
