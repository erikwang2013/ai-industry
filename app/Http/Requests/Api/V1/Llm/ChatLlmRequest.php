<?php

namespace App\Http\Requests\Api\V1\Llm;

use Illuminate\Foundation\Http\FormRequest;

class ChatLlmRequest extends FormRequest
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
            'messages' => ['required', 'array', 'min:1'],
            'messages.*' => ['array'],
            'messages.*.role' => ['required', 'string', 'in:system,user,assistant'],
            'messages.*.content' => ['required', 'string'],
            'provider' => ['nullable', 'string', 'max:32', 'regex:/^[a-z][a-z0-9_]{0,31}$/'],
            'model' => ['nullable', 'string', 'max:128'],
            'temperature' => ['nullable', 'numeric', 'between:0,2'],
            'max_tokens' => ['nullable', 'integer', 'between:1,32768'],
        ];
    }
}
