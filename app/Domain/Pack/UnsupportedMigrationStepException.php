<?php

namespace App\Domain\Pack;

use Throwable;

/**
 * Raised for declarative steps that the runner cannot execute safely (data_map).
 */
final class UnsupportedMigrationStepException extends MigrationException
{
    /**
     * @param  list<array{version: string, index: int, type: string, status: string, message: string, duration_ms: int}>  $migrationLog
     */
    public function __construct(
        public readonly string $unsupportedType,
        string $message,
        array $migrationLog = [],
        ?string $version = null,
        ?int $stepIndex = null,
        ?string $stepType = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $migrationLog, $version, $stepIndex, $stepType, $previous);
    }
}
