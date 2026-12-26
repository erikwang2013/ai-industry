<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domain\Archive\ArchiveCleanupService;
use App\Domain\Archive\ArchiveQueryService;
use App\Domain\Auth\Rbac\PermissionService;
use App\Domain\Pack\PackInstallException;
use App\Domain\Tenancy\TenantAccess;
use App\Http\Controllers\Api\V1\Admin\Concerns\AdminRequestHelpers;
use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Admin archive endpoints: list tenant archives, inspect tables, read-only
 * parameterized query, audited export and retention cleanup (preview/confirm).
 * Archive names are validated against the archive_<tenant>_<UTC> pattern and
 * cross-tenant access returns 404.
 */
class ArchiveAdminController extends Controller
{
    use AdminRequestHelpers;

    public function __construct(
        private readonly PermissionService $permissions,
        private readonly ArchiveQueryService $queries,
        private readonly ArchiveCleanupService $cleanup,
    ) {}

    public function tenantArchives(Request $request, string $id): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->permissions->authorize($user, 'admin:archive:read', 'archive');
        $tenant = TenantAccess::requireVisibleTenant($this->routeId($id, 'Tenant'), $user);

        return ApiResponse::success($request, $this->queries->listArchives((int) $tenant->id));
    }

    public function tables(Request $request, string $archive): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->permissions->authorize($user, 'admin:archive:read', 'archive');
        $tenantId = $this->visibleArchiveTenant($archive, $user->tenant_id, TenantAccess::isPlatformAdmin($user));

        return ApiResponse::success($request, $this->queries->tables($tenantId, $archive));
    }

    public function query(Request $request, string $archive): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->permissions->authorize($user, 'admin:archive:read', 'archive');
        $tenantId = $this->visibleArchiveTenant($archive, $user->tenant_id, TenantAccess::isPlatformAdmin($user));

        return ApiResponse::success($request, $this->queries->query($tenantId, $archive, $request->all(), (int) $user->id));
    }

    public function export(Request $request, string $archive): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->permissions->authorize($user, 'admin:archive:export', 'archive');
        $tenantId = $this->visibleArchiveTenant($archive, $user->tenant_id, TenantAccess::isPlatformAdmin($user));

        return ApiResponse::success($request, $this->queries->export($tenantId, $archive, $request->all(), (int) $user->id));
    }

    public function cleanup(Request $request, string $archive): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->permissions->authorize($user, 'admin:archive:cleanup', 'archive');
        $tenantId = $this->visibleArchiveTenant($archive, $user->tenant_id, TenantAccess::isPlatformAdmin($user));

        $data = $request->validate([
            'approval_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'approval' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'reviewer' => ['required', 'string', 'max:128'],
            'confirm' => ['sometimes', 'boolean'],
        ]);
        $approvalId = (int) ($data['approval_id'] ?? $data['approval'] ?? 0);
        if ($approvalId <= 0) {
            throw new PackInstallException(
                PackInstallException::PACK_CLEANUP_APPROVAL_REQUIRED,
                'approval_id of a completed retention_cleanup data request is required.',
                422,
            );
        }

        $result = $this->cleanup->cleanupArchive(
            $archive,
            $approvalId,
            (string) $data['reviewer'],
            (int) $user->id,
            (bool) ($data['confirm'] ?? false),
        );

        return ApiResponse::success($request, $result);
    }

    private function visibleArchiveTenant(string $archive, int $userTenantId, bool $isPlatformAdmin): int
    {
        $tenantId = ArchiveQueryService::tenantIdFromArchive($archive);
        if ($tenantId === null) {
            throw new PackInstallException(PackInstallException::PACK_ARCHIVE_NOT_FOUND, "Archive [{$archive}] was not found.", 404);
        }

        if (! $isPlatformAdmin && $tenantId !== $userTenantId) {
            throw new PackInstallException(PackInstallException::PACK_ARCHIVE_NOT_FOUND, "Archive [{$archive}] was not found.", 404);
        }

        return $tenantId;
    }
}
