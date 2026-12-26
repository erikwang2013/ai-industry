<?php

namespace App\Http\Requests\Api\V1\Agent;

use Illuminate\Foundation\Http\FormRequest;

class ListAgentRunsRequest extends FormRequest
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
            'agent' => ['sometimes', 'nullable', 'string', 'max:32'],
            'agent_code' => ['sometimes', 'nullable', 'string', 'max:32'],
            'status' => ['sometimes', 'nullable', 'string', 'in:running,succeeded,failed,schema_failed,blocked'],
            'trigger' => ['sometimes', 'nullable', 'string', 'in:schedule,event,qa,manual'],
            'trigger_type' => ['sometimes', 'nullable', 'string', 'in:schedule,event,qa,manual'],
            'feedback_type' => ['sometimes', 'nullable', 'string', 'in:accept,reject,correct'],
            'from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'page' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
