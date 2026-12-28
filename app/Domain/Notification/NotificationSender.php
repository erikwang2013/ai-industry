<?php

namespace App\Domain\Notification;

use App\Domain\Audit\OperationLogger;
use App\Domain\Feature\FeatureFlagService;
use App\Domain\Notification\Channels\NotificationChannelManager;
use App\Domain\Notification\Channels\NotificationMessage;
use App\Models\NotificationOutbox;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Reliable B9 delivery worker: atomic claim with lease (FOR UPDATE SKIP LOCKED),
 * exponential backoff retries, fallback row generation, lease recovery, channel
 * health accounting and admin failure alerts.
 */
class NotificationSender
{
    public function __construct(
        private readonly NotificationChannelManager $channels,
        private readonly ChannelHealthMonitor $health,
        private readonly NotificationAlertService $alerts,
        private readonly OperationLogger $logger,
    ) {}

    /**
     * @return 'sent'|'delivered'|'retried'|'failed'|'skipped'
     */
    public function claimAndSend(int $outboxId): string
    {
        $outbox = NotificationOutbox::query()->find($outboxId);

        if ($outbox instanceof NotificationOutbox && ! app(FeatureFlagService::class)->enabled('notifications', (int) $outbox->tenant_id)) {
            return 'skipped';
        }

        $claimed = $this->claim($outboxId);

        if (! $claimed instanceof NotificationOutbox) {
            return 'skipped';
        }

        $channelName = (string) $claimed->channel;
        $tenantId = (int) $claimed->tenant_id;
        $isSystemAlert = $this->isSystemAlert($claimed);

        try {
            $channel = $this->channels->channel($channelName);
            $receipt = $channel->send(NotificationMessage::fromOutbox($claimed));
            $this->markSent($claimed, $receipt);

            if ($channelName !== 'inapp') {
                $this->safeHealth(fn () => $this->health->recordSuccess($tenantId, $channelName));
            }

            return $channelName === 'inapp' ? 'delivered' : 'sent';
        } catch (Throwable $exception) {
            $error = $exception instanceof NotificationChannelException
                ? $exception->getMessage()
                : NotificationChannelException::sanitize('Channel error: '.$exception::class);

            $result = $this->markFailed($claimed, $error);

            if ($channelName !== 'inapp') {
                $health = $this->safeHealth(fn (): array => $this->health->recordFailure($tenantId, $channelName, $error));

                if (is_array($health) && $health['should_alert'] === true && ! $isSystemAlert) {
                    $this->safeAlert(
                        $tenantId,
                        'channel_failure:'.$channelName.':'.Carbon::now()->toDateString(),
                        'Notification channel unhealthy: '.$channelName,
                        "Channel [{$channelName}] failed {$health['consecutive']} times consecutively (threshold {$health['threshold']}). Last error: {$error}",
                        [
                            'channel' => $channelName,
                            'consecutive_failures' => $health['consecutive'],
                            'threshold' => $health['threshold'],
                        ],
                    );
                }
            }

            if ($result['permanent'] && ! $isSystemAlert) {
                $this->safeAlert(
                    $tenantId,
                    'outbox_failed:'.$claimed->id,
                    'Notification delivery failed permanently',
                    "Notification #{$claimed->id} failed on channel [{$channelName}] after {$result['retry_count']} retries. Last error: {$error}",
                    [
                        'outbox_id' => $claimed->id,
                        'channel' => $channelName,
                        'retry_count' => $result['retry_count'],
                    ],
                );
            }

            if ($result['fallback_pending'] && $result['fallback_id'] !== null) {
                try {
                    SendNotificationJob::dispatch($result['fallback_id'])->afterCommit();
                } catch (Throwable $exception) {
                    Log::error('notification.fallback_dispatch_failed', [
                        'outbox_id' => $result['fallback_id'],
                        'error' => $exception::class,
                    ]);
                }
            }

            if ($result['outcome'] === 'skipped') {
                return 'skipped';
            }

            return $result['permanent'] ? 'failed' : 'retried';
        }
    }

