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

class PackCleanupArchivesCommand extends Command
{
    use PackCommandOutput;
    use ResolvesTenant;

    protected $signature = 'pack:cleanup-archives
        {--tenant= : Tenant id or tenant_code; omit to scan all archived tenants}
        {--dry-run : List retention candidates without deleting (default unless --confirm)}
        {--confirm : Actually drop due archive schemas (requires --approval and --reviewer)}
        {--approval= : Completed B16 retention_cleanup data request id}
        {--reviewer= : Reviewer user id or username (distinct from approvers)}
        {--json : Output the report as JSON}';

    protected $description = 'Scan archive retention and safely drop due archived schemas after dual approval';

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

        $confirm = (bool) $this->option('confirm') && ! (bool) $this->option('dry-run');

        try {
            if (! $confirm) {
                $scan = $cleanup->scan($tenantId);
                $payload = ['ok' => true, 'dry_run' => true, 'cleaned' => false, 'cleaned_count' => 0] + $scan;
                $this->writeOutput($payload, $scan);

                return self::SUCCESS;
            }

            $approvalRaw = $this->option('approval');
            $approvalRaw = is_string($approvalRaw) ? trim($approvalRaw) : '';
            if ($approvalRaw === '' || ! ctype_digit($approvalRaw) || (int) $approvalRaw <= 0) {
                return $this->failCommand(
                    PackInstallException::PACK_CLEANUP_APPROVAL_REQUIRED,
                    'Pass --approval=<completed retention_cleanup data request id> with --confirm.',
                );
            }
            $reviewer = $this->option('reviewer');
            $reviewer = is_string($reviewer) ? trim($reviewer) : '';
            if ($reviewer === '') {
                return $this->failCommand(
                    PackInstallException::PACK_CLEANUP_APPROVAL_REQUIRED,
                    'Pass --reviewer=<user id|username> with --confirm.',
                );
            }

            $scan = $cleanup->scan($tenantId);
            $due = [];
            foreach ($scan['archives'] as $entry) {
                if (is_array($entry) && ($entry['status'] ?? null) === 'due'
                    && ($entry['orphan'] ?? true) === false
                    && is_string($entry['archive_id'] ?? null) && is_int($entry['tenant_id'] ?? null)) {
                    $due[] = $entry;
                }
            }

            if ($due === []) {
                return $this->failCommand(PackInstallException::PACK_ARCHIVE_NOT_DUE, 'No archive is due for cleanup.');
            }

            $cleaned = [];
            foreach ($due as $entry) {
                $cleaned[] = $cleanup->cleanupArchive(
                    $entry['archive_id'],
                    (int) $approvalRaw,
                    $reviewer,
                    null,
                    true,
                );
            }
        } catch (PackInstallException $exception) {
            return $this->failPackException($exception, $paths);
        } catch (Throwable $error) {
            return $this->failThrowable($error, $paths, PackInstallException::PACK_CLEANUP_FAILED);
        }

        $payload = [
            'ok' => true,
            'dry_run' => false,
            'cleaned' => true,
            'scanned_at' => $scan['scanned_at'],
            'tenant_id' => $tenantId,
            'due_count' => count($due),
            'cleaned_count' => count($cleaned),
            'cleaned_archives' => $cleaned,
        ];

        if ($this->option('json')) {
            $this->output->writeln($this->encode($payload), OutputInterface::OUTPUT_RAW);
        } else {
            foreach ($cleaned as $item) {
                $snapshot = is_array($item['snapshot'] ?? null) ? $item['snapshot'] : [];
                $this->line(OutputFormatter::escape(sprintf(
                    'Archive cleaned: %s (tenant #%d) tables_removed=%d snapshot_sha256=%s',
                    (string) ($item['archive_id'] ?? ''),
                    (int) ($item['tenant_id'] ?? 0),
                    (int) ($item['tables_removed'] ?? 0),
                    (string) ($snapshot['checksum'] ?? ''),
                )));
            }
        }

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $scan
     */
    private function writeOutput(array $payload, array $scan): void
    {
        if ($this->option('json')) {
            $this->output->writeln($this->encode($payload), OutputInterface::OUTPUT_RAW);

            return;
        }

        $archives = is_array($scan['archives'] ?? null) ? $scan['archives'] : [];
        $this->line(sprintf(
            'Archive retention scan: %d archive(s), %d due for cleanup (dry-run).',
            (int) ($scan['archive_count'] ?? 0),
            (int) ($scan['due_count'] ?? 0),
        ));
        foreach ($archives as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $this->line(OutputFormatter::escape(sprintf(
                '  %s tenant #%d status=%s retention_days=%s expires_at=%s',
                (string) ($entry['archive_id'] ?? ''),
                (int) ($entry['tenant_id'] ?? 0),
                (string) ($entry['status'] ?? ''),
                (string) ($entry['retention_days'] ?? '-'),
                (string) ($entry['expires_at'] ?? '-'),
            )));
        }
    }
}
