<?php

namespace App\Domain\Agent;

use App\Domain\Calendar\WorkCalendarService;
use App\Domain\Config\DictionaryService;
use App\Domain\Pack\PackI18n;
use App\Domain\Query\QueryDsl;
use App\Domain\Query\QueryException;
use App\Domain\Query\QueryService;
use App\Domain\Record\EntitySchema;
use App\Domain\Record\EntitySchemaLoader;
use App\Domain\Record\RecordException;
use App\Models\PackRegistry;
use App\Models\TenantPackBinding;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Read-only tool handlers: read_entity, query_aggregate, search_records,
 * get_record_detail, list_dictionaries, get_work_calendar.
 *
 * All entity reads delegate to QueryService (schema whitelist, bound
 * parameters, DataScope + FieldMasker, sensitive-read B12 audit).
 */
final class ToolReadHandler
{
    private const MAIN_OBJECT_LABEL_FIELDS = ['name', 'title', 'code', 'label'];

    public function __construct(
        private readonly QueryService $queries,
        private readonly EntitySchemaLoader $schemas,
        private readonly DictionaryService $dictionaries,
        private readonly WorkCalendarService $calendar,
    ) {}

    /**
     * @param  array<mixed>  $arguments
     * @return array<string, mixed>
     */
    public function execute(string $tool, array $arguments, ToolContext $context): array
    {
        return match ($tool) {
            'read_entity' => $this->readEntity($arguments, $context),
            'query_aggregate' => $this->queryAggregate($arguments, $context),
            'search_records' => $this->searchRecords($arguments, $context),
            'get_record_detail' => $this->getRecordDetail($arguments, $context),
            'list_dictionaries' => $this->listDictionaries($arguments, $context),
            'get_work_calendar' => $this->getWorkCalendar($arguments, $context),
            default => throw ToolException::error('TOOL_NOT_FOUND', "Tool [{$tool}] is not available."),
        };
    }

    /**
     * @param  array<mixed>  $arguments
     * @return array<string, mixed>
     */
    private function readEntity(array $arguments, ToolContext $context): array
    {
        ToolArguments::assertKeys($arguments, ['entity', 'fields', 'filters', 'order', 'limit']);
        $entity = ToolArguments::identifier($arguments, 'entity');
        $this->assertReadEntity($context, $entity);

        $options = [];
        foreach (['fields', 'filters'] as $key) {
            if (array_key_exists($key, $arguments) && $arguments[$key] !== null) {
                $options[$key] = $arguments[$key];
            }
        }
        if (array_key_exists('order', $arguments) && $arguments['order'] !== null) {
            $options['order_by'] = $arguments['order'];
        }
        if (array_key_exists('limit', $arguments)) {
            $options['limit'] = $arguments['limit'];
        }

        $queryContext = $this->queryContext($context, 'read_entity');
        $queryContext['max_limit'] = 200;

        return $this->queries->records($context->tenantId, $entity, $options, $queryContext);
    }

    /**
     * @param  array<mixed>  $arguments
     * @return array<string, mixed>
     */
    private function queryAggregate(array $arguments, ToolContext $context): array
    {
        ToolArguments::assertKeys($arguments, [
            'entity', 'group_by', 'aggregates', 'filters', 'time_field',
            'date_from', 'date_to', 'order_by', 'limit',
        ]);
        $entity = ToolArguments::identifier($arguments, 'entity');
        $this->assertReadEntity($context, $entity);

        unset($arguments['entity']);
        $queryContext = $this->queryContext($context, 'query_aggregate');
        $queryContext['max_limit'] = 1000;

        return $this->queries->run($context->tenantId, $entity, $arguments, $queryContext);
    }

    /**
     * @param  array<mixed>  $arguments
     * @return array<string, mixed>
     */
    private function searchRecords(array $arguments, ToolContext $context): array
    {
        ToolArguments::assertKeys($arguments, ['q', 'entity', 'limit']);
        $term = ToolArguments::requiredString($arguments, 'q', 200);
        $requestedEntity = null;
        if (array_key_exists('entity', $arguments) && $arguments['entity'] !== null) {
            $requestedEntity = ToolArguments::identifier($arguments, 'entity');
        }

        $main = $this->mainObject($context->tenantId);
        $mainEntity = $main['entity'];
        if ($requestedEntity !== null) {
            $this->assertReadEntity($context, $requestedEntity);
            if ($requestedEntity !== $mainEntity) {
                ToolArguments::invalid('entity', 'Search only supports the active pack main object entity.');
            }
        }
        $this->assertReadEntity($context, $mainEntity);

        try {
            $schema = $this->schemas->load($context->tenantId, $mainEntity);
        } catch (RecordException $exception) {
            if (in_array($exception->errorCode, ['ENTITY_NOT_FOUND', 'ENTITY_INVALID'], true)) {
                throw ToolException::error('SEARCH_UNAVAILABLE', 'Search is not configured for the active pack.');
            }

            throw $exception;
        }

        $searchFields = $this->searchFields($schema, $main);
        if ($searchFields === []) {
            throw ToolException::error('SEARCH_UNAVAILABLE', 'Search is not configured for the active pack.');
        }

        $options = ['search' => $term, 'search_fields' => $searchFields];
        if (array_key_exists('limit', $arguments)) {
            $options['limit'] = $arguments['limit'];
        }

        $queryContext = $this->queryContext($context, 'search_records');
        $queryContext['max_limit'] = 50;

        return $this->queries->records($context->tenantId, $mainEntity, $options, $queryContext);
    }

