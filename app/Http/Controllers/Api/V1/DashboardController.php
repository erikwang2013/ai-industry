<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Dashboard\DashboardQueryService;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RequestId;
use App\Http\Responses\ApiResponse;
use App\Models\SysUser;
use erikwang2013\apidoc\annotation as Apidoc;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Context;

#[Apidoc\Title('Dashboards')]
#[Apidoc\Group('Dashboard')]
class DashboardController extends Controller
{
    public function __construct(
        private readonly DashboardQueryService $dashboards,
    ) {}

    #[
        Apidoc\Title('List Dashboards'),
        Apidoc\Desc('List dashboard definitions visible to the current user (permission and role filtered).'),
        Apidoc\Url('/api/v1/dashboards'),
        Apidoc\Method('GET'),
        Apidoc\Header(ref: 'bearerHeader'),
        Apidoc\Returned(name: 'items', type: 'array', require: true, desc: 'Visible dashboards: code, name, layout'),
    ]
    public function index(Request $request): JsonResponse
    {
        $user = $this->user();
        $tenantId = $this->tenantId($request, $user);

        return ApiResponse::success($request, [
            'items' => $this->dashboards->listFor($user, $tenantId),
        ]);
    }

    #[
        Apidoc\Title('Dashboard Data'),
        Apidoc\Desc('Execute all widget queries of a dashboard and return labels/series or items with a 60s per-user cache.'),
        Apidoc\Url('/api/v1/dashboards/{code}/data'),
        Apidoc\Method('GET'),
        Apidoc\Header(ref: 'bearerHeader'),
        Apidoc\Param(name: 'date_from', type: 'string', require: false, desc: 'Optional YYYY-MM-DD range start'),
        Apidoc\Param(name: 'date_to', type: 'string', require: false, desc: 'Optional YYYY-MM-DD range end'),
        Apidoc\Returned(name: 'widgets', type: 'array', require: true, desc: 'Widget outputs: key, type, title, data, total, optional drilldown'),
        Apidoc\Returned(name: 'generated_at', type: 'string', require: true, desc: 'ISO-8601 generation time'),
    ]
    public function data(Request $request, string $code): JsonResponse
    {
        $user = $this->user();
        $tenantId = $this->tenantId($request, $user);
        $requestId = $request->attributes->get(RequestId::ATTRIBUTE);
        if (! is_string($requestId) || $requestId === '') {
            $fromContext = Context::get(RequestId::ATTRIBUTE);
            $requestId = is_string($fromContext) && $fromContext !== '' ? $fromContext : null;
        }

        $result = $this->dashboards->data($user, $tenantId, $code, [
            'date_from' => $request->query('date_from'),
            'date_to' => $request->query('date_to'),
        ], $requestId);

        return ApiResponse::success($request, $result);
    }

    private function user(): SysUser
    {
        $user = Auth::guard('sanctum')->user();

        if (! $user instanceof SysUser) {
            throw new AuthenticationException;
        }

        return $user;
    }

    private function tenantId(Request $request, SysUser $user): int
    {
        $attribute = $request->attributes->get('tenant_id');

        if (is_int($attribute) && $attribute > 0) {
            return $attribute;
        }

        if (is_string($attribute) && ctype_digit($attribute) && (int) $attribute > 0) {
            return (int) $attribute;
        }

        return (int) $user->tenant_id;
    }
}
