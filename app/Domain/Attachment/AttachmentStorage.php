<?php

namespace App\Domain\Attachment;

use DateTimeInterface;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Filesystem disk adapter for B7 objects. Disk selection: filesystems.default
 * "local" keeps attachments on the local disk; otherwise the configured
 * object_storage_disk (oss/minio) is used. storage_driver stores the disk name.
 */
class AttachmentStorage
{
    public const DRIVERS = ['local', 'oss', 'minio'];

    public function resolveDriver(): string
    {
        $default = config('filesystems.default', 'local');
        $default = is_string($default) && $default !== '' ? $default : 'local';

        if ($default === 'local') {
            return 'local';
        }

        $configured = config('filesystems.object_storage_disk', 'oss');

        return is_string($configured) && in_array($configured, self::DRIVERS, true) ? $configured : 'oss';
    }

    public function disk(string $driver): FilesystemAdapter
    {
        if (! in_array($driver, self::DRIVERS, true)) {
            throw new AttachmentException('ATTACHMENT_TOKEN_INVALID', 422, '不支持的存储驱动。');
        }

        $disk = Storage::disk($driver);

        return $disk;
    }

    public function put(string $driver, string $path, string $contents): void
    {
        try {
            $ok = $this->disk($driver)->put($path, $contents);
        } catch (AttachmentException $error) {
            throw $error;
        } catch (Throwable) {
            throw new AttachmentException('STORAGE_FAILED', 500, '附件写入存储失败。');
        }

        if ($ok !== true) {
            throw new AttachmentException('STORAGE_FAILED', 500, '附件写入存储失败。');
        }
    }

    public function get(string $driver, string $path): ?string
    {
        try {
            $contents = $this->disk($driver)->get($path);
        } catch (Throwable) {
            return null;
        }

        return is_string($contents) ? $contents : null;
    }

    public function exists(string $driver, string $path): bool
    {
        try {
            return $this->disk($driver)->exists($path);
        } catch (Throwable) {
            return false;
        }
    }

    public function delete(string $driver, string $path): bool
    {
        try {
            return $this->disk($driver)->delete($path);
        } catch (Throwable) {
            return false;
        }
    }

    public function temporaryUrl(string $driver, string $path, DateTimeInterface $expiration): string
    {
        $disk = $this->disk($driver);

        try {
            if (! $disk->providesTemporaryUrls()) {
                throw new AttachmentException('DOWNLOAD_URL_UNAVAILABLE', 500, '当前存储驱动不支持签名下载链接。');
            }

            $url = $disk->temporaryUrl($path, $expiration);
        } catch (AttachmentException $error) {
            throw $error;
        } catch (Throwable) {
            throw new AttachmentException('DOWNLOAD_URL_UNAVAILABLE', 500, '生成附件下载链接失败。');
        }

        if ($url === '') {
            throw new AttachmentException('DOWNLOAD_URL_UNAVAILABLE', 500, '生成附件下载链接失败。');
        }

        return $url;
    }

    public function temporaryUploadUrl(string $driver, string $path, DateTimeInterface $expiration): string
    {
        $disk = $this->disk($driver);

        try {
            if (! $disk->providesTemporaryUploadUrls()) {
                throw new AttachmentException('PRESIGN_UNSUPPORTED', 422, '当前存储驱动不支持预签名上传，请使用直传接口。');
            }

            $result = $disk->temporaryUploadUrl($path, $expiration);
        } catch (AttachmentException $error) {
            throw $error;
        } catch (Throwable) {
            throw new AttachmentException('PRESIGN_UNSUPPORTED', 422, '当前存储驱动不支持预签名上传，请使用直传接口。');
        }

        $url = $result['url'] ?? null;

        if (! is_string($url) || $url === '') {
            throw new AttachmentException('PRESIGN_UNSUPPORTED', 422, '当前存储驱动不支持预签名上传，请使用直传接口。');
        }

        return $url;
    }
}
