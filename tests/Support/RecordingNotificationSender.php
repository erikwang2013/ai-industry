<?php

namespace Tests\Support;

use App\Domain\Automation\Contracts\NotificationSender;

final class RecordingNotificationSender implements NotificationSender
{
    /** @var list<array{tenantId: int, ruleNode: string, recipients: list<array<string, mixed>>, vars: array<string, mixed>, context: array<string, mixed>}> */
    public array $calls = [];

    public function notify(int $tenantId, string $ruleNode, array $recipients, array $vars = [], array $context = []): array
    {
        $this->calls[] = [
            'tenantId' => $tenantId,
            'ruleNode' => $ruleNode,
            'recipients' => $recipients,
            'vars' => $vars,
            'context' => $context,
        ];

        return ['status' => 'accepted', 'count' => count($recipients)];
    }
}
