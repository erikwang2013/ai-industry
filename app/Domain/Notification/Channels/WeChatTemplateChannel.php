<?php

namespace App\Domain\Notification\Channels;

use App\Domain\Notification\NotificationChannelException;
use App\Models\SysUser;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * WeChat Official Account template message adapter. Access tokens are cached
 * per app id and refreshed once when WeChat reports an invalid token.
 */
class WeChatTemplateChannel implements NotificationChannel
{
    public function name(): string
    {
        return 'wechat';
    }

    public function send(NotificationMessage $message): array
    {
        if ($message->recipientType !== 'user') {
            throw new NotificationChannelException('wechat', 'WeChat channel only supports user recipients.', 'RECIPIENT_UNSUPPORTED');
        }

        $appId = $this->configString('app_id');
        $appSecret = $this->configString('app_secret');
        $templateId = $this->configString('template_id');
        $apiBase = rtrim($this->configString('api_base') ?: 'https://api.weixin.qq.com', '/');
        $timeout = max(1, (int) config('notification.channels.wechat.timeout', 5));

        if ($appId === '' || $appSecret === '' || $templateId === '') {
            throw new NotificationChannelException('wechat', 'WeChat channel is not configured.', 'CHANNEL_NOT_CONFIGURED');
        }

        $openid = $this->resolveOpenid($message);

        if ($openid === '') {
            throw new NotificationChannelException('wechat', 'Recipient has no WeChat openid.', 'RECIPIENT_NOT_CONFIGURED');
        }

        $secrets = [$appSecret];
        $token = $this->cachedToken($appId);

        if ($token === null) {
            $token = $this->fetchToken($apiBase, $appId, $appSecret, $timeout, $secrets);
        }

        $secrets[] = $token;
        $json = $this->postTemplate($apiBase, $token, $timeout, $message, $openid, $templateId, $secrets);
        $errcode = $json['errcode'] ?? 0;

        if ($errcode === 40001 || $errcode === 42001 || $errcode === '40001' || $errcode === '42001') {
            Cache::forget($this->cacheKey($appId));
            $token = $this->fetchToken($apiBase, $appId, $appSecret, $timeout, $secrets);
            $secrets[] = $token;
            $json = $this->postTemplate($apiBase, $token, $timeout, $message, $openid, $templateId, $secrets);
            $errcode = $json['errcode'] ?? 0;
        }

        if ($errcode !== 0 && $errcode !== '0') {
            $errmsg = is_string($json['errmsg'] ?? null) ? $json['errmsg'] : '';

            throw new NotificationChannelException(
                'wechat',
                NotificationChannelException::sanitize(
                    "WeChat template message rejected (errcode {$errcode}): {$errmsg}",
                    $secrets,
                ),
                'CHANNEL_REJECTED',
            );
        }

        return [
            'channel' => 'wechat',
            'errcode' => 0,
            'msgid' => $json['msgid'] ?? null,
        ];
    }

    private function resolveOpenid(NotificationMessage $message): string
    {
        try {
            $user = SysUser::query()
                ->where('id', $message->recipientId)
                ->where('tenant_id', $message->tenantId)
                ->first();
        } catch (Throwable) {
            return '';
        }

        if (! $user instanceof SysUser || ! is_array($user->platform_accounts)) {
            return '';
        }

        $accounts = $user->platform_accounts;

        foreach (['wechat_openid', 'openid', 'wechat'] as $key) {
            if (is_string($accounts[$key] ?? null) && trim($accounts[$key]) !== '') {
                return trim($accounts[$key]);
            }
        }

        return '';
    }

    private function cachedToken(string $appId): ?string
    {
        $cached = Cache::get($this->cacheKey($appId));

        return is_string($cached) && $cached !== '' ? $cached : null;
    }

    /**
     * @param  list<string>  $secrets
     */
    private function fetchToken(string $apiBase, string $appId, string $appSecret, int $timeout, array &$secrets): string
    {
        try {
            $response = Http::timeout($timeout)->acceptJson()->get($apiBase.'/cgi-bin/token', [
                'grant_type' => 'client_credential',
                'appid' => $appId,
                'secret' => $appSecret,
            ]);
        } catch (Throwable $exception) {
            throw new NotificationChannelException(
                'wechat',
                NotificationChannelException::sanitize('WeChat token request failed: '.$exception->getMessage(), $secrets),
                'CHANNEL_REQUEST_FAILED',
            );
        }

        $json = $this->decode($response);

        if (! $response->successful()) {
            throw new NotificationChannelException(
                'wechat',
                NotificationChannelException::sanitize("WeChat token endpoint returned HTTP {$response->status()}.", $secrets),
                'CHANNEL_HTTP_ERROR',
            );
        }

        $token = $json['access_token'] ?? null;

        if (! is_string($token) || $token === '') {
            $errmsg = is_string($json['errmsg'] ?? null) ? $json['errmsg'] : 'missing access_token';

            throw new NotificationChannelException(
                'wechat',
                NotificationChannelException::sanitize('WeChat token request failed: '.$errmsg, $secrets),
                'CHANNEL_TOKEN_FAILED',
            );
        }

        $ttl = max(60, (int) config('notification.channels.wechat.token_ttl', 7000));
        $expiresIn = is_numeric($json['expires_in'] ?? null) ? (int) $json['expires_in'] - 60 : $ttl;
        $ttl = max(60, min($ttl, $expiresIn));

        Cache::put($this->cacheKey($appId), $token, $ttl);

        return $token;
    }

    /**
     * @param  list<string>  $secrets
     * @return array<string, mixed>
     */
    private function postTemplate(
        string $apiBase,
        string $token,
        int $timeout,
        NotificationMessage $message,
        string $openid,
        string $templateId,
        array $secrets,
    ): array {
        $payload = [
            'touser' => $openid,
            'template_id' => $templateId,
            'data' => [
                'first' => ['value' => mb_substr($message->title, 0, 128)],
                'keyword1' => ['value' => mb_substr($message->title, 0, 128)],
                'keyword2' => ['value' => mb_substr($message->body, 0, 500)],
                'remark' => ['value' => mb_substr($message->body, 0, 500)],
            ],
        ];
        $url = $message->data['url'] ?? null;

        if (is_string($url) && $url !== '') {
            $payload['url'] = $url;
        }

        try {
            $response = Http::timeout($timeout)->acceptJson()->post(
                $apiBase.'/cgi-bin/message/template/send?access_token='.urlencode($token),
                $payload,
            );
        } catch (Throwable $exception) {
            throw new NotificationChannelException(
                'wechat',
                NotificationChannelException::sanitize('WeChat send request failed: '.$exception->getMessage(), $secrets),
                'CHANNEL_REQUEST_FAILED',
            );
        }

        if (! $response->successful()) {
            throw new NotificationChannelException(
                'wechat',
                NotificationChannelException::sanitize("WeChat template endpoint returned HTTP {$response->status()}.", $secrets),
                'CHANNEL_HTTP_ERROR',
            );
        }

        return $this->decode($response);
    }

    private function configString(string $key): string
    {
        $value = config('notification.channels.wechat.'.$key);

        return is_string($value) ? trim($value) : '';
    }

    private function cacheKey(string $appId): string
    {
        return 'notification:wechat:token:'.sha1($appId);
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(Response $response): array
    {
        try {
            $json = $response->json();
        } catch (Throwable) {
            return [];
        }

        return is_array($json) ? $json : [];
    }
}
