<?php

declare(strict_types=1);

namespace Eidos\Forms\Enums;

enum RecurrenceFrequency: string
{
    case Minutely = 'minutely';
    case Hourly = 'hourly';
    case Daily = 'daily';
    case Weekly = 'weekly';
    case Monthly = 'monthly';
    case Yearly = 'yearly';

    public function toRfc5545(): string
    {
        return strtoupper($this->value);
    }

    public function isSubDaily(): bool
    {
        return $this === self::Minutely || $this === self::Hourly;
    }
}
