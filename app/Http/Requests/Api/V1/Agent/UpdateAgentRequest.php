<?php

namespace App\Http\Requests\Api\V1\Agent;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class UpdateAgentRequest extends FormRequest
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
            'enabled' => ['sometimes', 'boolean'],
            'limits' => ['sometimes', 'nullable', 'array'],
            'params' => ['sometimes', 'nullable', 'array'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            foreach (['enabled', 'limits', 'params'] as $field) {
                if ($this->exists($field)) {
                    return;
                }
            }

            $validator->errors()->add('enabled', 'At least one of enabled, limits or params is required.');
        });
    }
}
