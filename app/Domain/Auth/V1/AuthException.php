<?php

namespace App\Domain\Auth\V1;

use RuntimeException;

/**
 * Authentication or account error carrying the API error code and HTTP status.
 */
class AuthException extends RuntimeException
{
    /**
     * @param  array<string, list<string>>  $errors
     */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $httpStatus = 401,
        public readonly array $errors = [],
    ) {
        parent::__construct($message);
    }
}
