<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\PackCommandOutput;
use App\Console\Commands\Concerns\ResolvesTenant;
use App\Domain\Pack\PackInstallException;
use App\Domain\Pack\PackOperationService;
use App\Domain\Pack\PackUpgradeService;
use App\Domain\Pack\PathRedactor;
use App\Models\PackOperationRecord;
use Illuminate\Console\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class PackRollbackCommand extends Command
{
    use PackCommandOutput;
    use ResolvesTenant;

    protected $signature = 'pack:rollback
        {opId? : Pack operation id}
        {--tenant= : Tenant id or tenant_code}
        {--operation= : Pack operation id}
        {--json : Output the operation as JSON}';

    protected $description = 'Roll back a tenant pack upgrade to its pre-upgrade snapshot';

    public function handle(PathRedactor $paths, PackUpgradeService $upgrades, PackOperationService $operations): int
    {
        $tenant = $this->resolveTenantOption();
        if ($tenant === null) {
            return $this->tenantNotFound();
        }

        $operationOption = $this->option('operation');
        $raw = is_string($operationOption) && trim($operationOption) !== ''
            ? trim($operationOption)
            : trim((string) $this->argument('opId'));
        if (! ctype_digit($raw) || (int) $raw <= 0) {
            return $this->failCommand('PACK_OPERATION_INVALID', 'Pass --operation=<id> (positive integer).');
        }
        $opId = (int) $raw;

        $existing = PackOperationRecord::query()->find($opId);
        if (! $existing instanceof PackOperationRecord || (int) $existing->tenant_id !== (int) $tenant->id) {
            return $this->failCommand(PackInstallException::PACK_NOT_FOUND, "Pack operation [{$opId}] was not found.");
        }

        try {
            $record = $upgrades->rollback($opId, 0);
        } catch (PackInstallException $exception) {
            return $this->failPackException($exception, $paths);
        } catch (Throwable $error) {
            return $this->failThrowable($error, $paths, PackInstallException::PACK_ROLLBACK_FAILED);
        }

        $ok = $record->status === 'rolled_back';
        $payload = [
            'ok' => $ok,
            'operation_id' => $record->id,
            'status' => $record->status,
            'tenant_id' => $record->tenant_id,
            'pack_id' => $record->from_pack_id,
            'version' => $record->from_version,
            'rollback_point' => $record->rollback_point,
            'operation' => $operations->serialize($record),
        ];

        if ($this->option('json')) {
            $this->output->writeln($this->encode($payload), OutputInterface::OUTPUT_RAW);
        } else {
            $this->line(OutputFormatter::escape(sprintf(
                'Pack rollback %s: operation #%d tenant #%d restored %s v%s',
                $record->status,
                $record->id,
                $record->tenant_id,
                (string) $record->from_pack_id,
                (string) $record->from_version,
            )));
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
