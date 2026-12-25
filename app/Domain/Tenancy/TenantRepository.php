<?php

namespace App\Domain\Tenancy;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Whitelisted CRUD for tenant business tables (tenant_<id> schema).
 *
 * Queries are schema-qualified on the default connection so caller
 * transactions and B12 audit writes share one PostgreSQL transaction and the
 * session search_path is never mutated. Table/column names come only from
 * EntityRegistry definitions validated at registration; values are bound.
 * Reads require a resolved tenant (frozen tenants may read). Writes call
 * assertWritable() (frozen/terminated rejected) and always force
 * tenant_id = current tenant on SELECT/UPDATE/DELETE and INSERT. Hard deletes
 * are intentionally not exposed: softDelete() sets record_status.
 */
class TenantRepository
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly EntityRegistry $entities,
        private readonly SchemaManager $schemas,
    ) {}

    /**
     * @param  array<mixed>  $columns
     */
    public function find(string $entityKey, int|string $id, array $columns = []): ?object
    {
        $definition = $this->entities->get($entityKey);

        return $this->scopedQuery($definition, $columns)
            ->where($definition->primaryKey, $id)
            ->first();
    }

    /**
     * @param  array<mixed>  $criteria
     * @param  array<mixed>  $columns
     */
    public function first(string $entityKey, array $criteria = [], array $columns = []): ?object
    {
        $definition = $this->entities->get($entityKey);

        return $this->applyCriteria($this->scopedQuery($definition, $columns), $definition, $criteria)
            ->first();
    }

    /**
     * @param  array<mixed>  $criteria
     * @param  array<mixed>  $columns
     * @param  array<mixed>  $orderBy  column => asc|desc
     * @return array<int, object>
     */
    public function get(
        string $entityKey,
        array $criteria = [],
        array $columns = [],
        ?int $limit = null,
        int $offset = 0,
        array $orderBy = [],
    ): array {
        $definition = $this->entities->get($entityKey);
        $query = $this->applyCriteria($this->scopedQuery($definition, $columns), $definition, $criteria);

        foreach ($orderBy as $column => $direction) {
            if (! is_string($column) || ! is_string($direction)) {
                throw new InvalidArgumentException('Sort columns and directions must be strings.');
            }

            $this->assertColumn($definition, $column);
            $normalized = strtolower($direction);

            if ($normalized !== 'asc' && $normalized !== 'desc') {
                throw new InvalidArgumentException("Invalid sort direction [{$direction}].");
            }

            $query->orderBy($column, $normalized);
        }

        if ($limit !== null) {
            if ($limit < 0) {
                throw new InvalidArgumentException('Limit must not be negative.');
            }

            $query->limit($limit);
        }

        if ($offset < 0) {
            throw new InvalidArgumentException('Offset must not be negative.');
        }

        if ($offset > 0) {
            $query->offset($offset);
        }

        return $query->get()->all();
    }

    /**
     * @param  array<mixed>  $values
     */
    public function insert(string $entityKey, array $values): int
    {
        $definition = $this->entities->get($entityKey);
        $tenantId = $this->writeTenantId();
        $row = $this->validatedValues($definition, $values);

        if (array_key_exists('tenant_id', $row)) {
            if ((int) $row['tenant_id'] !== $tenantId) {
                throw new InvalidArgumentException('Cannot insert rows for another tenant.');
            }

            unset($row['tenant_id']);
        }

        $row['tenant_id'] = $tenantId;

        return (int) $this->tableQuery($definition, $tenantId)
            ->insertGetId($row, $definition->primaryKey);
    }

    /**
     * @param  array<mixed>  $values
     */
    public function update(string $entityKey, int|string $id, array $values): int
    {
        $definition = $this->entities->get($entityKey);
        $tenantId = $this->writeTenantId();
        $row = $this->validatedValues($definition, $values);

        if (array_key_exists('tenant_id', $row)) {
            if ((int) $row['tenant_id'] !== $tenantId) {
                throw new InvalidArgumentException('Cannot change tenant_id.');
            }

            unset($row['tenant_id']);
        }

        if ($row === []) {
            throw new InvalidArgumentException('No columns to update.');
        }

        return $this->tableQuery($definition, $tenantId)
            ->where('tenant_id', $tenantId)
            ->where($definition->primaryKey, $id)
            ->update($row);
    }

    /**
     * Logical delete: sets record_status (default "deleted"); no hard delete.
     */
    public function softDelete(string $entityKey, int|string $id, string $status = 'deleted'): int
    {
        if ($status === '') {
            throw new InvalidArgumentException('Soft-delete status must not be empty.');
        }

        return $this->update($entityKey, $id, ['record_status' => $status]);
    }

    private function writeTenantId(): int
    {
        $this->context->assertWritable();

        return $this->context->requireTenantId();
    }

    /**
     * @param  array<mixed>  $columns
     */
    private function scopedQuery(EntityDefinition $definition, array $columns): Builder
    {
        $tenantId = $this->context->requireTenantId();

        return $this->tableQuery($definition, $tenantId)
            ->select($this->selectColumns($definition, $columns))
            ->where('tenant_id', $tenantId);
    }

    private function tableQuery(EntityDefinition $definition, int $tenantId): Builder
    {
        $schema = $this->schemas->tenantSchema($tenantId);

        return DB::table($schema.'.'.$definition->table);
    }

    /**
     * @param  array<mixed>  $columns
     * @return list<string>
     */
    private function selectColumns(EntityDefinition $definition, array $columns): array
    {
        if ($columns === []) {
            return $definition->columns;
        }

        $selected = [];

        foreach ($columns as $column) {
            if (! is_string($column)) {
                throw new InvalidArgumentException('Column names must be strings.');
            }

            $this->assertColumn($definition, $column);

            if (! in_array($column, $selected, true)) {
                $selected[] = $column;
            }
        }

        return $selected;
    }

    /**
     * @param  array<mixed>  $criteria
     */
    private function applyCriteria(Builder $query, EntityDefinition $definition, array $criteria): Builder
    {
        foreach ($criteria as $column => $value) {
            if (! is_string($column)) {
                throw new InvalidArgumentException('Criteria column names must be strings.');
            }

            $this->assertColumn($definition, $column);
            $query->where($column, $value);
        }

        return $query;
    }

    /**
     * @param  array<mixed>  $values
     * @return array<string, mixed>
     */
    private function validatedValues(EntityDefinition $definition, array $values): array
    {
        $validated = [];

        foreach ($values as $column => $value) {
            if (! is_string($column)) {
                throw new InvalidArgumentException('Column names must be strings.');
            }

            $this->assertColumn($definition, $column);
            $validated[$column] = $value;
        }

        return $validated;
    }

    private function assertColumn(EntityDefinition $definition, string $column): void
    {
        if (! in_array($column, $definition->columns, true)) {
            throw new InvalidArgumentException("Unknown column [{$column}] for entity [{$definition->key}].");
        }
    }
}
