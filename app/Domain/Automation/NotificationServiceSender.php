<?php

namespace App\Domain\Automation;

use App\Domain\Automation\Contracts\NotificationSender;
use App\Domain\Notification\NotificationService;

/**
 * Bridges automation notification actions to the notification engine (B8/B9).
 */
final class NotificationServiceSender implements NotificationSender
{
    public function __construct(private readonly NotificationService $service) {}

    public function notify(int $tenantId, string $ruleNode, array $recipients, array $vars = [], array $context = []): array
    {
        return $this->service->notify($tenantId, $ruleNode, $recipients, $vars, $context);
    }
}
