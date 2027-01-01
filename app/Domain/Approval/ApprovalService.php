<?php

namespace App\Domain\Approval;

use App\Domain\Flow\StateDefinitionNotFoundException;
use App\Domain\Flow\StateMachineRules;
use App\Models\ApprovalRecord;
use App\Models\SysUser;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Generic approval workflow (design 02 §2, design 03 §3.6): route resolution,
 * submit, approve/reject, transfer, withdraw, timeout delegation and approval
 * center queries (inbox/outbox/detail delegated to ApprovalQueryService).
 * Every action runs in one DB transaction across the subject store, B11
 * action row, B12 audit row and domain event; failures roll all back.
 *
 * Tenant is always the acting user's tenant_id; cross-tenant subjects raise
 * APPROVAL_NOT_FOUND (404) and cross-tenant users are never resolved.
 * Submit rejects pending/approved subjects with APPROVAL_CONFLICT (409);
 * other statuses may be resubmitted. Approve/reject/transfer/withdraw accept
 * an optional request_id: a repeated request_id from the same actor,
 * business and action returns the current state plus the existing B11 row
 * (idempotent=true) without writing again; reuse across different inputs is
 * APPROVAL_CONFLICT (409). Non-pending approve/reject is idempotent only for
 * the assigned approver repeating their matching terminal action; otherwise
 * it is APPROVAL_NOT_PENDING (409) for the approver and FORBIDDEN (403) for
 * anyone else.
 *
 * @phpstan-import-type ApprovalSubject from ApprovalSubjectStore
 */
class ApprovalService
{
    public function __construct(
        private readonly ApprovalRouter $router,
        private readonly ApprovalSubjectStore $subjects,
        private readonly ApprovalActionRecorder $recorder,
        private readonly ApprovalTimeoutProcessor $timeouts,
        private readonly ApprovalQueryService $queries,
        private readonly ApprovalTransitionService $transitions,
    ) {}

    /**
     * @param  array<string, mixed>  $context  route matching conditions
     * @param  array<string, mixed>  $transitionPayload  cleaned payload for a transition-bound request
     * @return array{subject: ApprovalSubject, record: array<string, mixed>|null, idempotent: false, route: array<string, mixed>, approver_ref: string, approver_source: string}
     *
     * @throws ApprovalException
     */
    public function submit(
        SysUser $submitter,
        string $businessType,
        int $businessId,
        array $context = [],
        ?string $comment = null,
        ?string $transition = null,
        array $transitionPayload = [],
        string $actorType = 'human',
    ): array {
        $tenantId = $this->tenantId($submitter);
        $this->assertActiveUser($submitter);
        $this->assertIdentity($businessType, $businessId);
        $comment = ApprovalActionRecorder::normalizeComment($comment, false);
        $requestId = ApprovalActionRecorder::normalizeRequestId(null);
        $now = CarbonImmutable::now();

        if ($transition !== null) {
            $transitionPayload = $this->transitions->prepare(
                $tenantId,
                $businessType,
                $businessId,
                $transition,
                $transitionPayload,
            );
        }

        return DB::transaction(function () use ($tenantId, $businessType, $businessId, $submitter, $context, $comment, $requestId, $now, $transition, $transitionPayload, $actorType): array {
            $subject = $this->lockSubject($tenantId, $businessType, $businessId);
            $status = $subject['approval_status'];

            if (in_array($status, ['pending', 'approved'], true)) {
                throw ApprovalException::conflict(
                    "Approval is already {$status}.",
                    ['current_status' => $status],
                );
            }

            $route = $this->router->resolve($tenantId, $businessType, $context);
            $resolved = $this->router->resolveApprover($submitter, $route);
            $before = ApprovalActionRecorder::snapshot($subject);
            $this->subjects->setPending($tenantId, $businessType, $businessId, $resolved['approver_id'], $now);
            $afterSubject = $this->subjects->get($tenantId, $businessType, $businessId) ?? $subject;
            $after = ApprovalActionRecorder::snapshot($afterSubject);
            $submitRecord = null;

            if ($transition !== null) {
                // Binding record: the granted approval only authorizes this
                // transition code and replays the same cleaned payload.
                $submitRecord = $this->recorder->record(
                    $tenantId,
                    $businessType,
                    $businessId,
                    $resolved['approver_id'],
                    StateMachineRules::APPROVAL_SUBMIT_ACTION,
                    $comment,
                    $requestId,
                    null,
                    ['transition' => $transition, 'payload' => $transitionPayload],
                    $now,
                );
            }

            $relatedApprovalId = $submitRecord instanceof ApprovalRecord ? (int) $submitRecord->id : null;
            $this->recorder->audit(
                'approval.submit',
                $businessType,
                $businessId,
                $tenantId,
                (int) $submitter->id,
                $before,
                $after,
                $requestId,
                $relatedApprovalId,
                $actorType,
            );
            $this->recorder->emitAction(
                'submitted',
                $tenantId,
                $businessType,
                $businessId,
                (int) $submitter->id,
                $requestId,
                $comment,
                $relatedApprovalId,
                $afterSubject,
                $before,
                $after,
                ['approver_ref' => $resolved['approver_ref'], 'approver_source' => $resolved['source']],
                $actorType,
            );

            return [
                'subject' => $afterSubject,
                'record' => $submitRecord instanceof ApprovalRecord
                    ? ApprovalActionRecorder::serializeRecord($submitRecord)
                    : null,
                'idempotent' => false,
                'route' => $route,
                'approver_ref' => $resolved['approver_ref'],
                'approver_source' => $resolved['source'],
            ];
        });
    }

