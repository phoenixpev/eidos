<?php

declare(strict_types=1);

namespace Eidos\Forms\Timers;

final readonly class TimerPause
{
    public int $maxTotalSeconds;

    private function __construct(
        public bool $enabled,
        public int $maxPauses,
        public int $maxTotalMinutes,
    ) {
        $this->maxTotalSeconds = max(0, $this->maxTotalMinutes * 60);
    }

    public static function none(): self
    {
        return new self(false, 0, 0);
    }

    public static function manual(int $maxPauses, int $maxTotalMinutes): self
    {
        if ($maxPauses < 1 || $maxTotalMinutes < 1) {
            throw new \InvalidArgumentException('Manual timer pause requires positive maxPauses and maxTotalMinutes.');
        }

        return new self(true, $maxPauses, $maxTotalMinutes);
    }
}
