<?php

declare(strict_types=1);

namespace Eidos\Forms\Verification\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class VerificationCodeNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $code,
        public readonly int $ttlMinutes,
        public readonly string $formKey,
        ?string $queue = null,
    ) {
        if ($queue !== null && $queue !== '') {
            $this->onQueue($queue);
        }
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Your verification code')
            ->line("Your verification code is: {$this->code}")
            ->line("This code expires in {$this->ttlMinutes} minute(s).")
            ->line('If you did not request this code, you can ignore this email.');
    }
}
