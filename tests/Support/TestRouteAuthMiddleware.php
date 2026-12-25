<?php

namespace Tests\Support;

use Closure;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates like route-level auth after global middleware has already run.
 */
class TestRouteAuthMiddleware implements AuthenticatesRequests
{
    public function handle(Request $request, Closure $next): Response
    {
        Auth::guard('web')->setUser(new TenantAuthenticatable(77, 7));

        return $next($request);
    }
}
