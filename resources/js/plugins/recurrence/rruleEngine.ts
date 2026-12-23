import type {
    RecurrenceConfig,
    RecurrenceFrequency,
    RecurrenceStorage,
    RecurrenceValue,
} from '../../types/fields-additional';

export const WEEKDAY_CODES = ['MO', 'TU', 'WE', 'TH', 'FR', 'SA', 'SU'] as const;
export type WeekdayCode = (typeof WEEKDAY_CODES)[number];

export interface ParsedByDay {
    ordinal: number | null;
    weekday: WeekdayCode;
}

export interface ParsedRrule {
    freq: RecurrenceFrequency;
    interval: number;
    byMonth: number[];
    byMonthDay: number[];
    byDay: ParsedByDay[];
    bySetPos: number[];
    count: number | null;
    until: string | null;
    wkst: WeekdayCode | null;
    extraParts: Array<[string, string]>;
}

export interface LocalDateTimeParts {
    year: number;
    month: number;
    day: number;
    hour: number;
    minute: number;
    second: number;
}

const WEEKDAY_INDEX_JS: Readonly<Record<WeekdayCode, number>> = {
    SU: 0,
    MO: 1,
    TU: 2,
    WE: 3,
    TH: 4,
    FR: 5,
    SA: 6,
};

const WEEKDAY_RANK: Readonly<Record<WeekdayCode, number>> = {
    MO: 0,
    TU: 1,
    WE: 2,
    TH: 3,
    FR: 4,
    SA: 5,
    SU: 6,
};

const FREQ_TO_RFC: Readonly<Record<RecurrenceFrequency, string>> = {
    hourly: 'HOURLY',
    daily: 'DAILY',
    weekly: 'WEEKLY',
    monthly: 'MONTHLY',
    yearly: 'YEARLY',
};

const RFC_TO_FREQ: Readonly<Record<string, RecurrenceFrequency>> = {
    HOURLY: 'hourly',
    DAILY: 'daily',
    WEEKLY: 'weekly',
    MONTHLY: 'monthly',
    YEARLY: 'yearly',
};

function pad2(n: number): string {
    return String(Math.trunc(n)).padStart(2, '0');
}

function pad4(n: number): string {
    return String(Math.trunc(n)).padStart(4, '0');
}

export function isWeekdayCode(value: string): value is WeekdayCode {
    return (WEEKDAY_CODES as readonly string[]).includes(value);
}

export function parseLocalDateTime(raw: string): LocalDateTimeParts | null {
    const trimmed = raw.trim();
    const isoMatch =
        /^(\d{4})-(\d{2})-(\d{2})(?:[T\s](\d{2}):(\d{2})(?::(\d{2}))?)?/.exec(trimmed);
    if (isoMatch) {
        return {
            year: Number(isoMatch[1]),
            month: Number(isoMatch[2]),
            day: Number(isoMatch[3]),
            hour: Number(isoMatch[4] ?? 0),
            minute: Number(isoMatch[5] ?? 0),
            second: Number(isoMatch[6] ?? 0),
        };
    }
    const compactMatch =
        /^(\d{4})(\d{2})(\d{2})(?:T(\d{2})(\d{2})(\d{2})Z?)?$/i.exec(trimmed);
    if (compactMatch) {
        return {
            year: Number(compactMatch[1]),
            month: Number(compactMatch[2]),
            day: Number(compactMatch[3]),
            hour: Number(compactMatch[4] ?? 0),
            minute: Number(compactMatch[5] ?? 0),
            second: Number(compactMatch[6] ?? 0),
        };
    }
    return null;
}

export function formatLocalDateTime(parts: LocalDateTimeParts, allDay: boolean): string {
    const datePart = `${pad4(parts.year)}-${pad2(parts.month)}-${pad2(parts.day)}`;
    if (allDay) {
        return datePart;
    }
    return `${datePart}T${pad2(parts.hour)}:${pad2(parts.minute)}:${pad2(parts.second)}`;
}

