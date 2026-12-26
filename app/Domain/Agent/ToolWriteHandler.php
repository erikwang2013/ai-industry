<?php

namespace App\Domain\Agent;

use App\Domain\Agent\Contracts\NotificationGateway;
use App\Domain\Audit\OperationLogger;
use App\Domain\Auth\Rbac\DataScope;
use App\Domain\Record\EntitySchema;
use App\Domain\Record\EntitySchemaLoader;
use App\Domain\Record\RecordService;
use App\Domain\Record\RecordStore;
use App\Domain\Record\WriteContext;
use App\Models\TenantPackBinding;
use Throwable;

/**
 * Write tool handlers: update_ai_summary, update_ai_impact_summary,
 * create_outbox_notification.
 *
 * AI field writes always go through RecordService + WriteContext(ai_agent),
 * restricted to AI-only string fields; human fields, status, status codes and
 * version can never be written. Notifications go through NotificationGateway.
 */
final class ToolWriteHandler
{
    private const AI_SUMMARY_FIELDS = ['ai_summary', 'ai_impact_summary'];

    private const FORBIDDEN_FIELD_PATTERN = '/(^|_)(status|state|states|approval|approvals|approve|approved|approver|version|record_status|qty|quantity|quantities)(_|$)/';

    private const RECIPIENT_TYPES = ['user', 'role', 'partner'];

    public function __construct(
        private readonly EntitySchemaLoader $schemas,
        private readonly RecordService $records,
        private readonly RecordStore $store,
        private readonly DataScope $dataScope,
        private readonly NotificationGateway $notifications,
        private readonly OperationLogger $logger,
    ) {}

    /**
     * @param  array<mixed>  $arguments
     * @return array<string, mixed>
     */
    public function execute(string $tool, array $arguments, ToolContext $context): array
    {
        return match ($tool) {
            'update_ai_summary' => $this->updateAiSummary($arguments, $context, $tool, 'ai_summary'),
            'update_ai_impact_summary' => $this->updateAiSummary($arguments, $context, $tool, 'ai_impact_summary'),
            'create_outbox_notification' => $this->createOutboxNotification($arguments, $context, $tool),
            default => throw ToolException::error('TOOL_NOT_FOUND', "Tool [{$tool}] is not available."),
        };
    }

    /**
     * @param  array<mixed>  $arguments
     * @return array<string, mixed>
     */
    private function updateAiSummary(array $arguments, ToolContext $context, string $tool, string $defaultField): array
    {
        $this->assertWriteTool($context, $tool);
        ToolArguments::assertKeys($arguments, ['entity', 'id', 'summary', 'field']);
        $entity = ToolArguments::identifier($arguments, 'entity');
        $id = ToolArguments::requiredPositiveInt($arguments, 'id');

        $rawSummary = $arguments['summary'] ?? null;
        if (! is_string($rawSummary)) {
            ToolArguments::invalid('summary', 'summary must be a string.');
        }
        $summary = trim($rawSummary);
        if ($summary === '' || mb_strlen($summary) > 4000 || str_contains($summary, "\0")) {
            ToolArguments::invalid('summary', 'summary must be 1..4000 characters.');
        }

        $field = $defaultField;
        if (array_key_exists('field', $arguments) && $arguments['field'] !== null) {
            $field = ToolArguments::requiredString($arguments, 'field', 63);
            if (preg_match(ToolArguments::IDENTIFIER_PATTERN, $field) !== 1) {
                ToolArguments::invalid('field', 'field identifier is invalid.');
            }
        }

        $schema = $this->schemas->load($context->tenantId, $entity);
        $this->assertAiField($schema, $field);

        $record = $this->store->findActive($schema, $id);
        if ($context->user !== null
            && ! $this->dataScope->matchesRecord($context->user, $entity, $record, 'update')) {
            throw new ToolException('FORBIDDEN', 'Record is outside your data scope.', [], 'data_scope_denied');
        }

        $writeContext = WriteContext::aiAgent(
            $context->tenantId,
            $context->agentRunId,
            $context->requestId,
            $context->sourceRef,
        );
        $result = $this->records->update(
            $writeContext,
            $entity,
            $id,
            [$field => $summary],
            (int) ($record['version'] ?? 1),
        );

        return [
            'entity' => $entity,
            'id' => $id,
            'field' => $field,
            'summary' => $summary,
            'version' => (int) ($result['record']['version'] ?? 0),
        ];
    }

