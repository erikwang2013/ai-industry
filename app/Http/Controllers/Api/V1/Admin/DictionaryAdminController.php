<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domain\Auth\Rbac\PermissionService;
use App\Domain\Config\DictionaryException;
use App\Domain\Config\DictionaryService;
use App\Http\Responses\ApiResponse;
use App\Models\DictionaryItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DictionaryAdminController extends AdminController
{
    public function __construct(
        private readonly DictionaryService $dictionaries,
        PermissionService $permissions,
    ) {
        parent::__construct($permissions);
    }

    public function index(Request $request, string $dictCode): JsonResponse
    {
        [, $tenantId] = $this->authorizeTenant($request, 'admin:config:read', 'dictionary_item');

        $input = $request->validate([
            'include_disabled' => ['sometimes', 'boolean'],
        ]);

        $includeDisabled = array_key_exists('include_disabled', $input)
            && $this->filterBool($input['include_disabled']);

        $items = $this->dictionaries->listItems($tenantId, $dictCode, $includeDisabled);

        return ApiResponse::success($request, [
            'items' => array_map(fn (DictionaryItem $item): array => $this->present($item), $items),
        ]);
    }

    public function store(Request $request, string $dictCode): JsonResponse
    {
        [, $tenantId] = $this->authorizeTenant($request, 'admin:config:write', 'dictionary_item');

        $input = $request->validate($this->itemRules(true));

        $options = [];

        if (array_key_exists('sort', $input)) {
            $options['sort'] = (int) $input['sort'];
        }

        $status = $this->resolveStatus($input);

        if ($status !== null) {
            $options['status'] = $status;
        }

        if (array_key_exists('source', $input)) {
            $options['source'] = (string) $input['source'];
        }

        if (array_key_exists('pack_id', $input)) {
            $options['packId'] = $this->nullableString($input['pack_id']);
        }

        try {
            $item = $this->dictionaries->upsertItem(
                $tenantId,
                $dictCode,
                (string) $input['item_code'],
                (string) $input['item_label'],
                $options,
            );
        } catch (DictionaryException $exception) {
            return $this->error($request, $exception);
        }

        return ApiResponse::success($request, $this->present($item));
    }

    public function update(Request $request, string $dictCode, string $itemCode): JsonResponse
    {
        [, $tenantId] = $this->authorizeTenant($request, 'admin:config:write', 'dictionary_item');

        $input = $request->validate($this->itemRules(false));

        if (array_key_exists('item_code', $input) && (string) $input['item_code'] !== $itemCode) {
            return ApiResponse::error($request, DictionaryException::INVALID, 'Dictionary item code cannot be changed.', 422, [
                'item_code' => ['Dictionary item code cannot be changed.'],
            ]);
        }

        $existing = DictionaryItem::query()
            ->where('tenant_id', $tenantId)
            ->where('dict_code', $dictCode)
            ->where('item_code', $itemCode)
            ->first();

        if (! $existing instanceof DictionaryItem) {
            return ApiResponse::error(
                $request,
                DictionaryException::ITEM_NOT_FOUND,
                "Dictionary item [{$dictCode}.{$itemCode}] was not found.",
                404,
            );
        }

        $status = $this->resolveStatus($input);
        $hasStatus = $status !== null;
        $otherChanges = array_key_exists('item_label', $input)
            || array_key_exists('sort', $input)
            || array_key_exists('source', $input)
            || array_key_exists('pack_id', $input);

        try {
            if ($hasStatus && $status === DictionaryService::STATUS_DISABLED && ! $otherChanges) {
                $item = $this->dictionaries->disableItem($tenantId, $dictCode, $itemCode);
            } else {
                $options = [];

                if (array_key_exists('sort', $input)) {
                    $options['sort'] = (int) $input['sort'];
                }

                if ($status !== null) {
                    $options['status'] = $status;
                }

                if (array_key_exists('source', $input)) {
                    $options['source'] = (string) $input['source'];
                }

                if (array_key_exists('pack_id', $input)) {
                    $options['packId'] = $this->nullableString($input['pack_id']);
                }

                $label = array_key_exists('item_label', $input)
                    ? (string) $input['item_label']
                    : $existing->item_label;

                $item = $this->dictionaries->upsertItem($tenantId, $dictCode, $itemCode, $label, $options);
            }
        } catch (DictionaryException $exception) {
            return $this->error($request, $exception);
        }

        return ApiResponse::success($request, $this->present($item));
    }

    public function destroy(Request $request, string $dictCode, string $itemCode): JsonResponse
    {
        [$user, $tenantId] = $this->authorizeTenant($request, 'admin:config:write', 'dictionary_item');
        $this->requireConfirmation($request);

        try {
            if ($this->permissions->can($user, 'admin:data:destroy', 'data')) {
                $this->dictionaries->deleteItem($tenantId, $dictCode, $itemCode);
                $mode = 'hard';
            } else {
                $this->dictionaries->disableItem($tenantId, $dictCode, $itemCode);
                $mode = 'soft';
            }
        } catch (DictionaryException $exception) {
            return $this->error($request, $exception);
        }

        return ApiResponse::success($request, ['deleted' => true, 'mode' => $mode, 'dict_code' => $dictCode, 'item_code' => $itemCode]);
    }

    /**
     * @return array<string, list<string>>
     */
    private function itemRules(bool $creating): array
    {
        return [
            'item_code' => $creating
                ? ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9][A-Za-z0-9_.-]{0,63}$/']
                : ['sometimes', 'string', 'max:64'],
            'item_label' => $creating
                ? ['required', 'string', 'max:128']
                : ['sometimes', 'string', 'max:128'],
            'sort' => ['sometimes', 'integer'],
            'status' => ['sometimes', 'string', 'in:enabled,disabled'],
            'enabled' => ['sometimes', 'boolean'],
            'source' => ['sometimes', 'string', 'in:base,pack,tenant_override'],
            'pack_id' => ['sometimes', 'nullable', 'string', 'max:32'],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function resolveStatus(array $input): ?string
    {
        if (array_key_exists('status', $input)) {
            return (string) $input['status'];
        }

        if (array_key_exists('enabled', $input)) {
            return $this->filterBool($input['enabled'])
                ? DictionaryService::STATUS_ENABLED
                : DictionaryService::STATUS_DISABLED;
        }

        return null;
    }

    private function error(Request $request, DictionaryException $exception): JsonResponse
    {
        $status = match ($exception->errorCode) {
            DictionaryException::ITEM_NOT_FOUND => 404,
            DictionaryException::ITEM_REFERENCED, DictionaryException::ITEM_PROTECTED => 409,
            default => 422,
        };

        return ApiResponse::error($request, $exception->errorCode, $exception->getMessage(), $status);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(DictionaryItem $item): array
    {
        return [
            'id' => $item->id,
            'dict_code' => $item->dict_code,
            'item_code' => $item->item_code,
            'item_label' => $item->item_label,
            'sort' => $item->sort,
            'status' => $item->status,
            'source' => $item->source,
            'pack_id' => $item->pack_id,
            'referenced_count' => $item->referenced_count,
            'updated_at' => $item->updated_at->toIso8601String(),
        ];
    }
}
