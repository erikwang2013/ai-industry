<?php

namespace App\Http\Controllers\Api\V1\Notification;

use App\Domain\Audit\OperationLogger;
use App\Domain\Auth\Rbac\PermissionService;
use App\Domain\Notification\NotificationException;
use App\Domain\Notification\NotificationService;
use App\Domain\Notification\NotificationSupport;
use App\Domain\Notification\TemplateRenderer;
use App\Domain\Notification\TemplateService;
use App\Http\Controllers\Api\V1\Notification\Concerns\ResolvesApiActor;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Notification\StoreNotificationTemplateRequest;
use App\Http\Requests\Api\V1\Notification\TestNotificationTemplateRequest;
use App\Http\Requests\Api\V1\Notification\UpdateNotificationTemplateRequest;
use App\Http\Responses\ApiResponse;
use App\Models\NotificationTemplate;
use erikwang2013\apidoc\annotation as Apidoc;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

#[Apidoc\Title('Notification Template Administration')]
#[Apidoc\Group('Notifications')]
class AdminNotificationTemplateController extends Controller
{
    use ResolvesApiActor;

    public function __construct(
        private readonly TemplateService $templates,
        private readonly NotificationService $notifications,
        private readonly PermissionService $permissions,
        private readonly OperationLogger $logger,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->permissions->authorize($user, 'admin:notification:read', 'notification');
        $tenantId = $this->tenantId($request, $user);

        /** @var array<string, mixed> $validated */
        $validated = $request->validate([
            'template_code' => ['sometimes', 'nullable', 'string', 'max:64'],
            'channel' => ['sometimes', 'nullable', 'string', 'in:inapp,wecom,wechat,smtp,sms'],
            'enabled' => ['sometimes', 'nullable', 'boolean'],
            'pack_id' => ['sometimes', 'nullable', 'string', 'max:32'],
        ]);

        $filters = [];

        foreach (['template_code', 'channel', 'pack_id'] as $key) {
            if (isset($validated[$key]) && is_string($validated[$key]) && $validated[$key] !== '') {
                $filters[$key] = $validated[$key];
            }
        }

        if (isset($validated['enabled'])) {
            $filters['enabled'] = NotificationSupport::toBool($validated['enabled']);
        }

        $items = array_map(
            fn (NotificationTemplate $template): array => $this->present($template),
            $this->templates->list($tenantId, $filters),
        );

        return ApiResponse::success($request, ['items' => $items, 'total' => count($items)]);
    }

    public function store(StoreNotificationTemplateRequest $request): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->permissions->authorize($user, 'admin:notification:write', 'notification');
        $tenantId = $this->tenantId($request, $user);

        /** @var array<string, mixed> $input */
        $input = $request->validated();
        $template = $this->templates->create($tenantId, $input, (int) $user->id);

        return ApiResponse::success($request, $this->present($template), 201);
    }

    public function update(UpdateNotificationTemplateRequest $request, string $code): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->permissions->authorize($user, 'admin:notification:write', 'notification');
        $tenantId = $this->tenantId($request, $user);

        /** @var array<string, mixed> $input */
        $input = $request->validated();
        $template = $this->templates->update($tenantId, $code, $input, (int) $user->id);

        return ApiResponse::success($request, $this->present($template));
    }

    public function test(TestNotificationTemplateRequest $request, string $code): JsonResponse
    {
        $user = $this->authenticatedUser();
        $this->permissions->authorize($user, 'admin:notification:write', 'notification');
        $tenantId = $this->tenantId($request, $user);

        $latest = $this->templates->find($tenantId, $code);

        if (! $latest instanceof NotificationTemplate) {
            throw new NotificationException('TEMPLATE_NOT_FOUND', "Notification template [{$code}] not found.", 404);
        }

        $enabled = $this->templates->findAnyEnabled($tenantId, $code);

        if (! $enabled instanceof NotificationTemplate) {
            throw new NotificationException('TEMPLATE_DISABLED', "Notification template [{$code}] is disabled.", 422);
        }

        $channels = ['inapp'];
        $requestedChannel = $request->validated('channel');

        if (is_string($requestedChannel) && $requestedChannel !== 'inapp') {
            $channels[] = $requestedChannel;
        }

        $vars = $this->sampleVars($enabled, $code);
        $provided = $request->validated('vars');

        if (is_array($provided)) {
            foreach ($provided as $name => $value) {
                if (is_string($name)) {
                    $vars[$name] = $value;
                }
            }
        }

        $notifications = [];
        $outboxIds = [];
        $errors = [];

        foreach ($channels as $channel) {
            $result = $this->notifications->notify(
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

            foreach ($result['created'] ?? [] as $entry) {
                if (is_array($entry)) {
                    $notifications[] = $entry;
                }
            }

            foreach ($result['outbox_ids'] ?? [] as $id) {
                $outboxIds[] = (int) $id;
            }

            foreach ($result['errors'] ?? [] as $error) {
                if (is_array($error)) {
                    $errors[] = $error;
                }
            }
        }

        if ($notifications === []) {
            $notifyErrors = array_map(
                static function (array $error): string {
                    $code = is_string($error['code'] ?? null) ? $error['code'] : 'ERROR';
                    $message = is_string($error['message'] ?? null) ? $error['message'] : '';

                    return trim($code.': '.$message, ': ');
                },
                $errors,
            );

            throw new NotificationException('TEST_SEND_FAILED', 'Test notification could not be enqueued.', 422, [
                'notify' => $notifyErrors,
            ]);
        }

        $this->logger->log(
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

        return ApiResponse::success($request, [
            'template_code' => $code,
            'channels' => $channels,
            'notifications' => $notifications,
            'outbox_ids' => $outboxIds,
            'errors' => $errors,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(NotificationTemplate $template): array
    {
        return [
            'id' => (int) $template->id,
            'template_code' => $template->template_code,
            'pack_id' => $template->pack_id,
            'channel' => $template->channel,
            'title_template' => $template->title_template,
            'body_template' => $template->body_template,
            'variables_schema' => $template->variables_schema,
            'version' => (int) $template->version,
            'enabled' => (bool) $template->enabled,
            'created_at' => $template->created_at->toIso8601String(),
            'updated_at' => $template->updated_at->toIso8601String(),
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

        $placeholders = array_unique(array_merge(
            TemplateRenderer::placeholders((string) $template->title_template),
            TemplateRenderer::placeholders((string) $template->body_template),
        ));

        foreach ($placeholders as $name) {
            if (! array_key_exists($name, $vars)) {
                $vars[$name] = $this->sampleValue('string', $code, $name);
            }
        }

        return $vars;
    }

    private function sampleValue(string $type, string $code, string $name): mixed
    {
        if (in_array($name, ['url', 'link'], true)) {
            return 'https://example.test/notifications/'.$code;
        }

        return match ($type) {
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
}
