<?php

namespace App\Domain\Attachment;

use App\Domain\Audit\OperationLogger;
use App\Models\Attachment;
use App\Models\SysUser;

/**
 * B12 audit writes for attachment lifecycle actions, always bound to the
 * acting user and tenant regardless of request middleware state.
 */
class AttachmentAuditor
{
    public function __construct(
        private readonly OperationLogger $logger,
        private readonly AttachmentRepository $repository,
    ) {}

    public function upload(SysUser $user, int $tenantId, Attachment $attachment): void
    {
        $this->logger->log(
            action: AttachmentService::AUDIT_UPLOAD,
            objectType: 'attachment',
            objectId: (string) $attachment->id,
            after: $this->repository->snapshot($attachment),
            overrides: $this->overrides($user, $tenantId),
        );
    }

    public function download(SysUser $user, int $tenantId, Attachment $attachment, string $expiresAt): void
    {
        $this->logger->log(
            action: AttachmentService::AUDIT_DOWNLOAD,
            objectType: 'attachment',
            objectId: (string) $attachment->id,
            after: [
                'attachment_id' => $attachment->id,
                'tenant_id' => $attachment->tenant_id,
                'downloaded_by' => (int) $user->id,
                'filename' => $attachment->filename,
                'sensitivity_level' => $attachment->sensitivity_level,
                'expires_at' => $expiresAt,
            ],
            overrides: $this->overrides($user, $tenantId),
        );
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    public function delete(SysUser $user, int $tenantId, Attachment $attachment, array $before, array $after): void
    {
        $this->logger->log(
            action: AttachmentService::AUDIT_DELETE,
            objectType: 'attachment',
            objectId: (string) $attachment->id,
            before: $before,
            after: $after,
            overrides: $this->overrides($user, $tenantId),
        );
    }

    /**
     * @param  array<string, mixed>|null  $after
     */
    public function denied(SysUser $user, int $tenantId, string $action, ?string $objectId, string $reason, ?array $after = null): void
    {
        $this->logger->denied(
            action: $action,
            objectType: 'attachment',
            reason: $reason,
            objectId: $objectId,
            after: $after,
            overrides: $this->overrides($user, $tenantId),
        );
    }

    /**
     * @return array{tenant_id: int, actor_type: string, actor_id: int}
     */
    private function overrides(SysUser $user, int $tenantId): array
    {
        return [
            'tenant_id' => $tenantId,
            'actor_type' => 'human',
            'actor_id' => (int) $user->id,
        ];
    }
}
