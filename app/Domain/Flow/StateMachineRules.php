<?php

namespace App\Domain\Flow;

use App\Models\ApprovalRecord;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * Pure transition rules shared by allowedActions/assertTransition/transition:
 * from matching, wildcard and approval rules, guard context construction,
 * record normalization and approval evidence lookup.
 *
 * @phpstan-import-type StateDefinition from StateMachine
 * @phpstan-import-type TransitionDef from StateMachine
 */
final class StateMachineRules
{
    public const APPROVAL_SUBMIT_ACTION = 'submit';

    public const APPROVAL_CONSUME_ACTION = 'consume';

    public function __construct(private readonly GuardEvaluator $guards) {}

    /**
     * @param  StateDefinition  $definition
     * @param  array<string, mixed>  $record
     * @param  array<string, mixed>  $context
     * @return list<string>
     */
    public function computeAllowedActions(
        array $definition,
        int $tenantId,
        string $entityKey,
        array $record,
        array $context,
        ?int $recordId = null,
    ): array {
        $status = $this->currentStatus($record, $definition['status_field']);

        if ($status === null) {
            return [];
        }

        $resolvedId = $recordId ?? $this->recordIdFrom($record);
        $allowed = [];

        foreach ($definition['transitions'] as $transition) {
            if (! $this->fromMatches($transition['from'], $status)) {
                continue;
            }

            if ($this->rejectionReason($definition, $transition, $tenantId, $entityKey, $resolvedId, $record, $context, false) === null) {
                $allowed[] = $transition['code'];
            }
        }

        return array_values(array_unique($allowed));
    }

    /**
     * @param  StateDefinition  $definition
     * @param  TransitionDef  $transition
     * @param  array<string, mixed>  $record
     * @param  array<string, mixed>  $context
     */
    public function rejectionReason(
        array $definition,
        array $transition,
        int $tenantId,
        string $entityKey,
        ?int $recordId,
        array $record,
        array $context,
        bool $checkApproval = true,
    ): ?string {
        $status = $this->currentStatus($record, $definition['status_field']);

        if ($status === null) {
            return 'current_status_missing';
        }

        if (! $this->fromMatches($transition['from'], $status)) {
            return 'from_state_mismatch';
        }

        if ($transition['to'] !== 'same') {
            if ($transition['to'] === $status) {
                return 'self_transition_not_allowed';
            }

            if ($definition['states'] !== [] && ! isset($definition['states'][$transition['to']])) {
                return 'unknown_target_state';
            }
        }

        $wildcard = in_array('*', $transition['from'], true);

        if ($wildcard && ! $transition['requires_approval']) {
            return 'wildcard_requires_approval';
        }

        if ($transition['guard'] !== null) {
            $result = $this->guards->check(
                $transition['guard'],
                $this->guardContext($tenantId, $entityKey, $record, $context, $recordId),
            );

            if (! $result->allowed) {
                return 'guard_failed: '.($result->reason ?? 'denied');
            }
        }

        if ($checkApproval && $this->requiresApproval($definition, $transition)) {
            if (! $this->hasApprovalEvidence($tenantId, $entityKey, $recordId, $context, $transition['code'], $record)) {
                return 'approval_required';
            }
        }

        return null;
    }

    /**
     * @param  StateDefinition  $definition
     * @param  TransitionDef  $transition
     */
    public function requiresApproval(array $definition, array $transition): bool
    {
        if ($transition['requires_approval'] || in_array('*', $transition['from'], true)) {
            return true;
        }

        $targetState = $transition['to'] === 'same' ? null : ($definition['states'][$transition['to']] ?? null);

        return is_array($targetState)
            && (($targetState['sensitive'] ?? false) === true || ($targetState['requires_approval'] ?? false) === true);
    }

    /**
     * @param  list<string>  $from
     */
    public function fromMatches(array $from, string $status): bool
    {
        return in_array($status, $from, true) || in_array('*', $from, true);
    }

    /**
     * @param  StateDefinition  $definition
     * @return TransitionDef|null
     */
    public function findTransition(array $definition, string $action): ?array
    {
        foreach ($definition['transitions'] as $transition) {
            if ($transition['code'] === $action) {
                return $transition;
            }
        }

        return null;
    }

    /**
     * @param  TransitionDef  $transition
     * @return array<string, mixed>
     */
    public function publicTransition(array $transition): array
    {
        return array_merge($transition['raw'], [
            'code' => $transition['code'],
            'from' => $transition['from'],
            'to' => $transition['to'],
            'requires_approval' => $transition['requires_approval'],
        ]);
    }

