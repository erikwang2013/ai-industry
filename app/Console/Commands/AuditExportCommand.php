<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ResolvesTenant;
use App\Domain\Audit\AuditExportService;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;

class AuditExportCommand extends Command
{
    use ResolvesTenant;

    protected $signature = 'audit:export
        {--tenant= : Tenant id or tenant_code (required)}
        {--from= : Start date/time (ISO-8601 or Y-m-d)}
        {--to= : End date/time (ISO-8601 or Y-m-d)}
        {--action= : Filter by action}
        {--object-type= : Filter by object type}
        {--object-id= : Filter by object id}
        {--result= : success|denied|error}
        {--limit=10000 : Max rows (1..50000)}
        {--output= : Write NDJSON to this file instead of stdout}
        {--json : Output JSON metadata instead of human text}';

    protected $description = 'Export B12 audit log rows for a tenant as NDJSON';

    public function handle(AuditExportService $exporter): int
    {
        $tenant = $this->resolveTenantOption();

        if ($tenant === null) {
            $this->error('Tenant not found; pass --tenant=<id|tenant_code>.');

            return self::FAILURE;
        }

        $result = strtolower(trim((string) $this->option('result')));

        if ($result !== '' && ! in_array($result, ['success', 'denied', 'error'], true)) {
            $this->error('--result must be success, denied or error.');

            return self::INVALID;
        }

        $filters = [
            'tenant_id' => (int) $tenant->id,
            'from' => $this->nullableOption('from'),
            'to' => $this->nullableOption('to'),
            'action' => $this->nullableOption('action'),
            'object_type' => $this->nullableOption('object-type'),
            'object_id' => $this->nullableOption('object-id'),
            'result' => $result !== '' ? $result : null,
            'limit' => max(1, min(50000, (int) $this->option('limit'))),
        ];

        $outputPath = $this->nullableOption('output');

        if ($outputPath !== null) {
            $handle = @fopen($outputPath, 'wb');

            if ($handle === false) {
                $this->error('Unable to open output file: '.$outputPath);

                return self::FAILURE;
            }
        } else {
            $handle = STDOUT;
        }

        $count = 0;

        try {
            foreach ($exporter->export($filters) as $row) {
                fwrite($handle, json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
                $count++;
            }
        } finally {
            if ($outputPath !== null) {
                fclose($handle);
            }
        }

        if ($outputPath !== null) {
            if ($this->option('json')) {
                $this->output->writeln((string) json_encode([
                    'tenant_id' => $tenant->id,
                    'rows' => $count,
                    'output' => $outputPath,
                ], JSON_UNESCAPED_SLASHES), OutputInterface::OUTPUT_RAW);
            } else {
                $this->line("Exported {$count} audit rows to {$outputPath}");
            }
        }

        return self::SUCCESS;
    }

    private function nullableOption(string $name): ?string
    {
        $value = $this->option($name);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
