import type { RecurrenceValue } from '../../types/fields-additional';
import {
    parseRrule,
    untilToLocalDateString,
    type ParsedRrule,
    type WeekdayCode,
} from './rruleEngine';

export interface SummarizeRecurrenceOptions {
    tzid?: string | null;
    allDay?: boolean;
    exdatesCount?: number;
}

const WEEKDAY_NAMES: Readonly<Record<WeekdayCode, string>> = {
    MO: 'Monday',
    TU: 'Tuesday',
    WE: 'Wednesday',
    TH: 'Thursday',
    FR: 'Friday',
    SA: 'Saturday',
    SU: 'Sunday',
};

const WEEKDAY_ORDER: Readonly<Record<WeekdayCode, number>> = {
    MO: 0,
    TU: 1,
    WE: 2,
    TH: 3,
    FR: 4,
    SA: 5,
    SU: 6,
};

const MONTH_NAMES: readonly string[] = [
    'January',
    'February',
    'March',
    'April',
    'May',
    'June',
    'July',
    'August',
    'September',
    'October',
    'November',
    'December',
];

const ORDINAL_NAMES: Readonly<Record<number, string>> = {
    1: 'first',
    2: 'second',
    3: 'third',
    4: 'fourth',
    5: 'fifth',
    [-1]: 'last',
};

function joinList(items: readonly string[]): string {
    if (items.length === 0) {
        return '';
    }
    if (items.length === 1) {
        return items[0] ?? '';
    }
    if (items.length === 2) {
        return `${items[0]} and ${items[1]}`;
    }
    return `${items.slice(0, -1).join(', ')} and ${items[items.length - 1]}`;
}

function formatIsoDateHuman(isoDate: string): string {
    const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(isoDate.trim());
    if (!match) {
        return isoDate;
    }
    const year = Number(match[1]);
    const monthIdx = Number(match[2]) - 1;
    const day = Number(match[3]);
    const monthName = MONTH_NAMES[monthIdx];
    if (!monthName) {
        return isoDate;
    }
    return `${day} ${monthName} ${year}`;
}

function summarizeFrequency(parsed: ParsedRrule): string {
    const n = parsed.interval;
    switch (parsed.freq) {
        case 'hourly':
            return n === 1 ? 'Every hour' : `Every ${n} hours`;
        case 'daily':
            return n === 1 ? 'Every day' : `Every ${n} days`;
        case 'weekly':
            return n === 1 ? 'Every week' : `Every ${n} weeks`;
        case 'monthly':
            return n === 1 ? 'Every month' : `Every ${n} months`;
        case 'yearly':
            return n === 1 ? 'Every year' : `Every ${n} years`;
    }
}

/**
 * Package-owned human-readable RFC 5545 recurrence summarizer.
 * Intentionally mirrors PHP `RecurrenceSummarizer` identically
 * (never delegates to rrule.js `toText()`).
 *
 * Examples:
 * - "Every day"
 * - "Every 2 weeks on Monday and Wednesday, 10 times"
 * - "Every month on day 31 (months without day 31 are skipped)"
 * - "Every month on the second Tuesday, until 30 June 2027"
 * - "Every year on 15 March, 5 times"
 */
export function summarizeRecurrence(
    input: RecurrenceValue | string,
    options: SummarizeRecurrenceOptions = {},
): string {
    const rawRrule = typeof input === 'string' ? input : input.rrule;
    const tzid = typeof input === 'string' ? (options.tzid ?? null) : input.tzid;
    const allDay = typeof input === 'string' ? (options.allDay ?? false) : input.allDay;
    const exdatesCount =
        typeof input === 'string'
            ? (options.exdatesCount ?? 0)
            : (options.exdatesCount ?? input.exdates?.length ?? 0);

    const parsed = parseRrule(rawRrule);
    if (!parsed) {
        return 'Custom recurrence rule';
    }

    const segments: string[] = [summarizeFrequency(parsed)];

    if (parsed.freq === 'weekly' && parsed.byDay.length > 0) {
        const dayNames = [...parsed.byDay]
            .sort((a, b) => WEEKDAY_ORDER[a.weekday] - WEEKDAY_ORDER[b.weekday])
            .map((d) => WEEKDAY_NAMES[d.weekday]);
        segments.push(`on ${joinList(dayNames)}`);
    } else if (parsed.freq === 'monthly') {
        if (parsed.byMonthDay.length === 1 && parsed.byMonthDay[0] !== undefined) {
            const md = parsed.byMonthDay[0];
            if (md === -1) {
                segments.push('on the last day');
            } else if (md === 31) {
                segments.push('on day 31 (months without day 31 are skipped)');
            } else {
                segments.push(`on day ${md}`);
            }
        } else if (parsed.byDay.length === 1 && parsed.byDay[0] !== undefined) {
            const entry = parsed.byDay[0];
            const weekdayName = WEEKDAY_NAMES[entry.weekday];
            if (entry.ordinal !== null) {
                const ord = ORDINAL_NAMES[entry.ordinal] ?? `${entry.ordinal}`;
                segments.push(`on the ${ord} ${weekdayName}`);
            } else {
                segments.push(`on ${weekdayName}`);
            }
        }
    } else if (parsed.freq === 'yearly' && parsed.byMonth.length === 1 && parsed.byMonthDay.length === 1) {
        const month = parsed.byMonth[0];
        const day = parsed.byMonthDay[0];
        const monthName = month !== undefined ? MONTH_NAMES[month - 1] : undefined;
        if (monthName && day !== undefined) {
            segments.push(`on ${day} ${monthName}`);
        }
    }

    let summary = segments.join(' ');

    if (parsed.count !== null) {
        summary += parsed.count === 1 ? ', 1 time' : `, ${parsed.count} times`;
    } else if (parsed.until !== null) {
        const localDate = untilToLocalDateString(parsed.until, allDay ? null : tzid, allDay);
        summary += `, until ${formatIsoDateHuman(localDate)}`;
    }

    if (exdatesCount > 0) {
        summary +=
            exdatesCount === 1
                ? ', excluding 1 date'
                : `, excluding ${exdatesCount} dates`;
    }

    return summary;
}
