<?php

declare(strict_types=1);

namespace Eidos\Forms\Casts;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\CastContract;

final class CarbonImmutableCast implements CastContract
{
    public function __construct(
        public readonly string $format = 'Y-m-d',
        public readonly ?string $timezone = null,
    ) {}

    public function toFrontend(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof \DateTimeInterface) {
            $carbon = CarbonImmutable::instance($value);

            return ($this->timezone !== null ? $carbon->setTimezone($this->timezone) : $carbon)
                ->format($this->format);
        }

        if (! is_string($value)) {
            return null;
        }

        try {
            $carbon = CarbonImmutable::parse($value, $this->timezone);

            return $carbon->format($this->format);
        } catch (\Throwable) {
            return null;
        }
    }

    public function fromFrontend(mixed $value): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof CarbonImmutable) {
            return $value;
        }

        if ($value instanceof \DateTimeInterface) {
            return CarbonImmutable::instance($value);
        }

        if (! is_string($value)) {
            return null;
        }

        try {
            $parsed = CarbonImmutable::createFromFormat('!' . $this->format, $value, $this->timezone);
            $errors = CarbonImmutable::getLastErrors();

            if (
                $parsed instanceof CarbonImmutable
                && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))
            ) {
                return $parsed;
            }

            return CarbonImmutable::parse($value, $this->timezone);
        } catch (\Throwable) {
            return null;
        }
    }
}
