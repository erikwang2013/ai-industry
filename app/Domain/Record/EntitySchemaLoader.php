<?php

namespace App\Domain\Record;

use App\Domain\Pack\SqlNaming;
use App\Domain\Tenancy\SchemaManager;
use App\Models\PackRegistry;
use App\Models\SysTenant;
use App\Models\TenantPackBinding;
use Illuminate\Support\Facades\DB;

/**
 * Loads a tenant entity schema from the active B5 pack binding and the B4
 * manifest, validating every identifier and the physical tenant table.
 */
final class EntitySchemaLoader
{
    private const SYSTEM_COLUMNS = [
        'id', 'tenant_id', 'record_status', 'version',
        'created_at', 'created_by', 'updated_at', 'updated_by',
    ];

    private const FIELD_TYPES = [
        'string', 'text', 'integer', 'bigint', 'decimal', 'boolean',
        'date', 'datetime', 'enum', 'reference', 'attachment', 'json', 'computed',
    ];

    public function __construct(private readonly SchemaManager $schemas) {}

    public function load(int $tenantId, string $entityKey): EntitySchema
    {
        if ($tenantId <= 0) {
            throw new RecordException('TENANT_NOT_FOUND', 404, 'Tenant was not found.');
        }

        if (! SchemaManager::isValidIdentifier($entityKey)) {
            throw new RecordException('ENTITY_INVALID', 422, 'Entity key is invalid.');
        }

        [$binding, $entities] = $this->activeManifest($tenantId, false);

        $entity = null;

        foreach ($entities as $candidate) {
            if (is_array($candidate) && ($candidate['key'] ?? null) === $entityKey) {
                $entity = $candidate;

                break;
            }
        }

        if ($entity === null) {
            throw new RecordException('ENTITY_NOT_FOUND', 404, "Entity [{$entityKey}] is not defined for tenant [{$tenantId}].");
        }

        $table = $entity['table_name'] ?? $entityKey;
        $primaryKey = $entity['primary_key'] ?? $entity['pk'] ?? 'id';

        if (! is_string($table) || ! SchemaManager::isValidIdentifier($table)) {
            throw new RecordException('ENTITY_INVALID', 422, "Entity [{$entityKey}] has an invalid table name.");
        }

        if (! is_string($primaryKey) || ! SchemaManager::isValidColumnIdentifier($primaryKey)) {
            throw new RecordException('ENTITY_INVALID', 422, "Entity [{$entityKey}] has an invalid primary key.");
        }

        if (! is_array($entity['fields'] ?? null)) {
            throw new RecordException('ENTITY_INVALID', 422, "Entity [{$entityKey}] has no field definitions.");
        }

        $fields = [];

        foreach ($entity['fields'] as $definition) {
            if (! is_array($definition)) {
                throw new RecordException('ENTITY_INVALID', 422, "Entity [{$entityKey}] contains an invalid field definition.");
            }

            $key = $definition['key'] ?? null;
            $type = $definition['type'] ?? null;

            if (! is_string($key) || ! SchemaManager::isValidColumnIdentifier($key)) {
                throw new RecordException('ENTITY_INVALID', 422, "Entity [{$entityKey}] contains an invalid field name.");
            }

            if (in_array($key, self::SYSTEM_COLUMNS, true) || isset($fields[$key])) {
                throw new RecordException('ENTITY_INVALID', 422, "Entity [{$entityKey}] declares invalid or duplicate field [{$key}].");
            }

            if (! is_string($type) || ! in_array($type, self::FIELD_TYPES, true)) {
                throw new RecordException('ENTITY_INVALID', 422, "Entity [{$entityKey}] field [{$key}] has an invalid type.");
            }

            $fields[$key] = $definition;
        }

        $uniqueKeys = $this->uniqueKeys($entityKey, $entity, $fields);
        $schemaName = $this->schemas->tenantSchema($tenantId);
        $tableColumns = DB::select(
            'select column_name from information_schema.columns where table_schema = ? and table_name = ? order by ordinal_position',
            [$schemaName, SqlNaming::physicalTable($table)]
        );
        $columns = [];

        foreach ($tableColumns as $row) {
            if (isset($row->column_name) && is_string($row->column_name)) {
                $columns[] = $row->column_name;
            }
        }

        $requiredColumns = array_unique([...self::SYSTEM_COLUMNS, $primaryKey]);

        foreach ($requiredColumns as $required) {
            if (! in_array($required, $columns, true)) {
                throw new RecordException('ENTITY_TABLE_MISSING', 422, "Tenant table [{$schemaName}.{$table}] does not exist or lacks column [{$required}].");
            }
        }

        return new EntitySchema(
            $tenantId,
            $entityKey,
            $schemaName,
            $table,
            $primaryKey,
            $fields,
            $this->validations($entity['validations'] ?? null),
            $uniqueKeys,
            $columns,
            (string) $binding->pack_id,
            (string) $binding->pack_version,
        );
    }

