<?php

namespace App\Domain\Pack;

use App\Domain\Audit\OperationLogger;
use App\Domain\Auth\Rbac\PermissionService;
use App\Domain\Auth\Rbac\RolePermissionMatcher;
use App\Domain\Tenancy\TenantAccess;
use App\Models\ApprovalRecord;
use App\Models\PackOperationRecord;
use App\Models\SysUser;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * SW3 dual approval for a switch request: one tenant owner and one platform
 * admin, two distinct people, neither the requester. Approval/rejection is
 * written to B11 and audited to B12; unauthorized and self-approval attempts
 * are logged as denied and rejected with 403.
 */
final class PackSwitchApprovalService
{
    public function __construct(
        private readonly PermissionService $permissions,
        private readonly OperationLogger $logger,
        private readonly PackSwitchSupport $support,
        private readonly PathRedactor $paths,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function approve(SysUser $user, int $tenantId, int $opId, ?string $comment = null): array
    {
        $record = $this->support->findOperation($tenantId, $opId);
        $role = $this->authorizeApprover($user, $tenantId, $record, 'approve');
        $comment = $this->normalizeComment($comment);

        $denial = null;

        try {
            $result = DB::transaction(function () use ($user, $tenantId, $opId, $comment, $role, &$denial): array {
                DB::select('select pg_advisory_xact_lock(hashtext(?))', ['pack_switch:'.$tenantId]);
                $locked = PackOperationRecord::query()->whereKey($opId)->lockForUpdate()->firstOrFail();
                $existing = $this->approvalRecords($tenantId, $opId);
                $approveRecords = array_values(array_filter($existing, static fn (ApprovalRecord $r): bool => $r->action === 'approve'));
                $byRole = $this->roleMap($approveRecords);

                if (isset($byRole[$role])) {
                    if ((int) $byRole[$role]->approver_id === (int) $user->id) {
                        return $this->summary($locked, $role, false, $byRole[$role], $existing);
                    }
                    $denial = [$locked, 'approve', 'role_already_approved'];
                    throw new PackInstallException(
                        PackInstallException::PACK_SWITCH_NOT_ALLOWED,
                        "The {$role} approval slot is already filled by another approver.",
                        409,
                    );
                }

                if ((int) $user->id === (int) $locked->requested_by) {
                    $denial = [$locked, 'approve', 'self_approval_forbidden'];
                    throw new PackInstallException(
                        PackInstallException::PACK_SWITCH_APPROVAL_REQUIRED,
                        'The requester cannot approve their own pack switch request.',
                        403,
                    );
                }

                if ($locked->status !== 'pending') {
                    $denial = [$locked, 'approve', 'status_'.$locked->status];
                    throw new PackInstallException(
                        PackInstallException::PACK_SWITCH_NOT_ALLOWED,
                        "Switch operation [{$locked->id}] status [{$locked->status}] cannot be approved.",
                        409,
                    );
                }

                if ($this->userApproved($approveRecords, (int) $user->id)) {
                    $denial = [$locked, 'approve', 'duplicate_approver'];
                    throw new PackInstallException(
                        PackInstallException::PACK_SWITCH_APPROVAL_REQUIRED,
                        'Both approval slots must be filled by different people.',
                        409,
                    );
                }

                $approval = ApprovalRecord::create([
                    'tenant_id' => $tenantId,
                    'business_type' => 'pack_switch',
                    'business_id' => $opId,
                    'step_no' => $role === PackSwitchSupport::ROLE_TENANT_OWNER ? 1 : 2,
                    'approver_id' => (int) $user->id,
                    'original_approver_id' => null,
                    'action' => 'approve',
                    'comment' => $comment,
                    'request_id' => $this->support->requestId(),
                    'related_ids' => [
                        'role' => $role,
                        'operation_id' => $opId,
                        'tenant_id' => $tenantId,
                        'pack_id' => $locked->to_pack_id,
                        'pack_version' => $locked->to_version,
                    ],
                    'acted_at' => now(),
                ]);

                $all = $this->approvalRecords($tenantId, $opId);
                $approveAll = array_values(array_filter($all, static fn (ApprovalRecord $r): bool => $r->action === 'approve'));
                $complete = $this->isComplete($approveAll, (int) $locked->requested_by);

                $this->support->appendLog(
                    $locked,
                    'approve',
                    'succeeded',
                    'role='.$role.' approver='.$user->id.' completed='.($complete ? 'yes' : 'no'),
                    ['role' => $role, 'approver_id' => (int) $user->id, 'approval_record_id' => $approval->id],
                );

                if ($complete) {
                    $locked->status = 'approved';
                    $locked->approval_id = $this->latestApprovalId($approveAll);
                }
                $locked->save();

                $this->logger->log(
                    action: 'pack.switch.approve',
                    objectType: 'pack_operation_record',
                    objectId: (string) $locked->id,
                    before: ['status' => 'pending'],
                    after: [
                        'operation_id' => $locked->id,
                        'tenant_id' => $tenantId,
                        'role' => $role,
                        'approver_id' => (int) $user->id,
                        'approval_record_id' => $approval->id,
                        'approved' => $complete,
                        'remaining_roles' => $this->remainingRoles($approveAll),
                        'status' => $locked->status,
                    ],
                    relatedApprovalId: $approval->id,
                    overrides: $this->support->overrides($tenantId, $locked->to_pack_id, $locked->to_version, (int) $user->id),
                );

                return $this->summary($locked->refresh(), $role, $complete, $approval, $all);
            });
        } catch (Throwable $error) {
            if (is_array($denial)) {
                $this->deny($user, $tenantId, $denial[0], $denial[1], $denial[2]);
            }
            throw $error;
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    public function reject(SysUser $user, int $tenantId, int $opId, ?string $comment = null): array
    {
        $record = $this->support->findOperation($tenantId, $opId);
        $role = $this->authorizeApprover($user, $tenantId, $record, 'reject');
        $comment = $this->normalizeComment($comment);

        $denial = null;

        try {
            return DB::transaction(function () use ($user, $tenantId, $opId, $comment, $role, &$denial): array {
                DB::select('select pg_advisory_xact_lock(hashtext(?))', ['pack_switch:'.$tenantId]);
                $locked = PackOperationRecord::query()->whereKey($opId)->lockForUpdate()->firstOrFail();

                if ($locked->status !== 'pending') {
                    $denial = [$locked, 'reject', 'status_'.$locked->status];
                    throw new PackInstallException(
                        PackInstallException::PACK_SWITCH_NOT_ALLOWED,
                        "Switch operation [{$locked->id}] status [{$locked->status}] cannot be rejected.",
                        409,
                    );
                }

                $approval = ApprovalRecord::create([
                    'tenant_id' => $tenantId,
                    'business_type' => 'pack_switch',
                    'business_id' => $opId,
                    'step_no' => $role === PackSwitchSupport::ROLE_TENANT_OWNER ? 1 : 2,
                    'approver_id' => (int) $user->id,
                    'original_approver_id' => null,
                    'action' => 'reject',
                    'comment' => $comment,
                    'request_id' => $this->support->requestId(),
                    'related_ids' => [
                        'role' => $role,
                        'operation_id' => $opId,
                        'tenant_id' => $tenantId,
                        'pack_id' => $locked->to_pack_id,
                        'pack_version' => $locked->to_version,
                    ],
                    'acted_at' => now(),
                ]);

                $message = 'Switch request rejected'.($comment !== null ? ': '.$comment : '');
                $locked->status = 'failed';
                $locked->error_message = $this->support->redact($this->paths, $message);
                $locked->finished_at = now();
                $this->support->appendLog(
                    $locked,
                    'reject',
                    'succeeded',
                    'role='.$role.' approver='.$user->id,
                    ['role' => $role, 'approver_id' => (int) $user->id, 'approval_record_id' => $approval->id],
                );
                $locked->save();

                $all = $this->approvalRecords($tenantId, $opId);
                $this->logger->log(
                    action: 'pack.switch.reject',
                    objectType: 'pack_operation_record',
                    objectId: (string) $locked->id,
                    before: ['status' => 'pending'],
                    after: [
                        'operation_id' => $locked->id,
                        'tenant_id' => $tenantId,
                        'role' => $role,
                        'approver_id' => (int) $user->id,
                        'approval_record_id' => $approval->id,
                        'status' => 'failed',
                        'comment_present' => $comment !== null,
                    ],
                    relatedApprovalId: $approval->id,
                    overrides: $this->support->overrides($tenantId, $locked->to_pack_id, $locked->to_version, (int) $user->id),
                );

                return [
                    'operation' => $locked->refresh(),
                    'role' => $role,
                    'approved' => false,
                    'rejected' => true,
                    'approval_id' => $approval->id,
                    'approvals' => $this->serializeApprovals($all),
                    'remaining_roles' => [],
                ];
            });
        } catch (Throwable $error) {
            if (is_array($denial)) {
                $this->deny($user, $tenantId, $denial[0], $denial[1], $denial[2]);
            }
            throw $error;
        }
    }

    private function authorizeApprover(SysUser $user, int $tenantId, PackOperationRecord $record, string $verb): string
    {
        $isPlatform = TenantAccess::isPlatformAdmin($user);
        $isOwner = ! $isPlatform && $this->isTenantOwner($user, $tenantId);

        if (! $isPlatform && ! $isOwner) {
            $this->deny($user, $tenantId, $record, $verb, 'not_authorized_approver');
            throw new PackInstallException(
                PackInstallException::PACK_SWITCH_APPROVAL_REQUIRED,
                "Only the tenant owner or a platform admin may {$verb} a pack switch.",
                403,
            );
        }

        $permission = $isPlatform ? 'admin:pack:switch' : 'admin:pack:confirm';

        if (! $this->permissions->can($user, $permission, 'pack')) {
            $this->deny($user, $tenantId, $record, $verb, 'missing_permission:'.$permission);
            throw new PackInstallException(
                PackInstallException::PACK_SWITCH_APPROVAL_REQUIRED,
                "Approver lacks permission [{$permission}].",
                403,
            );
        }

        return $isPlatform ? PackSwitchSupport::ROLE_PLATFORM_ADMIN : PackSwitchSupport::ROLE_TENANT_OWNER;
    }

    private function isTenantOwner(SysUser $user, int $tenantId): bool
    {
        if ((int) $user->tenant_id !== $tenantId) {
            return false;
        }

        foreach (RolePermissionMatcher::enabledRoles($user) as $role) {
            if ($role->role_code === RolePermissionMatcher::BASE_TENANT_OWNER) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<ApprovalRecord>
     */
    private function approvalRecords(int $tenantId, int $opId): array
    {
        $rows = ApprovalRecord::query()
            ->where('tenant_id', $tenantId)
            ->where('business_type', 'pack_switch')
            ->where('business_id', $opId)
            ->whereIn('action', ['approve', 'reject'])
            ->orderBy('id')
            ->get();

        $result = [];
        foreach ($rows as $row) {
            $result[] = $row;
        }

        return $result;
    }

    /**
     * @param  list<ApprovalRecord>  $records
     * @return array<string, ApprovalRecord>
     */
    private function roleMap(array $records): array
    {
        $map = [];
        foreach ($records as $record) {
            $role = $this->roleOf($record);
            if ($role !== null && ! isset($map[$role])) {
                $map[$role] = $record;
            }
        }

        return $map;
    }

    private function roleOf(ApprovalRecord $record): ?string
    {
        $related = is_array($record->related_ids) ? $record->related_ids : [];
        $role = $related['role'] ?? null;

        return is_string($role) && in_array($role, PackSwitchSupport::ROLES, true) ? $role : null;
    }

    /**
     * @param  list<ApprovalRecord>  $approveRecords
     */
    private function isComplete(array $approveRecords, int $requesterId): bool
    {
        $byRole = $this->roleMap($approveRecords);

        foreach (PackSwitchSupport::ROLES as $role) {
            if (! isset($byRole[$role])) {
                return false;
            }
        }

        $approvers = array_map(static fn (ApprovalRecord $r): int => (int) $r->approver_id, array_values($byRole));

        return count(array_unique($approvers)) === count(PackSwitchSupport::ROLES)
            && ! in_array($requesterId, $approvers, true);
    }

    /**
     * @param  list<ApprovalRecord>  $approveRecords
     * @return list<string>
     */
    private function remainingRoles(array $approveRecords): array
    {
        $byRole = $this->roleMap($approveRecords);
        $remaining = [];
        foreach (PackSwitchSupport::ROLES as $role) {
            if (! isset($byRole[$role])) {
                $remaining[] = $role;
            }
        }

        return $remaining;
    }

    /**
     * @param  list<ApprovalRecord>  $records
     */
    private function userApproved(array $records, int $userId): bool
    {
        foreach ($records as $record) {
            if ((int) $record->approver_id === $userId) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<ApprovalRecord>  $records
     */
    private function latestApprovalId(array $records): int
    {
        $latest = 0;
        foreach ($records as $record) {
            $latest = max($latest, (int) $record->id);
        }

        return $latest;
    }

    /**
     * @param  list<ApprovalRecord>  $records
     * @return array<string, mixed>
     */
    private function summary(PackOperationRecord $record, string $role, bool $approved, ApprovalRecord $approval, array $records): array
    {
        $approveOnly = array_values(array_filter($records, static fn (ApprovalRecord $r): bool => $r->action === 'approve'));

        return [
            'operation' => $record,
            'role' => $role,
            'approved' => $approved || $record->status === 'approved',
            'rejected' => false,
            'approval_id' => $approval->id,
            'approvals' => $this->serializeApprovals($records),
            'remaining_roles' => $this->remainingRoles($approveOnly),
        ];
    }

    /**
     * @param  list<ApprovalRecord>  $records
     * @return list<array<string, mixed>>
     */
    private function serializeApprovals(array $records): array
    {
        $result = [];
        foreach ($records as $record) {
            $result[] = [
                'id' => $record->id,
                'role' => $this->roleOf($record),
                'action' => $record->action,
                'approver_id' => $record->approver_id,
                'step_no' => $record->step_no,
                'comment' => $record->comment,
                'acted_at' => $record->acted_at->toIso8601String(),
            ];
        }

        return $result;
    }

    private function normalizeComment(?string $comment): ?string
    {
        if ($comment === null) {
            return null;
        }

        $trimmed = trim($comment);

        return $trimmed === '' ? null : mb_substr($trimmed, 0, 1000);
    }

    private function deny(SysUser $user, int $tenantId, PackOperationRecord $record, string $verb, string $reason): void
    {
        $this->logger->denied(
            action: 'pack.switch.'.$verb,
            objectType: 'pack_operation_record',
            reason: $reason,
            objectId: (string) $record->id,
            after: [
                'operation_id' => $record->id,
                'tenant_id' => $tenantId,
                'actor_id' => (int) $user->id,
                'requested_by' => $record->requested_by,
                'status' => $record->status,
            ],
            overrides: $this->support->overrides($tenantId, $record->to_pack_id, $record->to_version, (int) $user->id),
        );
    }
}
