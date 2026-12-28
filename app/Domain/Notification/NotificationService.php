<?php

namespace App\Domain\Notification;

use App\Domain\Audit\OperationLogger;
use App\Domain\Feature\FeatureFlagService;
use App\Models\NotificationOutbox;
use App\Models\NotificationPreference;
use App\Models\NotificationTemplate;
use App\Models\SysTenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Notification entry point used by automation, Agent tools and admin test sends.
 * Resolves recipients, applies B10 preferences (mandatory lock, quiet hours,
 * channel overrides), renders B8 templates and writes deduplicated B9 outbox rows
 * with B12 audit and safe structured logs.
 */
class NotificationService
{
    public function __construct(
        private readonly TemplateService $templates,
        private readonly TemplateRenderer $renderer,
        private readonly NotificationRuleCatalog $catalog,
        private readonly RecipientResolver $recipientResolver,
        private readonly OperationLogger $logger,
    ) {}

    /**
     * @param  list<array<string, mixed>|int|string>  $recipients
     * @param  array<string, mixed>  $vars
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function notify(int $tenantId, string $ruleNode, array $recipients, array $vars = [], array $context = []): array
    {
        $ruleNode = trim($ruleNode);

        if ($ruleNode === '' || mb_strlen($ruleNode) > 64 || preg_match('/^[A-Za-z0-9_.:-]+$/', $ruleNode) !== 1) {
            return $this->buildResult($ruleNode, [], [], [], [[
                'code' => 'INVALID_RULE_NODE',
                'message' => 'ruleNode must be 1..64 characters of letters, digits, _, ., : or -.',
            ]], []);
        }

        if (! app(FeatureFlagService::class)->enabled('notifications', $tenantId)) {
            return $this->buildResult($ruleNode, [], [], [['reason' => 'feature_disabled']], [], []);
        }

        $tenant = SysTenant::query()->find($tenantId);

        if (! $tenant instanceof SysTenant) {
            return $this->buildResult($ruleNode, [], [], [], [[
                'code' => 'TENANT_NOT_FOUND',
                'message' => 'Tenant not found.',
            ]], []);
        }

        $catalog = $this->catalog->load($tenantId);
        $rule = $catalog['rules'][$ruleNode] ?? [];
        $tz = NotificationSupport::timezone($tenant);
        $nowLocal = Carbon::now($tz);

        $mandatory = array_key_exists($ruleNode, $catalog['mandatory_nodes'])
            || (array_key_exists('mandatory', $context) && NotificationSupport::toBool($context['mandatory']));
        $urgent = array_key_exists('urgent', $context)
            ? NotificationSupport::toBool($context['urgent'])
            : NotificationSupport::toBool($rule['urgent'] ?? false);
        $escalation = array_key_exists('escalation', $context)
            ? NotificationSupport::toBool($context['escalation'])
            : NotificationSupport::toBool($rule['escalation'] ?? false);
        $digest = array_key_exists('digest', $context)
            ? NotificationSupport::toBool($context['digest'])
            : (NotificationSupport::toBool($rule['digest'] ?? false) || ($rule['summary_strategy'] ?? null) === 'daily_digest');
        $bypassQuiet = array_key_exists('bypass_quiet_hours', $context)
            && NotificationSupport::toBool($context['bypass_quiet_hours']);
        $baseQuiet = array_key_exists('quiet_hours', $context) ? $context['quiet_hours'] : ($rule['quiet_hours'] ?? null);

        $rawChannel = array_key_exists('channel', $context) && is_string($context['channel']) && trim($context['channel']) !== ''
            ? trim($context['channel'])
            : ($rule['channel'] ?? 'inapp');
        $baseChannel = NotificationSupport::validChannel($rawChannel);

        if ($baseChannel === null) {
            return $this->buildResult($ruleNode, [], [], [], [[
                'code' => 'INVALID_CHANNEL',
                'message' => 'channel must be one of: '.implode(', ', TemplateService::CHANNELS).'.',
            ]], []);
        }

        $rawFallback = array_key_exists('fallback_channel', $context)
            ? $context['fallback_channel']
            : ($rule['fallback_channel'] ?? (is_array($rule['fallback_channels'] ?? null) ? ($rule['fallback_channels'][0] ?? null) : null));
        $baseFallback = NotificationSupport::validChannel($rawFallback);

        if ($baseFallback === $baseChannel) {
            $baseFallback = null;
        }

        $rawTemplate = array_key_exists('template_code', $context) && is_string($context['template_code']) && trim($context['template_code']) !== ''
            ? trim($context['template_code'])
            : (is_string($rule['template_code'] ?? null) && trim($rule['template_code']) !== '' ? trim($rule['template_code']) : $ruleNode);
        $templateCode = $rawTemplate !== '' ? $rawTemplate : $ruleNode;

        $hasExplicitSchedule = array_key_exists('scheduled_at', $context) && $context['scheduled_at'] !== null && $context['scheduled_at'] !== '';
        $baseScheduled = $hasExplicitSchedule
            ? NotificationSupport::parseScheduledAt($context['scheduled_at'], $tz)
            : Carbon::now($tz)->utc();

        if (! $baseScheduled instanceof Carbon) {
            return $this->buildResult($ruleNode, [], [], [], [[
                'code' => 'INVALID_SCHEDULED_AT',
                'message' => 'scheduled_at must be a valid date/time or unix timestamp.',
            ]], []);
        }

        if ($digest && ! $hasExplicitSchedule) {
            [$hour, $minute] = NotificationSupport::digestTime($catalog['settings']);
            $baseScheduled = Carbon::now($tz)->addDay()->setTime($hour, $minute, 0)->utc();
        }

        $object = NotificationSupport::objectContext($context, $nowLocal->format('Y-m-d'));
        $url = $object['url'];
        $resolved = $this->recipientResolver->resolve($tenantId, $recipients, $rule, $context);

        if ($resolved['resolved'] === []) {
            $result = $this->buildResult($ruleNode, [], [], $resolved['skipped'], [], []);
            $result['status'] = 'no_recipients';

            return $result;
        }

        $prefs = $this->preferences($tenantId, $ruleNode, $resolved['resolved']);
        $created = [];
        $deduped = [];
        $errors = [];
        $outboxIds = [];
        $pendingDispatch = [];

        foreach ($resolved['resolved'] as $recipient) {
            $type = $recipient['type'];
            $recipientId = $recipient['id'];
            $pref = $type === 'user' ? ($prefs[$recipientId] ?? null) : null;

            if ($pref instanceof NotificationPreference && ! $pref->subscribed && ! $mandatory) {
                $resolved['skipped'][] = ['type' => $type, 'id' => $recipientId, 'reason' => 'unsubscribed'];

                continue;
            }

            $channel = $baseChannel;
            $fallback = $baseFallback;

            if ($pref instanceof NotificationPreference) {
                $prefChannel = NotificationSupport::validChannel($pref->preferred_channel);
                $prefFallback = NotificationSupport::validChannel($pref->fallback_channel);

                if ($prefChannel !== null) {
                    $channel = $prefChannel;
                }

                if ($prefFallback !== null) {
                    $fallback = $prefFallback;
                }
            }

            if ($fallback === $channel) {
                $fallback = null;
            }

            $scheduled = $baseScheduled->copy();
            $quiet = $pref instanceof NotificationPreference && $pref->quiet_hours !== null ? $pref->quiet_hours : $baseQuiet;

            if (! $mandatory && ! $urgent && ! $escalation && ! $bypassQuiet && is_array($quiet) && $quiet !== []) {
                $scheduled = NotificationSupport::applyQuietHours($baseScheduled, $tz, $quiet);
            }

            $template = $this->templates->findForRender($tenantId, $templateCode, $channel)
                ?? $this->templates->findAnyEnabled($tenantId, $templateCode);

            if (! $template instanceof NotificationTemplate) {
                $errors[] = [
                    'code' => 'TEMPLATE_NOT_FOUND',
                    'recipient_type' => $type,
                    'recipient_id' => $recipientId,
                    'template_code' => $templateCode,
                    'channel' => $channel,
                    'message' => "No enabled notification template [{$templateCode}].",
                ];
                $this->logProblem('notification.template_missing', 'template_not_found', $tenantId, $ruleNode, [
                    'template_code' => $templateCode,
                    'channel' => $channel,
                ]);

                continue;
            }

            $renderVars = $vars + [
                'rule_node' => $ruleNode,
                'object_type' => $object['type'],
                'object_id' => $object['id'],
                'url' => $url ?? '',
                'link' => $url ?? '',
            ];

            try {
                $rendered = $this->renderer->render($template, $renderVars, $channel);
            } catch (NotificationRenderException $exception) {
                $variables = is_array($exception->errors['variables'] ?? null) ? $exception->errors['variables'] : [];
                $errors[] = [
                    'code' => $exception->errorCode,
                    'recipient_type' => $type,
                    'recipient_id' => $recipientId,
                    'template_code' => $templateCode,
                    'channel' => $channel,
                    'message' => $exception->getMessage(),
                    'variables' => $variables,
                ];
                $this->logProblem('notification.render_failed', $exception->errorCode, $tenantId, $ruleNode, [
                    'template_code' => $templateCode,
                    'channel' => $channel,
                    'recipient_type' => $type,
                    'recipient_id' => $recipientId,
                    'variables' => $variables,
                ]);

                continue;
            }

            $recipientKey = $type === 'user' ? (string) $recipientId : $type.'-'.$recipientId;
            $dedupeKey = NotificationSupport::dedupeKey($tenantId, $context, $ruleNode, $object['id'], $object['date_or_trigger'], $recipientKey);
            $existing = NotificationOutbox::query()->where('tenant_id', $tenantId)->where('dedupe_key', $dedupeKey)->first();

            if ($existing instanceof NotificationOutbox) {
                $deduped[] = NotificationSupport::outboxEntry($existing);

                continue;
            }

            $payload = [
                'title' => $rendered['title'],
                'body' => $rendered['body'],
                'vars' => NotificationSupport::sanitizeVars($vars),
                'url' => $url,
                'object_ref' => $object['ref'],
                'object_type' => $object['type'],
                'object_id' => $object['id'],
                'rule_node' => $ruleNode,
                'mandatory' => $mandatory,
                'urgent' => $urgent,
                'escalation' => $escalation,
                'digest' => $digest,
            ];

            $now = Carbon::now();
            $status = $channel === 'inapp' && $scheduled->lte($now) ? 'delivered' : 'pending';
            $attributes = [
                'tenant_id' => $tenantId,
                'rule_id' => $ruleNode,
                'dedupe_key' => $dedupeKey,
                'recipient_type' => $type,
                'recipient_id' => $recipientId,
                'channel' => $channel,
                'fallback_channel' => $fallback,
                'template_code' => $templateCode,
                'payload' => $payload,
                'status' => $status,
                'retry_count' => 0,
                'scheduled_at' => $scheduled,
                'sent_at' => $status === 'delivered' ? $now : null,
                'delivered_at' => $status === 'delivered' ? $now : null,
                'receipt' => $status === 'delivered' ? ['channel' => 'inapp', 'immediate' => true] : null,
            ];
            $auditAfter = [
                'rule_id' => $ruleNode,
                'dedupe_key' => $dedupeKey,
                'recipient_type' => $type,
                'recipient_id' => $recipientId,
                'channel' => $channel,
                'fallback_channel' => $fallback,
                'template_code' => $templateCode,
                'status' => $status,
                'object_type' => $object['type'],
                'object_id' => $object['id'],
                'scheduled_at' => $scheduled->toIso8601String(),
                'mandatory' => $mandatory,
                'urgent' => $urgent,
                'escalation' => $escalation,
                'digest' => $digest,
            ];

            try {
                $row = DB::transaction(function () use ($attributes, $auditAfter, $tenantId): NotificationOutbox {
                    $outbox = NotificationOutbox::create($attributes);
                    $this->logger->log(
                        action: 'notification.enqueue',
                        objectType: 'notification_outbox',
                        objectId: (string) $outbox->id,
                        after: $auditAfter,
                        overrides: ['tenant_id' => $tenantId],
                    );

                    return $outbox;
                });
            } catch (QueryException $exception) {
                if (NotificationSupport::isUniqueViolation($exception)) {
                    $existing = NotificationOutbox::query()->where('tenant_id', $tenantId)->where('dedupe_key', $dedupeKey)->first();

                    if ($existing instanceof NotificationOutbox) {
                        $deduped[] = NotificationSupport::outboxEntry($existing);

                        continue;
                    }
                }

                $errors[] = [
                    'code' => 'OUTBOX_WRITE_FAILED',
                    'recipient_type' => $type,
                    'recipient_id' => $recipientId,
                    'message' => 'Failed to enqueue notification.',
                ];
                Log::error('notification.outbox_write_failed', [
                    'tenant_id' => $tenantId,
                    'rule_node' => $ruleNode,
                    'error' => $exception::class,
                ]);

                continue;
            }

            $created[] = NotificationSupport::outboxEntry($row);
            $outboxIds[] = (int) $row->id;

            if ($row->status === 'pending' && $row->scheduled_at !== null && $row->scheduled_at->lte(Carbon::now())) {
                $pendingDispatch[] = (int) $row->id;
            }
        }

        foreach ($pendingDispatch as $id) {
            try {
                SendNotificationJob::dispatch($id)->afterCommit();
            } catch (Throwable $exception) {
                Log::error('notification.job_dispatch_failed', [
                    'outbox_id' => $id,
                    'error' => $exception::class,
                ]);
            }
        }

        $result = $this->buildResult($ruleNode, $created, $deduped, $resolved['skipped'], $errors, $outboxIds);
        Log::info('notification.enqueued', [
            'tenant_id' => $tenantId,
            'rule_node' => $ruleNode,
            'status' => $result['status'],
            'counts' => $result['counts'],
        ]);

        return $result;
    }

    /**
     * @param  list<array{type: string, id: int}>  $resolved
     * @return array<int, NotificationPreference>
     */
    private function preferences(int $tenantId, string $ruleNode, array $resolved): array
    {
        $userIds = [];

        foreach ($resolved as $recipient) {
            if ($recipient['type'] === 'user') {
                $userIds[] = $recipient['id'];
            }
        }

        if ($userIds === []) {
            return [];
        }

        $prefs = [];

        foreach (NotificationPreference::query()
            ->where('tenant_id', $tenantId)
            ->where('rule_node', $ruleNode)
            ->whereIn('user_id', $userIds)
            ->get() as $preference) {
            $prefs[(int) $preference->user_id] = $preference;
        }

        return $prefs;
    }

