<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domain\Auth\Rbac\FieldMasker;
use App\Domain\Auth\Rbac\PermissionService;
use App\Domain\Partner\PartnerMasterException;
use App\Domain\Partner\PartnerMasterService;
use App\Http\Responses\ApiResponse;
use App\Models\PartnerMaster;
use App\Models\SysUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PartnerAdminController extends AdminController
{
    public function __construct(
        private readonly PartnerMasterService $partners,
        private readonly FieldMasker $masker,
        PermissionService $permissions,
    ) {
        parent::__construct($permissions);
    }

    public function index(Request $request): JsonResponse
    {
        [$user, $tenantId] = $this->authorizeTenant($request, 'admin:config:read', 'partner_master');

        $input = $request->validate([
            'type' => ['sometimes', 'nullable', 'string', 'in:supplier,customer,partner'],
            'status' => ['sometimes', 'nullable', 'string', 'in:enabled,disabled'],
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'page_size' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $page = is_numeric($input['page'] ?? null) ? (int) $input['page'] : 1;
        $pageSize = is_numeric($input['page_size'] ?? null) ? (int) $input['page_size'] : 20;

        try {
            $result = $this->partners->list($tenantId, [
                'type' => $input['type'] ?? null,
                'status' => $input['status'] ?? null,
                'q' => $input['q'] ?? null,
            ], $page, $pageSize);
        } catch (PartnerMasterException $exception) {
            return $this->error($request, $exception);
        }

        return ApiResponse::success($request, [
            'items' => array_map(fn (PartnerMaster $partner): array => $this->present($user, $partner), $result['items']),
            'total' => $result['total'],
            'page' => $page,
            'page_size' => $pageSize,
        ]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        [$user, $tenantId] = $this->authorizeTenant($request, 'admin:config:read', 'partner_master');

        try {
            $partner = $this->partners->find($tenantId, max(0, (int) $id));
        } catch (PartnerMasterException $exception) {
            return $this->error($request, $exception);
        }

        return ApiResponse::success($request, $this->present($user, $partner));
    }

    public function store(Request $request): JsonResponse
    {
        [$user, $tenantId] = $this->authorizeTenant($request, 'admin:config:write', 'partner_master');

        $input = $request->validate($this->rules(true));

        try {
            $partner = $this->partners->create($tenantId, $input);
        } catch (PartnerMasterException $exception) {
            return $this->error($request, $exception);
        }

        return ApiResponse::success($request, $this->present($user, $partner));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        [$user, $tenantId] = $this->authorizeTenant($request, 'admin:config:write', 'partner_master');

        $input = $request->validate($this->rules(false));

        try {
            $partner = $this->partners->update($tenantId, max(0, (int) $id), $input);
        } catch (PartnerMasterException $exception) {
            return $this->error($request, $exception);
        }

        return ApiResponse::success($request, $this->present($user, $partner));
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        [$user, $tenantId] = $this->authorizeTenant($request, 'admin:config:write', 'partner_master');
        $this->requireConfirmation($request);

        try {
            if ($this->permissions->can($user, 'admin:data:destroy', 'data')) {
                $this->partners->delete($tenantId, max(0, (int) $id));
                $mode = 'hard';
            } else {
                $this->partners->update($tenantId, max(0, (int) $id), ['status' => PartnerMasterService::STATUS_DISABLED]);
                $mode = 'soft';
            }
        } catch (PartnerMasterException $exception) {
            return $this->error($request, $exception);
        }

        return ApiResponse::success($request, ['deleted' => true, 'mode' => $mode, 'id' => max(0, (int) $id)]);
    }

    /**
     * @return array<string, list<string>>
     */
    private function rules(bool $creating): array
    {
        return [
            'code' => $creating ? ['required', 'string', 'max:32'] : ['sometimes', 'string', 'max:32'],
            'type' => $creating
                ? ['required', 'string', 'in:supplier,customer,partner']
                : ['sometimes', 'string', 'in:supplier,customer,partner'],
            'name' => $creating ? ['required', 'string', 'max:128'] : ['sometimes', 'string', 'max:128'],
            'category' => ['sometimes', 'nullable', 'string', 'max:32'],
            'contact_name' => ['sometimes', 'nullable', 'string', 'max:64'],
            'contact_phone' => ['sometimes', 'nullable', 'string', 'max:32'],
            'contact_email' => ['sometimes', 'nullable', 'string', 'email', 'max:128'],
            'status' => ['sometimes', 'string', 'in:enabled,disabled'],
        ];
    }

    private function error(Request $request, PartnerMasterException $exception): JsonResponse
    {
        return ApiResponse::error(
            $request,
            $exception->errorCode,
            $exception->getMessage(),
            $exception->httpStatus,
            $exception->errors,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function present(SysUser $user, PartnerMaster $partner): array
    {
        $data = [
            'id' => $partner->id,
            'code' => $partner->code,
            'type' => $partner->type,
            'name' => $partner->name,
            'category' => $partner->category,
            'contact_name' => $partner->contact_name,
            'contact_phone' => $partner->contact_phone,
            'contact_email' => $partner->contact_email,
            'status' => $partner->status,
            'stats' => $partner->stats,
            'created_at' => $partner->created_at->toIso8601String(),
            'updated_at' => $partner->updated_at->toIso8601String(),
        ];

        // Contact columns are encrypted at rest via Encryptable and masked on output;
        // Redactor scrubs B12 snapshots as an additional safeguard.
        /** @var array<string, mixed> $masked */
        $masked = $this->masker->mask($user, 'partner_master', $data);

        return $masked;
    }
}
