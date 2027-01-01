<?php

namespace App\Domain\Attachment;

use App\Domain\Auth\Rbac\PermissionService;
use App\Domain\Tenancy\TenantAccess;
use App\Models\Attachment;
use App\Models\SysTenant;
use App\Models\SysUser;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * B7 attachment service: validated direct upload (store), presigned object
 * storage upload (presign/complete), authenticated short-lived download URLs
 * (<=5 min), logical delete and B12 audit. External storage writes happen
 * outside DB transactions and are compensated when the DB/audit write fails.
 *
 * Download sensitivity rules: public/internal need an active tenant user;
 * confidential requires permission attachment.download_sensitive; secret
 * requires attachment.download_secret. Deleting requires being the uploader or
 * holding permission attachment.delete.
 */
class AttachmentService
{
    public const AUDIT_UPLOAD = 'attachment.upload';

    public const AUDIT_DOWNLOAD = 'attachment.download';

    public const AUDIT_DELETE = 'attachment.delete';

    private const DOWNLOAD_URL_MINUTES = 5;

    public function __construct(
        private readonly PermissionService $permissions,
        private readonly AttachmentPolicy $policy,
        private readonly AttachmentStorage $storage,
        private readonly AttachmentToken $tokens,
        private readonly AttachmentScanner $scanner,
        private readonly AttachmentReferenceChecker $references,
        private readonly AttachmentRepository $repository,
        private readonly AttachmentAuditor $auditor,
    ) {}

    /**
     * Validate, scan, store and persist a direct multipart upload.
     */
    public function store(
        SysUser $user,
        string $businessType,
        int $businessId,
        ?string $fieldCode,
        UploadedFile $file,
        string $sensitivityLevel = 'internal',
        bool $watermarkFlag = false,
        ?int $tenantIdOverride = null,
    ): Attachment {
        $tenantId = $this->resolveTenantId($user, $tenantIdOverride);
        $this->assertWritable($user, $tenantId);
        $businessType = trim($businessType);
        $fieldCode = $fieldCode === null ? null : trim($fieldCode);
        $this->policy->validateTarget($tenantId, $businessType, $businessId, $fieldCode, $sensitivityLevel, $businessId === 0);

        $filename = $this->policy->normalizeFilename($file->getClientOriginalName());
        $extension = $this->policy->validateExtension($filename, $tenantId);

        if (! $file->isValid()) {
            throw new AttachmentValidationException(['file' => [__('Uploaded file is invalid or corrupted.')]]);
        }

        $source = $file->getRealPath();
        $contents = $source !== false && is_file($source) && is_readable($source) ? file_get_contents($source) : false;

        if (! is_string($contents)) {
            throw new AttachmentValidationException(['file' => [__('Unable to read uploaded file.')]]);
        }

        $sizeBytes = strlen($contents);
        $this->policy->validateSize($tenantId, $sizeBytes, 'file');
        $mime = $this->policy->validateContents($contents, $extension);
        $this->scanOrReject($user, $tenantId, $filename, $mime, $contents);

        $maxCount = $this->policy->maxCount($tenantId);
        $this->repository->assertCountWithinLimit($tenantId, $businessType, $businessId, $fieldCode, $maxCount);

        $driver = $this->storage->resolveDriver();
        $storagePath = $this->policy->storagePath($tenantId, $businessType, $extension);
        $sha256 = hash('sha256', $contents);

        $this->storage->put($driver, $storagePath, $contents);

        try {
            return DB::transaction(function () use (
                $user, $tenantId, $businessType, $businessId, $fieldCode, $filename, $mime,
                $sizeBytes, $driver, $storagePath, $sha256, $sensitivityLevel, $watermarkFlag, $maxCount
            ): Attachment {
                $state = $this->repository->tupleState($tenantId, $businessType, $businessId, $fieldCode, true);

                if ($state['active'] >= $maxCount) {
                    throw new AttachmentValidationException(['attachments' => [__('Attachment count limit reached.')]]);
                }

                $row = Attachment::create([
                    'tenant_id' => $tenantId,
                    'business_type' => $businessType,
                    'business_id' => $businessId,
                    'field_code' => $fieldCode,
                    'filename' => $filename,
                    'mime' => $mime,
                    'size_bytes' => $sizeBytes,
                    'storage_driver' => $driver,
                    'storage_path' => $storagePath,
                    'version' => $state['next_version'],
                    'sha256' => $sha256,
                    'sensitivity_level' => $sensitivityLevel,
                    'watermark_flag' => $watermarkFlag,
                    'uploaded_by' => (int) $user->id,
                    'status' => 'active',
                ]);

                $this->auditor->upload($user, $tenantId, $row);

                return $row;
            });
        } catch (Throwable $error) {
            $this->storage->delete($driver, $storagePath);
            throw $error;
        }
    }

