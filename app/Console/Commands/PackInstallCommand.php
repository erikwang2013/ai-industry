<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\PackCommandOutput;
use App\Console\Commands\Concerns\ResolvesTenant;
use App\Domain\Pack\PackInstaller;
use App\Domain\Pack\PackInstallException;
use App\Domain\Pack\PackOperationService;
use App\Domain\Pack\PathRedactor;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class PackInstallCommand extends Command
{
    use PackCommandOutput;
    use ResolvesTenant;

    protected $signature = 'pack:install
        {packId : Published pack id}
        {--tenant= : Tenant id or tenant_code}
        {--pack-version= : Published pack version (defaults to latest)}
        {--params-file= : JSON object file with install params}
        {--idempotency-key= : Idempotency key (generated when omitted)}
        {--json : Output the operation as JSON}';

    protected $description = 'Install a published pack into a provisioning tenant';

    public function handle(PathRedactor $paths, PackInstaller $installer, PackOperationService $operations): int
    {
        $tenant = $this->resolveTenantOption();
        if ($tenant === null) {
            return $this->tenantNotFound();
        }

        $params = [];
        $paramsFile = $this->option('params-file');
        if (is_string($paramsFile) && trim($paramsFile) !== '') {
            if (! is_file($paramsFile) || ! is_readable($paramsFile)) {
                return $this->failCommand('PACK_PARAMS_INVALID', 'Params file could not be read.');
            }
            try {
                $decoded = json_decode((string) file_get_contents($paramsFile), true, 512, JSON_THROW_ON_ERROR);
            } catch (Throwable) {
                return $this->failCommand('PACK_PARAMS_INVALID', 'Params file is not valid JSON.');
            }
            if (! is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
                return $this->failCommand('PACK_PARAMS_INVALID', 'Params file must contain a JSON object.');
            }
            $params = $decoded;
        }

        $version = $this->option('pack-version');
        $version = is_string($version) && trim($version) !== '' ? trim($version) : null;
        $key = $this->option('idempotency-key');
        $key = is_string($key) && trim($key) !== '' ? trim($key) : (string) Str::uuid();

        try {
            $record = $installer->install($tenant->id, trim((string) $this->argument('packId')), $version, $params, $key, 0);
        } catch (PackInstallException $exception) {
            return $this->failPackException($exception, $paths);
        } catch (Throwable $error) {
            return $this->failThrowable($error, $paths, PackInstallException::PACK_INSTALL_FAILED);
        }

        $ok = $record->status === 'succeeded';
        $payload = [
            'ok' => $ok,
            'operation_id' => $record->id,
            'status' => $record->status,
            'tenant_id' => $record->tenant_id,
            'pack_id' => $record->to_pack_id,
            'version' => $record->to_version,
            'idempotency_key' => $record->idempotency_key,
            'operation' => $operations->serialize($record),
        ];

        if ($this->option('json')) {
            $this->output->writeln($this->encode($payload), OutputInterface::OUTPUT_RAW);
        } else {
            $this->line(OutputFormatter::escape(sprintf(
                'Pack install %s: operation #%d tenant #%d pack %s v%s',
                $record->status,
                $record->id,
                $record->tenant_id,
                (string) $record->to_pack_id,
                (string) $record->to_version,
            )));
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
