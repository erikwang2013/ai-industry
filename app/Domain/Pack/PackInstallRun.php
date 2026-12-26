<?php

namespace App\Domain\Pack;

use Illuminate\Support\Carbon;
use Throwable;

/**
 * Mutable state of one PackInstaller::install() execution.
 *
 * Kept outside the install transaction closure so failure compensation can
 * report which steps completed, whether this run created the schema and which
 * B5/B6 rows belong to the run after the main transaction has rolled back.
 *
 * @phpstan-type MigrationLogEntry array{step: string, status: string, at: string, detail: string|null}
 */
final class PackInstallRun
{
    public ?int $recordId = null;

    public ?int $bindingId = null;

    public string $schema = '';

    public bool $schemaCreated = false;

    public bool $executionStarted = false;

    public string $currentStep = 'prepare';

    public string $toPackId;

    public string $toVersion;

    public ?string $manifestChecksum = null;

    /**
     * @var array<string, mixed>|null
     */
    public ?array $previewReport = null;

    /**
     * @var list<MigrationLogEntry>
     */
    public array $migrationLog = [];

    public Carbon $startedAt;

    public int $requestedBy;

    public ?int $executedBy;

    public function __construct(string $toPackId, string $toVersion, int $requestedBy)
    {
        $this->toPackId = $toPackId;
        $this->toVersion = $toVersion;
        $this->requestedBy = $requestedBy;
        $this->executedBy = $requestedBy > 0 ? $requestedBy : null;
        $this->startedAt = Carbon::now();
    }

    public function mark(string $step): void
    {
        $this->currentStep = $step;
    }

    public function log(string $step, string $status, ?string $detail = null): void
    {
        $this->migrationLog[] = [
            'step' => $step,
            'status' => $status,
            'at' => Carbon::now()->toIso8601String(),
            'detail' => $detail,
        ];
    }

    public function fail(Throwable $error): void
    {
        $message = $error->getMessage() !== '' ? $error->getMessage() : $error::class;
        $this->log($this->currentStep, 'failed', mb_substr($message, 0, 1000));
    }
}
