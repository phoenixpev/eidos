<?php

declare(strict_types=1);

namespace Eidos\Forms\Recurrence;

/**
 * Package-owned human-readable RRULE summarizer mirroring TS `summarizeRecurrence()`
 * character-for-character across E10 parity fixtures.
 */
final class RecurrenceSummarizer
{
    /** @var array<string, string> */
    private const array WEEKDAY_NAMES = [
        'MO' => 'Monday',
        'TU' => 'Tuesday',
        'WE' => 'Wednesday',
        'TH' => 'Thursday',
        'FR' => 'Friday',
        'SA' => 'Saturday',
        'SU' => 'Sunday',
    ];

    /** @var array<int, string> */
    private const array MONTH_NAMES = [
        1 => 'January',
        2 => 'February',
        3 => 'March',
        4 => 'April',
        5 => 'May',
        6 => 'June',
        7 => 'July',
        8 => 'August',
        9 => 'September',
        10 => 'October',
        11 => 'November',
        12 => 'December',
    ];

    /** @var array<int, string> */
    private const array ORDINAL_NAMES = [
        '1' => 'first',
        '2' => 'second',
        '3' => 'third',
        '4' => 'fourth',
        '5' => 'fifth',
        '-1' => 'last',
    ];

    /** @var list<string> */
    private const array WEEKDAY_ORDER = ['MO', 'TU', 'WE', 'TH', 'FR', 'SA', 'SU'];

    public function __construct(
        private readonly RecurrenceEngine $engine = new RecurrenceEngine,
    ) {}

    public function summarize(string $rrule, bool $allDay = false, ?string $tzid = null, int $exdatesCount = 0): string
    {
        $parsed = $this->engine->parse($rrule);
        $interval = $parsed['interval'];
        $freq = $parsed['freq'];

        $phrase = match ($freq) {
            'MINUTELY' => $interval === 1 ? 'Every minute' : "Every {$interval} minutes",
            'HOURLY' => $interval === 1 ? 'Every hour' : "Every {$interval} hours",
            'DAILY' => $interval === 1 ? 'Every day' : "Every {$interval} days",
            'WEEKLY' => $this->weeklyPhrase($interval, $parsed['byday']),
            'MONTHLY' => $this->monthlyPhrase($interval, $parsed['bymonthday'], $parsed['byday']),
            'YEARLY' => $this->yearlyPhrase($interval, $parsed['bymonth'], $parsed['bymonthday'], $parsed['byday']),
            default => "Every {$interval} ".strtolower($freq),
        };

        if ($parsed['count'] !== null) {
            $unit = $parsed['count'] === 1 ? 'time' : 'times';
            $phrase .= ", {$parsed['count']} {$unit}";
        } elseif ($parsed['until'] !== null) {
            $untilDate = $this->formatUntilDate($parsed['until'], $allDay, $tzid);
            $phrase .= ", until {$untilDate}";
        }

        if ($exdatesCount > 0) {
            $phrase .= $exdatesCount === 1
                ? ', excluding 1 date'
                : ", excluding {$exdatesCount} dates";
        }

        return $phrase;
    }

    /**
     * @param  list<string>  $byday
     */
    private function weeklyPhrase(int $interval, array $byday): string
    {
        $base = $interval === 1 ? 'Every week' : "Every {$interval} weeks";
        if ($byday === []) {
            return $base;
        }

        $codes = [];
        foreach ($byday as $token) {
            $code = substr($token, -2);
            if (isset(self::WEEKDAY_NAMES[$code]) && ! in_array($code, $codes, true)) {
                $codes[] = $code;
            }
        }

        usort($codes, static fn (string $a, string $b): int => (array_search($a, self::WEEKDAY_ORDER, true) ?: 0) <=> (array_search($b, self::WEEKDAY_ORDER, true) ?: 0));
        $names = array_map(static fn (string $code): string => self::WEEKDAY_NAMES[$code], $codes);

        return $base.' on '.$this->joinList($names);
    }

