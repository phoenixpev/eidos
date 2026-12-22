import type { DateOperand } from '../types/engine';
import { getLocaleData } from './localeData';
import { normalizeZero } from './values';

const MS_PER_SECOND = 1000;
const MS_PER_MINUTE = 60_000;
const MS_PER_DAY = 86_400_000;

const DATE_RE = /^(\d{4})-(\d{2})-(\d{2})$/;
const TIME_RE = /^(\d{2}):(\d{2})(?::(\d{2}))?$/;
const DATETIME_RE =
    /^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})(?::(\d{2})(?:\.(\d{1,6}))?)?(Z|[+-]\d{2}:\d{2})?$/;

export interface ParsedDate {
    kind: 'date';
    year: number;
    month: number;
    day: number;
    epochDays: number;
}

export interface ParsedDatetime {
    kind: 'datetime';
    epochMs: number;
}

export interface ParsedTime {
    kind: 'time';
    seconds: number;
}

export type ParsedTemporal = ParsedDate | ParsedDatetime | ParsedTime;

export interface LocalDateTimeParts {
    year: number;
    month: number;
    day: number;
    hour: number;
    minute: number;
    second: number;
    ms: number;
    weekday: number;
    epochDays: number;
}

const FORMATTER_CACHE = new Map<string, Intl.DateTimeFormat>();
const MAX_FORMATTER_CACHE = 64;

function getTzFormatter(timezone: string): Intl.DateTimeFormat {
    const cached = FORMATTER_CACHE.get(timezone);
    if (cached !== undefined) {
        return cached;
    }

    let formatter: Intl.DateTimeFormat;
    try {
        formatter = new Intl.DateTimeFormat('en-US', {
            timeZone: timezone,
            hourCycle: 'h23',
            year: 'numeric',
            month: '2-digit',
            day: '2-digit',
            hour: '2-digit',
            minute: '2-digit',
            second: '2-digit',
        });
    } catch {
        formatter = new Intl.DateTimeFormat('en-US', {
            timeZone: 'UTC',
            hourCycle: 'h23',
            year: 'numeric',
            month: '2-digit',
            day: '2-digit',
            hour: '2-digit',
            minute: '2-digit',
            second: '2-digit',
        });
    }

    if (FORMATTER_CACHE.size >= MAX_FORMATTER_CACHE) {
        const oldestKey = FORMATTER_CACHE.keys().next().value;
        if (oldestKey !== undefined) {
            FORMATTER_CACHE.delete(oldestKey);
        }
    }
    FORMATTER_CACHE.set(timezone, formatter);
    return formatter;
}

export function isLeapYear(year: number): boolean {
    return (year % 4 === 0 && year % 100 !== 0) || year % 400 === 0;
}

export function daysInMonth(year: number, month: number): number {
    switch (month) {
        case 2:
            return isLeapYear(year) ? 29 : 28;
        case 4:
        case 6:
        case 9:
        case 11:
            return 30;
        default:
            return month >= 1 && month <= 12 ? 31 : 0;
    }
}

export function isValidCalendarDate(year: number, month: number, day: number): boolean {
    if (year < 0 || year > 9999 || month < 1 || month > 12) {
        return false;
    }
    return day >= 1 && day <= daysInMonth(year, month);
}

/**
 * Howard Hinnant proleptic Gregorian civil -> days since 1970-01-01.
 * Avoids JS Date's 0..99 -> 1900..1999 quirk and DST entirely.
 */
export function daysFromCivil(year: number, month: number, day: number): number {
    const y = month <= 2 ? year - 1 : year;
    const era = Math.floor(y / 400);
    const yoe = y - era * 400;
    const mp = month > 2 ? month - 3 : month + 9;
    const doy = Math.floor((153 * mp + 2) / 5) + day - 1;
    const doe = yoe * 365 + Math.floor(yoe / 4) - Math.floor(yoe / 100) + doy;
    return era * 146097 + doe - 719468;
}

