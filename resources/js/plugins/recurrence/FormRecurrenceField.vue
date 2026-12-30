<script setup lang="ts">
import { computed, nextTick, shallowRef, useTemplateRef } from 'vue';
import FieldWrapper from '../../components/fields/shared/FieldWrapper.vue';
import { useOptionalFormRuntime } from '../../composables/context';
import { cn } from '../../engine/cn';
import type {
    RecurrenceConfig,
    RecurrenceFrequency,
    RecurrenceValue,
} from '../../types/fields-additional';
import type { FieldComponentProps, FieldSchema } from '../../types/schema';
import { WEEKDAY_CODES, type WeekdayCode } from './rruleEngine';
import { useRecurrence } from './useRecurrence';

type RecurrenceModelValue = RecurrenceValue | string | null;

const props = defineProps<FieldComponentProps<RecurrenceModelValue>>();

const emit = defineEmits<{
    'update:modelValue': [value: RecurrenceValue | string];
}>();

const runtime = useOptionalFormRuntime();

const WEEKDAY_META: ReadonlyArray<{ code: WeekdayCode; short: string; full: string }> = [
    { code: 'MO', short: 'Mon', full: 'Monday' },
    { code: 'TU', short: 'Tue', full: 'Tuesday' },
    { code: 'WE', short: 'Wed', full: 'Wednesday' },
    { code: 'TH', short: 'Thu', full: 'Thursday' },
    { code: 'FR', short: 'Fri', full: 'Friday' },
    { code: 'SA', short: 'Sat', full: 'Saturday' },
    { code: 'SU', short: 'Sun', full: 'Sunday' },
];

const FREQ_LABELS: Readonly<Record<RecurrenceFrequency, { label: string; plural: string }>> = {
    hourly: { label: 'Hourly', plural: 'hours' },
    daily: { label: 'Daily', plural: 'days' },
    weekly: { label: 'Weekly', plural: 'weeks' },
    monthly: { label: 'Monthly', plural: 'months' },
    yearly: { label: 'Yearly', plural: 'years' },
};

const ORDINAL_OPTIONS: ReadonlyArray<{ value: number; label: string }> = [
    { value: 1, label: 'First' },
    { value: 2, label: 'Second' },
    { value: 3, label: 'Third' },
    { value: 4, label: 'Fourth' },
    { value: -1, label: 'Last' },
];

const MONTH_OPTIONS: ReadonlyArray<{ value: number; label: string }> = [
    { value: 1, label: 'January' },
    { value: 2, label: 'February' },
    { value: 3, label: 'March' },
    { value: 4, label: 'April' },
    { value: 5, label: 'May' },
    { value: 6, label: 'June' },
    { value: 7, label: 'July' },
    { value: 8, label: 'August' },
    { value: 9, label: 'September' },
    { value: 10, label: 'October' },
    { value: 11, label: 'November' },
    { value: 12, label: 'December' },
];

function readRecurrenceConfig(field: FieldSchema): RecurrenceConfig {
    const raw =
        (field.props.recurrence as Partial<RecurrenceConfig> | undefined) ??
        (field as FieldSchema & { recurrence?: Partial<RecurrenceConfig> }).recurrence;
    return {
        frequencies:
            Array.isArray(raw?.frequencies) && raw.frequencies.length > 0
                ? raw.frequencies
                : ['daily', 'weekly', 'monthly', 'yearly'],
        timezone: typeof raw?.timezone === 'string' && raw.timezone.length > 0 ? raw.timezone : 'UTC',
        allDay: raw?.allDay === true,
        allowExceptions: raw?.allowExceptions === true,
        allowInfinite: raw?.allowInfinite === true,
        maxOccurrences:
            typeof raw?.maxOccurrences === 'number' && raw.maxOccurrences > 0
                ? Math.floor(raw.maxOccurrences)
                : 500,
        previewCount:
            typeof raw?.previewCount === 'number' && raw.previewCount > 0
                ? Math.floor(raw.previewCount)
                : 5,
        allowCustomRule: raw?.allowCustomRule === true,
        storeAs: raw?.storeAs === 'icalendar' ? 'icalendar' : 'object',
    };
}

