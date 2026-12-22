<?php

declare(strict_types=1);

namespace Eidos\Forms\Timers;

use Closure;
use Eidos\Forms\Exceptions\TimerAccessibilityException;
use Illuminate\Support\Facades\Log;

final readonly class TimerConfig
{
    public int $durationSeconds;

    public TimerPause $pausable;

    /** @var list<int> */
    public array $warnAt;

    /**
     * @param  list<int>|null  $warnAt
     */
    public function __construct(
        public int $minutes,
        public TimerStart $startOn = TimerStart::StartButton,
        public TimerExpiry $onExpire = TimerExpiry::AutoSubmit,
        public ?int $grace = null,
        ?array $warnAt = null,
        public bool $essential = false,
        public ?TimerExtension $extendable = null,
        public ?TimerAdjust $adjustable = null,
        ?TimerPause $pausable = null,
        public ?Closure $multiplierUsing = null,
        public ?int $lockSubmitWindowSeconds = null,
    ) {
        if ($this->minutes < 1) {
            throw new \InvalidArgumentException('Timer duration minutes must be at least 1.');
        }

        $this->durationSeconds = $this->minutes * 60;
        $this->pausable = $pausable ?? TimerPause::none();

        $defaultWarnAt = $warnAt ?? $this->configuredWarnAt();
        $normalizedWarnAt = [];
        foreach ($defaultWarnAt as $seconds) {
            if ($seconds >= 0 && ! in_array($seconds, $normalizedWarnAt, true)) {
                $normalizedWarnAt[] = $seconds;
            }
        }
        rsort($normalizedWarnAt);
        $this->warnAt = $normalizedWarnAt;

        $this->assertWcag221Compliance();
    }

    public function graceSeconds(): int
    {
        if ($this->grace !== null) {
            return max(0, $this->grace);
        }

        if (function_exists('config')) {
            $configured = config('form-builder.timers.grace_seconds', 30);
            if (is_int($configured) && $configured >= 0) {
                return $configured;
            }
        }

        return 30;
    }

    public function defaultExtendPromptSeconds(): int
    {
        if (function_exists('config')) {
            $configured = config('form-builder.timers.extend_prompt_seconds', 30);
            if (is_int($configured)) {
                return max(20, $configured);
            }
        }

        return 30;
    }

    private function assertWcag221Compliance(): void
    {
        if ($this->essential) {
            return;
        }

        $hasCompliantExtension = $this->extendable !== null
            && $this->extendable->times >= 10
            && $this->extendable->resolvedPromptSeconds($this->defaultExtendPromptSeconds()) >= 20;

        $hasCompliantAdjustment = $this->adjustable !== null
            && $this->adjustable->maxMultiplier >= 10.0;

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
            Log::warning('Non-essential timer does not satisfy WCAG 2.2.1; enforce_wcag_extend is disabled.');
        }
    }

    /**
     * @return list<int>
     */
    private function configuredWarnAt(): array
    {
        if (function_exists('config')) {
            $raw = config('form-builder.timers.warn_at', [300, 60]);
            if (is_array($raw)) {
                $values = [];
                foreach ($raw as $item) {
                    if (is_int($item)) {
                        $values[] = $item;
                    }
                }

                return $values;
            }
        }

        return [300, 60];
    }
}
