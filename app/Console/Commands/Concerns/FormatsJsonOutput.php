<?php

namespace App\Console\Commands\Concerns;

use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;

trait FormatsJsonOutput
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

    protected function failOutput(string $errorCode, string $message): int
    {
        $this->error(OutputFormatter::escape("[{$errorCode}] {$message}"));

        return self::FAILURE;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function writeJson(array $payload): int
    {
        $this->output->writeln($this->encode($payload), OutputInterface::OUTPUT_RAW);

        return self::SUCCESS;
    }
}
