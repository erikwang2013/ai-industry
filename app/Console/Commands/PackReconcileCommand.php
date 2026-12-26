<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\PackCommandOutput;
use App\Console\Commands\Concerns\ResolvesTenant;
use App\Domain\Pack\PackReconcileService;
use App\Domain\Pack\PathRedactor;
use Illuminate\Console\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class PackReconcileCommand extends Command
{
    use PackCommandOutput;
    use ResolvesTenant;

    protected $signature = 'pack:reconcile
        {--tenant= : Optional tenant id or tenant_code (defaults to all active/frozen tenants)}
        {--json : Output the reconcile report as JSON}';

    protected $description = 'Scan active/frozen tenants for pack drift and record reconcile audit entries (read-only)';

    public function handle(PathRedactor $paths, PackReconcileService $reconcile): int
    {
        $tenantOption = $this->option('tenant');
        $tenant = null;
        if (is_string($tenantOption) && trim($tenantOption) !== '') {
            $tenant = $this->resolveTenantOption();
            if ($tenant === null) {
                return $this->tenantNotFound();
            }
        }

        try {
            $result = $reconcile->reconcile($tenant?->id);
        } catch (Throwable $error) {
            return $this->failThrowable($error, $paths, 'PACK_RECONCILE_FAILED');
        }

        if ($this->option('json')) {
            $this->output->writeln($this->encode($result), OutputInterface::OUTPUT_RAW);
        } else {
            $this->line(OutputFormatter::escape(sprintf(
                'Pack reconcile: %d checked, %d drifted, status %s',
                (int) $result['checked'],
                (int) $result['drifted'],
                $result['ok'] ? 'OK' : 'DRIFT',
            )));
            foreach ($result['tenants'] as $row) {
                $this->line(OutputFormatter::escape(sprintf(
                    ' - tenant #%d %s pack %s v%s: %s (%d drift(s))',
                    (int) $row['tenant_id'],
                    $row['ok'] ? 'ok' : 'drift',
                    is_string($row['pack_id']) ? $row['pack_id'] : '-',
                    is_string($row['pack_version']) ? $row['pack_version'] : '-',
                    (string) $row['severity'],
                    (int) $row['drift_count'],
                )));
            }
        }

        return $result['ok'] ? self::SUCCESS : self::FAILURE;
    }
}
