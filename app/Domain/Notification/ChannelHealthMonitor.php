<?php

namespace App\Domain\Notification;

use App\Domain\Config\ConfigService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Tracks consecutive external channel failures in B14 `notification.channel_health`
 * and reports when the alert threshold is crossed (once per failure streak).
 */
class ChannelHealthMonitor
{
    public const CONFIG_KEY = 'notification.channel_health';

    public function __construct(
        private readonly ConfigService $config,
        private readonly NotificationRuleCatalog $catalog,
    ) {}

    public function recordSuccess(int $tenantId, string $channel): void
    {
        $health = $this->read($tenantId);
        $entry = is_array($health[$channel] ?? null) ? $health[$channel] : null;

        if ($entry === null
            || ((int) ($entry['consecutive_failures'] ?? 0) === 0 && ($entry['healthy'] ?? false) === true && ($entry['alerted'] ?? false) === false)) {
            return;
        }

        $health[$channel] = [
            'consecutive_failures' => 0,
            'healthy' => true,
            'alerted' => false,
            'last_error' => null,
            'last_failure_at' => $entry['last_failure_at'] ?? null,
            'last_success_at' => Carbon::now()->toIso8601String(),
            'last_alert_at' => $entry['last_alert_at'] ?? null,
        ];

        $this->write($tenantId, $health);
    }

    /**
     * @return array{consecutive: int, should_alert: bool, threshold: int}
     */
    public function recordFailure(int $tenantId, string $channel, string $error): array
    {
        $health = $this->read($tenantId);
        $entry = is_array($health[$channel] ?? null) ? $health[$channel] : [];
        $consecutive = ((int) ($entry['consecutive_failures'] ?? 0)) + 1;
        $threshold = $this->threshold($tenantId);
        $wasAlerted = ($entry['alerted'] ?? false) === true;
        $shouldAlert = ! $wasAlerted && $consecutive >= $threshold;
        $now = Carbon::now()->toIso8601String();

        $health[$channel] = [
            'consecutive_failures' => $consecutive,
            'healthy' => false,
            'alerted' => $wasAlerted || $shouldAlert,
            'last_error' => NotificationChannelException::sanitize($error, [], 200),
            'last_failure_at' => $now,
            'last_success_at' => is_string($entry['last_success_at'] ?? null) ? $entry['last_success_at'] : null,
            'last_alert_at' => $shouldAlert ? $now : (is_string($entry['last_alert_at'] ?? null) ? $entry['last_alert_at'] : null),
        ];

        $this->write($tenantId, $health);

        return ['consecutive' => $consecutive, 'should_alert' => $shouldAlert, 'threshold' => $threshold];
    }

    /**
     * @return array<string, mixed>
     */
    public function snapshot(int $tenantId): array
    {
        return $this->read($tenantId);
    }

    private function threshold(int $tenantId): int
    {
        $settings = $this->catalog->load($tenantId)['settings'];
        $configured = $settings['failure_threshold'] ?? null;

        if (is_numeric($configured) && (int) $configured >= 1) {
            return (int) $configured;
        }

        return max(1, (int) config('notification.worker.failure_threshold', 5));
    }

    /**
     * @return array<string, mixed>
     */
    private function read(int $tenantId): array
    {
        $value = $this->config->get($tenantId, self::CONFIG_KEY, null, []);

        return is_array($value) && ! array_is_list($value) ? $value : [];
    }

    /**
     * @param  array<string, mixed>  $health
     */
    private function write(int $tenantId, array $health): void
    {
        try {
            $this->config->set(
                $tenantId,
                ConfigService::SCOPE_TENANT,
                null,
                self::CONFIG_KEY,
                $health,
                null,
                'Notification channel health',
            );
        } catch (Throwable $exception) {
            Log::warning('notification.channel_health.write_failed', [
                'tenant_id' => $tenantId,
                'error' => $exception::class,
            ]);
        }
    }
}
