<?php

namespace App\Domain\Query;

use App\Domain\Record\EntitySchema;

/**
 * Whitelist validation and normalization for the read-only query DSL shared
 * by dashboards and the query_aggregate / read_entity tools. Every identifier
 * is syntax-checked and must exist in the tenant entity schema; every value
 * is later bound as a parameter (never interpolated into SQL).
 *
 * @phpstan-type AllowedField array{type: string, def: array<string, mixed>}
 * @phpstan-type AggregateDef array{fn: string, field: string|null, as: string}
 * @phpstan-type FilterDef array{field: string, op: string, value: mixed}
 * @phpstan-type NormalizedQuery array{
 *     group_by: list<string>,
 *     aggregates: list<AggregateDef>,
 *     filters: list<FilterDef>,
 *     time_field: string|null,
 *     date_from: string|null,
 *     date_to: string|null,
 *     order_by: list<array{0: string, 1: string}>,
 *     limit: int
 * }
 */
final class QueryDsl
{
    public const IDENTIFIER_PATTERN = '/^[a-z][a-z0-9_]{0,62}$/';

    public const AGGREGATE_FNS = ['count', 'sum', 'avg', 'min', 'max'];

    public const FILTER_OPS = ['eq', 'ne', 'in', 'not_in', 'gt', 'gte', 'lt', 'lte', 'between', 'like', 'is_null'];

    private const QUERY_KEYS = [
        'entity', 'group_by', 'aggregates', 'filters', 'time_field', 'date_from', 'date_to', 'order_by', 'limit',
    ];

    private const SYSTEM_TYPES = [
        'id' => 'integer',
        'tenant_id' => 'integer',
        'record_status' => 'string',
        'version' => 'integer',
        'created_at' => 'datetime',
        'created_by' => 'integer',
        'updated_at' => 'datetime',
        'updated_by' => 'integer',
    ];

    private const NUMERIC_TYPES = ['integer', 'bigint', 'decimal'];

    private const ORDERABLE_TYPES = [
        'string', 'text', 'integer', 'bigint', 'decimal', 'date', 'datetime', 'enum', 'reference', 'attachment',
    ];

    /**
     * Schema-whitelisted columns: manifest fields present in the physical
     * table (computed fields are excluded) plus system columns.
     *
     * @return array<string, AllowedField>
     */
    public static function allowedColumns(EntitySchema $schema): array
    {
        $allowed = [];

        foreach ($schema->fields as $key => $definition) {
            $type = $definition['type'] ?? null;
            if (! is_string($type) || $type === 'computed' || ! $schema->hasColumn($key)) {
                continue;
            }
            $allowed[$key] = ['type' => $type, 'def' => $definition];
        }

        foreach (self::SYSTEM_TYPES as $column => $type) {
            if (! isset($allowed[$column]) && $schema->hasColumn($column)) {
                $allowed[$column] = ['type' => $type, 'def' => ['key' => $column, 'type' => $type]];
            }
        }

        $primaryKey = $schema->primaryKey;
        if (! isset($allowed[$primaryKey]) && self::isIdentifier($primaryKey) && $schema->hasColumn($primaryKey)) {
            $allowed[$primaryKey] = ['type' => 'integer', 'def' => ['key' => $primaryKey, 'type' => 'integer']];
        }

        return $allowed;
    }

    /**
     * @param  array<string, mixed>  $definition
     */
    public static function isSensitive(array $definition): bool
    {
        if (($definition['sensitive'] ?? false) === true || ($definition['audit_read'] ?? false) === true) {
            return true;
        }

        $level = $definition['sensitivity_level'] ?? null;

        return is_string($level) && in_array(strtolower($level), ['confidential', 'secret'], true);
    }

    public static function isIdentifier(mixed $value): bool
    {
        return is_string($value) && preg_match(self::IDENTIFIER_PATTERN, $value) === 1;
    }