export function formatCompactDateTime(parts: LocalDateTimeParts, allDay: boolean, utc = false): string {
    const datePart = `${pad4(parts.year)}${pad2(parts.month)}${pad2(parts.day)}`;
    if (allDay) {
        return datePart;
    }
    return `${datePart}T${pad2(parts.hour)}${pad2(parts.minute)}${pad2(parts.second)}${utc ? 'Z' : ''}`;
}

function daysInMonth(year: number, month: number): number {
    return new Date(Date.UTC(year, month, 0)).getUTCDate();
}

function weekdayCodeOf(year: number, month: number, day: number): WeekdayCode {
    const dow = new Date(Date.UTC(year, month - 1, day)).getUTCDay();
    const entry = WEEKDAY_CODES.find((code) => WEEKDAY_INDEX_JS[code] === dow);
    return entry ?? 'MO';
}

function getLocalPartsInZone(epochMs: number, tzid: string): LocalDateTimeParts {
    const dtf = new Intl.DateTimeFormat('en-CA', {
        timeZone: tzid,
        hourCycle: 'h23',
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
        hour: '2-digit',
        minute: '2-digit',
        second: '2-digit',
    });
    const parts = dtf.formatToParts(new Date(epochMs));
    const read = (type: Intl.DateTimeFormatPartTypes): number => {
        const hit = parts.find((p) => p.type === type);
        return hit ? Number(hit.value) : 0;
    };
    const rawHour = read('hour');
    return {
        year: read('year'),
        month: read('month'),
        day: read('day'),
        hour: rawHour === 24 ? 0 : rawHour,
        minute: read('minute'),
        second: read('second'),
    };
}

/**
 * Converts a wall-clock local date/time in an IANA timezone to UTC epoch ms,
 * handling DST transitions cleanly.
 */
export function zonedWallTimeToUtcDate(parts: LocalDateTimeParts, tzid: string | null): Date {
    const guessMs = Date.UTC(
        parts.year,
        parts.month - 1,
        parts.day,
        parts.hour,
        parts.minute,
        parts.second,
    );
    if (!tzid) {
        return new Date(guessMs);
    }
    try {
        const local1 = getLocalPartsInZone(guessMs, tzid);
        const offset1 =
            Date.UTC(
                local1.year,
                local1.month - 1,
                local1.day,
                local1.hour,
                local1.minute,
                local1.second,
            ) - guessMs;
        const refined1 = guessMs - offset1;

        const local2 = getLocalPartsInZone(refined1, tzid);
        const offset2 =
            Date.UTC(
                local2.year,
                local2.month - 1,
                local2.day,
                local2.hour,
                local2.minute,
                local2.second,
            ) - refined1;
        return new Date(guessMs - offset2);
    } catch {
        return new Date(guessMs);
    }
}

/**
 * Serializes UNTIL per RFC 5545 §3.3.10:
 * - all-day start -> DATE (YYYYMMDD)
 * - TZID start -> end of local day converted to UTC (YYYYMMDDTHHMMSSZ)
 */
export function localEndOfDayToUtcUntil(
    localDateStr: string,
    tzid: string | null,
    allDay: boolean,
): string {
    const parsed = parseLocalDateTime(localDateStr);
    if (!parsed) {
        return '';
    }
    if (allDay) {
        return `${pad4(parsed.year)}${pad2(parsed.month)}${pad2(parsed.day)}`;
    }
    const utcDate = zonedWallTimeToUtcDate(
        {
            year: parsed.year,
            month: parsed.month,
            day: parsed.day,
            hour: 23,
            minute: 59,
            second: 59,
        },
        tzid,
    );
    return formatCompactDateTime(
        {
            year: utcDate.getUTCFullYear(),
            month: utcDate.getUTCMonth() + 1,
            day: utcDate.getUTCDate(),
            hour: utcDate.getUTCHours(),
            minute: utcDate.getUTCMinutes(),
            second: utcDate.getUTCSeconds(),
        },
        false,
        true,
    );
}

