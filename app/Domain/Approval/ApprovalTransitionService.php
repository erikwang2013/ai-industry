<?php

namespace App\Domain\Approval;

use App\Domain\Flow\InvalidTransitionException;
use App\Domain\Flow\StateDefinitionLoader;
use App\Domain\Flow\StateDefinitionNotFoundException;
use App\Domain\Flow\StateMachine;
use App\Domain\Flow\StateMachineRules;
use App\Domain\Query\QueryDsl;
use App\Domain\Record\EntitySchemaLoader;
use App\Domain\Record\RecordException;
use App\Domain\Record\RecordValidationException;
use App\Domain\Record\RecordValidator;
use App\Models\SysUser;
use Illuminate\Support\Facades\DB;

/**
 * Bridges the approval framework and the state machine: validates a
 * transition-bound approval request (transition exists, requires approval,
 * target status matches, payload passes entity validation) and applies the
 * transition once the approval is granted, consuming the approval record.
 */
final class ApprovalTransitionService
{
    public function __construct(
        private readonly StateDefinitionLoader $definitions,
        private readonly EntitySchemaLoader $schemas,
        private readonly RecordValidator $validator,
        private readonly StateMachineRules $rules,
        private readonly StateMachine $stateMachine,
    ) {}

    /**
     * Validate a transition-bound approval request and return the cleaned
     * payload persisted with the approval.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     *
     * @throws ApprovalException
     */
    public function prepare(int $tenantId, string $businessType, int $businessId, string $transition, array $payload): array
    {
        if (preg_match('/^[a-z][a-z0-9_]{0,62}$/', $transition) !== 1) {
            throw ApprovalException::validation('Invalid transition code.', ['action' => ['Invalid transition code.']]);
        }

        if (! QueryDsl::isIdentifier($businessType)) {
            throw ApprovalException::validation('Invalid business_type.', ['business_type' => ['Invalid business_type.']]);
        }

        try {
            $definition = $this->definitions->load($tenantId, $businessType);
        } catch (StateDefinitionNotFoundException) {
            throw ApprovalException::validation(
                "Entity [{$businessType}] has no state machine.",
                ['business_type' => ['Entity has no state machine.']],
            );
        }

        $transitionDef = $this->rules->findTransition($definition, $transition);

        if ($transitionDef === null) {
            throw ApprovalException::validation(
                "Unknown transition [{$transition}].",
                ['action' => ["Unknown transition [{$transition}]."]],
            );
        }

        if (! $this->rules->requiresApproval($definition, $transitionDef)) {
            throw ApprovalException::validation(
                "Transition [{$transition}] does not require approval.",
                ['action' => ["Transition [{$transition}] does not require approval."]],
            );
        }

        try {
            $schema = $this->schemas->load($tenantId, $businessType);
        } catch (RecordException) {
            throw ApprovalException::notFound($businessType, $businessId);
        }

        $query = DB::table($schema->qualifiedTable())
            ->where('tenant_id', $tenantId)
            ->where($schema->primaryKey, $businessId);

        if ($schema->hasColumn('record_status')) {
            $query->where('record_status', 'active');
        }

        $row = $query->first();

        if ($row === null) {
            throw ApprovalException::notFound($businessType, $businessId);
        }

        /** @var array<string, mixed> $existing */
        $existing = $schema->normalizeRow((array) $row);
        $statusField = $definition['status_field'];
        $currentStatus = is_string($existing[$statusField] ?? null) ? $existing[$statusField] : null;

        if ($currentStatus === null || ! $this->rules->fromMatches($transitionDef['from'], $currentStatus)) {
            throw ApprovalException::validation(
                "Transition [{$transition}] is not allowed from status [".($currentStatus ?? 'null').'].',
                ['action' => ['Transition does not match the current status.']],
            );
        }

        if (array_key_exists($statusField, $payload)) {
            $target = $payload[$statusField];
            unset($payload[$statusField]);

            if ($transitionDef['to'] !== 'same' && $target !== $transitionDef['to']) {
                throw ApprovalException::validation(
                    'Submitted status does not match the transition target.',
                    [$statusField => ['Status does not match the transition target.']],
                );
            }
        }

        try {
            return $this->validator->validate($schema, $payload, $existing, false);
        } catch (RecordValidationException $exception) {
            throw ApprovalException::validation('Transition payload is invalid.', $exception->errors);
        }
    }

    /**
     * Apply the approved transition as the approving actor; StateMachine
     * consumes the approval record in the same transaction.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     *
     * @throws ApprovalException
     * @throws StateDefinitionNotFoundException
     */
    public function execute(SysUser $actor, string $businessType, int $businessId, string $transition, array $payload, int $approvalId): array
    {
        try {
            return $this->stateMachine->transition(
                $actor,
                $businessType,
                $businessId,
                $transition,
                $payload,
                ['approval_id' => $approvalId],
            );
        } catch (InvalidTransitionException $exception) {
            throw ApprovalException::conflict(
                "Approved transition [{$transition}] could not be applied: {$exception->reason}.",
                ['reason' => $exception->reason, 'current_status' => $exception->currentStatus],
            );
        }
    }
}
