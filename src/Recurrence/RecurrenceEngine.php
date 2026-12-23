<?php

declare(strict_types=1);

namespace Eidos\Forms\Recurrence;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Package-owned, zero-dependency RFC 5545 §3.3.10 RRULE parser, canonicalizer,
 * and bounded DST-safe expander.
 */
final class RecurrenceEngine
{
    public const int MAX_RULE_LENGTH = 1000;

    public const int MAX_EXDATES = 100;

    private const float MAX_EXPANSION_SECONDS = 0.045;

    /** @var list<string> */
    private const array CANONICAL_ORDER = [
        'FREQ',
        'INTERVAL',
        'BYMONTH',
        'BYMONTHDAY',
        'BYDAY',
        'BYSETPOS',
        'COUNT',
        'UNTIL',
        'WKST',
    ];

    /** @var list<string> */
    private const array VALID_FREQS = ['MINUTELY', 'HOURLY', 'DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY'];

    /** @var list<string> */
    private const array VALID_DAYS = ['MO', 'TU', 'WE', 'TH', 'FR', 'SA', 'SU'];

    /** @var array<string, int> */
    private const array DAY_TO_ISO = [
        'MO' => 1,
        'TU' => 2,
        'WE' => 3,
        'TH' => 4,
        'FR' => 5,
        'SA' => 6,
        'SU' => 7,
    ];

    /**
     * Parse an RFC 5545 RRULE string into structured parts.
     *
     * @return array{
     *     freq: string,
     *     interval: int,
     *     bymonth: list<int>,
     *     bymonthday: list<int>,
     *     byday: list<string>,
     *     bysetpos: list<int>,
     *     count: int|null,
     *     until: string|null,
     *     wkst: string|null,
     * }
     *
     * @throws InvalidArgumentException
     */
    public function parse(string $rrule): array
    {
        $trimmed = trim($rrule);
        if (str_starts_with(strtoupper($trimmed), 'RRULE:')) {
            $trimmed = substr($trimmed, 6);
        }

        if ($trimmed === '' || strlen($trimmed) > self::MAX_RULE_LENGTH) {
            throw new InvalidArgumentException('The recurrence rule is empty or exceeds the maximum allowed length.');
        }

        $rawParts = [];
        foreach (explode(';', $trimmed) as $segment) {
            $segment = trim($segment);
            if ($segment === '') {
                continue;
            }

            $eq = strpos($segment, '=');
            if ($eq === false || $eq === 0) {
                throw new InvalidArgumentException("Malformed RRULE segment [{$segment}].");
            }

            $key = strtoupper(trim(substr($segment, 0, $eq)));
            $val = strtoupper(trim(substr($segment, $eq + 1)));
            if (! in_array($key, self::CANONICAL_ORDER, true)) {
                throw new InvalidArgumentException("Unsupported RRULE part [{$key}].");
            }

            if (array_key_exists($key, $rawParts)) {
                throw new InvalidArgumentException("Duplicate RRULE part [{$key}].");
            }

            $rawParts[$key] = $val;
        }

        $freq = $rawParts['FREQ'] ?? '';
        if (! in_array($freq, self::VALID_FREQS, true)) {
            throw new InvalidArgumentException("Invalid RRULE frequency [{$freq}].");
        }

        if (isset($rawParts['COUNT'], $rawParts['UNTIL'])) {
            throw new InvalidArgumentException('COUNT and UNTIL are mutually exclusive in RFC 5545.');
        }

        $interval = 1;
        if (isset($rawParts['INTERVAL'])) {
            if (preg_match('/\A[1-9]\d{0,4}\z/', $rawParts['INTERVAL']) !== 1) {
                throw new InvalidArgumentException('INTERVAL must be a positive integer.');
            }
            $interval = (int) $rawParts['INTERVAL'];
        }

        $bymonth = $this->parseIntList($rawParts['BYMONTH'] ?? null, 1, 12, allowNegative: false, label: 'BYMONTH');
        $bymonthday = $this->parseIntList($rawParts['BYMONTHDAY'] ?? null, 1, 31, allowNegative: true, label: 'BYMONTHDAY');
        $bysetpos = $this->parseIntList($rawParts['BYSETPOS'] ?? null, 1, 366, allowNegative: true, label: 'BYSETPOS');

        $byday = [];
        if (isset($rawParts['BYDAY'])) {
            foreach (explode(',', $rawParts['BYDAY']) as $token) {
                $token = trim($token);
                if (preg_match('/\A([+-]?[1-5])?(MO|TU|WE|TH|FR|SA|SU)\z/', $token) !== 1) {
                    throw new InvalidArgumentException("Invalid BYDAY token [{$token}].");
                }
                if (preg_match('/\A\+(.*)\z/', $token, $plusMatch) === 1) {
                    $token = $plusMatch[1];
                }
                if (! in_array($token, $byday, true)) {
                    $byday[] = $token;
                }
            }
        }

        $count = null;
        if (isset($rawParts['COUNT'])) {
            if (preg_match('/\A[1-9]\d{0,6}\z/', $rawParts['COUNT']) !== 1) {
                throw new InvalidArgumentException('COUNT must be a positive integer.');
            }
            $count = (int) $rawParts['COUNT'];
        }

        $until = null;
        if (isset($rawParts['UNTIL'])) {
            $candidate = $rawParts['UNTIL'];
            if (preg_match('/\A\d{8}(?:T\d{6}Z?)?\z/', $candidate) !== 1) {
                throw new InvalidArgumentException("Invalid UNTIL format [{$candidate}].");
            }
            $until = $candidate;
        }

        $wkst = null;
        if (isset($rawParts['WKST'])) {
            if (! in_array($rawParts['WKST'], self::VALID_DAYS, true)) {
                throw new InvalidArgumentException("Invalid WKST [{$rawParts['WKST']}].");
            }
            $wkst = $rawParts['WKST'];
        }

        return [
            'freq' => $freq,
            'interval' => $interval,
            'bymonth' => $bymonth,
            'bymonthday' => $bymonthday,
            'byday' => $byday,
            'bysetpos' => $bysetpos,
            'count' => $count,
            'until' => $until,
            'wkst' => $wkst,
        ];
    }

