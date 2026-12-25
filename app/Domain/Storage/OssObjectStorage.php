<?php

namespace App\Domain\Storage;

use DateTimeInterface;
use Illuminate\Filesystem\FilesystemAdapter;

final class OssObjectStorage implements ObjectStorage
{
    public function __construct(private readonly FilesystemAdapter $disk) {}

    public function put(string $path, string $contents): bool
    {
        return (bool) $this->disk->put($path, $contents);
    }

    public function get(string $path): ?string
    {
        return $this->disk->get($path);
    }

    public function delete(string $path): bool
    {
        return $this->disk->delete($path);
    }

    public function exists(string $path): bool
    {
        return $this->disk->exists($path);
    }

    public function temporaryUrl(string $path, DateTimeInterface $expiration): string
    {
        return $this->disk->temporaryUrl($path, $expiration);
    }
}
