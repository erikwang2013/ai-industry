<?php

namespace App\Domain\Approval;

use App\Models\ApprovalRecord;
use App\Models\SysUser;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Approval center read side (design 02 §2.2, design 03 §3.6): inbox (pending
 * approvals assigned to me with timeout state), outbox (submitted by me plus
 * B11 actions I performed) and detail (subject + B11 history + available
 * actions for the approval card). Every query is tenant-scoped and the actor
 * must be an active, unlocked user.
 *
 * inbox/outbox limit defaults to 100 (max 500); filters: business_type,
 * status (outbox submitted list / inbox passes pending through), limit.
 * detail is visible to the submitter, the current approver and anyone who
 * has acted on the approval; others receive FORBIDDEN. If the route config
 * is missing, allow_transfer/allow_withdraw default to false for detail.
 *
 * @phpstan-import-type ApprovalSubject from ApprovalSubjectStore
 */
class ApprovalQueryService
{
    public function __construct(
        private readonly ApprovalRouter $router,
        private readonly ApprovalSubjectStore $subjects,
    ) {}

    /**
     * Pending approvals assigned to the user, with a timeout_state of
     * ok / remind_due / escalate_due (null when the route has no timeout).
     *
     * @param  array{business_type?: string, status?: string, limit?: int}  $filters
     * @return list<array<string, mixed>>
     *
     * @throws ApprovalException
     */
    public function inbox(SysUser $user, array $filters = []): array
    {
        $tenantId = $this->tenantId($user);
        $this->assertActiveUser($user);
        $items = $this->filterItems($this->subjects->listPendingForApprover($tenantId, (int) $user->id), $filters);
        $now = CarbonImmutable::now();
        $timeouts = [];
        $result = [];

        foreach ($items as $item) {
            $type = $item['business_type'];
            $timeouts[$type] ??= $this->timeoutFor($tenantId, $type);
            /** @var array<string, mixed> $row */
            $row = $item;
            $row['timeout_state'] = $this->timeoutState($item['submitted_at'], $timeouts[$type], $now);
            $result[] = $row;
        }

        return array_slice($result, 0, $this->limitFor($filters));
    }

