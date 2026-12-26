<?php

namespace Tests\Support;

use App\Domain\Config\ConfigService;
use App\Domain\Notification\Channels\NotificationChannel;
use App\Domain\Notification\Channels\NotificationChannelManager;
use App\Domain\Notification\NotificationException;
use App\Domain\Notification\TemplateService;
use App\Models\NotificationPreference;
use App\Models\NotificationTemplate;
use App\Models\SysTenant;
use App\Models\SysUser;

trait NotificationFixtures
{
    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeTemplate(SysTenant $tenant, array $overrides = []): NotificationTemplate
    {
        return $this->app->make(TemplateService::class)->create($tenant->id, array_merge([
            'template_code' => 'order.approve.pending',
            'channel' => 'inapp',
            'title_template' => '{{title}}',
            'body_template' => 'Order {{order_no}} needs your attention.',
            'variables_schema' => [
                'title' => ['type' => 'string', 'required' => true],
                'order_no' => ['type' => 'string', 'required' => true],
            ],
        ], $overrides));
    }

    /**
     * @param  array<mixed>  $config
     */
    private function seedNotificationConfig(SysTenant $tenant, string $key, array $config, ?string $packId = null): void
    {
        $scope = $packId === null ? ConfigService::SCOPE_TENANT : ConfigService::SCOPE_PACK;
        $this->app->make(ConfigService::class)->set(
            $tenant->id,
            $scope,
            $packId,
            $key,
            $config,
            null,
            'notification test config',
        );
    }

    /**
     * @param  array<string, mixed>  $rule
     * @param  array<string, string|null>|list<string>  $mandatory
     * @param  array<string, mixed>  $settings
     */
    private function seedRule(SysTenant $tenant, string $ruleNode, array $rule = [], array $mandatory = [], array $settings = []): void
    {
        $this->seedNotificationConfig($tenant, 'notification.rules', [$ruleNode => $rule]);

        if ($mandatory !== []) {
            $this->seedNotificationConfig($tenant, 'notification.mandatory_nodes', $mandatory);
        }

        if ($settings !== []) {
            $this->seedNotificationConfig($tenant, 'notification.settings', $settings);
        }
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makePreference(SysTenant $tenant, SysUser $user, string $ruleNode, array $overrides = []): NotificationPreference
    {
        return NotificationPreference::create(array_merge([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'rule_node' => $ruleNode,
            'subscribed' => true,
        ], $overrides));
    }

    private function bindFakeChannel(NotificationChannel $fake): void
    {
        $inner = $this->app->make(NotificationChannelManager::class);
        $manager = new class($fake, $inner) extends NotificationChannelManager
        {
            public function __construct(
                private readonly NotificationChannel $fake,
                private readonly NotificationChannelManager $inner,
            ) {}

            public function channel(string $name): NotificationChannel
            {
                return $name === $this->fake->name() ? $this->fake : $this->inner->channel($name);
            }
        };

        $this->app->instance(NotificationChannelManager::class, $manager);
    }

    private function admin(SysTenant $tenant): SysUser
    {
        [$user] = $this->makeUserWithRole($tenant, 'system_admin');

        return $user;
    }

    private function executive(SysTenant $tenant): SysUser
    {
        [$user] = $this->makeUserWithRole($tenant, 'executive');

        return $user;
    }

    private function operator(SysTenant $tenant): SysUser
    {
        [$user] = $this->makeUserWithRole($tenant, 'operator');

        return $user;
    }

    /**
     * @param  callable(): mixed  $callback
     */
    private function expectNotificationError(callable $callback, string $errorCode, int $status = 422): NotificationException
    {
        try {
            $callback();
        } catch (NotificationException $exception) {
            $this->assertSame($errorCode, $exception->errorCode);
            $this->assertSame($status, $exception->httpStatus);

            return $exception;
        }

        $this->fail("Expected NotificationException [{$errorCode}].");
    }

    /**
     * Authenticate each simulated request with a fresh Sanctum token and guard state.
     */
    private function asUser(SysUser $user): self
    {
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('notification-test')->plainTextToken);
    }
}
