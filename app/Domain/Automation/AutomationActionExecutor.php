<?php

namespace App\Domain\Automation;

use App\Domain\Approval\ApprovalService;
use App\Domain\Automation\Contracts\AgentRunDispatcher;
use App\Domain\Automation\Contracts\NotificationSender;
use App\Domain\Flow\StateDefinitionLoader;
use App\Domain\Flow\StateDefinitionNotFoundException;
use App\Domain\Record\EntitySchema;
use App\Domain\Record\EntitySchemaLoader;
use App\Domain\Record\RecordService;
use App\Domain\Record\WriteContext;
use App\Models\SysUser;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\DB;

/**
 * Executes whitelisted automation actions as actor_type=automation through
 * RecordService/WriteContext (same field whitelist, validation, idempotency
 * and state-machine constraints as human writes). Notification and agent
 * actions delegate to their contract boundaries.
 */
final class AutomationActionExecutor
{
    public function __construct(
        private readonly RecordService $records,
        private readonly EntitySchemaLoader $schemas,
        private readonly StateDefinitionLoader $stateDefinitions,
        private readonly NotificationSender $notifications,
        private readonly AgentRunDispatcher $agents,
        private readonly Container $container,
    ) {}

    /**
     * @param  array<string, mixed>  $rule
     * @param  array<string, mixed>  $action
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function execute(int $tenantId, array $rule, array $action, array $context, string $trigger, string $requestId): array
    {
        $type = is_string($action['type'] ?? null) ? $action['type'] : '';
        $ruleCode = is_string($rule['code'] ?? null) ? $rule['code'] : '';
        $writeContext = WriteContext::system($tenantId, 'automation');

        return match ($type) {
            'create_record' => $this->createRecord($writeContext, $action, $context, false),
            'create_task' => $this->createRecord($writeContext, $action, $context, true),
            'update_record' => $this->updateRecord($writeContext, $tenantId, $action, $context),
            'transition' => $this->transition($writeContext, $action, $context),
            'update_ai_field' => $this->updateAiField($writeContext, $tenantId, $action, $context),
            'notify' => $this->notify($tenantId, $rule, $ruleCode, $action, $context, $trigger, $requestId),
            'create_approval' => $this->createApproval($tenantId, $action, $context),
            'invoke_agent' => $this->invokeAgent($tenantId, $ruleCode, $action, $context, $trigger, $requestId),
            'call_webhook' => throw AutomationException::denied(
                AutomationException::WEBHOOK_DISABLED,
                'call_webhook is disabled by default; external network calls are not allowed inside the automation transaction.',
            ),
            default => throw AutomationException::failed(AutomationException::ACTION_FAILED, "Unsupported automation action [{$type}]."),
        };
    }

    /**
     * @param  array<string, mixed>  $action
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function createRecord(WriteContext $ctx, array $action, array $context, bool $isTask): array
    {
        $entity = $this->requireEntity($action);
        $data = $this->renderMap($action['data'] ?? [], $context);

        if ($isTask) {
            $assigneeField = $action['assignee_field'] ?? null;

            if (is_string($assigneeField) && $assigneeField !== '') {
                foreach (['assignee_id', 'assignee'] as $source) {
                    if (array_key_exists($source, $action) && ! array_key_exists($assigneeField, $data)) {
                        $data[$assigneeField] = AutomationTemplate::render($action[$source], $context);
                    }
                }
            }
        }

        $result = $this->records->create($ctx, $entity, $data);

        return [
            'type' => $isTask ? 'create_task' : 'create_record',
            'entity' => $entity,
            'record' => $result['record'],
        ];
    }

    /**
     * @param  array<string, mixed>  $action
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function updateRecord(WriteContext $ctx, int $tenantId, array $action, array $context): array
    {
        $entity = $this->requireEntity($action);
        $id = $this->resolveRecordId($action, $entity, $context);
        $data = $this->renderMap($action['data'] ?? [], $context);

        if ($data === []) {
            throw AutomationException::failed(AutomationException::ACTION_FAILED, 'update_record requires data.');
        }

        $statusField = $this->stateStatusField($tenantId, $entity);

        if ($statusField !== null && array_key_exists($statusField, $data)) {
            throw AutomationException::denied(
                AutomationException::STATUS_REQUIRES_TRANSITION,
                "Status field [{$entity}.{$statusField}] must be changed through the transition action.",
            );
        }

        [$schema, $record] = $this->findRecord($tenantId, $entity, $id);
        $version = (int) ($record['version'] ?? 1);
        $result = $this->records->update($ctx, $entity, $id, $data, $version);

        return [
            'type' => 'update_record',
            'entity' => $entity,
            'id' => $id,
            'version' => $version,
            'record' => $result['record'],
        ];
    }

    /**
     * @param  array<string, mixed>  $action
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function transition(WriteContext $ctx, array $action, array $context): array
    {
        $entity = $this->requireEntity($action);
        $id = $this->resolveRecordId($action, $entity, $context);
        $transition = $action['action'] ?? null;

        if (! is_string($transition) || $transition === '') {
            throw AutomationException::failed(AutomationException::ACTION_FAILED, 'transition requires an action code.');
        }

        $payload = $this->renderMap($action['payload'] ?? $action['data'] ?? [], $context);
        $result = $this->records->action($ctx, $entity, $id, $transition, $payload, null, null, [
            'actor_type' => 'automation',
            'actor_id' => null,
        ]);

        return [
            'type' => 'transition',
            'entity' => $entity,
            'id' => $id,
            'action' => $transition,
            'record' => $result['record'],
        ];
    }

    /**
     * @param  array<string, mixed>  $action
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function updateAiField(WriteContext $ctx, int $tenantId, array $action, array $context): array
    {
        $entity = $this->requireEntity($action);
        $field = AutomationTemplate::render($action['field'] ?? null, $context);

        if (! is_string($field) || $field === '') {
            throw AutomationException::failed(AutomationException::ACTION_FAILED, 'update_ai_field requires a field name.');
        }

        $schema = $this->schemas->load($tenantId, $entity);
        $fieldDef = $schema->field($field);
        $statusField = $this->stateStatusField($tenantId, $entity);
        $declaredAi = is_array($fieldDef) && ($fieldDef['ai'] ?? false) === true;
        $aiField = str_starts_with($field, 'ai_') || $declaredAi;

        if ($fieldDef === null
            || ! $aiField
            || $schema->isSystemColumn($field)
            || ! $schema->hasColumn($field)
            || ($fieldDef['type'] ?? null) === 'computed'
            || in_array($field, ['status', 'record_status', 'version'], true)
            || $field === $statusField) {
            throw AutomationException::denied(
                AutomationException::AI_FIELD_FORBIDDEN,
                "update_ai_field target [{$entity}.{$field}] is not an AI-only field.",
            );
        }

        $id = $this->resolveRecordId($action, $entity, $context);
        [, $record] = $this->findRecord($tenantId, $entity, $id);
        $version = (int) ($record['version'] ?? 1);
        $value = AutomationTemplate::render($action['value'] ?? null, $context);
        $result = $this->records->update($ctx, $entity, $id, [$field => $value], $version);

        return [
            'type' => 'update_ai_field',
            'entity' => $entity,
            'id' => $id,
            'field' => $field,
            'record' => $result['record'],
        ];
    }

    /**
     * @param  array<string, mixed>  $rule
     * @param  array<string, mixed>  $action
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function notify(int $tenantId, array $rule, string $ruleCode, array $action, array $context, string $trigger, string $requestId): array
    {
        $ruleNodeRaw = $action['rule_node'] ?? $action['template'] ?? $ruleCode;
        $ruleNode = AutomationTemplate::render($ruleNodeRaw, $context);

        if (! is_string($ruleNode) || trim($ruleNode) === '') {
            throw AutomationException::failed(AutomationException::INVALID_RECIPIENTS, 'notify requires a rule_node.');
        }

        $recipients = [];
        $rawRecipients = $action['recipients'] ?? [];

        if (! is_array($rawRecipients)) {
            throw AutomationException::failed(AutomationException::INVALID_RECIPIENTS, 'notify recipients must be a list.');
        }

        foreach ($rawRecipients as $rawRecipient) {
            foreach ($this->normalizeRecipient(AutomationTemplate::render($rawRecipient, $context)) as $recipient) {
                $recipients[] = $recipient;
            }
        }

        if ($recipients === []) {
            throw AutomationException::failed(AutomationException::INVALID_RECIPIENTS, 'notify resolved to no recipients.');
        }

        $actionVars = $action['vars'] ?? [];

        if (! is_array($actionVars)) {
            throw AutomationException::failed(AutomationException::ACTION_FAILED, 'notify vars must be a mapping.');
        }

        $vars = $this->renderMap($actionVars, $context);
        $reserved = ['record', 'before', 'after', 'rule', 'threshold', 'event', 'now', 'now_datetime', 'trigger_entity'];

        foreach ($context as $key => $value) {
            if (! in_array($key, $reserved, true) && ! array_key_exists($key, $vars) && (is_scalar($value) || $value === null)) {
                $vars[$key] = $value;
            }
        }

        $entity = is_string($context['trigger_entity'] ?? null) ? $context['trigger_entity'] : null;
        $vars = array_merge($vars, [
            'record' => $context['record'] ?? [],
            'before' => $context['before'] ?? [],
            'after' => $context['after'] ?? [],
            'rule' => ['code' => $ruleCode, 'name' => $rule['name'] ?? $ruleCode],
            'entity' => $entity,
            'now' => $context['now'] ?? now()->toDateString(),
        ]);

        $template = isset($action['template']) ? AutomationTemplate::render($action['template'], $context) : null;
        $notificationContext = [
            'rule_code' => $ruleCode,
            'rule_node' => $ruleNode,
            'trigger' => $trigger,
            'entity' => $entity,
            'record_id' => $this->contextRecordId($context),
            'request_id' => $requestId,
            'event' => $context['event'] ?? null,
            'template' => is_string($template) ? $template : null,
        ];

        $result = $this->notifications->notify($tenantId, $ruleNode, $recipients, $vars, $notificationContext);

        return [
            'type' => 'notify',
            'rule_node' => $ruleNode,
            'recipients' => $recipients,
            'result' => $result,
        ];
    }

    /**
     * @param  array<string, mixed>  $action
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function createApproval(int $tenantId, array $action, array $context): array
    {
        $businessType = AutomationTemplate::render($action['business_type'] ?? null, $context);

        if (! is_string($businessType) || trim($businessType) === '') {
            throw AutomationException::failed(AutomationException::ACTION_FAILED, 'create_approval requires business_type.');
        }

        $businessIdRaw = AutomationTemplate::render($action['business_id'] ?? null, $context);

        if (is_string($businessIdRaw) && ctype_digit($businessIdRaw)) {
            $businessIdRaw = (int) $businessIdRaw;
        }

        if (! is_int($businessIdRaw) || $businessIdRaw <= 0) {
            throw AutomationException::failed(AutomationException::ACTION_FAILED, 'create_approval resolved an invalid business_id.');
        }

        $routeContext = $this->renderMap($action['route_context'] ?? $action['context'] ?? [], $context);
        $comment = null;

        if (array_key_exists('comment', $action)) {
            $renderedComment = AutomationTemplate::render($action['comment'], $context);

            if ($renderedComment !== null && ! is_string($renderedComment)) {
                throw AutomationException::failed(AutomationException::ACTION_FAILED, 'create_approval comment must be a string.');
            }

            $comment = $renderedComment;
        }

        // ApprovalService requires a SysUser actor; system automation submits as id 0.
        $submitter = new SysUser;
        $submitter->forceFill([
            'id' => 0,
            'tenant_id' => $tenantId,
            'status' => 'active',
        ]);

        /** @var ApprovalService $approvals */
        $approvals = $this->container->make(ApprovalService::class);
        $result = $approvals->submit($submitter, $businessType, $businessIdRaw, $routeContext, $comment, null, [], 'automation');

