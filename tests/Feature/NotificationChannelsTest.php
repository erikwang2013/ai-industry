<?php

namespace Tests\Feature;

use App\Domain\Notification\Channels\NotificationMessage;
use App\Domain\Notification\Channels\SmsChannel;
use App\Domain\Notification\Channels\SmtpChannel;
use App\Domain\Notification\Channels\WeChatTemplateChannel;
use App\Domain\Notification\Channels\WeComWebhookChannel;
use App\Domain\Notification\NotificationChannelException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\Email;
use Tests\Support\NotificationFixtures;
use Tests\Support\RbacFixtures;
use Tests\TestCase;

class NotificationChannelsTest extends TestCase
{
    use NotificationFixtures;
    use RbacFixtures;
    use RefreshDatabase;

    /**
     * @param  callable(): mixed  $callback
     */
    private function expectChannelError(callable $callback, string $errorCode): NotificationChannelException
    {
        try {
            $callback();
        } catch (NotificationChannelException $exception) {
            $this->assertSame($errorCode, $exception->errorCode);

            return $exception;
        }

        $this->fail("Expected NotificationChannelException [{$errorCode}].");
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function message(
        string $recipientType = 'user',
        int $recipientId = 0,
        string $title = 'Alert title',
        string $body = 'Alert body',
        array $data = [],
        int $tenantId = 1,
    ): NotificationMessage {
        return new NotificationMessage(
            outboxId: 1,
            tenantId: $tenantId,
            recipientType: $recipientType,
            recipientId: $recipientId,
            ruleId: 'order.approve',
            templateCode: 'order.approve.pending',
            title: $title,
            body: $body,
            data: $data,
        );
    }

    public function test_wecom_webhook_sends_signed_text_and_sanitizes_errors(): void
    {
        config()->set('notification.channels.wecom.webhook_url', 'https://qyapi.weixin.qq.com/cgi-bin/webhook/send?key=robot-key');
        config()->set('notification.channels.wecom.secret', 'wecom-secret-123');
        config()->set('notification.channels.wecom.timeout', 5);
        Http::preventStrayRequests();
        $calls = 0;
        Http::fake([
            'https://qyapi.weixin.qq.com/*' => function () use (&$calls) {
                $calls++;

                if ($calls === 1) {
                    return Http::response(['errcode' => 0, 'errmsg' => 'ok', 'msgid' => 'msg-1']);
                }

                if ($calls === 2) {
                    return Http::response([
                        'errcode' => 40001,
                        'errmsg' => 'bad secret wecom-secret-123 at https://qyapi.weixin.qq.com/cgi-bin/webhook/send?key=robot-key',
                    ]);
                }

                return Http::response('gateway down', 502);
            },
        ]);

        $channel = $this->app->make(WeComWebhookChannel::class);
        $receipt = $channel->send($this->message());

        $this->assertSame('wecom', $receipt['channel']);
        $this->assertSame(0, $receipt['errcode']);
        $this->assertSame(200, $receipt['http_status']);
        $this->assertSame('msg-1', $receipt['msgid']);
        Http::assertSent(function (Request $request): bool {
            $this->assertSame('POST', $request->method());
            $query = [];
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $this->assertSame('robot-key', $query['key'] ?? null);
            $this->assertMatchesRegularExpression('/^\d+$/', (string) ($query['timestamp'] ?? ''));
            $expectedSign = base64_encode(hash_hmac('sha256', $query['timestamp']."\n".'wecom-secret-123', 'wecom-secret-123', true));
            $this->assertSame($expectedSign, $query['sign'] ?? null);
            $this->assertSame('text', $request->data()['msgtype'] ?? null);
            $this->assertSame('Alert title'."\n".'Alert body', $request->data()['text']['content'] ?? null);

            return true;
        });

        try {
            $channel->send($this->message());
            $this->fail('Expected rejected WeCom response to throw.');
        } catch (NotificationChannelException $exception) {
            $this->assertSame('CHANNEL_REJECTED', $exception->errorCode);
            $this->assertStringNotContainsString('wecom-secret-123', $exception->getMessage());
            $this->assertStringNotContainsString('qyapi.weixin.qq.com/cgi-bin/webhook/send?key=robot-key', $exception->getMessage());
            $this->assertStringContainsString('***', $exception->getMessage());
        }

        try {
            $channel->send($this->message());
            $this->fail('Expected HTTP 502 to throw.');
        } catch (NotificationChannelException $exception) {
            $this->assertSame('CHANNEL_HTTP_ERROR', $exception->errorCode);
            $this->assertStringContainsString('HTTP 502', $exception->getMessage());
        }
    }

    public function test_wecom_missing_configuration_is_reported(): void
    {
        config()->set('notification.channels.wecom.webhook_url', '');
        Http::preventStrayRequests();
        Http::fake();

        $this->expectException(NotificationChannelException::class);
        $this->expectExceptionMessage('WeCom webhook is not configured.');
        $this->app->make(WeComWebhookChannel::class)->send($this->message());
    }

    public function test_wechat_template_sends_and_caches_access_token(): void
    {
        config()->set('notification.channels.wechat.app_id', 'wx-app');
        config()->set('notification.channels.wechat.app_secret', 'wx-secret-999');
        config()->set('notification.channels.wechat.template_id', 'tpl-1');
        config()->set('notification.channels.wechat.api_base', 'https://api.weixin.test');
        config()->set('notification.channels.wechat.token_ttl', 7000);
        config()->set('notification.channels.wechat.timeout', 5);
        $tenant = $this->makeTenant();
        $user = $this->makeUser($tenant, ['platform_accounts' => ['wechat_openid' => 'openid-1']]);
        Http::preventStrayRequests();
        $tokenCalls = 0;
        $sendCalls = 0;
        Http::fake([
            'https://api.weixin.test/cgi-bin/token*' => function () use (&$tokenCalls) {
                $tokenCalls++;

                return Http::response(['access_token' => 'tok-A', 'expires_in' => 7200]);
            },
            'https://api.weixin.test/cgi-bin/message/template/send*' => function () use (&$sendCalls) {
                $sendCalls++;

                return Http::response(['errcode' => 0, 'errmsg' => 'ok', 'msgid' => 'wx-msg-'.$sendCalls]);
            },
        ]);

        $channel = $this->app->make(WeChatTemplateChannel::class);
        $first = $channel->send($this->message(recipientId: (int) $user->id, data: ['url' => 'https://example.test/n/1'], tenantId: (int) $tenant->id));
        $second = $channel->send($this->message(recipientId: (int) $user->id, tenantId: (int) $tenant->id));

        $this->assertSame('wechat', $first['channel']);
        $this->assertSame('wx-msg-1', $first['msgid']);
        $this->assertSame('wx-msg-2', $second['msgid']);
        $this->assertSame(1, $tokenCalls);
        $this->assertSame(2, $sendCalls);
        $this->assertSame('tok-A', Cache::get('notification:wechat:token:'.sha1('wx-app')));

        $sendPayloads = [];
        Http::assertSent(function (Request $request) use (&$sendPayloads): bool {
            if (str_contains($request->url(), '/cgi-bin/token')) {
                $this->assertSame('wx-app', $request->data()['appid'] ?? null);
                $this->assertSame('wx-secret-999', $request->data()['secret'] ?? null);

                return true;
            }

            $this->assertStringContainsString('access_token=tok-A', $request->url());
            $this->assertSame('openid-1', $request->data()['touser'] ?? null);
            $this->assertSame('tpl-1', $request->data()['template_id'] ?? null);
            $this->assertSame('Alert title', $request->data()['data']['first']['value'] ?? null);
            $this->assertSame('Alert body', $request->data()['data']['keyword2']['value'] ?? null);
            $sendPayloads[] = $request->data();

            return true;
        });
        $this->assertSame('https://example.test/n/1', $sendPayloads[0]['url'] ?? null);
        $this->assertArrayNotHasKey('url', $sendPayloads[1]);
    }

    public function test_wechat_refreshes_token_on_expired_token_and_redacts_secrets(): void
    {
        config()->set('notification.channels.wechat.app_id', 'wx-app');
        config()->set('notification.channels.wechat.app_secret', 'wx-secret-999');
        config()->set('notification.channels.wechat.template_id', 'tpl-1');
        config()->set('notification.channels.wechat.api_base', 'https://api.weixin.test');
        config()->set('notification.channels.wechat.token_ttl', 7000);
        config()->set('notification.channels.wechat.timeout', 5);
        $tenant = $this->makeTenant();
        $user = $this->makeUser($tenant, ['platform_accounts' => ['openid' => 'openid-2']]);
        Http::preventStrayRequests();
        $tokenCalls = 0;
        $sendCalls = 0;
        Http::fake([
            'https://api.weixin.test/cgi-bin/token*' => function () use (&$tokenCalls) {
                $tokenCalls++;

                return Http::response(['access_token' => 'tok-'.$tokenCalls, 'expires_in' => 7200]);
            },
            'https://api.weixin.test/cgi-bin/message/template/send*' => function (Request $request) use (&$sendCalls) {
                $sendCalls++;

                if ($sendCalls === 1) {
                    return Http::response(['errcode' => 40001, 'errmsg' => 'invalid credential for '.$request->url()]);
                }

                return Http::response(['errcode' => 0, 'msgid' => 'wx-after-refresh']);
            },
        ]);

        $channel = $this->app->make(WeChatTemplateChannel::class);
        $receipt = $channel->send($this->message(recipientId: (int) $user->id, tenantId: (int) $tenant->id));

        $this->assertSame('wx-after-refresh', $receipt['msgid']);
        $this->assertSame(2, $tokenCalls);
        $this->assertSame(2, $sendCalls);
        $this->assertSame('tok-2', Cache::get('notification:wechat:token:'.sha1('wx-app')));
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/message/template/send')
            ? str_contains($request->url(), 'access_token=tok-2')
            : true);
    }

