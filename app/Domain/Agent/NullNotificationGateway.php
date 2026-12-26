<?php

namespace App\Domain\Agent;

use App\Domain\Agent\Contracts\NotificationGateway;

/**
 * Safe default NotificationGateway: accepts the call without writing anything.
 * Tests bind a fake; production wiring to NotificationService comes later.
 */
final class NullNotificationGateway implements NotificationGateway
{
    public function notify(int $tenantId, string $ruleNode, array $recipients, array $vars = [], array $context = []): array
    {
        return [
            'status' => 'noop',
            'accepted' => true,
            'rule_node' => $ruleNode,
            'recipient_count' => count($recipients),
            'notification_ids' => [],
        ];
    }
}
