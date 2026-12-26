<?php

namespace App\Domain\DataRequest;

use App\Domain\Audit\OperationLogger;
use App\Models\ApprovalRecord;
use App\Models\Attachment;
use App\Models\DataRequest;
use App\Models\SysTenant;
use App\Models\SysUser;
use Illuminate\Support\Facades\DB;

/**
 * B16 data request workflow: tenant-scoped CRUD list/detail, creation with an
 * initial create step, and an explicit state machine
 * pending -> processing -> completed | rejected (terminal states are final).
 *
 * Deletion proof attachments and optional approval evidence (core.approval_record
 * for business_type=data_request, gated by config data_request.require_approval)
 * are validated before a terminal transition; every mutation writes B12 audit.
 */
class DataRequestService
{
    public const TYPES = ['subject_access', 'subject_correct', 'subject_delete', 'tenant_delete', 'retention_cleanup'];

    public const STATUSES = ['pending', 'processing', 'completed', 'rejected'];

    public const STATUS_PENDING = 'pending';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_REJECTED = 'rejected';

    public const TERMINAL = [self::STATUS_COMPLETED, self::STATUS_REJECTED];

    public function __construct(
        private readonly OperationLogger $logger,
        private readonly DataRequestInputValidator $inputs,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return array{items: list<array<string, mixed>>, pagination: array{total: int, page: int, per_page: int, pages: int}}
     */
    public function list(SysUser $user, array $filters = []): array
    {
        $tenantId = $this->tenantId($user);
        app(\App\Domain\Feature\FeatureFlagService::class)->assertEnabled('data_requests', $tenantId);
        $errors = [];
        $status = $filters['status'] ?? null;
        $type = $filters['request_type'] ?? ($filters['type'] ?? null);

        if ($status !== null && $status !== '' && (! is_string($status) || ! in_array($status, self::STATUSES, true))) {
            $errors['status'][] = 'status must be one of: '.implode(', ', self::STATUSES).'.';
        }

        if ($type !== null && $type !== '' && (! is_string($type) || ! in_array($type, self::TYPES, true))) {
            $errors['request_type'][] = 'request_type must be one of: '.implode(', ', self::TYPES).'.';
        }

        if ($errors !== []) {
            throw new DataRequestException('VALIDATION_FAILED', 422, 'Validation failed.', $errors);
        }

        $page = $this->positiveInt($filters['page'] ?? null, 1);
        $perPage = min(100, $this->positiveInt($filters['per_page'] ?? null, 20));
        $query = DataRequest::query()->where('tenant_id', $tenantId);

        if (is_string($status) && $status !== '') {
            $query->where('status', $status);
        }

        if (is_string($type) && $type !== '') {
            $query->where('request_type', $type);
        }

        $total = (int) (clone $query)->count();
        $rows = $query->orderByDesc('id')->forPage($page, $perPage)->get();
        $items = [];

        foreach ($rows as $row) {
            $items[] = $this->snapshot($row);
        }

        return [
            'items' => $items,
            'pagination' => [
                'total' => $total,
                'page' => $page,
                'per_page' => $perPage,
                'pages' => (int) ceil($total / $perPage),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function get(SysUser $user, int $id): array
    {
        $tenantId = $this->tenantId($user);
        app(\App\Domain\Feature\FeatureFlagService::class)->assertEnabled('data_requests', $tenantId);
        $row = $id > 0 ? DataRequest::query()->find($id) : null;

        if (! $row instanceof DataRequest) {
            throw $this->notFound();
        }

        if ((int) $row->tenant_id !== $tenantId) {
            $this->denyTenantMismatch('data_request.read', $id, (int) $row->tenant_id, $tenantId, (int) $user->id);

            throw $this->notFound();
        }

        return $this->snapshot($row);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function create(SysUser $user, array $input): array
    {
        $tenantId = $this->tenantId($user);
        app(\App\Domain\Feature\FeatureFlagService::class)->assertEnabled('data_requests', $tenantId);
        $this->assertWritable($tenantId, $user);
        $fields = $this->inputs->validateCreate($tenantId, $input);

        $row = DB::transaction(function () use ($tenantId, $fields, $user): DataRequest {
            $row = $this->insertRequest($tenantId, $fields, ['actor_type' => 'human', 'actor_id' => (int) $user->id]);
            $this->logger->log(
                'data_request.create',
                'data_request',
                (string) $row->id,
                null,
                $this->auditSnapshot($row),
                overrides: ['tenant_id' => $tenantId, 'actor_type' => 'human', 'actor_id' => (int) $user->id],
            );

            return $row;
        });

        return $this->snapshot($row);
    }

    /**
     * System-created request used by retention scans (no human actor).
     *
     * @param  array<string, mixed>  $input
     */
    public function createSystem(int $tenantId, array $input): DataRequest
    {
        app(\App\Domain\Feature\FeatureFlagService::class)->assertEnabled('data_requests', $tenantId);
        $tenant = SysTenant::query()->find($tenantId);

        if (! $tenant instanceof SysTenant) {
            throw new DataRequestException('TENANT_NOT_FOUND', 404, 'Tenant was not found.');
        }

        if ($tenant->status !== 'active') {
            throw new DataRequestException('TENANT_INACTIVE', 403, 'Tenant is not active.');
        }

        $fields = $this->inputs->validateCreate($tenantId, $input);

        return DB::transaction(function () use ($tenantId, $fields): DataRequest {
            $row = $this->insertRequest($tenantId, $fields, ['actor_type' => 'system', 'actor_id' => null]);
            $this->logger->log(
                'data_request.create',
                'data_request',
                (string) $row->id,
                null,
                $this->auditSnapshot($row),
                overrides: ['tenant_id' => $tenantId, 'actor_type' => 'system', 'actor_id' => null],
            );

            return $row;
        });
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function process(SysUser $user, int $id, array $input): array
    {
        $tenantId = $this->tenantId($user);
        app(\App\Domain\Feature\FeatureFlagService::class)->assertEnabled('data_requests', $tenantId);
        $this->assertWritable($tenantId, $user);
        $validated = $this->inputs->validateProcess($input);
        $probe = $id > 0 ? DataRequest::query()->find($id) : null;

        if (! $probe instanceof DataRequest) {
            throw $this->notFound();
        }

        if ((int) $probe->tenant_id !== $tenantId) {
            $this->denyTenantMismatch('data_request.'.$validated['action'], $id, (int) $probe->tenant_id, $tenantId, (int) $user->id);

            throw $this->notFound();
        }

        $attachmentId = $validated['deletion_proof_attachment_id'] === null
            ? null
            : $this->assertProofAttachment($tenantId, $validated['deletion_proof_attachment_id'], $user);

        return DB::transaction(function () use ($id, $tenantId, $validated, $attachmentId, $user): array {
            $row = DataRequest::query()
                ->where('id', $id)
                ->where('tenant_id', $tenantId)
                ->lockForUpdate()
                ->first();

            if (! $row instanceof DataRequest) {
                throw $this->notFound();
            }

            $status = $row->status;

            if (in_array($status, self::TERMINAL, true)) {
                throw new DataRequestException('DATA_REQUEST_TERMINAL', 409, "Data request is already {$status} and cannot be changed.");
            }

            $newStatus = match ($validated['action']) {
                'start' => $status === self::STATUS_PENDING ? self::STATUS_PROCESSING : null,
                'complete' => $status === self::STATUS_PROCESSING ? self::STATUS_COMPLETED : null,
                'reject' => in_array($status, [self::STATUS_PENDING, self::STATUS_PROCESSING], true) ? self::STATUS_REJECTED : null,
                default => null,
            };

            if ($newStatus === null) {
                throw new DataRequestException(
                    'DATA_REQUEST_INVALID_TRANSITION',
                    409,
                    "Cannot {$validated['action']} a data request in status {$status}.",
                    ['status' => [$status]],
                );
            }

            if ($validated['action'] === 'start') {
                $this->assertApprovalEvidence($row);
            }

            $before = $this->auditSnapshot($row);
            $now = now();
            $steps = $row->steps;
            $steps[] = [
                'action' => $validated['action'],
                'actor_type' => 'human',
                'actor_id' => (int) $user->id,
                'at' => $now->toIso8601String(),
                'note' => $validated['note'],
                'result' => $validated['result'] ?? $newStatus,
                'status_from' => $status,
                'status_to' => $newStatus,
                'deletion_proof_attachment_id' => $attachmentId,
            ];

            $row->status = $newStatus;
            $row->steps = $steps;

            if ($validated['result'] !== null) {
                $row->result = $validated['result'];
            }

            if ($attachmentId !== null) {
                $row->deletion_proof_attachment_id = $attachmentId;
            }

            if (in_array($newStatus, self::TERMINAL, true)) {
                $row->completed_at = $now;
            }

            $row->save();

            $this->logger->log(
                'data_request.'.$validated['action'],
                'data_request',
                (string) $row->id,
                $before,
                $this->auditSnapshot($row),
                overrides: ['tenant_id' => $tenantId, 'actor_type' => 'human', 'actor_id' => (int) $user->id],
            );

            return $this->snapshot($row);
        });
    }

    /**
     * @param  array{request_type: string, subject_ref: string, applicant: string, note: string|null, approver_id: int|null}  $fields
     * @param  array{actor_type: string, actor_id: int|null}  $actor
     */
    private function insertRequest(int $tenantId, array $fields, array $actor): DataRequest
    {
        $step = [
            'action' => 'create',
            'actor_type' => $actor['actor_type'],
            'actor_id' => $actor['actor_id'],
            'at' => now()->toIso8601String(),
            'note' => $fields['note'],
            'result' => null,
            'status_from' => null,
            'status_to' => self::STATUS_PENDING,
        ];

        return DataRequest::create([
            'tenant_id' => $tenantId,
            'request_type' => $fields['request_type'],
            'subject_ref' => $fields['subject_ref'],
            'applicant' => $fields['applicant'],
            'steps' => [$step],
            'approver_id' => $fields['approver_id'],
            'status' => self::STATUS_PENDING,
            'completed_at' => null,
            'deletion_proof_attachment_id' => null,
            'result' => null,
        ]);
    }

    private function assertApprovalEvidence(DataRequest $row): void
    {
        if (! (bool) config('data_request.require_approval', false)) {
            return;
        }

        $query = ApprovalRecord::query()
            ->where('tenant_id', $row->tenant_id)
            ->where('business_type', 'data_request')
            ->where('business_id', $row->id)
            ->whereIn('action', ['approve', 'reject']);

        if ($row->approver_id !== null) {
            $query->where('approver_id', (int) $row->approver_id);
        }

        $latest = $query->orderByDesc('id')->first();

        if (! $latest instanceof ApprovalRecord || $latest->action !== 'approve') {
            throw new DataRequestException(
                'DATA_REQUEST_APPROVAL_REQUIRED',
                409,
                'Data request requires an approved approval record before processing.',
            );
        }
    }

    private function assertProofAttachment(int $tenantId, int $attachmentId, SysUser $user): int
    {
        $attachment = Attachment::query()->find($attachmentId);

        if (! $attachment instanceof Attachment) {
            throw new DataRequestException('ATTACHMENT_INVALID', 422, 'Deletion proof attachment was not found.', [
                'deletion_proof_attachment_id' => ['Deletion proof attachment was not found.'],
            ]);
        }

        if ((int) $attachment->tenant_id !== $tenantId) {
            $this->logger->denied(
                'data_request.process',
                'attachment',
                'tenant_mismatch',
                (string) $attachmentId,
                null,
                ['requested_tenant_id' => (int) $attachment->tenant_id],
                overrides: ['tenant_id' => $tenantId, 'actor_type' => 'human', 'actor_id' => (int) $user->id],
            );

            throw new DataRequestException('ATTACHMENT_INVALID', 422, 'Deletion proof attachment is not available in this tenant.', [
                'deletion_proof_attachment_id' => ['Deletion proof attachment is not available in this tenant.'],
            ]);
        }

        if ($attachment->status !== 'active') {
            throw new DataRequestException('ATTACHMENT_INVALID', 422, 'Deletion proof attachment is not active.', [
                'deletion_proof_attachment_id' => ['Deletion proof attachment is not active.'],
            ]);
        }

        return (int) $attachment->id;
    }

    private function assertWritable(int $tenantId, SysUser $user): void
    {
        if ($user->status !== 'active' || ($user->locked_until !== null && $user->locked_until->isFuture())) {
            throw new DataRequestException('FORBIDDEN', 403, 'User is not active.');
        }

        $tenant = SysTenant::query()->find($tenantId);

        if (! $tenant instanceof SysTenant) {
            throw new DataRequestException('TENANT_NOT_FOUND', 404, 'Tenant was not found.');
        }

        if ($tenant->status !== 'active') {
            throw new DataRequestException('TENANT_INACTIVE', 403, 'Tenant is not active.');
        }
    }

    private function denyTenantMismatch(string $action, int $id, int $targetTenantId, int $tenantId, int $userId): void
    {
        $this->logger->denied(
            $action,
            'data_request',
            'tenant_mismatch',
            (string) $id,
            null,
            ['requested_tenant_id' => $targetTenantId],
            overrides: ['tenant_id' => $tenantId, 'actor_type' => 'human', 'actor_id' => $userId],
        );
    }

    private function notFound(): DataRequestException
    {
        return new DataRequestException('DATA_REQUEST_NOT_FOUND', 404, 'Data request was not found.');
    }

    private function tenantId(SysUser $user): int
    {
        $tenantId = (int) $user->tenant_id;

        if ($tenantId <= 0) {
            throw new DataRequestException('TENANT_NOT_FOUND', 404, 'User is not bound to a tenant.');
        }

        return $tenantId;
    }

    private function positiveInt(mixed $value, int $default): int
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }

        if (is_string($value) && ctype_digit($value) && (int) $value > 0) {
            return (int) $value;
        }

        return $default;
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(DataRequest $row): array
    {
        return [
            'id' => (int) $row->id,
            'tenant_id' => (int) $row->tenant_id,
            'request_type' => $row->request_type,
            'subject_ref' => $row->subject_ref,
            'applicant' => $row->applicant,
            'steps' => $row->steps,
            'approver_id' => $row->approver_id === null ? null : (int) $row->approver_id,
            'status' => $row->status,
            'completed_at' => $row->completed_at?->toIso8601String(),
            'deletion_proof_attachment_id' => $row->deletion_proof_attachment_id === null ? null : (int) $row->deletion_proof_attachment_id,
            'result' => $row->result,
            'created_at' => $row->created_at->toIso8601String(),
            'updated_at' => $row->updated_at->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function auditSnapshot(DataRequest $row): array
    {
        return [
            'id' => (int) $row->id,
            'request_type' => $row->request_type,
            'subject_ref' => $row->subject_ref,
            'applicant' => $row->applicant,
            'approver_id' => $row->approver_id === null ? null : (int) $row->approver_id,
            'status' => $row->status,
            'completed_at' => $row->completed_at?->toIso8601String(),
            'deletion_proof_attachment_id' => $row->deletion_proof_attachment_id === null ? null : (int) $row->deletion_proof_attachment_id,
            'result' => $row->result,
            'steps_count' => count($row->steps),
        ];
    }
}