    /**
     * @param  array<mixed>  $arguments
     * @return array<string, mixed>
     */
    private function getRecordDetail(array $arguments, ToolContext $context): array
    {
        ToolArguments::assertKeys($arguments, ['entity', 'id']);
        $entity = ToolArguments::identifier($arguments, 'entity');
        $this->assertReadEntity($context, $entity);
        $id = ToolArguments::requiredPositiveInt($arguments, 'id');

        $queryContext = $this->queryContext($context, 'get_record_detail');
        $result = $this->queries->findOne($context->tenantId, $entity, $id, $queryContext);
        $schema = $this->schemas->load($context->tenantId, $entity);

        return [
            'entity' => $entity,
            'id' => $id,
            'record' => $result['record'],
            'relations' => $this->relationSummaries($schema, $result['record'], $context, $queryContext),
        ];
    }

    /**
     * @param  array<mixed>  $arguments
     * @return array<string, mixed>
     */
    private function listDictionaries(array $arguments, ToolContext $context): array
    {
        ToolArguments::assertKeys($arguments, ['dict_code', 'include_disabled']);
        $dictCode = ToolArguments::requiredString($arguments, 'dict_code', 64);
        if (preg_match('/^[A-Za-z][A-Za-z0-9_.-]{0,63}$/', $dictCode) !== 1) {
            ToolArguments::invalid('dict_code', 'dict_code is invalid.');
        }
        $includeDisabled = ToolArguments::optionalBool($arguments, 'include_disabled') ?? false;
        $items = $this->dictionaries->listItems($context->tenantId, $dictCode, $includeDisabled);

        $out = [];
        foreach ($items as $item) {
            $out[] = [
                'item_code' => $item->item_code,
                'item_label' => (string) PackI18n::t($item->item_label),
                'sort' => (int) $item->sort,
                'status' => $item->status,
            ];
        }

        return ['dict_code' => $dictCode, 'items' => $out];
    }

    /**
     * @param  array<mixed>  $arguments
     * @return array<string, mixed>
     */
    private function getWorkCalendar(array $arguments, ToolContext $context): array
    {
        ToolArguments::assertKeys($arguments, ['from', 'to', 'dept_id', 'equipment_id']);
        $from = ToolArguments::requiredDate($arguments, 'from');
        $to = ToolArguments::requiredDate($arguments, 'to');
        $start = new DateTimeImmutable($from);
        $end = new DateTimeImmutable($to);
        if ($start > $end) {
            ToolArguments::invalid('to', 'to must be on or after from.');
        }
        if ((int) $start->diff($end)->days > 365) {
            ToolArguments::invalid('to', 'Date range must not exceed 366 days.');
        }
        $deptId = ToolArguments::optionalPositiveInt($arguments, 'dept_id');
        $equipmentId = ToolArguments::optionalPositiveInt($arguments, 'equipment_id');

        $hours = $this->calendar->availableHours($context->tenantId, $from, $to, $deptId, $equipmentId);
        $workdays = 0;
        $cursor = $start;
        while ($cursor <= $end) {
            if ($this->calendar->isWorkday($context->tenantId, $cursor->format('Y-m-d'), $deptId, $equipmentId)) {
                $workdays++;
            }
            $cursor = $cursor->modify('+1 day');
        }

        return [
            'from' => $from,
            'to' => $to,
            'dept_id' => $deptId,
            'equipment_id' => $equipmentId,
            'workdays' => $workdays,
            'available_hours' => $hours,
        ];
    }

