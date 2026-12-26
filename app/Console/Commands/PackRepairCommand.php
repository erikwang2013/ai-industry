<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\PackCommandOutput;
use App\Console\Commands\Concerns\ResolvesTenant;
use App\Domain\Pack\PackInstallException;
use App\Domain\Pack\PackRepairService;
use App\Domain\Pack\PathRedactor;
use Illuminate\Console\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class PackRepairCommand extends Command
{
    use PackCommandOutput;
    use ResolvesTenant;

    protected $signature = 'pack:repair
        {--tenant= : Tenant id or tenant_code}
        {--dry-run : Plan safe repairs without applying them (default)}
        {--confirm : Apply safe repairs}
        {--json : Output the repair report as JSON}';

    protected $description = 'Plan or apply safe pack drift repairs (indexes, constraints, pack metadata)';

    public function handle(PathRedactor $paths, PackRepairService $repair): int
    {
        $dryRunFlag = (bool) $this->option('dry-run');
        $confirm = (bool) $this->option('confirm');
        if ($dryRunFlag && $confirm) {
            return $this->failCommand('INVALID_ARGUMENT', 'Use either --dry-run or --confirm, not both.');
        }

        $tenant = $this->resolveTenantOption();
        if ($tenant === null) {
            return $this->tenantNotFound();
        }

        try {
            $result = $repair->repair($tenant->id, ! $confirm, 0);
        } catch (PackInstallException $exception) {
            return $this->failPackException($exception, $paths);
        } catch (Throwable $error) {
            return $this->failThrowable($error, $paths, 'PACK_REPAIR_FAILED');
        }

        if ($this->option('json')) {
            $this->output->writeln($this->encode($result), OutputInterface::OUTPUT_RAW);
        } else {
            $this->line(OutputFormatter::escape(sprintf(
                'Pack repair%s tenant #%d: %s, %d action(s), %d refused',
                $result['dry_run'] ? ' (dry-run)' : '',
                $tenant->id,
                $result['ok'] ? 'OK' : 'DRIFT REMAINING',
                count($result['actions']),
                count($result['refused']),
            )));
            foreach ($result['actions'] as $action) {
                $this->line(OutputFormatter::escape(' action: '.(string) $action['type'].(isset($action['name']) ? ' '.$action['name'] : '')));
            }
            foreach ($result['refused'] as $refusal) {
                $this->line(OutputFormatter::escape(sprintf(
                    ' refused [%s] %s: %s',
                    (string) $refusal['severity'],
                    (string) $refusal['section'],
                    (string) $refusal['message'],
                )));
            }
        }

        if ($result['dry_run'] === true) {
            return self::SUCCESS;
        }

        return $result['ok'] ? self::SUCCESS : self::FAILURE;
    }
}
