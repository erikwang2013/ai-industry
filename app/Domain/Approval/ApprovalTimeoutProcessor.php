<?php

namespace App\Domain\Approval;

use App\Models\ApprovalRecord;
use App\Models\SysTenant;
use App\Models\SysUser;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Timeout evaluation for pending approvals (design 02 §2.1-2.2).
 *
 * - remind_after_minutes: writes B11 action=timeout_remind with
 *   related_ids.kind=remind, at most once per calendar day (tenant timezone)
 *   per approval.
 * - escalate_after_minutes: once per approval, reassigns the subject approver
 *   to timeout.escalate_to (resolved excluding the submitter) and writes B11
 *   action=timeout_remind with related_ids.kind=escalate,
 *   original_approver_id=previous approver. Escalation supersedes a reminder
 *   that becomes due in the same evaluation.
 *
 * Notification delivery is intentionally left to the notification engine
 * (P2-BE-15): this only records B11/B12 rows and dispatches domain events
 * (approval.timeout_remind / approval.timeout_escalate). There is no
 * scheduler or batch scanner here; callers scan pending approvals and invoke
 * process() per subject.
 *
 * @phpstan-import-type ApprovalSubject from ApprovalSubjectStore
 */
class ApprovalTimeoutProcessor
{
    public function __construct(
        private readonly ApprovalRouter $router,
        private readonly ApprovalSubjectStore $subjects,
        private readonly ApprovalActionRecorder $recorder,
    ) {}

    /**
     * @return array{subject: ApprovalSubject, records: list<array<string, mixed>>, reminded: bool, escalated: bool, reason: string}
     *
     * @throws ApprovalException
     */
    public function process(SysUser $operator, string $businessType, int $businessId, ?CarbonInterface $now = null): array
    {
        $tenantId = (int) $operator->tenant_id;

        if ($tenantId <= 0) {
            throw ApprovalException::validation('User tenant_id must be positive.');
        }

        if ($operator->status !== 'active' || ($operator->locked_until !== null && $operator->locked_until->isFuture())) {
            throw ApprovalException::forbidden();
        }

        $this->router->assertBusinessType($businessType);

        if ($businessId <= 0) {
            throw ApprovalException::validation('business_id must be positive.', ['business_id' => 'invalid']);
        }

        $current = $now === null ? CarbonImmutable::now() : CarbonImmutable::instance($now);

        return DB::transaction(function () use ($operator, $tenantId, $businessType, $businessId, $current): array {
            $subject = $this->subjects->lock($tenantId, $businessType, $businessId);

            if ($subject === null) {
                throw ApprovalException::notFound($businessType, $businessId);
            }

            $noop = fn (string $reason): array => [
                'subject' => $subject,
                'records' => [],
                'reminded' => false,
                'escalated' => false,
                'reason' => $reason,
            ];

            if ($subject['approval_status'] !== 'pending') {
                return $noop('not_pending');
            }

            $submittedAt = $this->parseTime($subject['submitted_at']);

            if ($submittedAt === null || ! $current->greaterThan($submittedAt)) {
                return $noop('not_due');
            }

            $timeout = $this->router->routeConfig($tenantId, $businessType)['timeout'];
            $elapsed = (float) $submittedAt->diffInMinutes($current);
            $escalateAt = $timeout['escalate_after_minutes'];
            $remindAt = $timeout['remind_after_minutes'];
            $escalateDue = $escalateAt !== null && $elapsed >= (float) $escalateAt;
            $remindDue = $remindAt !== null && $elapsed >= (float) $remindAt;

            if (! $escalateDue && ! $remindDue) {
                return $noop('not_due');
            }

            $existing = ApprovalRecord::query()
                ->where('tenant_id', $tenantId)
                ->where('business_type', $businessType)
                ->where('business_id', $businessId)
                ->where('action', 'timeout_remind')
                ->orderBy('id')
                ->get();
            $escalated = $existing->contains(fn (ApprovalRecord $record): bool => $this->kind($record) === 'escalate');
            $day = $this->localDay($current, $tenantId);
            $notifiedToday = $existing->contains(
                fn (ApprovalRecord $record): bool => is_array($record->related_ids) && ($record->related_ids['date'] ?? null) === $day,
            );
            $requestId = ApprovalActionRecorder::normalizeRequestId(null);

            if ($escalateDue && ! $escalated) {
                return $this->escalate($operator, $tenantId, $businessType, $businessId, $subject, $timeout['escalate_to'], $day, $requestId, $current);
            }

            if ($remindDue && ! $notifiedToday) {
                return $this->remind($operator, $tenantId, $businessType, $businessId, $subject, $remindAt, $day, $requestId, $current);
            }

            return $noop($escalated ? 'already_escalated' : 'already_reminded_today');
        });
    }

