<?php

namespace App\Domain\Approval;

use App\Domain\Audit\OperationLogger;
use App\Domain\Flow\DomainEvent;
use App\Domain\Flow\DomainEventBus;
use App\Http\Middleware\RequestId;
use App\Models\ApprovalRecord;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

/**
 * Writes the B11 approval action row, the B12 audit row and the approval.*
 * domain event for one approval action inside the caller's transaction
 * (design 02 §2.2). No nested transaction is opened here; audit/event
 * failures propagate so ApprovalService rolls back B11 and the subject.
 *
 * B11 approver_id convention by action:
 *  - approve/reject: acting approver (also the current approver)
 *  - transfer: acting (original) approver; original_approver_id = same actor
 *    (design 02 §2.1 "transfer record original_approver_id"); related_ids carries
 *    from_approver_id/to_approver_id
 *  - withdraw: acting submitter; related_ids.current_approver_id records the
 *    pending approver at withdrawal time
 *  - timeout_remind: reminded current approver (related_ids.kind=remind) or
 *    new approver on escalation (related_ids.kind=escalate,
 *    original_approver_id=previous approver)
 */
final class ApprovalActionRecorder
{
    public const MAX_COMMENT_LENGTH = 2000;

    public function __construct(
        private readonly OperationLogger $logger,
        private readonly DomainEventBus $events,
    ) {}

    public static function normalizeRequestId(?string $requestId): string
    {
        if ($requestId === null) {
            return (string) Str::uuid();
        }

        $trimmed = trim($requestId);

        if ($trimmed === '' || ! RequestId::isValid($trimmed)) {
            throw ApprovalException::validation(
                'request_id must match ^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$.',
                ['request_id' => 'invalid'],
            );
        }

        return $trimmed;
    }

    public static function normalizeComment(?string $comment, bool $required): ?string
    {
        if ($comment === null) {
            if ($required) {
                throw ApprovalException::validation('comment is required.', ['comment' => 'required']);
            }

            return null;
        }

        $trimmed = trim($comment);

        if ($trimmed === '') {
            if ($required) {
                throw ApprovalException::validation('comment is required.', ['comment' => 'required']);
            }

            return null;
        }

        if (mb_strlen($trimmed) > self::MAX_COMMENT_LENGTH) {
            throw ApprovalException::validation(
                'comment must not exceed '.self::MAX_COMMENT_LENGTH.' characters.',
                ['comment' => 'too_long'],
            );
        }

        return $trimmed;
    }

    /**
     * Return the existing B11 row for a repeated request_id, or null when the
     * request_id is unseen. Reusing a request_id for a different business,
     * action or actor raises APPROVAL_CONFLICT (409).
     *
     * ApprovalService calls this while holding the subject row lock, so
     * concurrent callbacks on the same business record are serialized; B11
     * still has no unique index on request_id.
     */
    public function replay(
        int $tenantId,
        string $requestId,
        string $businessType,
        int $businessId,
        string $action,
        int $actorId,
    ): ?ApprovalRecord {
        $record = ApprovalRecord::query()
            ->where('tenant_id', $tenantId)
            ->where('request_id', $requestId)
            ->first();

        if ($record === null) {
            return null;
        }

        if ($record->business_type !== $businessType
            || (int) $record->business_id !== $businessId
            || $record->action !== $action
            || (int) $record->approver_id !== $actorId) {
            throw ApprovalException::conflict(
                'request_id was already used for another approval action.',
                ['request_id' => 'reused'],
            );
        }

        return $record;
    }

