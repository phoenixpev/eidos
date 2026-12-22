import type {
    DurationUnit,
    DurationWire,
    FirstDayOfWeek,
} from '../types/fields-additional';
import { civilFromDays, daysFromCivil, daysInMonth, isLeapYear } from './dates';

export const DURATION_UNITS: readonly DurationUnit[] = [
    'years',
    'months',
    'weeks',
    'days',
    'hours',
    'minutes',
    'seconds',
] as const;

export const FIXED_DURATION_UNIT_SECONDS: Record<
    Exclude<DurationUnit, 'years' | 'months'>,
    number
> = {
    weeks: 604_800,
    days: 86_400,
    hours: 3_600,
    minutes: 60,
    seconds: 1,
};

export const MAX_DURATION_UNIT_VALUE = 1_000_000;

const DURATION_REFERENCE_YEAR = 2000;
const DURATION_REFERENCE_MONTH = 1;
const DURATION_REFERENCE_DAY = 1;

const ISO_DURATION_RE =
    /^P(?:(\d+)Y)?(?:(\d+)M)?(?:(\d+)W)?(?:(\d+)D)?(?:T(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?)?$/;
const MONTH_RE = /^(\d{4})-(0[1-9]|1[0-2])$/;
const ISO_WEEK_RE = /^(\d{4})-W(0[1-9]|[1-4]\d|5[0-3])$/;

const UNIT_DISPLAY_LABELS: Record<DurationUnit, { singular: string; plural: string }> = {
    years: { singular: 'year', plural: 'years' },
    months: { singular: 'month', plural: 'months' },
    weeks: { singular: 'week', plural: 'weeks' },
    days: { singular: 'day', plural: 'days' },
    hours: { singular: 'hour', plural: 'hours' },
    minutes: { singular: 'minute', plural: 'minutes' },
    seconds: { singular: 'second', plural: 'seconds' },
};

// ---------------------------------------------------------------------------
// Duration helpers (E07 §9)
// ---------------------------------------------------------------------------

export function isFixedLengthDurationUnits(units: readonly DurationUnit[]): boolean {
    return !units.includes('years') && !units.includes('months');
}

export function isValidDurationInteger(value: unknown): value is number {
    return (
        typeof value === 'number' &&
        Number.isInteger(value) &&
        value >= 0 &&
        value <= MAX_DURATION_UNIT_VALUE
    );
}

export function parseIsoDuration(raw: string): DurationWire | null {
    if (typeof raw !== 'string') {
        return null;
    }
    const trimmed = raw.trim();
    if (trimmed === 'P' || trimmed === 'PT' || trimmed.endsWith('T')) {
        return null;
    }
    const match = ISO_DURATION_RE.exec(trimmed);
    if (!match) {
        return null;
    }

    const out: DurationWire = {};
    const fields: Array<[DurationUnit, string | undefined]> = [
        ['years', match[1]],
        ['months', match[2]],
        ['weeks', match[3]],
        ['days', match[4]],
        ['hours', match[5]],
        ['minutes', match[6]],
        ['seconds', match[7]],
    ];

    let foundAny = false;
    for (const [unit, segment] of fields) {
        if (segment === undefined) {
            continue;
        }
        const parsed = Number(segment);
        if (!isValidDurationInteger(parsed)) {
            return null;
        }
        out[unit] = parsed;
        foundAny = true;
    }

    return foundAny ? out : null;
}

export function formatIsoDuration(
    wire: DurationWire,
    units?: readonly DurationUnit[],
): string {
    const allowed = units ? new Set<DurationUnit>(units) : null;
    const read = (unit: DurationUnit): number => {
        if (allowed && !allowed.has(unit)) {
            return 0;
        }
        const val = wire[unit];
        return typeof val === 'number' && Number.isInteger(val) && val > 0 ? val : 0;
    };

    const y = read('years');
    const mo = read('months');
    const w = read('weeks');
    const d = read('days');
    const h = read('hours');
    const mi = read('minutes');
    const s = read('seconds');

    let datePart = '';
    if (y > 0) datePart += `${y}Y`;
    if (mo > 0) datePart += `${mo}M`;
    if (w > 0) datePart += `${w}W`;
    if (d > 0) datePart += `${d}D`;

    let timePart = '';
    if (h > 0) timePart += `${h}H`;
    if (mi > 0) timePart += `${mi}M`;
    if (s > 0) timePart += `${s}S`;

    if (datePart === '' && timePart === '') {
        return 'PT0S';
    }
    return `P${datePart}${timePart !== '' ? `T${timePart}` : ''}`;
}

/**
 * Converts a duration (wire object, ISO-8601 string, or seconds number) to total seconds.
 * When `years` or `months` are present, computes relative to the fixed reference date
 * `2000-01-01` (matching E07 §9 and PHP `CarbonInterval` comparison semantics).
 */
export function durationToSeconds(
    value: DurationWire | string | number | null | undefined,
): number | null {
    if (value === null || value === undefined || value === '') {
        return null;
    }
    if (typeof value === 'number') {
        return Number.isFinite(value) && value >= 0 ? Math.trunc(value) : null;
    }
    const wire = typeof value === 'string' ? parseIsoDuration(value) : value;
    if (!wire) {
        return null;
    }

    const years = wire.years ?? 0;
    const months = wire.months ?? 0;
    const weeks = wire.weeks ?? 0;
    const days = wire.days ?? 0;
    const hours = wire.hours ?? 0;
    const minutes = wire.minutes ?? 0;
    const seconds = wire.seconds ?? 0;

    if (
        !isValidDurationInteger(years) ||
        !isValidDurationInteger(months) ||
        !isValidDurationInteger(weeks) ||
        !isValidDurationInteger(days) ||
        !isValidDurationInteger(hours) ||
        !isValidDurationInteger(minutes) ||
        !isValidDurationInteger(seconds)
    ) {
        return null;
    }

    const fixedSeconds =
        weeks * FIXED_DURATION_UNIT_SECONDS.weeks +
        days * FIXED_DURATION_UNIT_SECONDS.days +
        hours * FIXED_DURATION_UNIT_SECONDS.hours +
        minutes * FIXED_DURATION_UNIT_SECONDS.minutes +
        seconds;

    if (years === 0 && months === 0) {
        return fixedSeconds;
    }

    const startDays = daysFromCivil(
        DURATION_REFERENCE_YEAR,
        DURATION_REFERENCE_MONTH,
        DURATION_REFERENCE_DAY,
    );
    const totalMonths = DURATION_REFERENCE_MONTH - 1 + years * 12 + months;
    const targetYear = DURATION_REFERENCE_YEAR + Math.floor(totalMonths / 12);
    const targetMonth = (totalMonths % 12) + 1;
    const targetDay = Math.min(DURATION_REFERENCE_DAY, daysInMonth(targetYear, targetMonth));
    const endDays = daysFromCivil(targetYear, targetMonth, targetDay);

    return (endDays - startDays) * FIXED_DURATION_UNIT_SECONDS.days + fixedSeconds;
}

/**
 * Distributes a non-negative number of seconds into the provided fixed-length units.
 */
export function secondsToDuration(
    totalSeconds: number,
    units: readonly DurationUnit[],
): DurationWire {
    const out: DurationWire = {};
    if (!Number.isFinite(totalSeconds) || totalSeconds < 0) {
        return out;
    }
    const fixedOrdered = DURATION_UNITS.filter(
        (unit): unit is Exclude<DurationUnit, 'years' | 'months'> =>
            unit !== 'years' && unit !== 'months' && units.includes(unit),
    );
    if (fixedOrdered.length === 0) {
        return out;
    }

    let remaining = Math.trunc(totalSeconds);
    for (const unit of fixedOrdered) {
        const unitSeconds = FIXED_DURATION_UNIT_SECONDS[unit];
        const count = Math.floor(remaining / unitSeconds);
        if (count > 0) {
            out[unit] = count;
            remaining -= count * unitSeconds;
        }
    }

    return out;
}

/**
 * Normalizes a duration wire value by carrying over overflow across fixed-length
 * units present in `units` (e.g. `90 minutes` -> `1 hour, 30 minutes`).
 * Years and months are preserved untouched because they are variable-length.
 */
export function normalizeDurationWire(
    wire: DurationWire,
    units: readonly DurationUnit[],
): DurationWire {
    const out: DurationWire = {};
    if (units.includes('years') && (wire.years ?? 0) > 0) {
        out.years = wire.years;
    }
    if (units.includes('months') && (wire.months ?? 0) > 0) {
        out.months = wire.months;
    }

    const fixedWire: DurationWire = {
        weeks: units.includes('weeks') ? (wire.weeks ?? 0) : 0,
        days: units.includes('days') ? (wire.days ?? 0) : 0,
        hours: units.includes('hours') ? (wire.hours ?? 0) : 0,
        minutes: units.includes('minutes') ? (wire.minutes ?? 0) : 0,
        seconds: units.includes('seconds') ? (wire.seconds ?? 0) : 0,
    };

    const totalFixedSeconds = durationToSeconds(fixedWire);
    if (totalFixedSeconds !== null && totalFixedSeconds > 0) {
        const redistributed = secondsToDuration(totalFixedSeconds, units);
        Object.assign(out, redistributed);
    }

    return out;
}

export function hydrateDurationWire(
    value: DurationWire | string | number | null | undefined,
    units: readonly DurationUnit[],
): DurationWire {
    if (value === null || value === undefined || value === '') {
        return {};
    }
    if (typeof value === 'number') {
        return secondsToDuration(value, units);
    }
    if (typeof value === 'string') {
        const parsed = parseIsoDuration(value);
        if (!parsed) {
            return {};
        }
        return normalizeDurationWire(parsed, units);
    }
    const out: DurationWire = {};
    for (const unit of units) {
        const raw = value[unit];
        if (typeof raw === 'number' && Number.isInteger(raw) && raw >= 0) {
            out[unit] = raw;
        }
    }
    return out;
}

interface IntlDurationFormatLike {
    format: (duration: DurationWire) => string;
}

type IntlWithDurationFormat = typeof Intl & {
    DurationFormat?: new (
        locales?: string | string[],
        options?: { style?: 'long' | 'short' | 'narrow' | 'digital' },
    ) => IntlDurationFormatLike;
};

export function formatDurationDisplay(
    value: DurationWire | string | number | null | undefined,
    options: { locale?: string; units?: readonly DurationUnit[] } = {},
): string {
    const units = options.units ?? DURATION_UNITS;
    const wire = hydrateDurationWire(value, units);
    const nonZero: DurationWire = {};
    let hasValue = false;

    for (const unit of DURATION_UNITS) {
        const count = wire[unit];
        if (typeof count === 'number' && count > 0) {
            nonZero[unit] = count;
            hasValue = true;
        }
    }

    if (!hasValue) {
        const fallbackUnit = units[units.length - 1] ?? 'seconds';
        const labels = UNIT_DISPLAY_LABELS[fallbackUnit];
        return `0 ${labels.plural}`;
    }

    const intlWithDuration = Intl as IntlWithDurationFormat;
    if (typeof intlWithDuration.DurationFormat === 'function') {
        try {
            return new intlWithDuration.DurationFormat(options.locale, { style: 'long' }).format(
                nonZero,
            );
        } catch {
            // Fall through to plain English formatter.
        }
    }

    const parts: string[] = [];
    for (const unit of DURATION_UNITS) {
        const count = nonZero[unit];
        if (typeof count === 'number' && count > 0) {
            const labels = UNIT_DISPLAY_LABELS[unit];
            parts.push(`${count} ${count === 1 ? labels.singular : labels.plural}`);
        }
    }
    return parts.join(', ');
}

// ---------------------------------------------------------------------------
// Month helpers (E07 §9)
// ---------------------------------------------------------------------------

export function isValidMonthString(value: string): boolean {
    return typeof value === 'string' && MONTH_RE.test(value);
}

export function parseMonthString(value: string): { year: number; month: number } | null {
    const match = MONTH_RE.exec(value);
    if (!match) {
        return null;
    }
    return {
        year: Number(match[1]),
        month: Number(match[2]),
    };
}

export function formatMonthKey(year: number, month: number): string {
    return `${String(year).padStart(4, '0')}-${String(month).padStart(2, '0')}`;
}

export function compareMonths(a: string, b: string): number {
    const pa = parseMonthString(a);
    const pb = parseMonthString(b);
    if (!pa || !pb) {
        return a.localeCompare(b);
    }
    if (pa.year !== pb.year) {
        return pa.year - pb.year;
    }
    return pa.month - pb.month;
}

export function isMonthInRange(
    month: string,
    min?: string | null,
    max?: string | null,
): boolean {
    if (!isValidMonthString(month)) {
        return false;
    }
    if (min && isValidMonthString(min) && compareMonths(month, min) < 0) {
        return false;
    }
    if (max && isValidMonthString(max) && compareMonths(month, max) > 0) {
        return false;
    }
    return true;
}

export function formatMonthName(
    month: number,
    locale?: string,
    style: 'short' | 'long' = 'short',
): string {
    const safeMonth = Math.min(12, Math.max(1, month));
    const date = new Date(Date.UTC(2024, safeMonth - 1, 1));
    try {
        return new Intl.DateTimeFormat(locale, { month: style, timeZone: 'UTC' }).format(date);
    } catch {
        return new Intl.DateTimeFormat('en', { month: style, timeZone: 'UTC' }).format(date);
    }
}

export function formatMonthValue(value: string, locale?: string): string {
    const parsed = parseMonthString(value);
    if (!parsed) {
        return value;
    }
    const date = new Date(Date.UTC(parsed.year, parsed.month - 1, 1));
    try {
        return new Intl.DateTimeFormat(locale, {
            month: 'long',
            year: 'numeric',
            timeZone: 'UTC',
        }).format(date);
    } catch {
        return `${formatMonthName(parsed.month, 'en', 'long')} ${parsed.year}`;
    }
}

export function getCurrentMonthString(now: Date = new Date()): string {
    return formatMonthKey(now.getFullYear(), now.getMonth() + 1);
}

// ---------------------------------------------------------------------------
// Year helpers (E07 §9)
// ---------------------------------------------------------------------------

export function buildYearOptions(min: number, max: number, descending = false): number[] {
    if (!Number.isInteger(min) || !Number.isInteger(max) || min > max) {
        return [];
    }
    const years: number[] = [];
    if (descending) {
        for (let y = max; y >= min; y -= 1) {
            years.push(y);
        }
    } else {
        for (let y = min; y <= max; y += 1) {
            years.push(y);
        }
    }
    return years;
}

export function filterYearOptions(years: readonly number[], query: string): number[] {
    const trimmed = query.trim();
    if (trimmed.length === 0) {
        return [...years];
    }
    const prefixMatches: number[] = [];
    const containsMatches: number[] = [];
    for (const year of years) {
        const text = String(year);
        if (text.startsWith(trimmed)) {
            prefixMatches.push(year);
        } else if (text.includes(trimmed)) {
            containsMatches.push(year);
        }
    }
    return [...prefixMatches, ...containsMatches];
}

// ---------------------------------------------------------------------------
// ISO Week helpers (E07 §9 — pure proleptic Gregorian civil math)
// ---------------------------------------------------------------------------

export interface CivilDate {
    year: number;
    month: number;
    day: number;
}

export interface CalendarWeekDay {
    year: number;
    month: number;
    day: number;
    isoDate: string;
    inCurrentMonth: boolean;
    isoYear: number;
    isoWeek: number;
    isoWeekString: string;
    isToday: boolean;
}

export interface CalendarWeekRow {
    key: string;
    primaryIsoWeek: string;
    primaryIsoYear: number;
    primaryIsoWeekNumber: number;
    days: CalendarWeekDay[];
}

/**
 * ISO 8601 weekday: Monday = 1, ..., Sunday = 7.
 */
export function isoWeekdayFromCivil(year: number, month: number, day: number): number {
    const epochDays = daysFromCivil(year, month, day);
    // 1970-01-01 (epochDays = 0) was Thursday (4).
    return (((epochDays + 3) % 7) + 7) % 7 + 1;
}

/**
 * Number of ISO weeks in `isoYear` (52 or 53).
 * A year has 53 ISO weeks iff Jan 1 is Thursday, or Dec 31 is Thursday
 * (equivalently Jan 1 is Wednesday in a leap year).
 */
export function isoWeeksInYear(isoYear: number): 52 | 53 {
    const jan1Day = isoWeekdayFromCivil(isoYear, 1, 1);
    if (jan1Day === 4 || (jan1Day === 3 && isLeapYear(isoYear))) {
        return 53;
    }
    return 52;
}

export function formatIsoWeekString(isoYear: number, isoWeek: number): string {
    return `${String(isoYear).padStart(4, '0')}-W${String(isoWeek).padStart(2, '0')}`;
}

export function parseIsoWeekString(value: string): { isoYear: number; isoWeek: number } | null {
    const match = ISO_WEEK_RE.exec(value);
    if (!match) {
        return null;
    }
    const isoYear = Number(match[1]);
    const isoWeek = Number(match[2]);
    if (isoWeek < 1 || isoWeek > isoWeeksInYear(isoYear)) {
        return null;
    }
    return { isoYear, isoWeek };
}

export function isValidIsoWeek(value: string): boolean {
    return parseIsoWeekString(value) !== null;
}

/**
 * Computes the ISO 8601 week-numbering year and week number for a civil date.
 * Example: 2026-12-31 -> 2026-W53; 2027-01-01 -> 2026-W53.
 */
export function getIsoWeekFromDate(
    year: number,
    month: number,
    day: number,
): { isoYear: number; isoWeek: number; weekString: string } {
    const epochDays = daysFromCivil(year, month, day);
    const weekday = isoWeekdayFromCivil(year, month, day);
    // Thursday of the same ISO week defines the ISO week-numbering year.
    const thursdayEpochDays = epochDays + (4 - weekday);
    const thursday = civilFromDays(thursdayEpochDays);
    const isoYear = thursday.year;
    const jan4EpochDays = daysFromCivil(isoYear, 1, 4);
    const jan4Weekday = isoWeekdayFromCivil(isoYear, 1, 4);
    const week1MondayEpochDays = jan4EpochDays - (jan4Weekday - 1);
    const isoWeek = Math.floor((thursdayEpochDays - week1MondayEpochDays) / 7) + 1;
    return {
        isoYear,
        isoWeek,
        weekString: formatIsoWeekString(isoYear, isoWeek),
    };
}

/**
 * Returns the Monday (`start`) and Sunday (`end`) civil dates of an ISO week string.
 */
export function getIsoWeekDateRange(
    weekString: string,
): { start: CivilDate; end: CivilDate } | null {
    const parsed = parseIsoWeekString(weekString);
    if (!parsed) {
        return null;
    }
    const jan4EpochDays = daysFromCivil(parsed.isoYear, 1, 4);
    const jan4Weekday = isoWeekdayFromCivil(parsed.isoYear, 1, 4);
    const week1Monday = jan4EpochDays - (jan4Weekday - 1);
    const startEpochDays = week1Monday + (parsed.isoWeek - 1) * 7;
    return {
        start: civilFromDays(startEpochDays),
        end: civilFromDays(startEpochDays + 6),
    };
}

export function compareIsoWeeks(a: string, b: string): number {
    const pa = parseIsoWeekString(a);
    const pb = parseIsoWeekString(b);
    if (!pa || !pb) {
        return a.localeCompare(b);
    }
    if (pa.isoYear !== pb.isoYear) {
        return pa.isoYear - pb.isoYear;
    }
    return pa.isoWeek - pb.isoWeek;
}

export function isIsoWeekInRange(
    week: string,
    min?: string | null,
    max?: string | null,
): boolean {
    if (!isValidIsoWeek(week)) {
        return false;
    }
    if (min && isValidIsoWeek(min) && compareIsoWeeks(week, min) < 0) {
        return false;
    }
    if (max && isValidIsoWeek(max) && compareIsoWeeks(week, max) > 0) {
        return false;
    }
    return true;
}

function formatCivilShortDate(
    date: CivilDate,
    locale: string | undefined,
    includeYear: boolean,
    includeMonth: boolean,
): string {
    const utc = new Date(Date.UTC(date.year, date.month - 1, date.day));
    const options: Intl.DateTimeFormatOptions = {
        day: 'numeric',
        timeZone: 'UTC',
        ...(includeMonth ? { month: 'long' } : {}),
        ...(includeYear ? { year: 'numeric' } : {}),
    };
    try {
        return new Intl.DateTimeFormat(locale, options).format(utc);
    } catch {
        return `${date.day}${includeMonth ? ` ${formatMonthName(date.month, 'en', 'long')}` : ''}${includeYear ? ` ${date.year}` : ''}`;
    }
}

/**
 * Formats an ISO week string like `"Week 5, 1–7 February 2027"`.
 */
export function formatIsoWeekLabel(
    weekString: string,
    locale?: string,
    showDateRange = true,
): string {
    const parsed = parseIsoWeekString(weekString);
    if (!parsed) {
        return weekString;
    }
    const base = `Week ${parsed.isoWeek}`;
    if (!showDateRange) {
        return base;
    }
    const range = getIsoWeekDateRange(weekString);
    if (!range) {
        return base;
    }

    const sameYear = range.start.year === range.end.year;
    const sameMonth = sameYear && range.start.month === range.end.month;
    const endLabel = formatCivilShortDate(range.end, locale, true, true);

    if (sameMonth) {
        return `${base}, ${range.start.day}\u2013${endLabel}`;
    }

    const startLabel = formatCivilShortDate(range.start, locale, !sameYear, true);
    return `${base}, ${startLabel}\u2013${endLabel}`;
}

export function getCurrentIsoWeekString(now: Date = new Date()): string {
    return getIsoWeekFromDate(now.getFullYear(), now.getMonth() + 1, now.getDate()).weekString;
}

export function getWeekdayHeaders(
    firstDayOfWeek: FirstDayOfWeek = 1,
    locale?: string,
): Array<{ index: number; short: string; long: string }> {
    // 2024-01-07 is a Sunday (JS day index 0).
    const headers: Array<{ index: number; short: string; long: string }> = [];
    for (let offset = 0; offset < 7; offset += 1) {
        const dayIndex = (firstDayOfWeek + offset) % 7;
        const sample = new Date(Date.UTC(2024, 0, 7 + dayIndex));
        let short = String(dayIndex);
        let long = String(dayIndex);
        try {
            short = new Intl.DateTimeFormat(locale, { weekday: 'short', timeZone: 'UTC' }).format(
                sample,
            );
            long = new Intl.DateTimeFormat(locale, { weekday: 'long', timeZone: 'UTC' }).format(
                sample,
            );
        } catch {
            const fallback = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
            short = fallback[dayIndex] ?? short;
            long = short;
        }
        headers.push({ index: dayIndex, short, long });
    }
    return headers;
}

/**
 * Builds visual calendar week rows for `(year, month)` ordered by `firstDayOfWeek`
 * (`0` = Sun .. `6` = Sat). Every day cell retains its authoritative ISO 8601 week
 * string regardless of column order.
 */
export function buildCalendarWeeksForMonth(
    year: number,
    month: number,
    firstDayOfWeek: FirstDayOfWeek = 1,
    today: Date = new Date(),
): CalendarWeekRow[] {
    const todayIso = `${String(today.getFullYear()).padStart(4, '0')}-${String(today.getMonth() + 1).padStart(2, '0')}-${String(today.getDate()).padStart(2, '0')}`;
    const firstEpochDays = daysFromCivil(year, month, 1);
    const firstIsoWeekday = isoWeekdayFromCivil(year, month, 1); // Mon=1..Sun=7
    const firstJsWeekday = firstIsoWeekday % 7; // Sun=0..Sat=6
    const leadingDays = (firstJsWeekday - firstDayOfWeek + 7) % 7;
    const totalDays = daysInMonth(year, month);
    const rowCount = Math.ceil((leadingDays + totalDays) / 7);
    const gridStartEpochDays = firstEpochDays - leadingDays;

    const rows: CalendarWeekRow[] = [];
    for (let r = 0; r < rowCount; r += 1) {
        const days: CalendarWeekDay[] = [];
        for (let c = 0; c < 7; c += 1) {
            const civil = civilFromDays(gridStartEpochDays + r * 7 + c);
            const iso = getIsoWeekFromDate(civil.year, civil.month, civil.day);
            const isoDate = `${String(civil.year).padStart(4, '0')}-${String(civil.month).padStart(2, '0')}-${String(civil.day).padStart(2, '0')}`;
            days.push({
                year: civil.year,
                month: civil.month,
                day: civil.day,
                isoDate,
                inCurrentMonth: civil.year === year && civil.month === month,
                isoYear: iso.isoYear,
                isoWeek: iso.isoWeek,
                isoWeekString: iso.weekString,
                isToday: isoDate === todayIso,
            });
        }

        // Row label follows the ISO week containing the row's middle day (index 3),
        // which aligns cleanly with Mon-Sun rows and picks the majority week otherwise.
        const anchorDay = days[3] ?? days[0];
        const primaryIsoWeek = anchorDay?.isoWeekString ?? '';
        rows.push({
            key: `row-${r}-${primaryIsoWeek}`,
            primaryIsoWeek,
            primaryIsoYear: anchorDay?.isoYear ?? year,
            primaryIsoWeekNumber: anchorDay?.isoWeek ?? 1,
            days,
        });
    }

    return rows;
}
