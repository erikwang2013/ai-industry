<?php

namespace App\Domain\Notification\Channels;

use App\Domain\Notification\NotificationChannelException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * WeCom (Enterprise WeChat) group robot webhook. Signs the request with the
 * optional robot secret and keeps secrets out of thrown error messages.
 */
class WeComWebhookChannel implements NotificationChannel
{
    public function name(): string
    {
        return 'wecom';
    }

    public function send(NotificationMessage $message): array
    {
        $webhookUrl = config('notification.channels.wecom.webhook_url');
        $secret = config('notification.channels.wecom.secret');
        $timeout = max(1, (int) config('notification.channels.wecom.timeout', 5));
        $webhookUrl = is_string($webhookUrl) ? trim($webhookUrl) : '';
        $secret = is_string($secret) ? trim($secret) : '';
        $secrets = [$secret, $webhookUrl];

        if ($webhookUrl === '') {
            throw new NotificationChannelException('wecom', 'WeCom webhook is not configured.', 'CHANNEL_NOT_CONFIGURED');
        }

        $url = $webhookUrl;

        if ($secret !== '') {
            $timestamp = (string) time();
            $sign = base64_encode(hash_hmac('sha256', $timestamp."\n".$secret, $secret, true));
            $url .= (str_contains($url, '?') ? '&' : '?').http_build_query([
                'timestamp' => $timestamp,
                'sign' => $sign,
            ]);
            $secrets[] = $sign;
        }

        $content = trim($message->title."\n".$message->body);

        try {
            $response = Http::timeout($timeout)->acceptJson()->post($url, [
                'msgtype' => 'text',
                'text' => ['content' => $content],
            ]);
        } catch (Throwable $exception) {
            throw new NotificationChannelException(
                'wecom',
                NotificationChannelException::sanitize('WeCom request failed: '.$exception->getMessage(), $secrets),
                'CHANNEL_REQUEST_FAILED',
            );
        }

        $json = $this->decode($response);

        if (! $response->successful()) {
            $detail = is_string($json['errmsg'] ?? null) ? $json['errmsg'] : '';

            throw new NotificationChannelException(
                'wecom',
                NotificationChannelException::sanitize(
                    "WeCom webhook returned HTTP {$response->status()}. {$detail}",
                    $secrets,
                ),
                'CHANNEL_HTTP_ERROR',
            );
        }

        $errcode = $json['errcode'] ?? 0;

        if ($errcode !== 0 && $errcode !== '0') {
            $detail = is_string($json['errmsg'] ?? null) ? $json['errmsg'] : '';

            throw new NotificationChannelException(
                'wecom',
                NotificationChannelException::sanitize(
                    "WeCom webhook rejected the message (errcode {$errcode}): {$detail}",
                    $secrets,
                ),
                'CHANNEL_REJECTED',
            );
        }

        return [
            'channel' => 'wecom',
            'errcode' => 0,
            'http_status' => $response->status(),
            'msgid' => is_string($json['msgid'] ?? null) ? $json['msgid'] : null,
        ];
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