    /**
     * @param  ApprovalSubject  $subject
     * @return array{subject: ApprovalSubject, records: list<array<string, mixed>>, reminded: bool, escalated: bool, reason: string}
     */
    private function remind(
        SysUser $operator,
        int $tenantId,
        string $businessType,
        int $businessId,
        array $subject,
        int|float|null $remindAt,
        string $day,
        string $requestId,
        CarbonImmutable $now,
    ): array {
        $approverId = $subject['approver_id'];

        if ($approverId === null) {
            return [
                'subject' => $subject,
                'records' => [],
                'reminded' => false,
                'escalated' => false,
                'reason' => 'no_approver',
            ];
        }

        $related = ['kind' => 'remind', 'date' => $day, 'threshold_minutes' => $remindAt];

        return DB::transaction(function () use ($operator, $tenantId, $businessType, $businessId, $subject, $approverId, $related, $requestId, $now): array {
            $before = ApprovalActionRecorder::snapshot($subject);
            $record = $this->recorder->record(
                $tenantId,
                $businessType,
                $businessId,
                $approverId,
                'timeout_remind',
                null,
                $requestId,
                null,
                $related,
                $now,
            );
            $after = ApprovalActionRecorder::snapshot($subject);
            $this->recorder->audit('approval.timeout_remind', $businessType, $businessId, $tenantId, (int) $operator->id, $before, $after, $requestId, (int) $record->id);
            $this->recorder->emitAction(
                'timeout_remind',
                $tenantId,
                $businessType,
                $businessId,
                (int) $operator->id,
                $requestId,
                null,
                (int) $record->id,
                $subject,
                $before,
                $after,
            );

            return [
                'subject' => $subject,
                'records' => [ApprovalActionRecorder::serializeRecord($record)],
                'reminded' => true,
                'escalated' => false,
                'reason' => 'reminded',
            ];
        });
    }

    /**
     * @param  ApprovalSubject  $subject
     * @return array{subject: ApprovalSubject, records: list<array<string, mixed>>, reminded: bool, escalated: bool, reason: string}
     */
    private function escalate(
        SysUser $operator,
        int $tenantId,
        string $businessType,
        int $businessId,
        array $subject,
        ?string $ref,
        string $day,
        string $requestId,
        CarbonImmutable $now,
    ): array {
        if ($ref === null) {
            throw ApprovalException::approverUnavailable('escalate_to');
        }

        $target = $this->router->resolveReference($tenantId, $ref, $subject['submitter_id']);

        if ($target === null) {
            throw ApprovalException::approverUnavailable($ref);
        }

        $previousApproverId = $subject['approver_id'];
        $related = [
            'kind' => 'escalate',
            'date' => $day,
            'ref' => $ref,
            'from_approver_id' => $previousApproverId,
            'to_approver_id' => (int) $target->id,
        ];

        return DB::transaction(function () use ($operator, $tenantId, $businessType, $businessId, $subject, $target, $previousApproverId, $related, $requestId, $now): array {
            $before = ApprovalActionRecorder::snapshot($subject);
            $record = $this->recorder->record(
                $tenantId,
                $businessType,
                $businessId,
                (int) $target->id,
                'timeout_remind',
                null,
                $requestId,
                $previousApproverId,
                $related,
                $now,
            );
            $this->subjects->updateApprover($tenantId, $businessType, $businessId, (int) $target->id);
            $afterSubject = $this->subjects->get($tenantId, $businessType, $businessId) ?? $subject;
            $after = ApprovalActionRecorder::snapshot($afterSubject);
            $this->recorder->audit('approval.timeout_escalate', $businessType, $businessId, $tenantId, (int) $operator->id, $before, $after, $requestId, (int) $record->id);
            $this->recorder->emitAction(
                'timeout_escalate',
                $tenantId,
                $businessType,
                $businessId,
                (int) $operator->id,
                $requestId,
                null,
                (int) $record->id,
                $afterSubject,
                $before,
                $after,
                [
                    'escalate_to' => $related['ref'],
                    'previous_approver_id' => $previousApproverId,
                    'escalated_to_user_id' => (int) $target->id,
                ],
            );

            return [
                'subject' => $afterSubject,
                'records' => [ApprovalActionRecorder::serializeRecord($record)],
                'reminded' => false,
                'escalated' => true,
                'reason' => 'escalated',
            ];
        });
    }

    private function kind(ApprovalRecord $record): string
    {
        return is_array($record->related_ids) && is_string($record->related_ids['kind'] ?? null)
            ? $record->related_ids['kind']
            : '';
    }

    private function localDay(CarbonImmutable $now, int $tenantId): string
    {
        $timezone = SysTenant::query()->whereKey($tenantId)->value('timezone');

        if (! is_string($timezone) || $timezone === '') {
            $timezone = 'UTC';
        }

        try {
            return $now->setTimezone($timezone)->toDateString();
        } catch (Throwable) {
            return $now->toDateString();
        }
    }

    private function parseTime(?string $value): ?CarbonImmutable
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }
    }
}
