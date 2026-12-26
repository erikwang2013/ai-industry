<?php

namespace App\Domain\Pack;

use App\Models\DictionaryItem;
use App\Models\PackInstalledAsset;
use App\Models\PackInstalledDefinition;
use App\Models\SysConfig;
use App\Models\SysRole;
use App\Models\SysTenant;
use App\Models\TenantPackBinding;
use App\Models\TenantPackOverride;
use Illuminate\Support\Carbon;

/**
 * Captures and restores core pack metadata (tenant/binding/assets/definitions,
 * roles, dictionaries, configs, overrides) for pack snapshots.
 */
final class PackSnapshotMetadataStore
{
    /**
     * @return array{
     *     bindings: list<array<string, mixed>>,
     *     assets: list<array<string, mixed>>,
     *     definitions: list<array<string, mixed>>,
     *     roles: list<array<string, mixed>>,
     *     dictionaries: list<array<string, mixed>>,
     *     configs: list<array<string, mixed>>,
     *     overrides: list<array<string, mixed>>
     * }
     */
    public function capture(int $tenantId): array
    {
        return [
            'bindings' => $this->bindings($tenantId),
            'assets' => $this->assets($tenantId),
            'definitions' => $this->definitions($tenantId),
            'roles' => $this->roles($tenantId),
            'dictionaries' => $this->dictionaries($tenantId),
            'configs' => $this->configs($tenantId),
            'overrides' => $this->overrides($tenantId),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function restore(int $tenantId, array $data): void
    {
        $tenant = SysTenant::query()->whereKey($tenantId)->lockForUpdate()->first();

        if (! $tenant instanceof SysTenant) {
            throw new PackInstallException(PackInstallException::PACK_NOT_FOUND, "Tenant [{$tenantId}] was not found.", 404);
        }

        $snapshotTenant = is_array($data['tenant'] ?? null) ? $data['tenant'] : [];

        if (is_string($snapshotTenant['status'] ?? null)) {
            $tenant->status = $snapshotTenant['status'];
        }
        $tenant->current_pack_id = is_string($snapshotTenant['current_pack_id'] ?? null) ? $snapshotTenant['current_pack_id'] : null;
        $tenant->current_pack_version = is_string($snapshotTenant['current_pack_version'] ?? null) ? $snapshotTenant['current_pack_version'] : null;
        $tenant->save();

        $bindings = $this->rows($data['bindings'] ?? []);
        $bindingIds = [];

        foreach ($bindings as $item) {
            if (is_int($item['id'] ?? null)) {
                $bindingIds[] = $item['id'];
            }
        }
        $deleteBindings = TenantPackBinding::query()->where('tenant_id', $tenantId);
        if ($bindingIds !== []) {
            $deleteBindings->whereNotIn('id', $bindingIds);
        }
        $deleteBindings->delete();

        foreach ($bindings as $item) {
            $attributes = [
                'pack_id' => $this->str($item, 'pack_id'),
                'pack_version' => $this->str($item, 'pack_version'),
                'binding_status' => $this->str($item, 'binding_status'),
                'schema_name' => $this->str($item, 'schema_name'),
                'config_snapshot' => is_array($item['config_snapshot'] ?? null) ? $item['config_snapshot'] : [],
                'installed_at' => $this->date($item['installed_at'] ?? null),
                'activated_at' => $this->date($item['activated_at'] ?? null),
                'archived_at' => $this->date($item['archived_at'] ?? null),
            ];
            $binding = is_int($item['id'] ?? null)
                ? TenantPackBinding::query()->where('tenant_id', $tenantId)->whereKey($item['id'])->first()
                : null;
            $row = $binding instanceof TenantPackBinding ? $binding : new TenantPackBinding;
            $row->fill($attributes + ['tenant_id' => $tenantId]);
            $row->save();
        }

        PackInstalledAsset::query()->where('tenant_id', $tenantId)->delete();
        foreach ($this->rows($data['assets'] ?? []) as $item) {
            PackInstalledAsset::create([
                'tenant_id' => $tenantId,
                'pack_id' => $this->str($item, 'pack_id'),
                'pack_version' => $this->str($item, 'pack_version'),
                'asset_type' => $this->str($item, 'asset_type'),
                'asset_key' => $this->str($item, 'asset_key'),
                'schema_name' => is_string($item['schema_name'] ?? null) ? $item['schema_name'] : null,
                'checksum' => $this->str($item, 'checksum'),
                'meta' => is_array($item['meta'] ?? null) ? $item['meta'] : [],
            ]);
        }

        PackInstalledDefinition::query()->where('tenant_id', $tenantId)->delete();
        foreach ($this->rows($data['definitions'] ?? []) as $item) {
            PackInstalledDefinition::create([
                'tenant_id' => $tenantId,
                'pack_id' => $this->str($item, 'pack_id'),
                'pack_version' => $this->str($item, 'pack_version'),
                'def_type' => $this->str($item, 'def_type'),
                'code' => $this->str($item, 'code'),
                'body_json' => is_array($item['body_json'] ?? null) ? $item['body_json'] : [],
                'checksum' => $this->str($item, 'checksum'),
            ]);
        }

        $roleCodes = [];
        foreach ($this->rows($data['roles'] ?? []) as $item) {
            $code = $this->str($item, 'role_code');
            $roleCodes[] = $code;
            $role = SysRole::query()->where('tenant_id', $tenantId)->where('role_code', $code)->first();
            $row = $role instanceof SysRole ? $role : new SysRole;
            $row->fill([
                'tenant_id' => $tenantId,
                'role_code' => $code,
                'name' => $this->str($item, 'name'),
                'archetype' => $this->str($item, 'archetype'),
                'pack_id' => is_string($item['pack_id'] ?? null) ? $item['pack_id'] : null,
                'pack_version' => is_string($item['pack_version'] ?? null) ? $item['pack_version'] : null,
                'permissions' => is_array($item['permissions'] ?? null) ? $item['permissions'] : [],
                'data_scope' => is_array($item['data_scope'] ?? null) ? $item['data_scope'] : [],
                'dynamic_rules' => is_array($item['dynamic_rules'] ?? null) ? $item['dynamic_rules'] : null,
                'is_readonly' => ($item['is_readonly'] ?? false) === true,
                'enabled' => ($item['enabled'] ?? true) === true,
            ]);
            $row->save();
        }
        $deleteRoles = SysRole::query()->where('tenant_id', $tenantId);
        if ($roleCodes !== []) {
            $deleteRoles->whereNotIn('role_code', $roleCodes);
        }
        $deleteRoles->delete();

        DictionaryItem::query()->where('tenant_id', $tenantId)->delete();
        foreach ($this->rows($data['dictionaries'] ?? []) as $item) {
            DictionaryItem::create([
                'tenant_id' => $tenantId,
                'dict_code' => $this->str($item, 'dict_code'),
                'item_code' => $this->str($item, 'item_code'),
                'item_label' => $this->str($item, 'item_label'),
                'sort' => (int) ($item['sort'] ?? 0),
                'status' => $this->str($item, 'status'),
                'source' => $this->str($item, 'source'),
                'pack_id' => is_string($item['pack_id'] ?? null) ? $item['pack_id'] : null,
                'referenced_count' => (int) ($item['referenced_count'] ?? 0),
            ]);
        }

        SysConfig::query()->where('tenant_id', $tenantId)->delete();
        foreach ($this->rows($data['configs'] ?? []) as $item) {
            SysConfig::create([
                'tenant_id' => $tenantId,
                'scope' => $this->str($item, 'scope'),
                'pack_id' => is_string($item['pack_id'] ?? null) ? $item['pack_id'] : null,
                'config_key' => $this->str($item, 'config_key'),
                'value_json' => is_array($item['value_json'] ?? null) ? $item['value_json'] : [],
                'description' => is_string($item['description'] ?? null) ? $item['description'] : null,
                'version' => (int) ($item['version'] ?? 1),
                'effective_at' => $this->date($item['effective_at'] ?? null),
                'updated_by' => (int) ($item['updated_by'] ?? 0),
            ]);
        }

        TenantPackOverride::query()->where('tenant_id', $tenantId)->delete();
        foreach ($this->rows($data['overrides'] ?? []) as $item) {
            TenantPackOverride::create([
                'tenant_id' => $tenantId,
                'pack_id' => $this->str($item, 'pack_id'),
                'override_type' => $this->str($item, 'override_type'),
                'target_ref' => $this->str($item, 'target_ref'),
                'override_json' => is_array($item['override_json'] ?? null) ? $item['override_json'] : [],
                'version' => (int) ($item['version'] ?? 1),
                'status' => $this->str($item, 'status'),
                'approved_by' => is_int($item['approved_by'] ?? null) ? $item['approved_by'] : null,
                'effective_at' => $this->date($item['effective_at'] ?? null),
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function summary(int $tenantId): array
    {
        $tenant = SysTenant::query()->find($tenantId);
        $binding = TenantPackBinding::query()->where('tenant_id', $tenantId)->orderByDesc('id')->first();

        return [
            'tenant_status' => $tenant?->status,
            'current_pack_id' => $tenant?->current_pack_id,
            'current_pack_version' => $tenant?->current_pack_version,
            'binding_status' => $binding?->binding_status,
            'pack_id' => $binding?->pack_id,
            'pack_version' => $binding?->pack_version,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function bindings(int $tenantId): array
    {
        return TenantPackBinding::query()->where('tenant_id', $tenantId)->orderBy('id')->get()
            ->map(fn (TenantPackBinding $row): array => [
                'id' => $row->id,
                'pack_id' => $row->pack_id,
                'pack_version' => $row->pack_version,
                'binding_status' => $row->binding_status,
                'schema_name' => $row->schema_name,
                'config_snapshot' => $row->config_snapshot ?? [],
                'installed_at' => $row->installed_at?->toIso8601String(),
                'activated_at' => $row->activated_at?->toIso8601String(),
                'archived_at' => $row->archived_at?->toIso8601String(),
            ])->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function assets(int $tenantId): array
    {
        return PackInstalledAsset::query()->where('tenant_id', $tenantId)->orderBy('id')->get()
            ->map(fn (PackInstalledAsset $row): array => [
                'pack_id' => $row->pack_id,
                'pack_version' => $row->pack_version,
                'asset_type' => $row->asset_type,
                'asset_key' => $row->asset_key,
                'schema_name' => $row->schema_name,
                'checksum' => $row->checksum,
                'meta' => $row->meta ?? [],
            ])->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function definitions(int $tenantId): array
    {
        return PackInstalledDefinition::query()->where('tenant_id', $tenantId)->orderBy('id')->get()
            ->map(fn (PackInstalledDefinition $row): array => [
                'pack_id' => $row->pack_id,
                'pack_version' => $row->pack_version,
                'def_type' => $row->def_type,
                'code' => $row->code,
                'body_json' => $row->body_json,
                'checksum' => $row->checksum,
            ])->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function roles(int $tenantId): array
    {
        return SysRole::query()->where('tenant_id', $tenantId)->orderBy('id')->get()
            ->map(fn (SysRole $row): array => [
                'role_code' => $row->role_code,
                'name' => $row->name,
                'archetype' => $row->archetype,
                'pack_id' => $row->pack_id,
                'pack_version' => $row->pack_version,
                'permissions' => $row->permissions ?? [],
                'data_scope' => $row->data_scope ?? [],
                'dynamic_rules' => $row->dynamic_rules,
                'is_readonly' => (bool) $row->is_readonly,
                'enabled' => (bool) $row->enabled,
            ])->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function dictionaries(int $tenantId): array
    {
        return DictionaryItem::query()->where('tenant_id', $tenantId)->orderBy('id')->get()
            ->map(fn (DictionaryItem $row): array => [
                'dict_code' => $row->dict_code,
                'item_code' => $row->item_code,
                'item_label' => $row->item_label,
                'sort' => $row->sort,
                'status' => $row->status,
                'source' => $row->source,
                'pack_id' => $row->pack_id,
                'referenced_count' => $row->referenced_count,
            ])->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function configs(int $tenantId): array
    {
        return SysConfig::query()->where('tenant_id', $tenantId)->orderBy('id')->get()
            ->map(fn (SysConfig $row): array => [
                'scope' => $row->scope,
                'pack_id' => $row->pack_id,
                'config_key' => $row->config_key,
                'value_json' => $row->value_json,
                'description' => $row->description,
                'version' => $row->version,
                'effective_at' => $row->effective_at?->toIso8601String(),
                'updated_by' => $row->updated_by,
            ])->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function overrides(int $tenantId): array
    {
        return TenantPackOverride::query()->where('tenant_id', $tenantId)->orderBy('id')->get()
            ->map(fn (TenantPackOverride $row): array => [
                'pack_id' => $row->pack_id,
                'override_type' => $row->override_type,
                'target_ref' => $row->target_ref,
                'override_json' => $row->override_json,
                'version' => $row->version,
                'status' => $row->status,
                'approved_by' => $row->approved_by,
                'effective_at' => $row->effective_at?->toIso8601String(),
            ])->all();
    }

    /**
     * @return list<array<mixed>>
     */
    private function rows(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $rows = [];

        foreach ($value as $item) {
            if (is_array($item)) {
                $rows[] = $item;
            }
        }

        return $rows;
    }

    /**
     * @param  array<mixed>  $row
     */
    private function str(array $row, string $key): string
    {
        $value = $row[$key] ?? null;

        if (! is_string($value)) {
            throw new PackInstallException(PackInstallException::PACK_SNAPSHOT_INVALID, 'Snapshot payload is invalid.', 422);
        }

        return $value;
    }

    private function date(mixed $value): ?Carbon
    {
        return is_string($value) && $value !== '' ? Carbon::parse($value) : null;
    }
}
