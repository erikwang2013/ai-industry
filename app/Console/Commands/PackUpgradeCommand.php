<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\PackCommandOutput;
use App\Console\Commands\Concerns\ResolvesTenant;
use App\Domain\Pack\PackInstallException;
use App\Domain\Pack\PackOperationService;
use App\Domain\Pack\PackUpgradeService;
use App\Domain\Pack\PathRedactor;
use App\Models\SysTenant;
use App\Models\TenantPackBinding;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class PackUpgradeCommand extends Command
{
    use PackCommandOutput;
    use ResolvesTenant;

    protected $signature = 'pack:upgrade
        {target? : Tenant id/tenant_code, or pack id when --tenant is given}
        {--tenant= : Tenant id or tenant_code}
        {--to= : Target pack version (defaults to latest published)}
        {--idempotency-key= : Idempotency key (generated when omitted)}
        {--json : Output the operation as JSON}';

    protected $description = 'Upgrade a tenant binding to a newer version of its installed pack';

    public function handle(PathRedactor $paths, PackUpgradeService $upgrades, PackOperationService $operations): int
    {
        $tenantOption = $this->option('tenant');
        $hasTenantOption = is_string($tenantOption) && trim($tenantOption) !== '';
        $target = $this->argument('target');
        $target = is_string($target) && trim($target) !== '' ? trim($target) : null;

        $tenant = $hasTenantOption ? $this->resolveTenantOption() : ($target !== null ? $this->findTenant($target) : null);
        if (! $tenant instanceof SysTenant) {
            return $this->tenantNotFound();
        }

        if ($hasTenantOption && $target !== null) {
            $binding = TenantPackBinding::query()
                ->where('tenant_id', $tenant->id)
                ->orderByDesc('id')
                ->first();
            if ($binding instanceof TenantPackBinding && $binding->pack_id !== $target) {
                return $this->failCommand(
                    PackInstallException::PACK_UPGRADE_NOT_ALLOWED,
                    "Pack [{$target}] does not match tenant binding [{$binding->pack_id}].",
                );
            }
        }

        $to = $this->option('to');
        $to = is_string($to) && trim($to) !== '' ? trim($to) : null;
        $key = $this->option('idempotency-key');
        $key = is_string($key) && trim($key) !== '' ? trim($key) : (string) Str::uuid();

        try {
            $record = $upgrades->upgrade($tenant->id, $to, $key, 0);
        } catch (PackInstallException $exception) {
            return $this->failPackException($exception, $paths);
        } catch (Throwable $error) {
            return $this->failThrowable($error, $paths, PackInstallException::PACK_UPGRADE_FAILED);
        }

        $ok = $record->status === 'succeeded';
        $payload = [
            'ok' => $ok,
            'operation_id' => $record->id,
            'status' => $record->status,
            'tenant_id' => $record->tenant_id,
            'pack_id' => $record->to_pack_id,
            'from_version' => $record->from_version,
            'version' => $record->to_version,
            'idempotency_key' => $record->idempotency_key,
            'operation' => $operations->serialize($record),
        ];

        if ($this->option('json')) {
            $this->output->writeln($this->encode($payload), OutputInterface::OUTPUT_RAW);
        } else {
            $this->line(OutputFormatter::escape(sprintf(
                'Pack upgrade %s: operation #%d tenant #%d pack %s %s -> %s',
                $record->status,
                $record->id,
                $record->tenant_id,
                (string) $record->to_pack_id,
                (string) $record->from_version,
                (string) $record->to_version,
            )));
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    private function findTenant(string $value): ?SysTenant
    {
        if (ctype_digit($value)) {
            $tenant = SysTenant::query()->find((int) $value);
            if ($tenant instanceof SysTenant) {
                return $tenant;
            }
        }

        $tenant = SysTenant::query()->where('tenant_code', $value)->first();

        return $tenant instanceof SysTenant ? $tenant : null;
    }
}
