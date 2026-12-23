<?php

declare(strict_types=1);

namespace Eidos\Forms\Engine;

use DateTimeImmutable;
use DateTimeZone;
use Eidos\Forms\Conditions\RelativeDate;
use Eidos\Forms\Exceptions\FormulaException;
use stdClass;

/**
 * Normative Engine v2 date/datetime/time parsing, DST-gap forward shifting,
 * ambiguous-earlier offset selection, calendar arithmetic, and locale-data.json formatting.
 */
final class Dates
{
    private const DATE_PATTERN = '/^(\d{4})-(\d{2})-(\d{2})\z/';

    private const DATETIME_PATTERN = '/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})(?::(\d{2})(?:\.(\d{1,6}))?)?(Z|[+-]\d{2}:\d{2})?\z/';

    private const TIME_PATTERN = '/^(\d{2}):(\d{2})(?::(\d{2}))?\z/';

    /**
     * Parse a JSON value (ISO string or RelativeDate array/object) into a typed temporal descriptor.
     *
     * @return array{kind: 'date', days: int, year: int, month: int, day: int}|array{kind: 'datetime', epochMs: int}|array{kind: 'time', seconds: int}|null
     */
    public static function parse(mixed $value, string $timezone, int $nowMs = 0): ?array
    {
        if ($value instanceof RelativeDate) {
            return self::resolveRelative($value->toArray(), $timezone, $nowMs);
        }

        if ($value instanceof stdClass) {
            $value = get_object_vars($value);
        }

        if (is_array($value) && isset($value['relative']) && is_string($value['relative'])) {
            return self::resolveRelative($value, $timezone, $nowMs);
        }

        if (! is_string($value)) {
            return null;
        }

        if (preg_match(self::DATE_PATTERN, $value, $m) === 1) {
            $y = (int) $m[1];
            $mo = (int) $m[2];
            $d = (int) $m[3];

            if (! checkdate($mo, $d, $y)) {
                return null;
            }

            return [
                'kind' => 'date',
                'days' => self::daysFromCivil($y, $mo, $d),
                'year' => $y,
                'month' => $mo,
                'day' => $d,
            ];
        }

        if (preg_match(self::DATETIME_PATTERN, $value, $m) === 1) {
            $y = (int) $m[1];
            $mo = (int) $m[2];
            $d = (int) $m[3];
            $h = (int) $m[4];
            $min = (int) $m[5];
            $sec = isset($m[6]) && $m[6] !== '' ? (int) $m[6] : 0;
            $frac = $m[7] ?? '';
            $offsetToken = $m[8] ?? '';

            if (! checkdate($mo, $d, $y) || $h > 23 || $min > 59 || $sec > 59) {
                return null;
            }

            $ms = $frac !== '' ? (int) substr(str_pad($frac, 3, '0'), 0, 3) : 0;
            $localDays = self::daysFromCivil($y, $mo, $d);
            $localSec = $localDays * 86400 + $h * 3600 + $min * 60 + $sec;

            if ($offsetToken !== '') {
                $offsetSec = self::parseOffsetSeconds($offsetToken);
                if ($offsetSec === null) {
                    return null;
                }
                $utcSec = $localSec - $offsetSec;
            } else {
                $utcSec = self::resolveLocalToUtcSeconds($localSec, $timezone);
            }

            return [
                'kind' => 'datetime',
                'epochMs' => $utcSec * 1000 + $ms,
            ];
        }

        if (preg_match(self::TIME_PATTERN, $value, $m) === 1) {
            $h = (int) $m[1];
            $min = (int) $m[2];
            $sec = isset($m[3]) ? (int) $m[3] : 0;

            if ($h > 23 || $min > 59 || $sec > 59) {
                return null;
            }

            return [
                'kind' => 'time',
                'seconds' => $h * 3600 + $min * 60 + $sec,
            ];
        }

        return null;
    }