/**
 * Howard Hinnant days since 1970-01-01 -> proleptic Gregorian civil date.
 */
export function civilFromDays(epochDays: number): { year: number; month: number; day: number } {
    const z = epochDays + 719468;
    const era = Math.floor(z / 146097);
    const doe = z - era * 146097;
    const yoe = Math.floor(
        (doe - Math.floor(doe / 1460) + Math.floor(doe / 36524) - Math.floor(doe / 146096)) / 365,
    );
    const y = yoe + era * 400;
    const doy = doe - (365 * yoe + Math.floor(yoe / 4) - Math.floor(yoe / 100));
    const mp = Math.floor((5 * doy + 2) / 153);
    const day = doy - Math.floor((153 * mp + 2) / 5) + 1;
    const month = mp < 10 ? mp + 3 : mp - 9;
    const year = month <= 2 ? y + 1 : y;
    return { year, month, day };
}

function getRawLocalParts(
    utcMs: number,
    timezone: string,
): { year: number; month: number; day: number; hour: number; minute: number; second: number } {
    const formatter = getTzFormatter(timezone);
    const parts = formatter.formatToParts(new Date(utcMs));
    let year = 1970;
    let month = 1;
    let day = 1;
    let hour = 0;
    let minute = 0;
    let second = 0;

    for (const part of parts) {
        switch (part.type) {
            case 'year':
                year = Number(part.value);
                break;
            case 'month':
                month = Number(part.value);
                break;
            case 'day':
                day = Number(part.value);
                break;
            case 'hour':
                hour = Number(part.value) % 24;
                break;
            case 'minute':
                minute = Number(part.value);
                break;
            case 'second':
                second = Number(part.value);
                break;
            default:
                break;
        }
    }

    return { year, month, day, hour, minute, second };
}

/**
 * Returns timezone UTC offset in ms (positive east of UTC) at the given UTC instant.
 * Uses Intl.DateTimeFormat solely for timezone offset resolution per E10 §0.1.
 */
export function getTimezoneOffsetMs(timezone: string, utcMs: number): number {
    const { year, month, day, hour, minute, second } = getRawLocalParts(utcMs, timezone);
    const localAsUtcMs =
        daysFromCivil(year, month, day) * MS_PER_DAY +
        (hour * 3600 + minute * 60 + second) * MS_PER_SECOND;
    const flooredUtcSecMs = Math.floor(utcMs / MS_PER_SECOND) * MS_PER_SECOND;
    return localAsUtcMs - flooredUtcSecMs;
}

/**
 * Converts a local wall-clock timestamp (no offset) in `timezone` to UTC epoch ms.
 * - DST gap: shifts forward by the gap (matching PHP DateTimeImmutable).
 * - Ambiguous fall-back time: takes the earlier offset (larger offset east of UTC).
 */
export function localToUtcMs(
    year: number,
    month: number,
    day: number,
    hour: number,
    minute: number,
    second: number,
    ms: number,
    timezone: string,
): number {
    const wallMs =
        daysFromCivil(year, month, day) * MS_PER_DAY +
        (hour * 3600 + minute * 60 + second) * MS_PER_SECOND +
        ms;

    if (timezone === 'UTC' || timezone === 'Etc/UTC') {
        return wallMs;
    }

    const offBefore = getTimezoneOffsetMs(timezone, wallMs - MS_PER_DAY);
    const offAfter = getTimezoneOffsetMs(timezone, wallMs + MS_PER_DAY);
    const offMid = getTimezoneOffsetMs(timezone, wallMs);

    const uniqueOffsets = Array.from(new Set<number>([offBefore, offAfter, offMid])).sort(
        (a, b) => b - a,
    );

    // Largest offset yields earliest UTC instant `wallMs - offset` for ambiguous times.
    for (const offset of uniqueOffsets) {
        const candidate = wallMs - offset;
        if (getTimezoneOffsetMs(timezone, candidate) === offset) {
            return candidate;
        }
    }

    // DST spring-forward gap: wallMs - offBefore shifts forward by (offAfter - offBefore).
    // Verify with exact gap shift using min(offBefore, offAfter).
    const preGapOffset = offBefore <= offAfter ? offBefore : Math.min(...uniqueOffsets);
    return wallMs - preGapOffset;
}