export function untilToLocalDateString(
    until: string | null,
    tzid: string | null,
    allDay: boolean,
): string {
    if (!until) {
        return '';
    }
    const trimmed = until.trim().toUpperCase();
    const dateOnly = /^(\d{4})(\d{2})(\d{2})$/.exec(trimmed);
    if (dateOnly) {
        return `${dateOnly[1]}-${dateOnly[2]}-${dateOnly[3]}`;
    }
    const utcMatch = /^(\d{4})(\d{2})(\d{2})T(\d{2})(\d{2})(\d{2})Z?$/.exec(trimmed);
    if (!utcMatch) {
        return '';
    }
    const utcMs = Date.UTC(
        Number(utcMatch[1]),
        Number(utcMatch[2]) - 1,
        Number(utcMatch[3]),
        Number(utcMatch[4]),
        Number(utcMatch[5]),
        Number(utcMatch[6]),
    );
    if (allDay || !tzid) {
        const d = new Date(utcMs);
        return `${pad4(d.getUTCFullYear())}-${pad2(d.getUTCMonth() + 1)}-${pad2(d.getUTCDate())}`;
    }
    try {
        const local = getLocalPartsInZone(utcMs, tzid);
        return `${pad4(local.year)}-${pad2(local.month)}-${pad2(local.day)}`;
    } catch {
        const d = new Date(utcMs);
        return `${pad4(d.getUTCFullYear())}-${pad2(d.getUTCMonth() + 1)}-${pad2(d.getUTCDate())}`;
    }
}

export function parseRrule(raw: string): ParsedRrule | null {
    const cleaned = raw.trim().replace(/^RRULE:/i, '');
    if (cleaned === '' || cleaned.length > 1000) {
        return null;
    }
    let freq: RecurrenceFrequency | null = null;
    let interval = 1;
    let byMonth: number[] = [];
    let byMonthDay: number[] = [];
    let byDay: ParsedByDay[] = [];
    let bySetPos: number[] = [];
    let count: number | null = null;
    let until: string | null = null;
    let wkst: WeekdayCode | null = null;
    const extraParts: Array<[string, string]> = [];

    for (const segment of cleaned.split(';')) {
        const eqIdx = segment.indexOf('=');
        if (eqIdx <= 0) {
            return null;
        }
        const key = segment.slice(0, eqIdx).trim().toUpperCase();
        const val = segment.slice(eqIdx + 1).trim().toUpperCase();
        if (val === '') {
            return null;
        }

        switch (key) {
            case 'FREQ': {
                const mapped = RFC_TO_FREQ[val];
                if (!mapped) {
                    return null;
                }
                freq = mapped;
                break;
            }
            case 'INTERVAL': {
                if (!/^\d+$/.test(val)) {
                    return null;
                }
                const parsed = Number(val);
                if (!Number.isInteger(parsed) || parsed < 1) {
                    return null;
                }
                interval = parsed;
                break;
            }
            case 'BYMONTH': {
                byMonth = val
                    .split(',')
                    .map((n) => Number(n))
                    .filter((n) => Number.isInteger(n) && n >= 1 && n <= 12);
                if (byMonth.length === 0) {
                    return null;
                }
                break;
            }
            case 'BYMONTHDAY': {
                byMonthDay = val
                    .split(',')
                    .map((n) => Number(n))
                    .filter((n) => Number.isInteger(n) && ((n >= 1 && n <= 31) || (n >= -31 && n <= -1)));
                if (byMonthDay.length === 0) {
                    return null;
                }
                break;
            }
            case 'BYDAY': {
                const parsedDays: ParsedByDay[] = [];
                const seen = new Set<string>();
                for (const token of val.split(',')) {
                    const match = /^([+-]?[1-5])?(MO|TU|WE|TH|FR|SA|SU)$/.exec(token.trim());
                    if (!match || !match[2] || !isWeekdayCode(match[2])) {
                        return null;
                    }
                    const ordinal = match[1] !== undefined ? Number(match[1]) : null;
                    const weekday = match[2];
                    const dedupeKey = `${ordinal ?? ''}${weekday}`;
                    if (!seen.has(dedupeKey)) {
                        seen.add(dedupeKey);
                        parsedDays.push({ ordinal, weekday });
                    }
                }
                if (parsedDays.length === 0) {
                    return null;
                }
                byDay = parsedDays;
                break;
            }
            case 'BYSETPOS': {
                bySetPos = val
                    .split(',')
                    .map((n) => Number(n))
                    .filter((n) => Number.isInteger(n) && n !== 0 && Math.abs(n) <= 366);
                if (bySetPos.length === 0) {
                    return null;
                }
                break;
            }
            case 'COUNT': {
                if (!/^\d+$/.test(val)) {
                    return null;
                }
                const parsed = Number(val);
                if (!Number.isInteger(parsed) || parsed < 1) {
                    return null;
                }
                count = parsed;
                break;
            }
            case 'UNTIL': {
                if (!/^\d{8}(?:T\d{6}Z?)?$/.test(val)) {
                    return null;
                }
                until = val;
                break;
            }
            case 'WKST': {
                if (!isWeekdayCode(val)) {
                    return null;
                }
                wkst = val;
                break;
            }
            default: {
                extraParts.push([key, val]);
                break;
            }
        }
    }

    if (!freq) {
        return null;
    }

    return {
        freq,
        interval,
        byMonth,
        byMonthDay,
        byDay,
        bySetPos,
        count,
        until,
        wkst,
        extraParts,
    };
}