    /**
     * Compare two parsed temporal operands using E10 §2 granularity rules.
     *
     * @param  array{kind: 'date', days: int, year: int, month: int, day: int}|array{kind: 'datetime', epochMs: int}|array{kind: 'time', seconds: int}  $a
     * @param  array{kind: 'date', days: int, year: int, month: int, day: int}|array{kind: 'datetime', epochMs: int}|array{kind: 'time', seconds: int}  $b
     */
    public static function compare(array $a, array $b, string $timezone): ?int
    {
        if ($a['kind'] === 'time' || $b['kind'] === 'time') {
            if ($a['kind'] !== 'time' || $b['kind'] !== 'time') {
                return null;
            }

            return $a['seconds'] <=> $b['seconds'];
        }

        if ($a['kind'] === 'datetime' && $b['kind'] === 'datetime') {
            return $a['epochMs'] <=> $b['epochMs'];
        }

        $daysA = $a['kind'] === 'date' ? $a['days'] : self::epochMsToLocalDays($a['epochMs'], $timezone);
        $daysB = $b['kind'] === 'date' ? $b['days'] : self::epochMsToLocalDays($b['epochMs'], $timezone);

        return $daysA <=> $daysB;
    }

    /**
     * Convert an operand (`date` or `datetime`) to its local calendar day count in `$timezone`.
     */
    public static function toLocalDays(mixed $value, string $timezone, int $nowMs = 0): ?int
    {
        $parsed = self::parse($value, $timezone, $nowMs);
        if ($parsed === null || $parsed['kind'] === 'time') {
            return null;
        }

        return $parsed['kind'] === 'date'
            ? $parsed['days']
            : self::epochMsToLocalDays($parsed['epochMs'], $timezone);
    }

    public static function epochMsToLocalDays(int $epochMs, string $timezone): int
    {
        $parts = self::localPartsFromUtcMs($epochMs, $timezone);

        return self::daysFromCivil($parts['year'], $parts['month'], $parts['day']);
    }

    public static function formatDateFromDays(int $days): string
    {
        $civil = self::civilFromDays($days);

        return sprintf('%04d-%02d-%02d', $civil['year'], $civil['month'], $civil['day']);
    }

    public static function formatUtcIsoMs(int $epochMs): string
    {
        $sec = intdiv($epochMs, 1000);
        $ms = $epochMs - $sec * 1000;
        if ($ms < 0) {
            $ms += 1000;
            $sec -= 1;
        }

        $days = intdiv($sec, 86400);
        $sod = $sec - $days * 86400;
        if ($sod < 0) {
            $sod += 86400;
            $days -= 1;
        }

        $civil = self::civilFromDays($days);
        $hour = intdiv($sod, 3600);
        $minute = intdiv($sod % 3600, 60);
        $second = $sod % 60;

        return sprintf(
            '%04d-%02d-%02dT%02d:%02d:%02d.%03dZ',
            $civil['year'],
            $civil['month'],
            $civil['day'],
            $hour,
            $minute,
            $second,
            $ms,
        );
    }

    /**
     * Add `$days` to a date (calendar arithmetic) or datetime (UTC instant + n * 86,400 s).
     */
    public static function addDays(mixed $value, float $n, string $timezone, int $nowMs = 0): ?string
    {
        if (! is_finite($n)) {
            return null;
        }

        $parsed = self::parse($value, $timezone, $nowMs);
        if ($parsed === null || $parsed['kind'] === 'time') {
            return null;
        }

        $truncated = $n >= 0.0 ? floor($n) : ceil($n);
        if (abs($truncated) > 3650000.0) {
            return null;
        }

        $days = (int) $truncated;

        if ($parsed['kind'] === 'date') {
            return self::formatDateFromDays($parsed['days'] + $days);
        }

        return self::formatUtcIsoMs($parsed['epochMs'] + $days * 86400000);
    }

    /**
     * Signed integer day difference `b - a` using local calendar dates in `$timezone`.
     */
    public static function diffDays(mixed $a, mixed $b, string $timezone, int $nowMs = 0): ?int
    {
        $daysA = self::toLocalDays($a, $timezone, $nowMs);
        $daysB = self::toLocalDays($b, $timezone, $nowMs);

        if ($daysA === null || $daysB === null) {
            return null;
        }

        return $daysB - $daysA;
    }

    /**
     * Signed whole years between two dates/datetimes (E10 §5.3).
     */
    public static function diffYears(mixed $a, mixed $b, string $timezone, int $nowMs = 0): ?int
    {
        $daysA = self::toLocalDays($a, $timezone, $nowMs);
        $daysB = self::toLocalDays($b, $timezone, $nowMs);

        if ($daysA === null || $daysB === null) {
            return null;
        }

        $ca = self::civilFromDays($daysA);
        $cb = self::civilFromDays($daysB);

        if ($daysB >= $daysA) {
            return self::wholeYearsAscending($ca, $cb);
        }

        return -self::wholeYearsAscending($cb, $ca);
    }

