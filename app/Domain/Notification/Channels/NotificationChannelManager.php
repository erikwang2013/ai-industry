<?php

namespace App\Domain\Notification\Channels;

use App\Domain\Notification\NotificationChannelException;

class NotificationChannelManager
{
    public function __construct(
        private readonly InAppChannel $inApp,
        private readonly WeComWebhookChannel $weCom,
        private readonly WeChatTemplateChannel $weChat,
        private readonly SmtpChannel $smtp,
        private readonly SmsChannel $sms,
    ) {}

    /**
     * @throws NotificationChannelException
     */
    public function channel(string $name): NotificationChannel
    {
        return match ($name) {
            'inapp' => $this->inApp,
            'wecom' => $this->weCom,
            'wechat' => $this->weChat,
            'smtp' => $this->smtp,
            'sms' => $this->sms,
            default => throw new NotificationChannelException($name, "Unknown notification channel [{$name}].", 'UNKNOWN_CHANNEL'),
        };
    }
}
