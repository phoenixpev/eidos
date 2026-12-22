<?php

declare(strict_types=1);

namespace Eidos\Forms\Destinations;

enum DeliveryStatus: string
{
    case Pending = 'pending';
    case InFlight = 'in_flight';
    case Retrying = 'retrying';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Suppressed = 'suppressed';
    case Cancelled = 'cancelled';

    public function isTerminal(): bool
    {
        return match ($this) {
            self::Succeeded, self::Failed, self::Suppressed, self::Cancelled => true,
            self::Pending, self::InFlight, self::Retrying => false,
        };
    }

    public function isCancellable(): bool
    {
        return $this === self::Pending || $this === self::Retrying;
    }

    public function isReplayable(): bool
    {
        return match ($this) {
            self::Succeeded, self::Failed, self::Suppressed, self::Cancelled => true,
            self::Pending, self::InFlight, self::Retrying => false,
        };
    }
}
