<?php

namespace App\Console\Commands\Concerns;

use App\Domain\Pack\PackInstallException;
use App\Domain\Pack\PathRedactor;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

trait PackCommandOutput
{
    /**
     * @param  array<string, mixed>  $payload
     */
    protected function encode(array $payload): string
    {
        return (string) json_encode(
            $payload,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRETTY_PRINT,
        );
    }

    protected function failCommand(string $errorCode, string $message): int
    {
        if ($this->option('json')) {
            $this->output->writeln($this->encode([
                'ok' => false,
                'error_code' => $errorCode,
                'message' => $message,
            ]), OutputInterface::OUTPUT_RAW);
        } else {
            $this->error(OutputFormatter::escape("[{$errorCode}] {$message}"));
        }

        return self::FAILURE;
    }

    protected function failPackException(PackInstallException $exception, PathRedactor $paths): int
    {
        return $this->failCommand($exception->errorCode, (string) $paths->redact($exception->getMessage()));
    }

    protected function failThrowable(Throwable $error, PathRedactor $paths, string $errorCode): int
    {
        $message = $error->getMessage() !== '' ? $error->getMessage() : $error::class;

        return $this->failCommand($errorCode, (string) $paths->redact($message));
    }

    protected function tenantNotFound(): int
    {
        return $this->failCommand('TENANT_NOT_FOUND', 'Tenant not found; pass --tenant=<id|code>.');
    }
}