    /**
     * Canonicalize an RRULE string to `FREQ;INTERVAL;BYMONTH;BYMONTHDAY;BYDAY;BYSETPOS;COUNT|UNTIL;WKST`.
     */
    public function canonicalize(string $rrule, bool $allDay = false, ?string $tzid = null): string
    {
        $parsed = $this->parse($rrule);

        $parts = ['FREQ='.$parsed['freq']];
        $parts[] = 'INTERVAL='.$parsed['interval'];

        if ($parsed['bymonth'] !== []) {
            $months = $parsed['bymonth'];
            sort($months);
            $parts[] = 'BYMONTH='.implode(',', $months);
        }

        if ($parsed['bymonthday'] !== []) {
            $days = $parsed['bymonthday'];
            sort($days);
            $parts[] = 'BYMONTHDAY='.implode(',', $days);
        }

        if ($parsed['byday'] !== []) {
            $byday = $parsed['byday'];
            if ($parsed['freq'] === 'WEEKLY') {
                usort($byday, static function (string $a, string $b): int {
                    $dayA = substr($a, -2);
                    $dayB = substr($b, -2);

                    return (self::DAY_TO_ISO[$dayA] ?? 9) <=> (self::DAY_TO_ISO[$dayB] ?? 9);
                });
            }
            $parts[] = 'BYDAY='.implode(',', $byday);
        }

        if ($parsed['bysetpos'] !== []) {
            $setpos = $parsed['bysetpos'];
            sort($setpos);
            $parts[] = 'BYSETPOS='.implode(',', $setpos);
        }

        if ($parsed['count'] !== null) {
            $parts[] = 'COUNT='.$parsed['count'];
        } elseif ($parsed['until'] !== null) {
            $parts[] = 'UNTIL='.$this->canonicalizeUntil($parsed['until'], $allDay, $tzid);
        }

        if ($parsed['wkst'] !== null) {
            $parts[] = 'WKST='.$parsed['wkst'];
        }

        return implode(';', $parts);
    }

