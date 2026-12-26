<?php

namespace App\Console\Commands;

use App\Domain\Automation\AutomationException;
use App\Domain\Automation\AutomationScanner;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class AutomationScanCommand extends Command
{
    protected $signature = 'automation:scan
        {--tenant= : Tenant id or tenant_code}
        {--rule= : Rule code to run}
        {--json : Output the scan result as JSON}';

    protected $description = 'Run scheduled automation rules (tenant-scoped scan)';

    public function handle(AutomationScanner $scanner): int
    {
        $tenant = $this->option('tenant');
        $tenantId = null;
        $tenantCode = null;

        if (is_string($tenant) && trim($tenant) !== '') {
            $tenant = trim($tenant);

            if (ctype_digit($tenant)) {
                $tenantId = (int) $tenant;
            } else {
                $tenantCode = $tenant;
            }
        }

        $rule = $this->option('rule');
        $ruleCode = is_string($rule) && trim($rule) !== '' ? trim($rule) : null;

        try {
            $summary = $scanner->scan(
                tenantId: $tenantId,
                tenantCode: $tenantCode,
                ruleCode: $ruleCode,
            );
        } catch (AutomationException $exception) {
            return $this->outputError($exception->errorCode, $exception->getMessage());
        } catch (Throwable $exception) {
            return $this->outputError('AUTOMATION_SCAN_ERROR', $exception->getMessage());
        }

        if ($this->option('json')) {
            $this->output->writeln($this->encode($summary), OutputInterface::OUTPUT_RAW);
        } else {
            $this->outputHuman($summary);
        }

        return ((int) ($summary['failed'] ?? 0)) > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    private function outputHuman(array $summary): void
    {
        $tenants = is_array($summary['tenants'] ?? null) ? $summary['tenants'] : [];

        foreach ($tenants as $tenant) {
            if (! is_array($tenant)) {
                continue;
            }

            $this->line("tenant={$tenant['tenant_code']} id={$tenant['tenant_id']}");
            $rules = is_array($tenant['rules'] ?? null) ? $tenant['rules'] : [];

            foreach ($rules as $rule) {
                if (! is_array($rule)) {
                    continue;
                }

                $reason = is_string($rule['reason'] ?? null) ? " reason={$rule['reason']}" : '';
                $this->line(sprintf(
                    '  rule=%s status=%s scanned=%d executed=%d skipped=%d failed=%d%s',
                    (string) ($rule['rule_code'] ?? ''),
                    (string) ($rule['status'] ?? ''),
                    (int) ($rule['scanned'] ?? 0),
                    (int) ($rule['executed'] ?? 0),
                    (int) ($rule['skipped'] ?? 0),
                    (int) ($rule['failed'] ?? 0),
                    $reason,
                ));
            }
        }

        $this->line(sprintf(
            'TOTAL tenants=%d rules=%d scanned=%d executed=%d skipped=%d failed=%d',
            count($tenants),
            (int) ($summary['rules'] ?? 0),
            (int) ($summary['scanned'] ?? 0),
            (int) ($summary['executed'] ?? 0),
            (int) ($summary['skipped'] ?? 0),
            (int) ($summary['failed'] ?? 0),
        ));
    }

    private function outputError(string $errorCode, string $message): int
    {
        if ($this->option('json')) {
            $this->output->writeln($this->encode([
                'error_code' => $errorCode,
                'message' => $message,
            ]), OutputInterface::OUTPUT_RAW);
        } else {
            $this->error("[{$errorCode}] {$message}");
        }

        return self::FAILURE;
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
