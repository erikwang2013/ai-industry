<?php

namespace App\Http\Requests\Api\V1\Notification;

use Illuminate\Foundation\Http\FormRequest;

class UpdateNotificationPreferencesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Detailed channel/time/rule_node validation happens in PreferenceService so
     * errors share the unified VALIDATION_FAILED envelope and 422 semantics.
     *
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'rule_node' => ['required_without:preferences', 'nullable', 'string', 'max:64'],
            'subscribed' => ['sometimes', 'boolean'],
            'quiet_hours' => ['sometimes', 'nullable', 'array'],
            'preferred_channel' => ['sometimes', 'nullable', 'string'],
            'fallback_channel' => ['sometimes', 'nullable', 'string'],
            'preferences' => ['sometimes', 'array', 'min:1'],
            'preferences.*' => ['array'],
        ];
    }
}
