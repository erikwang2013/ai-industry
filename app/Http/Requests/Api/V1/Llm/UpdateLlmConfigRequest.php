<?php

namespace App\Http\Requests\Api\V1\Llm;

use Illuminate\Foundation\Http\FormRequest;

class UpdateLlmConfigRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Provider entries are validated in depth by LlmConfigService so errors
     * carry stable LLM_CONFIG_INVALID / LLM_API_KEY_REQUIRED codes.
     *
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'default_provider' => ['sometimes', 'nullable', 'string', 'max:32'],
            'providers' => ['sometimes', 'nullable', 'array'],
        ];
    }
}
