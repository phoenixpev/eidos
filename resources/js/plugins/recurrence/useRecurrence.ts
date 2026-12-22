import {
    computed,
    getCurrentScope,
    onScopeDispose,
    readonly,
    shallowRef,
    toValue,
    watch,
    type ComputedRef,
    type MaybeRefOrGetter,
    type Ref,
} from 'vue';
import { useOptionalFormRuntime } from '../../composables/context';
import { isPlainObject } from '../../engine/path';
import type {
    RecurrenceConfig,
    RecurrenceFrequency,
    RecurrenceValue,
} from '../../types/fields-additional';
import {
    expandOccurrences,
    formatLocalDateTime,
    formatOccurrenceDisplay,
    isBuilderSubset,
    localEndOfDayToUtcUntil,
    parseICalendar,
    parseLocalDateTime,
    parseRrule,
    serializeRecurrenceValue,
    serializeRrule,
    untilToLocalDateString,
    validateRecurrenceRule,
    type WeekdayCode,
} from './rruleEngine';
import { summarizeRecurrence } from './summarizeRecurrence';

export type RecurrenceEndMode = 'never' | 'count' | 'until';
export type RecurrenceMonthlyMode = 'day' | 'weekday';

export interface RecurrenceBuilderState {
    dtstart: string;
    tzid: string | null;
    allDay: boolean;
    freq: RecurrenceFrequency;
    interval: number;
    weekdays: readonly WeekdayCode[];
    monthlyMode: RecurrenceMonthlyMode;
    monthlyDay: number;
    monthlyOrdinal: number;
    monthlyWeekday: WeekdayCode;
    yearlyMonth: number;
    yearlyDay: number;
    endMode: RecurrenceEndMode;
    count: number;
    untilDate: string;
    exdates: readonly string[];
    customRule: string | null;
}

export interface UseRecurrenceOptions {
    fieldPath?: string;
    config?: MaybeRefOrGetter<RecurrenceConfig | undefined>;
    locale?: MaybeRefOrGetter<string | undefined>;
    modelValue?: MaybeRefOrGetter<RecurrenceValue | string | null | undefined>;
    onUpdateModelValue?: (value: RecurrenceValue | string) => void;
}

export interface UseRecurrenceReturn {
    state: Readonly<Ref<RecurrenceBuilderState>>;
    rrule: ComputedRef<string>;
    value: ComputedRef<RecurrenceValue>;
    summary: ComputedRef<string>;
    debouncedSummary: Readonly<Ref<string>>;
    preview: ComputedRef<readonly string[]>;
    isCustom: Readonly<Ref<boolean>>;
    validationError: ComputedRef<string | null>;
    untilBeforeStart: ComputedRef<boolean>;
    setDtstart: (dtstart: string) => void;
    setTimezone: (tzid: string | null) => void;
    setFrequency: (freq: RecurrenceFrequency) => void;
    setInterval: (interval: number) => void;
    toggleWeekday: (code: WeekdayCode) => void;
    setMonthlyMode: (mode: RecurrenceMonthlyMode) => void;
    setMonthlyDay: (day: number) => void;
    setMonthlyOrdinalWeekday: (ordinal: number, weekday: WeekdayCode) => void;
    setYearlyDate: (month: number, day: number) => void;
    setEndMode: (mode: RecurrenceEndMode) => void;
    setCount: (count: number) => void;
    setUntilDate: (date: string) => void;
    addException: (date: string) => void;
    removeException: (date: string) => void;
    setCustomRule: (raw: string) => void;
    setPattern: (partial: Partial<RecurrenceBuilderState>) => void;
    replaceWithBuilder: () => void;
    serializeValue: () => RecurrenceValue | string;
}

const DEFAULT_CONFIG: RecurrenceConfig = {
    frequencies: ['daily', 'weekly', 'monthly', 'yearly'],
    timezone: 'UTC',
    allDay: false,
    allowExceptions: false,
    allowInfinite: false,
    maxOccurrences: 500,
    previewCount: 5,
    allowCustomRule: false,
    storeAs: 'object',
};

function parseIncoming(
    raw: RecurrenceValue | string | null | undefined,
    cfg: RecurrenceConfig,
): RecurrenceValue | null {
    if (typeof raw === 'string' && raw.trim().length > 0) {
        return parseICalendar(raw);
    }
    if (isPlainObject(raw) && typeof raw.dtstart === 'string' && typeof raw.rrule === 'string') {
        return {
            dtstart: raw.dtstart,
            tzid: typeof raw.tzid === 'string' ? raw.tzid : cfg.allDay ? null : cfg.timezone,
            allDay: raw.allDay === true,
            rrule: raw.rrule,
            exdates: Array.isArray(raw.exdates)
                ? raw.exdates.filter((d): d is string => typeof d === 'string')
                : [],
        };
    }
    return null;
}

