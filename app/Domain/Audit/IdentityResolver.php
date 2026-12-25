<?php

namespace App\Domain\Audit;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Context;
use Throwable;

/**
 * Shared late identity/tenant/pack lookups for AuditIdentityMiddleware and
 * OperationLogger so both resolve the same source with consistent guards.
 */
class IdentityResolver
{
    public function user(): ?Authenticatable
    {
        try {
            return Auth::user();
        } catch (Throwable) {
            return null;
        }
    }

    public function actorId(Authenticatable $user): ?int
    {
        $id = $user->getAuthIdentifier();

        return is_int($id) ? $id : (is_string($id) && ctype_digit($id) ? (int) $id : null);
    }

    /**
     * Read tenant_id from an Eloquent model attribute or a custom Authenticatable.
     */
    public function tenantId(Authenticatable $user): ?int
    {
        if ($user instanceof Model) {
            $tenantId = $user->getAttribute('tenant_id');
        } else {
            $tenantId = data_get($user, 'tenant_id');

            if ($tenantId === null && method_exists($user, 'getAttribute')) {
                $tenantId = call_user_func([$user, 'getAttribute'], 'tenant_id');
            }
        }

        return is_numeric($tenantId) ? (int) $tenantId : null;
    }

    public function currentRequest(): ?Request
    {
        if (! app()->bound('request')) {
            return null;
        }

        return app('request');
    }

    /**
     * Tenant resolved by route middleware (Task 6 TenantContext) via request
     * attribute or shared Context, before falling back to the user's tenant.
     */
    public function requestTenantId(?Request $request): ?int
    {
        $tenantId = $request?->attributes->get('tenant_id') ?? Context::get('tenant_id');

        return is_numeric($tenantId) ? (int) $tenantId : null;
    }

    /**
     * @return array{pack_id: ?string, pack_version: ?string}
     */
    public function requestPack(?Request $request): array
    {
        $packId = $request?->attributes->get('pack_id') ?? Context::get('pack_id');
        $packVersion = $request?->attributes->get('pack_version') ?? Context::get('pack_version');

        return [
            'pack_id' => is_string($packId) && $packId !== '' ? $packId : null,
            'pack_version' => is_string($packVersion) && $packVersion !== '' ? $packVersion : null,
        ];
    }
}
