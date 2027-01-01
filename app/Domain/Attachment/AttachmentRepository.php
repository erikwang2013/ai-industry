<?php

namespace App\Domain\Attachment;

use App\Models\Attachment;

/**
 * B7 attachment reads: lookup (including soft-deleted rows), per-tuple active
 * count and next version, and audit snapshots.
 */
class AttachmentRepository
{
    public function find(int $attachmentId): ?Attachment
    {
        if ($attachmentId <= 0) {
            return null;
        }

        $attachment = Attachment::withTrashed()->find($attachmentId);

        return $attachment instanceof Attachment ? $attachment : null;
    }

    public function assertCountWithinLimit(int $tenantId, string $businessType, int $businessId, ?string $fieldCode, int $maxCount): void
    {
        $state = $this->tupleState($tenantId, $businessType, $businessId, $fieldCode, false);

        if ($state['active'] >= $maxCount) {
            throw new AttachmentValidationException(['attachments' => [__('Attachment count limit reached.')]]);
        }
    }

    /**
     * Active count and next version for the (tenant, business, field) tuple.
     * Version increments over all rows including logically deleted ones;
     * field_code NULL is its own tuple.
     *
     * @return array{active: int, next_version: int}
     */
    public function tupleState(int $tenantId, string $businessType, int $businessId, ?string $fieldCode, bool $lock): array
    {
        $query = Attachment::withTrashed()
            ->where('tenant_id', $tenantId)
            ->where('business_type', $businessType)
            ->where('business_id', $businessId);

        if ($fieldCode === null) {
            $query->whereNull('field_code');
        } else {
            $query->where('field_code', $fieldCode);
        }

        if ($lock) {
            $query->lockForUpdate();
        }

        $active = 0;
        $maxVersion = 0;

        foreach ($query->get() as $row) {
            if ($row->status === 'active' && $row->deleted_at === null) {
                $active++;
            }

            if ($row->version > $maxVersion) {
                $maxVersion = $row->version;
            }
        }

        return ['active' => $active, 'next_version' => $maxVersion + 1];
    }

    /**
     * @return array<string, mixed>
     */
    public function snapshot(Attachment $attachment): array
    {
        return [
            'id' => $attachment->id,
            'tenant_id' => $attachment->tenant_id,
            'business_type' => $attachment->business_type,
            'business_id' => $attachment->business_id,
            'field_code' => $attachment->field_code,
            'filename' => $attachment->filename,
            'mime' => $attachment->mime,
            'size_bytes' => $attachment->size_bytes,
            'storage_driver' => $attachment->storage_driver,
            'storage_path' => $attachment->storage_path,
            'version' => $attachment->version,
            'sha256' => $attachment->sha256,
            'sensitivity_level' => $attachment->sensitivity_level,
            'watermark_flag' => $attachment->watermark_flag,
            'uploaded_by' => $attachment->uploaded_by,
            'status' => $attachment->status,
        ];
    }
}
