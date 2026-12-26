<?php

namespace App\Console\Commands;

use App\Domain\Pack\PackCatalogService;
use Illuminate\Console\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class PackListCommand extends Command
{
    protected $signature = 'pack:list
        {--status=published : Registry status filter (draft, validated, published, deprecated)}
        {--json : Output the catalogue as JSON}';

    protected $description = 'List industry packs from core.pack_registry with manifest summaries';

    public function handle(PackCatalogService $catalog): int
    {
        $status = $this->option('status');
        $status = is_string($status) && $status !== '' ? $status : 'published';

        if (! in_array($status, ['draft', 'validated', 'published', 'deprecated'], true)) {
            return $this->outputError('PACK_STATUS_INVALID', "Unknown pack status [{$status}].");
        }

        try {
            $packs = $catalog->list($status);
        } catch (Throwable $exception) {
            return $this->outputError('PACK_CATALOG_FAILED', $exception->getMessage());
        }

        if ($this->option('json')) {
            $this->output->writeln($this->encode([
                'packs' => $packs,
                'count' => count($packs),
            ]), OutputInterface::OUTPUT_RAW);

            return self::SUCCESS;
        }

        if ($packs === []) {
            $this->line("No packs with status [{$status}].");

            return self::SUCCESS;
        }

        foreach ($packs as $pack) {
            $resources = is_array($pack['resources'] ?? null) ? $pack['resources'] : [];
            $line = sprintf(
                '%s v%s [%s] %s tables=%d roles=%d forms=%d automations=%d agents=%d dashboards=%d',
                $this->text($pack['pack_id'] ?? null),
                $this->text($pack['version'] ?? null),
                $this->text($pack['status'] ?? null),
                $this->text($pack['name'] ?? null),
                $this->number($resources['tables'] ?? null),
                $this->number($resources['roles'] ?? null),
                $this->number($resources['forms'] ?? null),
                $this->number($resources['automations'] ?? null),
                $this->number($resources['agents'] ?? null),
                $this->number($resources['dashboards'] ?? null),
            );
            $this->line(OutputFormatter::escape($line));
        }

        return self::SUCCESS;
    }

    private function outputError(string $errorCode, string $message): int
    {
        if ($this->option('json')) {
            $this->output->writeln($this->encode([
                'error_code' => $errorCode,
                'message' => $message,
            ]), OutputInterface::OUTPUT_RAW);
        } else {
            $this->error(OutputFormatter::escape("Pack list failed [{$errorCode}]: {$message}"));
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

    private function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    private function number(mixed $value): int
    {
        return is_int($value) ? $value : 0;
    }
}