    /**
     * @return array{subject: ApprovalSubject, record: array<string, mixed>|null, idempotent: bool}
     *
     * @throws ApprovalException
     */
    public function approve(SysUser $approver, string $businessType, int $businessId, ?string $comment = null, ?string $requestId = null): array
    {
        return $this->decide($approver, $businessType, $businessId, 'approve', $comment, $requestId);
    }

    /**
     * @return array{subject: ApprovalSubject, record: array<string, mixed>|null, idempotent: bool}
     *
     * @throws ApprovalException
     */
    public function reject(SysUser $approver, string $businessType, int $businessId, ?string $comment = null, ?string $requestId = null): array
    {
        return $this->decide($approver, $businessType, $businessId, 'reject', $comment, $requestId);
    }

    /**
     * Transfer a pending approval to another active user of the same tenant
     * (not self, not submitter) when route config allows transfer.
     *
     * @return array{subject: ApprovalSubject, record: array<string, mixed>|null, idempotent: bool}
     *
     * @throws ApprovalException
     */
    public function transfer(SysUser $approver, string $businessType, int $businessId, int $transferToUserId, ?string $comment = null, ?string $requestId = null): array
    {
        $tenantId = $this->tenantId($approver);
        $this->assertActiveUser($approver);
        $this->assertIdentity($businessType, $businessId);
        $comment = ApprovalActionRecorder::normalizeComment($comment, false);
        $normalizedRequestId = $requestId !== null ? ApprovalActionRecorder::normalizeRequestId($requestId) : null;
        $now = CarbonImmutable::now();

        return DB::transaction(function () use ($tenantId, $businessType, $businessId, $approver, $transferToUserId, $comment, $normalizedRequestId, $now): array {
            $subject = $this->lockSubject($tenantId, $businessType, $businessId);

            if ($normalizedRequestId !== null) {
                $replay = $this->recorder->replay($tenantId, $normalizedRequestId, $businessType, $businessId, 'transfer', (int) $approver->id);

                if ($replay !== null) {
                    return ['subject' => $subject, 'record' => ApprovalActionRecorder::serializeRecord($replay), 'idempotent' => true];
                }
            }

            $status = $subject['approval_status'];

            if ($status !== 'pending') {
                throw ApprovalException::notPending($status);
            }

            if ((int) $subject['approver_id'] !== (int) $approver->id) {
                throw ApprovalException::forbidden('Only the assigned approver can transfer this approval.');
            }

            if (! $this->router->routeConfig($tenantId, $businessType)['allow_transfer']) {
                throw ApprovalException::transferNotAllowed();
            }

            $target = $this->router->resolveTransferTarget($tenantId, $transferToUserId, (int) $approver->id, $subject['submitter_id']);
            $requestIdValue = $normalizedRequestId ?? ApprovalActionRecorder::normalizeRequestId(null);
            $before = ApprovalActionRecorder::snapshot($subject);
            $related = ['from_approver_id' => (int) $approver->id, 'to_approver_id' => (int) $target->id];
            $record = $this->recorder->record(
                $tenantId,
                $businessType,
                $businessId,
                (int) $approver->id,
                'transfer',
                $comment,
                $requestIdValue,
                (int) $approver->id,
                $related,
                $now,
            );
            $this->subjects->updateApprover($tenantId, $businessType, $businessId, (int) $target->id);
            $afterSubject = $this->subjects->get($tenantId, $businessType, $businessId) ?? $subject;
            $after = ApprovalActionRecorder::snapshot($afterSubject);
            $this->recorder->audit(
                'approval.transfer',
                $businessType,
                $businessId,
                $tenantId,
                (int) $approver->id,
                $before,
                $after,
                $requestIdValue,
                (int) $record->id,
            );
            $this->recorder->emitAction(
                'transferred',
                $tenantId,
                $businessType,
                $businessId,
                (int) $approver->id,
                $requestIdValue,
                $comment,
                (int) $record->id,
                $afterSubject,
                $before,
                $after,
                ['transfer_to_user_id' => (int) $target->id, 'original_approver_id' => (int) $approver->id],
            );

            return ['subject' => $afterSubject, 'record' => ApprovalActionRecorder::serializeRecord($record), 'idempotent' => false];
        });
    }

