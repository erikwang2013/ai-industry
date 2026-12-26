<?php

namespace App\Domain\Notification;

use RuntimeException;
use Throwable;

/**
 * External channel failure carrying a sanitized message (configured secrets and
 * tokens are replaced before the exception leaves the adapter).
 */
class NotificationChannelException extends RuntimeException
{
    public function __construct(
        public readonly string $channel,
        string $message,
        public readonly string $errorCode = 'CHANNEL_ERROR',
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /**
     * Strip any configured secret/token from the message and cap its length.
     *
     * @param  list<string|null>  $secrets
     */
    public static function sanitize(string $message, array $secrets = [], int $limit = 500): string
    {
        foreach ($secrets as $secret) {
            if (is_string($secret) && $secret !== '') {
                $message = str_replace($secret, '***', $message);
            }
        }

        $message = trim((string) preg_replace('/\s+/', ' ', $message));

        if ($message === '') {
            $message = 'Channel request failed.';
        }

        return mb_strlen($message) > $limit ? mb_substr($message, 0, $limit).'…' : $message;
    }
}
