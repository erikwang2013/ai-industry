<?php

namespace App\Http\Controllers\Api\V1\Admin\Concerns;

use App\Domain\Pack\PackInstallException;
use App\Models\SysUser;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\Auth;

trait AdminRequestHelpers
{
    private function authenticatedUser(): SysUser
    {
        $user = Auth::guard('sanctum')->user();

        if (! $user instanceof SysUser) {
            throw new AuthenticationException;
        }

        return $user;
    }

    private function routeId(string $value, string $label): int
    {
        if (! ctype_digit($value) || (int) $value <= 0) {
            throw new PackInstallException(
                PackInstallException::PACK_NOT_FOUND,
                "{$label} was not found.",
                404,
            );
        }

        return (int) $value;
    }
}
