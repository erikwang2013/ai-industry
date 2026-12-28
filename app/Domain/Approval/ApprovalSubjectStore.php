<?php

namespace App\Domain\Approval;

use Carbon\CarbonInterface;

/**
 * Adapter boundary between the generic approval framework and a business
 * subject's own table (design 02 §2.2: approval_status, approver_id,
 * submitted_at, decided_at).
 *
 * A business module (e.g. a RecordService/entity adapter for unplanned_change)
 * implements this interface to map its table/columns to the normalized
 * ApprovalSubject shape, e.g. submitter_id = created_by or owner_id, and
 * writes through the caller's current DB connection so ApprovalService's
 * transaction also covers the business row. No default adapter exists because
 * tenant business tables are dynamic; callers bind their adapter in the
 * container or inject it directly.
 *
 * @phpstan-type ApprovalSubject array{
 *     tenant_id: int,
 *     business_type: string,
 *     business_id: int,
 *     submitter_id: int,
 *     approval_status: string,
 *     approver_id: int|null,
 *     submitted_at: string|null,
 *     decided_at: string|null,
 *     version: int
 * }
 */
interface ApprovalSubjectStore
{
    /**
     * Return the subject when it exists in the tenant, otherwise null.
     *
     * @return ApprovalSubject|null
     */
    public function get(int $tenantId, string $businessType, int $businessId): ?array;

    /**
     * Return the subject row locked FOR UPDATE so concurrent approval actions
     * on the same business record are serialized inside the caller's transaction.
     *
     * @return ApprovalSubject|null
     */
    public function lock(int $tenantId, string $businessType, int $businessId): ?array;

    /**
     * Mark the subject pending with the resolved approver and submission time
     * (clears decided_at, bumps version).
     */
    public function setPending(int $tenantId, string $businessType, int $businessId, int $approverId, CarbonInterface $submittedAt): void;

    /**
     * Mark the subject terminal/decided with approval_status and decided_at.
     */
    public function setDecision(int $tenantId, string $businessType, int $businessId, string $status, CarbonInterface $decidedAt): void;

    /**
     * Reassign the current approver (transfer or timeout escalation).
     */
    public function updateApprover(int $tenantId, string $businessType, int $businessId, int $approverId): void;

    /**
     * Pending subjects currently assigned to the approver, oldest submission first.
     *
     * @return list<ApprovalSubject>
     */
    public function listPendingForApprover(int $tenantId, int $userId): array;

    /**
     * Subjects submitted by the user, newest submission first.
     *
     * @return list<ApprovalSubject>
     */
    public function listBySubmitter(int $tenantId, int $userId): array;
}