    private function assertReadEntity(ToolContext $context, string $entity): void
    {
        if (! $context->canReadEntity($entity)) {
            throw ToolException::notAllowed(
                "Entity [{$entity}] is not allowed for this agent.",
                'entity_not_allowed',
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function queryContext(ToolContext $context, string $tool): array
    {
        $ctx = [
            'user' => $context->user,
            'authorize' => true,
            'operation' => $tool,
            'tool' => $tool,
            'actor_type' => 'ai_agent',
            'actor_id' => null,
        ];

        if ($context->requestId !== null && $context->requestId !== '') {
            $ctx['request_id'] = $context->requestId;
        }
        $sourceRef = $context->effectiveSourceRef();
        if ($sourceRef !== null) {
            $ctx['source_ref'] = $sourceRef;
        }

        return $ctx;
    }

    /**
     * @return array{entity: string, key: string}
     */
    private function mainObject(int $tenantId): array
    {
        $binding = TenantPackBinding::query()
            ->where('tenant_id', $tenantId)
            ->where('binding_status', 'active')
            ->orderByDesc('id')
            ->first();

        if (! $binding instanceof TenantPackBinding) {
            throw ToolException::error('SEARCH_UNAVAILABLE', 'Search is not configured for the active pack.');
        }

        $registry = PackRegistry::query()
            ->where('pack_id', $binding->pack_id)
            ->where('version', $binding->pack_version)
            ->first();
        $manifest = $registry instanceof PackRegistry ? $registry->manifest : null;
        $main = is_array($manifest) ? ($manifest['main_object'] ?? null) : null;

        if (! is_array($main)) {
            throw ToolException::error('SEARCH_UNAVAILABLE', 'Search is not configured for the active pack.');
        }

        $key = $main['key'] ?? null;
        $entity = $main['entity'] ?? null;
        if (! is_string($key) || ! QueryDsl::isIdentifier($key) || ! is_string($entity) || ! QueryDsl::isIdentifier($entity)) {
            throw ToolException::error('SEARCH_UNAVAILABLE', 'Search is not configured for the active pack.');
        }

        return ['entity' => $entity, 'key' => $key];
    }

    /**
     * @param  array{entity: string, key: string}  $main
     * @return list<string>
     */
    private function searchFields(EntitySchema $schema, array $main): array
    {
        $candidates = [$main['key'], 'name', 'title', 'code'];
        foreach (array_keys($schema->fields) as $field) {
            if (str_ends_with($field, '_no') || str_ends_with($field, '_code')) {
                $candidates[] = $field;
            }
        }

        $fields = [];
        foreach ($candidates as $field) {
            if (in_array($field, $fields, true)) {
                continue;
            }
            $definition = $schema->field($field);
            if ($definition === null || ! $schema->hasColumn($field)) {
                continue;
            }
            $type = $definition['type'] ?? null;
            if (! is_string($type) || ! in_array($type, ['string', 'text', 'enum'], true)) {
                continue;
            }
            if (QueryDsl::isSensitive($definition)) {
                continue;
            }
            $fields[] = $field;
            if (count($fields) >= 10) {
                break;
            }
        }

        return $fields;
    }

    /**
     * Restricted relation summaries: sys_user -> {label} only (never
     * mobile/email); whitelisted entities -> masked label only. Missing or
     * out-of-scope targets are omitted.
     *
     * @param  array<string, mixed>  $record
     * @param  array<string, mixed>  $queryContext
     * @return list<array<string, mixed>>
     */
    private function relationSummaries(EntitySchema $schema, array $record, ToolContext $context, array $queryContext): array
    {
        $relations = [];

        foreach ($schema->fields as $field => $definition) {
            if (($definition['type'] ?? null) !== 'reference') {
                continue;
            }
            $value = $record[$field] ?? null;
            if (! is_int($value) || $value <= 0) {
                continue;
            }
            $ref = $definition['ref'] ?? null;
            if (! is_string($ref) || $ref === '') {
                continue;
            }

            if ($ref === 'sys_user') {
                $label = $this->userLabel($context->tenantId, $value);
                if ($label !== null) {
                    $relations[] = ['field' => $field, 'ref' => $ref, 'id' => $value, 'label' => $label];
                }

                continue;
            }

            if ($ref !== $schema->entityKey && ! $context->canReadEntity($ref)) {
                continue;
            }

            $label = $this->entityLabel($context, $ref, $value, $queryContext);
            if ($label !== false) {
                $relations[] = ['field' => $field, 'ref' => $ref, 'id' => $value, 'label' => $label];
            }
        }

        return $relations;
    }

    private function userLabel(int $tenantId, int $userId): ?string
    {
        $row = DB::table('core.sys_user')
            ->where('tenant_id', $tenantId)
            ->where('id', $userId)
            ->first(['username', 'name']);

        if ($row === null) {
            return null;
        }

        $name = isset($row->name) && is_string($row->name) ? trim($row->name) : '';
        if ($name !== '') {
            return $name;
        }

        return isset($row->username) && is_string($row->username) ? $row->username : null;
    }

    /**
     * @param  array<string, mixed>  $queryContext
     * @return string|null|false false when the target is missing or out of scope
     */
    private function entityLabel(ToolContext $context, string $ref, int $id, array $queryContext): string|null|false
    {
        try {
            $schema = $this->schemas->load($context->tenantId, $ref);
            $allowed = QueryDsl::allowedColumns($schema);
            $fields = ['id'];
            $labelField = null;
            foreach (self::MAIN_OBJECT_LABEL_FIELDS as $candidate) {
                if (isset($allowed[$candidate])) {
                    $fields[] = $candidate;
                    $labelField = $candidate;

                    break;
                }
            }
            $found = $this->queries->findOne($context->tenantId, $ref, $id, $queryContext, $fields);
        } catch (RecordException|QueryException) {
            return false;
        }

        if ($labelField === null) {
            return null;
        }
        $value = $found['record'][$labelField] ?? null;

        return is_scalar($value) ? (string) $value : null;
    }
}
