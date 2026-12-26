<?php

namespace App\Domain\Query;

use App\Domain\Auth\Rbac\FieldMasker;
use App\Domain\Auth\Rbac\PermissionService;
use App\Domain\Record\EntitySchema;
use App\Domain\Record\EntitySchemaLoader;
use App\Domain\Record\RecordException;
use App\Models\SysUser;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Shared read-only query entry for dashboards (P3-BE-28/29) and the agent
 * query_aggregate / read_entity tools (P3-BE-23).
 *
 * All identifiers come from the entity schema whitelist (manifest fields +
 * physical system columns), all values are bound parameters, tenant_id is
 * always enforced, the caller's DataScope is overlaid and output fields pass
 * through FieldMasker. Reading sensitive fields writes a B12 read_sensitive
 * audit row containing field names only (never values).
 *
 * Context keys: user (?SysUser), authorize (bool), max_limit (int),
 * operation/tool (string), request_id, source_ref, actor_type, actor_id.
 */
class QueryService
{
    private const RECORD_OPTION_KEYS = [
        'fields', 'filters', 'order_by', 'order', 'limit', 'search', 'search_fields',
        'time_field', 'date_from', 'date_to',
    ];

    public function __construct(
        private readonly EntitySchemaLoader $schemas,
        private readonly QuerySql $sql,
        private readonly FieldMasker $masker,
        private readonly QueryAudit $audit,
        private readonly PermissionService $permissions,
    ) {}

    /**
     * Execute an aggregate query (dashboard widget / query_aggregate tool).
     *
     * @param  array<mixed>  $dsl
     * @param  array<string, mixed>  $context
     * @return array{
     *     entity: string,
     *     rows: list<array<string, mixed>>,
     *     total: int,
     *     group_by: list<string>,
     *     aggregates: list<array{fn: string, field: string|null, as: string}>,
     *     limit: int
     * }
     */
    public function run(int $tenantId, string $entityKey, array $dsl, array $context = []): array
    {
        $schema = $this->loadSchema($tenantId, $entityKey);
        $allowed = QueryDsl::allowedColumns($schema);
        $maxLimit = $this->maxLimit($context);

        $query = QueryDsl::normalize($schema, $dsl, $maxLimit, $entityKey, $allowed);

        $this->assertUserTenant($tenantId, $context);
        $this->authorizeRead($schema, $context);

        $grammar = DB::connection()->getQueryGrammar();
        /** @var list<string|Expression> $selects */
        $selects = [];

        foreach ($query['group_by'] as $field) {
            $selects[] = $field;
        }

        foreach ($query['aggregates'] as $aggregate) {
            $selects[] = DB::raw($this->sql->aggregateExpression($grammar, $aggregate).' as '.$grammar->wrap($aggregate['as']));
        }

        $builder = DB::table($schema->qualifiedTable())->select($selects);
        $this->sql->applyBaseFilters(
            $builder,
            $schema,
            $allowed,
            $query['filters'],
            $query['time_field'],
            $query['date_from'],
            $query['date_to'],
        );
        $this->sql->applyScope($builder, $schema, $allowed, $context, $tenantId);

        if ($query['group_by'] !== []) {
            $builder->groupBy($query['group_by']);
        }

        foreach ($query['order_by'] as [$field, $direction]) {
            $builder->orderBy($field, $direction);
        }

        $builder->limit($query['limit']);

        $rows = [];
        foreach ($builder->get()->all() as $record) {
            /** @var array<string, mixed> $row */
            $row = (array) $record;
            foreach ($query['aggregates'] as $aggregate) {
                $alias = $aggregate['as'];
                if (array_key_exists($alias, $row)) {
                    $row[$alias] = $this->sql->normalizeAggregateValue($aggregate['fn'], $row[$alias]);
                }
            }
            $rows[] = $row;
        }

        $this->audit->sensitive(
            $schema,
            $allowed,
            $this->runReadFields($query),
            'query',
            $context,
        );

        return [
            'entity' => $schema->entityKey,
            'rows' => $rows,
            'total' => count($rows),
            'group_by' => $query['group_by'],
            'aggregates' => $query['aggregates'],
            'limit' => $query['limit'],
        ];
    }

