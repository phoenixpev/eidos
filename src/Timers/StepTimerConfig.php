<?php

declare(strict_types=1);

namespace Eidos\Forms\Timers;

use Eidos\Forms\Exceptions\TimerAccessibilityException;
use Illuminate\Support\Facades\Log;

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
        public ?bool $essential = null,
        public ?TimerExtension $extendable = null,
        public ?TimerAdjust $adjustable = null,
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

        if ($this->essential === false) {
            $this->assertWcag221Compliance();
        }
    }

    public function assertWcag221Compliance(?TimerConfig $parentConfig = null): void
    {
        $effectiveEssential = $this->essential ?? ($parentConfig?->essential ?? false);
        if ($effectiveEssential) {
            return;
        }

        $effectiveExtendable = $this->extendable ?? $parentConfig?->extendable;
        $effectiveAdjustable = $this->adjustable ?? $parentConfig?->adjustable;
        $defaultPromptSeconds = $parentConfig !== null
            ? $parentConfig->defaultExtendPromptSeconds()
            : $this->defaultExtendPromptSeconds();

        $hasCompliantExtension = $effectiveExtendable !== null
            && $effectiveExtendable->times >= 10
            && $effectiveExtendable->resolvedPromptSeconds($defaultPromptSeconds) >= 20;

        $hasCompliantAdjustment = $effectiveAdjustable !== null
            && $effectiveAdjustable->maxMultiplier >= 10.0;

        if ($hasCompliantExtension || $hasCompliantAdjustment) {
            return;
        }

        $enforce = true;
        if (function_exists('config')) {
            $configured = config('form-builder.timers.enforce_wcag_extend', true);
            $enforce = $configured !== false;
        }

        if ($enforce) {
            throw new TimerAccessibilityException;
        }

        if (function_exists('logger')) {
            Log::warning('Non-essential step timer does not satisfy WCAG 2.2.1; enforce_wcag_extend is disabled.');
        }
    }

    private function defaultExtendPromptSeconds(): int
    {
        if (function_exists('config')) {
            $configured = config('form-builder.timers.extend_prompt_seconds', 30);
            if (is_int($configured)) {
                return max(20, $configured);
            }
        }

        return 30;
    }
}
