<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\PackCommandOutput;
use App\Console\Commands\Concerns\ResolvesTenant;
use App\Domain\Archive\ArchiveCleanupService;
use App\Domain\Pack\PackInstallException;
use App\Domain\Pack\PathRedactor;
use App\Models\SysTenant;
use Illuminate\Console\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class PackArchiveStatusCommand extends Command
{
    use PackCommandOutput;
    use ResolvesTenant;

    protected $signature = 'pack:archive-status
        {--tenant= : Tenant id or tenant_code; omit to scan all archived tenants}
        {--json : Output the status report as JSON}';

    protected $description = 'Show archived pack schemas, retention days, expiry and cleanup status';

    public function handle(PathRedactor $paths, ArchiveCleanupService $cleanup): int
    {
        $tenantOption = $this->option('tenant');
        $tenantId = null;
        if (is_string($tenantOption) && trim($tenantOption) !== '') {
            $tenant = $this->resolveTenantOption();
            if (! $tenant instanceof SysTenant) {
                return $this->tenantNotFound();
            }
            $tenantId = (int) $tenant->id;
        }

        try {
            $scan = $cleanup->scan($tenantId);
        } catch (PackInstallException $exception) {
            return $this->failPackException($exception, $paths);
        } catch (Throwable $error) {
            return $this->failThrowable($error, $paths, PackInstallException::PACK_CLEANUP_FAILED);
        }

        $payload = ['ok' => true] + $scan;

        if ($this->option('json')) {
            $this->output->writeln($this->encode($payload), OutputInterface::OUTPUT_RAW);
        } else {
            $this->line(sprintf(
                'Archive status: %d archive(s), %d due.',
                (int) ($scan['archive_count'] ?? 0),
                (int) ($scan['due_count'] ?? 0),
            ));
            foreach ($scan['archives'] as $entry) {
                if (! is_array($entry)) {
                    continue;
                }
                $this->line(OutputFormatter::escape(sprintf(
                    '  %s tenant #%d pack=%s v%s status=%s expires_at=%s',
                    (string) ($entry['archive_id'] ?? ''),
                    (int) ($entry['tenant_id'] ?? 0),
                    (string) ($entry['pack_id'] ?? '-'),
                    (string) ($entry['pack_version'] ?? '-'),
                    (string) ($entry['status'] ?? ''),
                    (string) ($entry['expires_at'] ?? '-'),
                )));
            }
        }

        return self::SUCCESS;
    }
}
