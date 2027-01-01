<?php

namespace App\Domain\Flow;

use App\Domain\Audit\OperationLogger;
use App\Domain\Tenancy\SchemaManager;
use App\Models\ApprovalRecord;
use App\Models\SysUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Declarative state machine engine (design 02 §3).
 *
 * Definitions come from core.pack_installed_definition (def_type=state,
 * code=entity key, body_json=states.yaml doc). Transitions run in one DB
 * transaction: SELECT ... FOR UPDATE, from/guard/approval validation, optimistic
 * version bump, B12 audit write and domain event dispatch. Denied attempts are
 * audited after the rolled-back transaction with result=denied.
 *
 * Context keys accepted by guards/approvals: guards, guard_resolver,
 * current_user, approved, approval_id, expected_version (or version).
 *
 * @phpstan-type TransitionDef array{
 *     code: string,
 *     from: list<string>,
 *     to: string,
 *     requires_approval: bool,
 *     guard: string|null,
 *     raw: array<string, mixed>
 * }
 * @phpstan-type StateDefinition array{
 *     main_entity: string,
 *     status_field: string,
 *     states: array<string, array<string, mixed>>,
 *     transitions: list<TransitionDef>,
 *     pack_id: string|null,
 *     pack_version: string|null
 * }
 * @phpstan-type TableInfo array{
 *     schema: string,
 *     table: string,
 *     columns: list<string>,
 *     entity_columns: list<string>|null
 * }
 */
class StateMachine
{
    private const PROTECTED_COLUMNS = [
        'id', 'tenant_id', 'record_status', 'version',
        'created_at', 'created_by', 'updated_at', 'updated_by',
    ];

    public function __construct(
        private readonly OperationLogger $logger,
        private readonly StateDefinitionLoader $definitions,
        private readonly EntityTableResolver $tables,
        private readonly StateMachineRules $rules,
        private readonly DomainEventBus $events,
    ) {}

    /**
     * Action codes executable from the record's current state (from + guard);
     * requires_approval actions are listed but still need approval evidence to
     * execute. Wildcard ("*") transitions without requires_approval are never
     * listed or executable (design 02 §3).
     *
     * @param  object|array<mixed>  $record
     * @param  array<string, mixed>|null  $context
     * @return list<string>
     */
    public function allowedActions(int $tenantId, string $entityKey, object|array $record, ?array $context = []): array
    {
        $definition = $this->definitions->load($tenantId, $entityKey);

        return $this->rules->computeAllowedActions(
            $definition,
            $tenantId,
            $entityKey,
            $this->rules->recordToArray($record),
            $context ?? [],
        );
    }

    /**
     * Precheck without DB writes (API/form button visibility and validation).
     *
     * @param  object|array<mixed>  $record
     * @param  array<string, mixed>|null  $context
     * @return array{allowed: bool, allowed_actions: list<string>, reason?: string, transition?: array<string, mixed>}
     */
    public function assertTransition(int $tenantId, string $entityKey, object|array $record, string $action, ?array $context = []): array
    {
        $context ??= [];
        $definition = $this->definitions->load($tenantId, $entityKey);
        $recordData = $this->rules->recordToArray($record);
        $recordId = $this->rules->recordIdFrom($recordData);
        $allowed = $this->rules->computeAllowedActions($definition, $tenantId, $entityKey, $recordData, $context, $recordId);
        $transition = $this->rules->findTransition($definition, $action);

        if ($transition === null) {
            return ['allowed' => false, 'allowed_actions' => $allowed, 'reason' => 'unknown_action'];
        }

        $reason = $this->rules->rejectionReason(
            $definition,
            $transition,
            $tenantId,
            $entityKey,
            $recordId,
            $recordData,
            $context,
        );

        if ($reason !== null) {
            return [
                'allowed' => false,
                'allowed_actions' => $allowed,
                'reason' => $reason,
                'transition' => $this->rules->publicTransition($transition),
            ];
        }

        return [
            'allowed' => true,
            'allowed_actions' => $allowed,
            'transition' => $this->rules->publicTransition($transition),
        ];
    }

