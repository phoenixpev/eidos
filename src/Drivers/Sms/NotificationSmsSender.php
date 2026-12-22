<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Sms;

use Eidos\Forms\Contracts\SmsSenderContract;
use Eidos\Forms\Verification\SmsMessage;
use Eidos\Forms\Verification\SmsSendResult;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Support\Facades\Notification;
use RuntimeException;

final class NotificationSmsSender implements SmsSenderContract
{
    public function __construct(
        private readonly string $channel,
    ) {}

    public function send(SmsMessage $message): SmsSendResult
    {
        $channel = trim($this->channel);
        if ($channel === '') {
            throw new RuntimeException('Notification SMS driver requires a notification channel to be configured.');
        }

        $notification = new class($channel, $message) extends BaseNotification
        {
            public function __construct(
                private readonly string $targetChannel,
                public readonly SmsMessage $sms,
            ) {}

            /**
             * @return list<string>
             */
            public function via(object $notifiable): array
            {
                return [$this->targetChannel];
            }

            /**
             * @return array{to: string, body: string, idempotency_key: string, meta: array<string, mixed>}
             */
            public function toArray(object $notifiable): array
            {
                return [
                    'to' => $this->sms->to,
                    'body' => $this->sms->body,
                    'idempotency_key' => $this->sms->idempotencyKey,
                    'meta' => $this->sms->meta,
                ];
            }
        };

        Notification::route($channel, $message->to)->notify($notification);

        return new SmsSendResult(
            accepted: true,
            providerMessageId: $message->idempotencyKey,
            driver: 'notification',
        );
    }
}
