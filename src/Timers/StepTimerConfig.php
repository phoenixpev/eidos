<?php

declare(strict_types=1);

namespace Eidos\Forms\Timers;

final readonly class StepTimerConfig
{
    public int $durationSeconds;

    /** @var list<int> */
    public array $warnAt;

    /**
     * @param  list<int>  $warnAt
     */
    public function __construct(
        public int $minutes,
        public TimerExpiry $onExpire = TimerExpiry::LockAndAdvance,
        array $warnAt = [60],
        public ?int $grace = null,
    ) {
        if ($this->minutes < 1) {
            throw new \InvalidArgumentException('Step timer duration minutes must be at least 1.');
        }

        if (! in_array($this->onExpire, [TimerExpiry::LockAndAdvance, TimerExpiry::Lock, TimerExpiry::WarnOnly], true)) {
            throw new \InvalidArgumentException("Invalid step timer onExpire mode [{$this->onExpire->value}].");
        }

        $this->durationSeconds = $this->minutes * 60;

        $normalized = [];
        foreach ($warnAt as $seconds) {
            if ($seconds >= 0 && ! in_array($seconds, $normalized, true)) {
                $normalized[] = $seconds;
            }
        }
        rsort($normalized);
        $this->warnAt = $normalized;
    }
}