    /**
     * Expand occurrences up to `$maxCount`, stopping early on count, UNTIL, span, or time budget (< 50 ms).
     *
     * @param  list<string>  $exdates
     * @return array{occurrences: list<DateTimeImmutable>, truncated: bool, timedOut: bool}
     */
    public function expand(
        string $dtstart,
        string $rrule,
        ?string $tzid = null,
        bool $allDay = false,
        int $maxCount = 500,
        ?DateTimeImmutable $maxEnd = null,
        array $exdates = [],
    ): array {
        $parsed = $this->parse($rrule);
        $zone = $this->resolveTimezone($tzid, $allDay);
        $start = $this->parseDateTime($dtstart, $zone, $allDay);
        $untilDt = $parsed['until'] !== null ? $this->parseUntil($parsed['until'], $zone, $allDay) : null;

        $exdateLookup = [];
        foreach (array_slice($exdates, 0, self::MAX_EXDATES) as $rawEx) {
            try {
                $exDt = $this->parseDateTime($rawEx, $zone, $allDay);
                $exdateLookup[$this->dateKey($exDt, $allDay)] = true;
            } catch (InvalidArgumentException) {
                // Non-matching / invalid exdates are skipped.
            }
        }

        $targetLimit = $parsed['count'] !== null
            ? min($parsed['count'], $maxCount)
            : $maxCount;

        $wallTime = [
            (int) $start->format('H'),
            (int) $start->format('i'),
            (int) $start->format('s'),
        ];

        $startedAtNs = hrtime(true);
        $occurrences = [];
        $totalMatched = 0;
        $truncated = false;
        $timedOut = false;
        $iterations = 0;
        $maxIterations = 2500;
        $interval = $parsed['interval'];
        $freq = $parsed['freq'];

        while ($iterations < $maxIterations) {
            if (((hrtime(true) - $startedAtNs) / 1_000_000_000) >= self::MAX_EXPANSION_SECONDS) {
                $timedOut = true;
                $truncated = true;

                break;
            }

            $candidates = $this->candidatesForStep($start, $freq, $interval * $iterations, $parsed, $zone, $wallTime, $allDay, $startedAtNs, $timedOut);
            if ($timedOut) {
                $truncated = true;

                break;
            }
            $stepBeyondBoundary = false;

            foreach ($candidates as $candidate) {
                if ($candidate < $start) {
                    continue;
                }

                if ($untilDt !== null && $candidate > $untilDt) {
                    $stepBeyondBoundary = true;

                    break;
                }

                if ($maxEnd !== null && $candidate > $maxEnd) {
                    $stepBeyondBoundary = true;
                    $truncated = true;

                    break;
                }

                $totalMatched++;
                $key = $this->dateKey($candidate, $allDay);
                if (! isset($exdateLookup[$key])) {
                    $occurrences[] = $candidate;
                }

                if ($parsed['count'] !== null && $totalMatched >= $parsed['count']) {
                    return [
                        'occurrences' => $occurrences,
                        'truncated' => $totalMatched > $maxCount,
                        'timedOut' => false,
                    ];
                }

                if (count($occurrences) >= $targetLimit) {
                    $truncated = true;

                    break 2;
                }
            }

            if ($stepBeyondBoundary) {
                break;
            }

            $iterations++;
        }

        if ($iterations >= $maxIterations) {
            $truncated = true;
        }

        return [
            'occurrences' => $occurrences,
            'truncated' => $truncated,
            'timedOut' => $timedOut,
        ];
    }

