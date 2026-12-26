<?php

namespace App\Domain\Query;

use App\Domain\Auth\Rbac\DataScope;
use App\Domain\Record\EntitySchema;
use App\Models\SysUser;
use DateTimeImmutable;
use Illuminate\Database\Grammar;
use Illuminate\Database\Query\Builder;

/**
 * SQL building helpers for QueryService: whitelisted identifiers only, every
 * user value bound through the query builder.
 *
 * @phpstan-type AllowedField array{type: string, def: array<string, mixed>}
 * @phpstan-type FilterDef array{field: string, op: string, value: mixed}
 */
final class QuerySql
{
    public function __construct(private readonly DataScope $dataScope) {}

    /**
     * @param  array<string, AllowedField>  $allowed
     * @param  array<string, mixed>  $context
     */
    public function applyScope(
        Builder $builder,
        EntitySchema $schema,
        array $allowed,
        array $context,
        int $tenantId,
    ): void {
        $user = $context['user'] ?? null;

        if ($user instanceof SysUser) {
            $this->dataScope->apply($builder, $user, $schema->entityKey, array_keys($allowed), 'read');

            return;
        }

        $builder->where('tenant_id', $tenantId);
    }

    /**
     * @param  array<string, AllowedField>  $allowed
     * @param  list<FilterDef>  $filters
     */
    public function applyBaseFilters(
        Builder $builder,
        EntitySchema $schema,
        array $allowed,
        array $filters,
        ?string $timeField,
        ?string $dateFrom,
        ?string $dateTo,
    ): void {
        $builder->where('tenant_id', $schema->tenantId);

        $filtersStatus = false;
        foreach ($filters as $filter) {
            if ($filter['field'] === 'record_status') {
                $filtersStatus = true;
            }
            $this->applyFilter($builder, $filter);
        }

        if (! $filtersStatus) {
            $builder->where('record_status', 'active');
        }

        if ($timeField === null || ($dateFrom === null && $dateTo === null)) {
            return;
        }

        $type = $allowed[$timeField]['type'] ?? 'date';
        if ($type === 'datetime') {
            if ($dateFrom !== null) {
                $builder->where($timeField, '>=', $dateFrom.' 00:00:00');
            }
            if ($dateTo !== null) {
                $next = (new DateTimeImmutable($dateTo))->modify('+1 day')->format('Y-m-d');
                $builder->where($timeField, '<', $next.' 00:00:00');
            }

            return;
        }

        if ($dateFrom !== null) {
            $builder->where($timeField, '>=', $dateFrom);
        }
        if ($dateTo !== null) {
            $builder->where($timeField, '<=', $dateTo);
        }
    }

    /**
     * @param  FilterDef  $filter
     */
    private function applyFilter(Builder $builder, array $filter): void
    {
        $field = $filter['field'];
        $value = $filter['value'];

        match ($filter['op']) {
            'eq' => $builder->where($field, '=', $value),
            'ne' => $builder->where($field, '<>', $value),
            'gt' => $builder->where($field, '>', $value),
            'gte' => $builder->where($field, '>=', $value),
            'lt' => $builder->where($field, '<', $value),
            'lte' => $builder->where($field, '<=', $value),
            'like' => $builder->where($field, 'like', $value),
            'in' => $builder->whereIn($field, is_array($value) ? $value : []),
            'not_in' => $builder->whereNotIn($field, is_array($value) ? $value : []),
            'between' => $builder->whereBetween($field, is_array($value) ? $value : []),
            'is_null' => $value === true ? $builder->whereNull($field) : $builder->whereNotNull($field),
            default => null,
        };
    }

    /**
     * @param  array{fn: string, field: string|null, as: string}  $aggregate
     */
    public function aggregateExpression(Grammar $grammar, array $aggregate): string
    {
        if ($aggregate['fn'] === 'count') {
            return $aggregate['field'] === null
                ? 'count(*)'
                : 'count('.$grammar->wrap($aggregate['field']).')';
        }

        return $aggregate['fn'].'('.$grammar->wrap((string) $aggregate['field']).')';
    }

    public function normalizeAggregateValue(string $fn, mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        if ($fn === 'count') {
            return (int) $value;
        }

        if (is_string($value)) {
            if (preg_match('/^-?\d+$/', $value) === 1) {
                return (int) $value;
            }
            if (is_numeric($value)) {
                return (float) $value;
            }
        }

        return $value;
    }
}