function defaultDtstart(allDay: boolean): string {
    return allDay ? '2027-01-04' : '2027-01-04T09:00:00';
}

function buildStateFromValue(
    val: RecurrenceValue | null,
    cfg: RecurrenceConfig,
): { state: RecurrenceBuilderState; custom: boolean } {
    const base: RecurrenceBuilderState = {
        dtstart: val?.dtstart ?? defaultDtstart(cfg.allDay),
        tzid: cfg.allDay ? null : (val?.tzid ?? cfg.timezone),
        allDay: val ? val.allDay : cfg.allDay,
        freq: cfg.frequencies.includes('weekly') ? 'weekly' : (cfg.frequencies[0] ?? 'daily'),
        interval: 1,
        weekdays: ['MO'],
        monthlyMode: 'day',
        monthlyDay: 1,
        monthlyOrdinal: 1,
        monthlyWeekday: 'MO',
        yearlyMonth: 1,
        yearlyDay: 1,
        endMode: cfg.allowInfinite ? 'never' : 'count',
        count: 10,
        untilDate: '',
        exdates: val?.exdates ? [...val.exdates] : [],
        customRule: null,
    };

    const startParts = parseLocalDateTime(base.dtstart);
    if (startParts) {
        base.monthlyDay = startParts.day;
        base.yearlyMonth = startParts.month;
        base.yearlyDay = startParts.day;
    }

    if (!val) {
        return { state: base, custom: false };
    }

    const parsed = parseRrule(val.rrule);
    if (!parsed || !isBuilderSubset(parsed)) {
        return {
            state: { ...base, customRule: val.rrule },
            custom: true,
        };
    }

    base.freq = parsed.freq;
    base.interval = parsed.interval;
    if (parsed.freq === 'weekly' && parsed.byDay.length > 0) {
        base.weekdays = parsed.byDay.map((d) => d.weekday);
    }
    if (parsed.freq === 'monthly') {
        if (parsed.byMonthDay.length === 1 && parsed.byMonthDay[0] !== undefined) {
            base.monthlyMode = 'day';
            base.monthlyDay = parsed.byMonthDay[0];
        } else if (parsed.byDay.length === 1 && parsed.byDay[0] !== undefined) {
            base.monthlyMode = 'weekday';
            base.monthlyOrdinal = parsed.byDay[0].ordinal ?? 1;
            base.monthlyWeekday = parsed.byDay[0].weekday;
        }
    }
    if (parsed.freq === 'yearly') {
        if (parsed.byMonth[0] !== undefined) {
            base.yearlyMonth = parsed.byMonth[0];
        }
        if (parsed.byMonthDay[0] !== undefined) {
            base.yearlyDay = parsed.byMonthDay[0];
        }
    }

    if (parsed.count !== null) {
        base.endMode = 'count';
        base.count = parsed.count;
    } else if (parsed.until !== null) {
        base.endMode = 'until';
        base.untilDate = untilToLocalDateString(parsed.until, base.tzid, base.allDay);
    } else {
        base.endMode = 'never';
    }

    return { state: base, custom: false };
}

function buildRruleString(s: RecurrenceBuilderState): string {
    if (s.customRule !== null) {
        return s.customRule;
    }
    const count = s.endMode === 'count' ? Math.max(1, Math.trunc(s.count)) : null;
    const until =
        s.endMode === 'until' && s.untilDate.trim().length > 0
            ? localEndOfDayToUtcUntil(s.untilDate, s.allDay ? null : s.tzid, s.allDay)
            : null;

    return serializeRrule({
        freq: s.freq,
        interval: Math.max(1, Math.trunc(s.interval)),
        byMonth: s.freq === 'yearly' ? [s.yearlyMonth] : [],
        byMonthDay:
            s.freq === 'monthly' && s.monthlyMode === 'day'
                ? [s.monthlyDay]
                : s.freq === 'yearly'
                  ? [s.yearlyDay]
                  : [],
        byDay:
            s.freq === 'weekly' && s.weekdays.length > 0
                ? s.weekdays.map((weekday) => ({ ordinal: null, weekday }))
                : s.freq === 'monthly' && s.monthlyMode === 'weekday'
                  ? [{ ordinal: s.monthlyOrdinal, weekday: s.monthlyWeekday }]
                  : [],
        bySetPos: [],
        count,
        until: until && until.length > 0 ? until : null,
        wkst: null,
        extraParts: [],
    });
}

