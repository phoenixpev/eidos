<?php

declare(strict_types=1);

namespace Eidos\Forms\Reminders;

use Carbon\CarbonImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Quiet-hours window evaluated in a recipient's IANA timezone.
 *
 * Handles same-day intervals (e.g. 12:00–14:00), overnight wraparound
 * intervals (e.g. 22:00–08:00), and DST spring-forward/fall-back transitions
 * by evaluating local wall-clock time via `CarbonImmutable`.
 */
final readonly class QuietHours
{
    private const string TIME_PATTERN = '/\A([01]\d|2[0-3]):([0-5]\d)\z/';

    public int $fromMinutes;

    public int $toMinutes;

    public function __construct(
        public string $from,
        public string $to,
    ) {
        $this->fromMinutes = self::parseMinutes($from, 'from');
        $this->toMinutes = self::parseMinutes($to, 'to');
    }

    public static function make(string $from, string $to): self
    {
        return new self(trim($from), trim($to));
    }

    /**
     * @param  array{from?: mixed, to?: mixed}  $config
     */
    public static function fromConfig(array $config): ?self
    {
        $from = $config['from'] ?? null;
        $to = $config['to'] ?? null;

        if (! is_string($from) || ! is_string($to) || trim($from) === '' || trim($to) === '') {
            return null;
        }

        return self::make($from, $to);
    }

    public function isEmpty(): bool
    {
        return $this->fromMinutes === $this->toMinutes;
    }

    public function wrapsMidnight(): bool
    {
        return $this->fromMinutes > $this->toMinutes;
    }

    public function isQuietAt(CarbonImmutable $at, string $timezone = 'UTC'): bool
    {
        if ($this->isEmpty()) {
            return false;
        }

        $local = $at->setTimezone(self::normalizeTimezone($timezone));
        $currentMinutes = ($local->hour * 60) + $local->minute;

        if ($this->wrapsMidnight()) {
            return $currentMinutes >= $this->fromMinutes || $currentMinutes < $this->toMinutes;
        }

        return $currentMinutes >= $this->fromMinutes && $currentMinutes < $this->toMinutes;
    }

    /**
     * Return the earliest UTC instant >= `$at` outside the quiet window in `$timezone`.
     */
    public function nextAllowedAt(CarbonImmutable $at, string $timezone = 'UTC'): CarbonImmutable
    {
        $tz = self::normalizeTimezone($timezone);
        if (! $this->isQuietAt($at, $tz)) {
            return $at->setTimezone('UTC');
        }

        $local = $at->setTimezone($tz);
        $currentMinutes = ($local->hour * 60) + $local->minute;
        $targetHour = intdiv($this->toMinutes, 60);
        $targetMinute = $this->toMinutes % 60;

        $targetDate = ($this->wrapsMidnight() && $currentMinutes >= $this->fromMinutes)
            ? $local->addDay()
            : $local;

        // Build from local calendar date + wall clock so Carbon resolves DST shifts cleanly.
        $candidate = CarbonImmutable::create(
            $targetDate->year,
            $targetDate->month,
            $targetDate->day,
            $targetHour,
            $targetMinute,
            0,
            $tz,
        );

        if (! $candidate instanceof CarbonImmutable) {
            $candidate = $local->addHour();
        }

        // Guard against DST spring-forward shifting a non-existent time backwards into quiet hours.
        $guard = 0;
        while ($candidate->lessThan($local) || $this->isQuietAt($candidate, $tz)) {
            $candidate = $candidate->addMinutes(15);
            $guard++;
            if ($guard > 192) {
                break;
            }
        }

        return $candidate->setTimezone('UTC');
    }

    /**
     * @return array{from: string, to: string}
     */
    public function toArray(): array
    {
        return [
            'from' => $this->from,
            'to' => $this->to,
        ];
    }

    private static function parseMinutes(string $value, string $label): int
    {
        $trimmed = trim($value);
        if (preg_match(self::TIME_PATTERN, $trimmed, $matches) !== 1) {
            throw new InvalidArgumentException("Invalid quiet hours [{$label}] time [{$value}]. Expected 24-hour HH:MM format.");
        }

        return ((int) $matches[1] * 60) + (int) $matches[2];
    }

    private static function normalizeTimezone(string $timezone): string
    {
        $trimmed = trim($timezone);
        if ($trimmed !== '' && in_array($trimmed, DateTimeZone::listIdentifiers(), true)) {
            return $trimmed;
        }

        return 'UTC';
    }
}
