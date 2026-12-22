import { computed, toValue, type MaybeRefOrGetter } from 'vue';
import {
    buildCalendarWeeksForMonth,
    buildYearOptions,
    compareIsoWeeks,
    compareMonths,
    durationToSeconds,
    filterYearOptions,
    formatDurationDisplay,
    formatIsoDuration,
    formatIsoWeekLabel,
    formatMonthName,
    formatMonthValue,
    getCurrentIsoWeekString,
    getCurrentMonthString,
    getIsoWeekDateRange,
    getIsoWeekFromDate,
    getWeekdayHeaders,
    hydrateDurationWire,
    isIsoWeekInRange,
    isMonthInRange,
    isValidIsoWeek,
    isValidMonthString,
    normalizeDurationWire,
    parseIsoDuration,
    secondsToDuration,
} from '../engine/calendarUnits';
import type { DurationUnit, DurationWire, FirstDayOfWeek } from '../types/fields-additional';

export function useCalendarUnits(locale: MaybeRefOrGetter<string | undefined> = undefined) {
    const resolvedLocale = computed<string | undefined>(() => toValue(locale));

    return {
        locale: resolvedLocale,
        parseIsoDuration,
        formatIsoDuration,
        durationToSeconds,
        secondsToDuration,
        normalizeDuration: normalizeDurationWire,
        hydrateDuration: hydrateDurationWire,
        formatDuration: (
            value: DurationWire | string | number | null | undefined,
            units?: readonly DurationUnit[],
        ) => formatDurationDisplay(value, { locale: resolvedLocale.value, units }),
        isValidMonthString,
        compareMonths,
        isMonthInRange,
        formatMonthName: (month: number, style: 'short' | 'long' = 'short') =>
            formatMonthName(month, resolvedLocale.value, style),
        formatMonthValue: (value: string) => formatMonthValue(value, resolvedLocale.value),
        getCurrentMonthString,
        buildYearOptions,
        filterYearOptions,
        isValidIsoWeek,
        compareIsoWeeks,
        isIsoWeekInRange,
        getIsoWeekFromDate,
        getIsoWeekDateRange,
        getCurrentIsoWeekString,
        formatIsoWeekLabel: (weekString: string, showDateRange = true) =>
            formatIsoWeekLabel(weekString, resolvedLocale.value, showDateRange),
        getWeekdayHeaders: (firstDayOfWeek: FirstDayOfWeek = 1) =>
            getWeekdayHeaders(firstDayOfWeek, resolvedLocale.value),
        buildCalendarWeeksForMonth,
    };
}