/**
 * Serializes a ParsedRrule in canonical RFC 5545 part order:
 * FREQ;INTERVAL;BYMONTH;BYMONTHDAY;BYDAY;BYSETPOS;COUNT|UNTIL;WKST
 */
export function serializeRrule(parsed: ParsedRrule): string {
    const parts: string[] = [];
    parts.push(`FREQ=${FREQ_TO_RFC[parsed.freq]}`);
    parts.push(`INTERVAL=${Math.max(1, Math.trunc(parsed.interval))}`);

    if (parsed.byMonth.length > 0) {
        parts.push(`BYMONTH=${parsed.byMonth.join(',')}`);
    }
    if (parsed.byMonthDay.length > 0) {
        parts.push(`BYMONTHDAY=${parsed.byMonthDay.join(',')}`);
    }
    if (parsed.byDay.length > 0) {
        const seen = new Set<string>();
        const unique = parsed.byDay.filter((d) => {
            const dedupeKey = `${d.ordinal ?? ''}${d.weekday}`;
            if (seen.has(dedupeKey)) {
                return false;
            }
            seen.add(dedupeKey);
            return true;
        });
        const sorted = [...unique].sort((a, b) => {
            if (a.ordinal === null && b.ordinal === null) {
                return WEEKDAY_RANK[a.weekday] - WEEKDAY_RANK[b.weekday];
            }
            return 0;
        });
        const formatted = sorted.map((d) =>
            d.ordinal !== null ? `${d.ordinal}${d.weekday}` : d.weekday,
        );
        parts.push(`BYDAY=${formatted.join(',')}`);
    }
    if (parsed.bySetPos.length > 0) {
        parts.push(`BYSETPOS=${parsed.bySetPos.join(',')}`);
    }
    if (parsed.count !== null) {
        parts.push(`COUNT=${Math.max(1, Math.trunc(parsed.count))}`);
    } else if (parsed.until !== null) {
        parts.push(`UNTIL=${parsed.until}`);
    }
    if (parsed.wkst !== null) {
        parts.push(`WKST=${parsed.wkst}`);
    }
    for (const [k, v] of parsed.extraParts) {
        parts.push(`${k}=${v}`);
    }
    return parts.join(';');
}