    /**
     * @return array{sent: int, delivered: int, retried: int, failed: int, skipped: int, attempts: int}
     */
    public function sendDue(?int $tenantId = null, int $limit = 100, bool $digestOnly = false): array
    {
        $limit = max(1, min(1000, $limit));
        $now = Carbon::now();

        $query = NotificationOutbox::query()
            ->where('status', 'pending')
            ->where(function (Builder $builder) use ($now): void {
                $builder->whereNull('scheduled_at')->orWhere('scheduled_at', '<=', $now);
            })
            ->where(function (Builder $builder) use ($now): void {
                $builder->whereNull('next_retry_at')->orWhere('next_retry_at', '<=', $now);
            });

        if ($tenantId !== null) {
            $query->where('tenant_id', $tenantId);
        }

        if ($digestOnly) {
            $query->whereRaw("(payload->>'digest') = 'true'");
        }

        $ids = $query->orderBy('id')
            ->limit($limit)
            ->pluck('id')
            ->map(static fn (mixed $value): int => (int) $value)
            ->all();

        $counts = ['sent' => 0, 'delivered' => 0, 'retried' => 0, 'failed' => 0, 'skipped' => 0, 'attempts' => 0];

        foreach ($ids as $id) {
            $outcome = $this->claimAndSend((int) $id);
            $counts['attempts']++;

            if (array_key_exists($outcome, $counts)) {
                $counts[$outcome]++;
            }
        }

        return $counts;
    }

    /**
     * Return expired `sending` leases to `pending` without burning a retry.
     */
    public function recoverExpiredLeases(?int $tenantId = null): int
    {
        $now = Carbon::now();

        $query = NotificationOutbox::query()
            ->where('status', 'sending')
            ->whereNotNull('lease_until')
            ->where('lease_until', '<', $now);

        if ($tenantId !== null) {
            $query->where('tenant_id', $tenantId);
        }

        $recovered = $query->update([
            'status' => 'pending',
            'lease_until' => null,
            'next_retry_at' => null,
            'updated_at' => $now,
        ]);

        if ($recovered > 0) {
            Log::info('notification.leases_recovered', [
                'tenant_id' => $tenantId,
                'recovered' => $recovered,
            ]);
        }

        return $recovered;
    }

    private function claim(int $outboxId): ?NotificationOutbox
    {
        return DB::transaction(function () use ($outboxId): ?NotificationOutbox {
            $now = Carbon::now();
            $leaseMinutes = max(1, (int) config('notification.worker.lease_minutes', 5));

            $row = NotificationOutbox::query()
                ->whereKey($outboxId)
                ->where('status', 'pending')
                ->where(function (Builder $builder) use ($now): void {
                    $builder->whereNull('scheduled_at')->orWhere('scheduled_at', '<=', $now);
                })
                ->where(function (Builder $builder) use ($now): void {
                    $builder->whereNull('next_retry_at')->orWhere('next_retry_at', '<=', $now);
                })
                ->lock('for update skip locked')
                ->first();

            if (! $row instanceof NotificationOutbox) {
                return null;
            }

            $row->status = 'sending';
            $row->lease_until = $now->copy()->addMinutes($leaseMinutes);
            $row->save();

            return $row;
        });
    }

    /**
     * @param  array<string, mixed>  $receipt
     */
    private function markSent(NotificationOutbox $claimed, array $receipt): void
    {
        DB::transaction(function () use ($claimed, $receipt): void {
            $row = NotificationOutbox::query()->whereKey($claimed->id)->lockForUpdate()->first();

            if (! $row instanceof NotificationOutbox || $row->status !== 'sending') {
                return;
            }

            $now = Carbon::now();
            $isInApp = $row->channel === 'inapp';

            $row->status = $isInApp ? 'delivered' : 'sent';
            $row->sent_at = $now;

            if ($isInApp) {
                $row->delivered_at = $now;
            }

            $row->lease_until = null;
            $row->next_retry_at = null;
            $row->error = null;
            $row->receipt = $receipt;
            $row->save();

            $this->audit($row, 'notification.sent', [
                'outbox_id' => $row->id,
                'channel' => $row->channel,
                'status' => $row->status,
                'retry_count' => $row->retry_count,
            ]);
        });
    }

    /**
     * @return array{outcome: 'retried'|'failed'|'skipped', permanent: bool, retry_count: int, fallback_id: int|null, fallback_pending: bool}
     */
    private function markFailed(NotificationOutbox $claimed, string $error): array
    {
        $result = [
            'outcome' => 'retried',
            'permanent' => false,
            'retry_count' => 0,
            'fallback_id' => null,
            'fallback_pending' => false,
        ];

        DB::transaction(function () use ($claimed, $error, &$result): void {
            $row = NotificationOutbox::query()->whereKey($claimed->id)->lockForUpdate()->first();

            if (! $row instanceof NotificationOutbox || $row->status !== 'sending') {
                $result['outcome'] = 'skipped';

                return;
            }

            $now = Carbon::now();
            $maxRetries = max(1, min(5, (int) config('notification.worker.max_retries', 5)));
            $safeError = NotificationChannelException::sanitize($error);
            $row->error = $safeError;
            $row->lease_until = null;
            $result['retry_count'] = (int) $row->retry_count;

            if ($row->retry_count >= $maxRetries) {
                $row->status = 'failed';
                $row->next_retry_at = null;
                $row->save();
                $result['outcome'] = 'failed';
                $result['permanent'] = true;

                $this->audit($row, 'notification.failed', [
                    'outbox_id' => $row->id,
                    'channel' => $row->channel,
                    'retry_count' => $row->retry_count,
                    'error' => $safeError,
                ]);

                $this->createFallback($row, $now, $result);

                return;
            }

            $row->retry_count = $row->retry_count + 1;
            $minutes = $this->backoffMinutes((int) $row->retry_count);
            $row->status = 'pending';
            $row->next_retry_at = $now->copy()->addMinutes($minutes);
            $row->save();
            $result['outcome'] = 'retried';

            $this->audit($row, 'notification.retry', [
                'outbox_id' => $row->id,
                'channel' => $row->channel,
                'retry_count' => $row->retry_count,
                'next_retry_at' => $row->next_retry_at->toIso8601String(),
                'error' => $safeError,
            ]);
        });

        return $result;
    }