    /**
     * Validate a literal format_date pattern. Throws FormulaException('E_FORMAT') on invalid tokens or unclosed quotes.
     */
    public static function validateFormatPattern(string $pattern): void
    {
        $tokens = self::tokenizeFormatPattern($pattern);
        if ($tokens === null) {
            throw FormulaException::invalidFormat($pattern);
        }
    }

    /**
     * Format a date or datetime value using E10 §5.3 tokens and locale-data.json names.
     */
    public static function formatDate(
        mixed $value,
        string $pattern = 'yyyy-MM-dd',
        ?string $locale = null,
        string $timezone = 'UTC',
        int $nowMs = 0,
        ?LocaleData $localeData = null,
    ): ?string {
        $parsed = self::parse($value, $timezone, $nowMs);
        if ($parsed === null || $parsed['kind'] === 'time') {
            return null;
        }

        $tokens = self::tokenizeFormatPattern($pattern);
        if ($tokens === null) {
            return null;
        }

        if ($parsed['kind'] === 'date') {
            $days = $parsed['days'];
            $parts = [
                'year' => $parsed['year'],
                'month' => $parsed['month'],
                'day' => $parsed['day'],
                'hour' => 0,
                'minute' => 0,
                'second' => 0,
                'ms' => 0,
                'weekday' => (($days % 7) + 11) % 7,
            ];
        } else {
            $parts = self::localPartsFromUtcMs($parsed['epochMs'], $timezone);
        }

        $meta = ($localeData ?? LocaleData::default())->resolve($locale ?? 'en');
        $year = $parts['year'];
        $month = $parts['month'];
        $day = $parts['day'];
        $hour24 = $parts['hour'];
        $hour12 = $hour24 % 12;
        if ($hour12 === 0) {
            $hour12 = 12;
        }
        $minute = $parts['minute'];
        $second = $parts['second'];
        $weekday = $parts['weekday'];

        $output = '';
        foreach ($tokens as $token) {
            if ($token['type'] === 'literal') {
                $output .= $token['value'];

                continue;
            }

            $output .= match ($token['value']) {
                'yyyy' => sprintf('%04d', $year),
                'yy' => sprintf('%02d', abs($year) % 100),
                'MMMM' => $meta['months'][$month - 1] ?? '',
                'MMM' => $meta['monthsShort'][$month - 1] ?? '',
                'MM' => sprintf('%02d', $month),
                'M' => (string) $month,
                'dd' => sprintf('%02d', $day),
                'd' => (string) $day,
                'EEEE' => $meta['weekdays'][$weekday] ?? '',
                'EEE' => $meta['weekdaysShort'][$weekday] ?? '',
                'HH' => sprintf('%02d', $hour24),
                'H' => (string) $hour24,
                'hh' => sprintf('%02d', $hour12),
                'h' => (string) $hour12,
                'mm' => sprintf('%02d', $minute),
                'ss' => sprintf('%02d', $second),
                'a' => $hour24 < 12 ? $meta['am'] : $meta['pm'],
                default => '',
            };
        }

        return $output;
    }

    /**
     * Howard Hinnant's proleptic Gregorian days-since-1970-01-01 algorithm.
     */
    public static function daysFromCivil(int $year, int $month, int $day): int
    {
        $y = $month <= 2 ? $year - 1 : $year;
        $era = intdiv($y >= 0 ? $y : $y - 399, 400);
        $yoe = $y - $era * 400;
        $m = $month + ($month > 2 ? -3 : 9);
        $doy = intdiv(153 * $m + 2, 5) + $day - 1;
        $doe = $yoe * 365 + intdiv($yoe, 4) - intdiv($yoe, 100) + $doy;

        return $era * 146097 + $doe - 719468;
    }

    /**
     * Inverse of daysFromCivil().
     *
     * @return array{year: int, month: int, day: int}
     */
    public static function civilFromDays(int $days): array
    {
        $z = $days + 719468;
        $era = intdiv($z >= 0 ? $z : $z - 146096, 146097);
        $doe = $z - $era * 146097;
        $yoe = intdiv($doe - intdiv($doe, 1460) + intdiv($doe, 36524) - intdiv($doe, 146096), 365);
        $y = $yoe + $era * 400;
        $doy = $doe - (365 * $yoe + intdiv($yoe, 4) - intdiv($yoe, 100));
        $mp = intdiv(5 * $doy + 2, 153);
        $day = $doy - intdiv(153 * $mp + 2, 5) + 1;
        $month = $mp + ($mp < 10 ? 3 : -9);
        $year = $y + ($month <= 2 ? 1 : 0);

        return ['year' => $year, 'month' => $month, 'day' => $day];
    }