    /**
     * Format canonical Object or ICalendar representation.
     *
     * @param  list<string>  $exdates
     */
    public function toICalendar(string $dtstart, string $rrule, ?string $tzid = null, bool $allDay = false, array $exdates = []): string
    {
        $zone = $this->resolveTimezone($tzid, $allDay);
        $start = $this->parseDateTime($dtstart, $zone, $allDay);
        $canonicalRule = $this->canonicalize($rrule, $allDay, $allDay ? null : $zone->getName());

        $lines = [];
        if ($allDay) {
            $lines[] = 'DTSTART;VALUE=DATE:'.$start->format('Ymd');
        } else {
            $lines[] = 'DTSTART;TZID='.$zone->getName().':'.$start->format('Ymd\THis');
        }

        $lines[] = 'RRULE:'.$canonicalRule;

        foreach (array_slice($exdates, 0, self::MAX_EXDATES) as $rawEx) {
            try {
                $ex = $this->parseDateTime($rawEx, $zone, $allDay);
                $lines[] = $allDay
                    ? 'EXDATE;VALUE=DATE:'.$ex->format('Ymd')
                    : 'EXDATE;TZID='.$zone->getName().':'.$ex->format('Ymd\THis');
            } catch (InvalidArgumentException) {
                // Skip invalid exdate entries.
            }
        }

        return implode("\r\n", $lines);
    }

    public function canonicalizeUntil(string $until, bool $allDay, ?string $tzid): string
    {
        if ($allDay) {
            return substr($until, 0, 8);
        }

        if (str_ends_with($until, 'Z')) {
            return $until;
        }

        $zone = $this->resolveTimezone($tzid, false);
        if (strlen($until) === 8) {
            $local = DateTimeImmutable::createFromFormat('!Ymd', $until, $zone);
            if ($local === false) {
                return $until;
            }
            $endOfDay = $local->setTime(23, 59, 59)->setTimezone(new DateTimeZone('UTC'));

            return $endOfDay->format('Ymd\THis\Z');
        }

        $local = DateTimeImmutable::createFromFormat('Ymd\THis', $until, $zone);
        if ($local === false) {
            return $until;
        }

        return $local->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z');
    }

    public function parseDateTime(string $value, DateTimeZone $zone, bool $allDay): DateTimeImmutable
    {
        $trimmed = trim($value);
        if ($allDay) {
            $dt = DateTimeImmutable::createFromFormat('!Y-m-d', substr($trimmed, 0, 10), $zone)
                ?: DateTimeImmutable::createFromFormat('!Ymd', substr($trimmed, 0, 8), $zone);
            if ($dt === false) {
                throw new InvalidArgumentException("Invalid date value [{$value}].");
            }

            return $dt;
        }

        if (preg_match('/\A\d{8}T\d{6}Z?\z/', $trimmed) === 1) {
            $parseZone = str_ends_with($trimmed, 'Z') ? new DateTimeZone('UTC') : $zone;
            $dt = DateTimeImmutable::createFromFormat('Ymd\THis', rtrim($trimmed, 'Z'), $parseZone);
            if ($dt === false) {
                throw new InvalidArgumentException("Invalid datetime value [{$value}].");
            }

            return $dt->setTimezone($zone);
        }

        try {
            $dt = new DateTimeImmutable($trimmed, $zone);

            return $dt->setTimezone($zone);
        } catch (\Exception $exception) {
            throw new InvalidArgumentException("Invalid datetime value [{$value}].", 0, $exception);
        }
    }

    public function resolveTimezone(?string $tzid, bool $allDay): DateTimeZone
    {
        if ($allDay || $tzid === null || trim($tzid) === '') {
            return new DateTimeZone('UTC');
        }

        $trimmed = trim($tzid);
        if (! in_array($trimmed, timezone_identifiers_list(), true)) {
            throw new InvalidArgumentException("Invalid IANA timezone identifier [{$trimmed}].");
        }

        return new DateTimeZone($trimmed);
    }