export function epochMsToLocalParts(epochMs: number, timezone: string): LocalDateTimeParts {
    const ms = ((epochMs % MS_PER_SECOND) + MS_PER_SECOND) % MS_PER_SECOND;
    const { year, month, day, hour, minute, second } = getRawLocalParts(epochMs, timezone);
    const epochDays = daysFromCivil(year, month, day);
    // 1970-01-01 (epochDays = 0) was Thursday (4).
    const weekday = ((epochDays + 4) % 7 + 7) % 7;
    return { year, month, day, hour, minute, second, ms, weekday, epochDays };
}

/**
 * Parses an ISO date, datetime, or time strictly according to E10 §0.5.
 */
export function toDate(value: unknown, timezone: string): ParsedTemporal | null {
    if (typeof value !== 'string') {
        return null;
    }

    const dateMatch = DATE_RE.exec(value);
    if (dateMatch !== null) {
        const year = Number(dateMatch[1]);
        const month = Number(dateMatch[2]);
        const day = Number(dateMatch[3]);
        if (!isValidCalendarDate(year, month, day)) {
            return null;
        }
        return {
            kind: 'date',
            year,
            month,
            day,
            epochDays: daysFromCivil(year, month, day),
        };
    }

    const dtMatch = DATETIME_RE.exec(value);
    if (dtMatch !== null) {
        const year = Number(dtMatch[1]);
        const month = Number(dtMatch[2]);
        const day = Number(dtMatch[3]);
        const hour = Number(dtMatch[4]);
        const minute = Number(dtMatch[5]);
        const second = dtMatch[6] !== undefined ? Number(dtMatch[6]) : 0;
        const frac = dtMatch[7];
        const ms = frac !== undefined ? Number(frac.slice(0, 3).padEnd(3, '0')) : 0;
        const offsetRaw = dtMatch[8];

        if (
            !isValidCalendarDate(year, month, day) ||
            hour > 23 ||
            minute > 59 ||
            second > 59
        ) {
            return null;
        }

        if (offsetRaw === undefined) {
            return {
                kind: 'datetime',
                epochMs: normalizeZero(
                    localToUtcMs(year, month, day, hour, minute, second, ms, timezone),
                ),
            };
        }

        let offsetMinutes = 0;
        if (offsetRaw !== 'Z') {
            const sign = offsetRaw.charAt(0) === '-' ? -1 : 1;
            const offH = Number(offsetRaw.slice(1, 3));
            const offM = Number(offsetRaw.slice(4, 6));
            if (offH > 23 || offM > 59) {
                return null;
            }
            offsetMinutes = sign * (offH * 60 + offM);
        }

        const wallMs =
            daysFromCivil(year, month, day) * MS_PER_DAY +
            (hour * 3600 + minute * 60 + second) * MS_PER_SECOND +
            ms;
        return {
            kind: 'datetime',
            epochMs: normalizeZero(wallMs - offsetMinutes * MS_PER_MINUTE),
        };
    }

    const timeMatch = TIME_RE.exec(value);
    if (timeMatch !== null) {
        const hour = Number(timeMatch[1]);
        const minute = Number(timeMatch[2]);
        const second = timeMatch[3] !== undefined ? Number(timeMatch[3]) : 0;
        if (hour > 23 || minute > 59 || second > 59) {
            return null;
        }
        return {
            kind: 'time',
            seconds: hour * 3600 + minute * 60 + second,
        };
    }

    return null;
}

export function isRelativeDate(value: unknown): value is Extract<DateOperand, { relative: string }> {
    if (typeof value !== 'object' || value === null || Array.isArray(value)) {
        return false;
    }
    const rec = value as Record<string, unknown>;
    return rec.relative === 'today' || rec.relative === 'now';
}