    /**
     * Withdraw a pending approval by its submitter when route config allows it.
     *
     * @return array{subject: ApprovalSubject, record: array<string, mixed>|null, idempotent: bool}
     *
     * @throws ApprovalException
     */
    public function withdraw(SysUser $submitter, string $businessType, int $businessId, ?string $comment = null, ?string $requestId = null): array
    {
        $tenantId = $this->tenantId($submitter);
        $this->assertActiveUser($submitter);
        $this->assertIdentity($businessType, $businessId);
        $comment = ApprovalActionRecorder::normalizeComment($comment, false);
        $normalizedRequestId = $requestId !== null ? ApprovalActionRecorder::normalizeRequestId($requestId) : null;
        $now = CarbonImmutable::now();

        return DB::transaction(function () use ($tenantId, $businessType, $businessId, $submitter, $comment, $normalizedRequestId, $now): array {
            $subject = $this->lockSubject($tenantId, $businessType, $businessId);

            if ($subject['submitter_id'] !== (int) $submitter->id) {
                throw ApprovalException::forbidden('Only the submitter can withdraw this approval.');
            }

            if ($normalizedRequestId !== null) {
                $replay = $this->recorder->replay($tenantId, $normalizedRequestId, $businessType, $businessId, 'withdraw', (int) $submitter->id);

                if ($replay !== null) {
                    return ['subject' => $subject, 'record' => ApprovalActionRecorder::serializeRecord($replay), 'idempotent' => true];
                }
            }

            $status = $subject['approval_status'];

            if ($status === 'withdrawn') {
                return ['subject' => $subject, 'record' => null, 'idempotent' => true];
            }

            if ($status !== 'pending') {
                throw ApprovalException::notPending($status);
            }

            if (! $this->router->routeConfig($tenantId, $businessType)['allow_withdraw']) {
                throw ApprovalException::withdrawNotAllowed();
            }

            $requestIdValue = $normalizedRequestId ?? ApprovalActionRecorder::normalizeRequestId(null);
            $before = ApprovalActionRecorder::snapshot($subject);
            $related = $subject['approver_id'] === null ? null : ['current_approver_id' => $subject['approver_id']];
            $record = $this->recorder->record(
                $tenantId,
                $businessType,
                $businessId,
                (int) $submitter->id,
                'withdraw',
                $comment,
                $requestIdValue,
                null,
                $related,
                $now,
            );
            $this->subjects->setDecision($tenantId, $businessType, $businessId, 'withdrawn', $now);
            $afterSubject = $this->subjects->get($tenantId, $businessType, $businessId) ?? $subject;
            $after = ApprovalActionRecorder::snapshot($afterSubject);
            $this->recorder->audit(
                'approval.withdraw',
                $businessType,
                $businessId,
                $tenantId,
                (int) $submitter->id,
                $before,
                $after,
                $requestIdValue,
                (int) $record->id,
            );
            $this->recorder->emitAction(
                'withdrawn',
                $tenantId,
                $businessType,
                $businessId,
                (int) $submitter->id,
                $requestIdValue,
                $comment,
                (int) $record->id,
                $afterSubject,
                $before,
                $after,
            );

            return ['subject' => $afterSubject, 'record' => ApprovalActionRecorder::serializeRecord($record), 'idempotent' => false];
        });
    }