    /**
     * @param  array<string, mixed>  $safeContext
     */
    private function logProblem(string $action, string $reason, int $tenantId, string $ruleNode, array $safeContext): void
    {
        Log::warning($action, array_merge([
            'tenant_id' => $tenantId,
            'rule_node' => $ruleNode,
            'code' => $reason,
        ], $safeContext));

        $this->logger->error(
            action: $action,
            objectType: 'notification',
            reason: $reason,
            objectId: $ruleNode,
            after: array_merge(['rule_node' => $ruleNode], $safeContext),
            overrides: ['tenant_id' => $tenantId],
        );
    }

    /**
     * @param  list<array<string, mixed>>  $created
     * @param  list<array<string, mixed>>  $deduped
     * @param  list<array<string, mixed>>  $skipped
     * @param  list<array<string, mixed>>  $errors
     * @param  list<int>  $outboxIds
     * @return array<string, mixed>
     */
    private function buildResult(string $ruleNode, array $created, array $deduped, array $skipped, array $errors, array $outboxIds): array
    {
        $createdCount = count($created);
        $dedupedCount = count($deduped);
        $errorCount = count($errors);

        if ($createdCount === 0 && $dedupedCount === 0) {
            $status = $errorCount > 0 ? 'failed' : ($skipped !== [] ? 'skipped' : 'no_recipients');
        } elseif ($errorCount > 0) {
            $status = 'partial';
        } else {
            $status = 'ok';
        }

        return [
            'ok' => $errorCount === 0 && ($createdCount + $dedupedCount) > 0,
            'status' => $status,
            'rule_node' => $ruleNode,
            'created' => $created,
            'deduped' => $deduped,
            'skipped' => $skipped,
            'errors' => $errors,
            'counts' => [
                'created' => $createdCount,
                'deduped' => $dedupedCount,
                'skipped' => count($skipped),
                'errors' => $errorCount,
            ],
            'outbox_ids' => $outboxIds,
        ];
    }
}
