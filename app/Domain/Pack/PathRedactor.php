<?php

namespace App\Domain\Pack;

/**
 * Removes internal absolute filesystem paths from API/audit payloads.
 */
final class PathRedactor
{
    private const ABSOLUTE_PATH_PATTERN = '~(?:/tmp|/home|/var|/usr|/opt|/root|/srv|/etc|/Users|/private|/mnt|/app|/data|/workspace)/[^\s"\'`,;)\]}:]*~';

    public function redact(mixed $value): mixed
    {
        if (is_array($value)) {
            $redacted = [];

            foreach ($value as $key => $item) {
                $redacted[$key] = $this->redact($item);
            }

            return $redacted;
        }

        if (! is_string($value)) {
            return $value;
        }

        $base = base_path();

        if ($base !== '') {
            $value = str_replace($base, '[path]', $value);
        }

        return (string) preg_replace(self::ABSOLUTE_PATH_PATTERN, '[path]', $value);
    }
}