    /**
     * Approval evidence for a requires_approval transition: the internal
     * `approved => true` shortcut, or an approval_id pointing at an approve
     * record for this record. Evidence is single-use (a consume row is written
     * by the transition) and, when the approval was requested for a specific
     * transition, only authorizes that transition.
     *
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $record
     */
    public function hasApprovalEvidence(
        int $tenantId,
        string $entityKey,
        ?int $recordId,
        array $context,
        string $action = '',
        array $record = [],
    ): bool {
        if (($context['approved'] ?? null) === true) {
            return true;
        }

        $approvalId = $context['approval_id'] ?? null;

        if (is_string($approvalId) && ctype_digit($approvalId)) {
            $approvalId = (int) $approvalId;
        }

        if (! is_int($approvalId) || $approvalId <= 0 || $recordId === null || $recordId <= 0) {
            return false;
        }

        $approval = ApprovalRecord::query()
            ->whereKey($approvalId)
            ->where('tenant_id', $tenantId)
            ->where('business_type', $entityKey)
            ->where('business_id', $recordId)
            ->where('action', 'approve')
            ->first();

        if (! $approval instanceof ApprovalRecord) {
            return false;
        }

        if ($this->approvalConsumed($tenantId, $entityKey, $recordId, (int) $approval->id)) {
            return false;
        }

        // Entities that carry approval_status must still be in the approved
        // state; the transition resets it to not_required when it consumes.
        if (array_key_exists('approval_status', $record)
            && is_string($record['approval_status'])
            && $record['approval_status'] !== ''
            && $record['approval_status'] !== 'approved') {
            return false;
        }

        if ($action === '') {
            return true;
        }

        $related = $approval->related_ids;
        $bound = is_array($related) && is_string($related['transition'] ?? null)
            ? $related['transition']
            : null;

        return $bound === null || $bound === $action;
    }

    public function approvalConsumed(int $tenantId, string $entityKey, int $recordId, int $approvalId): bool
    {
        return ApprovalRecord::query()
            ->where('tenant_id', $tenantId)
            ->where('business_type', $entityKey)
            ->where('business_id', $recordId)
            ->where('action', self::APPROVAL_CONSUME_ACTION)
            ->where('related_ids->approval_id', (string) $approvalId)
            ->exists();
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function expectedVersion(array $context): ?int
    {
        $value = $context['expected_version'] ?? $context['version'] ?? null;

        if ($value === null) {
            return null;
        }

        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }

        throw new InvalidArgumentException('expected_version must be a non-negative integer.');
    }

    /**
     * @param  array<string, mixed>  $record
     */
    public function currentStatus(array $record, string $statusField): ?string
    {
        $status = $record[$statusField] ?? null;

        return is_string($status) && $status !== '' ? $status : null;
    }

    /**
     * @param  array<string, mixed>  $record
     */
    public function recordIdFrom(array $record): ?int
    {
        $id = $record['id'] ?? null;

        if (is_int($id)) {
            return $id;
        }

        return is_string($id) && ctype_digit($id) ? (int) $id : null;
    }

    /**
     * @param  object|array<mixed>  $record
     * @return array<string, mixed>
     */
    public function recordToArray(object|array $record): array
    {
        if (is_array($record)) {
            return $record;
        }

        if ($record instanceof Model) {
            return $record->attributesToArray();
        }

        if (method_exists($record, 'toArray')) {
            $array = $record->toArray();

            if (is_array($array)) {
                return $array;
            }
        }

        return get_object_vars($record);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public function normalizeRow(array $row): array
    {
        foreach (['id', 'tenant_id', 'version'] as $column) {
            if (array_key_exists($column, $row) && is_numeric($row[$column])) {
                $row[$column] = (int) $row[$column];
            }
        }

        return $row;
    }

    /**
     * @param  array<string, mixed>  $record
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function guardContext(int $tenantId, string $entityKey, array $record, array $context, ?int $recordId): array
    {
        $evalContext = $context;
        $evalContext['record'] = $record;
        $contextGuards = is_array($context['guards'] ?? null) ? $context['guards'] : [];
        $resolvedId = $recordId ?? $this->recordIdFrom($record);

        $defaults = [
            'not_frozen' => $this->notFrozen($record),
            'approval_approved' => fn (array $ctx): bool => $this->hasApprovalEvidence($tenantId, $entityKey, $resolvedId, $ctx),
        ];

        $evalContext['guards'] = array_merge($defaults, $contextGuards);

        return $evalContext;
    }

    /**
     * @param  array<string, mixed>  $record
     */
    private function notFrozen(array $record): bool
    {
        if (array_key_exists('is_frozen', $record)) {
            return ! $this->truthy($record['is_frozen']);
        }

        if (array_key_exists('frozen', $record)) {
            return ! $this->truthy($record['frozen']);
        }

        return true;
    }

    private function truthy(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return $value != 0;
        }

        if (is_string($value)) {
            return in_array(strtolower($value), ['1', 't', 'true', 'y', 'yes'], true);
        }

        return false;
    }
}
