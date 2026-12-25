<?php

namespace Tests\Support;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Simulates an upstream platform-admin middleware that already validated
 * permissions and sets the trusted tenant_id request attribute.
 */
class SetTenantAttributeMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $tenantId = $request->header('X-Test-Tenant');

        if (is_string($tenantId) && ctype_digit($tenantId)) {
            $request->attributes->set('tenant_id', (int) $tenantId);
        }

        return $next($request);
    }
}
