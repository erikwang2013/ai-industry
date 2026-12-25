<?php

namespace Tests\Support;

use Closure;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route-level auth middleware for ordering tests; tenant/user ids are set per test.
 */
class TestAuthTenantMiddleware implements AuthenticatesRequests
{
    public static int $tenantId = 7;

    public static int $userId = 77;

    public function handle(Request $request, Closure $next): Response
    {
        Auth::guard('web')->setUser(new TenantAuthenticatable(self::$userId, self::$tenantId));

        return $next($request);
    }
}
