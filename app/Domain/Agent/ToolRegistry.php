<?php

namespace App\Domain\Agent;

/**
 * Static registry of agent tools with JSON-schema-like input contracts for
 * future LLM function calling. definitionsFor() filters by ToolContext
 * whitelists so AgentRunner only exposes permitted tools to the model.
 */
final class ToolRegistry
{
    public const READ_TOOLS = [
        'read_entity',
        'query_aggregate',
        'search_records',
        'get_record_detail',
        'list_dictionaries',
        'get_work_calendar',
    ];

    public const WRITE_TOOLS = [
        'update_ai_summary',
        'update_ai_impact_summary',
        'create_outbox_notification',
    ];

    private const ENTITY_READ_TOOLS = [
        'read_entity',
        'query_aggregate',
        'search_records',
        'get_record_detail',
    ];

    public function isKnown(string $tool): bool
    {
        return in_array($tool, [...self::READ_TOOLS, ...self::WRITE_TOOLS], true);
    }

    public function isReadTool(string $tool): bool
    {
        return in_array($tool, self::READ_TOOLS, true);
    }

    public function isWriteTool(string $tool): bool
    {
        return in_array($tool, self::WRITE_TOOLS, true);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        return [
            $this->readEntity(),
            $this->queryAggregate(),
            $this->searchRecords(),
            $this->getRecordDetail(),
            $this->listDictionaries(),
            $this->getWorkCalendar(),
            $this->updateAiSummary(),
            $this->updateAiImpactSummary(),
            $this->createOutboxNotification(),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function definitionsFor(ToolContext $context): array
    {
        $definitions = [];

        foreach ($this->all() as $definition) {
            $name = (string) $definition['name'];

            if (in_array($name, self::ENTITY_READ_TOOLS, true)) {
                if ($context->readEntities !== []) {
                    $definitions[] = $definition;
                }

                continue;
            }

            if ($this->isWriteTool($name)) {
                if (in_array($name, $context->writeTools, true)) {
                    $definitions[] = $definition;
                }

                continue;
            }

            $definitions[] = $definition;
        }

        return $definitions;
    }

    /**
     * @param  array<string, mixed>  $properties
     * @param  list<string>  $required
     * @return array<string, mixed>
     */
    private function schema(string $name, string $type, string $description, array $properties, array $required): array
    {
        return [
            'name' => $name,
            'type' => $type,
            'description' => $description,
            'input_schema' => [
                'type' => 'object',
                'properties' => $properties,
                'required' => $required,
                'additionalProperties' => false,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function readEntity(): array
    {
        return $this->schema(
            'read_entity',
            'read',
            'Read active records of an allowed entity with optional filters, ordering and field masking (limit <= 200).',
            [
                'entity' => ['type' => 'string', 'description' => 'Entity key from the agent read_entities whitelist'],
                'fields' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Optional whitelisted field keys'],
                'filters' => ['type' => 'array', 'items' => ['type' => 'object'], 'description' => 'DSL filters [{field, op, value}]'],
                'order' => ['type' => 'array', 'description' => 'Order pairs [[field, "asc"|"desc"]]'],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200],
            ],
            ['entity'],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function queryAggregate(): array
    {
        return $this->schema(
            'query_aggregate',
            'read',
            'Run a read-only aggregate query (count/sum/avg/min/max) with group_by, filters, date range, order_by and limit <= 1000.',
            [
                'entity' => ['type' => 'string'],
                'group_by' => ['type' => 'array', 'items' => ['type' => 'string']],
                'aggregates' => ['type' => 'array', 'items' => ['type' => 'object']],
                'filters' => ['type' => 'array', 'items' => ['type' => 'object']],
                'time_field' => ['type' => 'string'],
                'date_from' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
                'date_to' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
                'order_by' => ['type' => 'array'],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1000],
            ],
            ['entity', 'aggregates'],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function searchRecords(): array
    {
        return $this->schema(
            'search_records',
            'read',
            'Search the active pack main-object entity by its code/name/order-no fields (limit <= 50).',
            [
                'q' => ['type' => 'string', 'description' => 'Search text (1..200 chars)'],
                'entity' => ['type' => 'string', 'description' => 'Optional; must match the pack main object entity'],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50],
            ],
            ['q'],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function getRecordDetail(): array
    {
        return $this->schema(
            'get_record_detail',
            'read',
            'Fetch one active record of an allowed entity with masked fields and restricted relation summaries.',
            [
                'entity' => ['type' => 'string'],
                'id' => ['type' => 'integer', 'minimum' => 1],
            ],
            ['entity', 'id'],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function listDictionaries(): array
    {
        return $this->schema(
            'list_dictionaries',
            'read',
            'List enabled dictionary items for a dictionary code in the current tenant.',
            [
                'dict_code' => ['type' => 'string'],
                'include_disabled' => ['type' => 'boolean'],
            ],
            ['dict_code'],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function getWorkCalendar(): array
    {
        return $this->schema(
            'get_work_calendar',
            'read',
            'Compute inclusive workdays and available work hours for a date range (<= 366 days), optionally scoped by department or equipment.',
            [
                'from' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
                'to' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
                'dept_id' => ['type' => 'integer', 'minimum' => 1],
                'equipment_id' => ['type' => 'integer', 'minimum' => 1],
            ],
            ['from', 'to'],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function updateAiSummary(): array
    {
        return $this->schema(
            'update_ai_summary',
            'write',
            'Write the AI summary field (ai_summary or a schema field marked ai: true) on one existing record via RecordService.',
            [
                'entity' => ['type' => 'string'],
                'id' => ['type' => 'integer', 'minimum' => 1],
                'summary' => ['type' => 'string', 'maxLength' => 4000],
                'field' => ['type' => 'string', 'description' => 'Defaults to ai_summary; must be an AI-only string field'],
            ],
            ['entity', 'id', 'summary'],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function updateAiImpactSummary(): array
    {
        return $this->schema(
            'update_ai_impact_summary',
            'write',
            'Write the AI impact summary field (ai_impact_summary or a schema field marked ai: true) on one existing record via RecordService.',
            [
                'entity' => ['type' => 'string'],
                'id' => ['type' => 'integer', 'minimum' => 1],
                'summary' => ['type' => 'string', 'maxLength' => 4000],
                'field' => ['type' => 'string', 'description' => 'Defaults to ai_impact_summary; must be an AI-only string field'],
            ],
            ['entity', 'id', 'summary'],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function createOutboxNotification(): array
    {
        return $this->schema(
            'create_outbox_notification',
            'write',
            'Enqueue an internal notification through the notification gateway (no direct external send).',
            [
                'rule_node' => ['type' => 'string'],
                'recipients' => ['type' => 'array', 'items' => ['type' => 'object'], 'description' => 'User ids or {type: user|role|partner, id}'],
                'template' => ['type' => 'string'],
                'vars' => ['type' => 'object', 'description' => 'Scalar template variables'],
                'object_ref' => ['type' => ['string', 'object'], 'description' => 'Optional string or {entity, id} reference'],
            ],
            ['rule_node', 'recipients', 'template'],
        );
    }
}
