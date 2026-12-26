<?php

namespace App\Http\Controllers\Api\V1\Notification\Concerns;

use App\Models\SysUser;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

trait ResolvesApiActor
{
    private function authenticatedUser(): SysUser
    {
        $user = Auth::guard('sanctum')->user();

        if (! $user instanceof SysUser) {
            throw new AuthenticationException;
        }

        return $user;
    }

    private function tenantId(Request $request, SysUser $user): int
    {
        $attribute = $request->attributes->get('tenant_id');

        if (is_int($attribute) && $attribute > 0) {
            return $attribute;
        }

        if (is_string($attribute) && ctype_digit($attribute) && (int) $attribute > 0) {
            return (int) $attribute;
        }

        return (int) $user->tenant_id;
    }
}