export function isBuilderSubset(parsed: ParsedRrule): boolean {
    if (parsed.extraParts.length > 0 || parsed.bySetPos.length > 0 || parsed.wkst !== null) {
        return false;
    }
    if (parsed.count !== null && parsed.until !== null) {
        return false;
    }
    switch (parsed.freq) {
        case 'daily':
            return (
                parsed.byMonth.length === 0 &&
                parsed.byMonthDay.length === 0 &&
                parsed.byDay.length === 0
            );
        case 'weekly':
            return (
                parsed.byMonth.length === 0 &&
                parsed.byMonthDay.length === 0 &&
                parsed.byDay.every((d) => d.ordinal === null)
            );
        case 'monthly': {
            if (parsed.byMonth.length > 0) {
                return false;
            }
            if (parsed.byMonthDay.length === 1 && parsed.byDay.length === 0) {
                const day = parsed.byMonthDay[0];
                return day !== undefined && ((day >= 1 && day <= 31) || day === -1);
            }
            if (parsed.byDay.length === 1 && parsed.byMonthDay.length === 0) {
                const entry = parsed.byDay[0];
                const ord = entry?.ordinal;
                return ord !== null && ord !== undefined && ((ord >= 1 && ord <= 4) || ord === -1);
            }
            return parsed.byMonthDay.length === 0 && parsed.byDay.length === 0;
        }
        case 'yearly':
            return (
                parsed.byDay.length === 0 &&
                parsed.byMonth.length <= 1 &&
                parsed.byMonthDay.length <= 1
            );
        case 'hourly':
            return (
                parsed.byMonth.length === 0 &&
                parsed.byMonthDay.length === 0 &&
                parsed.byDay.length === 0
            );
        default:
            return false;
    }
}

export function parseICalendar(raw: string): RecurrenceValue | null {
    const lines = raw.split(/\r?\n/).map((line) => line.trim()).filter((line) => line.length > 0);
    let dtstart = '';
    let tzid: string | null = null;
    let allDay = false;
    let rrule = '';
    const exdates: string[] = [];

    for (const line of lines) {
        const dtMatch = /^DTSTART([^:]*):(.+)$/i.exec(line);
        if (dtMatch && dtMatch[2]) {
            const params = dtMatch[1] ?? '';
            const val = dtMatch[2].trim();
            const tzMatch = /TZID=([^;]+)/i.exec(params);
            tzid = tzMatch?.[1] ?? null;
            allDay = /VALUE=DATE\b/i.test(params) || /^\d{8}$/.test(val);
            const parts = parseLocalDateTime(val);
            if (parts) {
                dtstart = formatLocalDateTime(parts, allDay);
            }
            continue;
        }
        if (/^RRULE:/i.test(line)) {
            rrule = line.slice(6).trim();
            continue;
        }
        const exMatch = /^EXDATE([^:]*):(.+)$/i.exec(line);
        if (exMatch && exMatch[2]) {
            for (const item of exMatch[2].split(',')) {
                const parts = parseLocalDateTime(item.trim());
                if (parts) {
                    exdates.push(formatLocalDateTime(parts, allDay));
                }
            }
        }
    }

    if (!dtstart || !rrule) {
        return null;
    }
    return {
        dtstart,
        tzid: allDay ? null : tzid,
        allDay,
        rrule,
        ...(exdates.length > 0 ? { exdates } : {}),
    };
}

export function toICalendar(value: RecurrenceValue): string {
    const startParts = parseLocalDateTime(value.dtstart);
    const startFormatted = startParts
        ? formatCompactDateTime(startParts, value.allDay, false)
        : value.dtstart;
    const startParams = value.allDay
        ? ';VALUE=DATE'
        : value.tzid
          ? `;TZID=${value.tzid}`
          : '';
    const lines: string[] = [
        `DTSTART${startParams}:${startFormatted}`,
        `RRULE:${value.rrule}`,
    ];
    if (Array.isArray(value.exdates) && value.exdates.length > 0) {
        const formattedEx = value.exdates
            .map((raw) => {
                const parts = parseLocalDateTime(raw);
                return parts ? formatCompactDateTime(parts, value.allDay, false) : raw;
            })
            .join(',');
        lines.push(`EXDATE${startParams}:${formattedEx}`);
    }
    return lines.join('\r\n');
}

