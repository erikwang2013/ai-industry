<?php

namespace App\Http\Controllers\Api\V1\DataRequest;

use App\Domain\Auth\Rbac\PermissionService;
use App\Domain\DataRequest\DataRequestService;
use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\SysUser;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class DataRequestController extends Controller
{
    public function __construct(
        private readonly DataRequestService $requests,
        private readonly PermissionService $permissions,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->permissions->authorize($user, 'admin:data:read', 'data_request');
        $filters = [
            'status' => $request->query('status'),
            'request_type' => $request->query('request_type', $request->query('type')),
            'page' => $request->query('page'),
            'per_page' => $request->query('per_page'),
        ];

        return ApiResponse::success($request, $this->requests->list($user, $filters));
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->permissions->authorize($user, 'admin:data:read', 'data_request');

        return ApiResponse::success($request, $this->requests->get($user, $this->routeId($id)));
    }

    public function store(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->permissions->authorize($user, 'admin:data:write', 'data_request');

        /** @var array<string, mixed> $input */
        $input = $request->all();

        return ApiResponse::success($request, $this->requests->create($user, $input));
    }

    public function process(Request $request, string $id): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->permissions->authorize($user, 'admin:data:write', 'data_request');

        /** @var array<string, mixed> $input */
        $input = $request->all();

        return ApiResponse::success($request, $this->requests->process($user, $this->routeId($id), $input));
    }

    private function routeId(string $id): int
    {
        return ctype_digit($id) ? (int) $id : 0;
    }

    private function authenticatedUser(): SysUser
    {
        $user = Auth::guard('sanctum')->user();

        if (! $user instanceof SysUser) {
            throw new AuthenticationException;
        }

        return $user;
    }
}