    public function parseUntil(string $until, DateTimeZone $zone, bool $allDay): DateTimeImmutable
    {
        if ($allDay) {
            $dt = DateTimeImmutable::createFromFormat('!Ymd', substr($until, 0, 8), $zone);
            if ($dt === false) {
                throw new InvalidArgumentException("Invalid UNTIL date [{$until}].");
            }

            return $dt->setTime(23, 59, 59);
        }

        if (str_ends_with($until, 'Z')) {
            $utc = DateTimeImmutable::createFromFormat('Ymd\THis', substr($until, 0, -1), new DateTimeZone('UTC'));
            if ($utc === false) {
                throw new InvalidArgumentException("Invalid UNTIL datetime [{$until}].");
            }

            return $utc->setTimezone($zone);
        }

        if (strlen($until) === 8) {
            $local = DateTimeImmutable::createFromFormat('!Ymd', $until, $zone);
            if ($local === false) {
                throw new InvalidArgumentException("Invalid UNTIL date [{$until}].");
            }

            return $local->setTime(23, 59, 59);
        }

        $local = DateTimeImmutable::createFromFormat('Ymd\THis', $until, $zone);
        if ($local === false) {
            throw new InvalidArgumentException("Invalid UNTIL datetime [{$until}].");
        }

        return $local;
    }

    /**
     * @param  array{
     *     freq: string,
     *     interval: int,
     *     bymonth: list<int>,
     *     bymonthday: list<int>,
     *     byday: list<string>,
     *     bysetpos: list<int>,
     *     count: int|null,
     *     until: string|null,
     *     wkst: string|null,
     * }  $parsed
     * @param  array{0: int, 1: int, 2: int}  $wallTime
     * @return list<DateTimeImmutable>
     */
    private function candidatesForStep(
        DateTimeImmutable $start,
        string $freq,
        int $offset,
        array $parsed,
        DateTimeZone $zone,
        array $wallTime,
        bool $allDay,
        int $startedAtNs,
        bool &$timedOut,
    ): array {
        return match ($freq) {
            'MINUTELY' => [$start->add(new DateInterval("PT{$offset}M"))],
            'HOURLY' => [$start->add(new DateInterval("PT{$offset}H"))],
            'DAILY' => [$this->preserveWallTime($start->modify("+{$offset} days"), $zone, $wallTime, $allDay)],
            'WEEKLY' => $this->weeklyCandidates($start, $offset, $parsed['byday'], $zone, $wallTime, $allDay),
            'MONTHLY' => $this->monthlyCandidates($start, $offset, $parsed, $zone, $wallTime, $allDay),
            'YEARLY' => $this->yearlyCandidates($start, $offset, $parsed, $zone, $wallTime, $allDay, $startedAtNs, $timedOut),
            default => [],
        };
    }

    /**
     * @param  list<string>  $byday
     * @param  array{0: int, 1: int, 2: int}  $wallTime
     * @return list<DateTimeImmutable>
     */
    private function weeklyCandidates(
        DateTimeImmutable $start,
        int $weekOffset,
        array $byday,
        DateTimeZone $zone,
        array $wallTime,
        bool $allDay,
    ): array {
        $isoDay = (int) $start->format('N');
        $mondayOfStart = $start->modify('-'.($isoDay - 1).' days');
        $weekStart = $mondayOfStart->modify("+{$weekOffset} weeks");

        if ($byday === []) {
            return [$this->preserveWallTime($weekStart->modify('+'.($isoDay - 1).' days'), $zone, $wallTime, $allDay)];
        }

        $indices = [];
        foreach ($byday as $token) {
            $code = substr($token, -2);
            if (isset(self::DAY_TO_ISO[$code])) {
                $indices[] = self::DAY_TO_ISO[$code];
            }
        }
        $indices = array_values(array_unique($indices));
        sort($indices);

        $dates = [];
        foreach ($indices as $index) {
            $dates[] = $this->preserveWallTime($weekStart->modify('+'.($index - 1).' days'), $zone, $wallTime, $allDay);
        }

        return $dates;
    }