export function serializeRecurrenceValue(
    value: RecurrenceValue,
    storeAs: RecurrenceStorage,
): RecurrenceValue | string {
    return storeAs === 'icalendar' ? toICalendar(value) : value;
}

export function validateRecurrenceRule(
    value: RecurrenceValue,
    config: Pick<RecurrenceConfig, 'frequencies' | 'allowInfinite' | 'maxOccurrences'>,
): string | null {
    if (value.rrule.length > 1000) {
        return 'Recurrence rule must not exceed 1000 characters.';
    }
    const parsed = parseRrule(value.rrule);
    if (!parsed) {
        return 'Enter a valid recurrence rule.';
    }
    if (!config.frequencies.includes(parsed.freq)) {
        return `Frequency "${parsed.freq}" is not allowed.`;
    }
    if (parsed.count !== null && parsed.until !== null) {
        return 'COUNT and UNTIL cannot be combined.';
    }
    if (!config.allowInfinite && parsed.count === null && parsed.until === null) {
        return 'Select an end date or number of occurrences.';
    }
    if (parsed.count !== null && parsed.count > config.maxOccurrences) {
        return `Maximum of ${config.maxOccurrences} occurrences exceeded.`;
    }
    if (parsed.until !== null) {
        const startParts = parseLocalDateTime(value.dtstart);
        if (startParts) {
            const startUtc = zonedWallTimeToUtcDate(startParts, value.allDay ? null : value.tzid);
            const untilLocalDate = untilToLocalDateString(
                parsed.until,
                value.allDay ? null : value.tzid,
                value.allDay,
            );
            const untilParts = parseLocalDateTime(untilLocalDate);
            if (untilParts) {
                const untilUtc = zonedWallTimeToUtcDate(
                    { ...untilParts, hour: 23, minute: 59, second: 59 },
                    value.allDay ? null : value.tzid,
                );
                if (untilUtc.getTime() < startUtc.getTime()) {
                    return 'End date must be on or after the start date.';
                }
            }
        }
    }
    return null;
}

export interface ExpandedOccurrence {
    localIso: string;
    utcDate: Date;
}

function getMondayOfWeek(year: number, month: number, day: number): Date {
    const d = new Date(Date.UTC(year, month - 1, day));
    const dow = d.getUTCDay();
    const diff = dow === 0 ? -6 : 1 - dow;
    d.setUTCDate(d.getUTCDate() + diff);
    return d;
}

function resolveMonthDayCandidate(year: number, month: number, spec: number): number | null {
    const dim = daysInMonth(year, month);
    if (spec > 0) {
        return spec <= dim ? spec : null;
    }
    const target = dim + spec + 1;
    return target >= 1 && target <= dim ? target : null;
}

function resolveOrdinalWeekdayInMonth(
    year: number,
    month: number,
    ordinal: number,
    weekday: WeekdayCode,
): number | null {
    const dim = daysInMonth(year, month);
    const targetDow = WEEKDAY_INDEX_JS[weekday];
    const matches: number[] = [];
    for (let day = 1; day <= dim; day += 1) {
        if (new Date(Date.UTC(year, month - 1, day)).getUTCDay() === targetDow) {
            matches.push(day);
        }
    }
    if (ordinal > 0) {
        return matches[ordinal - 1] ?? null;
    }
    if (ordinal < 0) {
        return matches[matches.length + ordinal] ?? null;
    }
    return null;
}

/**
 * DST-safe local wall-time expander (bounds iteration to avoid DoS on impossible rules).
 */
