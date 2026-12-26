<?php

namespace App\Domain\Notification;

use App\Domain\Audit\OperationLogger;
use App\Models\NotificationOutbox;
use App\Models\SysUser;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Admin alerting for channel health / permanent failures. Alerts are written as
 * `system.alert` B9 rows (inapp immediate + smtp when the admin has an email)
 * and never re-trigger alerting, so failure alerting cannot recurse.
 */
class NotificationAlertService
{
    public const RULE_ID = 'system.alert';

    public function __construct(
        private readonly OperationLogger $logger,
    ) {}

    /**
     * @param  array<string, mixed>  $meta
     * @return list<int> created outbox ids
     */
    public function alertAdmins(int $tenantId, string $alertKey, string $title, string $body, array $meta = []): array
    {
        $admins = $this->systemAdmins($tenantId);

        if ($admins === []) {
            Log::warning('notification.alert.no_admins', [
                'tenant_id' => $tenantId,
                'alert_key' => $alertKey,
            ]);

            return [];
        }

        $now = Carbon::now();
        $createdIds = [];
        $pendingSmtpIds = [];

        DB::transaction(function () use ($tenantId, $alertKey, $title, $body, $meta, $admins, $now, &$createdIds, &$pendingSmtpIds): void {
            foreach ($admins as $admin) {
                $payload = [
                    'title' => $title,
                    'body' => $body,
                    'vars' => [],
                    'url' => null,
                    'object_ref' => ['type' => 'system_alert', 'key' => $alertKey],
                    'object_type' => 'system_alert',
                    'object_id' => $alertKey,
                    'rule_node' => self::RULE_ID,
                    'mandatory' => true,
                    'urgent' => true,
                    'escalation' => false,
                    'digest' => false,
                    'system_alert' => true,
                    'alert_key' => $alertKey,
                    'meta' => $this->sanitizeMeta($meta),
                ];

                $inappKey = DedupeKey::fit(self::RULE_ID.':'.$alertKey.':inapp:'.$admin->id);

                if (! $this->exists($inappKey)) {
                    $row = NotificationOutbox::create([
                        'tenant_id' => $tenantId,
                        'rule_id' => self::RULE_ID,
                        'dedupe_key' => $inappKey,
                        'recipient_type' => 'user',
                        'recipient_id' => $admin->id,
                        'channel' => 'inapp',
                        'fallback_channel' => null,
                        'template_code' => self::RULE_ID,
                        'payload' => $payload,
                        'status' => 'delivered',
                        'retry_count' => 0,
                        'scheduled_at' => $now,
                        'sent_at' => $now,
                        'delivered_at' => $now,
                        'receipt' => ['channel' => 'inapp', 'immediate' => true],
                    ]);
                    $createdIds[] = (int) $row->id;
                }

                $rawEmail = $admin->getRawOriginal('email');

                if (! is_string($rawEmail) || $rawEmail === '') {
                    continue;
                }

                $smtpKey = DedupeKey::fit(self::RULE_ID.':'.$alertKey.':smtp:'.$admin->id);

                if ($this->exists($smtpKey)) {
                    continue;
                }

                $smtpRow = NotificationOutbox::create([
                    'tenant_id' => $tenantId,
                    'rule_id' => self::RULE_ID,
                    'dedupe_key' => $smtpKey,
                    'recipient_type' => 'user',
                    'recipient_id' => $admin->id,
                    'channel' => 'smtp',
                    'fallback_channel' => null,
                    'template_code' => self::RULE_ID,
                    'payload' => $payload,
                    'status' => 'pending',
                    'retry_count' => 0,
                    'scheduled_at' => $now,
                ]);
                $createdIds[] = (int) $smtpRow->id;
                $pendingSmtpIds[] = (int) $smtpRow->id;
            }

            if ($createdIds !== []) {
                $this->logger->log(
                    action: 'notification.alert',
                    objectType: 'notification_alert',
                    objectId: mb_substr($alertKey, 0, 128),
                    after: [
                        'alert_key' => $alertKey,
                        'title' => $title,
                        'admins' => count($admins),
                        'outbox_ids' => $createdIds,
                    ],
                    overrides: ['tenant_id' => $tenantId],
                );
            }
        });

        foreach ($pendingSmtpIds as $id) {
            SendNotificationJob::dispatch($id)->afterCommit();
        }

        return $createdIds;
    }

    /**
     * @return list<SysUser>
     */
    private function systemAdmins(int $tenantId): array
    {
        $rows = SysUser::query()
            ->select('core.sys_user.*')
            ->join('core.sys_user_role', 'core.sys_user_role.user_id', '=', 'core.sys_user.id')
            ->join('core.sys_role', 'core.sys_role.id', '=', 'core.sys_user_role.role_id')
            ->where('core.sys_user.tenant_id', $tenantId)
            ->where('core.sys_user.status', 'active')
            ->where('core.sys_user_role.tenant_id', $tenantId)
            ->where('core.sys_role.tenant_id', $tenantId)
            ->where('core.sys_role.enabled', true)
            ->where('core.sys_role.archetype', 'system_admin')
            ->distinct()
            ->orderBy('core.sys_user.id')
            ->get();

        return array_values($rows->all());
    }

    private function exists(string $dedupeKey): bool
    {
        return NotificationOutbox::query()->where('dedupe_key', $dedupeKey)->exists();
    }

    /**
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    private function sanitizeMeta(array $meta): array
    {
        $clean = [];

        foreach ($meta as $key => $value) {
            if (preg_match('/password|passwd|secret|token|api[_-]?key|credential|authorization/i', $key) === 1) {
                continue;
            }

            if (is_scalar($value) || $value === null) {
                $clean[$key] = $value;
            }
        }

        return $clean;
    }
}
