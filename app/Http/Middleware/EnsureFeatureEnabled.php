<?php

namespace App\Http\Middleware;

use App\Domain\Feature\FeatureFlagService;
use App\Domain\Tenancy\TenantContext;
use App\Http\Responses\ApiResponse;
use App\Models\SysUser;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route-level business kill switch (usage: ->middleware('feature:llm')).
 */
class EnsureFeatureEnabled
{
    public function __construct(private readonly FeatureFlagService $features) {}

    public function handle(Request $request, Closure $next, string $feature): Response
    {
        if (! $this->features->isKnown($feature)) {
            abort(500, "Unknown feature kill switch [{$feature}].");
        }

        if (! $this->features->enabled($feature, $this->tenantId($request))) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return ApiResponse::error(
                    $request,
                    'FEATURE_DISABLED',
                    "Feature [{$feature}] is disabled.",
                    503,
                    ['feature' => $feature],
                );
            }

            return response(
                "Service unavailable: feature [{$feature}] is disabled.",
                503,
                ['Content-Type' => 'text/plain; charset=UTF-8', 'Retry-After' => '60'],
            );
        }

        return $next($request);
    }

    private function tenantId(Request $request): ?int
    {
        $context = app(TenantContext::class);
        $tenantId = $context->tenantId();

        if (is_int($tenantId) && $tenantId > 0) {
            return $tenantId;
        }

        $attribute = $request->attributes->get('tenant_id');

        if (is_numeric($attribute) && (int) $attribute > 0) {
            return (int) $attribute;
        }

        $user = Auth::guard('sanctum')->user() ?? Auth::guard('admin')->user() ?? Auth::user();

        if ($user instanceof SysUser && (int) $user->tenant_id > 0) {
            return (int) $user->tenant_id;
        }

        return null;
    }
}
