<?php

namespace App\Filament\Pages;

use App\Domain\Audit\OperationLogger;
use App\Domain\Notification\NotificationException;
use App\Domain\Notification\NotificationService;
use App\Domain\Notification\TemplateRenderer;
use App\Domain\Notification\TemplateService;
use App\Filament\Support\AdminPage;
use App\Models\NotificationTemplate;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Str;
use Livewire\Attributes\Url;
use Throwable;

/**
 * B8 notification templates: list/create/edit/version/toggle/test-send reusing
 * TemplateService and NotificationService for validation, audit and redaction.
 */
class NotificationTemplateAdmin extends AdminPage
{
    protected string $view = 'filament.pages.notification-template-admin';

    protected static ?string $slug = 'notification-templates';

    public function getTitle(): string|Htmlable
    {
        return __('Notification Templates');
    }

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('Notification Templates');
    }

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-bell-alert';

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return __('System Configuration');
    }

    protected static ?int $navigationSort = 5;

    protected static string $requiredPermission = 'admin:notification:read';

    protected static string $permissionResource = 'notification';

    #[Url]
    public string $filterCode = '';

    #[Url]
    public string $filterChannel = '';

    #[Url]
    public string $filterEnabled = '';

    public string $filterPackId = '';

    public int $editingId = 0;

    public string $formCode = '';

    public string $formChannel = 'inapp';

    public string $formTitle = '';

    public string $formBody = '';

    public string $formSchema = '{}';

    public string $formPackId = '';

    public bool $formEnabled = true;

    public string $testCode = '';

    public string $testChannel = 'inapp';

    public string $testVars = '{}';

    /** @var array<string, mixed>|null */
    public ?array $testResult = null;

    /** @var array<string, list<string>> */
    public array $formErrors = [];

    public function resetFilters(): void
    {
        $this->clearMessages();
        $this->filterCode = '';
        $this->filterChannel = '';
        $this->filterEnabled = '';
        $this->filterPackId = '';
    }

    public function newTemplate(): void
    {
        $this->clearMessages();
        $this->resetForm();
        $this->notice = __('Switched to adding a notification template.');
    }

    public function edit(int $id): void
    {
        $this->clearMessages();
        $this->formErrors = [];
        $row = NotificationTemplate::query()
            ->where('tenant_id', $this->currentTenantId())
            ->whereKey($id)
            ->first();

        if (! $row instanceof NotificationTemplate) {
            $this->fail(__('Notification template not found.'));

            return;
        }

        $this->editingId = (int) $row->id;
        $this->formCode = $row->template_code;
        $this->formChannel = $row->channel;
        $this->formTitle = $row->title_template;
        $this->formBody = $row->body_template;
        $this->formSchema = json_encode($row->variables_schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) ?: '{}';
        $this->formPackId = (string) ($row->pack_id ?? '');
        $this->formEnabled = (bool) $row->enabled;
        $this->testCode = $row->template_code;
        $this->testChannel = $row->channel !== 'inapp' ? $row->channel : 'inapp';
    }

    public function save(): void
    {
        $this->clearMessages();
        $this->formErrors = [];

        if (! $this->ensurePermission('admin:notification:write', 'notification')) {
            return;
        }

        [$schema, $error] = $this->parseJsonObject($this->formSchema, __('Variable Definitions'));

        if ($error !== null) {
            $this->formErrors = ['variables_schema' => [$error]];
            $this->fail($error);

            return;
        }

        $tenantId = $this->currentTenantId();
        $userId = (int) $this->user()->id;
        $packId = trim($this->formPackId);
        $service = app(TemplateService::class);
        $payload = [
            'title_template' => $this->formTitle,
            'body_template' => $this->formBody,
            'variables_schema' => $schema,
            'pack_id' => $packId === '' ? null : $packId,
            'enabled' => $this->formEnabled,
        ];

        try {
            if ($this->editingId > 0) {
                $existing = NotificationTemplate::query()
                    ->where('tenant_id', $tenantId)
                    ->whereKey($this->editingId)
                    ->first();

                if (! $existing instanceof NotificationTemplate) {
                    $this->fail(__('Notification template not found.'));

                    return;
                }

                $template = $service->update($tenantId, $existing->template_code, $payload + [
                    'channel' => $existing->channel,
                ], $userId);
            } else {
                $template = $service->create($tenantId, $payload + [
                    'template_code' => trim($this->formCode),
                    'channel' => $this->formChannel,
                ], $userId);
            }
        } catch (NotificationException $exception) {
            $this->formErrors = $exception->errors;
            $message = $exception->errors !== [] ? $this->firstError($exception->errors) : $exception->getMessage();
            $this->fail($message);

            return;
        } catch (Throwable) {
            $this->fail(__('Failed to save notification template.'));

            return;
        }

        $this->notify(__('Notification template saved: ').$template->template_code.' v'.$template->version);
        $this->resetForm();
    }

    public function toggle(int $id): void
    {
        $this->clearMessages();
        $this->formErrors = [];

        if (! $this->ensurePermission('admin:notification:write', 'notification')) {
            return;
        }

        $tenantId = $this->currentTenantId();
        $row = NotificationTemplate::query()
            ->where('tenant_id', $tenantId)
            ->whereKey($id)
            ->first();

        if (! $row instanceof NotificationTemplate) {
            $this->fail(__('Notification template not found.'));

            return;
        }

        try {
            $updated = app(TemplateService::class)->setEnabled(
                $tenantId,
                $row->template_code,
                ! $row->enabled,
                $row->channel,
                (int) $this->user()->id,
            );
        } catch (NotificationException $exception) {
            $this->fail($exception->getMessage());

            return;
        }

        $this->notify($updated->enabled ? __('Notification template enabled.') : __('Notification template disabled.'));
    }

    public function sendTest(string $code = ''): void
    {
        if ($code !== '') {
            $this->testCode = $code;
        }

        $this->clearMessages();
        $this->formErrors = [];
        $this->testResult = null;

        if (! $this->ensurePermission('admin:notification:write', 'notification')) {
            return;
        }

        $code = trim($this->testCode);

        if ($code === '') {
            $this->fail(__('Please enter a template code.'));

            return;
        }

        if (! in_array($this->testChannel, TemplateService::CHANNELS, true)) {
            $this->formErrors = ['channel' => [__('Invalid test channel.')]];
            $this->fail(__('Invalid test channel.'));

            return;
        }

        [$provided, $error] = $this->parseJsonObject($this->testVars, __('Test Variables'));

        if ($error !== null) {
            $this->formErrors = ['vars' => [$error]];
            $this->fail($error);

            return;
        }

        $tenantId = $this->currentTenantId();
        $user = $this->user();
        $templates = app(TemplateService::class);
        $latest = $templates->find($tenantId, $code);

        if (! $latest instanceof NotificationTemplate) {
            $this->fail("Notification template [{$code}] not found.");

            return;
        }

        $enabled = $templates->findAnyEnabled($tenantId, $code);

        if (! $enabled instanceof NotificationTemplate) {
            $this->fail("Notification template [{$code}] is disabled.");

            return;
        }

        $channels = ['inapp'];

        if ($this->testChannel !== 'inapp') {
            $channels[] = $this->testChannel;
        }

        $vars = $this->sampleVars($enabled, $code);

        foreach ($provided as $name => $value) {
            $vars[$name] = $value;
        }

        $notifications = [];
        $outboxIds = [];
        $errors = [];
        $notificationService = app(NotificationService::class);

        foreach ($channels as $channel) {
            $result = $notificationService->notify(
                $tenantId,
                'admin.test',
                [['type' => 'user', 'id' => (int) $user->id]],
                $vars,
                [
                    'template_code' => $code,
                    'channel' => $channel,
                    'mandatory' => true,
                    'urgent' => true,
                    'bypass_quiet_hours' => true,
                    'dedupe_key' => 'admin.test:'.$code.':'.$channel.':'.Str::uuid()->toString(),
                    'object_ref' => ['type' => 'notification_template', 'code' => $code],
                    'object_type' => 'notification_template',
                    'object_id' => $code,
                ],
            );

            $notifications = array_merge($notifications, array_values(array_filter($result['created'] ?? [], 'is_array')));
            $errors = array_merge($errors, array_values(array_filter($result['errors'] ?? [], 'is_array')));

            foreach ($result['outbox_ids'] ?? [] as $id) {
                $outboxIds[] = (int) $id;
            }
        }

        if ($notifications === []) {
            $notifyErrors = array_map(
                static fn (array $error): string => trim((string) ($error['code'] ?? 'ERROR').': '.(string) ($error['message'] ?? ''), ': '),
                $errors,
            );
            $this->fail(__('Failed to send test notification: ').($notifyErrors !== [] ? implode('; ', $notifyErrors) : __('No notification record generated.')));

            return;
        }

        app(OperationLogger::class)->log(
            action: 'notification_template.test',
            objectType: 'notification_template',
            objectId: $code,
            after: [
                'template_code' => $code,
                'channels' => $channels,
                'outbox_ids' => $outboxIds,
                'variable_keys' => array_keys($vars),
            ],
            overrides: [
                'tenant_id' => $tenantId,
                'actor_type' => 'human',
                'actor_id' => (int) $user->id,
            ],
        );

        $this->testResult = [
            'template_code' => $code,
            'channels' => $channels,
            'notifications' => $notifications,
            'outbox_ids' => $outboxIds,
            'errors' => $errors,
        ];
        $this->notify(__('Test notification sent: ').implode(', ', $channels).__(', total ').count($outboxIds).__(' outbox records.'));
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $tenantId = $this->currentTenantId();
        $filters = [];
        $code = trim($this->filterCode);

        if ($code !== '') {
            $filters['template_code'] = $code;
        }

        if (in_array($this->filterChannel, TemplateService::CHANNELS, true)) {
            $filters['channel'] = $this->filterChannel;
        }

        if ($this->filterEnabled === '1' || $this->filterEnabled === '0') {
            $filters['enabled'] = $this->filterEnabled === '1';
        }

        $packId = trim($this->filterPackId);

        if ($packId !== '') {
            $filters['pack_id'] = $packId;
        }

        $rows = [];
        $loadError = null;

        try {
            foreach (app(TemplateService::class)->list($tenantId, $filters) as $row) {
                $rows[] = [
                    'id' => (int) $row->id,
                    'template_code' => $row->template_code,
                    'pack_id' => $row->pack_id,
                    'channel' => $row->channel,
                    'title_template' => $row->title_template,
                    'body_template' => $row->body_template,
                    'version' => (int) $row->version,
                    'enabled' => (bool) $row->enabled,
                    'updated_at' => $row->updated_at->format('Y-m-d H:i:s'),
                ];
            }
        } catch (Throwable) {
            $loadError = __('Failed to load notification templates.');
        }

        return [
            'rows' => $rows,
            'loadError' => $loadError,
            'canWrite' => $this->ctx()->can('admin:notification:write', 'notification'),
            'channels' => TemplateService::CHANNELS,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function sampleVars(NotificationTemplate $template, string $code): array
    {
        $vars = [];
        $schema = $template->variables_schema;

        foreach ($schema as $name => $definition) {
            if (! is_string($name) || ! is_array($definition)) {
                continue;
            }

            $vars[$name] = array_key_exists('default', $definition)
                ? $definition['default']
                : $this->sampleValue(is_string($definition['type'] ?? null) ? $definition['type'] : 'string', $code, $name);
        }

        $titlePlaceholders = TemplateRenderer::placeholders((string) $template->title_template);
        $placeholders = array_unique(array_merge($titlePlaceholders, TemplateRenderer::placeholders((string) $template->body_template)));

        foreach ($placeholders as $name) {
            if (! array_key_exists($name, $vars)) {
                $vars[$name] = $this->sampleValue('string', $code, $name);
            }
        }

        return $vars;
    }

    private function sampleValue(string $type, string $code, string $name): mixed
    {
        return match (in_array($name, ['url', 'link'], true) ? 'url' : $type) {
            'integer', 'int' => 1,
            'number', 'decimal' => 1,
            'boolean', 'bool' => true,
            'date' => '2026-01-01',
            'datetime' => '2026-01-01 10:00:00',
            'url' => 'https://example.test/notifications/'.$code,
            'text' => 'Test notification body.',
            default => 'Test',
        };
    }

    private function resetForm(): void
    {
        $this->editingId = 0;
        $this->formCode = '';
        $this->formChannel = 'inapp';
        $this->formTitle = '';
        $this->formBody = '';
        $this->formSchema = '{}';
        $this->formPackId = '';
        $this->formEnabled = true;
        $this->formErrors = [];
    }

    /**
     * @return array{0: array<string, mixed>, 1: string|null}
     */
    private function parseJsonObject(string $raw, string $label): array
    {
        $raw = trim($raw);
        $decoded = json_decode($raw === '' ? '{}' : $raw, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            return [[], $label.__('Must be a valid JSON object.')];
        }

        if (! is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            return [[], $label.__('Must be a JSON object (keys are variable names).')];
        }

        return [$decoded, null];
    }
}