    /**
     * @param  array<mixed>  $arguments
     * @return array<string, mixed>
     */
    private function createOutboxNotification(array $arguments, ToolContext $context, string $tool): array
    {
        $this->assertWriteTool($context, $tool);
        ToolArguments::assertKeys($arguments, ['rule_node', 'recipients', 'template', 'vars', 'object_ref']);

        $ruleNode = ToolArguments::requiredString($arguments, 'rule_node', 100);
        if (preg_match('/^[A-Za-z][A-Za-z0-9_.:-]{0,99}$/', $ruleNode) !== 1) {
            ToolArguments::invalid('rule_node', 'rule_node is invalid.');
        }
        $template = ToolArguments::requiredString($arguments, 'template', 64);
        if (preg_match('/^[A-Za-z][A-Za-z0-9_.-]{0,63}$/', $template) !== 1) {
            ToolArguments::invalid('template', 'template is invalid.');
        }
        $recipients = $this->normalizeRecipients($arguments['recipients'] ?? null);
        $vars = $this->normalizeVars($arguments['vars'] ?? null);
        $objectRef = $this->normalizeObjectRef($arguments['object_ref'] ?? null);

        $sourceRef = $context->effectiveSourceRef();
        $notifyContext = [
            'template_code' => $template,
            'object_ref' => $objectRef,
            'agent_code' => $context->agentCode,
            'agent_run_id' => $context->agentRunId,
            'source_ref' => $sourceRef,
            'request_id' => $context->requestId,
            'user_id' => $context->user !== null ? (int) $context->user->id : null,
        ];

        try {
            $result = $this->notifications->notify(
                $context->tenantId,
                $ruleNode,
                $recipients,
                $vars,
                $notifyContext,
            );
        } catch (Throwable) {
            throw ToolException::error('NOTIFICATION_FAILED', 'Notification could not be queued.');
        }

        $overrides = [
            'tenant_id' => $context->tenantId,
            'actor_type' => 'ai_agent',
            'actor_id' => null,
        ];
        if ($context->requestId !== null && $context->requestId !== '') {
            $overrides['request_id'] = $context->requestId;
        }
        $pack = $this->activePack($context->tenantId);
        if ($pack !== null) {
            $overrides['pack_id'] = $pack['pack_id'];
            $overrides['pack_version'] = $pack['pack_version'];
        }

        $this->logger->log(
            action: 'notification.outbox.create',
            objectType: 'notification_outbox',
            objectId: $ruleNode,
            after: [
                'rule_node' => $ruleNode,
                'template_code' => $template,
                'recipient_count' => count($recipients),
                'recipient_types' => array_values(array_unique(array_column($recipients, 'type'))),
                'object_ref' => $objectRef,
                'agent_code' => $context->agentCode,
                'agent_run_id' => $context->agentRunId,
                'source_ref' => $sourceRef,
            ],
            overrides: $overrides,
        );

        return [
            'rule_node' => $ruleNode,
            'template' => $template,
            'recipients' => $recipients,
            'object_ref' => $objectRef,
            'result' => $result,
        ];
    }

    private function assertWriteTool(ToolContext $context, string $tool): void
    {
        if (! $context->canUseWriteTool($tool)) {
            throw ToolException::notAllowed(
                "Write tool [{$tool}] is not allowed for this agent.",
                'write_tool_not_allowed',
            );
        }
    }

    private function assertAiField(EntitySchema $schema, string $field): void
    {
        if ($schema->isSystemColumn($field)
            || preg_match(self::FORBIDDEN_FIELD_PATTERN, $field) === 1
            || ! $schema->hasColumn($field)) {
            throw ToolException::fieldNotAllowed($field);
        }

        $definition = $schema->field($field);
        if ($definition === null) {
            throw ToolException::fieldNotAllowed($field);
        }
        $type = $definition['type'] ?? null;
        if (! is_string($type) || ! in_array($type, ['string', 'text'], true)) {
            throw ToolException::fieldNotAllowed($field);
        }

        $aiFlag = $definition['ai'] ?? null;
        $isNamedAi = in_array($field, self::AI_SUMMARY_FIELDS, true) && $aiFlag !== false;
        $isDeclaredAi = $aiFlag === true;
        if (! $isNamedAi && ! $isDeclaredAi) {
            throw ToolException::fieldNotAllowed($field);
        }
    }