        return [
            'type' => 'create_approval',
            'business_type' => $businessType,
            'business_id' => $businessIdRaw,
            'approval' => $result,
        ];
    }

    /**
     * @param  array<string, mixed>  $action
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function invokeAgent(int $tenantId, string $ruleCode, array $action, array $context, string $trigger, string $requestId): array
    {
        $agentRaw = $action['agent'] ?? $action['code'] ?? null;
        $agentCode = AutomationTemplate::render($agentRaw, $context);

        if (! is_string($agentCode) || trim($agentCode) === '') {
            throw AutomationException::failed(AutomationException::ACTION_FAILED, 'invoke_agent requires an agent code.');
        }

        $agentContext = [
            'rule_code' => $ruleCode,
            'trigger' => $trigger,
            'entity' => $context['trigger_entity'] ?? null,
            'record_id' => $this->contextRecordId($context),
            'record' => $context['record'] ?? [],
            'event' => $context['event'] ?? null,
            'request_id' => $requestId,
        ];

        if (is_array($action['context'] ?? null)) {
            $agentContext = array_merge($agentContext, $this->renderMap($action['context'], $context));
        }

        $result = $this->agents->dispatch($tenantId, $agentCode, $agentContext);

        return [
            'type' => 'invoke_agent',
            'agent' => $agentCode,
            'result' => $result,
        ];
    }

    /**
     * @param  array<string, mixed>  $action
     */
    private function requireEntity(array $action): string
    {
        $entity = $action['entity'] ?? null;

        if (! is_string($entity) || $entity === '') {
            throw AutomationException::failed(AutomationException::ACTION_FAILED, 'Action requires an entity.');
        }

        return $entity;
    }

    /**
     * @param  array<string, mixed>  $action
     * @param  array<string, mixed>  $context
     */
    private function resolveRecordId(array $action, string $entity, array $context): int
    {
        if (array_key_exists('id', $action)) {
            $raw = AutomationTemplate::render($action['id'], $context);
        } elseif (($context['trigger_entity'] ?? null) === $entity) {
            $raw = $context['record']['id'] ?? null;
        } else {
            throw AutomationException::failed(AutomationException::ACTION_FAILED, "Action for entity [{$entity}] requires an explicit id.");
        }

        if (is_string($raw) && ctype_digit($raw)) {
            $raw = (int) $raw;
        }

        if (! is_int($raw) || $raw <= 0) {
            throw AutomationException::failed(AutomationException::ACTION_FAILED, "Resolved record id is invalid for entity [{$entity}].");
        }

        return $raw;
    }

    /**
     * @return array{0: EntitySchema, 1: array<string, mixed>}
     */
    private function findRecord(int $tenantId, string $entity, int $id): array
    {
        $schema = $this->schemas->load($tenantId, $entity);
        $row = DB::table($schema->qualifiedTable())
            ->where('tenant_id', $tenantId)
            ->where($schema->primaryKey, $id)
            ->first();

        if ($row === null) {
            throw AutomationException::failed(AutomationException::ACTION_FAILED, "Record [{$id}] was not found for entity [{$entity}].");
        }

        /** @var array<string, mixed> $normalized */
        $normalized = $schema->normalizeRow((array) $row);

        return [$schema, $normalized];
    }

    private function stateStatusField(int $tenantId, string $entity): ?string
    {
        try {
            return $this->stateDefinitions->load($tenantId, $entity)['status_field'];
        } catch (StateDefinitionNotFoundException) {
            return null;
        }
    }

    /**
     * @param  array<mixed>  $context
     * @return array<string, mixed>
     */
    private function renderMap(mixed $value, array $context): array
    {
        if (! is_array($value)) {
            throw AutomationException::failed(AutomationException::ACTION_FAILED, 'Action parameter must be a mapping.');
        }

        if ($value !== [] && array_is_list($value)) {
            throw AutomationException::failed(AutomationException::ACTION_FAILED, 'Action parameter must be a mapping.');
        }

        $rendered = [];

        foreach ($value as $key => $item) {
            if (! is_string($key)) {
                throw AutomationException::failed(AutomationException::ACTION_FAILED, 'Action parameter keys must be strings.');
            }

            $rendered[$key] = AutomationTemplate::render($item, $context);
        }

        return $rendered;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function contextRecordId(array $context): int
    {
        $record = $context['record'] ?? null;

        if (! is_array($record)) {
            return 0;
        }

        foreach (['id', 'business_id'] as $key) {
            if (isset($record[$key]) && is_numeric($record[$key])) {
                return (int) $record[$key];
            }
        }

        return 0;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function normalizeRecipient(mixed $value): array
    {
        if ($value === null) {
            return [];
        }

        if (is_int($value)) {
            return $value > 0 ? [['type' => 'user', 'user_id' => $value]] : [];
        }

        if (is_array($value)) {
            $type = $value['type'] ?? null;

            if ($type === 'role' && is_string($value['role_code'] ?? null) && $value['role_code'] !== '') {
                return [['type' => 'role', 'role_code' => $value['role_code']]];
            }

            if ($type === 'user' && is_numeric($value['user_id'] ?? null) && (int) $value['user_id'] > 0) {
                return [['type' => 'user', 'user_id' => (int) $value['user_id']]];
            }

            if (is_string($value['role_code'] ?? null) && $value['role_code'] !== '') {
                return [['type' => 'role', 'role_code' => $value['role_code']]];
            }

            if (is_numeric($value['user_id'] ?? null) && (int) $value['user_id'] > 0) {
                return [['type' => 'user', 'user_id' => (int) $value['user_id']]];
            }

            throw AutomationException::failed(AutomationException::INVALID_RECIPIENTS, 'Invalid notify recipient mapping.');
        }

        if (! is_string($value)) {
            throw AutomationException::failed(AutomationException::INVALID_RECIPIENTS, 'Invalid notify recipient.');
        }

        $recipient = trim($value);

        if ($recipient === '') {
            return [];
        }

        if (preg_match('/^R[0-9]+$/', $recipient) === 1) {
            return [['type' => 'role', 'role_code' => $recipient]];
        }

        if (preg_match('/^role:(.+)$/', $recipient, $matches) === 1) {
            return [['type' => 'role', 'role_code' => trim($matches[1])]];
        }

        if (preg_match('/^user:([0-9]+)$/', $recipient, $matches) === 1 && (int) $matches[1] > 0) {
            return [['type' => 'user', 'user_id' => (int) $matches[1]]];
        }

        if (ctype_digit($recipient) && (int) $recipient > 0) {
            return [['type' => 'user', 'user_id' => (int) $recipient]];
        }

        throw AutomationException::failed(AutomationException::INVALID_RECIPIENTS, "Invalid notify recipient [{$recipient}].");
    }
}
