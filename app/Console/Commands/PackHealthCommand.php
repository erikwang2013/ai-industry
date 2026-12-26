<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ResolvesTenant;
use App\Domain\Pack\PackHealthChecker;
use App\Models\SysTenant;
use Illuminate\Console\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;

class PackHealthCommand extends Command
{
    use ResolvesTenant;

    protected $signature = 'pack:health
        {--tenant= : Tenant id or tenant_code}
        {--json : Output the health report as JSON}';

    protected $description = 'Run the pack install self-check for a tenant (read-only)';

    public function handle(PackHealthChecker $checker): int
    {
        $tenant = $this->resolveTenantOption();

        if (! $tenant instanceof SysTenant) {
            $message = 'Tenant not found; pass --tenant=<id|code>.';

            if ($this->option('json')) {
                $this->output->writeln($this->encode([
                    'ok' => false,
                    'error_code' => 'TENANT_NOT_FOUND',
                    'message' => $message,
                ]), OutputInterface::OUTPUT_RAW);
            } else {
                $this->error($message);
            }

            return self::FAILURE;
        }

        $report = $checker->check($tenant->id);

        if ($this->option('json')) {
            $this->output->writeln($this->encode($report), OutputInterface::OUTPUT_RAW);
        } else {
            $this->line(OutputFormatter::escape(sprintf(
                'Tenant %s (#%d) pack %s v%s health: %s',
                $tenant->tenant_code,
                $tenant->id,
                is_string($report['pack_id']) ? $report['pack_id'] : '-',
                is_string($report['pack_version']) ? $report['pack_version'] : '-',
                $report['ok'] ? 'OK' : 'FAILED',
            )));

            foreach ($report['checks'] as $check) {
                $detail = isset($check['detail']) ? ' - '.$check['detail'] : '';
                $this->line(OutputFormatter::escape(($check['ok'] ? '[ok] ' : '[fail] ').$check['name'].$detail));
            }

            foreach ($report['errors'] as $error) {
                $this->line(OutputFormatter::escape(' - '.$error));
            }
        }

        return $report['ok'] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function encode(array $payload): string
    {
        return (string) json_encode(
            $payload,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRETTY_PRINT,
        );
    }
}
