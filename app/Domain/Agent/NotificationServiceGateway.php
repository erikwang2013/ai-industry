<?php

namespace App\Domain\Agent;

use App\Domain\Agent\Contracts\NotificationGateway;
use App\Domain\Notification\NotificationService;

/**
 * Bridges agent tool outbox notifications to the notification engine (B8/B9).
 */
final class NotificationServiceGateway implements NotificationGateway
{
    public function __construct(private readonly NotificationService $service) {}

    public function notify(int $tenantId, string $ruleNode, array $recipients, array $vars = [], array $context = []): array
    {
        return $this->service->notify($tenantId, $ruleNode, $recipients, $vars, $context);
    }
}
