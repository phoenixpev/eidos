<?php

declare(strict_types=1);

namespace Eidos\Forms\Support;

use Carbon\CarbonImmutable;
use Eidos\Forms\Exceptions\InvalidFieldConfigurationException;

final class CalendarUnitFormatter
{
    /** @var list<string> */
    public const DURATION_UNITS = ['years', 'months', 'weeks', 'days', 'hours', 'minutes', 'seconds'];

    /** @var array<string, int> */
    public const FIXED_UNIT_SECONDS = [
        'weeks' => 604_800,
        'days' => 86_400,
        'hours' => 3_600,
        'minutes' => 60,
        'seconds' => 1,
    ];

    public const REFERENCE_DATE = '2000-01-01';

    public const MAX_UNIT_VALUE = 1_000_000;

    /**
     * @return array<string, int>|null
     */
    public static function parseIsoDuration(string $iso): ?array
    {
        $trimmed = trim($iso);
        if ($trimmed === '') {
            return null;
        }

        if (preg_match('/\AP(?:(\d+)Y)?(?:(\d+)M)?(?:(\d+)W)?(?:(\d+)D)?(?:T(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?)?\z/', $trimmed, $matches) !== 1) {
            return null;
        }

        if ($trimmed === 'P' || $trimmed === 'PT' || str_ends_with($trimmed, 'T')) {
            return null;
        }

        $parts = [];
        $map = [
            1 => 'years',
            2 => 'months',
            3 => 'weeks',
            4 => 'days',
            5 => 'hours',
            6 => 'minutes',
            7 => 'seconds',
        ];

        $anyPresent = false;
        foreach ($map as $index => $unit) {
            $raw = $matches[$index] ?? '';
            if ($raw !== '') {
                $anyPresent = true;
                $value = (int) $raw;
                if ($value > self::MAX_UNIT_VALUE) {
                    return null;
                }
                $parts[$unit] = $value;
            }
        }

        return $anyPresent ? $parts : null;
    }

    /**
     * Format a unit map into a normalized ISO 8601 duration string without carrying over units.
     *
     * @param  array<string, int>  $parts
     */
    public static function formatIsoDuration(array $parts): string
    {
        $datePart = '';
        foreach (['years' => 'Y', 'months' => 'M', 'weeks' => 'W', 'days' => 'D'] as $unit => $designator) {
            $val = $parts[$unit] ?? 0;
            if ($val > 0) {
                $datePart .= $val.$designator;
            }
        }

        $timePart = '';
        foreach (['hours' => 'H', 'minutes' => 'M', 'seconds' => 'S'] as $unit => $designator) {
            $val = $parts[$unit] ?? 0;
            if ($val > 0) {
                $timePart .= $val.$designator;
            }
        }

        if ($datePart === '' && $timePart === '') {
            return 'PT0S';
        }

        return 'P'.$datePart.($timePart !== '' ? 'T'.$timePart : '');
    }

    /**
     * Convert fixed-length duration units to exact seconds.
     *
     * @param  array<string, int>  $parts
     */
    public static function toSeconds(array $parts, int $daySeconds = 86_400): int
    {
        if (($parts['years'] ?? 0) > 0 || ($parts['months'] ?? 0) > 0) {
            throw new InvalidFieldConfigurationException('Cannot convert years or months duration units to fixed seconds.');
        }

        $effectiveDay = max(1, $daySeconds);

        return (($parts['weeks'] ?? 0) * 7 * $effectiveDay)
            + (($parts['days'] ?? 0) * $effectiveDay)
            + (($parts['hours'] ?? 0) * 3_600)
            + (($parts['minutes'] ?? 0) * 60)
            + ($parts['seconds'] ?? 0);
    }

    /**
     * Convert any duration unit map (including years/months) to comparable seconds using fixed reference date 2000-01-01.
     *
     * @param  array<string, int>  $parts
     */
    public static function toComparableSeconds(array $parts, int $daySeconds = 86_400): int
    {
        $years = $parts['years'] ?? 0;
        $months = $parts['months'] ?? 0;

        if ($years === 0 && $months === 0) {
            return self::toSeconds($parts, $daySeconds);
        }

        $base = CarbonImmutable::parse(self::REFERENCE_DATE.' 00:00:00', 'UTC');
        $target = $base->addYears($years)->addMonths($months);
        $ymSeconds = (int) ($target->getTimestamp() - $base->getTimestamp());

        $fixed = $parts;
        unset($fixed['years'], $fixed['months']);

        return $ymSeconds + self::toSeconds($fixed, $daySeconds);
    }

    /**
     * Decompose seconds greedily across the provided fixed-length unit list.
     *
     * @param  list<string>  $units
     * @return array<string, int>
     */
    public static function secondsToParts(int $seconds, array $units, int $daySeconds = 86_400): array
    {
        $remaining = max(0, $seconds);
        $effectiveDay = max(1, $daySeconds);
        $multipliers = [
            'weeks' => 7 * $effectiveDay,
            'days' => $effectiveDay,
            'hours' => 3_600,
            'minutes' => 60,
            'seconds' => 1,
        ];

        $result = [];
        foreach (self::DURATION_UNITS as $unit) {
            if (! in_array($unit, $units, true) || ! isset($multipliers[$unit])) {
                continue;
            }

            $factor = $multipliers[$unit];
            $value = intdiv($remaining, $factor);
            $remaining -= $value * $factor;
            $result[$unit] = $value;
        }

        if ($remaining > 0 && in_array('seconds', $units, true)) {
            $result['seconds'] = ($result['seconds'] ?? 0) + $remaining;
        }

        return $result;
    }

