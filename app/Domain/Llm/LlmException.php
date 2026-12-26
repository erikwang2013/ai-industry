<?php

namespace App\Domain\Llm;

use RuntimeException;

/**
 * LLM domain error carrying the API error code, HTTP status and field errors.
 */
class LlmException extends RuntimeException
{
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
