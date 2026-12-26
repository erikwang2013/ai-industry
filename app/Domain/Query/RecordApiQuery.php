<?php

namespace App\Domain\Query;

use App\Domain\Auth\Rbac\FieldMasker;
use App\Domain\Auth\Rbac\PermissionService;
use App\Domain\Record\EntitySchema;
use App\Domain\Record\EntitySchemaLoader;
use App\Domain\Record\RecordRuntime;
use App\Domain\Record\WriteContext;
use App\Models\SysUser;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * REST API list/detail/export queries for tenant business entities. Reuses the
 * trusted QueryDsl/QuerySql/QueryAudit stack with API-shaped inputs
 * (filter[field]=value, status, q, sort, page/page_size, date range) while
 * keeping every identifier manifest-whitelisted and every value bound.
 *
 * @phpstan-type AllowedField array{type: string, def: array<string, mixed>}
 * @phpstan-type FilterDef array{field: string, op: string, value: mixed}
 * @phpstan-type PreparedQuery array{
 *     user: SysUser,
 *     schema: EntitySchema,
 *     allowed: array<string, AllowedField>,
 *     visible: array<string, true>,
 *     filters: list<FilterDef>,
 *     range: array{time_field: string|null, date_from: string|null, date_to: string|null},
 *     search: string|null,
 *     search_fields: list<string>,
 *     order_by: list<array{0: string, 1: string}>,
 *     page: int,
 *     page_size: int,
 *     selected: list<string>
 * }
 */
class RecordApiQuery
{
    public const MAX_EXPORT_ROWS = 5000;

    private const DEFAULT_PAGE_SIZE = 20;

    private const MAX_PAGE_SIZE = 100;

    private const ORDERABLE_TYPES = [
        'string', 'text', 'integer', 'bigint', 'decimal', 'date', 'datetime', 'enum', 'reference', 'attachment',
    ];

    private const SEARCHABLE_TYPES = ['string', 'text'];

