<?php

namespace App\Domain\Notification;

use App\Domain\Audit\OperationLogger;
use App\Models\NotificationPreference;
use Illuminate\Support\Facades\DB;

/**
 * B10 user notification preferences: per-user rule_node settings with mandatory
 * rule nodes locked on (cannot be disabled), validated quiet hours and channel
 * overrides, and B12 audit.
 */
class PreferenceService
{
    private const RULE_NODE_PATTERN = '/^[A-Za-z0-9_.:-]{1,64}$/';

    private const TIME_PATTERN = '/^([01]\d|2[0-3]):[0-5]\d$/';

    public const DEFAULT_MANDATORY_NOTE = 'Mandatory notifications cannot be disabled.';

    public function __construct(
        private readonly NotificationRuleCatalog $catalog,
        private readonly OperationLogger $logger,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function list(int $tenantId, int $userId): array
    {
        $catalog = $this->catalog->load($tenantId);
        $mandatory = $catalog['mandatory_nodes'];
        $rows = NotificationPreference::query()
            ->where('tenant_id', $tenantId)
            ->where('user_id', $userId)
            ->orderBy('rule_node')
            ->get();

        $byNode = [];

        foreach ($rows as $row) {
            $byNode[(string) $row->rule_node] = $row;
        }

        $nodes = array_values(array_unique(array_merge(array_keys($mandatory), array_keys($byNode))));
        sort($nodes);

        $items = [];

        foreach ($nodes as $node) {
            $row = $byNode[$node] ?? null;
            $isMandatory = array_key_exists($node, $mandatory);
            $note = $isMandatory
                ? ($mandatory[$node] ?? $row->mandatory_note ?? self::DEFAULT_MANDATORY_NOTE)
                : $row->mandatory_note;

            $items[] = [
                'rule_node' => $node,
                'subscribed' => $isMandatory ? true : ($row instanceof NotificationPreference ? $row->subscribed : true),
                'locked' => $isMandatory,
                'mandatory' => $isMandatory,
                'mandatory_note' => $note,
                'quiet_hours' => $row?->quiet_hours,
                'preferred_channel' => $row?->preferred_channel,
                'fallback_channel' => $row?->fallback_channel,
            ];
        }

        return $items;
    }

    /**
     * Validate and upsert preference items. Mandatory nodes reject subscribed=false
     * with 422 before any row is modified.
     *
     * @param  array<int|string, mixed>  $items
     * @return list<array<string, mixed>>
     *
     * @throws NotificationException
     */
    public function update(int $tenantId, int $userId, array $items, ?int $actorId = null): array
    {
        $errors = [];

        if ($items === [] || ! array_is_list($items)) {
            throw new NotificationException('VALIDATION_FAILED', 'Preference validation failed.', 422, [
                'items' => ['items must be a non-empty list of preference objects.'],
            ]);
        }

        $normalized = [];
        $seen = [];

        foreach ($items as $index => $item) {
            if (! is_array($item)) {
                $errors["items.{$index}"][] = 'Preference item must be an object.';

                continue;
            }

            $node = $item['rule_node'] ?? null;

            if (! is_string($node) || preg_match(self::RULE_NODE_PATTERN, $node) !== 1) {
                $errors["items.{$index}.rule_node"][] = 'rule_node must be 1..64 letters, digits, _, ., : or -.';

                continue;
            }

            if (isset($seen[$node])) {
                $errors["items.{$index}.rule_node"][] = "Duplicate rule_node [{$node}].";

                continue;
            }

            $seen[$node] = true;
            $hasField = false;
            $clean = ['rule_node' => $node];

            if (array_key_exists('subscribed', $item)) {
                if (! is_bool($item['subscribed'])) {
                    $errors["items.{$index}.subscribed"][] = 'subscribed must be a boolean.';
                } else {
                    $clean['subscribed'] = $item['subscribed'];
                    $hasField = true;
                }
            }

            if (array_key_exists('quiet_hours', $item)) {
                $quiet = $item['quiet_hours'];
                $quietError = $this->quietHoursError($quiet);

                if ($quietError !== null) {
                    $errors["items.{$index}.quiet_hours"][] = $quietError;
                } else {
                    $clean['quiet_hours'] = is_array($quiet) ? ['start' => trim((string) $quiet['start']), 'end' => trim((string) $quiet['end'])] : null;
                    $clean['quiet_hours_set'] = true;
                    $hasField = true;
                }
            }

            foreach (['preferred_channel', 'fallback_channel'] as $field) {
                if (array_key_exists($field, $item)) {
                    $value = $item[$field];

                    if ($value === '') {
                        $value = null;
                    }

                    if ($value !== null && NotificationSupport::validChannel($value) === null) {
                        $errors["items.{$index}.{$field}"][] = $field.' must be one of: '.implode(', ', TemplateService::CHANNELS).' or null.';
                    } else {
                        $clean[$field] = $value;
                        $clean[$field.'_set'] = true;
                        $hasField = true;
                    }
                }
            }

            if (! $hasField) {
                $errors["items.{$index}"][] = 'Provide subscribed, quiet_hours, preferred_channel or fallback_channel.';

                continue;
            }

            $normalized[$index] = $clean;
        }

        if ($errors !== []) {
            throw new NotificationException('VALIDATION_FAILED', 'Preference validation failed.', 422, $errors);
        }

        $mandatory = $this->catalog->load($tenantId)['mandatory_nodes'];

        foreach ($normalized as $index => $item) {
            $node = (string) $item['rule_node'];

            if (array_key_exists($node, $mandatory) && ($item['subscribed'] ?? null) === false) {
                throw new NotificationException(
                    'PREFERENCE_LOCKED',
                    "Notification rule [{$node}] is mandatory and cannot be disabled.",
                    422,
                    ["items.{$index}.subscribed" => [self::DEFAULT_MANDATORY_NOTE]],
                );
            }
        }

        DB::transaction(function () use ($tenantId, $userId, $normalized, $mandatory, $actorId): void {
            foreach ($normalized as $item) {
                $node = (string) $item['rule_node'];
                $isMandatory = array_key_exists($node, $mandatory);

                $row = NotificationPreference::query()
                    ->where('tenant_id', $tenantId)
                    ->where('user_id', $userId)
                    ->where('rule_node', $node)
                    ->lockForUpdate()
                    ->first();

                $before = $row instanceof NotificationPreference ? $this->snapshot($row) : null;
                $pref = $row ?? new NotificationPreference([
                    'tenant_id' => $tenantId,
                    'user_id' => $userId,
                    'rule_node' => $node,
                    'subscribed' => true,
                ]);

                if (array_key_exists('subscribed', $item)) {
                    $pref->subscribed = $isMandatory ? true : (bool) $item['subscribed'];
                } elseif ($isMandatory) {
                    $pref->subscribed = true;
                }

                if (($item['quiet_hours_set'] ?? false) === true) {
                    $pref->quiet_hours = $item['quiet_hours'];
                }

                if (($item['preferred_channel_set'] ?? false) === true) {
                    $pref->preferred_channel = $item['preferred_channel'];
                }

                if (($item['fallback_channel_set'] ?? false) === true) {
                    $pref->fallback_channel = $item['fallback_channel'];
                }

                if ($isMandatory) {
                    $note = $mandatory[$node];
                    $pref->mandatory_note = $note ?? $pref->mandatory_note ?? self::DEFAULT_MANDATORY_NOTE;
                }

                $pref->save();

                $overrides = ['tenant_id' => $tenantId];

                if ($actorId !== null) {
                    $overrides['actor_type'] = 'human';
                    $overrides['actor_id'] = $actorId;
                }

                $this->logger->log(
                    action: 'notification.preference.update',
                    objectType: 'notification_preference',
                    objectId: $userId.':'.$node,
                    before: $before,
                    after: $this->snapshot($pref),
                    overrides: $overrides,
                );
            }
        });

        return $this->list($tenantId, $userId);
    }

    private function quietHoursError(mixed $quiet): ?string
    {
        if ($quiet === null) {
            return null;
        }

        if (! is_array($quiet)) {
            return 'quiet_hours must be null or an object with start and end (HH:MM).';
        }

        foreach (array_keys($quiet) as $key) {
            if (! in_array($key, ['start', 'end'], true)) {
                return 'quiet_hours only accepts start and end.';
            }
        }

        $start = $quiet['start'] ?? null;
        $end = $quiet['end'] ?? null;

        if (! is_string($start) || preg_match(self::TIME_PATTERN, $start) !== 1
            || ! is_string($end) || preg_match(self::TIME_PATTERN, $end) !== 1) {
            return 'quiet_hours start and end must use HH:MM (00:00-23:59).';
        }

        if ($start === $end) {
            return 'quiet_hours start and end must differ.';
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(NotificationPreference $pref): array
    {
        return [
            'rule_node' => $pref->rule_node,
            'subscribed' => (bool) $pref->subscribed,
            'quiet_hours' => $pref->quiet_hours,
            'preferred_channel' => $pref->preferred_channel,
            'fallback_channel' => $pref->fallback_channel,
            'mandatory_note' => $pref->mandatory_note,
        ];
    }
}
