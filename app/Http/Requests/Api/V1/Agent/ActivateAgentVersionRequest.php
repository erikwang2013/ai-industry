<?php

namespace App\Http\Requests\Api\V1\Agent;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class ActivateAgentVersionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'prompt_version' => ['sometimes', 'nullable', 'string', 'max:32', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]{0,31}$/'],
            'schema_version' => ['sometimes', 'nullable', 'string', 'max:32', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]{0,31}$/'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $prompt = $this->input('prompt_version');
            $schema = $this->input('schema_version');

            if ((! is_string($prompt) || trim($prompt) === '') && (! is_string($schema) || trim($schema) === '')) {
                $validator->errors()->add('prompt_version', 'At least one of prompt_version or schema_version is required.');
            }
        });
    }
}