    /**
     * Pre-validate a large upload and return a signed upload URL + token.
     * No B7 row is written until complete().
     *
     * @return array{upload_url: string, attachment_token: string, expires_at: string}
     */
    public function presign(
        SysUser $user,
        string $filename,
        string $mime,
        int $sizeBytes,
        string $businessType,
        ?string $fieldCode = null,
        string $sensitivityLevel = 'internal',
        int $businessId = 0,
    ): array {
        $tenantId = $this->resolveTenantId($user);
        $this->assertWritable($user, $tenantId);
        $businessType = trim($businessType);
        $fieldCode = $fieldCode === null ? null : trim($fieldCode);
        $this->policy->validateTarget($tenantId, $businessType, $businessId, $fieldCode, $sensitivityLevel, true);

        $filename = $this->policy->normalizeFilename($filename);
        $extension = $this->policy->validateExtension($filename, $tenantId);
        $declaredMime = $this->policy->validateDeclaredMime($extension, $mime);
        $this->policy->validateSize($tenantId, $sizeBytes, 'size');

        $maxCount = $this->policy->maxCount($tenantId);
        $this->repository->assertCountWithinLimit($tenantId, $businessType, $businessId, $fieldCode, $maxCount);

        $driver = $this->storage->resolveDriver();
        $storagePath = $this->policy->storagePath($tenantId, $businessType, $extension);
        $expiresAt = now()->addMinutes(AttachmentToken::TTL_MINUTES);
        $uploadUrl = $this->storage->temporaryUploadUrl($driver, $storagePath, $expiresAt);

        $token = $this->tokens->issue([
            'v' => 1,
            'tid' => $tenantId,
            'bid' => $businessId,
            'uid' => (int) $user->id,
            'biz' => $businessType,
            'fld' => $fieldCode,
            'fn' => $filename,
            'mime' => $declaredMime,
            'size' => $sizeBytes,
            'drv' => $driver,
            'path' => $storagePath,
            'sens' => $sensitivityLevel,
            'exp' => $expiresAt->getTimestamp(),
            'nonce' => Str::random(16),
        ]);

        return [
            'upload_url' => $uploadUrl,
            'attachment_token' => $token,
            'expires_at' => $expiresAt->toIso8601String(),
        ];
    }

