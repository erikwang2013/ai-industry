<?php

namespace App\Console\Commands;

use App\Domain\Ops\DataLifecycleService;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;

class LifecycleReportCommand extends Command
{
    protected $signature = 'maintenance:lifecycle-report
        {--json : Output JSON}
        {--fail-on=never : fail-on=warn exits non-zero when a table exceeds threshold}';

    protected $description = 'Estimate row counts and sizes for high-growth core tables with retention guidance';

    public function handle(DataLifecycleService $lifecycle): int
    {
        $report = $lifecycle->report();
        $failOn = strtolower(trim((string) $this->option('fail-on')));

        if (! in_array($failOn, ['warn', 'never'], true)) {
            $this->error('--fail-on must be warn or never.');

            return self::INVALID;
        }

        if ($this->option('json')) {
            $this->output->writeln((string) json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), OutputInterface::OUTPUT_RAW);
        } else {
            $this->line('High-growth table lifecycle report (warn table MB: '.$report['warn_table_mb'].')');
            $this->table(
                ['Table', 'Estimated Rows', 'Size MB', 'Partitioned', 'Retention Days', 'Status', 'Recommendation'],
                array_map(static fn (array $item): array => [
                    $item['table'],
                    $item['estimated_rows'] ?? '-',
                    $item['size_mb'] ?? '-',
                    isset($item['partitioned']) ? ($item['partitioned'] ? 'yes' : 'no') : '-',
                    $item['retention_days'] ?? '-',
                    $item['status'],
                    $item['recommendation'] ?? 'table missing',
                ], $report['tables']),
            );
        }

        return $failOn === 'warn' && $report['status'] === 'warn' ? self::FAILURE : self::SUCCESS;
    }
}
