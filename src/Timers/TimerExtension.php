<?php

declare(strict_types=1);

namespace Eidos\Forms\Timers;

final readonly class TimerExtension
{
    public int $seconds;

    public function __construct(
        public int $minutes,
        public int $times = 10,
        public ?int $promptSeconds = null,
    ) {
        if ($this->minutes < 1) {
            throw new \InvalidArgumentException('Timer extension minutes must be at least 1.');
        }

        if ($this->times < 1) {
            throw new \InvalidArgumentException('Timer extension times must be at least 1.');
        }

        $this->seconds = $this->minutes * 60;
    }

    public static function by(int $minutes, int $times = 10, ?int $promptSeconds = null): self
    {
        return new self(minutes: $minutes, times: $times, promptSeconds: $promptSeconds);
    }

    public function resolvedPromptSeconds(int $defaultPromptSeconds = 30): int
    {
        if ($this->promptSeconds !== null) {
            return $this->promptSeconds;
        }

        return max(20, $defaultPromptSeconds);
    }
}