    /**
     * Entity keys from the active pack binding (active or frozen tenant).
     *
     * @return list<string>
     */
    public function entityKeys(int $tenantId): array
    {
        if ($tenantId <= 0) {
            throw new RecordException('TENANT_NOT_FOUND', 404, 'Tenant was not found.');
        }

        [, $entities] = $this->activeManifest($tenantId, true);
        $keys = [];

        foreach ($entities as $candidate) {
            if (is_array($candidate) && is_string($candidate['key'] ?? null) && $candidate['key'] !== '') {
                $keys[] = $candidate['key'];
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * @return array{0: TenantPackBinding, 1: array<mixed>}
     */
    private function activeManifest(int $tenantId, bool $allowFrozen): array
    {
        $tenant = SysTenant::query()->find($tenantId);

        if (! $tenant instanceof SysTenant) {
            throw new RecordException('TENANT_NOT_FOUND', 404, "Tenant [{$tenantId}] was not found.");
        }

        if ($tenant->status === 'terminated') {
            throw new RecordException('TENANT_TERMINATED', 403, "Tenant [{$tenantId}] is terminated.");
        }

        if ($tenant->status === 'frozen' && ! $allowFrozen) {
            throw new RecordException('TENANT_FROZEN', 423, "Tenant [{$tenantId}] is frozen.");
        }

        $allowed = $allowFrozen ? ['active', 'frozen'] : ['active'];

        if (! in_array($tenant->status, $allowed, true)) {
            throw new RecordException('TENANT_INACTIVE', 403, "Tenant [{$tenantId}] is not active.");
        }

        $binding = TenantPackBinding::query()
            ->where('tenant_id', $tenantId)
            ->where('binding_status', 'active')
            ->orderByDesc('id')
            ->first();

        if (! $binding instanceof TenantPackBinding) {
            throw new RecordException('PACK_BINDING_MISSING', 422, "Tenant [{$tenantId}] has no active pack binding.");
        }

        $registry = PackRegistry::query()
            ->where('pack_id', $binding->pack_id)
            ->where('version', $binding->pack_version)
            ->first();

        $manifest = $registry instanceof PackRegistry ? $registry->manifest : null;
        $entities = is_array($manifest) ? ($manifest['files']['entities']['entities'] ?? $manifest['entities'] ?? null) : null;

        if (! is_array($entities)) {
            throw new RecordException('PACK_REGISTRY_MISSING', 422, "Pack [{$binding->pack_id}@{$binding->pack_version}] has no entity manifest.");
        }

        return [$binding, $entities];
    }

    /**
     * @param  array<string, mixed>  $entity
     * @param  array<string, array<string, mixed>>  $fields
     * @return list<list<string>>
     */
    private function uniqueKeys(string $entityKey, array $entity, array $fields): array
    {
        $groups = [];
        $seen = [];

        foreach ($fields as $key => $field) {
            if (($field['unique'] ?? false) === true) {
                $this->addUniqueGroup($entityKey, [$key], $fields, $groups, $seen);
            }
        }

        $rawKeys = $entity['unique_keys'] ?? [];

        if (is_array($rawKeys)) {
            foreach ($rawKeys as $raw) {
                $columns = is_array($raw) && ! array_is_list($raw) ? ($raw['columns'] ?? null) : $raw;

                if (! is_array($columns) || ! array_is_list($columns) || $columns === []) {
                    throw new RecordException('ENTITY_INVALID', 422, "Entity [{$entityKey}] has an invalid unique_keys entry.");
                }

                $group = [];

                foreach ($columns as $column) {
                    if (! is_string($column) || ! isset($fields[$column])) {
                        throw new RecordException('ENTITY_INVALID', 422, "Entity [{$entityKey}] unique key references an unknown field.");
                    }

                    $group[] = $column;
                }

                $this->addUniqueGroup($entityKey, $group, $fields, $groups, $seen);
            }
        }

        return $groups;
    }

    /**
     * @param  list<string>  $columns
     * @param  array<string, array<string, mixed>>  $fields
     * @param  list<list<string>>  $groups
     * @param  array<string, true>  $seen
     */
    private function addUniqueGroup(string $entityKey, array $columns, array $fields, array &$groups, array &$seen): void
    {
        foreach ($columns as $column) {
            if (($fields[$column]['type'] ?? null) === 'computed') {
                throw new RecordException('ENTITY_INVALID', 422, "Entity [{$entityKey}] unique key references computed field [{$column}].");
            }
        }

        $sorted = $columns;
        sort($sorted);
        $signature = implode(',', $sorted);

        if (isset($seen[$signature])) {
            return;
        }

        $seen[$signature] = true;
        $groups[] = $columns;
    }

    /**
     * @return list<array{rule: string, expr: string|null}>
     */
    private function validations(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $result = [];

        foreach ($raw as $entry) {
            if (is_string($entry) && trim($entry) !== '') {
                $result[] = ['rule' => trim($entry), 'expr' => trim($entry)];

                continue;
            }

            if (! is_array($entry)) {
                continue;
            }

            $rule = $entry['rule'] ?? null;
            $expr = $entry['expr'] ?? null;

            if (is_string($rule) && trim($rule) !== '') {
                $result[] = [
                    'rule' => trim($rule),
                    'expr' => is_string($expr) && trim($expr) !== '' ? trim($expr) : null,
                ];
            }
        }

        return $result;
    }
}