export function todayInTimezone(nowMs: number, timezone: string): ParsedDate {
    const parts = epochMsToLocalParts(nowMs, timezone);
    return {
        kind: 'date',
        year: parts.year,
        month: parts.month,
        day: parts.day,
        epochDays: parts.epochDays,
    };
}

export function resolveDateOperand(
    operand: unknown,
    nowMs: number,
    timezone: string,
): ParsedTemporal | null {
    if (typeof operand === 'string') {
        return toDate(operand, timezone);
    }

    if (isRelativeDate(operand)) {
        if (operand.relative === 'today') {
            const rawOffset = operand.offsetDays ?? 0;
            if (typeof rawOffset !== 'number' || !Number.isFinite(rawOffset)) {
                return null;
            }
            const today = todayInTimezone(nowMs, timezone);
            const targetDays = today.epochDays + Math.trunc(rawOffset);
            const civil = civilFromDays(targetDays);
            if (!isValidCalendarDate(civil.year, civil.month, civil.day)) {
                return null;
            }
            return {
                kind: 'date',
                year: civil.year,
                month: civil.month,
                day: civil.day,
                epochDays: targetDays,
            };
        }

        const rawMinutes = operand.offsetMinutes ?? 0;
        if (typeof rawMinutes !== 'number' || !Number.isFinite(rawMinutes)) {
            return null;
        }
        return {
            kind: 'datetime',
            epochMs: normalizeZero(nowMs + Math.trunc(rawMinutes) * MS_PER_MINUTE),
        };
    }

    return null;
}

/**
 * Compares two parsed temporals using E10 §2 granularity rules.
 * Returns negative, 0, positive, or null when incompatible (time vs date/datetime).
 */
export function compareTemporal(
    left: ParsedTemporal,
    right: ParsedTemporal,
    timezone: string,
): number | null {
    if (left.kind === 'time' && right.kind === 'time') {
        return left.seconds - right.seconds;
    }
    if (left.kind === 'time' || right.kind === 'time') {
        return null;
    }
    if (left.kind === 'date' && right.kind === 'date') {
        return left.epochDays - right.epochDays;
    }
    if (left.kind === 'datetime' && right.kind === 'datetime') {
        return left.epochMs - right.epochMs;
    }
    const leftDays =
        left.kind === 'date'
            ? left.epochDays
            : epochMsToLocalParts(left.epochMs, timezone).epochDays;
    const rightDays =
        right.kind === 'date'
            ? right.epochDays
            : epochMsToLocalParts(right.epochMs, timezone).epochDays;
    return leftDays - rightDays;
}

export function formatIsoDate(year: number, month: number, day: number): string {
    return `${String(year).padStart(4, '0')}-${String(month).padStart(2, '0')}-${String(day).padStart(2, '0')}`;
}

export function formatUtcIsoMs(epochMs: number): string {
    const dt = new Date(epochMs);
    const year = dt.getUTCFullYear();
    const month = dt.getUTCMonth() + 1;
    const day = dt.getUTCDate();
    const hour = dt.getUTCHours();
    const minute = dt.getUTCMinutes();
    const second = dt.getUTCSeconds();
    const ms = dt.getUTCMilliseconds();
    return `${formatIsoDate(year, month, day)}T${String(hour).padStart(2, '0')}:${String(minute).padStart(2, '0')}:${String(second).padStart(2, '0')}.${String(ms).padStart(3, '0')}Z`;
}

/**
 * E10 §5.3 addDays:
 * - date: proleptic Gregorian calendar arithmetic -> YYYY-MM-DD
 * - datetime: UTC instant + trunc(n) * 86,400 s -> YYYY-MM-DDTHH:mm:ss.sssZ
 */