    public function test_wechat_rejected_message_redacts_secret_and_token(): void
    {
        config()->set('notification.channels.wechat.app_id', 'wx-app');
        config()->set('notification.channels.wechat.app_secret', 'wx-secret-999');
        config()->set('notification.channels.wechat.template_id', 'tpl-1');
        config()->set('notification.channels.wechat.api_base', 'https://api.weixin.test');
        config()->set('notification.channels.wechat.token_ttl', 7000);
        config()->set('notification.channels.wechat.timeout', 5);
        $tenant = $this->makeTenant();
        $user = $this->makeUser($tenant, ['platform_accounts' => ['wechat_openid' => 'openid-1']]);
        Http::preventStrayRequests();
        Http::fake([
            'https://api.weixin.test/cgi-bin/token*' => Http::response(['access_token' => 'tok-secret-abc', 'expires_in' => 7200]),
            'https://api.weixin.test/cgi-bin/message/template/send*' => Http::response([
                'errcode' => 40002,
                'errmsg' => 'rejected secret wx-secret-999 token tok-secret-abc',
            ]),
        ]);

        $exception = $this->expectChannelError(
            fn () => $this->app->make(WeChatTemplateChannel::class)->send($this->message(recipientId: (int) $user->id, tenantId: (int) $tenant->id)),
            'CHANNEL_REJECTED',
        );
        $this->assertStringNotContainsString('wx-secret-999', $exception->getMessage());
        $this->assertStringNotContainsString('tok-secret-abc', $exception->getMessage());
        $this->assertStringContainsString('***', $exception->getMessage());
    }

