<?php

namespace App\Domain\Pack;

use Illuminate\Support\Carbon;
use Throwable;

/**
 * Mutable state of one pack upgrade execution, kept outside the main
 * transaction so failure handling can report completed steps and restore the
 * pre-upgrade snapshot after rollback.
 *
 * @phpstan-type MigrationLogEntry array{step: string, status: string, at: string, detail: string|null}
 */
final class PackUpgradeRun
{
    public ?int $recordId = null;

    public ?int $bindingId = null;

    public string $packId;

    public string $fromVersion;

    public string $toVersion;

    public string $schema = '';

    public bool $executionStarted = false;

    public string $currentStep = 'prepare';

    /** @var array<string, mixed>|null */
    public ?array $previewReport = null;

    /** @var list<MigrationLogEntry> */
    public array $migrationLog = [];

    public ?string $snapshotPath = null;

    public ?string $snapshotChecksum = null;

    public int $snapshotSize = 0;

    public Carbon $startedAt;

    public int $requestedBy;

    public ?int $executedBy;

    public function __construct(string $packId, string $fromVersion, string $toVersion, int $requestedBy)
    {
        $this->packId = $packId;
        $this->fromVersion = $fromVersion;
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

        if ($error instanceof MigrationException) {
            foreach ($error->migrationLog as $entry) {
                $this->log(
                    'migration:'.$entry['version'].'#'.$entry['index'].':'.$entry['type'],
                    $entry['status'],
                    mb_substr($entry['message'], 0, 1000),
                );
            }
        }
    }
}