    /**
     * List tenant records with whitelisted fields, filters, search, ordering,
     * data scope and field masking (read_entity / search_records tools).
     *
     * @param  array<string, mixed>  $options
     * @param  array<string, mixed>  $context
     * @return array{entity: string, items: list<array<string, mixed>>, total: int, limit: int}
     */
    public function records(int $tenantId, string $entityKey, array $options, array $context = []): array
    {
        foreach (array_keys($options) as $key) {
            if (! in_array($key, self::RECORD_OPTION_KEYS, true)) {
                throw QueryException::validation(['options.'.$key => ['Option is not allowed.']]);
            }
        }

        $schema = $this->loadSchema($tenantId, $entityKey);
        $allowed = QueryDsl::allowedColumns($schema);
        $maxLimit = $this->maxLimit($context);

        $fields = array_key_exists('fields', $options) && $options['fields'] !== null
            ? QueryDsl::normalizeFields($options['fields'], $allowed, 'fields')
            : $this->defaultFields($schema, $allowed);

        $filters = QueryDsl::normalizeFilters($options['filters'] ?? null, $allowed);
        $range = QueryDsl::normalizeDateRange(
            $options['time_field'] ?? null,
            $options['date_from'] ?? null,
            $options['date_to'] ?? null,
            $allowed,
        );

        if (array_key_exists('order_by', $options) && array_key_exists('order', $options)) {
            throw QueryException::validation(['order_by' => ['Use either order or order_by, not both.']]);
        }
        $orderRaw = $options['order_by'] ?? $options['order'] ?? null;
        $orderable = array_fill_keys(array_keys($allowed), true);
        $orderBy = QueryDsl::normalizeOrderBy($orderRaw, $orderable, 'order_by');
        if ($orderBy === []) {
            $orderBy = [[$schema->primaryKey, 'desc']];
        }

        $limit = QueryDsl::normalizeLimit($options['limit'] ?? null, $maxLimit, min(20, $maxLimit), 'limit');

        $search = null;
        $searchFields = [];
        if (($options['search'] ?? null) !== null) {
            $rawSearch = $options['search'];
            if (! is_string($rawSearch) || trim($rawSearch) === '' || mb_strlen($rawSearch) > 200 || str_contains($rawSearch, "\0")) {
                throw QueryException::validation(['search' => ['search must be a non-empty string of at most 200 characters.']]);
            }
            $search = trim($rawSearch);
            $rawSearchFields = $options['search_fields'] ?? null;
            if (! is_array($rawSearchFields) || ! array_is_list($rawSearchFields) || $rawSearchFields === [] || count($rawSearchFields) > 10) {
                throw QueryException::validation(['search_fields' => ['search_fields must be a non-empty list of at most 10 fields.']]);
            }
            $searchFields = QueryDsl::normalizeFields($rawSearchFields, $allowed, 'search_fields');
        } elseif (array_key_exists('search_fields', $options)) {
            throw QueryException::validation(['search_fields' => ['search_fields requires search.']]);
        }

        $this->assertUserTenant($tenantId, $context);
        $this->authorizeRead($schema, $context);

        /** @var list<string|Expression> $selects */
        $selects = $fields;

        $builder = DB::table($schema->qualifiedTable())->select($selects);
        $this->sql->applyBaseFilters(
            $builder,
            $schema,
            $allowed,
            $filters,
            $range['time_field'],
            $range['date_from'],
            $range['date_to'],
        );

        if ($search !== null) {
            $term = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search).'%';
            $builder->where(function (Builder $group) use ($searchFields, $term): void {
                foreach ($searchFields as $field) {
                    $group->orWhere($field, 'ilike', $term);
                }
            });
        }

        $this->sql->applyScope($builder, $schema, $allowed, $context, $tenantId);

        foreach ($orderBy as [$field, $direction]) {
            $builder->orderBy($field, $direction);
        }
        $builder->limit($limit);

        $rows = [];
        foreach ($builder->get()->all() as $record) {
            /** @var array<string, mixed> $raw */
            $raw = (array) $record;
            $rows[] = $schema->normalizeRow($raw);
        }

        $masked = $this->masker->mask(
            $this->maskUser($tenantId, $context),
            $schema->entityKey,
            $rows,
            array_values($schema->fields),
        );
        $items = [];
        foreach ($masked as $item) {
            if (is_array($item)) {
                /** @var array<string, mixed> $item */
                $items[] = $item;
            }
        }

        $readFields = [...$fields, ...array_map(static fn (array $filter): string => $filter['field'], $filters)];
        $readFields = [...$readFields, ...$searchFields];
        if ($range['time_field'] !== null && ($range['date_from'] !== null || $range['date_to'] !== null)) {
            $readFields[] = $range['time_field'];
        }

        $this->audit->sensitive($schema, $allowed, $readFields, 'records', $context);

