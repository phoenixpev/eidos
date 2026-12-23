<?php

declare(strict_types=1);

namespace Eidos\Forms\Enums;

enum PaymentStatus: string
{
    case Creating = 'creating';
    case RequiresPaymentMethod = 'requires_payment_method';
    case RequiresConfirmation = 'requires_confirmation';
    case RequiresAction = 'requires_action';
    case Processing = 'processing';
    case RequiresCapture = 'requires_capture';
    case Succeeded = 'succeeded';
    case Canceled = 'canceled';
    case Failed = 'failed';
    case Refunded = 'refunded';
    case PartiallyRefunded = 'partially_refunded';
    case Disputed = 'disputed';

    public function isUpdatable(): bool
    {
        return match ($this) {
            self::RequiresPaymentMethod,
            self::RequiresConfirmation,
            self::RequiresAction => true,
            default => false,
        };
    }

    public function isPreSuccess(): bool
    {
        return $this->precedence() < self::Succeeded->precedence()
            && $this !== self::Canceled
            && $this !== self::Failed;
    }

    public function isTerminalFailure(): bool
    {
        return $this === self::Canceled || $this === self::Failed;
    }

    public function precedence(): int
    {
        return match ($this) {
            self::Creating => 10,
            self::RequiresPaymentMethod,
            self::RequiresConfirmation,
            self::RequiresAction => 20,
            self::Processing => 30,
            self::RequiresCapture => 40,
            self::Failed,
            self::Canceled => 45,
            self::Succeeded => 50,
            self::PartiallyRefunded => 60,
            self::Refunded,
            self::Disputed => 70,
        };
    }

    /**
     * Enforce monotonic status precedence so out-of-order webhook events never regress state.
     */
    public function canTransitionTo(self $next): bool
    {
        if ($this === $next) {
            return true;
        }

        if ($next === self::Failed || $next === self::Canceled) {
            return $this->precedence() < self::Succeeded->precedence();
        }

        if ($this === self::Failed || $this === self::Canceled) {
            return $next->precedence() >= self::Succeeded->precedence();
        }

        if ($this === self::Disputed && $next === self::Refunded) {
            return false;
        }

        return $next->precedence() >= $this->precedence();
    }
}
