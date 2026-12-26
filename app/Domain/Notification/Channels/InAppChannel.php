<?php

namespace App\Domain\Notification\Channels;

class InAppChannel implements NotificationChannel
{
    public function name(): string
    {
        return 'inapp';
    }

    public function send(NotificationMessage $message): array
    {
        return [
            'channel' => 'inapp',
            'delivered' => true,
            'outbox_id' => $message->outboxId,
        ];
    }
}