export function useRecurrence(
    fieldPathOrOptions: string | UseRecurrenceOptions,
    extraOptions?: Omit<UseRecurrenceOptions, 'fieldPath'>,
): UseRecurrenceReturn {
    const options: UseRecurrenceOptions =
        typeof fieldPathOrOptions === 'string'
            ? { fieldPath: fieldPathOrOptions, ...(extraOptions ?? {}) }
            : fieldPathOrOptions;

    const runtime = useOptionalFormRuntime();
    const resolvedConfig = computed<RecurrenceConfig>(() => ({
        ...DEFAULT_CONFIG,
        ...(toValue(options.config) ?? {}),
    }));

    const initialIncoming = parseIncoming(
        options.modelValue !== undefined
            ? toValue(options.modelValue)
            : runtime && options.fieldPath
              ? (runtime.getValue(options.fieldPath) as RecurrenceValue | string | null)
              : null,
        resolvedConfig.value,
    );

    const hydrated = buildStateFromValue(initialIncoming, resolvedConfig.value);
    const state = shallowRef<RecurrenceBuilderState>(hydrated.state);
    const isCustom = shallowRef(hydrated.custom);

    const rrule = computed<string>(() => buildRruleString(state.value));

    const value = computed<RecurrenceValue>(() => ({
        dtstart: state.value.dtstart,
        tzid: state.value.allDay ? null : state.value.tzid,
        allDay: state.value.allDay,
        rrule: rrule.value,
        ...(state.value.exdates.length > 0 ? { exdates: [...state.value.exdates] } : {}),
    }));

    const summary = computed<string>(() => summarizeRecurrence(value.value));
    const debouncedSummary = shallowRef<string>(summary.value);
    let summaryTimer: ReturnType<typeof setTimeout> | null = null;

    watch(summary, (next) => {
        if (summaryTimer !== null) {
            clearTimeout(summaryTimer);
        }
        summaryTimer = setTimeout(() => {
            summaryTimer = null;
            debouncedSummary.value = next;
        }, 300);
    });

    const preview = computed<readonly string[]>(() => {
        const occurrences = expandOccurrences(value.value, resolvedConfig.value.previewCount);
        const locale = toValue(options.locale);
        return occurrences.map((occ) =>
            formatOccurrenceDisplay(occ, value.value.tzid, value.value.allDay, locale),
        );
    });

    const validationError = computed<string | null>(() =>
        validateRecurrenceRule(value.value, resolvedConfig.value),
    );

    const untilBeforeStart = computed<boolean>(() => {
        if (state.value.endMode !== 'until' || !state.value.untilDate) {
            return false;
        }
        const startParts = parseLocalDateTime(state.value.dtstart);
        const untilParts = parseLocalDateTime(state.value.untilDate);
        if (!startParts || !untilParts) {
            return false;
        }
        const startKey = `${String(startParts.year).padStart(4, '0')}-${String(startParts.month).padStart(2, '0')}-${String(startParts.day).padStart(2, '0')}`;
        const untilKey = `${String(untilParts.year).padStart(4, '0')}-${String(untilParts.month).padStart(2, '0')}-${String(untilParts.day).padStart(2, '0')}`;
        return untilKey < startKey;
    });

    function serializeValue(): RecurrenceValue | string {
        return serializeRecurrenceValue(value.value, resolvedConfig.value.storeAs);
    }

    function commit(): void {
        const serialized = serializeValue();
        if (options.onUpdateModelValue) {
            options.onUpdateModelValue(serialized);
            return;
        }
        if (runtime && options.fieldPath) {
            runtime.setValue(options.fieldPath, serialized);
        }
    }

    function ensureFiniteOnEdit(next: RecurrenceBuilderState): RecurrenceBuilderState {
        if (!resolvedConfig.value.allowInfinite && next.endMode === 'never') {
            return { ...next, endMode: 'count', count: 10 };
        }
        return next;
    }

    function updateState(partial: Partial<RecurrenceBuilderState>, opts: { keepCustom?: boolean } = {}): void {
        const nextBase: RecurrenceBuilderState = {
            ...state.value,
            ...partial,
            ...(opts.keepCustom ? {} : { customRule: null }),
        };
        const next = opts.keepCustom ? nextBase : ensureFiniteOnEdit(nextBase);
        state.value = next;
        isCustom.value = next.customRule !== null;
        commit();
    }

    function setDtstart(dtstart: string): void {
        const parsed = parseLocalDateTime(dtstart);
        const formatted = parsed ? formatLocalDateTime(parsed, state.value.allDay) : dtstart;
        updateState({ dtstart: formatted }, { keepCustom: isCustom.value });
    }

    function setTimezone(tzid: string | null): void {
        // Wall time in dtstart is preserved; UNTIL UTC string recomputes reactively.
        updateState(
            { tzid: state.value.allDay ? null : tzid },
            { keepCustom: isCustom.value },
        );
    }

    function setFrequency(freq: RecurrenceFrequency): void {
        updateState({ freq });
    }

    function setInterval(interval: number): void {
        const safe = Number.isFinite(interval) ? Math.max(1, Math.trunc(interval)) : 1;
        updateState({ interval: safe });
    }

    function toggleWeekday(code: WeekdayCode): void {
        const current = state.value.weekdays;
        const exists = current.includes(code);
        const next = exists
            ? current.length > 1
                ? current.filter((d) => d !== code)
                : current
            : [...current, code];
        updateState({ weekdays: next });
    }

    function setMonthlyMode(monthlyMode: RecurrenceMonthlyMode): void {
        updateState({ monthlyMode });
    }

    function setMonthlyDay(day: number): void {
        const clamped = day === -1 ? -1 : Math.min(31, Math.max(1, Math.trunc(day)));
        updateState({ monthlyMode: 'day', monthlyDay: clamped });
    }

    function setMonthlyOrdinalWeekday(ordinal: number, weekday: WeekdayCode): void {
        updateState({ monthlyMode: 'weekday', monthlyOrdinal: ordinal, monthlyWeekday: weekday });
    }

    function setYearlyDate(month: number, day: number): void {
        updateState({
            yearlyMonth: Math.min(12, Math.max(1, Math.trunc(month))),
            yearlyDay: Math.min(31, Math.max(1, Math.trunc(day))),
        });
    }

    function setEndMode(endMode: RecurrenceEndMode): void {
        if (endMode === 'never' && !resolvedConfig.value.allowInfinite) {
            return;
        }
        updateState({ endMode });
    }

    function setCount(count: number): void {
        const max = resolvedConfig.value.maxOccurrences;
        const clamped = Math.min(max, Math.max(1, Math.trunc(count || 1)));
        updateState({ endMode: 'count', count: clamped });
    }

    function setUntilDate(untilDate: string): void {
        updateState({ endMode: 'until', untilDate });
    }

    function addException(rawDate: string): void {
        const parts = parseLocalDateTime(rawDate);
        if (!parts || state.value.exdates.length >= 100) {
            return;
        }
        const normalized = formatLocalDateTime(parts, state.value.allDay);
        if (state.value.exdates.includes(normalized)) {
            return;
        }
        updateState(
            { exdates: [...state.value.exdates, normalized] },
            { keepCustom: isCustom.value },
        );
    }

    function removeException(date: string): void {
        updateState(
            { exdates: state.value.exdates.filter((item) => item !== date) },
            { keepCustom: isCustom.value },
        );
    }

    function setCustomRule(raw: string): void {
        const capped = raw.slice(0, 1000);
        updateState({ customRule: capped }, { keepCustom: true });
    }

    function setPattern(partial: Partial<RecurrenceBuilderState>): void {
        updateState(partial);
    }

    function replaceWithBuilder(): void {
        updateState({
            customRule: null,
            endMode: resolvedConfig.value.allowInfinite ? state.value.endMode : 'count',
        });
    }

    watch(
        () =>
            options.modelValue !== undefined
                ? toValue(options.modelValue)
                : runtime && options.fieldPath
                  ? (runtime.getValue(options.fieldPath) as RecurrenceValue | string | null)
                  : null,
        (next) => {
            const parsed = parseIncoming(next, resolvedConfig.value);
            if (!parsed) {
                return;
            }
            if (
                parsed.dtstart === value.value.dtstart &&
                parsed.tzid === value.value.tzid &&
                parsed.allDay === value.value.allDay &&
                parsed.rrule === value.value.rrule &&
                (parsed.exdates ?? []).join(',') === (value.value.exdates ?? []).join(',')
            ) {
                return;
            }
            const nextHydrated = buildStateFromValue(parsed, resolvedConfig.value);
            state.value = nextHydrated.state;
            isCustom.value = nextHydrated.custom;
        },
    );

    if (getCurrentScope()) {
        onScopeDispose(() => {
            if (summaryTimer !== null) {
                clearTimeout(summaryTimer);
                summaryTimer = null;
            }
        });
    }

    return {
        state: readonly(state),
        rrule,
        value,
        summary,
        debouncedSummary: readonly(debouncedSummary),
        preview,
        isCustom: readonly(isCustom),
        validationError,
        untilBeforeStart,
        setDtstart,
        setTimezone,
        setFrequency,
        setInterval,
        toggleWeekday,
        setMonthlyMode,
        setMonthlyDay,
        setMonthlyOrdinalWeekday,
        setYearlyDate,
        setEndMode,
        setCount,
        setUntilDate,
        addException,
        removeException,
        setCustomRule,
        setPattern,
        replaceWithBuilder,
        serializeValue,
    };
}
