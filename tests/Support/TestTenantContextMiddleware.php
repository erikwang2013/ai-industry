<?php

namespace Tests\Support;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Simulates Task 6 TenantContext setting the active tenant/pack after
 * AuditIdentityMiddleware has already run.
 */
class TestTenantContextMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $request->attributes->set('tenant_id', 9);
        $request->attributes->set('pack_id', 'MOLD');
        $request->attributes->set('pack_version', '1.2.0');

        return $next($request);
    }
}
