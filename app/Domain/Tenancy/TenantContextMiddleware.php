<?php

namespace App\Domain\Tenancy;

use App\Domain\Audit\IdentityResolver;
use App\Domain\Tenancy\Exceptions\TenantFrozenException;
use App\Domain\Tenancy\Exceptions\TenantNotFoundException;
use App\Domain\Tenancy\Exceptions\TenantTerminatedException;
use App\Http\Middleware\RequestId;
use App\Models\TenantPackBinding;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolves the active tenant for protected tenant-scoped routes.
 *
 * Registered as route middleware alias "tenant" with no explicit priority
 * entry: auth middleware still sorts ahead of it via AuthenticatesRequests,
 * while route middleware listed before "tenant" (e.g. the platform-admin gate)
 * keeps its order. Sources in order: a
 * trusted server-set request attribute tenant_id (platform admin flow; the
 * platform-admin permission gate and X-Tenant-Id parsing must run in an
 * earlier middleware — headers are never trusted here), then the
 * authenticated user's tenant_id via IdentityResolver. Unauthenticated or
 * tenant-less requests pass through without DB access; /healthz is skipped
 * before any DB access. Terminated/missing tenants get 403; frozen tenants
 * may read, but write methods get 423 TENANT_FROZEN (auth paths under
 * /api/v1/auth/* are exempt so logout/password flows still work). Rejections
 * use the JSON envelope {code,message,request_id}.
 *
 * On success it sets TenantContext, request attributes and shared Context
 * keys tenant_id, pack_id and pack_version (from the active
 * TenantPackBinding) so AuditIdentityMiddleware / OperationLogger late
 * resolution captures them. Terminated and missing tenants also publish the
 * requested tenant_id so DenialAuditMiddleware attributes the denied row to
 * the targeted tenant (including platform-admin requests for unknown ids).
 */
class TenantContextMiddleware
{
    private const WRITE_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    public function __construct(
        private readonly TenantContext $context,
        private readonly IdentityResolver $identity,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->context->clear();

        if ($request->is('healthz')) {
            return $next($request);
        }

        Context::forget(['tenant_id', 'pack_id', 'pack_version']);

        $tenantId = $this->resolveTenantId($request);

        if ($tenantId === null) {
            return $next($request);
        }

        try {
            $tenant = $this->context->set($tenantId);
            $this->context->assertNotTerminated();
        } catch (TenantTerminatedException) {
            $this->publishTenant($request, $tenantId, null);

            return $this->error(
                $request,
                TenantTerminatedException::ERROR_CODE,
                'Tenant has been terminated.',
                TenantTerminatedException::HTTP_STATUS,
            );
        } catch (TenantNotFoundException) {
            // Attribute denial audit to the requested tenant, not the platform admin's own tenant.
            $this->publishTenant($request, $tenantId, null);

            return $this->error(
                $request,
                TenantNotFoundException::ERROR_CODE,
                'Tenant not found.',
                TenantNotFoundException::HTTP_STATUS,
            );
        }

        $this->publishTenant($request, $tenant->id, $this->activePack($tenantId));

        if ($tenant->status === 'frozen' && $this->isWrite($request) && ! $request->is('api/v1/auth/*')) {
            return $this->error(
                $request,
                TenantFrozenException::ERROR_CODE,
                'Tenant is frozen; write operations are not allowed.',
                TenantFrozenException::HTTP_STATUS,
            );
        }

        return $next($request);
    }

    private function resolveTenantId(Request $request): ?int
    {
        $attribute = $request->attributes->get('tenant_id');

        if (is_int($attribute) && $attribute > 0) {
            return $attribute;
        }

        if (is_string($attribute) && ctype_digit($attribute) && (int) $attribute > 0) {
            return (int) $attribute;
        }

        $user = $this->identity->user();

        if ($user === null) {
            return null;
        }

        $tenantId = $this->identity->tenantId($user);

        return $tenantId !== null && $tenantId > 0 ? $tenantId : null;
    }

    /**
     * @return array{pack_id: ?string, pack_version: ?string}|null
     */
    private function activePack(int $tenantId): ?array
    {
        $binding = TenantPackBinding::query()
            ->where('tenant_id', $tenantId)
            ->where('binding_status', 'active')
            ->first();

        if (! $binding instanceof TenantPackBinding) {
            return null;
        }

        return [
            'pack_id' => $binding->pack_id,
            'pack_version' => $binding->pack_version,
        ];
    }

    /**
     * @param  array{pack_id: ?string, pack_version: ?string}|null  $pack
     */
    private function publishTenant(Request $request, int $tenantId, ?array $pack): void
    {
        $packId = $pack['pack_id'] ?? null;
        $packVersion = $pack['pack_version'] ?? null;

        $request->attributes->set('tenant_id', $tenantId);
        $request->attributes->set('pack_id', $packId);
        $request->attributes->set('pack_version', $packVersion);

        Context::add('tenant_id', $tenantId);

        if ($packId !== null) {
            Context::add('pack_id', $packId);
            Context::add('pack_version', $packVersion);
        }
    }

    private function isWrite(Request $request): bool
    {
        return in_array(strtoupper($request->method()), self::WRITE_METHODS, true);
    }

    private function error(Request $request, string $code, string $message, int $status): JsonResponse
    {
        $requestId = $request->attributes->get(RequestId::ATTRIBUTE) ?? Context::get(RequestId::ATTRIBUTE);

        return response()->json([
            'code' => $code,
            'message' => $message,
            'request_id' => is_string($requestId) ? $requestId : null,
        ], $status);
    }
}