    /**
     * @param  list<int>  $bymonthday
     * @param  list<string>  $byday
     */
    private function monthlyPhrase(int $interval, array $bymonthday, array $byday): string
    {
        $base = $interval === 1 ? 'Every month' : "Every {$interval} months";

        if ($byday !== []) {
            $first = $byday[0];
            if (preg_match('/\A(-?[1-5])?(MO|TU|WE|TH|FR|SA|SU)\z/', $first, $matches) === 1) {
                $weekday = self::WEEKDAY_NAMES[$matches[2]];
                $ordinal = $matches[1] !== '' ? (self::ORDINAL_NAMES[(int) $matches[1]] ?? $matches[1]) : null;
                if ($ordinal !== null) {
                    return "{$base} on the {$ordinal} {$weekday}";
                }

                $names = array_map(
                    static fn (string $tok): string => self::WEEKDAY_NAMES[substr($tok, -2)] ?? $tok,
                    $byday,
                );

                return $base.' on '.$this->joinList($names);
            }
        }

        if ($bymonthday !== []) {
            if ($bymonthday === [-1]) {
                return "{$base} on the last day";
            }

            if ($bymonthday === [31]) {
                return "{$base} on day 31 (months without day 31 are skipped)";
            }

            $labels = array_map(
                static fn (int $d): string => $d === -1 ? 'the last day' : (string) $d,
                $bymonthday,
            );

            return $base.' on day '.$this->joinList($labels);
        }

        return $base;
    }

    /**
     * @param  list<int>  $bymonth
     * @param  list<int>  $bymonthday
     * @param  list<string>  $byday
     */
    private function yearlyPhrase(int $interval, array $bymonth, array $bymonthday, array $byday): string
    {
        $base = $interval === 1 ? 'Every year' : "Every {$interval} years";
        if ($bymonth === []) {
            return $base;
        }

        $monthNames = array_map(
            static fn (int $m): string => self::MONTH_NAMES[$m] ?? (string) $m,
            $bymonth,
        );

        if (count($bymonth) === 1 && count($bymonthday) === 1) {
            return "{$base} on {$bymonthday[0]} {$monthNames[0]}";
        }

        if (count($bymonth) === 1 && $byday !== []) {
            $first = $byday[0];
            if (preg_match('/\A(-?[1-5])(MO|TU|WE|TH|FR|SA|SU)\z/', $first, $matches) === 1) {
                $ordinal = self::ORDINAL_NAMES[(int) $matches[1]] ?? $matches[1];
                $weekday = self::WEEKDAY_NAMES[$matches[2]];

                return "{$base} on the {$ordinal} {$weekday} of {$monthNames[0]}";
            }
        }

        return $base.' in '.$this->joinList($monthNames);
    }

    private function formatUntilDate(string $until, bool $allDay = false, ?string $tzid = null): string
    {
        $isoDate = substr($until, 0, 8);
        if (strlen($isoDate) !== 8) {
            return $until;
        }

        $year = (int) substr($isoDate, 0, 4);
        $month = (int) substr($isoDate, 4, 2);
        $day = (int) substr($isoDate, 6, 2);

        if (! $allDay && $tzid !== null && $tzid !== '' && str_ends_with($until, 'Z') && strlen($until) === 16) {
            try {
                $dt = \DateTimeImmutable::createFromFormat('Ymd\THis\Z', $until, new \DateTimeZone('UTC'));
                if ($dt !== false) {
                    $local = $dt->setTimezone(new \DateTimeZone($tzid));
                    $year = (int) $local->format('Y');
                    $month = (int) $local->format('n');
                    $day = (int) $local->format('j');
                }
            } catch (\Throwable) {
                // Fall back to raw UTC date digits on invalid timezone identifier.
            }
        }

        $monthName = self::MONTH_NAMES[$month] ?? null;
        if ($monthName === null) {
            return substr($isoDate, 0, 4).'-'.substr($isoDate, 4, 2).'-'.substr($isoDate, 6, 2);
        }

        return "{$day} {$monthName} {$year}";
    }

    /**
     * @param  list<string>  $items
     */
    private function joinList(array $items): string
    {
        $count = count($items);
        if ($count === 0) {
            return '';
        }
        if ($count === 1) {
            return $items[0];
        }
        if ($count === 2) {
            return $items[0].' and '.$items[1];
        }

        $last = array_pop($items);

        return implode(', ', $items).' and '.$last;
    }
}
