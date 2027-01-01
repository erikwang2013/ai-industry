<?php

namespace App\Domain\Attachment;

use App\Domain\Auth\Rbac\PermissionService;
use App\Domain\Config\ConfigService;
use App\Domain\Query\QueryService;
use App\Domain\Record\EntitySchemaLoader;
use App\Models\Attachment;
use App\Models\SysTenant;
use App\Models\SysUser;
use App\Models\TenantPackBinding;
use Illuminate\Support\Str;
use Throwable;

/**
 * Attachment configuration (B14 attachment.*, tenant > active pack > defaults)
 * plus filename/extension/MIME/size/path validation. Real MIME is always
 * detected server-side; client-declared MIME is only accepted on presign when
 * it matches the extension's whitelist.
 */
class AttachmentPolicy
{
    public const DEFAULT_MAX_MB = 20;

    public const DEFAULT_MAX_COUNT = 10;

    public const DEFAULT_ALLOWED_EXTENSIONS = ['pdf', 'jpg', 'jpeg', 'png', 'xlsx', 'docx'];

    public const SENSITIVITY_LEVELS = ['public', 'internal', 'confidential', 'secret'];

    private const BUSINESS_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_.-]{0,63}$/';

    private const EXTENSION_PATTERN = '/^[a-z0-9]{1,10}$/';

    private const DANGEROUS_EXTENSIONS = [
        'php', 'phtml', 'phar', 'php3', 'php4', 'php5', 'php7', 'php8', 'pht',
        'exe', 'dll', 'bat', 'cmd', 'com', 'scr', 'msi', 'vbs', 'vbe', 'wsf', 'wsh',
        'sh', 'bash', 'zsh', 'csh', 'ps1', 'psm1', 'pl', 'py', 'rb',
        'js', 'mjs', 'cjs', 'jsp', 'jspx', 'asp', 'aspx', 'cgi',
        'html', 'htm', 'xhtml', 'svg', 'svgz', 'xml', 'htaccess', 'htpasswd', 'jar', 'wasm',
    ];

    private const DANGEROUS_MIMES = [
        'text/x-php', 'application/x-php', 'application/x-httpd-php', 'application/x-httpd-php-source',
        'text/x-shellscript', 'application/x-sh', 'application/x-executable',
        'application/x-dosexec', 'application/x-msdownload', 'application/x-elf',
    ];

    /**
     * @var array<string, string> extension => canonical MIME
     */
    private const EXTENSION_MIMES = [
        'pdf' => 'application/pdf',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'bmp' => 'image/bmp',
        'tif' => 'image/tiff',
        'tiff' => 'image/tiff',
        'txt' => 'text/plain',
        'csv' => 'text/csv',
        'xls' => 'application/vnd.ms-excel',
        'doc' => 'application/msword',
        'ppt' => 'application/vnd.ms-powerpoint',
        'zip' => 'application/zip',
    ];

    private const OOXML_MARKERS = [
        'xlsx' => 'xl/',
        'docx' => 'word/',
        'pptx' => 'ppt/',
    ];

    public function __construct(
        private readonly ConfigService $configs,
        private readonly EntitySchemaLoader $schemas,
        private readonly QueryService $queries,
        private readonly PermissionService $permissions,
    ) {}

    public function maxMb(int $tenantId): float
    {
        $value = $this->configs->get($tenantId, 'attachment.max_mb', $this->activePackId($tenantId), self::DEFAULT_MAX_MB);

        if ((! is_int($value) && ! is_float($value)) || ! is_finite((float) $value) || $value < 1 || $value > 100) {
            return (float) self::DEFAULT_MAX_MB;
        }

        return (float) $value;
    }

    public function maxBytes(int $tenantId): int
    {
        return (int) floor($this->maxMb($tenantId) * 1024 * 1024);
    }

    public function maxCount(int $tenantId): int
    {
        $value = $this->configs->get($tenantId, 'attachment.max_count', $this->activePackId($tenantId), self::DEFAULT_MAX_COUNT);

        return is_int($value) && $value >= 1 ? $value : self::DEFAULT_MAX_COUNT;
    }

    /**
     * @return list<string>
     */
    public function allowedExtensions(int $tenantId): array
    {
        $value = $this->configs->get($tenantId, 'attachment.allowed_extensions', $this->activePackId($tenantId), self::DEFAULT_ALLOWED_EXTENSIONS);

        if (! is_array($value)) {
            return self::DEFAULT_ALLOWED_EXTENSIONS;
        }

        $extensions = [];

        foreach ($value as $extension) {
            if (! is_string($extension)) {
                continue;
            }

            $normalized = strtolower(ltrim(trim($extension), '.'));

            if (preg_match(self::EXTENSION_PATTERN, $normalized) !== 1
                || in_array($normalized, self::DANGEROUS_EXTENSIONS, true)) {
                continue;
            }

            $extensions[] = $normalized;
        }

        $extensions = array_values(array_unique($extensions));

        return $extensions === [] ? self::DEFAULT_ALLOWED_EXTENSIONS : $extensions;
    }

    public function validateTarget(
        int $tenantId,
        string $businessType,
        int $businessId,
        ?string $fieldCode,
        string $sensitivityLevel,
        bool $allowZeroBusinessId = false,
    ): void {
        $errors = [];

        if (preg_match(self::BUSINESS_PATTERN, $businessType) !== 1) {
            $errors['business_type'] = [__('Invalid business type (max 64 letters/digits/._-).')];
        }

        if ($allowZeroBusinessId ? $businessId < 0 : $businessId < 1) {
            $errors['business_id'] = [__('Invalid business ID.')];
        }

        if ($fieldCode !== null && preg_match(self::BUSINESS_PATTERN, $fieldCode) !== 1) {
            $errors['field_code'] = [__('Invalid field code (max 64 letters/digits/._-).')];
        }

        if (! in_array($sensitivityLevel, self::SENSITIVITY_LEVELS, true)) {
            $errors['sensitivity_level'] = [__('Sensitivity level must be public, internal, confidential or secret.')];
        }

        if ($errors !== []) {
            throw new AttachmentValidationException($errors);
        }
    }

    /**
     * Validate and normalize the client filename: single extension only (no
     * double extensions), no path separators or control/null bytes, <=255.
     */
    public function normalizeFilename(string $filename): string
    {
        if ($filename === '' || mb_strlen($filename) > 255) {
            throw new AttachmentValidationException(['filename' => [__('Filename must be 1..255 characters.')]]);
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $filename) === 1) {
            throw new AttachmentValidationException(['filename' => [__('Filename contains illegal control characters.')]]);
        }

        if (str_contains($filename, '/') || str_contains($filename, '\\')) {
            throw new AttachmentValidationException(['filename' => [__('Filename must not contain path separators.')]]);
        }

        $normalized = trim($filename);

        if ($normalized === '' || str_starts_with($normalized, '.') || str_ends_with($normalized, '.')) {
            throw new AttachmentValidationException(['filename' => [__('Invalid filename.')]]);
        }

        $parts = explode('.', $normalized);

        if (count($parts) !== 2 || trim($parts[0]) === '') {
            throw new AttachmentValidationException(['filename' => [__('Filename must not contain multiple extensions.')]]);
        }

        return $normalized;
    }

    public function validateExtension(string $filename, int $tenantId): string
    {
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        if ($extension === '' || preg_match(self::EXTENSION_PATTERN, $extension) !== 1) {
            throw new AttachmentValidationException(['filename' => [__('Invalid file extension.')]]);
        }

        if (in_array($extension, self::DANGEROUS_EXTENSIONS, true)) {
            throw new AttachmentValidationException(['filename' => [__('This file type is not allowed for upload.')]]);
        }

        if (! in_array($extension, $this->allowedExtensions($tenantId), true)) {
            throw new AttachmentValidationException(['filename' => [__('File extension is not in the allowlist.')]]);
        }

        if (! isset(self::EXTENSION_MIMES[$extension])) {
            throw new AttachmentValidationException(['filename' => [__('Unsupported file extension.')]]);
        }

        return $extension;
    }

    public function validateDeclaredMime(string $extension, string $declaredMime): string
    {
        $normalized = strtolower(trim(explode(';', $declaredMime)[0]));

        if ($normalized === '' || ! in_array($normalized, $this->declaredMimes($extension), true)) {
            throw new AttachmentValidationException(['mime' => [__('File type does not match the extension or is not allowlisted.')]]);
        }

        return $normalized;
    }

    /**
     * Detect the real MIME type from bytes and verify it matches the extension.
     *
     * @return string MIME persisted on B7
     */
    public function validateContents(string $contents, string $extension): string
    {
        if (! isset(self::EXTENSION_MIMES[$extension])) {
            throw new AttachmentValidationException(['filename' => [__('Unsupported file extension.')]]);
        }

        $detected = $this->detectMime($contents);

        if (in_array($detected, self::DANGEROUS_MIMES, true)) {
            throw new AttachmentValidationException(['file' => [__('The detected file type is not allowed for upload.')]]);
        }

        if (! in_array($detected, $this->detectedMimes($extension), true)) {
            throw new AttachmentValidationException(['file' => [__('The detected file type does not match the extension or is not allowlisted.')]]);
        }

        if (isset(self::OOXML_MARKERS[$extension])
            && in_array($detected, ['application/zip', 'application/octet-stream'], true)
            && ! $this->looksLikeOoxml($contents, $extension)) {
            throw new AttachmentValidationException(['file' => [__('File content does not match the OOXML extension.')]]);
        }

        return isset(self::OOXML_MARKERS[$extension]) ? self::EXTENSION_MIMES[$extension] : $detected;
    }

    public function validateSize(int $tenantId, int $sizeBytes, string $field = 'file'): void
    {
        if ($sizeBytes <= 0) {
            throw new AttachmentValidationException([$field => [__('File size must be greater than 0 bytes.')]]);
        }

        $maxMb = $this->maxMb($tenantId);
        $maxBytes = (int) floor($maxMb * 1024 * 1024);

        if ($sizeBytes > $maxBytes) {
            $label = $maxMb === floor($maxMb) ? (string) (int) $maxMb : (string) $maxMb;

            throw new AttachmentValidationException([$field => [__('File size exceeds the limit of :sizeMB.', ['size' => $label])]], __('Attachment size exceeds limit'));
        }
    }

    /**
     * Random object key: attachments/{tenant}/{businessType}/{yyyy}/{mm}/{uuid}.{ext}.
     */
    public function storagePath(int $tenantId, string $businessType, string $extension): string
    {
        $now = now();
        $path = sprintf(
            'attachments/%d/%s/%s/%s/%s.%s',
            $tenantId,
            $businessType,
            $now->format('Y'),
            $now->format('m'),
            Str::uuid()->toString(),
            $extension,
        );

        if (strlen($path) > 512) {
            throw new AttachmentValidationException(['business_type' => [__('Generated storage path is too long.')]]);
        }

        return $path;
    }

    /**
     * Re-validate a storage path from a signed presign token (defense in depth
     * against traversal and cross-tenant key reuse).
     */
    public function assertValidStoragePath(string $path, int $tenantId, string $extension): void
    {
        $pattern = '/^attachments\/'.$tenantId.'\/[A-Za-z0-9][A-Za-z0-9_.-]{0,63}\/\d{4}\/\d{2}\/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\.([a-z0-9]{1,10})$/';

        if (strlen($path) > 512 || preg_match($pattern, $path, $matches) !== 1 || ($matches[1] ?? null) !== $extension) {
            throw new AttachmentException('ATTACHMENT_TOKEN_INVALID', 422, __('Attachment upload token contains an invalid storage path.'));
        }
    }

    private function activePackId(int $tenantId): ?string
    {
        $packId = TenantPackBinding::query()
            ->where('tenant_id', $tenantId)
            ->where('binding_status', 'active')
            ->value('pack_id');

        return is_string($packId) && $packId !== '' ? $packId : null;
    }

    private function detectMime(string $contents): string
    {
        $detected = (new \finfo(FILEINFO_MIME_TYPE))->buffer($contents);

        if (! is_string($detected) || $detected === '') {
            return 'application/octet-stream';
        }

        return strtolower(trim(explode(';', $detected)[0]));
    }

    /**
     * @return list<string>
     */
    private function detectedMimes(string $extension): array
    {
        $primary = self::EXTENSION_MIMES[$extension] ?? null;

        if ($primary === null) {
            return [];
        }

        return match ($extension) {
            'jpg', 'jpeg' => ['image/jpeg'],
            'xlsx', 'docx', 'pptx' => [$primary, 'application/zip'],
            'bmp' => ['image/bmp', 'image/x-ms-bmp'],
            'csv' => ['text/csv', 'text/plain'],
            default => [$primary],
        };
    }

    /**
     * @return list<string>
     */
    private function declaredMimes(string $extension): array
    {
        $primary = self::EXTENSION_MIMES[$extension] ?? null;

        if ($primary === null) {
            return [];
        }

        return match ($extension) {
            'jpg', 'jpeg' => ['image/jpeg', 'image/jpg'],
            'xlsx', 'docx', 'pptx' => [$primary, 'application/zip'],
            'bmp' => ['image/bmp', 'image/x-ms-bmp'],
            'csv' => ['text/csv', 'text/plain', 'application/csv'],
            default => [$primary],
        };
    }

    /**
     * Reason a user may not read public/internal attachments, or null if allowed.
     */
    public function readDeniedReason(SysUser $user, int $tenantId): ?string
    {
        if ($user->status !== 'active') {
            return 'user_disabled';
        }

        if ($user->locked_until !== null && $user->locked_until->isFuture()) {
            return 'account_locked';
        }

        $tenant = SysTenant::query()->find($tenantId);

        if (! $tenant instanceof SysTenant) {
            return 'tenant_missing';
        }

        if ($tenant->status === 'terminated') {
            return 'tenant_terminated';
        }

        if (! in_array($tenant->status, ['active', 'frozen'], true)) {
            return 'tenant_inactive';
        }

        return null;
    }

    public function downloadPermissionFor(string $sensitivity): ?string
    {
        return match ($sensitivity) {
            'confidential' => 'attachment.download_sensitive',
            'secret' => 'attachment.download_secret',
            default => null,
        };
    }

    /**
     * When the attachment is linked to a manifest-backed business entity,
     * require record read permission + DataScope for that record. Business
     * types that are not entity keys keep the tenant-level attachment policy.
     */
    public function businessRecordReadable(SysUser $user, int $tenantId, string $businessType, int $businessId): bool
    {
        if ($businessId <= 0 || preg_match('/^[a-z][a-z0-9_]{0,63}$/', $businessType) !== 1) {
            return true;
        }

        try {
            $this->schemas->load($tenantId, $businessType);
        } catch (Throwable) {
            return true;
        }

        try {
            $this->queries->findOne($tenantId, $businessType, $businessId, [
                'user' => $user,
                'authorize' => true,
            ]);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Whether the user may see/download this attachment (used by admin lists).
     */
    public function canReadAttachment(SysUser $user, int $tenantId, Attachment $attachment): bool
    {
        if ($this->readDeniedReason($user, $tenantId) !== null) {
            return false;
        }

        $required = $this->downloadPermissionFor((string) $attachment->sensitivity_level);

        if ($required !== null && ! $this->permissions->can($user, $required, 'attachment')) {
            return false;
        }

        return $this->businessRecordReadable($user, $tenantId, (string) $attachment->business_type, (int) $attachment->business_id);
    }

    private function looksLikeOoxml(string $contents, string $extension): bool
    {
        $marker = self::OOXML_MARKERS[$extension] ?? null;

        return $marker !== null
            && (str_starts_with($contents, "PK\x03\x04") || str_starts_with($contents, "PK\x05\x06"))
            && str_contains($contents, '[Content_Types].xml')
            && str_contains($contents, $marker);
    }
}
