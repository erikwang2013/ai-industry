<?php

namespace App\Domain\Notification;

use App\Domain\Audit\OperationLogger;
use App\Models\NotificationTemplate;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * B8 notification template management: per-tenant CRUD, channel/version
 * uniqueness handling (content edits create the next version and disable the
 * previous one; enable/disable flips the latest row in place) and B12 audits.
 */
class TemplateService
{
    public const CHANNELS = ['inapp', 'wecom', 'wechat', 'smtp', 'sms'];

    public const VARIABLE_TYPES = [
        'string', 'text', 'integer', 'int', 'number', 'decimal',
        'boolean', 'bool', 'date', 'datetime', 'url',
    ];

    public function __construct(
        private readonly OperationLogger $logger,
        private readonly TemplateValidator $validator,
    ) {}

    /**
     * @param  array{template_code?: string, channel?: string, enabled?: bool, pack_id?: string}  $filters
     * @return list<NotificationTemplate>
     */
    public function list(int $tenantId, array $filters = []): array
    {
        $query = NotificationTemplate::query()->where('tenant_id', $tenantId);

        if (isset($filters['template_code']) && $filters['template_code'] !== '') {
            $query->where('template_code', $filters['template_code']);
        }

        if (isset($filters['channel']) && $filters['channel'] !== '') {
            $query->where('channel', $filters['channel']);
        }

        if (array_key_exists('enabled', $filters)) {
            $query->where('enabled', (bool) $filters['enabled']);
        }

        if (isset($filters['pack_id']) && $filters['pack_id'] !== '') {
            $query->where('pack_id', $filters['pack_id']);
        }

        $rows = $query->orderBy('template_code')
            ->orderBy('channel')
            ->orderByDesc('version')
            ->orderByDesc('id')
            ->get();

        return array_values($rows->all());
    }

    public function find(int $tenantId, string $code, ?string $channel = null): ?NotificationTemplate
    {
        $query = NotificationTemplate::query()
            ->where('tenant_id', $tenantId)
            ->where('template_code', $code);

        if ($channel !== null) {
            $query->where('channel', $channel);
        }

        return $query->orderByDesc('version')->orderByDesc('id')->first();
    }

