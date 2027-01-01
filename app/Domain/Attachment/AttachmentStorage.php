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
            throw new AttachmentException('ATTACHMENT_TOKEN_INVALID', 422, __('Unsupported storage driver.'));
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
            throw new AttachmentException('STORAGE_FAILED', 500, __('Failed to write attachment to storage.'));
        }

        if ($ok !== true) {
            throw new AttachmentException('STORAGE_FAILED', 500, __('Failed to write attachment to storage.'));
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
                throw new AttachmentException('DOWNLOAD_URL_UNAVAILABLE', 500, __('Current storage driver does not support signed download URLs.'));
            }

            $url = $disk->temporaryUrl($path, $expiration);
        } catch (AttachmentException $error) {
            throw $error;
        } catch (Throwable) {
            throw new AttachmentException('DOWNLOAD_URL_UNAVAILABLE', 500, __('Failed to generate attachment download URL.'));
        }

        if ($url === '') {
            throw new AttachmentException('DOWNLOAD_URL_UNAVAILABLE', 500, __('Failed to generate attachment download URL.'));
        }

        return $url;
    }

    public function temporaryUploadUrl(string $driver, string $path, DateTimeInterface $expiration): string
    {
        $disk = $this->disk($driver);

        try {
            if (! $disk->providesTemporaryUploadUrls()) {
                throw new AttachmentException('PRESIGN_UNSUPPORTED', 422, __('Current storage driver does not support presigned upload; use the direct upload endpoint.'));
            }

            $result = $disk->temporaryUploadUrl($path, $expiration);
        } catch (AttachmentException $error) {
            throw $error;
        } catch (Throwable) {
            throw new AttachmentException('PRESIGN_UNSUPPORTED', 422, __('Current storage driver does not support presigned upload; use the direct upload endpoint.'));
        }

        $url = $result['url'] ?? null;

        if (! is_string($url) || $url === '') {
            throw new AttachmentException('PRESIGN_UNSUPPORTED', 422, __('Current storage driver does not support presigned upload; use the direct upload endpoint.'));
        }

        return $url;
    }
}
