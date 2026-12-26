<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\PackCommandOutput;
use App\Console\Commands\Concerns\ResolvesTenant;
use App\Domain\Pack\PackDriftService;
use App\Domain\Pack\PathRedactor;
use Illuminate\Console\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class PackDriftCommand extends Command
{
    use PackCommandOutput;
    use ResolvesTenant;

    protected $signature = 'pack:drift
        {--tenant= : Tenant id or tenant_code}
        {--json : Output the drift report as JSON}';

    protected $description = 'Inspect pack drift for a tenant against the installed manifest baseline (read-only)';

    public function handle(PathRedactor $paths, PackDriftService $drift): int
    {
        $tenant = $this->resolveTenantOption();
        if ($tenant === null) {
            return $this->tenantNotFound();
        }

        try {
            $report = $drift->check($tenant->id);
        } catch (Throwable $error) {
            return $this->failThrowable($error, $paths, 'PACK_DRIFT_FAILED');
        }

        if ($this->option('json')) {
            $this->output->writeln($this->encode($report), OutputInterface::OUTPUT_RAW);
        } else {
            $this->line(OutputFormatter::escape(sprintf(
                'Tenant %s (#%d) pack drift: %s (%s, %d drift(s))',
                $tenant->tenant_code,
                $tenant->id,
                $report['ok'] ? 'OK' : 'DRIFT',
                (string) $report['severity'],
                count($report['drifts']),
            )));
            foreach ($report['drifts'] as $entry) {
                $this->line(OutputFormatter::escape(sprintf(
                    ' - [%s] %s: %s (%s)',
                    (string) $entry['severity'],
                    (string) $entry['section'],
                    (string) $entry['message'],
                    (string) $entry['action'],
                )));
            }
        }

        return $report['ok'] ? self::SUCCESS : self::FAILURE;
    }
}
