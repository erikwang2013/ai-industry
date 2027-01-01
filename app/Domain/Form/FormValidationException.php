<?php

namespace App\Domain\Form;

/**
 * 422 VALIDATION_FAILED carrying field-level errors {field: [messages]}.
 */
final class FormValidationException extends FormException
{
    /**
     * @param  array<string, list<string>>  $errors
     */
    public function __construct(array $errors, ?string $message = null)
    {
        parent::__construct('VALIDATION_FAILED', 422, $message ?? __('Form validation failed'), $errors);
    }
}
