<?php

namespace App\Console\Commands;

use App\Domain\Audit\OperationLogger;
use App\Domain\Maintenance\PartitionManager;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class PartitionsCommand extends Command
{
    protected $signature = 'maintenance:partitions
        {--table= : Registered partition table (default: all registered tables)}
        {--ensure : Create missing monthly and default partitions}
        {--months= : Months ahead to pre-create (default: maintenance.months_ahead)}
        {--report : Show partition status (default when no other action is given)}
        {--archive-before= : Archive partitions whose upper bound is <= this UTC date/time; dry-run without --confirm}
        {--confirm : Required with --archive-before to detach and rename old partitions}
        {--json : Output JSON}';

    protected $description = 'Inspect and maintain PostgreSQL range partitions for append-only tables';

    public function handle(PartitionManager $partitions, OperationLogger $audit): int
    {
        $json = (bool) $this->option('json');

        try {
            $tables = $this->resolveTables();
            $ensure = (bool) $this->option('ensure');
            $report = (bool) $this->option('report');
            $confirm = (bool) $this->option('confirm');
            $archiveBefore = $this->option('archive-before');

            if ($archiveBefore !== null) {
                if (! is_string($archiveBefore) || trim($archiveBefore) === '') {
                    throw new InvalidArgumentException('--archive-before requires a date value (YYYY-MM-DD).');
                }

                if ($ensure || $report) {
                    throw new InvalidArgumentException('--archive-before cannot be combined with --ensure or --report.');
                }

                return $this->archive($partitions, $audit, $tables, trim($archiveBefore), $confirm, $json);
            }

            if ($confirm) {
                throw new InvalidArgumentException('--confirm requires --archive-before=YYYY-MM-DD.');
            }

            if ($ensure) {
                return $this->ensure($partitions, $audit, $tables, $json);
            }

            return $this->report($partitions, $tables, $json);
        } catch (Throwable $exception) {
            Log::error('maintenance.partitions.failed', ['message' => $exception->getMessage()]);

            if ($json) {
                $this->output->writeln($this->encode(['error' => $exception->getMessage()]), OutputInterface::OUTPUT_RAW);
            } else {
                $this->error($exception->getMessage());
            }

            return self::FAILURE;
        }
    }

    /**
     * @return list<string>
     */
    private function resolveTables(): array
    {
        $registered = PartitionManager::registeredTables();
        $option = $this->option('table');

        if ($option === null) {
            return $registered;
        }

        if (! is_string($option) || trim($option) === '') {
            throw new InvalidArgumentException('--table requires a schema.table value.');
        }

        $table = trim($option);

        if (! in_array($table, $registered, true)) {
            throw new InvalidArgumentException(
                "Unknown table [{$table}]; registered tables: ".implode(', ', $registered).'.'
            );
        }

        return [$table];
    }

    /**
     * @param  list<string>  $tables
     */
    private function ensure(PartitionManager $partitions, OperationLogger $audit, array $tables, bool $json): int
    {
        $months = $this->resolveMonths();
        $results = [];

        foreach ($tables as $table) {
            $result = $partitions->forTable($table)->ensurePartitions(null, $months);
            $results[] = $result;

            Log::info('maintenance.partitions.ensure', [
                'table' => $result['table'],
                'months_ahead' => $months,
                'created' => $result['created'],
                'existing_count' => count($result['existing']),
            ]);
        }

        $audit->log(
            action: 'maintenance.partitions.ensure',
            objectType: 'partition_maintenance',
            after: ['months_ahead' => $months, 'tables' => $results],
            overrides: ['actor_type' => 'system', 'terminal' => 'service', 'tenant_id' => 0],
        );

        $payload = ['action' => 'ensure', 'months_ahead' => $months, 'tables' => $results];

        if ($json) {
            $this->output->writeln($this->encode($payload), OutputInterface::OUTPUT_RAW);

            return self::SUCCESS;
        }

        foreach ($results as $result) {
            $this->line(sprintf(
                '%s: created [%s]; existing [%s]',
                $result['table'],
                implode(', ', $result['created']),
                implode(', ', $result['existing']),
            ));
        }

        return self::SUCCESS;
    }

    /**
     * @param  list<string>  $tables
     */
    private function report(PartitionManager $partitions, array $tables, bool $json): int
    {
        $results = [];

        foreach ($tables as $table) {
            $results[] = $partitions->forTable($table)->status($table);
        }

        if ($json) {
            $this->output->writeln($this->encode(['action' => 'report', 'tables' => $results]), OutputInterface::OUTPUT_RAW);

            return self::SUCCESS;
        }

        foreach ($results as $result) {
            $this->line($result['table'].' (key '.$result['key'].', default '.$result['default_partition'].')');

            $this->table(
                ['Partition', 'Bound', 'Size (bytes)', 'Estimated rows'],
                array_map(static fn (array $partition): array => [
                    $partition['name'],
                    $partition['bound'],
                    (string) $partition['size_bytes'],
                    (string) $partition['estimated_rows'],
                ], $result['partitions']),
            );
        }

        return self::SUCCESS;
    }

    /**
     * @param  list<string>  $tables
     */
    private function archive(
        PartitionManager $partitions,
        OperationLogger $audit,
        array $tables,
        string $rawCutoff,
        bool $confirm,
        bool $json,
    ): int {
        try {
            $cutoff = CarbonImmutable::parse($rawCutoff, 'UTC')->utc();
        } catch (Throwable $exception) {
            throw new InvalidArgumentException(
                "Invalid --archive-before value [{$rawCutoff}]; expected YYYY-MM-DD.",
                0,
                $exception,
            );
        }

        $dryRun = ! $confirm;
        $results = [];

        foreach ($tables as $table) {
            $result = $partitions->forTable($table)->archiveBefore($cutoff, $dryRun);
            $results[] = $result;

            Log::info('maintenance.partitions.archive', [
                'table' => $result['table'],
                'cutoff' => $result['cutoff'],
                'dry_run' => $result['dry_run'],
                'candidates' => array_column($result['candidates'], 'partition'),
                'archived' => array_column($result['archived'], 'partition'),
            ]);
        }

        if (! $dryRun) {
            $audit->log(
                action: 'maintenance.partitions.archive',
                objectType: 'partition_maintenance',
                after: [
                    'cutoff' => $cutoff->toIso8601String(),
                    'archived' => array_map(
                        static fn (array $result): array => [
                            'table' => $result['table'],
                            'archived' => $result['archived'],
                        ],
                        $results,
                    ),
                ],
                overrides: ['actor_type' => 'system', 'terminal' => 'service', 'tenant_id' => 0],
            );
        }

        $payload = [
            'action' => 'archive',
            'cutoff' => $cutoff->toIso8601String(),
            'dry_run' => $dryRun,
            'tables' => $results,
        ];

        if ($json) {
            $this->output->writeln($this->encode($payload), OutputInterface::OUTPUT_RAW);

            return self::SUCCESS;
        }

        foreach ($results as $result) {
            $list = $dryRun ? $result['candidates'] : $result['archived'];

            if ($list === []) {
                $this->line("{$result['table']}: no partitions with upper bound <= {$result['cutoff']}.");

                continue;
            }

            $this->line(sprintf(
                '%s: %s %d partition(s) for cutoff %s.',
                $result['table'],
                $dryRun ? 'would archive (dry-run, pass --confirm)' : 'archived',
                count($list),
                $result['cutoff'],
            ));

            $this->table(
                ['Partition', 'Upper bound', 'Archive table', 'Estimated rows'],
                array_map(static fn (array $candidate): array => [
                    $candidate['partition'],
                    $candidate['upper_bound'],
                    $candidate['archive_name'],
                    (string) $candidate['estimated_rows'],
                ], $list),
            );
        }

        return self::SUCCESS;
    }

    private function resolveMonths(): int
    {
        $option = $this->option('months');

        if ($option === null) {
            $configured = config('maintenance.months_ahead', 2);

            return is_numeric($configured) ? (int) $configured : 2;
        }

        if (! is_string($option) || preg_match('/^[0-9]+$/', $option) !== 1) {
            throw new InvalidArgumentException('--months must be a non-negative integer.');
        }

        return (int) $option;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function encode(array $payload): string
    {
        return (string) json_encode(
            $payload,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRETTY_PRINT,
        );
    }
}
