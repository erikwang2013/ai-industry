<?php

namespace App\Domain\Calendar;

use RuntimeException;

/**
 * Raised when a B15 work calendar admin write fails validation or lookup.
 */
final class WorkCalendarException extends RuntimeException
{
    public const INVALID = 'WORK_CALENDAR_INVALID';

    public const NOT_FOUND = 'WORK_CALENDAR_NOT_FOUND';

    /**
     * @param  array<string, list<string>>  $errors
     */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $httpStatus = 422,
        public readonly array $errors = [],
    ) {
        parent::__construct($message);
    }
}
