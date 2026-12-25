<?php

namespace App\Domain\Pack;

/**
 * Safety checks for pack-relative file references.
 *
 * Entrypoint and migration paths are always relative to the pack directory;
 * absolute paths, traversal segments, backslashes, schemes and characters
 * outside a conservative ASCII allowlist are rejected before any file access.
 */
final class PackPath
{
    public const MAX_LENGTH = 255;

    public static function isSafeRelative(string $path): bool
    {
        if ($path === '' || strlen($path) > self::MAX_LENGTH || str_contains($path, "\0")) {
            return false;
        }

        if (str_starts_with($path, '/') || str_contains($path, '\\') || str_contains($path, ':')) {
            return false;
        }

        if (preg_match('/^[A-Za-z0-9._\/-]+$/', $path) !== 1) {
            return false;
        }

        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
        }

        return true;
    }
}
