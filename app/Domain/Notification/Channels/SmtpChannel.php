<?php

namespace App\Domain\Notification\Channels;

use App\Domain\Notification\NotificationChannelException;
use App\Models\SysUser;
use Illuminate\Support\Facades\Mail;
use Throwable;

class SmtpChannel implements NotificationChannel
{
    public function name(): string
    {
        return 'smtp';
    }

    public function send(NotificationMessage $message): array
    {
        if ($message->recipientType !== 'user') {
            throw new NotificationChannelException('smtp', 'SMTP channel only supports user recipients.', 'RECIPIENT_UNSUPPORTED');
        }

        try {
            $user = SysUser::query()
                ->where('id', $message->recipientId)
                ->where('tenant_id', $message->tenantId)
                ->first();

            $email = $user instanceof SysUser && is_string($user->email) ? trim($user->email) : '';

            if ($email === '') {
                throw new NotificationChannelException('smtp', 'Recipient has no email address.', 'RECIPIENT_NOT_CONFIGURED');
            }

            $subject = $message->title !== '' ? $message->title : $message->ruleId;
            $body = $message->body !== '' ? $message->body : $message->title;

            Mail::raw($body, static function ($mail) use ($email, $subject): void {
                $mail->to($email)->subject($subject);
            });
        } catch (NotificationChannelException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new NotificationChannelException(
                'smtp',
                NotificationChannelException::sanitize('SMTP delivery failed: '.$exception->getMessage()),
                'CHANNEL_REQUEST_FAILED',
            );
        }

        return ['channel' => 'smtp', 'accepted' => true];
    }
}
