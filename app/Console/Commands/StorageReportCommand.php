<?php

namespace App\Console\Commands;

use App\Domain\Maintenance\StorageReportService;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class StorageReportCommand extends Command
{
    protected $signature = 'maintenance:storage-report
        {--json : Output JSON}
        {--warn-mb= : Table size warning threshold in MB (default: maintenance.storage.warn_table_mb)}
        {--top= : Number of largest tables to list (default: maintenance.storage.top_tables)}
        {--fail-on-warn : Return a non-zero exit code when any table exceeds the warning threshold}';

    protected $description = 'Report PostgreSQL table/index sizes, dead tuples and capacity warnings';

    public function handle(StorageReportService $storage): int
    {
        try {
            $warnMb = $this->resolveWarnMb();
            $top = $this->resolveTop();
            $report = $storage->report($warnMb, $top);
        } catch (Throwable $exception) {
            if ($this->option('json')) {
                $this->output->writeln($this->encode(['error' => $exception->getMessage()]), OutputInterface::OUTPUT_RAW);
            } else {
                $this->error($exception->getMessage());
            }

            return self::FAILURE;
        }

        if ($this->option('json')) {
            $this->output->writeln($this->encode($report), OutputInterface::OUTPUT_RAW);
        } else {
            $this->outputHuman($report);
        }

        if ($this->option('fail-on-warn') && $report['warning_count'] > 0) {
            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function resolveWarnMb(): ?float
    {
        $option = $this->option('warn-mb');

        if ($option === null) {
            return null;
        }

        if (! is_string($option) || ! is_numeric($option) || (float) $option < 0) {
            throw new InvalidArgumentException('--warn-mb must be a non-negative number.');
        }

        return (float) $option;
    }

    private function resolveTop(): ?int
    {
        $option = $this->option('top');

        if ($option === null) {
            return null;
        }

        if (! is_string($option) || preg_match('/^[1-9][0-9]*$/', $option) !== 1) {
            throw new InvalidArgumentException('--top must be a positive integer.');
        }

        return (int) $option;
    }

    /**
     * @param  array{
     *     generated_at: string,
     *     warn_mb: float,
     *     threshold_bytes: int,
     *     top: int,
     *     schemas: list<array<string, mixed>>,
     *     totals: array<string, mixed>,
     *     top_tables: list<array<string, mixed>>,
     *     warnings: list<array<string, mixed>>,
     *     warning_count: int
     * }  $report
     */
    private function outputHuman(array $report): void
    {
        $this->line(sprintf(
            'Storage report at %s (warn threshold %s MB)',
            $report['generated_at'],
            $report['warn_mb'],
        ));

        $this->table(
            ['Schema', 'Tables', 'Total', 'Indexes', 'Est. rows', 'Dead tuples'],
            array_map(fn (array $schema): array => [
                (string) $schema['schema'],
                (string) $schema['table_count'],
                $this->humanBytes((int) $schema['total_bytes']),
                $this->humanBytes((int) $schema['index_bytes']),
                (string) $schema['estimated_rows'],
                (string) $schema['dead_tuples'],
            ], $report['schemas']),
        );

        $this->line('Top '.$report['top'].' tables:');
        $this->table(
            ['Schema', 'Table', 'Total', 'Indexes', 'Est. rows', 'Dead tuples'],
            array_map(fn (array $table): array => [
                (string) $table['schema'],
                (string) $table['table'],
                $this->humanBytes((int) $table['total_bytes']),
                $this->humanBytes((int) $table['index_bytes']),
                (string) $table['estimated_rows'],
                (string) $table['dead_tuples'],
            ], $report['top_tables']),
        );

        if ($report['warnings'] === []) {
            $this->line('No table exceeds the warning threshold.');

            return;
        }

        $this->warn($report['warning_count'].' table(s) exceed the warning threshold:');
        $this->table(
            ['Schema', 'Table', 'Total'],
            array_map(fn (array $table): array => [
                (string) $table['schema'],
                (string) $table['table'],
                $this->humanBytes((int) $table['total_bytes']),
            ], $report['warnings']),
        );
    }

    private function humanBytes(int $bytes): string
    {
        if ($bytes >= 1073741824) {
            return number_format($bytes / 1073741824, 2).' GB';
        }

        if ($bytes >= 1048576) {
            return number_format($bytes / 1048576, 2).' MB';
        }

        if ($bytes >= 1024) {
            return number_format($bytes / 1024, 2).' KB';
        }

        return $bytes.' B';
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
