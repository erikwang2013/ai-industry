<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ResolvesTenant;
use App\Domain\Retention\RetentionException;
use App\Domain\Retention\RetentionService;
use App\Models\SysTenant;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;

class RetentionScanCommand extends Command
{
    use ResolvesTenant;

    protected $signature = 'retention:scan
        {--tenant= : Tenant id or tenant_code; omit to scan all active tenants}
        {--json : Output the scan report as JSON}';

    protected $description = 'Scan expired data per retention config and create pending cleanup data requests';

    public function handle(RetentionService $service): int
    {
        $option = $this->option('tenant');
        $tenantId = null;

        if (is_string($option) && trim($option) !== '') {
            $tenant = $this->resolveTenantOption();

            if (! $tenant instanceof SysTenant) {
                $message = "Tenant [{$option}] was not found.";

                if ($this->option('json')) {
                    $this->output->writeln((string) json_encode(['error_code' => 'RETENTION_TENANT_NOT_FOUND', 'message' => $message], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), OutputInterface::OUTPUT_RAW);
                } else {
                    $this->error($message);
                }

                return self::FAILURE;
            }

            $tenantId = (int) $tenant->id;
        }

        try {
            $report = $service->scan($tenantId);
        } catch (RetentionException $exception) {
            if ($this->option('json')) {
                $this->output->writeln((string) json_encode(['error_code' => $exception->errorCode, 'message' => $exception->getMessage()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), OutputInterface::OUTPUT_RAW);
            } else {
                $this->error($exception->getMessage());
            }

            return self::FAILURE;
        }

        if ($this->option('json')) {
            $this->output->writeln((string) json_encode(
                $report,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRETTY_PRINT,
            ), OutputInterface::OUTPUT_RAW);

            return self::SUCCESS;
        }

        if ($report['tenants'] === []) {
            $this->line('No active tenants to scan.');

            return self::SUCCESS;
        }

        foreach ($report['tenants'] as $tenantReport) {
            $this->line(sprintf(
                'Tenant %s (#%d): created %d cleanup request(s), %d existing request(s).',
                $tenantReport['tenant_code'],
                $tenantReport['tenant_id'],
                count($tenantReport['created_requests']),
                count($tenantReport['existing_requests']),
            ));

            foreach ($tenantReport['categories'] as $category => $info) {
                if (! $info['configured']) {
                    continue;
                }

                $this->line(sprintf('  %s: %d due item(s), retention_days=%d', $category, $info['due_count'], $info['retention_days'] ?? 0));
            }
        }

        return self::SUCCESS;
    }
}
