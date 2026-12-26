<?php

namespace App\Http\Requests\Api\V1\Agent;

use Illuminate\Foundation\Http\FormRequest;

class RunAgentRequest extends FormRequest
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
            'context' => ['sometimes', 'nullable', 'array'],
            'idempotency_key' => ['sometimes', 'nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,99}$/'],
        ];
    }
}
