<?php

namespace App\Http\Middleware;

use App\Domain\Auth\V1\MfaPolicyService;
use App\Domain\Tenancy\TenantContext;
use App\Filament\Support\AdminContext;
use App\Models\SysUser;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Context;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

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
                    } catch (Throwable) {
                        // Terminated tenants cannot resolve a writable context; pages enforce access themselves.
                    }
                }
            }

            if ((bool) $user->must_change_password && ! $this->isAccountSecurityRequest($request)) {
                return redirect('/admin/account-security');
            }

            if ($this->mfaSetupRequired($request, $user)) {
                return redirect('/admin/account-security');
            }
        }

        return $next($request);
    }

    /**
     * Forced MFA policy applies to admin panel sessions too: unenrolled users
     * may only reach account security (self-enrollment), logout and Livewire
     * calls targeting the account security component. Fail closed on policy
     * lookup errors so a config outage cannot disable forced MFA.
     */
    private function mfaSetupRequired(Request $request, SysUser $user): bool
    {
        try {
            $required = app(MfaPolicyService::class)->setupRequired($user);
        } catch (Throwable $exception) {
            report($exception);

            return true;
        }

        if (! $required) {
            return false;
        }

        return ! $this->isAccountSecurityRequest($request);
    }

    private function isAccountSecurityRequest(Request $request): bool
    {
        if ($request->is('admin/account-security') || $request->is('admin/account-security/*') || $request->is('admin/logout')) {
            return true;
        }

        if ($request->is('livewire/*')) {
            return $this->livewireTargetsAccountSecurity($request);
        }

        return false;
    }

    /**
     * Allow Livewire updates only when the requested component is the account
     * security page; Referer alone is client-controlled and not trusted.
     */
    private function livewireTargetsAccountSecurity(Request $request): bool
    {
        $referer = (string) $request->headers->get('referer', '');
        $path = parse_url($referer, PHP_URL_PATH);

        if (! is_string($path) || ($path !== '/admin/account-security' && ! str_starts_with($path, '/admin/account-security/'))) {
            return false;
        }

        $payload = json_decode((string) $request->getContent(), true);

        if (! is_array($payload) || ! is_array($payload['components'] ?? null)) {
            return false;
        }

        foreach ($payload['components'] as $component) {
            if (! is_array($component)) {
                continue;
            }

            $snapshot = $component['snapshot'] ?? null;

            if (is_string($snapshot)) {
                $snapshot = json_decode($snapshot, true);
            }

            $name = is_array($snapshot) ? ($snapshot['memo']['name'] ?? null) : null;

            if (is_string($name) && str_contains($name, 'account-security')) {
                return true;
            }
        }

        return false;
    }
}
