<?php

namespace App\Http\Middleware;

use App\Domain\Audit\AuditContext;
use App\Domain\Audit\IdentityResolver;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Captures authenticated actor, tenant and pack metadata into AuditContext after
 * session/token auth has run. Registered in the web and api middleware groups
 * with priority after AuthenticatesRequests (see bootstrap/app.php); routes
 * outside those groups and route middleware that run later (e.g. TenantContext)
 * are still covered because OperationLogger resolves the same fields at log.
 * DB-free; skips /healthz.
 */
class AuditIdentityMiddleware
{
    public function __construct(
        private readonly AuditContext $context,
        private readonly IdentityResolver $identity,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->is('healthz')) {
            $this->populate($request);
        }

        return $next($request);
    }

    private function populate(Request $request): void
    {
        $user = $this->identity->user();

        if ($user !== null && ! $this->context->hasExplicitActor()) {
            $this->context->setActor('human', $this->identity->actorId($user), explicit: false);
        }

        if (! $this->context->hasExplicitTenantId()) {
            $tenantId = $this->identity->requestTenantId($request)
                ?? ($user !== null ? $this->identity->tenantId($user) : null);

            if ($tenantId !== null) {
                $this->context->setTenantId($tenantId, explicit: false);
            }
        }

        if (! $this->context->hasExplicitPack()) {
            $pack = $this->identity->requestPack($request);

            if ($pack['pack_id'] !== null) {
                $this->context->setPack($pack['pack_id'], $pack['pack_version'], explicit: false);
            }
        }
    }
}