    /**
     * Evaluate timeout reminder/escalation for one pending approval.
     *
     * @return array{subject: ApprovalSubject, records: list<array<string, mixed>>, reminded: bool, escalated: bool, reason: string}
     *
     * @throws ApprovalException
     */
    public function processTimeout(SysUser $operator, string $businessType, int $businessId, ?CarbonInterface $now = null): array
    {
        return $this->timeouts->process($operator, $businessType, $businessId, $now);
    }

    /**
     * @return array{subject: ApprovalSubject, records: list<array<string, mixed>>, reminded: bool, escalated: bool, reason: string}
     *
     * @throws ApprovalException
     */
    public function timeout(SysUser $operator, string $businessType, int $businessId, ?CarbonInterface $now = null): array
    {
        return $this->processTimeout($operator, $businessType, $businessId, $now);
    }

    /**
     * @param  array{business_type?: string, status?: string, limit?: int}  $filters
     * @return list<array<string, mixed>>
     *
     * @throws ApprovalException
     */
    public function inbox(SysUser $user, array $filters = []): array
    {
        return $this->queries->inbox($user, $filters);
    }

    /**
     * @param  array{business_type?: string, status?: string, limit?: int}  $filters
     * @return array{submitted: list<ApprovalSubject>, processed: list<array<string, mixed>>}
     *
     * @throws ApprovalException
     */
    public function outbox(SysUser $user, array $filters = []): array
    {
        return $this->queries->outbox($user, $filters);
    }

    /**
     * @return array{subject: ApprovalSubject, history: list<array<string, mixed>>, available_actions: list<string>, allow_transfer: bool, allow_withdraw: bool}
     *
     * @throws ApprovalException
     */
    public function detail(SysUser $user, string $businessType, int $businessId): array
    {
        return $this->queries->detail($user, $businessType, $businessId);
    }

    /**
     * @return array{subject: ApprovalSubject, record: array<string, mixed>|null, idempotent: bool}
     */
    private function decide(SysUser $actor, string $businessType, int $businessId, string $action, ?string $comment, ?string $requestId): array
    {
        $tenantId = $this->tenantId($actor);
        $this->assertActiveUser($actor);
        $this->assertIdentity($businessType, $businessId);
        $comment = ApprovalActionRecorder::normalizeComment($comment, $action === 'reject');
        $normalizedRequestId = $requestId !== null ? ApprovalActionRecorder::normalizeRequestId($requestId) : null;
        $now = CarbonImmutable::now();
        $newStatus = $action === 'approve' ? 'approved' : 'rejected';

        return DB::transaction(function () use ($tenantId, $businessType, $businessId, $actor, $action, $comment, $normalizedRequestId, $now, $newStatus): array {
            $subject = $this->lockSubject($tenantId, $businessType, $businessId);

            if ($subject['submitter_id'] === (int) $actor->id) {
                throw ApprovalException::selfApprovalForbidden();
            }

            if ($normalizedRequestId !== null) {
                $replay = $this->recorder->replay($tenantId, $normalizedRequestId, $businessType, $businessId, $action, (int) $actor->id);

                if ($replay !== null) {
                    return ['subject' => $subject, 'record' => ApprovalActionRecorder::serializeRecord($replay), 'idempotent' => true];
                }
            }

            $status = $subject['approval_status'];
            $isApprover = $subject['approver_id'] === (int) $actor->id;

            if ($status !== 'pending') {
                if (! $isApprover) {
                    throw ApprovalException::forbidden('Only the assigned approver can act on this approval.');
                }

                if ($status === $newStatus) {
                    return ['subject' => $subject, 'record' => null, 'idempotent' => true];
                }

                // A transition-bound approval resets approval_status to
                // not_required when consumed; repeating the approve stays
                // idempotent for the approver who granted it.
                if ($status === 'not_required' && $newStatus === 'approved' && $this->approvedByActor($tenantId, $businessType, $businessId, (int) $actor->id)) {
                    return ['subject' => $subject, 'record' => null, 'idempotent' => true];
                }

                throw ApprovalException::notPending($status);
            }

            if (! $isApprover) {
                throw ApprovalException::forbidden('Only the assigned approver can act on this approval.');
            }

            $requestIdValue = $normalizedRequestId ?? ApprovalActionRecorder::normalizeRequestId(null);
            $before = ApprovalActionRecorder::snapshot($subject);
            $bound = $action === 'approve' ? $this->boundSubmit($tenantId, $businessType, $businessId) : null;
            $relatedIds = $bound === null ? null : [
                'transition' => $bound['transition'],
                'submit_record_id' => $bound['id'],
            ];
            $record = $this->recorder->record(
                $tenantId,
                $businessType,
                $businessId,
                (int) $actor->id,
                $action,
                $comment,
                $requestIdValue,
                null,
                $relatedIds,
                $now,
            );
            $this->subjects->setDecision($tenantId, $businessType, $businessId, $newStatus, $now);
            $afterSubject = $this->subjects->get($tenantId, $businessType, $businessId) ?? $subject;
            $after = ApprovalActionRecorder::snapshot($afterSubject);

            if ($bound !== null) {
                // Applying the approved transition inside the same transaction;
                // failures roll the approval decision back.
                try {
                    $this->transitions->execute(
                        $actor,
                        $businessType,
                        $businessId,
                        $bound['transition'],
                        $bound['payload'],
                        (int) $record->id,
                    );
                } catch (StateDefinitionNotFoundException) {
                    throw ApprovalException::conflict(
                        "Approved transition [{$bound['transition']}] could not be applied: state definition is missing.",
                        ['reason' => 'state_definition_not_found'],
                    );
                }

                $afterSubject = $this->subjects->get($tenantId, $businessType, $businessId) ?? $afterSubject;
            }

            $this->recorder->audit(
                $action === 'approve' ? 'approval.approve' : 'approval.reject',
                $businessType,
                $businessId,
                $tenantId,
                (int) $actor->id,
                $before,
                $after,
                $requestIdValue,
                (int) $record->id,
            );
            $this->recorder->emitAction(
                $action === 'approve' ? 'approved' : 'rejected',
                $tenantId,
                $businessType,
                $businessId,
                (int) $actor->id,
                $requestIdValue,
                $comment,
                (int) $record->id,
                $afterSubject,
                $before,
                $after,
            );

            return ['subject' => $afterSubject, 'record' => ApprovalActionRecorder::serializeRecord($record), 'idempotent' => false];
        });
    }

