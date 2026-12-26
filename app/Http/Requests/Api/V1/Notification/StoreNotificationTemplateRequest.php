<?php

namespace App\Http\Requests\Api\V1\Notification;

use Illuminate\Foundation\Http\FormRequest;

class StoreNotificationTemplateRequest extends FormRequest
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
            'template_code' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9][A-Za-z0-9_.-]{0,63}$/'],
            'channel' => ['required', 'string', 'in:inapp,wecom,wechat,smtp,sms'],
            'title_template' => ['required', 'string', 'max:255'],
            'body_template' => ['required', 'string'],
            'variables_schema' => ['sometimes', 'array'],
            'enabled' => ['sometimes', 'boolean'],
            'pack_id' => ['sometimes', 'nullable', 'string', 'max:32'],
        ];
    }
}