    /**
     * Carry over overflow across fixed-length units present in $units (e.g. 90m -> 1h 30m).
     *
     * @param  array<string, int>  $parts
     * @param  list<string>  $units
     * @return array<string, int>
     */
    public static function normalizeParts(array $parts, array $units, int $daySeconds = 86_400): array
    {
        $years = $parts['years'] ?? 0;
        $months = $parts['months'] ?? 0;

        if ($months >= 12 && in_array('years', $units, true)) {
            $years += intdiv($months, 12);
            $months %= 12;
        }

        $fixedOnly = $parts;
        unset($fixedOnly['years'], $fixedOnly['months']);
        $fixedSeconds = self::toSeconds($fixedOnly, $daySeconds);

        $normalized = [];
        if (in_array('years', $units, true) && ($years > 0 || array_key_exists('years', $parts))) {
            $normalized['years'] = $years;
        }
        if (in_array('months', $units, true) && ($months > 0 || array_key_exists('months', $parts))) {
            $normalized['months'] = $months;
        }

        $fixedUnits = array_values(array_filter(
            $units,
            static fn (string $unit): bool => isset(self::FIXED_UNIT_SECONDS[$unit]),
        ));

        foreach (self::secondsToParts($fixedSeconds, $fixedUnits, $daySeconds) as $unit => $value) {
            $normalized[$unit] = $value;
        }

        return $normalized;
    }

    /**
     * @param  array<string, int>  $parts
     */
    public static function formatDurationHuman(array $parts, ?string $locale = null): string
    {
        $labels = [
            'years' => ['year', 'years'],
            'months' => ['month', 'months'],
            'weeks' => ['week', 'weeks'],
            'days' => ['day', 'days'],
            'hours' => ['hour', 'hours'],
            'minutes' => ['minute', 'minutes'],
            'seconds' => ['second', 'seconds'],
        ];

        $segments = [];
        foreach (self::DURATION_UNITS as $unit) {
            $value = $parts[$unit] ?? 0;
            if ($value <= 0) {
                continue;
            }

            [$singular, $plural] = $labels[$unit];
            $segments[] = $value.' '.($value === 1 ? $singular : $plural);
        }

        return $segments === [] ? '0 seconds' : implode(', ', $segments);
    }

    public static function isValidYearMonth(string $value): bool
    {
        if (preg_match('/\A(\d{4})-(0[1-9]|1[0-2])\z/', $value) !== 1) {
            return false;
        }

        return true;
    }

    public static function formatMonth(string $yearMonth, ?string $locale = null): string
    {
        if (! self::isValidYearMonth($yearMonth)) {
            return $yearMonth;
        }

        $date = CarbonImmutable::createFromFormat('!Y-m', $yearMonth, 'UTC');
        if (! $date instanceof CarbonImmutable) {
            return $yearMonth;
        }

        $date = self::applyLocale($date, $locale);

        return $date->translatedFormat('F Y');
    }

    public static function isValidIsoWeek(string $value): bool
    {
        if (preg_match('/\A(\d{4})-W(0[1-9]|[1-4]\d|5[0-3])\z/', $value, $matches) !== 1) {
            return false;
        }

        $year = (int) $matches[1];
        $week = (int) $matches[2];
        if ($year < 1) {
            return false;
        }

        $monday = CarbonImmutable::parse(self::REFERENCE_DATE.' 00:00:00', 'UTC')->setISODate($year, $week);

        return $monday->isoWeekYear === $year && $monday->isoWeek === $week;
    }

    public static function formatIsoWeekRange(string $isoWeek, ?string $locale = null): string
    {
        if (! self::isValidIsoWeek($isoWeek)) {
            return $isoWeek;
        }

        [$yearStr, $weekStr] = explode('-W', $isoWeek);
        $year = (int) $yearStr;
        $week = (int) $weekStr;

        $start = CarbonImmutable::parse(self::REFERENCE_DATE.' 00:00:00', 'UTC')->setISODate($year, $week)->startOfDay();
        $end = $start->addDays(6);

        $start = self::applyLocale($start, $locale);
        $end = self::applyLocale($end, $locale);

        if ($start->month === $end->month && $start->year === $end->year) {
            return sprintf('Week %d, %d–%d %s', $week, $start->day, $end->day, $end->translatedFormat('F Y'));
        }

        if ($start->year === $end->year) {
            return sprintf('Week %d, %s – %s', $week, $start->translatedFormat('j F'), $end->translatedFormat('j F Y'));
        }

        return sprintf('Week %d, %s – %s', $week, $start->translatedFormat('j F Y'), $end->translatedFormat('j F Y'));
    }

    private static function applyLocale(CarbonImmutable $date, ?string $locale): CarbonImmutable
    {
        if ($locale === null || $locale === '') {
            return $date;
        }

        $localized = $date->locale($locale);

        return $localized instanceof CarbonImmutable ? $localized : $date;
    }
}
