<?php

namespace App\Http\Middleware;

use App\Domain\Audit\AuditContext;
use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Context;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Populates the scoped AuditContext from the current request without touching
 * the database. Terminal rule: X-Client header value in {pc,h5,service,api}
 * wins; otherwise /api/* requests are api and everything else is pc. Actor
 * becomes human when an authenticated user is present, otherwise stays the
 * context default (system). Pack metadata is read from request attributes
 * first, then shared Context. /healthz only resets the context.
 */
class AuditContextMiddleware
{
    private const TERMINALS = ['pc', 'h5', 'service', 'api'];

    public function __construct(private readonly AuditContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->context->reset();

        if (! $request->is('healthz')) {
            $this->populate($request);
        }

        return $next($request);
    }

    private function populate(Request $request): void
    {
        $this->context
            ->setRequestId($this->requestId($request))
            ->setIp($request->ip())
            ->setTerminal($this->terminal($request))
            ->setSource('http');

        $this->applyIdentity();
        $this->applyPack($request);
    }

    private function requestId(Request $request): ?string
    {
        $candidates = [
            $request->attributes->get(RequestId::ATTRIBUTE),
            Context::get(RequestId::ATTRIBUTE),
            $request->headers->get(RequestId::HEADER),
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && RequestId::isValid($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    private function terminal(Request $request): string
    {
        $client = strtolower(trim((string) $request->headers->get('X-Client', '')));

        if (in_array($client, self::TERMINALS, true)) {
            return $client;
        }

        return $request->is('api/*') ? 'api' : 'pc';
    }

    private function applyIdentity(): void
    {
        try {
            $user = Auth::user();
        } catch (Throwable) {
            return;
        }

        if (! $user instanceof Authenticatable) {
            return;
        }

        $this->context->setActor('human', $this->actorId($user));

        $tenantId = $user->getAttribute('tenant_id');

        if (is_numeric($tenantId)) {
            $this->context->setTenantId((int) $tenantId);
        }
    }

    private function actorId(Authenticatable $user): ?int
    {
        $id = $user->getAuthIdentifier();

        return is_int($id) ? $id : (is_string($id) && ctype_digit($id) ? (int) $id : null);
    }

    private function applyPack(Request $request): void
    {
        $packId = $request->attributes->get('pack_id') ?? Context::get('pack_id');
        $packVersion = $request->attributes->get('pack_version') ?? Context::get('pack_version');

        if (is_string($packId) && $packId !== '') {
            $this->context->setPack($packId, is_string($packVersion) ? $packVersion : null);
        }
    }
}
