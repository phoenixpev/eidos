<?php

declare(strict_types=1);

namespace Eidos\Forms\Timers;

final readonly class TimerAdjust
{
    public function __construct(
        public float $maxMultiplier,
    ) {
        if (! is_finite($this->maxMultiplier) || $this->maxMultiplier < 1.0) {
            throw new \InvalidArgumentException('Timer adjustable maxMultiplier must be at least 1.0.');
        }
    }

    public static function upTo(float|int $multiplier): self
    {
        return new self((float) $multiplier);
    }
}
