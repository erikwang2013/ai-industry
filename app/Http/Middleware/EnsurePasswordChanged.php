<?php

namespace App\Http\Middleware;

use App\Models\SysUser;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Context;
use Symfony\Component\HttpFoundation\Response;

/**
 * Blocks business/admin API calls while the authenticated user still has
 * must_change_password=true. Self-service password change, profile read and
 * logout remain reachable so the client can complete the required flow.
 */
class EnsurePasswordChanged
{
    private const ALLOWED_PATHS = [
        'api/v1/me',
        'api/v1/me/password',
        'api/v1/auth/logout',
        'api/v1/auth/logout-all',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::user();

        if (! $user instanceof SysUser || ! (bool) $user->must_change_password) {
            return $next($request);
        }

        foreach (self::ALLOWED_PATHS as $path) {
            if ($request->is($path)) {
                return $next($request);
            }
        }

        return $this->error($request);
    }

    private function error(Request $request): JsonResponse
    {
        $requestId = $request->attributes->get(RequestId::ATTRIBUTE) ?? Context::get(RequestId::ATTRIBUTE);

        return response()->json([
            'code' => 'PASSWORD_CHANGE_REQUIRED',
            'message' => 'Password change is required before using this API.',
            'errors' => ['password' => ['Change the initial password via PUT /api/v1/me/password first.']],
            'request_id' => is_string($requestId) ? $requestId : null,
        ], 403);
    }
}