    /**
     * Verify a presigned upload's token and object, then write B7 + audit.
     */
    public function complete(SysUser $user, string $token, string $sha256, ?int $sizeBytes = null): Attachment
    {
        $tenantId = $this->resolveTenantId($user);
        $this->assertWritable($user, $tenantId);
        $claims = $this->tokens->parse($token);

        if ($claims['exp'] <= now()->getTimestamp()) {
            throw new AttachmentException('ATTACHMENT_TOKEN_EXPIRED', 422, __('Attachment upload token has expired.'));
        }

        if ($claims['tid'] !== $tenantId || $claims['uid'] !== (int) $user->id) {
            $this->auditor->denied($user, $tenantId, self::AUDIT_UPLOAD, null, 'token_owner_mismatch');

            throw new AttachmentException('FORBIDDEN', 403, __('Not allowed to use this attachment upload token.'));
        }

        $this->policy->validateTarget($tenantId, $claims['biz'], $claims['bid'], $claims['fld'], $claims['sens'], true);
        $filename = $this->policy->normalizeFilename($claims['fn']);
        $extension = $this->policy->validateExtension($filename, $tenantId);
        $this->policy->validateDeclaredMime($extension, $claims['mime']);
        $storagePath = $claims['path'];
        $this->policy->assertValidStoragePath($storagePath, $tenantId, $extension);
        $driver = $claims['drv'];

        if (! in_array($driver, AttachmentStorage::DRIVERS, true)) {
            throw new AttachmentException('ATTACHMENT_TOKEN_INVALID', 422, __('Attachment upload token contains an invalid storage driver.'));
        }

        $expectedHash = strtolower(trim($sha256));

        if (preg_match('/^[0-9a-f]{64}$/', $expectedHash) !== 1) {
            throw new AttachmentValidationException(['sha256' => [__('sha256 must be a 64-character lowercase hex string.')]]);
        }

        if (! $this->storage->exists($driver, $storagePath)) {
            throw new AttachmentException('ATTACHMENT_OBJECT_MISSING', 422, __('Uploaded file was not found in object storage.'), ['file' => [__('Uploaded file was not found in object storage.')]]);
        }

        $contents = $this->storage->get($driver, $storagePath);

        if ($contents === null) {
            throw new AttachmentException('ATTACHMENT_OBJECT_MISSING', 422, __('Uploaded file was not found in object storage.'), ['file' => [__('Uploaded file was not found in object storage.')]]);
        }

        $actualSize = strlen($contents);

        if ($actualSize <= 0 || $actualSize > $this->policy->maxBytes($tenantId)) {
            $this->storage->delete($driver, $storagePath);
            $this->policy->validateSize($tenantId, $actualSize, 'file');
        }

        if ($sizeBytes !== null && $sizeBytes !== $actualSize) {
            throw new AttachmentValidationException(['size_bytes' => [__('File size does not match the upload.')]]);
        }

        if (! hash_equals($expectedHash, hash('sha256', $contents))) {
            throw new AttachmentValidationException(['sha256' => [__('File content hash does not match the upload.')]]);
        }

        $mime = $this->policy->validateContents($contents, $extension);
        $this->scanOrReject($user, $tenantId, $filename, $mime, $contents, $driver, $storagePath);
        $maxCount = $this->policy->maxCount($tenantId);

        try {
            return DB::transaction(function () use (
                $user, $tenantId, $filename, $mime, $actualSize, $driver, $storagePath,
                $expectedHash, $claims, $maxCount
            ): Attachment {
                $existing = Attachment::query()
                    ->where('tenant_id', $tenantId)
                    ->where('storage_path', $storagePath)
                    ->first();

                if ($existing instanceof Attachment) {
                    return $existing;
                }

                $state = $this->repository->tupleState($tenantId, $claims['biz'], $claims['bid'], $claims['fld'], true);

                if ($state['active'] >= $maxCount) {
                    throw new AttachmentValidationException(['attachments' => [__('Attachment count limit reached.')]]);
                }

                $row = Attachment::create([
                    'tenant_id' => $tenantId,
                    'business_type' => $claims['biz'],
                    'business_id' => $claims['bid'],
                    'field_code' => $claims['fld'],
                    'filename' => $filename,
                    'mime' => $mime,
                    'size_bytes' => $actualSize,
                    'storage_driver' => $driver,
                    'storage_path' => $storagePath,
                    'version' => $state['next_version'],
                    'sha256' => $expectedHash,
                    'sensitivity_level' => $claims['sens'],
                    'watermark_flag' => false,
                    'uploaded_by' => (int) $user->id,
                    'status' => 'active',
                ]);

                $this->auditor->upload($user, $tenantId, $row);

                return $row;
            });
        } catch (Throwable $error) {
            $this->storage->delete($driver, $storagePath);
            throw $error;
        }
    }