    /**
     * @param  array{
     *     bymonth: list<int>,
     *     bymonthday: list<int>,
     *     byday: list<string>,
     *     bysetpos: list<int>,
     * }  $parsed
     * @param  array{0: int, 1: int, 2: int}  $wallTime
     * @return list<DateTimeImmutable>
     */
    private function monthlyCandidates(
        DateTimeImmutable $start,
        int $monthOffset,
        array $parsed,
        DateTimeZone $zone,
        array $wallTime,
        bool $allDay,
    ): array {
        $firstOfStart = DateTimeImmutable::createFromFormat('!Y-m-d', $start->format('Y-m').'-01', $zone);
        if ($firstOfStart === false) {
            return [];
        }

        $monthStart = $firstOfStart->modify("+{$monthOffset} months");
        $year = (int) $monthStart->format('Y');
        $month = (int) $monthStart->format('n');

        if ($parsed['bymonth'] !== [] && ! in_array($month, $parsed['bymonth'], true)) {
            return [];
        }

        return $this->daysInMonth($year, $month, (int) $start->format('j'), $parsed['bymonthday'], $parsed['byday'], $parsed['bysetpos'], $zone, $wallTime, $allDay);
    }

    /**
     * @param  array{
     *     bymonth: list<int>,
     *     bymonthday: list<int>,
     *     byday: list<string>,
     *     bysetpos: list<int>,
     * }  $parsed
     * @param  array{0: int, 1: int, 2: int}  $wallTime
     * @return list<DateTimeImmutable>
     */
    private function yearlyCandidates(
        DateTimeImmutable $start,
        int $yearOffset,
        array $parsed,
        DateTimeZone $zone,
        array $wallTime,
        bool $allDay,
        int $startedAtNs,
        bool &$timedOut,
    ): array {
        $year = (int) $start->format('Y') + $yearOffset;
        $months = $parsed['bymonth'] !== [] ? $parsed['bymonth'] : [(int) $start->format('n')];
        sort($months);

        $results = [];
        foreach ($months as $month) {
            if (((hrtime(true) - $startedAtNs) / 1_000_000_000) >= self::MAX_EXPANSION_SECONDS) {
                $timedOut = true;

                break;
            }

            foreach ($this->daysInMonth($year, $month, (int) $start->format('j'), $parsed['bymonthday'], $parsed['byday'], $parsed['bysetpos'], $zone, $wallTime, $allDay) as $dt) {
                $results[] = $dt;
            }
        }

        return $results;
    }