    /**
     * @return list<array{type: string, id: int}>
     */
    private function normalizeRecipients(mixed $raw): array
    {
        if (! is_array($raw) || ! array_is_list($raw) || $raw === [] || count($raw) > 50) {
            ToolArguments::invalid('recipients', 'recipients must be a non-empty list of at most 50 entries.');
        }

        $result = [];
        foreach ($raw as $item) {
            if (is_int($item)) {
                $result[] = ['type' => 'user', 'id' => ToolArguments::positiveInt($item, 'recipients')];

                continue;
            }
            if (! is_array($item) || array_is_list($item)) {
                ToolArguments::invalid('recipients', 'Each recipient must be a positive user id or a {type, id} object.');
            }

            if (array_key_exists('type', $item) || array_key_exists('id', $item)) {
                if (array_diff_key($item, ['type' => true, 'id' => true]) !== []) {
                    ToolArguments::invalid('recipients', 'Each recipient must be a positive user id or a {type, id} object.');
                }
                $type = $item['type'] ?? null;
                if (! is_string($type) || ! in_array($type, self::RECIPIENT_TYPES, true)) {
                    ToolArguments::invalid('recipients', 'Recipient type must be user, role or partner.');
                }
                $id = ToolArguments::positiveInt($item['id'] ?? null, 'recipients');
                $result[] = ['type' => $type, 'id' => $id];

                continue;
            }

            $shorthand = ['user_id' => 'user', 'role_id' => 'role', 'partner_id' => 'partner'];
            $matched = null;
            foreach ($shorthand as $key => $type) {
                if (array_key_exists($key, $item)) {
                    $matched = [$key, $type];

                    break;
                }
            }
            if ($matched === null || count($item) !== 1) {
                ToolArguments::invalid('recipients', 'Each recipient must be a positive user id or a {type, id} object.');
            }
            $id = ToolArguments::positiveInt($item[$matched[0]], 'recipients');
            $result[] = ['type' => $matched[1], 'id' => $id];
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function normalizeVars(mixed $raw): array
    {
        if ($raw === null) {
            return [];
        }
        if (! is_array($raw) || ($raw !== [] && array_is_list($raw)) || count($raw) > 50) {
            ToolArguments::invalid('vars', 'vars must be an object of at most 50 keys.');
        }

        $vars = [];
        foreach ($raw as $key => $value) {
            if (! is_string($key) || preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/', $key) !== 1) {
                ToolArguments::invalid('vars', 'vars keys must be valid identifiers.');
            }
            if (is_string($value)) {
                if (mb_strlen($value) > 500 || str_contains($value, "\0")) {
                    ToolArguments::invalid('vars', "vars.{$key} must be at most 500 characters.");
                }
            } elseif (! is_int($value) && ! is_float($value) && ! is_bool($value) && $value !== null) {
                ToolArguments::invalid('vars', "vars.{$key} must be a scalar value.");
            }
            $vars[$key] = $value;
        }

        return $vars;
    }

    /**
     * @return array{entity: string, id: int}|string|null
     */
    private function normalizeObjectRef(mixed $raw): array|string|null
    {
        if ($raw === null) {
            return null;
        }
        if (is_string($raw)) {
            $value = trim($raw);
            if ($value === '' || mb_strlen($value) > 128 || str_contains($value, "\0")) {
                ToolArguments::invalid('object_ref', 'object_ref must be 1..128 characters.');
            }

            return $value;
        }
        if (! is_array($raw) || array_is_list($raw)) {
            ToolArguments::invalid('object_ref', 'object_ref must be a string or {entity, id}.');
        }
        ToolArguments::assertKeys($raw, ['entity', 'id']);
        $entity = $raw['entity'] ?? null;
        if (! is_string($entity) || preg_match(ToolArguments::IDENTIFIER_PATTERN, $entity) !== 1) {
            ToolArguments::invalid('object_ref', 'object_ref.entity identifier is invalid.');
        }

        return ['entity' => $entity, 'id' => ToolArguments::positiveInt($raw['id'] ?? null, 'object_ref')];
    }

    /**
     * @return array{pack_id: string, pack_version: string}|null
     */
    private function activePack(int $tenantId): ?array
    {
        $binding = TenantPackBinding::query()
            ->where('tenant_id', $tenantId)
            ->where('binding_status', 'active')
            ->orderByDesc('id')
            ->first();

        if (! $binding instanceof TenantPackBinding) {
            return null;
        }

        return [
            'pack_id' => (string) $binding->pack_id,
            'pack_version' => (string) $binding->pack_version,
        ];
    }
}
