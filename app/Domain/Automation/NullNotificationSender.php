<?php

namespace App\Domain\Automation;

use App\Domain\Automation\Contracts\NotificationSender;

/**
 * Default no-op sender until the notification/outbox task binds a real one.
 */
final class NullNotificationSender implements NotificationSender
{
    public function notify(int $tenantId, string $ruleNode, array $recipients, array $vars = [], array $context = []): array
    {
        return ['status' => 'skipped', 'reason' => 'null_sender'];
    }
}
