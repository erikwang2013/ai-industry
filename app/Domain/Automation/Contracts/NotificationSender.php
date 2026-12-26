<?php

namespace App\Domain\Automation\Contracts;

/**
 * Notification delivery boundary for automation actions (B8/B9 integration
 * point). Production bindings enqueue into core.notification_outbox; tests
 * bind a fake to assert arguments.
 */
interface NotificationSender
{
    /**
     * @param  int  $tenantId  target tenant
     * @param  string  $ruleNode  B8 notification rule node/template code
     * @param  list<array<string, mixed>>  $recipients  normalized recipients, e.g. ['type' => 'role', 'role_code' => 'R1'] or ['type' => 'user', 'user_id' => 12]
     * @param  array<string, mixed>  $vars  template variables (record, before, after, rule, entity, now, scan fields)
     * @param  array<string, mixed>  $context  provenance (rule_code, trigger, entity, record_id, request_id)
     * @return array<string, mixed> sender result metadata
     */
    public function notify(int $tenantId, string $ruleNode, array $recipients, array $vars = [], array $context = []): array;
}
