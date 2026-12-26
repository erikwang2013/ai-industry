<?php

namespace App\Console\Commands;

use App\Domain\Ops\OpsHealthService;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;

class OpsHealthReportCommand extends Command
{
    protected $signature = 'ops:health-report
        {--json : Output JSON}
        {--fail-on=critical : Exit non-zero on warn, critical or never}';

    protected $description = 'Report database, queue, outbox, scheduler, backup, partition, disk and scanner health';

    public function handle(OpsHealthService $health): int
    {
        $report = $health->report();
        $failOn = strtolower(trim((string) $this->option('fail-on')));

        if (! in_array($failOn, ['warn', 'critical', 'never'], true)) {
            $this->error('--fail-on must be warn, critical or never.');

            return self::INVALID;
        }

        if ($this->option('json')) {
            $this->output->writeln((string) json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), OutputInterface::OUTPUT_RAW);
        } else {
            $this->line('AI Industry ops health: '.strtoupper($report['status']).' (v'.$report['version'].')');

            foreach ($report['checks'] as $check) {
                $this->line(sprintf('  [%-6s] %-20s %s', strtoupper($check['status']), $check['key'], $check['message']));
            }
        }

        $shouldFail = ($failOn === 'warn' && in_array($report['status'], ['warn', 'critical'], true))
            || ($failOn === 'critical' && $report['status'] === 'critical');

        return $shouldFail ? self::FAILURE : self::SUCCESS;
    }
}
