import type { Component } from 'vue';
import FormRecurrenceField from './recurrence/FormRecurrenceField.vue';
import {
    expandOccurrences,
    localEndOfDayToUtcUntil,
    parseICalendar,
    parseRrule,
    serializeRrule,
    toICalendar,
    validateRecurrenceRule,
    type ExpandedOccurrence,
    type ParsedRrule,
    type WeekdayCode,
} from './recurrence/rruleEngine';
import {
    summarizeRecurrence,
    type SummarizeRecurrenceOptions,
} from './recurrence/summarizeRecurrence';
import {
    useRecurrence,
    type RecurrenceBuilderState,
    type RecurrenceEndMode,
    type RecurrenceMonthlyMode,
    type UseRecurrenceOptions,
    type UseRecurrenceReturn,
} from './recurrence/useRecurrence';

export const recurrencePluginComponents = {
    recurrence: FormRecurrenceField,
} satisfies Record<string, Component>;

export {
    FormRecurrenceField,
    expandOccurrences,
    localEndOfDayToUtcUntil,
    parseICalendar,
    parseRrule,
    serializeRrule,
    summarizeRecurrence,
    toICalendar,
    useRecurrence,
    validateRecurrenceRule,
};
export type {
    ExpandedOccurrence,
    ParsedRrule,
    RecurrenceBuilderState,
    RecurrenceEndMode,
    RecurrenceMonthlyMode,
    SummarizeRecurrenceOptions,
    UseRecurrenceOptions,
    UseRecurrenceReturn,
    WeekdayCode,
};
