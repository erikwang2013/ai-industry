<?php

namespace App\Filament\Support;

use App\Domain\Attachment\AttachmentException;
use App\Domain\Attachment\AttachmentPolicy;
use App\Domain\Attachment\AttachmentService;
use App\Domain\Attachment\AttachmentValidationException;
use App\Models\Attachment;
use App\Models\SysUser;
use Illuminate\Http\UploadedFile;

/**
 * Stages uploads and stores them through AttachmentService once the business
 * record exists, and loads active attachments grouped by form field code.
 */
final class EntityFormAttachments
{
    public function __construct(private readonly AttachmentService $attachments) {}

    /**
     * @param  array<string, array<string, mixed>>  $schemaFields
     * @param  array<string, mixed>  $uploads
     * @return array{errors: array<string, list<string>>, remaining: array<string, mixed>}
     */
    public function storeStaged(SysUser $user, string $entity, int $recordId, array $schemaFields, array $uploads, ?int $tenantId = null): array
    {
        $errors = [];
        $remaining = $uploads;

        foreach (array_keys($uploads) as $fieldKey) {
            $fieldKey = (string) $fieldKey;

            if (! isset($schemaFields[$fieldKey]) || $schemaFields[$fieldKey]['type'] !== 'attachment') {
                continue;
            }

            $value = $uploads[$fieldKey];
            $files = is_array($value) ? $value : [$value];
            $failed = [];

            foreach ($files as $file) {
                if (! $file instanceof UploadedFile) {
                    continue;
                }

                try {
                    $this->attachments->store($user, $entity, $recordId, $fieldKey, $file, 'internal', false, $tenantId);
                } catch (AttachmentValidationException $exception) {
                    $errors[$fieldKey][] = $this->flattenErrors($exception->errors);
                    $failed[] = $file;
                } catch (AttachmentException $exception) {
                    $errors[$fieldKey][] = $exception->getMessage();
                    $failed[] = $file;
                }
            }

            if ($failed === []) {
                unset($remaining[$fieldKey]);
            } else {
                $remaining[$fieldKey] = is_array($value) ? $failed : $failed[0];
            }
        }

        return ['errors' => $errors, 'remaining' => $remaining];
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    public function load(int $tenantId, string $entity, int $recordId, ?SysUser $user = null): array
    {
        $attachments = [];
        $policy = app(AttachmentPolicy::class);

        $rows = Attachment::query()
            ->where('tenant_id', $tenantId)
            ->where('business_type', $entity)
            ->where('business_id', $recordId)
            ->where('status', 'active')
            ->orderByDesc('id')
            ->get();

        foreach ($rows as $row) {
            if ($user !== null && ! $policy->canReadAttachment($user, $tenantId, $row)) {
                continue;
            }

            $fieldKey = (string) ($row->field_code ?? '');
            $attachments[$fieldKey][] = [
                'id' => (int) $row->id,
                'filename' => (string) $row->filename,
                'size_bytes' => (int) $row->size_bytes,
                'created_at' => $row->created_at->format('Y-m-d H:i:s'),
            ];
        }

        return $attachments;
    }

    /**
     * @param  array<string, list<string>>  $errors
     */
    private function flattenErrors(array $errors): string
    {
        foreach ($errors as $messages) {
            if (isset($messages[0])) {
                return $messages[0];
            }
        }

        return __('Attachment validation failed.');
    }
}
