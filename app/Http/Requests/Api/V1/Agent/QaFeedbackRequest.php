<?php

namespace App\Http\Requests\Api\V1\Agent;

use Illuminate\Foundation\Http\FormRequest;

class QaFeedbackRequest extends FormRequest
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
            'agent_run_id' => ['required', 'integer', 'min:1'],
            'feedback_type' => ['required', 'string', 'in:accept,reject,correct'],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }
}