    /**
     * @return array{year: int, month: int, day: int, hour: int, minute: int, second: int, ms: int, weekday: int}
     */
    public static function localPartsFromUtcMs(int $epochMs, string $timezone): array
    {
        $sec = intdiv($epochMs, 1000);
        $ms = $epochMs - $sec * 1000;
        if ($ms < 0) {
            $ms += 1000;
            $sec -= 1;
        }

        $tz = self::resolveTimeZone($timezone);
        $offset = $tz->getOffset(new DateTimeImmutable('@'.$sec));
        $localSec = $sec + $offset;

        $days = intdiv($localSec, 86400);
        $sod = $localSec - $days * 86400;
        if ($sod < 0) {
            $sod += 86400;
            $days -= 1;
        }

        $civil = self::civilFromDays($days);

        return [
            'year' => $civil['year'],
            'month' => $civil['month'],
            'day' => $civil['day'],
            'hour' => intdiv($sod, 3600),
            'minute' => intdiv($sod % 3600, 60),
            'second' => $sod % 60,
            'ms' => $ms,
            'weekday' => (($days % 7) + 11) % 7,
        ];
    }

    /**
     * Interpret a naive local timestamp (seconds since 1970-01-01T00:00:00 local) in `$timezone`:
     * - ambiguous local times pick the earlier UTC instant (earlier offset);
     * - DST-gap local times shift forward by the gap size (`localSec - offBefore`).
     */
    private static function resolveLocalToUtcSeconds(int $localSec, string $timezone): int
    {
        $tz = self::resolveTimeZone($timezone);
        if ($tz->getName() === 'UTC') {
            return $localSec;
        }

        $windowStart = $localSec - 172800;
        $windowEnd = $localSec + 172800;
        $transitions = $tz->getTransitions($windowStart, $windowEnd);

        if ($transitions === []) {
            $offset = $tz->getOffset(new DateTimeImmutable('@'.$localSec));

            return $localSec - $offset;
        }

        $count = count($transitions);
        $validCandidates = [];

        for ($i = 0; $i < $count; $i++) {
            $spanStart = $i === 0 ? PHP_INT_MIN : (int) $transitions[$i]['ts'];
            $spanEnd = $i + 1 < $count ? (int) $transitions[$i + 1]['ts'] : PHP_INT_MAX;
            $offset = (int) $transitions[$i]['offset'];

            $candidate = $localSec - $offset;
            if ($candidate >= $spanStart && $candidate < $spanEnd) {
                $validCandidates[] = $candidate;
            }
        }

        if ($validCandidates !== []) {
            return min($validCandidates);
        }

        // DST gap: find transition where localSec falls in [ts + offBefore, ts + offAfter).
        for ($i = 1; $i < $count; $i++) {
            $ts = (int) $transitions[$i]['ts'];
            $offBefore = (int) $transitions[$i - 1]['offset'];
            $offAfter = (int) $transitions[$i]['offset'];

            if ($offAfter > $offBefore) {
                $gapStartLocal = $ts + $offBefore;
                $gapEndLocal = $ts + $offAfter;
                if ($localSec >= $gapStartLocal && $localSec < $gapEndLocal) {
                    return $localSec - $offBefore;
                }
            }
        }

        $fallbackOffset = $tz->getOffset(new DateTimeImmutable('@'.$localSec));

        return $localSec - $fallbackOffset;
    }