    /**
     * @param  array<mixed>|null  $relatedIds
     */
    public function record(
        int $tenantId,
        string $businessType,
        int $businessId,
        int $approverId,
        string $action,
        ?string $comment,
        string $requestId,
        ?int $originalApproverId = null,
        ?array $relatedIds = null,
        ?CarbonInterface $actedAt = null,
        int $stepNo = 1,
    ): ApprovalRecord {
        return ApprovalRecord::create([
            'tenant_id' => $tenantId,
            'business_type' => $businessType,
            'business_id' => $businessId,
            'step_no' => $stepNo,
            'approver_id' => $approverId,
            'original_approver_id' => $originalApproverId,
            'action' => $action,
            'comment' => $comment,
            'request_id' => $requestId,
            'related_ids' => $relatedIds,
            'acted_at' => $actedAt ?? CarbonImmutable::now(),
        ]);
    }

    /**
     * @param  array<mixed>|null  $before
     * @param  array<mixed>|null  $after
     */
    public function audit(
        string $action,
        string $businessType,
        int $businessId,
        int $tenantId,
        int $actorId,
        ?array $before,
        ?array $after,
        string $requestId,
        ?int $relatedApprovalId = null,
        string $actorType = 'human',
    ): void {
        $normalizedType = in_array($actorType, ['human', 'automation', 'ai_agent', 'system'], true) ? $actorType : 'human';

        /** @var array{tenant_id: int, actor_type: string, actor_id: int, request_id: string} $overrides */
        $overrides = [
            'tenant_id' => $tenantId,
            'actor_type' => $normalizedType,
            'actor_id' => $actorId,
            'request_id' => $requestId,
        ];

        $this->logger->log(
            action: $action,
            objectType: $businessType,
            objectId: (string) $businessId,
            before: $before,
            after: $after,
            relatedApprovalId: $relatedApprovalId,
            overrides: $overrides,
        );
    }

    /**
     * Dispatch an approval.<action> domain event (submitted, approved,
     * rejected, transferred, withdrawn, timeout_remind, timeout_escalate)
     * with the shared actor/tenant/request context.
     *
     * @param  array<mixed>  $record
     * @param  array<mixed>  $before
     * @param  array<mixed>  $after
     * @param  array<mixed>  $extra
     */
    public function emitAction(
        string $eventAction,
        int $tenantId,
        string $businessType,
        int $businessId,
        int $actorId,
        string $requestId,
        ?string $comment,
        ?int $recordId,
        array $record,
        array $before,
        array $after,
        array $extra = [],
        string $actorType = 'human',
    ): void {
        $normalizedType = in_array($actorType, ['human', 'automation', 'ai_agent', 'system'], true) ? $actorType : 'human';

        $this->events->dispatch(new DomainEvent('approval', $eventAction, $record, $before, $after, [
            'tenant_id' => $tenantId,
            'actor_type' => $normalizedType,
            'actor_id' => $actorId,
            'business_type' => $businessType,
            'business_id' => $businessId,
            'request_id' => $requestId,
            'comment' => $comment,
            'approval_record_id' => $recordId,
            ...$extra,
        ]));
    }

    /**
     * @param  array{approval_status: string, approver_id: int|null, submitted_at: string|null, decided_at: string|null}  $subject
     * @return array{approval_status: string, approver_id: int|null, submitted_at: string|null, decided_at: string|null}
     */
    public static function snapshot(array $subject): array
    {
        return [
            'approval_status' => $subject['approval_status'],
            'approver_id' => $subject['approver_id'],
            'submitted_at' => $subject['submitted_at'],
            'decided_at' => $subject['decided_at'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function serializeRecord(ApprovalRecord $record): array
    {
        return [
            'id' => (int) $record->id,
            'tenant_id' => (int) $record->tenant_id,
            'business_type' => $record->business_type,
            'business_id' => (int) $record->business_id,
            'step_no' => (int) $record->step_no,
            'approver_id' => (int) $record->approver_id,
            'original_approver_id' => $record->original_approver_id === null ? null : (int) $record->original_approver_id,
            'action' => $record->action,
            'comment' => $record->comment,
            'request_id' => $record->request_id,
            'related_ids' => $record->related_ids,
            'acted_at' => $record->acted_at->toIso8601String(),
        ];
    }
}
