<?php

namespace App\Filament\Support;

use App\Domain\Attachment\AttachmentException;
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
    public function storeStaged(SysUser $user, string $entity, int $recordId, array $schemaFields, array $uploads): array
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

            foreach ($files as $file) {
                if (! $file instanceof UploadedFile) {
                    continue;
                }

                try {
                    $this->attachments->store($user, $entity, $recordId, $fieldKey, $file);
                } catch (AttachmentValidationException $exception) {
                    $errors[$fieldKey][] = $this->flattenErrors($exception->errors);
                } catch (AttachmentException $exception) {
                    $errors[$fieldKey][] = $exception->getMessage();
                }
            }

            unset($remaining[$fieldKey]);
        }

        return ['errors' => $errors, 'remaining' => $remaining];
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    public function load(int $tenantId, string $entity, int $recordId): array
    {
        $attachments = [];

        $rows = Attachment::query()
            ->where('tenant_id', $tenantId)
            ->where('business_type', $entity)
            ->where('business_id', $recordId)
            ->where('status', 'active')
            ->orderByDesc('id')
            ->get();

        foreach ($rows as $row) {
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

        return '附件校验失败。';
    }
}
