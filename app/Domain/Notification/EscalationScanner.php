<?php

namespace App\Domain\Notification;

use App\Domain\Audit\OperationLogger;
use App\Models\NotificationOutbox;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Scans unread notifications whose read-only B14 rule config defines an
 * `escalation` block (after_minutes, recipients, optional channel/template_code,
 * max_levels/repeat_minutes) and re-notifies escalation recipients. Rows without
 * escalation config are left untouched (safe no-op).
 */
class EscalationScanner
{
    public function __construct(
        private readonly NotificationService $notifications,
        private readonly NotificationRuleCatalog $catalog,
        private readonly OperationLogger $logger,
    ) {}

    /**
     * @return array{tenants: int, checked: int, escalated: int}
     */
    public function scan(?int $tenantId = null): array
    {
        $windowDays = max(1, (int) config('notification.worker.escalation_window_days', 7));
        $since = Carbon::now()->subDays($windowDays);

        $tenantQuery = NotificationOutbox::query()
            ->whereIn('status', ['pending', 'sent', 'delivered'])
            ->whereNull('read_at')
            ->where('created_at', '>=', $since)
            ->where('rule_id', '!=', NotificationAlertService::RULE_ID);

        if ($tenantId !== null) {
            $tenantQuery->where('tenant_id', $tenantId);
        }

        $tenantIds = $tenantQuery->distinct()
            ->pluck('tenant_id')
            ->map(static fn (mixed $value): int => (int) $value)
            ->all();

        $checked = 0;
        $escalated = 0;

        foreach ($tenantIds as $currentTenant) {
            $catalog = $this->catalog->load($currentTenant);
            $escalationRules = [];

            foreach ($catalog['rules'] as $node => $rule) {
                if (is_array($rule['escalation'] ?? null) && $rule['escalation'] !== []) {
                    $escalationRules[$node] = $rule['escalation'];
                }
            }

            if ($escalationRules === []) {
                continue;
            }

            $rows = NotificationOutbox::query()
                ->where('tenant_id', $currentTenant)
                ->whereIn('rule_id', array_keys($escalationRules))
                ->whereIn('status', ['pending', 'sent', 'delivered'])
                ->whereNull('read_at')
                ->where('created_at', '>=', $since)
                ->orderBy('id')
                ->limit(500)
                ->get();

            foreach ($rows as $row) {
                $checked++;

                $payload = $row->payload;

                if (($payload['escalation'] ?? false) === true) {
                    continue;
                }

                $escalation = $escalationRules[(string) $row->rule_id] ?? null;

                if (! is_array($escalation)) {
                    continue;
                }

                if ($this->escalateRow($currentTenant, $row, $escalation, $payload)) {
                    $escalated++;
                }
            }
        }

        return ['tenants' => count($tenantIds), 'checked' => $checked, 'escalated' => $escalated];
    }

    /**
     * @param  array<string, mixed>  $escalation
     * @param  array<string, mixed>  $payload
     */
    private function escalateRow(int $tenantId, NotificationOutbox $row, array $escalation, array $payload): bool
    {
        $level = is_numeric($payload['escalation_count'] ?? null) ? (int) $payload['escalation_count'] : 0;
        $maxLevels = is_numeric($escalation['max_levels'] ?? null) ? max(1, (int) $escalation['max_levels']) : 1;

        if ($level >= $maxLevels) {
            return false;
        }

        $afterMinutes = is_numeric($escalation['after_minutes'] ?? null) ? max(1, (int) $escalation['after_minutes']) : 60;
        $interval = $level === 0
            ? $afterMinutes
            : (is_numeric($escalation['repeat_minutes'] ?? null) ? max(1, (int) $escalation['repeat_minutes']) : $afterMinutes);
        $lastAt = $level > 0 && is_string($payload['escalated_at'] ?? null)
            ? Carbon::parse($payload['escalated_at'])
            : Carbon::instance($row->created_at);
        $dueAt = $lastAt->copy()->addMinutes($interval);
        $now = Carbon::now();

        if ($now->lt($dueAt)) {
            return false;
        }

        $recipients = $escalation['recipients'] ?? ($escalation['escalate_to'] ?? []);

        if (is_scalar($recipients)) {
            $recipients = [$recipients];
        }

        if (! is_array($recipients) || $recipients === []) {
            return false;
        }

        /** @var list<array<string, mixed>|int|string> $recipientSpecs */
        $recipientSpecs = array_values($recipients);
        $channel = NotificationSupport::validChannel($escalation['channel'] ?? null) ?? (string) $row->channel;
        $template = is_string($escalation['template_code'] ?? null) && trim($escalation['template_code']) !== ''
            ? trim($escalation['template_code'])
            : (string) $row->template_code;
        $fallback = NotificationSupport::validChannel($escalation['fallback_channel'] ?? null)
            ?? (is_string($row->fallback_channel) ? $row->fallback_channel : null);

        $vars = is_array($payload['vars'] ?? null) ? $payload['vars'] : [];
        $vars['escalation_level'] = $level + 1;
        $vars['rule_node'] = (string) $row->rule_id;

        $context = [
            'template_code' => $template,
            'channel' => $channel,
            'fallback_channel' => $fallback,
            'object_ref' => $payload['object_ref'] ?? null,
            'object_type' => $payload['object_type'] ?? null,
            'object_id' => $payload['object_id'] ?? null,
            'url' => $payload['url'] ?? null,
            'dedupe_key' => $row->dedupe_key.':esc'.($level + 1),
            'mandatory' => true,
            'urgent' => true,
            'escalation' => true,
            'bypass_quiet_hours' => true,
        ];

        $result = $this->notifications->notify(
            $tenantId,
            (string) $row->rule_id,
            $recipientSpecs,
            $vars,
            $context,
        );

        $counts = is_array($result['counts'] ?? null) ? $result['counts'] : [];
        $handled = (int) ($counts['created'] ?? 0) + (int) ($counts['deduped'] ?? 0);

        if ($handled <= 0) {
            Log::warning('notification.escalation_skipped', [
                'tenant_id' => $tenantId,
                'outbox_id' => $row->id,
                'rule_id' => $row->rule_id,
                'status' => $result['status'] ?? 'unknown',
            ]);

            return false;
        }

        $escalations = is_array($payload['escalations'] ?? null) ? $payload['escalations'] : [];
        $escalations[] = [
            'level' => $level + 1,
            'at' => $now->toIso8601String(),
            'outbox_ids' => is_array($result['outbox_ids'] ?? null) ? $result['outbox_ids'] : [],
        ];
        $payload['escalations'] = $escalations;
        $payload['escalation_count'] = $level + 1;
        $payload['escalated_at'] = $now->toIso8601String();

        $row->payload = $payload;
        $row->save();

        $this->logger->log(
            action: 'notification.escalate',
            objectType: 'notification_outbox',
            objectId: (string) $row->id,
            after: [
                'outbox_id' => (int) $row->id,
                'rule_id' => $row->rule_id,
                'level' => $level + 1,
                'escalation_outbox_ids' => $payload['escalations'][count($escalations) - 1]['outbox_ids'],
            ],
            overrides: ['tenant_id' => $tenantId, 'actor_type' => 'system', 'actor_id' => null],
        );

        Log::info('notification.escalated', [
            'tenant_id' => $tenantId,
            'outbox_id' => $row->id,
            'rule_id' => $row->rule_id,
            'level' => $level + 1,
        ]);

        return true;
    }
}
