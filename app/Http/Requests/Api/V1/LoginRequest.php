<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class LoginRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, string>
     */
    public function rules(): array
    {
        return [
            'tenant_code' => 'nullable|string|max:32',
            'username' => 'required|string|max:64',
            'password' => 'required|string',
            'mfa_code' => 'nullable|string|max:32',
        ];
    }
}
