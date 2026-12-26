<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\PackCommandOutput;
use App\Console\Commands\Concerns\ResolvesTenant;
use App\Domain\Pack\PackInstallException;
use App\Domain\Pack\PackOperationService;
use App\Domain\Pack\PackSwitchService;
use App\Domain\Pack\PathRedactor;
use App\Models\SysTenant;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class PackSwitchCommand extends Command
{
    use PackCommandOutput;
    use ResolvesTenant;

    protected $signature = 'pack:switch
        {target? : Target pack id}
        {--tenant= : Tenant id or tenant_code}
        {--pack-version= : Target pack version (defaults to latest published)}
        {--idempotency-key= : Idempotency key (generated when omitted)}
        {--reason= : Reason for the switch request}
        {--json : Output the operation as JSON}';

    protected $description = 'Create a controlled cross-pack switch request (pending dual approval)';

    public function handle(PathRedactor $paths, PackSwitchService $switches, PackOperationService $operations): int
    {
        $tenant = $this->resolveTenantOption();
        if (! $tenant instanceof SysTenant) {
            return $this->tenantNotFound();
        }

        $target = $this->argument('target');
        $target = is_string($target) && trim($target) !== '' ? trim($target) : null;
        if ($target === null) {
            return $this->failCommand(PackInstallException::PACK_SWITCH_NOT_ALLOWED, 'Target pack id is required.');
        }

        $version = $this->option('pack-version');
        $version = is_string($version) && trim($version) !== '' ? trim($version) : null;
        $reason = $this->option('reason');
        $reason = is_string($reason) && trim($reason) !== '' ? trim($reason) : null;
        $key = $this->option('idempotency-key');
        $key = is_string($key) && trim($key) !== '' ? trim($key) : (string) Str::uuid();

        try {
            $result = $switches->create((int) $tenant->id, [
                'target_pack_id' => $target,
                'target_version' => $version,
                'reason' => $reason,
                'idempotency_key' => $key,
            ], 0);
        } catch (PackInstallException $exception) {
            return $this->failPackException($exception, $paths);
        } catch (Throwable $error) {
            return $this->failThrowable($error, $paths, PackInstallException::PACK_SWITCH_FAILED);
        }

        $record = $result['record'];
        $payload = [
            'ok' => true,
            'operation_id' => $record->id,
            'status' => $record->status,
            'tenant_id' => $record->tenant_id,
            'from_pack_id' => $record->from_pack_id,
            'from_version' => $record->from_version,
            'to_pack_id' => $record->to_pack_id,
            'to_version' => $record->to_version,
            'pack_id' => $record->to_pack_id,
            'version' => $record->to_version,
            'idempotency_key' => $record->idempotency_key,
            'approval_required' => $record->status === 'pending',
            'replayed' => $result['replayed'],
            'operation' => $operations->serialize($record),
        ];

        if ($this->option('json')) {
            $this->output->writeln($this->encode($payload), OutputInterface::OUTPUT_RAW);
        } else {
            $this->line(OutputFormatter::escape(sprintf(
                'Pack switch %s: operation #%d tenant #%d %s v%s -> %s v%s%s',
                $record->status,
                $record->id,
                $record->tenant_id,
                (string) $record->from_pack_id,
                (string) $record->from_version,
                (string) $record->to_pack_id,
                (string) $record->to_version,
                $record->status === 'pending' ? ' (dual approval required)' : '',
            )));
        }

        return self::SUCCESS;
    }
}