    /**
     * Execute one transition atomically and return the updated record plus the
     * next-state allowed_actions. Payload may update whitelisted business table
     * columns; status/version and system columns are always managed here.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     *
     * @throws StateDefinitionNotFoundException
     * @throws InvalidTransitionException
     */
    public function transition(SysUser $user, string $entityKey, int $recordId, string $action, array $payload = [], array $context = []): array
    {
        $tenantId = (int) $user->tenant_id;

        if ($tenantId <= 0) {
            throw new InvalidArgumentException('User tenant_id must be a positive integer.');
        }

        /** @var StateDefinition|null $definition */
        $definition = null;

        try {
            $definition = $this->definitions->load($tenantId, $entityKey);
            $table = $this->tables->resolve($tenantId, $entityKey, $action);

            return DB::transaction(
                fn (): array => $this->executeTransition($user, $tenantId, $entityKey, $recordId, $action, $payload, $context, $definition, $table)
            );
        } catch (InvalidTransitionException $exception) {
            $this->logDenied($user, $tenantId, $entityKey, $recordId, $definition, $exception, $context);

            throw $exception;
        } catch (StateDefinitionNotFoundException $exception) {
            $this->logger->denied(
                action: 'transition',
                objectType: $entityKey,
                reason: 'state_definition_not_found',
                objectId: (string) $recordId,
                overrides: $this->auditOverrides($tenantId, (int) $user->id, null, $context),
            );

            throw $exception;
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $context
     * @param  StateDefinition  $definition
     * @param  TableInfo  $table
     * @return array<string, mixed>
     */
    private function executeTransition(
        SysUser $user,
        int $tenantId,
        string $entityKey,
        int $recordId,
        string $action,
        array $payload,
        array $context,
        array $definition,
        array $table,
    ): array {
        $statusField = $definition['status_field'];
        $columns = $table['columns'];
        $query = fn () => DB::table($table['schema'].'.'.$table['table']);

        if (! in_array($statusField, $columns, true)) {
            throw new InvalidTransitionException($action, null, [], 'status_field_missing');
        }

        if (! in_array('version', $columns, true)) {
            throw new InvalidTransitionException($action, null, [], 'version_column_missing');
        }

        $row = $query()
            ->where('tenant_id', $tenantId)
            ->where('id', $recordId)
            ->lockForUpdate()
            ->first();

        if ($row === null) {
            throw new InvalidTransitionException($action, null, [], 'record_not_found');
        }

        $record = $this->rules->normalizeRow((array) $row);

        if ((int) ($record['tenant_id'] ?? 0) !== $tenantId) {
            throw new InvalidTransitionException($action, null, [], 'record_not_found');
        }

        $status = $this->rules->currentStatus($record, $statusField);
        $oldVersion = (int) ($record['version'] ?? 1);
        $allowed = $this->rules->computeAllowedActions($definition, $tenantId, $entityKey, $record, $context, $recordId);
        $transition = $this->rules->findTransition($definition, $action);

        if ($transition === null) {
            throw new InvalidTransitionException($action, $status, $allowed, 'unknown_action', currentVersion: $oldVersion);
        }

        $reason = $this->rules->rejectionReason($definition, $transition, $tenantId, $entityKey, $recordId, $record, $context);

        if ($reason !== null) {
            throw new InvalidTransitionException($action, $status, $allowed, $reason, currentVersion: $oldVersion);
        }

        $expectedVersion = $this->rules->expectedVersion($context);

        if ($expectedVersion !== null && $expectedVersion !== $oldVersion) {
            throw new InvalidTransitionException($action, $status, $allowed, 'version_conflict', currentVersion: $oldVersion);
        }

        $newStatus = $transition['to'] === 'same' ? $status : $transition['to'];
        $payloadUpdates = $this->filterPayload($payload, $table, $statusField);
        $actionUpdates = $this->transitionActionUpdates(
            $entityKey,
            $transition,
            $table,
            $record,
            $status,
            $statusField,
            $payloadUpdates,
            $user,
        );
        $fieldUpdates = array_merge($payloadUpdates, $actionUpdates);
        $updates = $fieldUpdates;
        $updates[$statusField] = $newStatus;
        $updates['version'] = $oldVersion + 1;
        $consumeApprovalId = $this->approvalIdToConsume($context, $definition, $transition);

        if ($consumeApprovalId !== null && in_array('approval_status', $columns, true)) {
            // Consuming the approval returns the record to not_required so a
            // later transition can request approval again.
            $updates['approval_status'] = 'not_required';
        }

        if (in_array('updated_at', $columns, true)) {
            $updates['updated_at'] = now();
        }

        if (in_array('updated_by', $columns, true)) {
            $updates['updated_by'] = (int) $user->id;
        }

        $affected = $query()
            ->where('tenant_id', $tenantId)
            ->where('id', $recordId)
            ->where('version', $oldVersion)
            ->update($updates);

        if ($affected !== 1) {
            throw new InvalidTransitionException($action, $status, $allowed, 'version_conflict', currentVersion: $oldVersion);
        }

        $fresh = $query()->where('tenant_id', $tenantId)->where('id', $recordId)->first();
        $updated = $fresh !== null
            ? $this->rules->normalizeRow((array) $fresh)
            : $this->rules->normalizeRow(array_merge($record, $updates));
        $before = [$statusField => $status, 'version' => $oldVersion];
        $after = [$statusField => $newStatus, 'version' => $oldVersion + 1];

        foreach ($fieldUpdates as $column => $value) {
            $before[$column] = $record[$column] ?? null;
            $after[$column] = $value;
        }

        $this->logger->log(
            action: 'transition',
            objectType: $entityKey,
            objectId: (string) $recordId,
            before: $before,
            after: $after,
            overrides: $this->auditOverrides($tenantId, (int) $user->id, $definition, $context),
        );

        $actorType = $this->actorType($context);
        $actorId = array_key_exists('actor_id', $context)
            ? (is_int($context['actor_id']) ? $context['actor_id'] : null)
            : (int) $user->id;

        if ($consumeApprovalId !== null) {
            // One-time consumption: a later transition cannot present the same
            // approval_id again, and a transition-bound approval only authorizes
            // its requested transition code.
            ApprovalRecord::create([
                'tenant_id' => $tenantId,
                'business_type' => $entityKey,
                'business_id' => $recordId,
                'step_no' => 1,
                'approver_id' => $actorId ?? (int) $user->id,
                'action' => StateMachineRules::APPROVAL_CONSUME_ACTION,
                'comment' => null,
                'request_id' => (string) Str::uuid(),
                'related_ids' => [
                    'approval_id' => (string) $consumeApprovalId,
                    'transition' => $action,
                ],
                'acted_at' => now(),
            ]);
        }

        $eventContext = array_merge($context, [
            'tenant_id' => $tenantId,
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'transition' => $action,
            'from' => $status,
            'to' => $newStatus,
            'payload' => $fieldUpdates,
        ]);

        $this->events->dispatch(new DomainEvent(
            entity: $entityKey,
            action: 'transition',
            record: $updated,
            before: $before,
            after: $after,
            context: $eventContext,
        ));

        $updated['allowed_actions'] = $this->rules->computeAllowedActions(
            $definition,
            $tenantId,
            $entityKey,
            $updated,
            $context,
            $recordId,
        );

        return $updated;
    }

    /**
     * Side-effect fields declared by transition `actions` (freeze/unfreeze
     * toggle is_frozen/frozen on the same entity; record:<field> fills the
     * field when the payload did not provide it). Cross-entity actions and
     * notify:* actions are left to service/automation consumers.
     *
     * @param  TransitionDef  $transition
     * @param  TableInfo  $table
     * @param  array<string, mixed>  $record
     * @param  array<string, mixed>  $payloadUpdates
     * @return array<string, mixed>
     */
    private function transitionActionUpdates(
        string $entityKey,
        array $transition,
        array $table,
        array $record,
        string $status,
        string $statusField,
        array $payloadUpdates,
        SysUser $user,
    ): array {
        $rawActions = $transition['raw']['actions'] ?? null;

        if (! is_array($rawActions)) {
            return [];
        }

        $allowedColumns = $table['columns'];

        if ($table['entity_columns'] !== null) {
            $allowedColumns = array_values(array_intersect($allowedColumns, $table['entity_columns']));
        }

        $frozenColumn = in_array('is_frozen', $allowedColumns, true)
            ? 'is_frozen'
            : (in_array('frozen', $allowedColumns, true) ? 'frozen' : null);

        $updates = [];

        foreach ($rawActions as $declared) {
            if (! is_string($declared) || ! str_contains($declared, ':')) {
                continue;
            }

            [$type, $target] = explode(':', $declared, 2);

            if (($type === 'freeze' || $type === 'unfreeze') && $target === $entityKey && $frozenColumn !== null) {
                $updates[$frozenColumn] = $type === 'freeze';

                continue;
            }

            if ($type !== 'record' || ! SchemaManager::isValidColumnIdentifier($target)) {
                continue;
            }

            if ($target === $statusField || in_array($target, self::PROTECTED_COLUMNS, true)
                || ! in_array($target, $allowedColumns, true) || array_key_exists($target, $payloadUpdates)) {
                continue;
            }

            $updates[$target] = match (true) {
                $target === 'pre_rework_status' => $status,
                $target === 'unfreeze_record' => 'unfrozen_by='.$user->id.' at='.now()->toIso8601String(),
                str_ends_with($target, '_at') => now(),
                default => now()->toIso8601String(),
            };
        }

        return $updates;
    }

    /**
     * @param  array<mixed>  $payload
     * @param  TableInfo  $table
     * @return array<string, mixed>
     */
    private function filterPayload(array $payload, array $table, string $statusField): array
    {
        $allowedColumns = $table['columns'];

        if ($table['entity_columns'] !== null) {
            $allowedColumns = array_values(array_intersect($allowedColumns, $table['entity_columns']));
        }

        $updates = [];

        foreach ($payload as $field => $value) {
            if (! is_string($field) || ! SchemaManager::isValidColumnIdentifier($field)) {
                throw new InvalidArgumentException('Payload contains an invalid field name.');
            }

            if ($field === $statusField || in_array($field, self::PROTECTED_COLUMNS, true)) {
                continue;
            }

            if (! in_array($field, $allowedColumns, true)) {
                throw new InvalidArgumentException("Payload field [{$field}] is not an allowed column for this entity.");
            }

            if (is_array($value) || is_object($value)) {
                throw new InvalidArgumentException("Payload field [{$field}] must be a scalar or null.");
            }

            $updates[$field] = $value;
        }

        return $updates;
    }

    /**
     * @param  StateDefinition|null  $definition
     * @param  array<string, mixed>  $context
     */
    private function logDenied(SysUser $user, int $tenantId, string $entityKey, int $recordId, ?array $definition, InvalidTransitionException $exception, array $context = []): void
    {
        $statusField = $definition['status_field'] ?? 'status';
        $before = null;

        if ($exception->currentStatus !== null) {
            $before = [$statusField => $exception->currentStatus];

            if ($exception->currentVersion !== null) {
                $before['version'] = $exception->currentVersion;
            }
        }

        $this->logger->denied(
            action: 'transition',
            objectType: $entityKey,
            reason: mb_substr($exception->reason, 0, 255),
            objectId: (string) $recordId,
            before: $before,
            overrides: $this->auditOverrides($tenantId, (int) $user->id, $definition, $context),
        );
    }

    /**
     * @param  StateDefinition|null  $definition
     * @param  array<string, mixed>  $context
     * @return array{tenant_id: int, actor_type: string, actor_id: int|null, pack_id: string|null, pack_version: string|null}
     */
    private function auditOverrides(int $tenantId, int $actorId, ?array $definition, array $context = []): array
    {
        $actorIdOverride = array_key_exists('actor_id', $context)
            ? (is_int($context['actor_id']) ? $context['actor_id'] : null)
            : $actorId;

        return [
            'tenant_id' => $tenantId,
            'actor_type' => $this->actorType($context),
            'actor_id' => $actorIdOverride,
            'pack_id' => $definition['pack_id'] ?? null,
            'pack_version' => $definition['pack_version'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function actorType(array $context): string
    {
        $actorType = $context['actor_type'] ?? null;

        return is_string($actorType) && in_array($actorType, ['human', 'automation', 'ai_agent', 'system'], true)
            ? $actorType
            : 'human';
    }

    /**
     * Approval id that must be marked consumed by this transition. The
     * internal `approved => true` shortcut carries no approval id to consume.
     *
     * @param  array<string, mixed>  $context
     * @param  StateDefinition  $definition
     * @param  TransitionDef  $transition
     */
    private function approvalIdToConsume(array $context, array $definition, array $transition): ?int
    {
        if (($context['approved'] ?? null) === true || ! $this->rules->requiresApproval($definition, $transition)) {
            return null;
        }

        $approvalId = $context['approval_id'] ?? null;

        if (is_string($approvalId) && ctype_digit($approvalId)) {
            $approvalId = (int) $approvalId;
        }

        return is_int($approvalId) && $approvalId > 0 ? $approvalId : null;
    }
}
