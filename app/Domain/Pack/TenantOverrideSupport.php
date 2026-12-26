<?php

namespace App\Domain\Pack;

use App\Domain\Audit\OperationLogger;
use App\Domain\Config\DictionaryService;
use App\Models\DictionaryItem;
use App\Models\PackInstalledAsset;
use App\Models\PackInstalledDefinition;
use App\Models\PackRegistry;
use App\Models\SysTenant;
use App\Models\TenantPackBinding;
use App\Models\TenantPackOverride;

/**
 * Shared validation, lookup and audit helpers for tenant override operations.
 */
final class TenantOverrideSupport
{
    public function __construct(
        private readonly TenantOverrideValidator $validator,
        private readonly OperationLogger $logger,
    ) {}

    /**
     * @return array{binding: TenantPackBinding, manifest: PackManifest}
     */
    public function bindingContext(int $tenantId, bool $lock): array
    {
        $binding = $this->binding($tenantId, $lock);
        $registry = PackRegistry::query()
            ->where('pack_id', $binding->pack_id)
            ->where('version', $binding->pack_version)
            ->first();
        if (! $registry instanceof PackRegistry) {
            throw new PackInstallException(
                PackInstallException::PACK_UPGRADE_NOT_ALLOWED,
                "Installed pack manifest for tenant [{$tenantId}] was not found.",
                422,
            );
        }

        return ['binding' => $binding, 'manifest' => PackManifestHydrator::hydrate($registry)];
    }

    public function binding(int $tenantId, bool $lock): TenantPackBinding
    {
        $tenant = SysTenant::query()->find($tenantId);
        if (! $tenant instanceof SysTenant) {
            throw new PackInstallException(PackInstallException::PACK_NOT_FOUND, "Tenant [{$tenantId}] was not found.", 404);
        }
        $query = TenantPackBinding::query()->where('tenant_id', $tenantId)->orderByDesc('id');
        if ($lock) {
            $query->lockForUpdate();
        }
        $binding = $query->first();
        if (! $binding instanceof TenantPackBinding
            || ! in_array($binding->binding_status, ['installing', 'active', 'frozen'], true)) {
            throw new PackInstallException(
                PackInstallException::PACK_UPGRADE_NOT_ALLOWED,
                "Tenant [{$tenantId}] has no active pack binding.",
                422,
            );
        }

        return $binding;
    }

    public function lockedOverride(int $tenantId, int $overrideId): TenantPackOverride
    {
        $row = TenantPackOverride::query()
            ->where('tenant_id', $tenantId)
            ->whereKey($overrideId)
            ->lockForUpdate()
            ->first();
        if (! $row instanceof TenantPackOverride) {
            throw new PackInstallException(
                PackInstallException::PACK_OVERRIDE_NOT_FOUND,
                "Tenant override [{$overrideId}] was not found.",
                404,
            );
        }

        return $row;
    }

    /**
     * @param  list<string>  $allowed
     */
    public function assertStatus(TenantPackOverride $row, array $allowed, string $verb): void
    {
        if (! in_array($row->status, $allowed, true)) {
            throw new PackInstallException(
                PackInstallException::PACK_OVERRIDE_CONFLICT,
                "Override [{$row->id}] in status [{$row->status}] cannot be {$verb}.",
                409,
            );
        }
    }

    /**
     * @param  array<mixed>  $payload
     */
    public function validateOrFail(
        string $type,
        string $targetRef,
        array $payload,
        TenantPackBinding $binding,
        PackManifest $manifest,
        bool $installed,
    ): void {
        $issues = $this->validator->validate($type, $targetRef, $payload, $manifest);
        if ($issues === [] && $installed) {
            $issue = $this->installedIssue((int) $binding->tenant_id, $type, $targetRef, $binding);
            if ($issue !== null) {
                $issues[] = $issue;
            }
        }
        if ($issues !== []) {
            throw $this->forbidden($issues);
        }
    }

    public function assertEnumItemsAvailable(int $tenantId, TenantPackOverride $row): void
    {
        if ($row->override_type !== 'enum') {
            return;
        }
        $items = $row->override_json['add_items'] ?? null;
        if (! is_array($items)) {
            return;
        }
        foreach ($items as $item) {
            if (! is_array($item) || ! is_string($item['code'] ?? null)) {
                continue;
            }
            $existing = DictionaryItem::query()
                ->where('tenant_id', $tenantId)
                ->where('dict_code', $row->target_ref)
                ->where('item_code', $item['code'])
                ->first();
            if ($existing !== null
                && ! ($existing->source === DictionaryService::SOURCE_TENANT_OVERRIDE
                    && $existing->status === DictionaryService::STATUS_DISABLED)) {
                throw new PackInstallException(
                    PackInstallException::PACK_OVERRIDE_CONFLICT,
                    "Enum item [{$row->target_ref}.{$item['code']}] already exists for tenant [{$tenantId}].",
                    409,
                );
            }
        }
    }

    /**
     * @param  list<string>  $issues
     */
    public function forbidden(array $issues): PackInstallException
    {
        return new PackInstallException(
            PackInstallException::PACK_OVERRIDE_FORBIDDEN,
            'Tenant override is not allowed: '.($issues[0] ?? 'invalid payload'),
            422,
            $issues,
        );
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    public function audit(
        string $action,
        TenantPackOverride $row,
        ?array $before,
        ?array $after,
        TenantPackBinding $binding,
        int $tenantId,
        ?int $actorId,
    ): void {
        $this->auditRaw($action, (string) $row->id, $before, $after, $binding, $tenantId, $actorId);
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    public function auditRaw(
        string $action,
        string $objectId,
        ?array $before,
        ?array $after,
        TenantPackBinding $binding,
        int $tenantId,
        ?int $actorId,
    ): void {
        $overrides = [
            'tenant_id' => $tenantId,
            'pack_id' => $binding->pack_id,
            'pack_version' => $binding->pack_version,
        ];
        if ($actorId !== null && $actorId > 0) {
            $overrides['actor_type'] = 'human';
            $overrides['actor_id'] = $actorId;
        }
        $this->logger->log(
            action: $action,
            objectType: 'tenant_pack_override',
            objectId: $objectId,
            before: $before,
            after: $after,
            overrides: $overrides,
        );
    }

    private function installedIssue(int $tenantId, string $type, string $targetRef, TenantPackBinding $binding): ?string
    {
        if ($type === 'field') {
            $entity = explode('.', $targetRef, 2)[0];
            $asset = PackInstalledAsset::query()
                ->where('tenant_id', $tenantId)
                ->where('pack_id', $binding->pack_id)
                ->where('asset_type', 'table')
                ->where('asset_key', SqlNaming::physicalTable($entity))
                ->exists();

            return $asset ? null : "Target [field:{$targetRef}] is not installed.";
        }
        if ($type === 'enum') {
            $asset = PackInstalledAsset::query()
                ->where('tenant_id', $tenantId)
                ->where('pack_id', $binding->pack_id)
                ->where('asset_type', 'dictionary')
                ->where('asset_key', $targetRef)
                ->exists();

            return $asset ? null : "Target [enum:{$targetRef}] is not installed.";
        }
        if (in_array($type, ['form', 'automation', 'agent', 'dashboard'], true)) {
            $code = explode('.', $targetRef, 2)[0];
            $definition = PackInstalledDefinition::query()
                ->where('tenant_id', $tenantId)
                ->where('pack_id', $binding->pack_id)
                ->where('def_type', $type)
                ->where('code', $code)
                ->exists();

            return $definition ? null : "Target [{$type}:{$code}] is not installed.";
        }

        return null;
    }
}
