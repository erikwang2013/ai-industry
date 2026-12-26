<?php

namespace App\Domain\Agent;

use RuntimeException;

/**
 * Agent domain error carrying the API error code, HTTP status and field errors.
 */
class AgentException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $errors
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