export function expandOccurrences(
    value: RecurrenceValue,
    limit: number,
): ExpandedOccurrence[] {
    const parsed = parseRrule(value.rrule);
    const start = parseLocalDateTime(value.dtstart);
    if (!parsed || !start || limit <= 0) {
        return [];
    }

    const effectiveTz = value.allDay ? null : value.tzid;
    const startUtc = zonedWallTimeToUtcDate(start, effectiveTz);
    const startMs = startUtc.getTime();
    const untilMs = parsed.until
        ? (() => {
              const trimmed = parsed.until.toUpperCase();
              const dateOnly = /^(\d{4})(\d{2})(\d{2})$/.exec(trimmed);
              if (dateOnly) {
                  return Date.UTC(
                      Number(dateOnly[1]),
                      Number(dateOnly[2]) - 1,
                      Number(dateOnly[3]),
                      23,
                      59,
                      59,
                  );
              }
              const utcMatch = /^(\d{4})(\d{2})(\d{2})T(\d{2})(\d{2})(\d{2})Z?$/.exec(trimmed);
              if (!utcMatch) {
                  return null;
              }
              return Date.UTC(
                  Number(utcMatch[1]),
                  Number(utcMatch[2]) - 1,
                  Number(utcMatch[3]),
                  Number(utcMatch[4]),
                  Number(utcMatch[5]),
                  Number(utcMatch[6]),
              );
          })()
        : null;

    const exdateSet = new Set(
        (value.exdates ?? [])
            .map((raw) => {
                const p = parseLocalDateTime(raw);
                return p ? formatLocalDateTime(p, value.allDay) : null;
            })
            .filter((v): v is string => v !== null),
    );

    const maxToEmit = parsed.count !== null ? Math.min(limit, parsed.count) : limit;
    const out: ExpandedOccurrence[] = [];
    let rawMatchedCount = 0;
    const MAX_STEPS = 5000;

    const pushIfValid = (cand: LocalDateTimeParts): boolean => {
        const utcDate = zonedWallTimeToUtcDate(cand, effectiveTz);
        const ms = utcDate.getTime();
        if (ms < startMs) {
            return true;
        }
        if (untilMs !== null && ms > untilMs) {
            return false;
        }
        rawMatchedCount += 1;
        const localIso = formatLocalDateTime(cand, value.allDay);
        if (!exdateSet.has(localIso)) {
            out.push({ localIso, utcDate });
        }
        if (parsed.count !== null && rawMatchedCount >= parsed.count) {
            return false;
        }
        return out.length < maxToEmit;
    };

    if (parsed.freq === 'hourly') {
        const baseMs = Date.UTC(
            start.year,
            start.month - 1,
            start.day,
            start.hour,
            start.minute,
            start.second,
        );
        for (let step = 0; step < MAX_STEPS; step += 1) {
            const d = new Date(baseMs + step * parsed.interval * 3_600_000);
            const keepGoing = pushIfValid({
                year: d.getUTCFullYear(),
                month: d.getUTCMonth() + 1,
                day: d.getUTCDate(),
                hour: d.getUTCHours(),
                minute: d.getUTCMinutes(),
                second: d.getUTCSeconds(),
            });
            if (!keepGoing) {
                break;
            }
        }
        return out;
    }

    if (parsed.freq === 'daily') {
        for (let step = 0; step < MAX_STEPS; step += 1) {
            const d = new Date(Date.UTC(start.year, start.month - 1, start.day + step * parsed.interval));
            const keepGoing = pushIfValid({
                year: d.getUTCFullYear(),
                month: d.getUTCMonth() + 1,
                day: d.getUTCDate(),
                hour: start.hour,
                minute: start.minute,
                second: start.second,
            });
            if (!keepGoing) {
                break;
            }
        }
        return out;
    }

    if (parsed.freq === 'weekly') {
        const targetDays =
            parsed.byDay.length > 0
                ? parsed.byDay.map((d) => d.weekday)
                : [weekdayCodeOf(start.year, start.month, start.day)];
        const sortedDays = [...new Set(targetDays)].sort(
            (a, b) => WEEKDAY_RANK[a] - WEEKDAY_RANK[b],
        );
        const startMonday = getMondayOfWeek(start.year, start.month, start.day);
        outerWeekly: for (let weekStep = 0; weekStep < MAX_STEPS; weekStep += 1) {
            for (const code of sortedDays) {
                const offsetDays = weekStep * parsed.interval * 7 + WEEKDAY_RANK[code];
                const d = new Date(startMonday.getTime() + offsetDays * 86_400_000);
                const keepGoing = pushIfValid({
                    year: d.getUTCFullYear(),
                    month: d.getUTCMonth() + 1,
                    day: d.getUTCDate(),
                    hour: start.hour,
                    minute: start.minute,
                    second: start.second,
                });
                if (!keepGoing) {
                    break outerWeekly;
                }
            }
        }
        return out;
    }

    if (parsed.freq === 'monthly') {
        const totalStartMonth = start.year * 12 + (start.month - 1);
        outerMonthly: for (let step = 0; step < MAX_STEPS; step += 1) {
            const totalMonth = totalStartMonth + step * parsed.interval;
            const year = Math.floor(totalMonth / 12);
            const month = (totalMonth % 12) + 1;
            const dayCandidates = new Set<number>();

            if (parsed.byMonthDay.length > 0) {
                for (const md of parsed.byMonthDay) {
                    const resolved = resolveMonthDayCandidate(year, month, md);
                    if (resolved !== null) {
                        dayCandidates.add(resolved);
                    }
                }
            } else if (parsed.byDay.length > 0) {
                for (const bd of parsed.byDay) {
                    if (bd.ordinal !== null) {
                        const resolved = resolveOrdinalWeekdayInMonth(
                            year,
                            month,
                            bd.ordinal,
                            bd.weekday,
                        );
                        if (resolved !== null) {
                            dayCandidates.add(resolved);
                        }
                    } else {
                        const dim = daysInMonth(year, month);
                        const targetDow = WEEKDAY_INDEX_JS[bd.weekday];
                        for (let day = 1; day <= dim; day += 1) {
                            if (new Date(Date.UTC(year, month - 1, day)).getUTCDay() === targetDow) {
                                dayCandidates.add(day);
                            }
                        }
                    }
                }
            } else {
                const resolved = resolveMonthDayCandidate(year, month, start.day);
                if (resolved !== null) {
                    dayCandidates.add(resolved);
                }
            }

            const sortedDays = [...dayCandidates].sort((a, b) => a - b);
            for (const day of sortedDays) {
                const keepGoing = pushIfValid({
                    year,
                    month,
                    day,
                    hour: start.hour,
                    minute: start.minute,
                    second: start.second,
                });
                if (!keepGoing) {
                    break outerMonthly;
                }
            }
        }
        return out;
    }

    // yearly
    const months = parsed.byMonth.length > 0 ? [...parsed.byMonth].sort((a, b) => a - b) : [start.month];
    const monthDays = parsed.byMonthDay.length > 0 ? parsed.byMonthDay : [start.day];
    outerYearly: for (let step = 0; step < MAX_STEPS; step += 1) {
        const year = start.year + step * parsed.interval;
        for (const month of months) {
            for (const md of monthDays) {
                const day = resolveMonthDayCandidate(year, month, md);
                if (day === null) {
                    continue;
                }
                const keepGoing = pushIfValid({
                    year,
                    month,
                    day,
                    hour: start.hour,
                    minute: start.minute,
                    second: start.second,
                });
                if (!keepGoing) {
                    break outerYearly;
                }
            }
        }
    }
    return out;
}

export function formatOccurrenceDisplay(
    occurrence: ExpandedOccurrence,
    tzid: string | null,
    allDay: boolean,
    locale?: string,
): string {
    const options: Intl.DateTimeFormatOptions = allDay
        ? { dateStyle: 'medium', timeZone: 'UTC' }
        : {
              weekday: 'short',
              year: 'numeric',
              month: 'short',
              day: 'numeric',
              hour: '2-digit',
              minute: '2-digit',
              hourCycle: 'h23',
              timeZone: tzid ?? 'UTC',
              timeZoneName: 'short',
          };
    try {
        return new Intl.DateTimeFormat(locale ? [locale] : undefined, options).format(
            occurrence.utcDate,
        );
    } catch {
        return tzid && !allDay ? `${occurrence.localIso} (${tzid})` : occurrence.localIso;
    }
}
