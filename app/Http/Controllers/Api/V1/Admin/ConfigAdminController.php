<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domain\Auth\Rbac\PermissionService;
use App\Domain\Config\ConfigService;
use App\Domain\Config\ConfigValidationException;
use App\Domain\Llm\LlmSecretCipher;
use App\Http\Responses\ApiResponse;
use App\Models\SysConfig;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

class ConfigAdminController extends AdminController
{
    public function __construct(
        private readonly ConfigService $configs,
        private readonly LlmSecretCipher $cipher,
        PermissionService $permissions,
    ) {
        parent::__construct($permissions);
    }

    public function index(Request $request): JsonResponse
    {
        [, $tenantId] = $this->authorizeTenant($request, 'admin:config:read', 'config');

        $input = $request->validate([
            'scope' => ['sometimes', 'nullable', 'string', 'in:tenant,pack'],
            'pack_id' => ['sometimes', 'nullable', 'string', 'max:32'],
            'prefix' => ['sometimes', 'nullable', 'string', 'max:128'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'page_size' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $page = is_numeric($input['page'] ?? null) ? (int) $input['page'] : 1;
        $pageSize = is_numeric($input['page_size'] ?? null) ? (int) $input['page_size'] : 20;

        $query = SysConfig::query()->where('tenant_id', $tenantId);
        $scope = $this->nullableString($input['scope'] ?? null);
        $packId = $this->nullableString($input['pack_id'] ?? null);
        $prefix = $this->nullableString($input['prefix'] ?? null);

        if ($scope !== null) {
            $query->where('scope', $scope);
        }

        if ($packId !== null) {
            $query->where('pack_id', $packId);
        }

        if ($prefix !== null) {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $prefix);
            $query->where('config_key', 'like', $escaped.'%');
        }

        $total = (clone $query)->count();
        $rows = $query->orderBy('config_key')
            ->orderBy('scope')
            ->orderBy('pack_id')
            ->orderBy('id')
            ->forPage($page, $pageSize)
            ->get();

        return ApiResponse::success($request, [
            'items' => array_map(fn (SysConfig $row): array => $this->present($row), $rows->all()),
            'total' => $total,
            'page' => $page,
            'page_size' => $pageSize,
        ]);
    }

    public function show(Request $request, string $key): JsonResponse
    {
        [, $tenantId] = $this->authorizeTenant($request, 'admin:config:read', 'config');

        $input = $request->validate([
            'scope' => ['sometimes', 'nullable', 'string', 'in:tenant,pack'],
            'pack_id' => ['sometimes', 'nullable', 'string', 'max:32'],
        ]);

        $scope = $this->nullableString($input['scope'] ?? null);
        $packId = $this->nullableString($input['pack_id'] ?? null);

        if ($scope !== null) {
            if ($scope === ConfigService::SCOPE_PACK && $packId === null) {
                return ApiResponse::error($request, 'VALIDATION_FAILED', 'pack_id is required when scope is pack.', 422, [
                    'pack_id' => ['pack_id is required when scope is pack.'],
                ]);
            }

            $query = SysConfig::query()
                ->where('tenant_id', $tenantId)
                ->where('config_key', $key)
                ->where('scope', $scope);

            if ($scope === ConfigService::SCOPE_PACK) {
                $query->where('pack_id', $packId);
            } else {
                $query->whereNull('pack_id');
            }

            $this->effective($query);
            $row = $query->first();
        } else {
            $row = $this->configs->find($tenantId, $key, $packId);
        }

        if (! $row instanceof SysConfig) {
            return ApiResponse::error($request, 'NOT_FOUND', "Config [{$key}] was not found.", 404);
        }

        return ApiResponse::success($request, $this->present($row));
    }

    public function update(Request $request, string $key): JsonResponse
    {
        [$user, $tenantId] = $this->authorizeTenant($request, 'admin:config:write', 'config');

        if (str_starts_with($key, 'llm.')) {
            return ApiResponse::error(
                $request,
                ConfigValidationException::ERROR_CODE,
                'LLM configuration keys must be managed through /api/v1/admin/llm/config.',
                422,
            );
        }

        $input = $request->validate([
            'scope' => ['sometimes', 'nullable', 'string', 'in:tenant,pack'],
            'pack_id' => ['sometimes', 'nullable', 'string', 'max:32'],
            'value' => ['required'],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'effective_at' => ['sometimes', 'nullable', 'date'],
        ]);

        $packId = $this->nullableString($input['pack_id'] ?? null);
        $scope = $this->nullableString($input['scope'] ?? null)
            ?? ($packId !== null ? ConfigService::SCOPE_PACK : ConfigService::SCOPE_TENANT);
        $description = $this->nullableString($input['description'] ?? null);
        $effectiveAt = $this->nullableString($input['effective_at'] ?? null);

        try {
            $row = $this->configs->set(
                $tenantId,
                $scope,
                $scope === ConfigService::SCOPE_TENANT ? ($input['pack_id'] ?? null) : $packId,
                $key,
                $input['value'],
                (int) $user->id,
                $description,
                $effectiveAt,
            );
        } catch (ConfigValidationException $exception) {
            return ApiResponse::error($request, $exception->errorCode, $exception->getMessage(), 422);
        }

        return ApiResponse::success($request, $this->present($row));
    }

    /**
     * @param  Builder<SysConfig>  $query
     */
    private function effective(Builder $query): void
    {
        $query->where(function (Builder $builder): void {
            $builder->whereNull('effective_at')->orWhere('effective_at', '<=', now());
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function present(SysConfig $row): array
    {
        return [
            'id' => $row->id,
            'key' => $row->config_key,
            'scope' => $row->scope,
            'pack_id' => $row->pack_id,
            'value' => $this->maskValue($row->config_key, $row->value_json),
            'description' => $row->description,
            'version' => $row->version,
            'effective_at' => $row->effective_at?->toIso8601String(),
            'updated_at' => $row->updated_at->toIso8601String(),
        ];
    }

    private function maskValue(string $key, mixed $value): mixed
    {
        if ($key === 'llm.providers' && is_array($value)) {
            return $this->maskLlmProviders($value);
        }

        return $this->redactSensitive($value);
    }

    /**
     * @param  array<mixed>  $providers
     * @return array<string, mixed>
     */
    private function maskLlmProviders(array $providers): array
    {
        $masked = [];

        foreach ($providers as $id => $entry) {
            if (! is_string($id) || ! is_array($entry)) {
                continue;
            }

            $storedKey = is_string($entry['api_key'] ?? null) ? $entry['api_key'] : '';
            $hint = null;

            if ($storedKey !== '') {
                $plain = null;

                try {
                    $plain = LlmSecretCipher::isEncrypted($storedKey) ? $this->cipher->decrypt($storedKey) : null;
                } catch (Throwable) {
                    $plain = null;
                }

                $hint = is_string($plain) && $plain !== ''
                    ? (strlen($plain) > 4 ? '****'.substr($plain, -4) : '****')
                    : '****';
            }

            $masked[$id] = [
                'protocol' => $entry['protocol'] ?? null,
                'base_url' => $entry['base_url'] ?? null,
                'model' => $entry['model'] ?? null,
                'enabled' => (bool) ($entry['enabled'] ?? true),
                'has_api_key' => $storedKey !== '',
                'api_key_masked' => $hint,
            ];
        }

        return $masked;
    }

    private function redactSensitive(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $redacted = [];

        foreach ($value as $key => $item) {
            if (is_string($key) && $this->isSensitiveKey($key)) {
                $redacted[$key] = '[REDACTED]';

                continue;
            }

            $redacted[$key] = $this->redactSensitive($item);
        }

        return $redacted;
    }

    private function isSensitiveKey(string $key): bool
    {
        $normalized = $this->normalizeKey($key);
        $configured = config('audit.redact_keys', []);

        if (! is_array($configured)) {
            return false;
        }

        foreach ($configured as $sensitive) {
            if (! is_string($sensitive)) {
                continue;
            }

            $needle = $this->normalizeKey($sensitive);

            if ($needle !== '' && str_contains($normalized, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function normalizeKey(string $key): string
    {
        return strtolower(preg_replace('/[^A-Za-z0-9]+/', '', $key) ?? $key);
    }
}
