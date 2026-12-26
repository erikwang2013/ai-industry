<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ResolvesTenant;
use App\Domain\Ops\TenantUsageService;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;

class TenantUsageCommand extends Command
{
    use ResolvesTenant;

    protected $signature = 'tenant:usage
        {--tenant= : Tenant id or tenant_code (required)}
        {--json : Output JSON}';

    protected $description = 'Report tenant usage metrics and soft-quota status';

    public function handle(TenantUsageService $usageService): int
    {
        $tenant = $this->resolveTenantOption();

        if ($tenant === null) {
            $this->error('Tenant not found; pass --tenant=<id|tenant_code>.');

            return self::FAILURE;
        }

        $usage = $usageService->usage((int) $tenant->id);

        if ($this->option('json')) {
            $this->output->writeln((string) json_encode($usage, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), OutputInterface::OUTPUT_RAW);

            return self::SUCCESS;
        }

        $this->line("Tenant usage: {$usage['tenant_name']} ({$usage['tenant_code']}) [".strtoupper($usage['status']).']');

        foreach ($usage['items'] as $item) {
            $limit = $item['limit'] > 0 ? $item['limit'].'' : 'unlimited';
            $this->line(sprintf(
                '  [%-6s] %-22s %s / %s %s',
                strtoupper((string) $item['status']),
                $item['label'].' ('.$item['key'].')',
                (string) $item['used'],
                $limit,
                (string) $item['unit'],
            ));
        }

        return self::SUCCESS;
    }
}
