<?php

namespace App\Domain\Flow;

use App\Domain\Pack\SqlNaming;
use App\Domain\Tenancy\EntityRegistry;
use App\Domain\Tenancy\SchemaManager;
use App\Models\PackRegistry;
use App\Models\TenantPackBinding;
use Illuminate\Support\Facades\DB;

/**
 * Resolves a tenant business table: EntityRegistry first, then the active
 * TenantPackBinding + PackRegistry manifest (files.entities.entities), then
 * the entity key used directly as the table name. Identifiers are validated
 * and the actual table columns are read from information_schema.
 *
 * @phpstan-import-type TableInfo from StateMachine
 */
final class EntityTableResolver
{
    private const ACTIVE_BINDING_STATUSES = ['installing', 'active', 'frozen', 'switching'];

    public function __construct(
        private readonly SchemaManager $schemas,
        private readonly EntityRegistry $entities,
    ) {}

    /**
     * @return TableInfo
     */
    public function resolve(int $tenantId, string $entityKey, string $action): array
    {
        $schema = $this->schemas->tenantSchema($tenantId);
        $entityColumns = null;

        if ($this->entities->has($entityKey)) {
            $entity = $this->entities->get($entityKey);
            $table = $entity->table;
            $entityColumns = $entity->columns;
        } else {
            $table = $this->lookupManifestTable($tenantId, $entityKey) ?? $entityKey;
        }

        SchemaManager::assertIdentifier($table, 'entity table');

        $columns = $this->tableColumns($schema, $table);

        if ($columns === []) {
            throw new InvalidTransitionException($action, null, [], 'table_not_found');
        }

        return [
            'schema' => $schema,
            'table' => $table,
            'columns' => $columns,
            'entity_columns' => $entityColumns,
        ];
    }

    private function lookupManifestTable(int $tenantId, string $entityKey): ?string
    {
        $binding = TenantPackBinding::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('binding_status', self::ACTIVE_BINDING_STATUSES)
            ->orderByDesc('id')
            ->first();

        if (! $binding instanceof TenantPackBinding) {
            return null;
        }

        $pack = PackRegistry::query()
            ->where('pack_id', $binding->pack_id)
            ->where('version', $binding->pack_version)
            ->first();

        if (! $pack instanceof PackRegistry) {
            return null;
        }

        $manifest = $pack->manifest;
        $entities = $manifest['files']['entities']['entities'] ?? $manifest['entities'] ?? null;

        if (! is_array($entities)) {
            return null;
        }

        foreach ($entities as $entity) {
            if (is_array($entity)
                && ($entity['key'] ?? null) === $entityKey
                && is_string($entity['table_name'] ?? null)
                && $entity['table_name'] !== '') {
                return $entity['table_name'];
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function tableColumns(string $schema, string $table): array
    {
        $columns = DB::select(
            'select column_name from information_schema.columns where table_schema = ? and table_name = ? order by ordinal_position',
            [$schema, SqlNaming::physicalTable($table)]
        );

        return array_values(array_map(static fn (object $row): string => (string) $row->column_name, $columns));
    }
}