    /**
     * @param  array{outcome: 'retried'|'failed'|'skipped', permanent: bool, retry_count: int, fallback_id: int|null, fallback_pending: bool}  $result
     */
    private function createFallback(NotificationOutbox $row, Carbon $now, array &$result): void
    {
        $fallbackChannel = is_string($row->fallback_channel) ? $row->fallback_channel : null;

        if ($fallbackChannel === null
            || ! in_array($fallbackChannel, TemplateService::CHANNELS, true)
            || $fallbackChannel === $row->channel) {
            return;
        }

        $fallbackKey = DedupeKey::fit($row->dedupe_key.':fallback');

        if (NotificationOutbox::query()->where('tenant_id', $row->tenant_id)->where('dedupe_key', $fallbackKey)->exists()) {
            return;
        }

        $isInApp = $fallbackChannel === 'inapp';
        $payload = $row->payload;
        $payload['fallback_from'] = $row->channel;

        $fallback = NotificationOutbox::create([
            'tenant_id' => $row->tenant_id,
            'rule_id' => $row->rule_id,
            'dedupe_key' => $fallbackKey,
            'recipient_type' => $row->recipient_type,
            'recipient_id' => $row->recipient_id,
            'channel' => $fallbackChannel,
            'fallback_channel' => null,
            'template_code' => $row->template_code,
            'payload' => $payload,
            'status' => $isInApp ? 'delivered' : 'pending',
            'retry_count' => 0,
            'scheduled_at' => $now,
            'sent_at' => $isInApp ? $now : null,
            'delivered_at' => $isInApp ? $now : null,
            'receipt' => $isInApp ? ['channel' => 'inapp', 'fallback' => true] : null,
        ]);

        $result['fallback_id'] = (int) $fallback->id;
        $result['fallback_pending'] = ! $isInApp;

        $this->audit($fallback, 'notification.fallback', [
            'outbox_id' => $fallback->id,
            'parent_outbox_id' => $row->id,
            'channel' => $fallback->channel,
            'status' => $fallback->status,
            'dedupe_key' => $fallback->dedupe_key,
        ]);
    }

    private function backoffMinutes(int $retryCount): int
    {
        $schedule = config('notification.worker.backoff_minutes', [1, 5, 15, 60, 240]);

        if (! is_array($schedule) || $schedule === []) {
            return 1;
        }

        $values = array_values($schedule);
        $index = min(max(0, $retryCount - 1), count($values) - 1);
        $minutes = $values[$index] ?? 1;

        return is_numeric($minutes) && (int) $minutes > 0 ? (int) $minutes : 1;
    }

    private function isSystemAlert(NotificationOutbox $row): bool
    {
        return str_starts_with((string) $row->rule_id, NotificationAlertService::RULE_ID);
    }

    /**
     * @param  array<string, mixed>  $after
     */
    private function audit(NotificationOutbox $row, string $action, array $after): void
    {
        $this->logger->log(
            action: $action,
            objectType: 'notification_outbox',
            objectId: (string) $row->id,
            after: $after,
            overrides: [
                'tenant_id' => (int) $row->tenant_id,
                'actor_type' => 'system',
                'actor_id' => null,
            ],
        );
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T|null
     */
    private function safeHealth(callable $callback): mixed
    {
        try {
            return $callback();
        } catch (Throwable $exception) {
            Log::warning('notification.channel_health.failed', ['error' => $exception::class]);

            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function safeAlert(int $tenantId, string $alertKey, string $title, string $body, array $meta): void
    {
        try {
            $this->alerts->alertAdmins($tenantId, $alertKey, $title, $body, $meta);
        } catch (Throwable $exception) {
            Log::error('notification.alert_failed', [
                'tenant_id' => $tenantId,
                'alert_key' => $alertKey,
                'error' => $exception::class,
            ]);
        }
    }
}
