<?php

namespace App\Domain\Notification\Channels;

use App\Domain\Notification\NotificationChannelException;

interface NotificationChannel
{
    public function name(): string;

    /**
     * Deliver one notification. Returns a safe receipt (no secrets) or throws
     * NotificationChannelException with a sanitized message.
     *
     * @return array<string, mixed>
     *
     * @throws NotificationChannelException
     */
    public function send(NotificationMessage $message): array;
}
