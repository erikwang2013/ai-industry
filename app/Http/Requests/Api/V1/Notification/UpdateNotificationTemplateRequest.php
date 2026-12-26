<?php

namespace App\Http\Requests\Api\V1\Notification;

use Illuminate\Foundation\Http\FormRequest;

class UpdateNotificationTemplateRequest extends FormRequest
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
            'channel' => ['sometimes', 'string', 'in:inapp,wecom,wechat,smtp,sms'],
            'title_template' => ['sometimes', 'string', 'max:255'],
            'body_template' => ['sometimes', 'string'],
            'variables_schema' => ['sometimes', 'array'],
            'enabled' => ['sometimes', 'boolean'],
            'pack_id' => ['sometimes', 'nullable', 'string', 'max:32'],
        ];
    }
}
