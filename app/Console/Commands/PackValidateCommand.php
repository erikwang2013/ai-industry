<?php

namespace App\Console\Commands;

use App\Domain\Pack\PackManifestValidator;
use App\Domain\Pack\ValidationResult;
use Illuminate\Console\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class PackValidateCommand extends Command
{
    protected $signature = 'pack:validate
        {path : Pack id under packs/ or path to a pack directory / manifest.yaml}
        {--json : Output the validation result as JSON}';

    protected $description = 'Validate an industry pack manifest and its referenced files';

    public function handle(PackManifestValidator $validator): int
    {
        try {
            $result = $validator->validate((string) $this->argument('path'));
        } catch (Throwable) {
            return $this->outputUnexpected();
        }

        if ($this->option('json')) {
            $this->output->writeln($this->encode($result->toArray()), OutputInterface::OUTPUT_RAW);
        } else {
            $this->outputHuman($result);
        }

        return $result->isValid() ? self::SUCCESS : self::FAILURE;
    }

    private function outputHuman(ValidationResult $result): void
    {
        $manifest = $result->manifest;

        if ($result->isValid()) {
            $this->info('Pack validation passed.');
        } else {
            $this->error('Pack validation failed.');
        }

        if ($manifest !== null) {
            $this->line(OutputFormatter::escape("Pack: {$manifest->packId} {$manifest->name} v{$manifest->version}"));
            $this->line("Checksum: {$manifest->manifestChecksum}");
            $counts = [];
            foreach ($manifest->counts as $key => $count) {
                $counts[] = "{$key}={$count}";
            }
            $this->line('Counts: '.implode(', ', $counts));
        }

        foreach ($result->errors as $issue) {
            $this->line(OutputFormatter::escape("[{$issue->code}] {$issue->path}: {$issue->message}"));
        }

        foreach ($result->warnings as $issue) {
            $this->line(OutputFormatter::escape("warning [{$issue->code}] {$issue->path}: {$issue->message}"));
        }

        $this->line(sprintf(
            '%d error(s), %d warning(s).',
            count($result->errors),
            count($result->warnings),
        ));
    }

    private function outputUnexpected(): int
    {
        if ($this->option('json')) {
            $this->output->writeln($this->encode([
                'valid' => false,
                'error_code' => 'PK-INTERNAL',
                'message' => 'Unexpected internal error while validating pack.',
            ]), OutputInterface::OUTPUT_RAW);
        } else {
            $this->error('Unexpected internal error while validating pack.');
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
