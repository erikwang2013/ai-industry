<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ResolvesTenant;
use App\Domain\Feature\FeatureFlagService;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;

class FeatureListCommand extends Command
{
    use ResolvesTenant;

    protected $signature = 'feature:list
        {--tenant= : Tenant id or tenant_code; omit for global/default view}
        {--json : Output JSON}';

    protected $description = 'List business feature kill switches and their effective state';

    public function handle(FeatureFlagService $features): int
    {
        $tenant = $this->resolveTenantOption();
        $tenantId = $tenant?->id;

        if ($this->option('tenant') !== null && trim((string) $this->option('tenant')) !== '' && $tenant === null) {
            if ($this->option('json')) {
                $this->output->writeln((string) json_encode([
                    'error_code' => 'TENANT_NOT_FOUND',
                    'message' => 'Tenant not found.',
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), OutputInterface::OUTPUT_RAW);
            } else {
                $this->error('Tenant not found.');
            }

            return self::FAILURE;
        }

        $items = $features->all($tenantId);

        if ($this->option('json')) {
            $this->output->writeln((string) json_encode([
                'tenant_id' => $tenantId,
                'features' => $items,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), OutputInterface::OUTPUT_RAW);

            return self::SUCCESS;
        }

        $this->table(
            ['Key', 'Category', 'Effective', 'Env', 'Tenant', 'Rollout%', 'Description'],
            array_map(static fn (array $item): array => [
                $item['key'],
                $item['category'],
                $item['effective'] ? 'enabled' : 'disabled',
                $item['env_enabled'] ? 'on' : 'off',
                $item['tenant_enabled'] ? 'on' : 'off',
                $item['rollout_percent'] ?? 100,
                $item['description'],
            ], $items),
        );

        return self::SUCCESS;
    }
}
