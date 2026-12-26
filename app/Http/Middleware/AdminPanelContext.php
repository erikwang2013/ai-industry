<?php

namespace App\Http\Middleware;

use App\Domain\Tenancy\TenantContext;
use App\Filament\Support\AdminContext;
use App\Models\SysUser;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Context;
use Symfony\Component\HttpFoundation\Response;

/**
 * Binds the admin guard and operating tenant to the request (and Livewire
 * requests via persistent middleware) so audit logs and TenantContext agree.
 */
class AdminPanelContext
{
    public function handle(Request $request, Closure $next): Response
    {
        $guard = Auth::guard('admin');
        $user = $guard->user();

        if ($user instanceof SysUser) {
            Auth::shouldUse('admin');
            $tenantId = app(AdminContext::class)->tenantId($user);

            if ($tenantId > 0) {
                $request->attributes->set('tenant_id', $tenantId);
                Context::add('tenant_id', $tenantId);

                $tenantContext = app(TenantContext::class);

                if ($tenantContext->tenantId() === null) {
                    try {
                        $tenantContext->set($tenantId);
                    } catch (\Throwable) {
                        // Terminated tenants cannot resolve a writable context; pages enforce access themselves.
                    }
                }
            }
        }

        return $next($request);
    }
}
