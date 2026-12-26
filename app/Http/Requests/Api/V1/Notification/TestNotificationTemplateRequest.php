<?php

namespace App\Http\Requests\Api\V1\Notification;

use Illuminate\Foundation\Http\FormRequest;

class TestNotificationTemplateRequest extends FormRequest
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
            'channel' => ['sometimes', 'nullable', 'string', 'in:inapp,wecom,wechat,smtp,sms'],
            'vars' => ['sometimes', 'array'],
        ];
    }
}