    /**
     * Validate and normalize a full aggregate query against one entity schema.
     *
     * @param  array<mixed>  $dsl
     * @param  array<string, AllowedField>|null  $allowed
     * @return NormalizedQuery
     */
    public static function normalize(
        EntitySchema $schema,
        array $dsl,
        int $maxLimit,
        ?string $expectedEntity = null,
        ?array $allowed = null,
    ): array {
        $maxLimit = min(1000, max(1, $maxLimit));
        $allowed ??= self::allowedColumns($schema);

        foreach (array_keys($dsl) as $key) {
            if (! is_string($key) || ! in_array($key, self::QUERY_KEYS, true)) {
                self::fail('query.'.(is_string($key) ? $key : 'key'), 'Query key is not allowed.');
            }
        }

        if (array_key_exists('entity', $dsl)) {
            $entity = $dsl['entity'];
            if (! is_string($entity) || $entity === '') {
                self::fail('query.entity', 'Entity must be a non-empty string.');
            }
            if ($expectedEntity !== null && $entity !== $expectedEntity) {
                self::fail('query.entity', 'Query entity does not match the requested entity.');
            }
        }

        $groupBy = self::normalizeGroupBy($dsl['group_by'] ?? null, $allowed);
        $aggregates = self::normalizeAggregates($dsl['aggregates'] ?? null, $allowed, $groupBy);
        $filters = self::normalizeFilters($dsl['filters'] ?? null, $allowed);
        $range = self::normalizeDateRange(
            $dsl['time_field'] ?? null,
            $dsl['date_from'] ?? null,
            $dsl['date_to'] ?? null,
            $allowed,
        );

        $aliases = array_map(static fn (array $aggregate): string => $aggregate['as'], $aggregates);
        $orderable = array_fill_keys($groupBy === [] ? $aliases : [...$groupBy, ...$aliases], true);
        $orderBy = self::normalizeOrderBy($dsl['order_by'] ?? null, $orderable, 'order_by');

        $limit = self::normalizeLimit($dsl['limit'] ?? null, $maxLimit, min(100, $maxLimit), 'query.limit');

        return [
            'group_by' => $groupBy,
            'aggregates' => $aggregates,
            'filters' => $filters,
            'time_field' => $range['time_field'],
            'date_from' => $range['date_from'],
            'date_to' => $range['date_to'],
            'order_by' => $orderBy,
            'limit' => $limit,
        ];
    }

    /**
     * @param  array<string, AllowedField>  $allowed
     * @return list<string>
     */
    public static function normalizeGroupBy(mixed $raw, array $allowed): array
    {
        if ($raw === null) {
            return [];
        }

        if (! is_array($raw) || ! array_is_list($raw) || count($raw) > 10) {
            self::fail('query.group_by', 'group_by must be a list of at most 10 fields.');
        }

        $fields = [];

        foreach ($raw as $index => $field) {
            $path = "query.group_by[{$index}]";
            if (! self::isIdentifier($field)) {
                self::fail($path, 'Field identifier is invalid.');
            }
            if (! isset($allowed[$field])) {
                self::fail($path, "Field [{$field}] is not allowed.");
            }
            if (in_array($allowed[$field]['type'], ['json', 'computed'], true)) {
                self::fail($path, "Field [{$field}] cannot be grouped.");
            }
            if (in_array($field, $fields, true)) {
                self::fail($path, "Field [{$field}] is duplicated.");
            }
            $fields[] = $field;
        }

        return $fields;
    }