export function addDaysToValue(value: unknown, n: number, timezone: string): string | null {
    if (!Number.isFinite(n)) {
        return null;
    }
    const parsed = toDate(value, timezone);
    if (parsed === null || parsed.kind === 'time') {
        return null;
    }

    const days = Math.trunc(n);
    if (parsed.kind === 'date') {
        const target = civilFromDays(parsed.epochDays + days);
        if (!isValidCalendarDate(target.year, target.month, target.day)) {
            return null;
        }
        return formatIsoDate(target.year, target.month, target.day);
    }

    const targetMs = parsed.epochMs + days * MS_PER_DAY;
    if (!Number.isFinite(targetMs)) {
        return null;
    }
    const targetYear = new Date(targetMs).getUTCFullYear();
    if (targetYear < 0 || targetYear > 9999) {
        return null;
    }
    return formatUtcIsoMs(targetMs);
}

/**
 * E10 §5.3 diffDays: signed integer `b - a` using calendar dates in `timezone`.
 */
export function diffDaysBetween(a: unknown, b: unknown, timezone: string): number | null {
    const left = toDate(a, timezone);
    const right = toDate(b, timezone);
    if (left === null || right === null || left.kind === 'time' || right.kind === 'time') {
        return null;
    }
    const leftDays =
        left.kind === 'date'
            ? left.epochDays
            : epochMsToLocalParts(left.epochMs, timezone).epochDays;
    const rightDays =
        right.kind === 'date'
            ? right.epochDays
            : epochMsToLocalParts(right.epochMs, timezone).epochDays;
    return normalizeZero(rightDays - leftDays);
}

/**
 * E10 §5.3 diffYears: whole years, symmetric and negated when b < a.
 */
export function diffYearsBetween(a: unknown, b: unknown, timezone: string): number | null {
    const left = toDate(a, timezone);
    const right = toDate(b, timezone);
    if (left === null || right === null || left.kind === 'time' || right.kind === 'time') {
        return null;
    }

    const leftParts =
        left.kind === 'date'
            ? { year: left.year, month: left.month, day: left.day, epochDays: left.epochDays }
            : epochMsToLocalParts(left.epochMs, timezone);
    const rightParts =
        right.kind === 'date'
            ? { year: right.year, month: right.month, day: right.day, epochDays: right.epochDays }
            : epochMsToLocalParts(right.epochMs, timezone);

    if (rightParts.epochDays < leftParts.epochDays) {
        const adjust =
            leftParts.month < rightParts.month ||
            (leftParts.month === rightParts.month && leftParts.day < rightParts.day)
                ? 1
                : 0;
        return normalizeZero(-(leftParts.year - rightParts.year - adjust));
    }

    const adjust =
        rightParts.month < leftParts.month ||
        (rightParts.month === leftParts.month && rightParts.day < leftParts.day)
            ? 1
            : 0;
    return normalizeZero(rightParts.year - leftParts.year - adjust);
}

const DATE_FORMAT_TOKENS = [
    'MMMM',
    'EEEE',
    'yyyy',
    'MMM',
    'EEE',
    'MM',
    'dd',
    'HH',
    'hh',
    'mm',
    'ss',
    'yy',
    'M',
    'd',
    'H',
    'h',
    'a',
] as const;

type DateFormatToken = (typeof DATE_FORMAT_TOKENS)[number];

type PatternSegment =
    | { kind: 'literal'; text: string }
    | { kind: 'token'; token: DateFormatToken };

function isAsciiLetter(ch: string): boolean {
    const code = ch.charCodeAt(0);
    return (code >= 65 && code <= 90) || (code >= 97 && code <= 122);
}

/**
 * Parses a date format pattern into validated literal/token segments.
 * Returns null if the pattern contains unknown ASCII format letters or an unterminated quote.
 */
