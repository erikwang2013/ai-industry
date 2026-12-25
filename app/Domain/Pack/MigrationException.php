<?php

namespace App\Domain\Pack;

use RuntimeException;
use Throwable;

/**
 * Failure while executing a pack migration; carries the per-step migration_log.
 */
class MigrationException extends RuntimeException
{
    /**
     * @param  list<array{version: string, index: int, type: string, status: string, message: string, duration_ms: int}>  $migrationLog
     */
    public function __construct(
        string $message,
        public readonly array $migrationLog = [],
        public readonly ?string $version = null,
        public readonly ?int $stepIndex = null,
        public readonly ?string $stepType = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