    /**
     * Authenticated download URL valid for at most 5 minutes; writes B12 audit.
     *
     * @return array{url: string, expires_at: string}
     */
    public function downloadUrl(SysUser $user, int $attachmentId): array
    {
        $tenantId = $this->resolveTenantId($user);
        $attachment = $this->repository->find($attachmentId);

        if (! $attachment instanceof Attachment) {
            throw new AttachmentException('ATTACHMENT_NOT_FOUND', 404, __('Attachment not found.'));
        }

        if ((int) $attachment->tenant_id !== $tenantId) {
            $this->auditor->denied($user, $tenantId, self::AUDIT_DOWNLOAD, (string) $attachmentId, 'tenant_mismatch');

            throw new AttachmentException('FORBIDDEN', 403, __('Not allowed to access this attachment.'));
        }

        if ($attachment->status !== 'active' || $attachment->deleted_at !== null) {
            throw new AttachmentException('ATTACHMENT_DELETED', 410, __('Attachment has been deleted.'));
        }

        $this->assertCanDownload($user, $tenantId, $attachment);

        $expiresAt = now()->addMinutes(self::DOWNLOAD_URL_MINUTES);
        $url = $this->storage->temporaryUrl($attachment->storage_driver, $attachment->storage_path, $expiresAt);
        $this->auditor->download($user, $tenantId, $attachment, $expiresAt->toIso8601String());

        return ['url' => $url, 'expires_at' => $expiresAt->toIso8601String()];
    }

    /**
     * Preview reuses the authenticated, audited <=5 minute download URL flow.
     *
     * @return array{url: string, expires_at: string}
     */
    public function previewUrl(SysUser $user, int $attachmentId): array
    {
        return $this->downloadUrl($user, $attachmentId);
    }

    /**
     * Logical delete (status=deleted, deleted_at=now); the stored object is
     * kept. Uploader or attachment.delete permission required.
     */
    public function delete(SysUser $user, int $attachmentId): void
    {
        $tenantId = $this->resolveTenantId($user);
        $attachment = $this->repository->find($attachmentId);

        if (! $attachment instanceof Attachment) {
            throw new AttachmentException('ATTACHMENT_NOT_FOUND', 404, __('Attachment not found.'));
        }

        if ((int) $attachment->tenant_id !== $tenantId) {
            $this->auditor->denied($user, $tenantId, self::AUDIT_DELETE, (string) $attachmentId, 'tenant_mismatch');

            throw new AttachmentException('FORBIDDEN', 403, __('Not allowed to operate this attachment.'));
        }

        if ($attachment->status !== 'active' || $attachment->deleted_at !== null) {
            throw new AttachmentException('ATTACHMENT_DELETED', 410, __('Attachment has been deleted.'));
        }

        // Frozen tenants and locked users are read-only for every delete path,
        // regardless of whether the caller is the uploader.
        $this->assertWritable($user, $tenantId);

        $isUploader = (int) $attachment->uploaded_by === (int) $user->id;

        if (! $isUploader && ! $this->permissions->can($user, 'attachment.delete', 'attachment')) {
            $this->auditor->denied($user, $tenantId, self::AUDIT_DELETE, (string) $attachment->id, 'permission_denied', [
                'attachment_id' => $attachment->id,
            ]);

            throw new AttachmentException('FORBIDDEN', 403, __('Not allowed to delete this attachment.'));
        }

        if ($this->references->isReferenced($attachment)) {
            throw new AttachmentException('ATTACHMENT_IN_USE', 409, __('Attachment is referenced by business data and cannot be deleted.'));
        }

        DB::transaction(function () use ($user, $tenantId, $attachment): void {
            $locked = Attachment::query()
                ->whereKey($attachment->id)
                ->where('tenant_id', $tenantId)
                ->lockForUpdate()
                ->first();

            if (! $locked instanceof Attachment || $locked->status !== 'active') {
                throw new AttachmentException('ATTACHMENT_DELETED', 410, __('Attachment has been deleted.'));
            }

            $before = $this->repository->snapshot($locked);
            $locked->status = 'deleted';
            $locked->deleted_at = now();
            $locked->save();
            $this->auditor->delete($user, $tenantId, $locked, $before, $this->repository->snapshot($locked));
        });
    }

