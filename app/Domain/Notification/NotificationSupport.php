<?php

namespace App\Domain\Notification;

use App\Models\NotificationOutbox;
use App\Models\SysTenant;
use Carbon\CarbonInterface;
use DateTimeZone;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Pure helpers shared by the notification engine: option parsing, tenant
 * timezone scheduling, quiet-hours shifting, dedupe key formatting, payload
 * sanitizing and safe outbox summaries.
 */
final class NotificationSupport
{
    private const SENSITIVE_KEY_PATTERN = '/password|passwd|secret|token|api[_-]?key|credential|authorization/i';

    public static function validChannel(mixed $value): ?string
    {
        return is_string($value) && in_array($value, TemplateService::CHANNELS, true) ? $value : null;
    }

    public static function toBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return $value != 0;
        }

        if (is_string($value)) {
            return filter_var($value, FILTER_VALIDATE_BOOL);
        }

        return false;
    }

    public static function timezone(SysTenant $tenant): DateTimeZone
    {
        $name = trim($tenant->timezone) !== '' ? trim($tenant->timezone) : 'Asia/Shanghai';

        try {
            return new DateTimeZone($name);
        } catch (Throwable) {
            return new DateTimeZone('Asia/Shanghai');
        }
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array{0: int, 1: int}
     */
    public static function digestTime(array $settings): array
    {
        $raw = $settings['digest_time'] ?? config('notification.digest_time', '08:30');

        if (! is_string($raw) || preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $raw, $matches) !== 1) {
            return [8, 30];
        }

        return [(int) $matches[1], (int) $matches[2]];
    }

    public static function parseScheduledAt(mixed $value, DateTimeZone $tz): ?Carbon
    {
        try {
            if ($value instanceof CarbonInterface) {
                return Carbon::instance($value)->utc();
            }

            if (is_int($value) || (is_string($value) && ctype_digit($value))) {
                return Carbon::createFromTimestamp((int) $value)->utc();
            }

            if (is_string($value)) {
                return Carbon::parse($value, $tz)->utc();
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }

    /**
     * Shift a non-urgent notification out of the recipient quiet window.
     *
     * @param  array<string, mixed>  $quiet
     */
    public static function applyQuietHours(Carbon $scheduledUtc, DateTimeZone $tz, array $quiet): Carbon
    {
        $start = $quiet['start'] ?? null;
        $end = $quiet['end'] ?? null;

        if (! is_string($start) || ! is_string($end)
            || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $start) !== 1
            || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $end) !== 1) {
            return $scheduledUtc;
        }

        [$startHour, $startMinute] = array_map('intval', explode(':', $start));
        [$endHour, $endMinute] = array_map('intval', explode(':', $end));

        $local = $scheduledUtc->copy()->setTimezone($tz);
        $startAt = $local->copy()->setTime($startHour, $startMinute, 0);
        $endAt = $local->copy()->setTime($endHour, $endMinute, 0);

        if ($startAt->equalTo($endAt)) {
            return $scheduledUtc;
        }

        if ($startAt->lt($endAt)) {
            return $local->gte($startAt) && $local->lt($endAt) ? $endAt->copy()->utc() : $scheduledUtc;
        }

        if ($local->gte($startAt)) {
            return $endAt->copy()->addDay()->utc();
        }

        if ($local->lt($endAt)) {
            return $endAt->copy()->utc();
        }

        return $scheduledUtc;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array{ref: mixed, type: string, id: string, url: string|null, date_or_trigger: string}
     */
    public static function objectContext(array $context, string $today): array
    {
        $rawRef = $context['object_ref'] ?? null;
        $objectType = is_string($context['object_type'] ?? null) && trim($context['object_type']) !== ''
            ? trim($context['object_type'])
            : (is_array($rawRef) && is_string($rawRef['type'] ?? null) && trim($rawRef['type']) !== '' ? trim($rawRef['type']) : 'object');

        $objectIdRaw = $context['object_id'] ?? $context['objectId'] ?? null;

        if (is_scalar($objectIdRaw) && trim((string) $objectIdRaw) !== '') {
            $objectId = trim((string) $objectIdRaw);
        } elseif (is_array($rawRef) && isset($rawRef['id']) && is_scalar($rawRef['id']) && trim((string) $rawRef['id']) !== '') {
            $objectId = trim((string) $rawRef['id']);
        } elseif (is_scalar($rawRef) && trim((string) $rawRef) !== '') {
            $objectId = trim((string) $rawRef);
        } else {
            $objectId = 'none';
        }

        $ref = is_array($rawRef) ? self::sanitizeVars($rawRef) : ['type' => $objectType, 'id' => $objectId];
        $rawUrl = $context['url'] ?? $context['object_url'] ?? (is_array($rawRef) ? ($rawRef['url'] ?? null) : null);
        $url = is_string($rawUrl) && trim($rawUrl) !== '' ? trim($rawUrl) : null;
        $trigger = $context['trigger_key'] ?? $context['triggerKey'] ?? $context['date'] ?? null;
        $dateOrTrigger = is_string($trigger) && trim($trigger) !== '' ? trim($trigger) : ($today !== '' ? $today : 'today');

        return ['ref' => $ref, 'type' => $objectType, 'id' => $objectId, 'url' => $url, 'date_or_trigger' => $dateOrTrigger];
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public static function dedupeKey(int $tenantId, array $context, string $ruleNode, string $objectId, string $dateOrTrigger, string $recipientKey): string
    {
        $explicit = $context['dedupe_key'] ?? null;

        if (is_string($explicit) && trim($explicit) !== '') {
            $explicit = trim($explicit);
            $hasPlaceholder = str_contains($explicit, '{recipient}') || str_contains($explicit, '{recipient_id}');
            $key = str_replace(['{recipient}', '{recipient_id}'], $recipientKey, $explicit);

            if (! $hasPlaceholder) {
                $key .= ':'.$recipientKey;
            }

            $scoped = str_starts_with($key, $tenantId.':') ? $key : $tenantId.':'.$key;

            return DedupeKey::fit($scoped);
        }

        return DedupeKey::fit($tenantId.':'.$ruleNode.':'.$objectId.':'.$dateOrTrigger.':'.$recipientKey);
    }

    /**
     * @param  array<mixed>  $vars
     * @return array<mixed>
     */
    public static function sanitizeVars(array $vars, int $depth = 0): array
    {
        if ($depth > 4) {
            return [];
        }

        $clean = [];

        foreach ($vars as $key => $value) {
            if (is_string($key) && preg_match(self::SENSITIVE_KEY_PATTERN, $key) === 1) {
                $clean[$key] = '***';

                continue;
            }

            if (is_array($value)) {
                $clean[$key] = self::sanitizeVars($value, $depth + 1);
            } elseif (is_bool($value) || is_int($value) || is_float($value) || $value === null) {
                $clean[$key] = $value;
            } elseif (is_string($value)) {
                $clean[$key] = mb_strlen($value) > 2000 ? mb_substr($value, 0, 2000).'…' : $value;
            } else {
                $clean[$key] = '';
            }
        }

        return $clean;
    }

    /**
     * @return array<string, mixed>
     */
    public static function outboxEntry(NotificationOutbox $row): array
    {
        return [
            'id' => (int) $row->id,
            'recipient_type' => $row->recipient_type,
            'recipient_id' => (int) $row->recipient_id,
            'channel' => $row->channel,
            'fallback_channel' => $row->fallback_channel,
            'template_code' => $row->template_code,
            'status' => $row->status,
            'dedupe_key' => $row->dedupe_key,
            'scheduled_at' => $row->scheduled_at?->toIso8601String(),
        ];
    }

    public static function isUniqueViolation(QueryException $exception): bool
    {
        return (string) $exception->getCode() === '23505'
            || str_contains($exception->getMessage(), 'duplicate key')
            || str_contains($exception->getMessage(), 'unique constraint');
    }
}