const config = computed<RecurrenceConfig>(() => readRecurrenceConfig(props.field));
const isViewMode = computed(() => runtime?.schema.value.mode === 'view');
const isControlDisabled = computed(() => props.disabled || props.readonly);

const recurrence = useRecurrence({
    fieldPath: props.field.path,
    config: () => config.value,
    locale: () => {
        const raw = props.field.props.locale;
        return typeof raw === 'string' && raw.length > 0 ? raw : undefined;
    },
    modelValue: () => props.modelValue,
    onUpdateModelValue: (next) => {
        emit('update:modelValue', next);
    },
});

const editingCustomText = shallowRef(false);
const newExceptionDate = shallowRef('');
const frequencyGroupRef = useTemplateRef<HTMLElement>('frequencyGroupEl');

const activeFrequencyTabStop = computed<RecurrenceFrequency>(() => {
    const freqs = config.value.frequencies;
    if (freqs.includes(recurrence.state.value.freq)) {
        return recurrence.state.value.freq;
    }
    return freqs[0] ?? 'daily';
});

function handleFrequencyKeydown(event: KeyboardEvent, idx: number): void {
    if (isControlDisabled.value) {
        return;
    }
    const freqs = config.value.frequencies;
    if (freqs.length === 0) {
        return;
    }
    let nextIdx: number | null = null;
    if (event.key === 'ArrowRight' || event.key === 'ArrowDown') {
        nextIdx = (idx + 1) % freqs.length;
    } else if (event.key === 'ArrowLeft' || event.key === 'ArrowUp') {
        nextIdx = (idx - 1 + freqs.length) % freqs.length;
    } else if (event.key === 'Home') {
        nextIdx = 0;
    } else if (event.key === 'End') {
        nextIdx = freqs.length - 1;
    }
    if (nextIdx === null) {
        return;
    }
    const nextFreq = freqs[nextIdx];
    if (!nextFreq) {
        return;
    }
    event.preventDefault();
    recurrence.setFrequency(nextFreq);
    void nextTick(() => {
        const target = frequencyGroupRef.value?.querySelector<HTMLButtonElement>(
            `[data-freq="${nextFreq}"]`,
        );
        target?.focus();
    });
}

const dtstartInputValue = computed<string>(() => {
    const raw = recurrence.state.value.dtstart;
    if (recurrence.state.value.allDay) {
        return raw.slice(0, 10);
    }
    return raw.slice(0, 16);
});

function handleDtstartInput(event: Event): void {
    const target = event.target as HTMLInputElement;
    if (target.value) {
        recurrence.setDtstart(
            recurrence.state.value.allDay ? target.value : `${target.value.slice(0, 16)}:00`,
        );
    }
}

function handleIntervalInput(event: Event): void {
    const target = event.target as HTMLInputElement;
    recurrence.setInterval(Number(target.value));
}

function handleCountInput(event: Event): void {
    const target = event.target as HTMLInputElement;
    recurrence.setCount(Number(target.value));
}

function handleUntilInput(event: Event): void {
    const target = event.target as HTMLInputElement;
    recurrence.setUntilDate(target.value);
}

function handleAddException(): void {
    if (!newExceptionDate.value) {
        return;
    }
    recurrence.addException(newExceptionDate.value);
    newExceptionDate.value = '';
}

function handleMonthlyDayInput(event: Event): void {
    const target = event.target as HTMLInputElement;
    recurrence.setMonthlyDay(Number(target.value));
}

function handleMonthlyOrdinalChange(event: Event): void {
    const target = event.target as HTMLSelectElement;
    recurrence.setMonthlyOrdinalWeekday(Number(target.value), recurrence.state.value.monthlyWeekday);
}

function handleMonthlyWeekdayChange(event: Event): void {
    const target = event.target as HTMLSelectElement;
    const raw = target.value;
    if ((WEEKDAY_CODES as readonly string[]).includes(raw)) {
        recurrence.setMonthlyOrdinalWeekday(
            recurrence.state.value.monthlyOrdinal,
            raw as WeekdayCode,
        );
    }
}

function handleYearlyMonthChange(event: Event): void {
    const target = event.target as HTMLSelectElement;
    recurrence.setYearlyDate(Number(target.value), recurrence.state.value.yearlyDay);
}

