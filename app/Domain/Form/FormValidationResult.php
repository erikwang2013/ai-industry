<?php

namespace App\Domain\Form;

/**
 * Outcome of FormService::validate(): cleaned visible data, field errors and
 * fields hidden by conditional visibility (removed from data).
 */
final class FormValidationResult
{
    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, list<string>>  $errors
     * @param  list<string>  $hiddenFields
     */
    public function __construct(
        private readonly array $data,
        private readonly array $errors,
        private readonly array $hiddenFields = [],
    ) {}

    public function passes(): bool
    {
        return $this->errors === [];
    }

    public function fails(): bool
    {
        return ! $this->passes();
    }

    /**
     * @return array<string, mixed>
     */
    public function data(): array
    {
        return $this->data;
    }

    /**
     * @return array<string, list<string>>
     */
    public function errors(): array
    {
        return $this->errors;
    }

    /**
     * @return list<string>
     */
    public function hiddenFields(): array
    {
        return $this->hiddenFields;
    }

    /**
     * @return array{valid: bool, data: array<string, mixed>, errors: array<string, list<string>>, hidden_fields: list<string>}
     */
    public function toArray(): array
    {
        return [
            'valid' => $this->passes(),
            'data' => $this->data,
            'errors' => $this->errors,
            'hidden_fields' => $this->hiddenFields,
        ];
    }

    public function throwIfFails(): self
    {
        if ($this->fails()) {
            throw new FormValidationException($this->errors);
        }

        return $this;
    }
}
