<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ResolvesTenant;
use App\Domain\Audit\AuditExportService;
use App\Domain\Audit\OperationLogger;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;

class AuditArchiveCommand extends Command
{
    use ResolvesTenant;

    protected $signature = 'audit:archive
        {--tenant= : Tenant id or tenant_code (required)}
        {--from= : Start date/time (ISO-8601 or Y-m-d)}
        {--to= : End date/time (ISO-8601 or Y-m-d)}
        {--action= : Filter by action}
        {--object-type= : Filter by object type}
        {--result= : success|denied|error}
        {--limit=50000 : Max rows (1..50000)}
        {--output-dir= : Archive output directory (default: ops.audit_archive_dir)}
        {--upload-command= : Optional shell command; archive path appended as last argument}
        {--json : Output JSON metadata}';

    protected $description = 'Create an immutable-ready audit NDJSON archive with SHA-256 manifest and optional WORM upload hook';

    public function handle(AuditExportService $exporter, OperationLogger $logger): int
    {
        $tenant = $this->resolveTenantOption();

        if ($tenant === null) {
            return $this->failOutput('TENANT_NOT_FOUND', 'Tenant not found; pass --tenant=<id|tenant_code>.');
        }

        $result = strtolower(trim((string) $this->option('result')));

        if ($result !== '' && ! in_array($result, ['success', 'denied', 'error'], true)) {
            return $this->failOutput('INVALID_RESULT', '--result must be success, denied or error.');
        }

        $outputDir = trim((string) ($this->option('output-dir') ?? ''));

        if ($outputDir === '') {
            $outputDir = (string) config('ops.audit_archive_dir', storage_path('app/audit-archives'));
        }

        if (! is_dir($outputDir) && ! @mkdir($outputDir, 0700, true) && ! is_dir($outputDir)) {
            return $this->failOutput('ARCHIVE_DIR_FAILED', 'Unable to create archive directory: '.$outputDir);
        }

        $generatedAt = now()->utc();
        $basename = sprintf('audit-tenant-%d-%s', (int) $tenant->id, $generatedAt->format('Ymd\THis\Z'));
        $ndjsonPath = rtrim($outputDir, '/').'/'.$basename.'.ndjson';
        $manifestPath = rtrim($outputDir, '/').'/'.$basename.'.manifest.json';
        $handle = @fopen($ndjsonPath, 'wb');

        if ($handle === false) {
            return $this->failOutput('ARCHIVE_WRITE_FAILED', 'Unable to write archive file: '.$ndjsonPath);
        }

        $filters = [
            'tenant_id' => (int) $tenant->id,
            'from' => $this->nullableOption('from'),
            'to' => $this->nullableOption('to'),
            'action' => $this->nullableOption('action'),
            'object_type' => $this->nullableOption('object-type'),
            'object_id' => null,
            'result' => $result !== '' ? $result : null,
            'limit' => max(1, min(50000, (int) $this->option('limit'))),
        ];

        $rows = 0;

        try {
            foreach ($exporter->export($filters) as $row) {
                fwrite($handle, json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
                $rows++;
            }
        } finally {
            fclose($handle);
        }

        $sha256 = hash_file('sha256', $ndjsonPath);
        $manifest = [
            'version' => 1,
            'tenant_id' => (int) $tenant->id,
            'tenant_code' => $tenant->tenant_code,
            'generated_at' => $generatedAt->toIso8601String(),
            'rows' => $rows,
            'sha256' => is_string($sha256) ? $sha256 : '',
            'ndjson' => basename($ndjsonPath),
            'filters' => array_merge($filters, ['tenant_id' => (int) $tenant->id]),
        ];

        if (file_put_contents($manifestPath, json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)."\n") === false) {
            return $this->failOutput('ARCHIVE_WRITE_FAILED', 'Unable to write manifest: '.$manifestPath);
        }

        $uploadCommand = $this->nullableOption('upload-command');
        $uploaded = false;

        if ($uploadCommand !== null) {
            $output = [];
            $exitCode = 0;
            exec($uploadCommand.' '.escapeshellarg($ndjsonPath).' 2>&1', $output, $exitCode);

            if ($exitCode !== 0) {
                $logger->log(
                    action: 'audit.archive',
                    objectType: 'operation_log',
                    after: ['tenant_id' => $tenant->id, 'rows' => $rows, 'uploaded' => false],
                    result: 'error',
                    reason: 'upload_command_failed',
                    overrides: ['tenant_id' => (int) $tenant->id, 'actor_type' => 'system', 'actor_id' => null, 'terminal' => 'service'],
                );

                return $this->failOutput('UPLOAD_FAILED', 'Upload command failed: '.implode(' ', array_slice($output, -3)));
            }

            $uploaded = true;
        }

        $logger->log(
            action: 'audit.archive',
            objectType: 'operation_log',
            after: [
                'tenant_id' => $tenant->id,
                'manifest' => basename($manifestPath),
                'ndjson' => basename($ndjsonPath),
                'rows' => $rows,
                'sha256' => $manifest['sha256'],
                'uploaded' => $uploaded,
            ],
            overrides: ['tenant_id' => (int) $tenant->id, 'actor_type' => 'system', 'actor_id' => null, 'terminal' => 'service'],
        );

        $resultPayload = [
            'tenant_id' => (int) $tenant->id,
            'rows' => $rows,
            'ndjson' => $ndjsonPath,
            'manifest' => $manifestPath,
            'sha256' => $manifest['sha256'],
            'uploaded' => $uploaded,
        ];

        if ($this->option('json')) {
            $this->output->writeln((string) json_encode($resultPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), OutputInterface::OUTPUT_RAW);
        } else {
            $this->line("Archived {$rows} audit rows to {$ndjsonPath} (sha256 {$manifest['sha256']})");
        }

        return self::SUCCESS;
    }

    private function nullableOption(string $name): ?string
    {
        $value = $this->option($name);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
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