    public function __construct(
        private readonly EntitySchemaLoader $schemas,
        private readonly QuerySql $sql,
        private readonly QueryAudit $audit,
        private readonly FieldMasker $masker,
        private readonly PermissionService $permissions,
        private readonly RecordRuntime $runtime,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array{entity: string, items: list<array<string, mixed>>, total: int, page: int, page_size: int}
     */
    public function paginate(SysUser $user, int $tenantId, string $entityKey, array $input): array
    {
        $this->assertTenant($user, $tenantId);
        $schema = $this->loadSchema($tenantId, $entityKey);
        $this->authorize($user, $schema, 'read');
        $prepared = $this->prepare($user, $schema, $input);

        $builder = $this->baseBuilder($schema, $prepared);
        $total = (int) (clone $builder)->count();
        $this->applyOrder($builder, $schema, $prepared['order_by']);

        $rows = [];
        foreach ($builder->forPage($prepared['page'], $prepared['page_size'])->get()->all() as $row) {
            /** @var array<string, mixed> $raw */
            $raw = (array) $row;
            $rows[] = $schema->normalizeRow($raw);
        }
        $items = $this->maskRecords($user, $schema, $rows);

        $readFields = [...$prepared['selected'], ...array_column($prepared['filters'], 'field'), ...$prepared['search_fields']];
        $this->audit->sensitive($schema, $prepared['allowed'], $readFields, 'records', ['user' => $user]);

        return [
            'entity' => $schema->entityKey,
            'items' => $items,
            'total' => $total,
            'page' => $prepared['page'],
            'page_size' => $prepared['page_size'],
        ];
    }

    /**
     * @return array{
     *     schema: EntitySchema,
     *     record: array<string, mixed>,
     *     raw: array<string, mixed>,
     *     allowed_actions: list<string>
     * }
     */
    public function detail(SysUser $user, int $tenantId, string $entityKey, int $id): array
    {
        $this->assertTenant($user, $tenantId);

        if ($id <= 0) {
            throw QueryException::validation(['id' => ['Record id must be a positive integer.']]);
        }

        $schema = $this->loadSchema($tenantId, $entityKey);
        $allowed = QueryDsl::allowedColumns($schema);
        $selected = $this->defaultFields($schema, $allowed);
        $this->authorize($user, $schema, 'read');

        $builder = DB::table($schema->qualifiedTable())
            ->select($selected)
            ->where('tenant_id', $tenantId)
            ->where($schema->primaryKey, $id)
            ->where('record_status', 'active');
        $this->sql->applyScope($builder, $schema, $allowed, ['user' => $user], $tenantId);

        $row = $builder->first();
        if ($row === null) {
            throw new QueryException('NOT_FOUND', 404, 'Record was not found.');
        }

        /** @var array<string, mixed> $rawRow */
        $rawRow = (array) $row;
        $raw = $schema->normalizeRow($rawRow);
        $record = $this->maskRecord($user, $schema, $raw);
        $actions = $this->filterActions($user, $schema, $this->runtime->allowedActions(WriteContext::fromUser($user), $schema, $raw));

        $this->audit->sensitive($schema, $allowed, $selected, 'detail', ['user' => $user]);

        return [
            'schema' => $schema,
            'record' => $record,
            'raw' => $raw,
            'allowed_actions' => $actions,
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{
     *     schema: EntitySchema,
     *     fields: list<string>,
     *     rows: list<array<string, mixed>>,
     *     total: int,
     *     filter_fields: list<string>
     * }
     */
    public function exportRows(
        SysUser $user,
        int $tenantId,
        string $entityKey,
        array $input,
        int $maxRows = self::MAX_EXPORT_ROWS,
    ): array {
        $this->assertTenant($user, $tenantId);
        $schema = $this->loadSchema($tenantId, $entityKey);
        $this->authorize($user, $schema, 'export');
        $prepared = $this->prepare($user, $schema, $input);

        $fields = array_values(array_filter(
            $prepared['selected'],
            static fn (string $field): bool => $field !== 'tenant_id' && isset($prepared['visible'][$field]),
        ));
        if ($fields === []) {
            $fields = [$schema->primaryKey];
        }

        $builder = $this->baseBuilder($schema, $prepared, $fields);
        $total = (int) (clone $builder)->count();

        if ($total > $maxRows) {
            throw new QueryException(
                'EXPORT_ROW_LIMIT_EXCEEDED',
                422,
                "Export exceeds the synchronous row limit of {$maxRows} rows; narrow the filters.",
                ['limit' => [(string) $maxRows], 'total' => [(string) $total]],
            );
        }

        $this->applyOrder($builder, $schema, $prepared['order_by']);
        $rows = [];
        foreach ($builder->limit($maxRows)->get()->all() as $row) {
            /** @var array<string, mixed> $raw */
            $raw = (array) $row;
            $rows[] = $schema->normalizeRow($raw);
        }
        $rows = $this->maskRecords($user, $schema, $rows);

        $filterFields = array_values(array_unique(array_column($prepared['filters'], 'field')));
        $readFields = [...$fields, ...$filterFields, ...$prepared['search_fields']];
        $this->audit->sensitive($schema, $prepared['allowed'], $readFields, 'export', ['user' => $user]);

        return [
            'schema' => $schema,
            'fields' => $fields,
            'rows' => $rows,
            'total' => $total,
            'filter_fields' => $filterFields,
        ];
    }

    public function loadSchema(int $tenantId, string $entityKey): EntitySchema
    {
        return $this->schemas->load($tenantId, $entityKey);
    }

    /**
     * @return array<string, AllowedField>
     */
    public function allowedColumns(EntitySchema $schema): array
    {
        return QueryDsl::allowedColumns($schema);
    }

    /**
     * Keys a role may see after FieldMasker defaults/role rules (hidden keys
     * such as price are dropped; tenant_id is never exposed).
     *
     * @return array<string, true>
     */
    public function visibleKeys(SysUser $user, EntitySchema $schema): array
    {
        $allowed = QueryDsl::allowedColumns($schema);
        $dummy = [];
        foreach (array_keys($schema->fields) as $key) {
            $dummy[$key] = $key === 'price' ? 1 : 'sample';
        }
        foreach (array_keys($allowed) as $key) {
            if ($key !== 'tenant_id' && ! array_key_exists($key, $dummy)) {
                $dummy[$key] = 'sample';
            }
        }
        $masked = $this->masker->mask($user, $schema->entityKey, $dummy, array_values($schema->fields));
        $visible = [];
        foreach (array_keys($masked) as $key) {
            if (is_string($key)) {
                $visible[$key] = true;
            }
        }

        return $visible;
    }

    /**
     * @param  array<string, mixed>  $record
     * @return array<string, mixed>
     */
    public function maskRecord(SysUser $user, EntitySchema $schema, array $record): array
    {
        $masked = $this->masker->mask($user, $schema->entityKey, $record, array_values($schema->fields));
        $result = [];
        foreach ($masked as $key => $value) {
            if (is_string($key)) {
                $result[$key] = $value;
            }
        }
        unset($result['tenant_id']);

        return $result;
    }

    /**
     * @param  list<mixed>  $actions
     * @return list<string>
     */
    public function filterActions(SysUser $user, EntitySchema $schema, array $actions): array
    {
        $allowed = $this->permissions->can(
            $user,
            "entity:{$schema->entityKey}:transition",
            $schema->entityKey,
            null,
            ['entity' => $schema->entityKey, 'kind' => 'entity'],
        );

        if (! $allowed) {
            return [];
        }

        $codes = [];
        foreach ($actions as $action) {
            if (is_string($action) && $action !== '') {
                $codes[] = $action;
            }
        }

        return $codes;
    }

    public function assertTenant(SysUser $user, int $tenantId): void
    {
        if ($tenantId <= 0 || (int) $user->tenant_id !== $tenantId) {
            throw new QueryException('FORBIDDEN', 403, 'Tenant access denied.');
        }
    }

    private function authorize(SysUser $user, EntitySchema $schema, string $action): void
    {
        $this->permissions->authorize(
            $user,
            "entity:{$schema->entityKey}:{$action}",
            $schema->entityKey,
            null,
            ['entity' => $schema->entityKey, 'kind' => 'entity'],
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return PreparedQuery
     */
    private function prepare(SysUser $user, EntitySchema $schema, array $input): array
    {
        $allowed = QueryDsl::allowedColumns($schema);
        $visible = $this->visibleKeys($user, $schema);

        $filters = $this->buildFilters($input['filter'] ?? null, $allowed, $visible);
        $statusFilter = $this->buildStatusFilter($input['status'] ?? null, $allowed, $visible);
        if ($statusFilter !== null) {
            $filters[] = $statusFilter;
        }
        if (count($filters) > 30) {
            throw QueryException::validation(['filter' => ['At most 30 filters are allowed.']]);
        }
        $filters = QueryDsl::normalizeFilters($filters, $allowed);

        $rangeAllowed = array_intersect_key($allowed, $visible);
        $range = QueryDsl::normalizeDateRange(
            $this->stringOrNull($input['time_field'] ?? null, 'time_field'),
            $this->stringOrNull($input['date_from'] ?? null, 'date_from'),
            $this->stringOrNull($input['date_to'] ?? null, 'date_to'),
            $rangeAllowed,
        );

        $search = $this->normalizeSearch($input['q'] ?? null);
        $searchFields = $this->searchableFields($allowed, $visible);
        $orderBy = $this->parseSort($input['sort'] ?? null, $allowed, $visible);
        if ($orderBy === []) {
            $orderBy = [[$schema->primaryKey, 'desc']];
        }

        $page = $this->positiveInt($input['page'] ?? null, 1, 'page');
        $rawSize = $input['page_size'] ?? $input['per_page'] ?? null;
        $pageSize = $this->positiveInt($rawSize, self::DEFAULT_PAGE_SIZE, 'page_size');
        $pageSize = max(1, min(self::MAX_PAGE_SIZE, $pageSize));

        return [
            'user' => $user,
            'schema' => $schema,
            'allowed' => $allowed,
            'visible' => $visible,
            'filters' => $filters,
            'range' => $range,
            'search' => $search,
            'search_fields' => $searchFields,
            'order_by' => $orderBy,
            'page' => $page,
            'page_size' => $pageSize,
            'selected' => $this->defaultFields($schema, $allowed),
        ];
    }

    /**
     * @param  PreparedQuery  $prepared
     * @param  list<string>|null  $fields
     */
    private function baseBuilder(EntitySchema $schema, array $prepared, ?array $fields = null): Builder
    {
        $builder = DB::table($schema->qualifiedTable())->select($fields ?? $prepared['selected']);
        $this->sql->applyBaseFilters(
            $builder,
            $schema,
            $prepared['allowed'],
            $prepared['filters'],
            $prepared['range']['time_field'],
            $prepared['range']['date_from'],
            $prepared['range']['date_to'],
        );

        if ($prepared['search'] !== null) {
            if ($prepared['search_fields'] === []) {
                $builder->whereRaw('1 = 0');
            } else {
                $term = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $prepared['search']).'%';
                $searchFields = $prepared['search_fields'];
                $builder->where(function (Builder $group) use ($searchFields, $term): void {
                    foreach ($searchFields as $field) {
                        $group->orWhere($field, 'ilike', $term);
                    }
                });
            }
        }

        $this->sql->applyScope($builder, $schema, $prepared['allowed'], ['user' => $prepared['user']], $schema->tenantId);

        return $builder;
    }

    /**
     * @param  list<array{0: string, 1: string}>  $orderBy
     */
    private function applyOrder(Builder $builder, EntitySchema $schema, array $orderBy): void
    {
        $fields = array_column($orderBy, 0);
        foreach ($orderBy as [$field, $direction]) {
            $builder->orderBy($field, $direction);
        }
        if (! in_array($schema->primaryKey, $fields, true)) {
            $builder->orderBy($schema->primaryKey, 'asc');
        }
    }

    /**
     * @param  array<string, AllowedField>  $allowed
     * @param  array<string, true>  $visible
     * @return list<FilterDef>
     */
    private function buildFilters(mixed $raw, array $allowed, array $visible): array
    {
        if ($raw === null || $raw === []) {
            return [];
        }
        if (! is_array($raw) || array_is_list($raw)) {
            throw QueryException::validation(['filter' => ['filter must be a map of field to value.']]);
        }
        if (count($raw) > 30) {
            throw QueryException::validation(['filter' => ['At most 30 filters are allowed.']]);
        }

        $filters = [];
        foreach ($raw as $field => $value) {
            $path = 'filter.'.(is_string($field) ? $field : (string) $field);
            if (! is_string($field) || ! QueryDsl::isIdentifier($field)) {
                throw QueryException::validation([$path => ['Filter field identifier is invalid.']]);
            }
            if ($field === 'tenant_id' || ! isset($allowed[$field]) || ! isset($visible[$field])) {
                throw QueryException::validation([$path => ["Field [{$field}] is not allowed."]]);
            }
            $type = $allowed[$field]['type'];
            if ($type === 'json') {
                throw QueryException::validation([$path => ["Field [{$field}] cannot be filtered."]]);
            }

            if ($value === null) {
                $filters[] = ['field' => $field, 'op' => 'is_null', 'value' => true];

                continue;
            }

            if (is_array($value)) {
                if (! array_is_list($value) || $value === [] || count($value) > 200) {
                    throw QueryException::validation([$path => ['Filter list must be a non-empty list of at most 200 values.']]);
                }
                $list = [];
                foreach ($value as $entry) {
                    if (is_array($entry)) {
                        throw QueryException::validation([$path => ['Filter values must be scalars.']]);
                    }
                    $list[] = $this->normalizeFilterValue($field, $type, $entry, $path);
                }
                $filters[] = ['field' => $field, 'op' => 'in', 'value' => $list];

                continue;
            }

            $filters[] = ['field' => $field, 'op' => 'eq', 'value' => $this->normalizeFilterValue($field, $type, $value, $path)];
        }

        return $filters;
    }

    /**
     * @param  array<string, AllowedField>  $allowed
     * @param  array<string, true>  $visible
     * @return FilterDef|null
     */
    private function buildStatusFilter(mixed $raw, array $allowed, array $visible): ?array
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        $field = isset($allowed['status'], $visible['status']) && $allowed['status']['type'] !== 'json'
            ? 'status'
            : (isset($allowed['record_status'], $visible['record_status']) ? 'record_status' : null);
        if ($field === null) {
            throw QueryException::validation(['status' => ['status filter is not supported for this entity.']]);
        }
        if (! is_string($raw) || mb_strlen($raw) > 64) {
            throw QueryException::validation(['status' => ['status must be a string of at most 64 characters.']]);
        }

        return ['field' => $field, 'op' => 'eq', 'value' => $this->normalizeFilterValue($field, $allowed[$field]['type'], $raw, 'status')];
    }

    private function normalizeFilterValue(string $field, string $type, mixed $value, string $path): mixed
    {
        if (is_array($value) || $value === null) {
            throw QueryException::validation([$path => ["Filter value for [{$field}] must be a scalar."]]);
        }

        if ($type === 'boolean') {
            if (is_bool($value)) {
                return $value;
            }
            if ($value === 1 || $value === '1' || $value === 'true') {
                return true;
            }
            if ($value === 0 || $value === '0' || $value === 'false') {
                return false;
            }

            throw QueryException::validation([$path => ["Filter value for [{$field}] must be a boolean."]]);
        }

        if (in_array($type, ['integer', 'bigint', 'reference', 'attachment'], true)) {
            if (is_int($value)) {
                return $value;
            }
            if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
                return (int) $value;
            }

            throw QueryException::validation([$path => ["Filter value for [{$field}] must be an integer."]]);
        }

        if ($type === 'decimal') {
            if (is_int($value) || is_float($value)) {
                return $value;
            }
            if (is_string($value) && preg_match('/^-?\d+(\.\d+)?$/', $value) === 1) {
                return $value;
            }

            throw QueryException::validation([$path => ["Filter value for [{$field}] must be a number."]]);
        }

        if ($type === 'date') {
            if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
                throw QueryException::validation([$path => ["Filter value for [{$field}] must use YYYY-MM-DD."]]);
            }
            [$year, $month, $day] = array_map('intval', explode('-', $value));
            if (! checkdate($month, $day, $year)) {
                throw QueryException::validation([$path => ["Filter value for [{$field}] is not a valid date."]]);
            }

            return $value;
        }

        if ($type === 'datetime') {
            if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}([ T]\d{2}:\d{2}(:\d{2})?)?$/', $value) !== 1) {
                throw QueryException::validation([$path => ["Filter value for [{$field}] must be a date or datetime."]]);
            }

            return str_replace('T', ' ', $value);
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        if (! is_string($value) || mb_strlen($value) > 1000 || str_contains($value, "\0")) {
            throw QueryException::validation([$path => ["Filter value for [{$field}] must be a string of at most 1000 characters."]]);
        }

        return $value;
    }

