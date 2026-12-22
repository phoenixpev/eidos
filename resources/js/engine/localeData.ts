import rawLocaleData from '../../engine/locale-data.json';
import type { LocaleDataEntry, LocaleDataFile } from '../types/engine';
import { trimT } from './values';

const LOCALE_DATA: LocaleDataFile = rawLocaleData as LocaleDataFile;

const LOWER_LOCALE_KEYS: ReadonlyMap<string, string> = new Map(
    Object.keys(LOCALE_DATA.locales).map((key) => [key.toLowerCase(), key]),
);

const SORTED_LOCALE_KEYS: readonly string[] = Object.keys(LOCALE_DATA.locales).sort();

const FALLBACK_ENTRY: LocaleDataEntry = LOCALE_DATA.locales[LOCALE_DATA.fallback] ??
    LOCALE_DATA.locales.en ?? {
        decimal: '.',
        group: ',',
        grouping: [3],
        months: [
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
        ],
        monthsShort: [
            'Jan',
            'Feb',
            'Mar',
            'Apr',
            'May',
            'Jun',
            'Jul',
            'Aug',
            'Sep',
            'Oct',
            'Nov',
            'Dec',
        ],
        weekdays: [
            'Sunday',
            'Monday',
            'Tuesday',
            'Wednesday',
            'Thursday',
            'Friday',
            'Saturday',
        ],
        weekdaysShort: ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'],
        am: 'AM',
        pm: 'PM',
    };

export function getLocaleDataFile(): LocaleDataFile {
    return LOCALE_DATA;
}

export function getSupportedLocales(): readonly string[] {
    return SORTED_LOCALE_KEYS;
}

export function resolveLocaleKey(locale?: string | null): string {
    if (typeof locale !== 'string') {
        return LOCALE_DATA.fallback;
    }

    const normalized = trimT(locale).replaceAll('_', '-').toLowerCase();
    if (normalized === '') {
        return LOCALE_DATA.fallback;
    }

    const exact = LOWER_LOCALE_KEYS.get(normalized);
    if (exact !== undefined) {
        return exact;
    }

    const dashIndex = normalized.indexOf('-');
    const language = dashIndex >= 0 ? normalized.slice(0, dashIndex) : normalized;
    if (language !== '') {
        const baseMatch = LOWER_LOCALE_KEYS.get(language);
        if (baseMatch !== undefined) {
            return baseMatch;
        }

        const prefix = `${language}-`;
        const regionalMatch = SORTED_LOCALE_KEYS.find((key) =>
            key.toLowerCase().startsWith(prefix),
        );
        if (regionalMatch !== undefined) {
            return regionalMatch;
        }
    }

    return LOCALE_DATA.fallback;
}

export function getLocaleData(locale?: string | null): LocaleDataEntry {
    const key = resolveLocaleKey(locale);
    return LOCALE_DATA.locales[key] ?? FALLBACK_ENTRY;
}
