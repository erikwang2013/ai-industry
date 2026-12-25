<?php

namespace App\Console\Commands;

use App\Domain\Pack\PackManifestValidator;
use App\Domain\Pack\PackPublisher;
use App\Domain\Pack\PackPublishException;
use App\Domain\Pack\PackPublishResult;
use App\Domain\Pack\ValidationResult;
use Illuminate\Console\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class PackPublishCommand extends Command
{
    protected $signature = 'pack:publish
        {path : Pack id under packs/ or path to a pack directory / manifest.yaml}
        {--pack-version= : Expected pack version; must match the manifest version}
        {--json : Output the publish result as JSON}';

    protected $description = 'Validate an industry pack and publish it into core.pack_registry';

    public function handle(PackManifestValidator $validator, PackPublisher $publisher): int
    {
        try {
            $result = $validator->validate((string) $this->argument('path'));
        } catch (Throwable) {
            return $this->outputException('PK-INTERNAL', 'Unexpected internal error while validating pack.');
        }

        if (! $result->isValid() || $result->manifest === null) {
            return $this->outputValidationFailure($result);
        }

        $expectedVersion = $this->option('pack-version');
        $expectedVersion = is_string($expectedVersion) ? $expectedVersion : null;

        try {
            $published = $publisher->publishManifest($result->manifest, $expectedVersion);
        } catch (PackPublishException $exception) {
            return $this->outputException($exception->errorCode, $exception->getMessage());
        } catch (Throwable) {
            return $this->outputException('PACK_PUBLISH_FAILED', 'Unexpected internal error while publishing pack.');
        }

        if ($this->option('json')) {
            $this->output->writeln($this->encode($this->successPayload($published)), OutputInterface::OUTPUT_RAW);
        } else {
            $this->outputHumanSuccess($published);
        }

        return self::SUCCESS;
    }

    private function outputValidationFailure(ValidationResult $result): int
    {
        if ($this->option('json')) {
            $this->output->writeln($this->encode(['published' => false] + $result->toArray()), OutputInterface::OUTPUT_RAW);
        } else {
            $this->error('Pack validation failed; nothing was published.');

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

        return self::FAILURE;
    }

    private function outputException(string $errorCode, string $message): int
    {
        if ($this->option('json')) {
            $this->output->writeln($this->encode([
                'published' => false,
                'error_code' => $errorCode,
                'message' => $message,
            ]), OutputInterface::OUTPUT_RAW);
        } else {
            $this->error(OutputFormatter::escape("Publish failed [{$errorCode}]: {$message}"));
        }

        return self::FAILURE;
    }

    private function outputHumanSuccess(PackPublishResult $published): void
    {
        $row = $published->registry;
        $verb = $published->outcome === PackPublishResult::OUTCOME_IDEMPOTENT
            ? 'already published (checksum matches)'
            : 'published';

        $this->info(OutputFormatter::escape("Pack {$row->pack_id} v{$row->version} {$verb}."));
        $this->line("Registry id: {$row->id}");
        $this->line("Status: {$row->status}");
        $this->line("Checksum: {$row->manifest_checksum}");
    }

    /**
     * @return array<string, mixed>
     */
    private function successPayload(PackPublishResult $published): array
    {
        $row = $published->registry;

        return [
            'published' => true,
            'valid' => true,
            'outcome' => $published->outcome,
            'pack_id' => $row->pack_id,
            'version' => $row->version,
            'name' => $row->name,
            'manifest_checksum' => $row->manifest_checksum,
            'status' => $row->status,
            'signature' => $row->signature,
            'counts' => $row->counts,
            'published_at' => $row->published_at?->toIso8601String(),
            'registry_id' => $row->id,
        ];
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