    /**
     * @param  list<int>  $bymonthday
     * @param  list<string>  $byday
     * @param  list<int>  $bysetpos
     * @param  array{0: int, 1: int, 2: int}  $wallTime
     * @return list<DateTimeImmutable>
     */
    private function daysInMonth(
        int $year,
        int $month,
        int $defaultDay,
        array $bymonthday,
        array $byday,
        array $bysetpos,
        DateTimeZone $zone,
        array $wallTime,
        bool $allDay,
    ): array {
        $firstOfMonth = DateTimeImmutable::createFromFormat('!Y-n-j', "{$year}-{$month}-1", $zone);
        if ($firstOfMonth === false) {
            return [];
        }
        $daysInMonth = (int) $firstOfMonth->format('t');
        $firstIso = (int) $firstOfMonth->format('N');
        $dayNumbers = [];

        if ($bymonthday !== []) {
            foreach ($bymonthday as $md) {
                $resolved = $md > 0 ? $md : ($daysInMonth + 1 + $md);
                if ($resolved >= 1 && $resolved <= $daysInMonth) {
                    $dayNumbers[] = $resolved;
                }
            }
        }

        if ($byday !== []) {
            $weekdayMatches = [];
            foreach ($byday as $token) {
                if (preg_match('/\A(-?[1-5])?(MO|TU|WE|TH|FR|SA|SU)\z/', $token, $m) !== 1) {
                    continue;
                }
                $ordinal = $m[1] !== '' ? (int) $m[1] : null;
                $iso = self::DAY_TO_ISO[$m[2]];

                $matching = [];
                for ($d = 1; $d <= $daysInMonth; $d++) {
                    if (((($firstIso + $d - 2) % 7) + 1) === $iso) {
                        $matching[] = $d;
                    }
                }

                if ($ordinal === null) {
                    foreach ($matching as $d) {
                        $weekdayMatches[] = $d;
                    }
                } else {
                    $idx = $ordinal > 0 ? $ordinal - 1 : count($matching) + $ordinal;
                    if (isset($matching[$idx])) {
                        $weekdayMatches[] = $matching[$idx];
                    }
                }
            }

            if ($bymonthday !== []) {
                $dayNumbers = array_values(array_intersect($dayNumbers, $weekdayMatches));
            } else {
                $dayNumbers = $weekdayMatches;
            }
        }

        if ($bymonthday === [] && $byday === [] && $defaultDay >= 1 && $defaultDay <= $daysInMonth) {
            $dayNumbers[] = $defaultDay;
        }

        $dayNumbers = array_values(array_unique($dayNumbers));
        sort($dayNumbers);

        if ($bysetpos !== []) {
            $selected = [];
            $total = count($dayNumbers);
            foreach ($bysetpos as $pos) {
                $idx = $pos > 0 ? $pos - 1 : $total + $pos;
                if (isset($dayNumbers[$idx])) {
                    $selected[] = $dayNumbers[$idx];
                }
            }
            $dayNumbers = array_values(array_unique($selected));
            sort($dayNumbers);
        }

        $dates = [];
        foreach ($dayNumbers as $d) {
            $base = DateTimeImmutable::createFromFormat('!Y-n-j', "{$year}-{$month}-{$d}", $zone);
            if ($base === false) {
                continue;
            }
            $dates[] = $this->preserveWallTime($base, $zone, $wallTime, $allDay);
        }

        return $dates;
    }

    /**
     * Keep local wall time across DST transitions (e.g. 09:00 stays 09:00 Europe/London).
     *
     * @param  array{0: int, 1: int, 2: int}  $wallTime
     */
    private function preserveWallTime(DateTimeImmutable $date, DateTimeZone $zone, array $wallTime, bool $allDay): DateTimeImmutable
    {
        if ($allDay) {
            return $date->setTimezone($zone)->setTime(0, 0, 0);
        }

        return DateTimeImmutable::createFromFormat(
            'Y-m-d H:i:s',
            sprintf('%s %02d:%02d:%02d', $date->format('Y-m-d'), $wallTime[0], $wallTime[1], $wallTime[2]),
            $zone,
        ) ?: $date->setTime($wallTime[0], $wallTime[1], $wallTime[2]);
    }

    private function dateKey(DateTimeImmutable $dt, bool $allDay): string
    {
        return $allDay ? $dt->format('Y-m-d') : $dt->format('Y-m-d\TH:i:s');
    }

    /**
     * @return list<int>
     */
    private function parseIntList(?string $raw, int $min, int $max, bool $allowNegative, string $label): array
    {
        if ($raw === null || $raw === '') {
            return [];
        }

        $result = [];
        foreach (explode(',', $raw) as $token) {
            $token = trim($token);
            $pattern = $allowNegative ? '/\A-?\d+\z/' : '/\A\d+\z/';
            if (preg_match($pattern, $token) !== 1) {
                throw new InvalidArgumentException("Invalid {$label} value [{$token}].");
            }
            $num = (int) $token;
            $abs = abs($num);
            if ($num === 0 || $abs < $min || $abs > $max) {
                throw new InvalidArgumentException("{$label} value [{$num}] is out of range.");
            }
            if (! in_array($num, $result, true)) {
                $result[] = $num;
            }
        }

        return $result;
    }
}