    /**
     * @param  array<string, AllowedField>  $allowed
     * @param  list<string>  $groupBy
     * @return list<AggregateDef>
     */
    public static function normalizeAggregates(mixed $raw, array $allowed, array $groupBy = []): array
    {
        if (! is_array($raw) || ! array_is_list($raw) || $raw === [] || count($raw) > 20) {
            self::fail('query.aggregates', 'aggregates must be a non-empty list of at most 20 entries.');
        }

        $aggregates = [];
        $seenAliases = [];

        foreach ($raw as $index => $item) {
            $path = "query.aggregates[{$index}]";
            if (! is_array($item) || array_is_list($item)) {
                self::fail($path, 'Aggregate must be an object.');
            }

            foreach (array_keys($item) as $key) {
                if (! is_string($key) || ! in_array($key, ['fn', 'field', 'as'], true)) {
                    self::fail($path.'.'.(is_string($key) ? $key : 'key'), 'Aggregate key is not allowed.');
                }
            }

            $fn = $item['fn'] ?? null;
            if (! is_string($fn) || ! in_array($fn, self::AGGREGATE_FNS, true)) {
                self::fail($path.'.fn', 'Aggregate function must be count, sum, avg, min or max.');
            }

            $field = $item['field'] ?? null;
            if ($fn === 'count' && ($field === null || $field === '*')) {
                $field = null;
            } else {
                if (! self::isIdentifier($field)) {
                    self::fail($path.'.field', 'Aggregate field identifier is invalid.');
                }
                if (! isset($allowed[$field])) {
                    self::fail($path.'.field', "Field [{$field}] is not allowed.");
                }
                $type = $allowed[$field]['type'];
                if (in_array($fn, ['sum', 'avg'], true) && ! in_array($type, self::NUMERIC_TYPES, true)) {
                    self::fail($path.'.field', "Field [{$field}] must be numeric for {$fn}().");
                }
                if (in_array($fn, ['min', 'max'], true) && ! in_array($type, self::ORDERABLE_TYPES, true)) {
                    self::fail($path.'.field', "Field [{$field}] cannot be used with {$fn}().");
                }
            }

            $alias = $item['as'] ?? null;
            if ($alias === null) {
                $alias = match (true) {
                    $fn === 'count' && $field === null => 'count',
                    $fn === 'count' => 'count_'.$field,
                    default => $fn.'_'.$field,
                };
            }

            if (! self::isIdentifier($alias)) {
                self::fail($path.'.as', 'Aggregate alias identifier is invalid.');
            }
            if (isset($seenAliases[$alias]) || in_array($alias, $groupBy, true)) {
                self::fail($path.'.as', "Aggregate alias [{$alias}] is duplicated.");
            }

            $seenAliases[$alias] = true;
            $aggregates[] = ['fn' => $fn, 'field' => $field, 'as' => $alias];
        }

        return $aggregates;
    }

    /**
     * @param  array<string, AllowedField>  $allowed
     * @return list<FilterDef>
     */
    public static function normalizeFilters(mixed $raw, array $allowed): array
    {
        if ($raw === null) {
            return [];
        }

        if (! is_array($raw) || ! array_is_list($raw) || count($raw) > 30) {
            self::fail('query.filters', 'filters must be a list of at most 30 entries.');
        }

        $filters = [];

        foreach ($raw as $index => $item) {
            $path = "query.filters[{$index}]";
            if (! is_array($item) || array_is_list($item)) {
                self::fail($path, 'Filter must be an object.');
            }

            foreach (array_keys($item) as $key) {
                if (! is_string($key) || ! in_array($key, ['field', 'op', 'value'], true)) {
                    self::fail($path.'.'.(is_string($key) ? $key : 'key'), 'Filter key is not allowed.');
                }
            }

            $field = $item['field'] ?? null;
            if (! self::isIdentifier($field)) {
                self::fail($path.'.field', 'Filter field identifier is invalid.');
            }
            if (! isset($allowed[$field])) {
                self::fail($path.'.field', "Field [{$field}] is not allowed.");
            }

            $op = $item['op'] ?? null;
            if (! is_string($op) || ! in_array(strtolower($op), self::FILTER_OPS, true)) {
                self::fail($path.'.op', 'Filter operator is not allowed.');
            }
            $op = strtolower($op);

            $hasValue = array_key_exists('value', $item);
            $value = $item['value'] ?? null;
            QueryValue::assertFilterValue($op, $value, $hasValue, $path.'.value');

            if ($op === 'is_null' && ! $hasValue) {
                $value = true;
            }

            $filters[] = ['field' => $field, 'op' => $op, 'value' => $value];
        }

        return $filters;
    }