        return [
            'entity' => $schema->entityKey,
            'items' => $items,
            'total' => count($items),
            'limit' => $limit,
        ];
    }

    /**
     * Fetch one active tenant record with data scope, field masking and
     * sensitive-read audit (get_record_detail / relation summaries).
     *
     * @param  array<string, mixed>  $context
     * @param  list<mixed>|null  $fields
     * @return array{entity: string, id: int, record: array<string, mixed>}
     */
    public function findOne(int $tenantId, string $entityKey, int $id, array $context = [], ?array $fields = null): array
    {
        if ($id <= 0) {
            throw QueryException::validation(['id' => ['Record id must be a positive integer.']]);
        }

        $schema = $this->loadSchema($tenantId, $entityKey);
        $allowed = QueryDsl::allowedColumns($schema);
        $selected = $fields === null
            ? $this->defaultFields($schema, $allowed)
            : QueryDsl::normalizeFields($fields, $allowed, 'fields');

        $this->assertUserTenant($tenantId, $context);
        $this->authorizeRead($schema, $context);

        /** @var list<string|Expression> $selects */
        $selects = $selected;

        $builder = DB::table($schema->qualifiedTable())
            ->select($selects)
            ->where('tenant_id', $tenantId)
            ->where($schema->primaryKey, $id)
            ->where('record_status', 'active');

        $this->sql->applyScope($builder, $schema, $allowed, $context, $tenantId);

        $record = $builder->first();
        if ($record === null) {
            throw new QueryException('NOT_FOUND', 404, 'Record was not found.');
        }

        /** @var array<string, mixed> $raw */
        $raw = (array) $record;
        $row = $schema->normalizeRow($raw);
        $masked = $this->masker->mask(
            $this->maskUser($tenantId, $context),
            $schema->entityKey,
            $row,
            array_values($schema->fields),
        );

        $this->audit->sensitive($schema, $allowed, $selected, 'detail', $context);

        return [
            'entity' => $schema->entityKey,
            'id' => $id,
            'record' => $masked,
        ];
    }

    private function loadSchema(int $tenantId, string $entityKey): EntitySchema
    {
        if (! QueryDsl::isIdentifier($entityKey)) {
            throw QueryException::validation(['entity' => ['Entity identifier is invalid.']]);
        }

        try {
            return $this->schemas->load($tenantId, $entityKey);
        } catch (RecordException $exception) {
            if (in_array($exception->errorCode, ['ENTITY_NOT_FOUND', 'ENTITY_INVALID'], true)) {
                throw QueryException::validation(['entity' => [$exception->getMessage()]]);
            }

            throw $exception;
        }
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function maxLimit(array $context): int
    {
        $raw = $context['max_limit'] ?? 1000;

        return is_int($raw) ? max(1, min(1000, $raw)) : 1000;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function contextUser(array $context): ?SysUser
    {
        $user = $context['user'] ?? null;

        return $user instanceof SysUser ? $user : null;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function assertUserTenant(int $tenantId, array $context): void
    {
        $user = $this->contextUser($context);

        if ($user !== null && (int) $user->tenant_id !== $tenantId) {
            throw new QueryException('FORBIDDEN', 403, 'Tenant access denied.');
        }
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function authorizeRead(EntitySchema $schema, array $context): void
    {
        if (($context['authorize'] ?? false) !== true) {
            return;
        }

        $user = $this->contextUser($context);
        if ($user === null) {
            return;
        }

        $this->permissions->authorize(
            $user,
            "entity:{$schema->entityKey}:read",
            $schema->entityKey,
            null,
            ['entity' => $schema->entityKey, 'kind' => 'entity'],
        );
    }

    /**
     * @param  array<string, array{type: string, def: array<string, mixed>}>  $allowed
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

    /**
     * @param  array<string, mixed>  $query
     * @return list<string>
     */
    private function runReadFields(array $query): array
    {
        $fields = [];
        $groupBy = is_array($query['group_by'] ?? null) ? $query['group_by'] : [];
        foreach ($groupBy as $field) {
            if (is_string($field)) {
                $fields[] = $field;
            }
        }
        $aggregates = is_array($query['aggregates'] ?? null) ? $query['aggregates'] : [];
        foreach ($aggregates as $aggregate) {
            if (is_array($aggregate) && is_string($aggregate['field'] ?? null)) {
                $fields[] = $aggregate['field'];
            }
        }
        $filters = is_array($query['filters'] ?? null) ? $query['filters'] : [];
        foreach ($filters as $filter) {
            if (is_array($filter) && is_string($filter['field'] ?? null)) {
                $fields[] = $filter['field'];
            }
        }
        if (($query['date_from'] ?? null) !== null || ($query['date_to'] ?? null) !== null) {
            $timeField = $query['time_field'] ?? null;
            if (is_string($timeField)) {
                $fields[] = $timeField;
            }
        }

        return $fields;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function maskUser(int $tenantId, array $context): SysUser
    {
        $user = $this->contextUser($context);
        if ($user !== null) {
            return $user;
        }

        $synthetic = new SysUser;
        $synthetic->forceFill([
            'id' => 0,
            'tenant_id' => $tenantId,
            'status' => 'active',
            'username' => 'agent',
            'name' => 'Agent',
        ]);

        return $synthetic;
    }
}
