export {
    addDaysToValue,
    civilFromDays,
    compareTemporal,
    daysFromCivil,
    daysInMonth,
    diffDaysBetween,
    diffYearsBetween,
    epochMsToLocalParts,
    formatDateValue,
    formatIsoDate,
    formatUtcIsoMs,
    getTimezoneOffsetMs,
    isLeapYear,
    isRelativeDate,
    isValidCalendarDate,
    isValidDateFormatPattern,
    localToUtcMs,
    resolveDateOperand,
    toDate,
    todayInTimezone,
    type LocalDateTimeParts,
    type ParsedDate,
    type ParsedDatetime,
    type ParsedTemporal,
    type ParsedTime,
} from '@eidos/form-builder-core';

const DISPLAY_DATETIME_FORMATTER = (() => {
    try {
        return new Intl.DateTimeFormat(undefined, {
            dateStyle: 'short',
            timeStyle: 'short',
        });
    } catch {
        return null;
    }
})();

export function formatDisplayDateTime(raw: string | null | undefined): string | null {
    if (typeof raw !== 'string') {
        return null;
    }
    const trimmed = raw.trim();
    if (trimmed.length === 0) {
        return null;
    }
    const parsed = new Date(trimmed);
    if (Number.isNaN(parsed.getTime())) {
        return trimmed;
    }
    if (DISPLAY_DATETIME_FORMATTER) {
        try {
            return DISPLAY_DATETIME_FORMATTER.format(parsed);
        } catch {
            // Fall through to Date string formatting.
        }
    }
    return parsed.toLocaleString();
}
