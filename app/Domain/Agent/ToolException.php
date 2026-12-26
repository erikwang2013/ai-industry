<?php

namespace App\Domain\Agent;

use RuntimeException;

/**
 * Structured, safe tool failure. Messages/errors are returned to the caller
 * (LLM) and must never contain secrets, raw SQL or sensitive field values.
 */
final class ToolException extends RuntimeException
{
    /**
     * @param  array<string, list<string>>  $errors
     */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly array $errors = [],
        public readonly ?string $reason = null,
    ) {
        parent::__construct($message);
    }

    /**
     * @param  array<string, list<string>>  $errors
     */
    public static function invalidArguments(array $errors, string $message = 'Invalid tool arguments.'): self
    {
        return new self('INVALID_ARGUMENTS', $message, $errors);
    }

    public static function notAllowed(string $message, string $reason = 'tool_not_allowed'): self
    {
        return new self('TOOL_NOT_ALLOWED', $message, [], $reason);
    }

    public static function notFound(string $message = 'Record was not found.'): self
    {
        return new self('NOT_FOUND', $message, [], 'not_found');
    }

    public static function fieldNotAllowed(string $field): self
    {
        return new self('FIELD_NOT_ALLOWED', "Field [{$field}] cannot be written by the agent.", [], 'field_not_allowed');
    }

    public static function error(string $code, string $message): self
    {
        return new self($code, $message, [], strtolower($code));
    }
}