function handleYearlyDayInput(event: Event): void {
    const target = event.target as HTMLInputElement;
    recurrence.setYearlyDate(recurrence.state.value.yearlyMonth, Number(target.value));
}

function handleCustomRuleInput(event: Event): void {
    const target = event.target as HTMLTextAreaElement;
    recurrence.setCustomRule(target.value);
}

const startId = computed(() => `${props.id}-dtstart`);
const intervalId = computed(() => `${props.id}-interval`);
const monthlyDayRadioId = computed(() => `${props.id}-monthly-mode-day`);
const monthlyWeekdayRadioId = computed(() => `${props.id}-monthly-mode-weekday`);
const endNeverRadioId = computed(() => `${props.id}-end-mode-never`);
const endCountRadioId = computed(() => `${props.id}-end-mode-count`);
const endUntilRadioId = computed(() => `${props.id}-end-mode-until`);
const countId = computed(() => `${props.id}-count`);
const untilId = computed(() => `${props.id}-until`);
const exceptionId = computed(() => `${props.id}-exception`);
const customRuleId = computed(() => `${props.id}-custom-rule`);
const currentFreqPlural = computed(
    () => FREQ_LABELS[recurrence.state.value.freq].plural,
);
</script>

<template>
    <FieldWrapper
        :field="field"
        :id="id"
        :errors="errors"
        :disabled="disabled"
        :readonly="readonly"
        :required="required"
        :loading="loading"
        :use-fieldset="true"
    >
        <template #default="{ describedBy }">
            <div v-if="isViewMode" data-slot="recurrence-view" class="space-y-1 text-sm">
                <p class="text-fb-foreground font-medium">{{ recurrence.summary.value }}</p>
                <p v-if="!recurrence.state.value.allDay && recurrence.state.value.tzid" class="text-fb-muted text-xs">
                    Time zone: {{ recurrence.state.value.tzid }}
                </p>
            </div>

            <div
                v-else
                :aria-describedby="describedBy"
                data-slot="recurrence-field"
                class="w-full space-y-3"
            >
                <!-- Start date/time + zone -->
                <div class="flex flex-wrap items-end gap-3">
                    <div class="min-w-48 flex-1 space-y-1">
                        <label :for="startId" class="text-fb-foreground block text-xs font-medium">
                            Starts
                        </label>
                        <input
                            :id="startId"
                            :type="recurrence.state.value.allDay ? 'date' : 'datetime-local'"
                            :value="dtstartInputValue"
                            :disabled="isControlDisabled"
                            data-slot="recurrence-dtstart"
                            class="border-fb-border bg-fb-surface text-fb-foreground focus-visible:ring-fb-ring w-full rounded-[var(--radius-fb-input)] border px-2.5 py-1.5 text-sm tabular-nums disabled:cursor-not-allowed disabled:opacity-60 focus-visible:outline-none focus-visible:ring-2"
                            @input="handleDtstartInput"
                        />
                    </div>
                    <p
                        v-if="!recurrence.state.value.allDay && recurrence.state.value.tzid"
                        class="text-fb-muted pb-2 text-xs"
                        data-slot="recurrence-timezone"
                    >
                        Time zone: {{ recurrence.state.value.tzid }}
                    </p>
                </div>

                <!-- Custom rule view (outside builder subset) -->
                <div
                    v-if="recurrence.isCustom.value"
                    data-slot="recurrence-custom-panel"
                    class="border-fb-border-subtle bg-fb-surface-muted/40 space-y-2 rounded-[var(--radius-fb-input)] border p-3"
                >
                    <p class="text-fb-foreground text-sm font-medium">{{ recurrence.summary.value }}</p>
                    <pre
                        v-if="!editingCustomText"
                        class="bg-fb-surface text-fb-muted overflow-x-auto rounded border border-current/10 p-2 font-mono text-xs"
                    ><code>{{ recurrence.rrule.value }}</code></pre>
                    <div v-else class="space-y-1">
                        <label :for="customRuleId" class="text-fb-foreground block text-xs font-medium">
                            RRULE
                        </label>
                        <textarea
                            :id="customRuleId"
                            :value="recurrence.rrule.value"
                            maxlength="1000"
                            rows="2"
                            :disabled="isControlDisabled"
                            data-slot="recurrence-custom-textarea"
                            class="border-fb-border bg-fb-surface text-fb-foreground focus-visible:ring-fb-ring w-full rounded-[var(--radius-fb-input)] border p-2 font-mono text-xs focus-visible:outline-none focus-visible:ring-2"
                            @input="handleCustomRuleInput"
                        />
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <button
                            v-if="config.allowCustomRule"
                            type="button"
                            :disabled="isControlDisabled"
                            data-slot="recurrence-edit-custom"
                            class="fb-touch-target border-fb-border bg-fb-surface text-fb-foreground hover:bg-fb-surface-muted focus-visible:ring-fb-ring rounded-[var(--radius-fb-input)] border px-2.5 py-1 text-xs font-medium focus-visible:outline-none focus-visible:ring-2"
                            @click="editingCustomText = !editingCustomText"
                        >
                            {{ editingCustomText ? 'Done editing' : 'Edit as text' }}
                        </button>
                        <button
                            v-else
                            type="button"
                            :disabled="isControlDisabled"
                            data-slot="recurrence-replace-pattern"
                            class="fb-touch-target border-fb-border bg-fb-surface text-fb-foreground hover:bg-fb-surface-muted focus-visible:ring-fb-ring rounded-[var(--radius-fb-input)] border px-2.5 py-1 text-xs font-medium focus-visible:outline-none focus-visible:ring-2"
                            @click="recurrence.replaceWithBuilder()"
                        >
                            Replace with a new pattern
                        </button>
                    </div>
                </div>

                <!-- Guided Builder -->
                <template v-else>
                    <!-- Frequency segmented control -->
                    <div
                        ref="frequencyGroupEl"
                        role="radiogroup"
                        aria-label="Frequency"
                        data-slot="recurrence-frequency"
                        class="border-fb-border bg-fb-surface-muted inline-flex flex-wrap gap-1 rounded-[var(--radius-fb-input)] border p-1"
                    >
                        <button
                            v-for="(freq, idx) in config.frequencies"
                            :key="freq"
                            type="button"
                            role="radio"
                            :aria-checked="recurrence.state.value.freq === freq"
                            :tabindex="activeFrequencyTabStop === freq ? 0 : -1"
                            :disabled="isControlDisabled"
                            :data-freq="freq"
                            :class="
                                cn(
                                    'fb-touch-target focus-visible:ring-fb-ring rounded px-3 py-1 text-xs font-medium transition-colors focus-visible:outline-none focus-visible:ring-2',
                                    recurrence.state.value.freq === freq
                                        ? 'bg-fb-primary text-fb-primary-foreground'
                                        : 'text-fb-foreground hover:bg-fb-surface',
                                )
                            "
                            @click="recurrence.setFrequency(freq)"
                            @keydown="handleFrequencyKeydown($event, idx)"
                        >
                            {{ FREQ_LABELS[freq].label }}
                        </button>
                    </div>

                    <!-- Interval -->
                    <div class="flex items-center gap-2">
                        <label :for="intervalId" class="text-fb-foreground text-xs font-medium">
                            Every
                        </label>
                        <input
                            :id="intervalId"
                            type="number"
                            min="1"
                            max="999"
                            inputmode="numeric"
                            :value="recurrence.state.value.interval"
                            :disabled="isControlDisabled"
                            data-slot="recurrence-interval"
                            class="border-fb-border bg-fb-surface text-fb-foreground focus-visible:ring-fb-ring w-20 rounded-[var(--radius-fb-input)] border px-2.5 py-1 text-sm tabular-nums focus-visible:outline-none focus-visible:ring-2"
                            @input="handleIntervalInput"
                        />
                        <span class="text-fb-muted text-xs">{{ currentFreqPlural }}</span>
                    </div>

                    <!-- Weekly weekday toggle group -->
                    <div
                        v-if="recurrence.state.value.freq === 'weekly'"
                        role="group"
                        aria-label="Days of week"
                        data-slot="recurrence-weekdays"
                        class="flex flex-wrap gap-1.5"
                    >
                        <button
                            v-for="day in WEEKDAY_META"
                            :key="day.code"
                            type="button"
                            :aria-label="day.full"
                            :aria-pressed="recurrence.state.value.weekdays.includes(day.code)"
                            :disabled="isControlDisabled"
                            :data-weekday="day.code"
                            :class="
                                cn(
                                    'fb-touch-target focus-visible:ring-fb-ring inline-flex items-center justify-center rounded-[var(--radius-fb-input)] border px-2.5 py-1 text-xs font-medium transition-colors focus-visible:outline-none focus-visible:ring-2',
                                    recurrence.state.value.weekdays.includes(day.code)
                                        ? 'border-fb-primary bg-fb-primary text-fb-primary-foreground'
                                        : 'border-fb-border bg-fb-surface text-fb-foreground hover:bg-fb-surface-muted',
                                )
                            "
                            @click="recurrence.toggleWeekday(day.code)"
                        >
                            {{ day.short }}
                        </button>
                    </div>

                    <!-- Monthly mode -->
                    <div
                        v-if="recurrence.state.value.freq === 'monthly'"
                        role="radiogroup"
                        aria-label="Monthly pattern"
                        data-slot="recurrence-monthly"
                        class="space-y-2 text-xs"
                    >
                        <div class="flex flex-wrap items-center gap-2">
                            <input
                                :id="monthlyDayRadioId"
                                type="radio"
                                :name="`${id}-monthly-mode`"
                                value="day"
                                :checked="recurrence.state.value.monthlyMode === 'day'"
                                :disabled="isControlDisabled"
                                class="fb-touch-target focus-visible:ring-fb-ring focus-visible:outline-none focus-visible:ring-2"
                                @change="recurrence.setMonthlyMode('day')"
                            />
                            <label :for="monthlyDayRadioId">On day</label>
                            <input
                                type="number"
                                min="-1"
                                max="31"
                                aria-label="Day of month"
                                :value="recurrence.state.value.monthlyDay"
                                :disabled="isControlDisabled || recurrence.state.value.monthlyMode !== 'day'"
                                class="border-fb-border bg-fb-surface text-fb-foreground focus-visible:ring-fb-ring w-16 rounded-[var(--radius-fb-input)] border px-2 py-1 text-xs tabular-nums focus-visible:outline-none focus-visible:ring-2"
                                @input="handleMonthlyDayInput"
                            />
                            <span class="text-fb-muted">(-1 for last day)</span>
                        </div>
                        <div class="flex flex-wrap items-center gap-2">
                            <input
                                :id="monthlyWeekdayRadioId"
                                type="radio"
                                :name="`${id}-monthly-mode`"
                                value="weekday"
                                :checked="recurrence.state.value.monthlyMode === 'weekday'"
                                :disabled="isControlDisabled"
                                class="fb-touch-target focus-visible:ring-fb-ring focus-visible:outline-none focus-visible:ring-2"
                                @change="recurrence.setMonthlyMode('weekday')"
                            />
                            <label :for="monthlyWeekdayRadioId">On the</label>
                            <select
                                aria-label="Ordinal week"
                                :value="recurrence.state.value.monthlyOrdinal"
                                :disabled="isControlDisabled || recurrence.state.value.monthlyMode !== 'weekday'"
                                class="border-fb-border bg-fb-surface text-fb-foreground focus-visible:outline-fb-ring rounded-[var(--radius-fb-input)] border px-2 py-1 text-xs focus-visible:outline-2 focus-visible:outline-offset-2"
                                @change="handleMonthlyOrdinalChange"
                            >
                                <option v-for="ord in ORDINAL_OPTIONS" :key="ord.value" :value="ord.value">
                                    {{ ord.label }}
                                </option>
                            </select>
                            <select
                                aria-label="Weekday"
                                :value="recurrence.state.value.monthlyWeekday"
                                :disabled="isControlDisabled || recurrence.state.value.monthlyMode !== 'weekday'"
                                class="border-fb-border bg-fb-surface text-fb-foreground focus-visible:outline-fb-ring rounded-[var(--radius-fb-input)] border px-2 py-1 text-xs focus-visible:outline-2 focus-visible:outline-offset-2"
                                @change="handleMonthlyWeekdayChange"
                            >
                                <option v-for="wd in WEEKDAY_META" :key="wd.code" :value="wd.code">
                                    {{ wd.full }}
                                </option>
                            </select>
                        </div>
                    </div>

                    <!-- Yearly date -->
                    <div
                        v-if="recurrence.state.value.freq === 'yearly'"
                        class="flex flex-wrap items-center gap-2 text-xs"
                        data-slot="recurrence-yearly"
                    >
                        <span class="text-fb-foreground font-medium">On</span>
                        <input
                            type="number"
                            min="1"
                            max="31"
                            aria-label="Day of month"
                            :value="recurrence.state.value.yearlyDay"
                            :disabled="isControlDisabled"
                            class="border-fb-border bg-fb-surface text-fb-foreground focus-visible:ring-fb-ring w-16 rounded-[var(--radius-fb-input)] border px-2 py-1 text-xs tabular-nums focus-visible:outline-none focus-visible:ring-2"
                            @input="handleYearlyDayInput"
                        />
                        <select
                            aria-label="Month"
                            :value="recurrence.state.value.yearlyMonth"
                            :disabled="isControlDisabled"
                            class="border-fb-border bg-fb-surface text-fb-foreground focus-visible:outline-fb-ring rounded-[var(--radius-fb-input)] border px-2 py-1 text-xs focus-visible:outline-2 focus-visible:outline-offset-2"
                            @change="handleYearlyMonthChange"
                        >
                            <option v-for="m in MONTH_OPTIONS" :key="m.value" :value="m.value">
                                {{ m.label }}
                            </option>
                        </select>
                    </div>

                    <!-- End condition -->
                    <div
                        role="radiogroup"
                        aria-label="Ends"
                        data-slot="recurrence-end"
                        class="space-y-2 text-xs"
                    >
                        <p class="text-fb-foreground font-medium">Ends</p>
                        <div v-if="config.allowInfinite" class="flex items-center gap-2">
                            <input
                                :id="endNeverRadioId"
                                type="radio"
                                :name="`${id}-end-mode`"
                                value="never"
                                :checked="recurrence.state.value.endMode === 'never'"
                                :disabled="isControlDisabled"
                                class="fb-touch-target focus-visible:ring-fb-ring focus-visible:outline-none focus-visible:ring-2"
                                @change="recurrence.setEndMode('never')"
                            />
                            <label :for="endNeverRadioId">Never</label>
                        </div>
                        <div class="flex flex-wrap items-center gap-2">
                            <input
                                :id="endCountRadioId"
                                type="radio"
                                :name="`${id}-end-mode`"
                                value="count"
                                :checked="recurrence.state.value.endMode === 'count'"
                                :disabled="isControlDisabled"
                                class="fb-touch-target focus-visible:ring-fb-ring focus-visible:outline-none focus-visible:ring-2"
                                @change="recurrence.setEndMode('count')"
                            />
                            <label :for="endCountRadioId">After</label>
                            <input
                                :id="countId"
                                type="number"
                                min="1"
                                :max="config.maxOccurrences"
                                aria-label="Number of occurrences"
                                :value="recurrence.state.value.count"
                                :disabled="isControlDisabled || recurrence.state.value.endMode !== 'count'"
                                data-slot="recurrence-count"
                                class="border-fb-border bg-fb-surface text-fb-foreground focus-visible:ring-fb-ring w-20 rounded-[var(--radius-fb-input)] border px-2 py-1 text-xs tabular-nums focus-visible:outline-none focus-visible:ring-2"
                                @input="handleCountInput"
                            />
                            <span>occurrences</span>
                        </div>
                        <div class="flex flex-wrap items-center gap-2">
                            <input
                                :id="endUntilRadioId"
                                type="radio"
                                :name="`${id}-end-mode`"
                                value="until"
                                :checked="recurrence.state.value.endMode === 'until'"
                                :disabled="isControlDisabled"
                                class="fb-touch-target focus-visible:ring-fb-ring focus-visible:outline-none focus-visible:ring-2"
                                @change="recurrence.setEndMode('until')"
                            />
                            <label :for="endUntilRadioId">On date</label>
                            <input
                                :id="untilId"
                                type="date"
                                aria-label="End date"
                                :value="recurrence.state.value.untilDate"
                                :disabled="isControlDisabled || recurrence.state.value.endMode !== 'until'"
                                data-slot="recurrence-until"
                                class="border-fb-border bg-fb-surface text-fb-foreground focus-visible:ring-fb-ring rounded-[var(--radius-fb-input)] border px-2 py-1 text-xs tabular-nums focus-visible:outline-none focus-visible:ring-2"
                                @input="handleUntilInput"
                            />
                        </div>
                    </div>
                </template>

                <!-- Exceptions (EXDATE) -->
                <div v-if="config.allowExceptions" class="space-y-1.5 text-xs" data-slot="recurrence-exceptions">
                    <label :for="exceptionId" class="text-fb-foreground block font-medium">
                        Exceptions
                    </label>
                    <div class="flex flex-wrap items-center gap-2">
                        <input
                            :id="exceptionId"
                            v-model="newExceptionDate"
                            :type="recurrence.state.value.allDay ? 'date' : 'datetime-local'"
                            :disabled="isControlDisabled"
                            class="border-fb-border bg-fb-surface text-fb-foreground focus-visible:ring-fb-ring rounded-[var(--radius-fb-input)] border px-2 py-1 text-xs tabular-nums focus-visible:outline-none focus-visible:ring-2"
                        />
                        <button
                            type="button"
                            :disabled="isControlDisabled || !newExceptionDate"
                            data-slot="recurrence-add-exception"
                            class="fb-touch-target border-fb-border bg-fb-surface text-fb-foreground hover:bg-fb-surface-muted focus-visible:ring-fb-ring rounded-[var(--radius-fb-input)] border px-2.5 py-1 text-xs font-medium disabled:opacity-60 focus-visible:outline-none focus-visible:ring-2"
                            @click="handleAddException"
                        >
                            Add exception
                        </button>
                    </div>
                    <ul v-if="recurrence.state.value.exdates.length > 0" class="flex flex-wrap gap-1.5 pt-1">
                        <li
                            v-for="exdate in recurrence.state.value.exdates"
                            :key="exdate"
                            class="border-fb-border-subtle bg-fb-surface-muted inline-flex items-center gap-1 rounded px-2 py-0.5 tabular-nums"
                        >
                            <span>{{ exdate }}</span>
                            <button
                                type="button"
                                :aria-label="`Remove exception ${exdate}`"
                                :disabled="isControlDisabled"
                                class="fb-touch-target text-fb-muted hover:text-fb-foreground focus-visible:ring-fb-ring inline-flex items-center justify-center rounded focus-visible:outline-none focus-visible:ring-2"
                                @click="recurrence.removeException(exdate)"
                            >
                                ×
                            </button>
                        </li>
                    </ul>
                </div>

                <!-- Validation hint -->
                <p
                    v-if="recurrence.untilBeforeStart.value || recurrence.validationError.value"
                    role="alert"
                    data-slot="recurrence-error"
                    class="text-fb-danger text-xs"
                >
                    {{ recurrence.validationError.value ?? 'End date must be on or after the start date.' }}
                </p>

                <!-- Human summary (polite, debounced 300 ms) -->
                <p
                    aria-live="polite"
                    aria-atomic="true"
                    data-slot="recurrence-summary"
                    class="text-fb-foreground text-sm font-medium"
                >
                    {{ recurrence.debouncedSummary.value }}
                </p>

                <!-- Next occurrences preview -->
                <div v-if="recurrence.preview.value.length > 0" class="space-y-1">
                    <p class="text-fb-muted text-xs font-medium">
                        Next occurrences<span v-if="!recurrence.state.value.allDay && recurrence.state.value.tzid"> ({{ recurrence.state.value.tzid }})</span>
                    </p>
                    <ol
                        data-slot="recurrence-preview"
                        class="text-fb-muted list-inside list-decimal space-y-0.5 text-xs tabular-nums"
                    >
                        <li v-for="(item, idx) in recurrence.preview.value" :key="`${idx}-${item}`">
                            {{ item }}
                        </li>
                    </ol>
                </div>
            </div>
        </template>
    </FieldWrapper>
</template>
