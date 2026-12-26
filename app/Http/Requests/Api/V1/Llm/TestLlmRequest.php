<?php

namespace App\Http\Requests\Api\V1\Llm;

use Illuminate\Foundation\Http\FormRequest;

class TestLlmRequest extends FormRequest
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
            'provider' => ['nullable', 'string', 'max:32', 'regex:/^[a-z][a-z0-9_]{0,31}$/'],
        ];
    }
}
