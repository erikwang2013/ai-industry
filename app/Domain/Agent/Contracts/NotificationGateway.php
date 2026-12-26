<?php

namespace App\Domain\Agent\Contracts;

/**
 * Outbound notification seam for agent tools (create_outbox_notification).
 *
 * The default binding is NullNotificationGateway; the notification module can
 * later bind an adapter over NotificationService without changing the tool
 * gateway. Implementations must only enqueue B9 notifications, never send
 * directly to external channels.
 */
interface NotificationGateway
{
    /**
     * @param  list<array{type: string, id: int}>  $recipients
     * @param  array<string, mixed>  $vars  Template variables (never audit-logged).
     * @param  array<string, mixed>  $context  Provenance: template_code, object_ref, agent_code, agent_run_id, source_ref, request_id
     * @return array<string, mixed> Gateway result, e.g. notification ids or noop status.
     */
    public function notify(int $tenantId, string $ruleNode, array $recipients, array $vars = [], array $context = []): array;
}