    public function test_wechat_requires_configuration_openid_and_user_recipient(): void
    {
        $tenant = $this->makeTenant();
        $user = $this->makeUser($tenant);
        $channel = $this->app->make(WeChatTemplateChannel::class);

        config()->set('notification.channels.wechat.app_id', '');
        $this->expectChannelError(fn () => $channel->send($this->message(recipientId: (int) $user->id, tenantId: (int) $tenant->id)), 'CHANNEL_NOT_CONFIGURED');

        config()->set('notification.channels.wechat.app_id', 'wx-app');
        config()->set('notification.channels.wechat.app_secret', 'wx-secret-999');
        config()->set('notification.channels.wechat.template_id', 'tpl-1');
        $this->expectChannelError(fn () => $channel->send($this->message(recipientId: (int) $user->id, tenantId: (int) $tenant->id)), 'RECIPIENT_NOT_CONFIGURED');
        $this->expectChannelError(fn () => $channel->send($this->message('partner', 5, tenantId: (int) $tenant->id)), 'RECIPIENT_UNSUPPORTED');
    }

    public function test_smtp_channel_sends_raw_mail_and_handles_errors(): void
    {
        config()->set('mail.default', 'array');
        $tenant = $this->makeTenant();
        $user = $this->makeUser($tenant, ['email' => 'smtp-user@example.test']);
        $channel = $this->app->make(SmtpChannel::class);

        $receipt = $channel->send($this->message(recipientId: (int) $user->id, title: 'Order Alert', body: 'Order body', tenantId: (int) $tenant->id));
        $this->assertSame(['channel' => 'smtp', 'accepted' => true], $receipt);

        $transport = Mail::mailer('array')->getSymfonyTransport();
        $this->assertInstanceOf(ArrayTransport::class, $transport);
        $messages = $transport->messages();
        $this->assertCount(1, $messages);
        $sent = $messages->first();
        $this->assertInstanceOf(SentMessage::class, $sent);
        $email = $sent->getOriginalMessage();
        $this->assertInstanceOf(Email::class, $email);
        $this->assertSame('Order Alert', $email->getSubject());
        $this->assertSame('Order body', $email->getTextBody());
        $this->assertSame('smtp-user@example.test', $email->getTo()[0]->getAddress());

        $noEmail = $this->makeUser($tenant);
        $this->expectChannelError(fn () => $channel->send($this->message(recipientId: (int) $noEmail->id, tenantId: (int) $tenant->id)), 'RECIPIENT_NOT_CONFIGURED');
        $this->expectChannelError(fn () => $channel->send($this->message('partner', 5, tenantId: (int) $tenant->id)), 'RECIPIENT_UNSUPPORTED');

        config()->set('mail.default', 'missing-mailer');
        try {
            $channel->send($this->message(recipientId: (int) $user->id, tenantId: (int) $tenant->id));
            $this->fail('Expected broken mailer to throw.');
        } catch (NotificationChannelException $exception) {
            $this->assertSame('CHANNEL_REQUEST_FAILED', $exception->errorCode);
            $this->assertStringContainsString('SMTP delivery failed:', $exception->getMessage());
        }
    }

