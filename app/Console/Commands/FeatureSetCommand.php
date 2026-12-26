<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ResolvesTenant;
use App\Domain\Feature\FeatureFlagService;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;

class FeatureSetCommand extends Command
{
    use ResolvesTenant;

    protected $signature = 'feature:set
        {key : Feature key (e.g. llm, automation)}
        {state : on|off}
        {--rollout= : Rollout percent 0..100}
        {--tenant= : Tenant id or tenant_code}
        {--json : Output JSON}';

    protected $description = 'Enable or disable a tenant business feature kill switch';

    public function handle(FeatureFlagService $features): int
    {
        $key = trim((string) $this->argument('key'));
        $state = strtolower(trim((string) $this->argument('state')));
        $tenant = $this->resolveTenantOption();

        if (! $features->isKnown($key)) {
            return $this->failOutput('FEATURE_UNKNOWN', "Unknown feature kill switch [{$key}].");
        }

        if (! in_array($state, ['on', 'off', 'true', 'false', '1', '0'], true)) {
            return $this->failOutput('FEATURE_INVALID_STATE', 'State must be on or off.');
        }

        if ($tenant === null) {
            return $this->failOutput('TENANT_NOT_FOUND', 'Tenant not found; pass --tenant=<id|tenant_code>.');
        }

        $enabled = in_array($state, ['on', 'true', '1'], true);
        $rollout = $this->option('rollout');

        if ($rollout !== null && $rollout !== '' && (! is_numeric($rollout) || (int) $rollout < 0 || (int) $rollout > 100)) {
            return $this->failOutput('FEATURE_INVALID_ROLLOUT', 'Rollout must be an integer between 0 and 100.');
        }

        $features->setTenantEnabled((int) $tenant->id, $key, $enabled);

        if ($rollout !== null && $rollout !== '') {
            $result = $features->setTenantRollout((int) $tenant->id, $key, (int) $rollout);
        } else {
            $result = $features->describeOne($key, (int) $tenant->id);
        }

        if ($this->option('json')) {
            $this->output->writeln((string) json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), OutputInterface::OUTPUT_RAW);
        } else {
            $this->line("Feature [{$key}] tenant #{$tenant->id} tenant_enabled=".($result['tenant_enabled'] ? 'true' : 'false').' rollout='.($result['rollout_percent'] ?? 100).' effective='.($result['effective'] ? 'true' : 'false'));
        }

        return self::SUCCESS;
    }

    private function failOutput(string $code, string $message): int
    {
        if ($this->option('json')) {
            $this->output->writeln((string) json_encode(['error_code' => $code, 'message' => $message], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), OutputInterface::OUTPUT_RAW);
        } else {
            $this->error($message);
        }

        return self::FAILURE;
    }
}