    private function assertCanDownload(SysUser $user, int $tenantId, Attachment $attachment): void
    {
        $required = $this->policy->downloadPermissionFor((string) $attachment->sensitivity_level);

        if ($required !== null) {
            $decision = $this->permissions->explain($user, $required, 'attachment');

            if (! $decision['allowed']) {
                $this->auditor->denied($user, $tenantId, self::AUDIT_DOWNLOAD, (string) $attachment->id, 'permission_denied:'.$decision['reason'], [
                    'attachment_id' => $attachment->id,
                    'sensitivity_level' => $attachment->sensitivity_level,
                    'required_permission' => $required,
                ]);

                throw new AttachmentException('FORBIDDEN', 403, __('Not allowed to download this sensitive attachment.'));
            }
        }

        $reason = $this->policy->readDeniedReason($user, $tenantId);

        if ($reason !== null) {
            $this->auditor->denied($user, $tenantId, self::AUDIT_DOWNLOAD, (string) $attachment->id, $reason, [
                'attachment_id' => $attachment->id,
                'sensitivity_level' => $attachment->sensitivity_level,
            ]);

            throw new AttachmentException('FORBIDDEN', 403, __('Not allowed to access this attachment.'));
        }

        if (! $this->policy->businessRecordReadable($user, $tenantId, (string) $attachment->business_type, (int) $attachment->business_id)) {
            $this->auditor->denied($user, $tenantId, self::AUDIT_DOWNLOAD, (string) $attachment->id, 'record_scope_denied', [
                'attachment_id' => $attachment->id,
                'business_type' => $attachment->business_type,
                'business_id' => $attachment->business_id,
            ]);

            throw new AttachmentException('FORBIDDEN', 403, __('Not allowed to access this attachment.'));
        }
    }

    private function resolveTenantId(SysUser $user, ?int $tenantIdOverride = null): int
    {
        $tenantId = (int) $user->tenant_id;

        if ($tenantIdOverride !== null && $tenantIdOverride > 0 && $tenantIdOverride !== $tenantId) {
            if (! TenantAccess::isPlatformAdmin($user)) {
                throw new AttachmentException('FORBIDDEN', 403, __('Not allowed to access attachments of this tenant.'));
            }
            $tenantId = $tenantIdOverride;
        }

        if ($tenantId <= 0) {
            throw new AttachmentException('TENANT_NOT_FOUND', 404, __('User is not associated with a tenant.'));
        }

        return $tenantId;
    }

    private function assertWritable(SysUser $user, int $tenantId): void
    {
        if ($user->status !== 'active' || ($user->locked_until !== null && $user->locked_until->isFuture())) {
            throw new AttachmentException('FORBIDDEN', 403, __('User is unavailable.'));
        }

        $tenant = SysTenant::query()->find($tenantId);

        if (! $tenant instanceof SysTenant) {
            throw new AttachmentException('TENANT_NOT_FOUND', 404, __('Tenant not found.'));
        }

        if ($tenant->status !== 'active') {
            throw new AttachmentException('TENANT_INACTIVE', 403, __('Tenant is currently not writable.'));
        }
    }

    private function scanOrReject(
        SysUser $user,
        int $tenantId,
        string $filename,
        string $mime,
        string $contents,
        ?string $driver = null,
        ?string $storagePath = null,
    ): void {
        try {
            $this->scanner->scan($contents, $filename, $mime);
        } catch (Throwable $error) {
            $reason = $error instanceof AttachmentScanException ? $error->scanReason : 'scanner_error';

            if ($driver !== null && $storagePath !== null) {
                $this->storage->delete($driver, $storagePath);
            }

            $this->auditor->denied($user, $tenantId, self::AUDIT_UPLOAD, null, 'scan_rejected', [
                'filename' => $filename,
                'mime' => $mime,
                'scan_reason' => $reason,
            ]);

            throw new AttachmentException('ATTACHMENT_SCAN_REJECTED', 422, __('Attachment failed virus scanning.'), ['file' => [__('Attachment failed security scanning.')]]);
        }
    }
}
