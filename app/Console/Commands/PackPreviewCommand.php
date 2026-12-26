<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\PackCommandOutput;
use App\Console\Commands\Concerns\ResolvesTenant;
use App\Domain\Pack\MigrationRunner;
use App\Domain\Pack\PackInstaller;
use App\Domain\Pack\PackInstallException;
use App\Domain\Pack\PackManifestValidator;
use App\Domain\Pack\PackUpgradePreviewer;
use App\Domain\Pack\PathRedactor;
use App\Models\TenantPackBinding;
use Illuminate\Console\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class PackPreviewCommand extends Command
{
    use PackCommandOutput;
    use ResolvesTenant;

    protected $signature = 'pack:preview
        {packId : Pack id under packs/ or pack directory / manifest.yaml}
        {--tenant= : Tenant id or tenant_code}
        {--pack-version= : Target version (defaults to latest published)}
        {--json : Output the preview report as JSON}';

    protected $description = 'Validate/preview a pack, or preview install/upgrade for a tenant (read-only)';

    public function handle(
        PathRedactor $paths,
        PackManifestValidator $validator,
        MigrationRunner $migrations,
        PackUpgradePreviewer $upgrader,
        PackInstaller $installer,
    ): int {
        $packId = trim((string) $this->argument('packId'));
        $tenantOption = $this->option('tenant');
        $version = $this->option('pack-version');
        $version = is_string($version) && trim($version) !== '' ? trim($version) : null;

        if (! is_string($tenantOption) || trim($tenantOption) === '') {
            return $this->previewWithoutTenant($packId, $paths, $validator, $migrations);
        }

        $tenant = $this->resolveTenantOption();
        if ($tenant === null) {
            return $this->tenantNotFound();
        }

        $binding = TenantPackBinding::query()
            ->where('tenant_id', $tenant->id)
            ->orderByDesc('id')
            ->first();
        $isUpgrade = $binding instanceof TenantPackBinding
            && $binding->pack_id === $packId
            && in_array($binding->binding_status, ['active', 'frozen'], true);

        try {
            if ($isUpgrade) {
                $mode = 'upgrade';
                $report = $upgrader->preview($tenant->id, $version);
            } else {
                $mode = 'install';
                $report = $installer->preview($tenant->id, $packId, $version);
                $report['rollbacks'] = $report['rollback_plan'];
            }
        } catch (PackInstallException $exception) {
            return $this->failPackException($exception, $paths);
        } catch (Throwable $error) {
            return $this->failThrowable($error, $paths, 'PACK_PREVIEW_FAILED');
        }

        $ok = ($report['compatible'] ?? false) === true;
        $payload = ['ok' => $ok, 'mode' => $mode] + $report;

        if ($this->option('json')) {
            $this->output->writeln($this->encode($payload), OutputInterface::OUTPUT_RAW);
        } else {
            $this->line(OutputFormatter::escape(sprintf(
                'Tenant %s (#%d) %s preview: %s',
                $tenant->tenant_code,
                $tenant->id,
                $mode,
                $ok ? 'compatible' : 'incompatible',
            )));
            foreach (is_array($report['conflicts'] ?? null) ? $report['conflicts'] : [] as $conflict) {
                $this->line(OutputFormatter::escape(' - '.$conflict));
            }
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    private function previewWithoutTenant(
        string $packId,
        PathRedactor $paths,
        PackManifestValidator $validator,
        MigrationRunner $migrations,
    ): int {
        try {
            $result = $validator->validate($packId);
        } catch (Throwable $error) {
            return $this->failThrowable($error, $paths, 'PACK_PREVIEW_FAILED');
        }

        if (! $result->isValid() || $result->manifest === null) {
            if ($this->option('json')) {
                $this->output->writeln($this->encode(['ok' => false, 'mode' => 'validate'] + $result->toArray()), OutputInterface::OUTPUT_RAW);
            } else {
                $this->error('Pack validation failed.');
                foreach ($result->errors as $issue) {
                    $this->line(OutputFormatter::escape("[{$issue->code}] {$issue->path}: {$issue->message}"));
                }
            }

            return self::FAILURE;
        }

        $manifest = $result->manifest;
        try {
            $steps = $migrations->preview($manifest);
        } catch (Throwable $error) {
            return $this->failThrowable($error, $paths, 'PACK_PREVIEW_FAILED');
        }
        $manual = 0;
        foreach ($steps as $step) {
            if (($step['status'] ?? null) === 'manual_review') {
                $manual++;
            }
        }

        $payload = [
            'ok' => true,
            'mode' => 'validate',
            'valid' => true,
            'pack_id' => $manifest->packId,
            'name' => $manifest->name,
            'version' => $manifest->version,
            'manifest_checksum' => $manifest->manifestChecksum,
            'counts' => $manifest->counts,
            'migrations' => ['count' => count($steps), 'manual_review' => $manual, 'steps' => $steps],
        ];

        if ($this->option('json')) {
            $this->output->writeln($this->encode($payload), OutputInterface::OUTPUT_RAW);
        } else {
            $this->line(OutputFormatter::escape("Pack {$manifest->packId} v{$manifest->version} valid; {$payload['migrations']['count']} migration step(s), {$manual} manual review."));
        }

        return self::SUCCESS;
    }
}