    /**
     * @param  array<string, AllowedField>  $allowed
     * @param  array<string, true>  $visible
     * @return list<string>
     */
    private function searchableFields(array $allowed, array $visible): array
    {
        $fields = [];
        foreach ($allowed as $key => $meta) {
            if (count($fields) >= 8) {
                break;
            }
            if (! isset($visible[$key]) || ! in_array($meta['type'], self::SEARCHABLE_TYPES, true)) {
                continue;
            }
            if (QueryDsl::isSensitive($meta['def']) || preg_match('/secret|password|token|hash/i', $key) === 1) {
                continue;
            }
            $fields[] = $key;
        }

        return $fields;
    }

    private function normalizeSearch(mixed $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        if (! is_string($raw)) {
            throw QueryException::validation(['q' => ['q must be a string of at most 200 characters.']]);
        }
        if (str_contains($raw, "\0") || mb_strlen($raw) > 200) {
            throw QueryException::validation(['q' => ['q must be a string of at most 200 characters.']]);
        }
        $trimmed = trim($raw);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * @param  array<string, AllowedField>  $allowed
     * @param  array<string, true>  $visible
     * @return list<array{0: string, 1: string}>
     */
    private function parseSort(mixed $raw, array $allowed, array $visible): array
    {
        if ($raw === null || $raw === '') {
            return [];
        }
        if (! is_string($raw)) {
            throw QueryException::validation(['sort' => ['sort must be a comma-separated list of fields.']]);
        }

        $tokens = array_values(array_filter(array_map('trim', explode(',', $raw)), static fn (string $t): bool => $t !== ''));
        if ($tokens === [] || count($tokens) > 3) {
            throw QueryException::validation(['sort' => ['sort must contain between 1 and 3 fields.']]);
        }

        $orderable = [];
        foreach ($allowed as $field => $meta) {
            if (isset($visible[$field]) && in_array($meta['type'], self::ORDERABLE_TYPES, true)) {
                $orderable[$field] = true;
            }
        }

        $pairs = [];
        foreach ($tokens as $token) {
            if (str_starts_with($token, '-')) {
                $pairs[] = [substr($token, 1), 'desc'];
            } elseif (str_contains($token, ':')) {
                $parts = explode(':', $token);
                if (count($parts) !== 2) {
                    throw QueryException::validation(['sort' => ["Sort token [{$token}] is invalid."]]);
                }
                $pairs[] = [$parts[0], $parts[1]];
            } else {
                $pairs[] = [$token, 'asc'];
            }
        }

        return QueryDsl::normalizeOrderBy($pairs, $orderable, 'sort');
    }

    private function positiveInt(mixed $raw, int $default, string $path): int
    {
        if ($raw === null || $raw === '') {
            return $default;
        }
        if (is_int($raw)) {
            $value = $raw;
        } elseif (is_string($raw) && ctype_digit($raw)) {
            $value = (int) $raw;
        } else {
            throw QueryException::validation([$path => ["{$path} must be a positive integer."]]);
        }
        if ($value < 1) {
            throw QueryException::validation([$path => ["{$path} must be a positive integer."]]);
        }

        return $value;
    }

    private function stringOrNull(mixed $raw, string $path): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (! is_string($raw)) {
            throw QueryException::validation([$path => ["{$path} must be a string."]]);
        }

        return $raw;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function maskRecords(SysUser $user, EntitySchema $schema, array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $masked = $this->masker->mask($user, $schema->entityKey, $rows, array_values($schema->fields));
        $items = [];
        foreach ($masked as $item) {
            if (is_array($item)) {
                /** @var array<string, mixed> $item */
                $items[] = $item;
            }
        }

        return $items;
    }

    /**
     * @param  array<string, AllowedField>  $allowed
     * @return list<string>
     */
    private function defaultFields(EntitySchema $schema, array $allowed): array
    {
        $fields = [];
        foreach (array_keys($schema->fields) as $key) {
            if (isset($allowed[$key])) {
                $fields[] = $key;
            }
        }
        foreach (['id', 'record_status', 'version', 'created_at', 'updated_at'] as $column) {
            if (isset($allowed[$column]) && ! in_array($column, $fields, true)) {
                $fields[] = $column;
            }
        }
        if ($fields === []) {
            $fields[] = $schema->primaryKey;
        }

        return $fields;
    }
}