    public function findForRender(int $tenantId, string $code, string $channel): ?NotificationTemplate
    {
        return NotificationTemplate::query()
            ->where('tenant_id', $tenantId)
            ->where('template_code', $code)
            ->where('channel', $channel)
            ->where('enabled', true)
            ->orderByDesc('version')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Latest enabled version of a code on any channel; used as content source
     * for fallback channels and admin test sends that have no channel template.
     */
    public function findAnyEnabled(int $tenantId, string $code): ?NotificationTemplate
    {
        return NotificationTemplate::query()
            ->where('tenant_id', $tenantId)
            ->where('template_code', $code)
            ->where('enabled', true)
            ->orderByDesc('updated_at')
            ->orderByDesc('version')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws NotificationException
     */
    public function create(int $tenantId, array $data, ?int $actorId = null): NotificationTemplate
    {
        $normalized = $this->validator->validate($data, true);

        if (! isset($normalized['template_code']) || ! isset($normalized['channel'])) {
            throw new NotificationException('VALIDATION_FAILED', 'Template validation failed.', 422, [
                'template_code' => ['template_code and channel are required.'],
            ]);
        }

        $code = (string) $normalized['template_code'];
        $channel = (string) $normalized['channel'];

        return DB::transaction(function () use ($tenantId, $code, $channel, $normalized, $actorId): NotificationTemplate {
            $maxVersion = (int) NotificationTemplate::query()
                ->where('tenant_id', $tenantId)
                ->where('template_code', $code)
                ->where('channel', $channel)
                ->max('version');

            $template = NotificationTemplate::create([
                'tenant_id' => $tenantId,
                'template_code' => $code,
                'pack_id' => $normalized['pack_id'] ?? null,
                'channel' => $channel,
                'title_template' => $normalized['title_template'],
                'body_template' => $normalized['body_template'],
                'variables_schema' => $normalized['variables_schema'],
                'version' => $maxVersion + 1,
                'enabled' => $normalized['enabled'] ?? true,
            ]);

            $this->audit($tenantId, $actorId, 'notification_template.create', $template, null);

            return $template;
        });
    }

    /**
     * Update template content (creates the next version and disables the
     * previous one) or toggle `enabled` in place when only `enabled` is given.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws NotificationException
     */
    public function update(int $tenantId, string $code, array $data, ?int $actorId = null): NotificationTemplate
    {
        $channel = $this->resolveChannel($tenantId, $code, $data);
        $contentKeys = array_values(array_intersect(array_keys($data), ['title_template', 'body_template', 'variables_schema', 'pack_id']));
        $hasEnabled = array_key_exists('enabled', $data);

        if ($contentKeys === [] && ! $hasEnabled) {
            throw new NotificationException('VALIDATION_FAILED', 'No updatable fields were provided.', 422, [
                'body' => ['Provide title_template, body_template, variables_schema, enabled or pack_id.'],
            ]);
        }

        $latest = $this->latestFor($tenantId, $code, $channel);

        if (! $latest instanceof NotificationTemplate) {
            throw new NotificationException('NOT_FOUND', 'Notification template not found.', 404);
        }

        if ($contentKeys === []) {
            return $this->setEnabled($tenantId, $code, (bool) $data['enabled'], $channel, $actorId);
        }

        $merged = [
            'template_code' => $code,
            'channel' => $channel,
            'title_template' => $data['title_template'] ?? $latest->title_template,
            'body_template' => $data['body_template'] ?? $latest->body_template,
            'variables_schema' => array_key_exists('variables_schema', $data) ? $data['variables_schema'] : $latest->variables_schema,
            'pack_id' => array_key_exists('pack_id', $data) ? $data['pack_id'] : $latest->pack_id,
            'enabled' => $hasEnabled ? (bool) $data['enabled'] : $latest->enabled,
        ];

        $validated = $this->validator->validate($merged, false);
        $before = $this->snapshot($latest);

        return DB::transaction(function () use ($tenantId, $latest, $validated, $before, $actorId): NotificationTemplate {
            NotificationTemplate::query()
                ->whereKey($latest->id)
                ->update(['enabled' => false, 'updated_at' => Carbon::now()]);

            $next = NotificationTemplate::create([
                'tenant_id' => $tenantId,
                'template_code' => $validated['template_code'] ?? $latest->template_code,
                'pack_id' => $validated['pack_id'] ?? null,
                'channel' => $validated['channel'] ?? $latest->channel,
                'title_template' => $validated['title_template'],
                'body_template' => $validated['body_template'],
                'variables_schema' => $validated['variables_schema'],
                'version' => $latest->version + 1,
                'enabled' => $validated['enabled'] ?? true,
            ]);

            $this->audit($tenantId, $actorId, 'notification_template.update', $next, $before);

            return $next;
        });
    }

    /**
     * Flip enabled on the latest version in place.
     *
     * @throws NotificationException
     */
    public function setEnabled(int $tenantId, string $code, bool $enabled, ?string $channel = null, ?int $actorId = null): NotificationTemplate
    {
        $channel = $this->resolveChannel($tenantId, $code, $channel === null ? [] : ['channel' => $channel]);
        $latest = $this->latestFor($tenantId, $code, $channel);

        if (! $latest instanceof NotificationTemplate) {
            throw new NotificationException('NOT_FOUND', 'Notification template not found.', 404);
        }

        if ($latest->enabled === $enabled) {
            return $latest;
        }

        $before = $this->snapshot($latest);

        return DB::transaction(function () use ($tenantId, $latest, $enabled, $before, $actorId): NotificationTemplate {
            $latest->enabled = $enabled;
            $latest->save();

            $this->audit(
                $tenantId,
                $actorId,
                $enabled ? 'notification_template.enable' : 'notification_template.disable',
                $latest,
                $before,
            );

            return $latest;
        });
    }

    /**
     * Remove all versions of a template code (optionally restricted to a channel).
     *
     * @throws NotificationException
     */
    public function delete(int $tenantId, string $code, ?string $channel = null, ?int $actorId = null): int
    {
        $query = NotificationTemplate::query()
            ->where('tenant_id', $tenantId)
            ->where('template_code', $code);

        if ($channel !== null) {
            $query->where('channel', $channel);
        }

        $rows = array_values($query->get()->all());

        if ($rows === []) {
            throw new NotificationException('NOT_FOUND', 'Notification template not found.', 404);
        }

        return DB::transaction(function () use ($rows, $tenantId, $actorId, $code): int {
            foreach ($rows as $row) {
                $before = $this->snapshot($row);
                $row->delete();
                $this->audit($tenantId, $actorId, 'notification_template.delete', $row, $before, $code);
            }

            return count($rows);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws NotificationException
     */
    private function resolveChannel(int $tenantId, string $code, array $data): string
    {
        if (array_key_exists('channel', $data) && $data['channel'] !== null && $data['channel'] !== '') {
            if (! is_string($data['channel']) || ! in_array($data['channel'], self::CHANNELS, true)) {
                throw new NotificationException('VALIDATION_FAILED', 'Template validation failed.', 422, [
                    'channel' => ['channel must be one of: '.implode(', ', self::CHANNELS).'.'],
                ]);
            }

            return $data['channel'];
        }

        $channels = NotificationTemplate::query()
            ->where('tenant_id', $tenantId)
            ->where('template_code', $code)
            ->distinct()
            ->pluck('channel')
            ->map(static fn (mixed $value): string => (string) $value)
            ->all();

        if ($channels === []) {
            throw new NotificationException('NOT_FOUND', 'Notification template not found.', 404);
        }

        if (count($channels) > 1) {
            throw new NotificationException('VALIDATION_FAILED', 'Template validation failed.', 422, [
                'channel' => ['channel is required when the template code exists on multiple channels.'],
            ]);
        }

        return $channels[0];
    }

    private function latestFor(int $tenantId, string $code, string $channel): ?NotificationTemplate
    {
        return NotificationTemplate::query()
            ->where('tenant_id', $tenantId)
            ->where('template_code', $code)
            ->where('channel', $channel)
            ->orderByDesc('version')
            ->orderByDesc('id')
            ->lockForUpdate()
            ->first();
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(NotificationTemplate $template): array
    {
        return [
            'id' => $template->id,
            'template_code' => $template->template_code,
            'pack_id' => $template->pack_id,
            'channel' => $template->channel,
            'title_template' => $template->title_template,
            'body_template' => $template->body_template,
            'variables_schema' => $template->variables_schema,
            'version' => $template->version,
            'enabled' => $template->enabled,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $before
     */
    private function audit(
        int $tenantId,
        ?int $actorId,
        string $action,
        NotificationTemplate $template,
        ?array $before,
        ?string $objectId = null,
    ): void {
        $overrides = ['tenant_id' => $tenantId];

        if ($actorId !== null) {
            $overrides['actor_type'] = 'human';
            $overrides['actor_id'] = $actorId;
        }

        $this->logger->log(
            action: $action,
            objectType: 'notification_template',
            objectId: $objectId ?? (string) $template->id,
            before: $before,
            after: $this->snapshot($template),
            overrides: $overrides,
        );
    }
}
