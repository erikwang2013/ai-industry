<?php

namespace App\Domain\Record;

/**
 * 422 VALIDATION_FAILED carrying field-level errors {field: [messages]}.
 */
final class RecordValidationException extends RecordException
{
    /**
     * @param  array<string, list<string>>  $errors
     */
    public function __construct(array $errors, string $message = '记录校验失败')
    {
        parent::__construct('VALIDATION_FAILED', 422, $message, $errors);
    }
}
