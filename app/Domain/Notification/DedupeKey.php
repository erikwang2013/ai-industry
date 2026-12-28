<?php

namespace App\Domain\Notification;

/**
 * Deterministic dedupe key with a hard length fit (`notification_outbox.dedupe_key`
 * is varchar(160), unique per tenant together with tenant_id).
 */
final class DedupeKey
{
    public const MAX_LENGTH = 160;

    public static function fit(string $key, int $limit = self::MAX_LENGTH): string
    {
        if (strlen($key) <= $limit) {
            return $key;
        }

        $hashLength = 41; // ':' + sha1
        $prefixLength = max(1, $limit - $hashLength);

        return mb_strcut($key, 0, $prefixLength, 'UTF-8').':'.sha1($key);
    }
}
