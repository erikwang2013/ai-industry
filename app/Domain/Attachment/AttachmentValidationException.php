<?php

namespace App\Domain\Attachment;

/**
 * 422 VALIDATION_FAILED carrying field-level errors {field: [messages]}.
 */
final class AttachmentValidationException extends AttachmentException
{
    /**
     * @param  array<string, list<string>>  $errors
     */
    public function __construct(array $errors, ?string $message = null)
    {
        parent::__construct('VALIDATION_FAILED', 422, $message ?? __('Attachment validation failed'), $errors);
    }
}
