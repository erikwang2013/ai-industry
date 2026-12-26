<?php

namespace App\Domain\Notification\Channels;

use App\Domain\Notification\NotificationChannelException;
use App\Models\SysUser;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class SmsChannel implements NotificationChannel
{
    public function name(): string
    {
        return 'sms';
    }

    public function send(NotificationMessage $message): array
    {
        if ($message->recipientType !== 'user') {
            throw new NotificationChannelException('sms', 'SMS channel only supports user recipients.', 'RECIPIENT_UNSUPPORTED');
        }

        try {
            $user = SysUser::query()
                ->where('id', $message->recipientId)
                ->where('tenant_id', $message->tenantId)
                ->first();

            $mobile = $user instanceof SysUser && is_string($user->mobile) ? trim($user->mobile) : '';
        } catch (Throwable) {
            $mobile = '';
        }

        if ($mobile === '') {
            throw new NotificationChannelException('sms', 'Recipient has no mobile number.', 'RECIPIENT_NOT_CONFIGURED');
        }

        $content = $message->body !== '' ? $message->body : $message->title;

        if ($message->title !== '' && $message->body !== '' && ! str_contains($message->body, $message->title)) {
            $content = $message->title.' '.$message->body;
        }

        $driver = (string) config('notification.channels.sms.driver', 'http');

        if ($driver === 'log') {
            Log::info('notification.sms.sent', [
                'outbox_id' => $message->outboxId,
                'to' => $this->maskMobile($mobile),
                'driver' => 'log',
            ]);

            return ['channel' => 'sms', 'driver' => 'log', 'accepted' => true];
        }

        if ($driver !== 'http') {
            throw new NotificationChannelException('sms', "SMS driver [{$driver}] is not supported.", 'CHANNEL_NOT_CONFIGURED');
        }

        $endpoint = config('notification.channels.sms.endpoint');
        $apiKey = config('notification.channels.sms.api_key');
        $sign = config('notification.channels.sms.sign');
        $timeout = max(1, (int) config('notification.channels.sms.timeout', 5));
        $endpoint = is_string($endpoint) ? trim($endpoint) : '';
        $apiKey = is_string($apiKey) ? trim($apiKey) : '';

        if ($endpoint === '') {
            throw new NotificationChannelException('sms', 'SMS endpoint is not configured.', 'CHANNEL_NOT_CONFIGURED');
        }

        $secrets = [$apiKey, $endpoint];
        $payload = ['to' => $mobile, 'content' => $content];

        if (is_string($sign) && $sign !== '') {
            $payload['sign'] = $sign;
        }

        try {
            $request = Http::timeout($timeout)->acceptJson();

            if ($apiKey !== '') {
                $request = $request->withToken($apiKey);
            }

            $response = $request->post($endpoint, $payload);
        } catch (Throwable $exception) {
            throw new NotificationChannelException(
                'sms',
                NotificationChannelException::sanitize('SMS request failed: '.$exception->getMessage(), $secrets),
                'CHANNEL_REQUEST_FAILED',
            );
        }

        $json = $this->decode($response);

        if (! $response->successful()) {
            throw new NotificationChannelException(
                'sms',
                NotificationChannelException::sanitize("SMS gateway returned HTTP {$response->status()}.", $secrets),
                'CHANNEL_HTTP_ERROR',
            );
        }

        return [
            'channel' => 'sms',
            'driver' => 'http',
            'accepted' => true,
            'http_status' => $response->status(),
            'message_id' => $json['message_id'] ?? $json['msg_id'] ?? $json['id'] ?? null,
        ];
    }

    private function maskMobile(string $mobile): string
    {
        return '****'.mb_substr($mobile, -4);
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
