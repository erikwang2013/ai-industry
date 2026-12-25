<?php

namespace App\Domain\Storage;

use DateTimeInterface;

interface ObjectStorage
{
    public function put(string $path, string $contents): bool;

    public function get(string $path): ?string;

    public function delete(string $path): bool;

    public function exists(string $path): bool;

    public function temporaryUrl(string $path, DateTimeInterface $expiration): string;
}