    public function test_sms_channel_log_and_http_drivers(): void
    {
        $tenant = $this->makeTenant();
        $user = $this->makeUser($tenant, ['mobile' => '+8613800001234']);
        $channel = $this->app->make(SmsChannel::class);

        config()->set('notification.channels.sms.driver', 'log');
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event;
        });
        $logReceipt = $channel->send($this->message(recipientId: (int) $user->id, tenantId: (int) $tenant->id));
        $this->assertSame('log', $logReceipt['driver']);
        $this->assertTrue($logReceipt['accepted']);
        $smsLog = null;
        foreach ($logged as $event) {
            if ($event->message === 'notification.sms.sent') {
                $smsLog = $event;
            }
        }
        $this->assertInstanceOf(MessageLogged::class, $smsLog);
        $this->assertSame('****1234', $smsLog->context['to'] ?? null);
        $this->assertStringNotContainsString('13800001234', (string) json_encode($smsLog->context));

        config()->set('notification.channels.sms.driver', 'http');
        config()->set('notification.channels.sms.endpoint', 'https://sms.example.test/send');
        config()->set('notification.channels.sms.api_key', 'sms-key-123');
        config()->set('notification.channels.sms.sign', 'MySign');
        config()->set('notification.channels.sms.timeout', 5);
        Http::preventStrayRequests();
        $calls = 0;
        Http::fake([
            'https://sms.example.test/send' => function () use (&$calls) {
                $calls++;

                return $calls === 1
                    ? Http::response(['message_id' => 'sms-1'])
                    : Http::response(['error' => 'down'], 503);
            },
        ]);
        $httpReceipt = $channel->send($this->message(recipientId: (int) $user->id, title: 'Alert', body: 'Body text', tenantId: (int) $tenant->id));
        $this->assertSame('sms-1', $httpReceipt['message_id']);
        $this->assertSame(200, $httpReceipt['http_status']);
        Http::assertSent(function (Request $request): bool {
            $this->assertSame('POST', $request->method());
            $this->assertSame('Bearer sms-key-123', $request->header('Authorization')[0] ?? null);
            $this->assertSame('+8613800001234', $request->data()['to'] ?? null);
            $this->assertSame('Alert Body text', $request->data()['content'] ?? null);
            $this->assertSame('MySign', $request->data()['sign'] ?? null);

            return true;
        });

        try {
            $channel->send($this->message(recipientId: (int) $user->id, tenantId: (int) $tenant->id));
            $this->fail('Expected SMS HTTP failure to throw.');
        } catch (NotificationChannelException $exception) {
            $this->assertSame('CHANNEL_HTTP_ERROR', $exception->errorCode);
            $this->assertStringContainsString('HTTP 503', $exception->getMessage());
            $this->assertStringNotContainsString('sms-key-123', $exception->getMessage());
            $this->assertStringNotContainsString('https://sms.example.test/send', $exception->getMessage());
        }
    }

    public function test_sms_channel_validation_errors(): void
    {
        $tenant = $this->makeTenant();
        $user = $this->makeUser($tenant);
        $channel = $this->app->make(SmsChannel::class);
        config()->set('notification.channels.sms.driver', 'http');

        $this->expectChannelError(fn () => $channel->send($this->message(recipientId: (int) $user->id, tenantId: (int) $tenant->id)), 'RECIPIENT_NOT_CONFIGURED');
        $this->expectChannelError(fn () => $channel->send($this->message('partner', 5, tenantId: (int) $tenant->id)), 'RECIPIENT_UNSUPPORTED');

        $withMobile = $this->makeUser($tenant, ['mobile' => '+8613900000000']);
        $this->expectChannelError(fn () => $channel->send($this->message(recipientId: (int) $withMobile->id, tenantId: (int) $tenant->id)), 'CHANNEL_NOT_CONFIGURED');

        config()->set('notification.channels.sms.endpoint', 'https://sms.example.test/send');
        config()->set('notification.channels.sms.driver', 'carrier-pigeon');
        $this->expectChannelError(fn () => $channel->send($this->message(recipientId: (int) $withMobile->id, tenantId: (int) $tenant->id)), 'CHANNEL_NOT_CONFIGURED');
    }
}