    /**
     * @param  array<string, AllowedField>  $allowed
     * @return array{time_field: string|null, date_from: string|null, date_to: string|null}
     */
    public static function normalizeDateRange(mixed $timeField, mixed $dateFrom, mixed $dateTo, array $allowed): array
    {
        if ($timeField !== null) {
            if (! self::isIdentifier($timeField)) {
                self::fail('query.time_field', 'time_field identifier is invalid.');
            }
            if (! isset($allowed[$timeField])) {
                self::fail('query.time_field', "Field [{$timeField}] is not allowed.");
            }
            if (! in_array($allowed[$timeField]['type'], ['date', 'datetime'], true)) {
                self::fail('query.time_field', "Field [{$timeField}] is not a date or datetime field.");
            }
        }

        $from = QueryValue::normalizeDate($dateFrom, 'query.date_from');
        $to = QueryValue::normalizeDate($dateTo, 'query.date_to');

        if ($from === null && $to === null) {
            return ['time_field' => $timeField, 'date_from' => null, 'date_to' => null];
        }

        $field = $timeField ?? 'created_at';
        if (! isset($allowed[$field])) {
            self::fail('query.time_field', "Field [{$field}] is not allowed.");
        }
        if (! in_array($allowed[$field]['type'], ['date', 'datetime'], true)) {
            self::fail('query.time_field', "Field [{$field}] is not a date or datetime field.");
        }
        if ($from !== null && $to !== null && $from > $to) {
            self::fail('query.date_to', 'date_to must be on or after date_from.');
        }

        return ['time_field' => $field, 'date_from' => $from, 'date_to' => $to];
    }

    /**
     * @param  array<string, true>  $orderable
     * @return list<array{0: string, 1: string}>
     */
    public static function normalizeOrderBy(mixed $raw, array $orderable, string $path = 'query.order_by'): array
    {
        if ($raw === null) {
            return [];
        }

        if (! is_array($raw) || ! array_is_list($raw) || count($raw) > 10) {
            self::fail($path, 'order_by must be a list of [field, direction] pairs.');
        }

        $orders = [];

        foreach ($raw as $index => $item) {
            $itemPath = "{$path}[{$index}]";
            $field = null;
            $direction = null;

            if (is_array($item) && array_is_list($item) && count($item) === 2) {
                [$field, $direction] = [$item[0], $item[1]];
            } elseif (is_array($item) && is_string($item['field'] ?? null)) {
                $field = $item['field'];
                $direction = $item['direction'] ?? $item['dir'] ?? null;
            }

            if (! self::isIdentifier($field)) {
                self::fail($itemPath, 'Order field identifier is invalid.');
            }
            if (! isset($orderable[$field])) {
                self::fail($itemPath, "Order field [{$field}] is not allowed.");
            }
            if (! is_string($direction) || ! in_array(strtolower($direction), ['asc', 'desc'], true)) {
                self::fail($itemPath, 'Order direction must be asc or desc.');
            }

            $orders[] = [$field, strtolower($direction)];
        }

        return $orders;
    }

    public static function normalizeLimit(mixed $raw, int $maxLimit, int $default, string $path = 'query.limit'): int
    {
        if ($raw === null) {
            return $default;
        }

        if (! is_int($raw) || $raw < 1 || $raw > $maxLimit) {
            self::fail($path, "limit must be an integer between 1 and {$maxLimit}.");
        }

        return $raw;
    }

    /**
     * @param  array<string, AllowedField>  $allowed
     * @return list<string>
     */
    public static function normalizeFields(mixed $raw, array $allowed, string $path = 'fields'): array
    {
        if (! is_array($raw) || ! array_is_list($raw) || $raw === [] || count($raw) > 100) {
            self::fail($path, 'fields must be a non-empty list of at most 100 field names.');
        }

        $fields = [];

        foreach ($raw as $index => $field) {
            $itemPath = "{$path}[{$index}]";
            if (! self::isIdentifier($field)) {
                self::fail($itemPath, 'Field identifier is invalid.');
            }
            if (! isset($allowed[$field])) {
                self::fail($itemPath, "Field [{$field}] is not allowed.");
            }
            if (! in_array($field, $fields, true)) {
                $fields[] = $field;
            }
        }

        return $fields;
    }

    /**
     * @return never
     */
    private static function fail(string $field, string $message): void
    {
        throw QueryException::validation([$field => [$message]]);
    }
}