    private function tenantId(SysUser $user): int
    {
        $tenantId = (int) $user->tenant_id;

        if ($tenantId <= 0) {
            throw ApprovalException::validation('User tenant_id must be positive.');
        }

        return $tenantId;
    }

    /**
     * Latest transition-bound submit record for the business record, if any.
     *
     * @return array{id: int, transition: string, payload: array<string, mixed>}|null
     */
    private function boundSubmit(int $tenantId, string $businessType, int $businessId): ?array
    {
        $record = ApprovalRecord::query()
            ->where('tenant_id', $tenantId)
            ->where('business_type', $businessType)
            ->where('business_id', $businessId)
            ->where('action', StateMachineRules::APPROVAL_SUBMIT_ACTION)
            ->whereNotNull('related_ids->transition')
            ->orderByDesc('id')
            ->first();

        if (! $record instanceof ApprovalRecord) {
            return null;
        }

        $related = $record->related_ids;
        $transition = is_array($related) ? ($related['transition'] ?? null) : null;
        $payload = is_array($related) && is_array($related['payload'] ?? null) ? $related['payload'] : [];

        if (! is_string($transition) || $transition === '') {
            return null;
        }

        /** @var array<string, mixed> $payload */
        return ['id' => (int) $record->id, 'transition' => $transition, 'payload' => $payload];
    }

    private function approvedByActor(int $tenantId, string $businessType, int $businessId, int $actorId): bool
    {
        $latest = ApprovalRecord::query()
            ->where('tenant_id', $tenantId)
            ->where('business_type', $businessType)
            ->where('business_id', $businessId)
            ->where('action', 'approve')
            ->orderByDesc('id')
            ->first();

        return $latest instanceof ApprovalRecord && (int) $latest->approver_id === $actorId;
    }

    private function assertActiveUser(SysUser $user): void
    {
        if ($user->status !== 'active' || ($user->locked_until !== null && $user->locked_until->isFuture())) {
            throw ApprovalException::forbidden();
        }
    }

    private function assertIdentity(string $businessType, int $businessId): void
    {
        $this->router->assertBusinessType($businessType);

        if ($businessId <= 0) {
            throw ApprovalException::validation('business_id must be positive.', ['business_id' => 'invalid']);
        }
    }

    /**
     * @return ApprovalSubject
     */
    private function lockSubject(int $tenantId, string $businessType, int $businessId): array
    {
        $subject = $this->subjects->lock($tenantId, $businessType, $businessId);

        if ($subject === null) {
            throw ApprovalException::notFound($businessType, $businessId);
        }

        return $subject;
    }
}
