<?php

namespace App\Filament\Support;

use App\Domain\Auth\Rbac\PermissionService;
use App\Domain\Pack\PackI18n;
use App\Domain\Record\EntitySchemaLoader;
use App\Domain\Record\RecordException;
use App\Models\PackInstalledDefinition;
use App\Models\SysUser;

/**
 * Lists tenant entities and forms visible to an admin user. Entity reads are
 * filtered by the same RBAC permission names QueryService/RecordService use.
 */
final class EntityCatalog
{
    public function __construct(
        private readonly EntitySchemaLoader $schemas,
        private readonly PermissionService $permissions,
    ) {}

    /**
     * @return list<string>
     */
    public function readableKeys(SysUser $user, int $tenantId): array
    {
        // QueryService/RecordService require the actor's tenant to match the data tenant.
        if ((int) $user->tenant_id !== $tenantId) {
            return [];
        }

        try {
            $keys = $this->schemas->entityKeys($tenantId);
        } catch (RecordException) {
            return [];
        }

        return array_values(array_filter(
            $keys,
            fn (string $key): bool => $this->can($user, $key, 'read'),
        ));
    }

    public function can(SysUser $user, string $entityKey, string $verb): bool
    {
        return $this->permissions->can(
            $user,
            "entity:{$entityKey}:{$verb}",
            $entityKey,
            null,
            ['entity' => $entityKey, 'kind' => 'entity'],
        );
    }

    /**
     * Installed form definition codes bound to one entity, in code order.
     *
     * @return list<string>
     */
    public function formCodes(int $tenantId, string $entityKey): array
    {
        $codes = [];

        $definitions = PackInstalledDefinition::query()
            ->where('tenant_id', $tenantId)
            ->where('def_type', 'form')
            ->orderBy('code')
            ->get();

        foreach ($definitions as $definition) {
            $body = $definition->body_json;

            if (($body['entity'] ?? null) === $entityKey) {
                $codes[] = (string) $definition->code;
            }
        }

        return array_values(array_unique($codes));
    }

    /**
     * Human label for an entity field: manifest label, else the field key.
     *
     * @param  array<string, mixed>  $definition
     */
    public static function fieldLabel(string $key, array $definition): string
    {
        return is_string($definition['label'] ?? null) && $definition['label'] !== ''
            ? (string) PackI18n::t($definition['label'])
            : $key;
    }
}
