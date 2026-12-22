<?php

declare(strict_types=1);

namespace Eidos\Forms\Verification;

use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\VerificationChannelContract;
use Eidos\Forms\Verification\Notifications\VerificationCodeNotification;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Support\Facades\Notification;
use RuntimeException;

final class EmailVerificationChannel implements VerificationChannelContract
{
    public const MAX_EMAIL_LENGTH = 320;

    public function __construct(
        private readonly ?ConfigRepository $config = null,
    ) {}

    public function name(): string
    {
        return VerificationChannel::Email->value;
    }

    public function normalize(string $value, FieldContract $field): string
    {
        return mb_strtolower(trim($value));
    }

    public function mask(string $normalized): string
    {
        return self::maskEmail($normalized);
    }

    public function validateTarget(string $normalized, FieldContract $field): ?string
    {
        if ($normalized === '' || strlen($normalized) > self::MAX_EMAIL_LENGTH) {
            return 'Please provide a valid email address.';
        }

        if (filter_var($normalized, FILTER_VALIDATE_EMAIL) === false) {
            return 'Please provide a valid email address.';
        }

        return null;
    }

    public function send(VerificationMessage $message): void
    {
        $configured = $this->config?->get('form-builder.verification.email.notification', VerificationCodeNotification::class)
            ?? VerificationCodeNotification::class;
        $notificationClass = is_string($configured) && $configured !== ''
            ? $configured
            : VerificationCodeNotification::class;

        $queue = $message->queue;
        if ($queue === null && $this->config !== null) {
            $configuredQueue = $this->config->get('form-builder.verification.queue');
            $queue = is_string($configuredQueue) && $configuredQueue !== '' ? $configuredQueue : null;
        }

        if ($notificationClass === VerificationCodeNotification::class) {
            $notification = new VerificationCodeNotification(
                code: $message->code,
                ttlMinutes: $message->ttlMinutes,
                formKey: $message->formKey,
                queue: $queue,
            );
        } else {
            if (! class_exists($notificationClass) || ! is_a($notificationClass, BaseNotification::class, true)) {
                throw new RuntimeException("Configured email verification notification [{$notificationClass}] must extend ".BaseNotification::class.'.');
            }

            $made = IlluminateContainer::getInstance()->make($notificationClass, [
                'code' => $message->code,
                'ttlMinutes' => $message->ttlMinutes,
                'formKey' => $message->formKey,
                'queue' => $queue,
            ]);

            if (! $made instanceof BaseNotification) {
                throw new RuntimeException("Configured email verification notification [{$notificationClass}] must extend ".BaseNotification::class.'.');
            }

            $notification = $made;
        }

        Notification::route('mail', $message->target)->notify($notification);
    }

    public static function maskEmail(string $normalized): string
    {
        if (! str_contains($normalized, '@')) {
            return '••••';
        }

        [$local, $domain] = explode('@', $normalized, 2);
        $firstChar = $local !== '' ? mb_substr($local, 0, 1) : '';

        return $firstChar.'•••@'.$domain;
    }
}