    /**
     * @param  array<mixed, mixed>  $relative
     * @return array{kind: 'date', days: int, year: int, month: int, day: int}|array{kind: 'datetime', epochMs: int}|null
     */
    private static function resolveRelative(array $relative, string $timezone, int $nowMs): ?array
    {
        $type = $relative['relative'] ?? null;

        if ($type === 'today') {
            $offsetDays = $relative['offsetDays'] ?? 0;
            if (! is_int($offsetDays) && ! is_float($offsetDays)) {
                return null;
            }
            if (! is_finite((float) $offsetDays)) {
                return null;
            }

            $baseDays = self::epochMsToLocalDays($nowMs, $timezone);
            $truncated = $offsetDays >= 0 ? (int) floor((float) $offsetDays) : (int) ceil((float) $offsetDays);
            $targetDays = $baseDays + $truncated;
            $civil = self::civilFromDays($targetDays);

            return [
                'kind' => 'date',
                'days' => $targetDays,
                'year' => $civil['year'],
                'month' => $civil['month'],
                'day' => $civil['day'],
            ];
        }

        if ($type === 'now') {
            $offsetMinutes = $relative['offsetMinutes'] ?? 0;
            if (! is_int($offsetMinutes) && ! is_float($offsetMinutes)) {
                return null;
            }
            if (! is_finite((float) $offsetMinutes)) {
                return null;
            }

            $truncated = $offsetMinutes >= 0 ? (int) floor((float) $offsetMinutes) : (int) ceil((float) $offsetMinutes);

            return [
                'kind' => 'datetime',
                'epochMs' => $nowMs + $truncated * 60000,
            ];
        }

        return null;
    }

    private static function parseOffsetSeconds(string $offset): ?int
    {
        if ($offset === 'Z') {
            return 0;
        }

        if (preg_match('/^([+-])(\d{2}):(\d{2})\z/', $offset, $m) !== 1) {
            return null;
        }

        $sign = $m[1] === '+' ? 1 : -1;
        $hours = (int) $m[2];
        $minutes = (int) $m[3];

        if ($hours > 23 || $minutes > 59) {
            return null;
        }

        return $sign * ($hours * 3600 + $minutes * 60);
    }

    private static function resolveTimeZone(string $timezone): DateTimeZone
    {
        if ($timezone === '' || $timezone === 'UTC') {
            return new DateTimeZone('UTC');
        }

        try {
            return new DateTimeZone($timezone);
        } catch (\Throwable) {
            return new DateTimeZone('UTC');
        }
    }

    /**
     * @param  array{year: int, month: int, day: int}  $a
     * @param  array{year: int, month: int, day: int}  $b
     */
    private static function wholeYearsAscending(array $a, array $b): int
    {
        $years = $b['year'] - $a['year'];
        if ($b['month'] < $a['month'] || ($b['month'] === $a['month'] && $b['day'] < $a['day'])) {
            $years--;
        }

        return $years;
    }

    /**
     * @return list<array{type: 'token'|'literal', value: string}>|null
     */
    private static function tokenizeFormatPattern(string $pattern): ?array
    {
        $tokens = [];
        $len = strlen($pattern);
        $i = 0;

        while ($i < $len) {
            $ch = $pattern[$i];

            if ($ch === "'") {
                $i++;
                if ($i < $len && $pattern[$i] === "'") {
                    $tokens[] = ['type' => 'literal', 'value' => "'"];
                    $i++;

                    continue;
                }

                $literal = '';
                $closed = false;
                while ($i < $len) {
                    if ($pattern[$i] === "'") {
                        if ($i + 1 < $len && $pattern[$i + 1] === "'") {
                            $literal .= "'";
                            $i += 2;

                            continue;
                        }
                        $closed = true;
                        $i++;
                        break;
                    }
                    $literal .= $pattern[$i];
                    $i++;
                }

                if (! $closed) {
                    return null;
                }

                if ($literal !== '') {
                    $tokens[] = ['type' => 'literal', 'value' => $literal];
                }

                continue;
            }

            if (($ch >= 'A' && $ch <= 'Z') || ($ch >= 'a' && $ch <= 'z')) {
                $start = $i;
                while ($i < $len && $pattern[$i] === $ch) {
                    $i++;
                }
                $run = substr($pattern, $start, $i - $start);
                if (! self::isValidFormatToken($run)) {
                    return null;
                }

                $tokens[] = ['type' => 'token', 'value' => $run];

                continue;
            }

            $tokens[] = ['type' => 'literal', 'value' => $ch];
            $i++;
        }

        return $tokens;
    }

    private static function isValidFormatToken(string $token): bool
    {
        return in_array($token, [
            'yyyy', 'yy',
            'MMMM', 'MMM', 'MM', 'M',
            'dd', 'd',
            'EEEE', 'EEE',
            'HH', 'H',
            'hh', 'h',
            'mm', 'ss',
            'a',
        ], true);
    }
}
