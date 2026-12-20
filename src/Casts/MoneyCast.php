<?php

declare(strict_types=1);

namespace Eidos\Forms\Casts;

use Eidos\Forms\Contracts\CastContract;

final class MoneyCast implements CastContract
{
    public function __construct(
        public readonly int $decimals = 2,
        public readonly bool $asString = false,
    ) {
        if ($decimals < 0) {
            throw new \InvalidArgumentException('MoneyCast decimals must be zero or greater.');
        }
    }

    public function toFrontend(mixed $value): string|float|null
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_int($value) && ! is_float($value) && ! is_numeric($value)) {
            return null;
        }

        $float = (float) $value;
        if (! is_finite($float)) {
            return null;
        }

        $major = $float / (10 ** $this->decimals);

        if ($this->asString) {
            return number_format($major, $this->decimals, '.', '');
        }

        return round($major, $this->decimals);
    }

    public function fromFrontend(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        $factor = 10 ** $this->decimals;

        if (is_int($value) || is_float($value)) {
            $float = (float) $value;
            if (! is_finite($float)) {
                return null;
            }

            return (int) round($float * $factor);
        }

        if (! is_string($value)) {
            return null;
        }

        $clean = str_replace(',', '', trim($value));
        if ($clean === '' || ! is_numeric($clean)) {
            return null;
        }

        $float = (float) $clean;
        if (! is_finite($float)) {
            return null;
        }

        return (int) round($float * $factor);
    }
}