    /**
     * Approvals submitted by the user plus B11 actions the user performed
     * (approve/reject/transfer/withdraw).
     *
     * @param  array{business_type?: string, status?: string, limit?: int}  $filters
     * @return array{submitted: list<ApprovalSubject>, processed: list<array<string, mixed>>}
     *
     * @throws ApprovalException
     */
    public function outbox(SysUser $user, array $filters = []): array
    {
        $tenantId = $this->tenantId($user);
        $this->assertActiveUser($user);
        $limit = $this->limitFor($filters);
        $submitted = array_slice(
            $this->filterItems($this->subjects->listBySubmitter($tenantId, (int) $user->id), $filters),
            0,
            $limit,
        );
        $query = ApprovalRecord::query()
            ->where('tenant_id', $tenantId)
            ->where('approver_id', (int) $user->id)
            ->whereIn('action', ['approve', 'reject', 'transfer', 'withdraw']);
        $businessType = $filters['business_type'] ?? null;

        if (is_string($businessType) && $businessType !== '') {
            $query->where('business_type', $businessType);
        }

        /** @var list<array<string, mixed>> $processed */
        $processed = $query->orderByDesc('acted_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn (ApprovalRecord $record): array => ApprovalActionRecorder::serializeRecord($record))
            ->values()
            ->all();

        return ['submitted' => $submitted, 'processed' => $processed];
    }

    /**
     * Subject state, B11 history and actions available to the user.
     *
     * @return array{subject: ApprovalSubject, history: list<array<string, mixed>>, available_actions: list<string>, allow_transfer: bool, allow_withdraw: bool}
     *
     * @throws ApprovalException
     */
    public function detail(SysUser $user, string $businessType, int $businessId): array
    {
        $tenantId = $this->tenantId($user);
        $this->assertActiveUser($user);
        $this->router->assertBusinessType($businessType);

        if ($businessId <= 0) {
            throw ApprovalException::validation('business_id must be positive.', ['business_id' => 'invalid']);
        }

        $subject = $this->subjects->get($tenantId, $businessType, $businessId);

        if ($subject === null) {
            throw ApprovalException::notFound($businessType, $businessId);
        }

        $records = ApprovalRecord::query()
            ->where('tenant_id', $tenantId)
            ->where('business_type', $businessType)
            ->where('business_id', $businessId)
            ->orderBy('acted_at')
            ->orderBy('id')
            ->get();
        $userId = (int) $user->id;
        $isSubmitter = $subject['submitter_id'] === $userId;
        $isApprover = $subject['approver_id'] === $userId;
        $hasActed = $records->contains(fn (ApprovalRecord $record): bool => (int) $record->approver_id === $userId);

        if (! $isSubmitter && ! $isApprover && ! $hasActed) {
            throw ApprovalException::forbidden('Only approval participants can view this approval.');
        }

        $flags = $this->allowFlags($tenantId, $businessType);
        $actions = [];

        if ($subject['approval_status'] === 'pending') {
            if ($isApprover && ! $isSubmitter) {
                $actions[] = 'approve';
                $actions[] = 'reject';

                if ($flags['allow_transfer']) {
                    $actions[] = 'transfer';
                }
            }

            if ($isSubmitter && $flags['allow_withdraw']) {
                $actions[] = 'withdraw';
            }
        }

        /** @var list<array<string, mixed>> $history */
        $history = $records
            ->map(fn (ApprovalRecord $record): array => ApprovalActionRecorder::serializeRecord($record))
            ->values()
            ->all();

        return [
            'subject' => $subject,
            'history' => $history,
            'available_actions' => $actions,
            'allow_transfer' => $flags['allow_transfer'],
            'allow_withdraw' => $flags['allow_withdraw'],
        ];
    }

    private function tenantId(SysUser $user): int
    {
        $tenantId = (int) $user->tenant_id;

        if ($tenantId <= 0) {
            throw ApprovalException::validation('User tenant_id must be positive.');
        }

        return $tenantId;
    }

    private function assertActiveUser(SysUser $user): void
    {
        if ($user->status !== 'active' || ($user->locked_until !== null && $user->locked_until->isFuture())) {
            throw ApprovalException::forbidden();
        }
    }

    /**
     * @param  list<ApprovalSubject>  $items
     * @param  array{business_type?: string, status?: string, limit?: int}  $filters
     * @return list<ApprovalSubject>
     */
    private function filterItems(array $items, array $filters): array
    {
        $type = $filters['business_type'] ?? null;
        $status = $filters['status'] ?? null;
        $result = [];

        foreach ($items as $item) {
            if (is_string($type) && $type !== '' && $item['business_type'] !== $type) {
                continue;
            }

            if (is_string($status) && $status !== '' && $item['approval_status'] !== $status) {
                continue;
            }

            $result[] = $item;
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function limitFor(array $filters): int
    {
        $limit = $filters['limit'] ?? null;

        return is_int($limit) && $limit > 0 ? min($limit, 500) : 100;
    }

    /**
     * @return array{remind_after_minutes: int|float|null, escalate_after_minutes: int|float|null, escalate_to: string|null}|null
     */
    private function timeoutFor(int $tenantId, string $businessType): ?array
    {
        try {
            return $this->router->routeConfig($tenantId, $businessType)['timeout'];
        } catch (ApprovalException) {
            return null;
        }
    }

    /**
     * @param  array{remind_after_minutes: int|float|null, escalate_after_minutes: int|float|null, escalate_to: string|null}|null  $timeout
     */
    private function timeoutState(?string $submittedAt, ?array $timeout, CarbonImmutable $now): ?string
    {
        if ($timeout === null || $submittedAt === null || $submittedAt === '') {
            return null;
        }

        $escalate = $timeout['escalate_after_minutes'];
        $remind = $timeout['remind_after_minutes'];

        if ($escalate === null && $remind === null) {
            return null;
        }

        try {
            $submitted = CarbonImmutable::parse($submittedAt);
        } catch (Throwable) {
            return null;
        }

        $elapsed = $now->greaterThan($submitted) ? (float) $submitted->diffInMinutes($now) : 0.0;

        if ($escalate !== null && $elapsed >= (float) $escalate) {
            return 'escalate_due';
        }

        if ($remind !== null && $elapsed >= (float) $remind) {
            return 'remind_due';
        }

        return 'ok';
    }

    /**
     * @return array{allow_transfer: bool, allow_withdraw: bool}
     */
    private function allowFlags(int $tenantId, string $businessType): array
    {
        try {
            $config = $this->router->routeConfig($tenantId, $businessType);

            return ['allow_transfer' => $config['allow_transfer'], 'allow_withdraw' => $config['allow_withdraw']];
        } catch (ApprovalException) {
            return ['allow_transfer' => false, 'allow_withdraw' => false];
        }
    }
}
