<?php

namespace App\Http\Controllers\Api\V1\Archive;

use App\Domain\Archive\ArchiveExportService;
use App\Domain\Auth\Rbac\PermissionService;
use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\SysUser;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ArchiveController extends Controller
{
    public function __construct(
        private readonly ArchiveExportService $archives,
        private readonly PermissionService $permissions,
    ) {}

    public function export(Request $request): JsonResponse
    {
        $user = Auth::guard('sanctum')->user();

        if (! $user instanceof SysUser) {
            throw new AuthenticationException;
        }

        $this->permissions->authorize($user, 'admin:export:archive', 'archive');
        $request->validate([
            'entities' => ['sometimes', 'array', 'list'],
            'entities.*' => ['string', 'max:64'],
            'fields' => ['sometimes', 'array'],
            'mask_sensitive' => ['sometimes', 'boolean'],
        ]);
        $options = [];

        if ($request->has('entities')) {
            $options['entities'] = $request->input('entities');
        }

        if ($request->has('fields')) {
            $options['fields'] = $request->input('fields');
        }

        if ($request->has('mask_sensitive')) {
            $options['mask_sensitive'] = $request->boolean('mask_sensitive');
        }

        return ApiResponse::success($request, $this->archives->export($user, $options));
    }
}
