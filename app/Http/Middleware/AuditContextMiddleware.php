<?php

namespace App\Http\Middleware;

use App\Domain\Audit\AuditContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Symfony\Component\HttpFoundation\Response;

/**
 * Populates the transport fields of the scoped AuditContext early, without
 * touching the database or Auth (global middleware runs before session start
 * and route auth). Terminal rule: X-Client header value in {pc,h5,service,api}
 * wins; otherwise /api/* requests are api and everything else is pc.
 * Authenticated actor, tenant and pack metadata are captured later by
 * AuditIdentityMiddleware (web/api groups, after auth) and resolved late by
 * OperationLogger. /healthz only resets the context.
 */
class AuditContextMiddleware
{
    private const TERMINALS = ['pc', 'h5', 'service', 'api'];

    public function __construct(private readonly AuditContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->context->reset();

        if (! $request->is('healthz')) {
            $this->context
                ->setRequestId($this->requestId($request))
                ->setIp($request->ip())
                ->setTerminal($this->terminal($request))
                ->setSource('http');
        }

        return $next($request);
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
}
