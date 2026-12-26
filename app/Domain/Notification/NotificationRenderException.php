<?php

namespace App\Domain\Notification;

/**
 * Structured template render failure (missing required variables).
 */
class NotificationRenderException extends NotificationException
{
    /**
     * @param  array<string, list<string>>  $errors
     */
    public function __construct(
        string $errorCode,
        string $message,
        int $httpStatus = 422,
        array $errors = [],
    ) {
        parent::__construct($errorCode, $message, $httpStatus, $errors);
    }
}
