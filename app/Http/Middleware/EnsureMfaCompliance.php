<?php

namespace App\Http\Middleware;

use App\Domain\Auth\V1\MfaPolicyService;
use App\Models\SysUser;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Context;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Blocks admin API routes with 403 MFA_SETUP_REQUIRED when the tenant forced
 * MFA policy applies to the authenticated user and enrollment is incomplete.
 * Enrollment endpoints (/api/v1/me/mfa*) are outside /api/v1/admin/* and stay
 * reachable. Login is always reachable; policy setup state is in the payload.
 */
class EnsureMfaCompliance
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->is('api/v1/admin/*')) {
            return $next($request);
        }

        $user = Auth::user();

        if (! $user instanceof SysUser) {
            return $next($request);
        }

        try {
            $required = app(MfaPolicyService::class)->setupRequired($user);
        } catch (Throwable $exception) {
            // Fail closed: a policy lookup outage must not silently disable forced MFA.
            report($exception);

            return $this->unavailable($request);
        }

        if (! $required) {
            return $next($request);
        }

        return $this->error($request);
    }

    private function error(Request $request): JsonResponse
    {
        $requestId = $request->attributes->get(RequestId::ATTRIBUTE) ?? Context::get(RequestId::ATTRIBUTE);

        return response()->json([
            'code' => 'MFA_SETUP_REQUIRED',
            'message' => 'Multi-factor authentication enrollment is required before using admin APIs.',
            'errors' => ['mfa' => ['Enroll MFA via /api/v1/me/mfa/setup and enable before calling admin APIs.']],
            'request_id' => is_string($requestId) ? $requestId : null,
        ], 403);
    }

    private function unavailable(Request $request): JsonResponse
    {
        $requestId = $request->attributes->get(RequestId::ATTRIBUTE) ?? Context::get(RequestId::ATTRIBUTE);

        return response()->json([
            'code' => 'MFA_POLICY_UNAVAILABLE',
            'message' => 'Unable to evaluate multi-factor authentication policy.',
            'request_id' => is_string($requestId) ? $requestId : null,
        ], 503);
    }
}
