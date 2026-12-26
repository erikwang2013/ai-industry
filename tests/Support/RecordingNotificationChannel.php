<?php

namespace Tests\Support;

use App\Domain\Notification\Channels\NotificationChannel;
use App\Domain\Notification\Channels\NotificationMessage;
use App\Domain\Notification\NotificationChannelException;

final class RecordingNotificationChannel implements NotificationChannel
{
    /** @var list<NotificationMessage> */
    public array $sent = [];

    /**
     * @param  array<string, mixed>  $receipt
     */
    public function __construct(
        private readonly string $channelName,
        public bool $shouldFail = false,
        public string $failureMessage = 'Channel upstream failed',
        public array $receipt = [],
    ) {}

    public function name(): string
    {
        return $this->channelName;
    }

    public function send(NotificationMessage $message): array
    {
        $this->sent[] = $message;

        if ($this->shouldFail) {
            throw new NotificationChannelException($this->channelName, $this->failureMessage, 'CHANNEL_ERROR');
        }

        return $this->receipt !== [] ? $this->receipt : ['channel' => $this->channelName, 'accepted' => true];
    }
}