function parseDateFormatPattern(pattern: string): PatternSegment[] | null {
    const segments: PatternSegment[] = [];
    let i = 0;

    while (i < pattern.length) {
        const ch = pattern.charAt(i);

        if (ch === "'") {
            if (pattern.charAt(i + 1) === "'") {
                segments.push({ kind: 'literal', text: "'" });
                i += 2;
                continue;
            }
            i += 1;
            let text = '';
            let closed = false;
            while (i < pattern.length) {
                const c = pattern.charAt(i);
                if (c === "'") {
                    if (pattern.charAt(i + 1) === "'") {
                        text += "'";
                        i += 2;
                        continue;
                    }
                    i += 1;
                    closed = true;
                    break;
                }
                text += c;
                i += 1;
            }
            if (!closed) {
                return null;
            }
            segments.push({ kind: 'literal', text });
            continue;
        }

        if (isAsciiLetter(ch)) {
            let matched: DateFormatToken | null = null;
            for (const token of DATE_FORMAT_TOKENS) {
                if (pattern.startsWith(token, i)) {
                    matched = token;
                    break;
                }
            }
            if (matched === null) {
                return null;
            }
            // Reject longer runs of the same letter (e.g., "yyyyy" or "MMMMM")
            const nextChar = pattern.charAt(i + matched.length);
            if (nextChar !== '' && nextChar === matched.charAt(matched.length - 1)) {
                return null;
            }
            segments.push({ kind: 'token', token: matched });
            i += matched.length;
            continue;
        }

        segments.push({ kind: 'literal', text: ch });
        i += 1;
    }

    return segments;
}

export function isValidDateFormatPattern(pattern: string): boolean {
    return parseDateFormatPattern(pattern) !== null;
}

/**
 * E10 §5.3 format_date using shared locale-data.json month/weekday/am/pm names.
 */
export function formatDateValue(
    value: unknown,
    pattern: string,
    timezone: string,
    locale?: string | null,
): string | null {
    const parsed = toDate(value, timezone);
    if (parsed === null || parsed.kind === 'time') {
        return null;
    }

    const segments = parseDateFormatPattern(pattern);
    if (segments === null) {
        return null;
    }

    const parts: LocalDateTimeParts =
        parsed.kind === 'date'
            ? {
                  year: parsed.year,
                  month: parsed.month,
                  day: parsed.day,
                  hour: 0,
                  minute: 0,
                  second: 0,
                  ms: 0,
                  weekday: ((parsed.epochDays + 4) % 7 + 7) % 7,
                  epochDays: parsed.epochDays,
              }
            : epochMsToLocalParts(parsed.epochMs, timezone);

    const localeData = getLocaleData(locale);
    const hour12 = parts.hour % 12 === 0 ? 12 : parts.hour % 12;

    let out = '';
    for (const seg of segments) {
        if (seg.kind === 'literal') {
            out += seg.text;
            continue;
        }
        switch (seg.token) {
            case 'yyyy':
                out += String(parts.year).padStart(4, '0');
                break;
            case 'yy':
                out += String(parts.year).padStart(4, '0').slice(-2);
                break;
            case 'MMMM':
                out += localeData.months[parts.month - 1] ?? '';
                break;
            case 'MMM':
                out += localeData.monthsShort[parts.month - 1] ?? '';
                break;
            case 'MM':
                out += String(parts.month).padStart(2, '0');
                break;
            case 'M':
                out += String(parts.month);
                break;
            case 'dd':
                out += String(parts.day).padStart(2, '0');
                break;
            case 'd':
                out += String(parts.day);
                break;
            case 'EEEE':
                out += localeData.weekdays[parts.weekday] ?? '';
                break;
            case 'EEE':
                out += localeData.weekdaysShort[parts.weekday] ?? '';
                break;
            case 'HH':
                out += String(parts.hour).padStart(2, '0');
                break;
            case 'H':
                out += String(parts.hour);
                break;
            case 'hh':
                out += String(hour12).padStart(2, '0');
                break;
            case 'h':
                out += String(hour12);
                break;
            case 'mm':
                out += String(parts.minute).padStart(2, '0');
                break;
            case 'ss':
                out += String(parts.second).padStart(2, '0');
                break;
            case 'a':
                out += parts.hour < 12 ? localeData.am : localeData.pm;
                break;
        }
    }

    return out;
}
