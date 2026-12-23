<?php

declare(strict_types=1);

namespace Eidos\Forms\Access\Notifications;

use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class FormInvitationNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $formKey,
        public readonly string $invitationUrl,
        public readonly ?string $inviteeName = null,
        public readonly ?CarbonImmutable $expiresAt = null,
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
        $greeting = $this->inviteeName !== null && trim($this->inviteeName) !== ''
            ? 'Hello '.$this->inviteeName.','
            : 'Hello,';

        $message = (new MailMessage)
            ->subject('You have been invited to complete a form')
            ->greeting($greeting)
            ->line('You have received a personal invitation to complete this form.')
            ->action('Open Form', $this->invitationUrl);

        if ($this->expiresAt !== null) {
            $message->line('This link expires on '.$this->expiresAt->toDayDateTimeString().' UTC.');
        }

        return $message;
    }
}
