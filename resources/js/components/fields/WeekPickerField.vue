<script setup lang="ts">
import { PopoverContent, PopoverPortal, PopoverRoot, PopoverTrigger } from 'reka-ui';
import { computed, inject, nextTick, shallowRef, useTemplateRef, watch, type InjectionKey } from 'vue';
import { useOptionalFormRuntime } from '../../composables/context';
import { useCalendarUnits } from '../../composables/useCalendarUnits';
import {
    getCurrentIsoWeekString,
    getIsoWeekDateRange,
    isIsoWeekInRange,
    isValidIsoWeek,
} from '../../engine/calendarUnits';
import { cn } from '../../engine/cn';
import { DENSITY_CLASSES, THEME_PRESET_CLASSES } from '../../engine/theme';
import type { FirstDayOfWeek, WeekConfig } from '../../types/fields-additional';
import type { FieldComponentProps, FieldSchema } from '../../types/schema';
import FieldWrapper from './shared/FieldWrapper.vue';

const FORM_MODAL_DEPTH_KEY: InjectionKey<number> = Symbol.for('eidos:form-builder:modal-depth');

const props = defineProps<FieldComponentProps<string | null>>();

const emit = defineEmits<{
    'update:modelValue': [value: string | null];
    blur: [event: FocusEvent];
    focus: [event: FocusEvent];
}>();

const runtime = useOptionalFormRuntime();
const modalDepth = inject(FORM_MODAL_DEPTH_KEY, 0);
const calendar = useCalendarUnits(() => {
    const raw = props.field.props.locale;
    return typeof raw === 'string' && raw.length > 0 ? raw : undefined;
});

function readWeekConfig(field: FieldSchema): WeekConfig {
    const raw =
        (field.props.week as Partial<WeekConfig> | undefined) ??
        ((field as FieldSchema & { week?: Partial<WeekConfig> }).week);
    const min =
        typeof raw?.min === 'string' && isValidIsoWeek(raw.min)
            ? raw.min
            : typeof field.props.minWeek === 'string' && isValidIsoWeek(field.props.minWeek)
              ? field.props.minWeek
              : null;
    const max =
        typeof raw?.max === 'string' && isValidIsoWeek(raw.max)
            ? raw.max
            : typeof field.props.maxWeek === 'string' && isValidIsoWeek(field.props.maxWeek)
              ? field.props.maxWeek
              : null;
    const rawFirstDay = raw?.firstDayOfWeek ?? field.props.firstDayOfWeek;
    const firstDayOfWeek: FirstDayOfWeek =
        typeof rawFirstDay === 'number' &&
        Number.isInteger(rawFirstDay) &&
        rawFirstDay >= 0 &&
        rawFirstDay <= 6
            ? (rawFirstDay as FirstDayOfWeek)
            : 1;
    return {
        min,
        max,
        showDateRange: raw?.showDateRange ?? field.props.showDateRange !== false,
        firstDayOfWeek,
    };
}

const config = computed<WeekConfig>(() => readWeekConfig(props.field));
const isViewMode = computed(() => runtime?.schema.value.mode === 'view');
const isControlDisabled = computed(() => props.disabled || props.readonly);
const isClearable = computed(() => props.field.props.clearable !== false);

const open = shallowRef(false);
const announcement = shallowRef('');
const triggerRef = useTemplateRef<HTMLButtonElement>('triggerEl');
const currentIsoWeek = getCurrentIsoWeekString();

function resolveInitialYearMonth(): { year: number; month: number } {
    if (props.modelValue && isValidIsoWeek(props.modelValue)) {
        const range = getIsoWeekDateRange(props.modelValue);
        if (range) {
            return { year: range.start.year, month: range.start.month };
        }
    }
    const now = new Date();
    return { year: now.getFullYear(), month: now.getMonth() + 1 };
}

const initial = resolveInitialYearMonth();
const viewYear = shallowRef(initial.year);
const viewMonth = shallowRef(initial.month);

watch(
    () => props.modelValue,
    (next) => {
        if (next && isValidIsoWeek(next)) {
            const range = getIsoWeekDateRange(next);
            if (range) {
                viewYear.value = range.start.year;
                viewMonth.value = range.start.month;
            }
        }
    },
);

const weekdayHeaders = computed(() =>
    calendar.getWeekdayHeaders(config.value.firstDayOfWeek),
);

const weekRows = computed(() =>
    calendar.buildCalendarWeeksForMonth(
        viewYear.value,
        viewMonth.value,
        config.value.firstDayOfWeek,
    ),
);

const monthHeading = computed(() =>
    `${calendar.formatMonthName(viewMonth.value, 'long')} ${viewYear.value}`,
);

const displayLabel = computed<string>(() => {
    if (!props.modelValue) {
        return props.field.placeholder ?? 'Select week';
    }
    if (!isValidIsoWeek(props.modelValue)) {
        return props.modelValue;
    }
    if (config.value.showDateRange) {
        return `${props.modelValue} (${calendar.formatIsoWeekLabel(props.modelValue, true)})`;
    }
    return props.modelValue;
});

const themePreset = computed(() => runtime?.schema.value.ui.theme ?? 'default');
const density = computed(() => runtime?.schema.value.ui.density ?? 'comfortable');
const triggerClasses = computed(() =>
    cn(
        'fb-touch-target flex min-h-10 w-full items-center justify-between gap-2 text-start transition-colors motion-safe:duration-150',
        THEME_PRESET_CLASSES[themePreset.value].fieldInput,
        DENSITY_CLASSES[density.value].inputPadding,
        DENSITY_CLASSES[density.value].textSize,
        props.errors.length > 0 && 'border-fb-danger focus-visible:ring-fb-danger',
        isControlDisabled.value && 'cursor-not-allowed opacity-60',
        props.readonly && 'bg-fb-surface-muted/60',
    ),
);

function isWeekDisabled(weekString: string): boolean {
    return !isIsoWeekInRange(weekString, config.value.min, config.value.max);
}

function selectIsoWeek(weekString: string): void {
    if (isControlDisabled.value || isWeekDisabled(weekString)) {
        return;
    }
    emit('update:modelValue', weekString);
    announcement.value = `Selected ${calendar.formatIsoWeekLabel(weekString, true)}`;
    open.value = false;
    void nextTick(() => triggerRef.value?.focus());
}

function handleClear(): void {
    if (isControlDisabled.value) {
        return;
    }
    announcement.value = 'Selection cleared';
    emit('update:modelValue', null);
    void nextTick(() => triggerRef.value?.focus());
}

function shiftMonth(delta: number): void {
    const total = viewYear.value * 12 + (viewMonth.value - 1) + delta;
    viewYear.value = Math.floor(total / 12);
    viewMonth.value = (((total % 12) + 12) % 12) + 1;
}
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
    >
        <template #default="{ describedBy, invalid, required: ariaRequired }">
            <div v-if="isViewMode" class="text-fb-foreground text-sm" data-slot="week-view">
                {{
                    modelValue
                        ? calendar.formatIsoWeekLabel(modelValue, config.showDateRange)
                        : (field.emptyDisplay ?? '—')
                }}
            </div>

            <PopoverRoot v-else v-model:open="open">
                <div class="w-full">
                    <PopoverTrigger as-child>
                        <button
                            :id="id"
                            ref="triggerEl"
                            type="button"
                            :aria-expanded="open"
                            aria-haspopup="dialog"
                            :aria-describedby="describedBy"
                            :aria-invalid="invalid"
                            :aria-required="ariaRequired"
                            :disabled="isControlDisabled"
                            data-slot="field-input"
                            :class="triggerClasses"
                            @blur="emit('blur', $event)"
                            @focus="emit('focus', $event)"
                        >
                            <span :class="cn('truncate tabular-nums', !modelValue && 'text-fb-muted')">
                                {{ displayLabel }}
                            </span>
                            <span class="flex shrink-0 items-center gap-1">
                                <span
                                    v-if="isClearable && !isControlDisabled && modelValue"
                                    role="button"
                                    tabindex="0"
                                    aria-label="Clear week"
                                    class="text-fb-muted hover:text-fb-foreground inline-flex cursor-pointer items-center rounded-full p-0.5"
                                    @click.stop="handleClear"
                                    @keydown.enter.stop.prevent="handleClear"
                                    @keydown.space.stop.prevent="handleClear"
                                >
                                    <svg aria-hidden="true" class="size-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">
                                        <path d="M18 6 6 18" />
                                        <path d="m6 6 12 12" />
                                    </svg>
                                </span>
                                <svg aria-hidden="true" class="text-fb-muted size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <rect width="18" height="18" x="3" y="4" rx="2" />
                                    <path d="M16 2v4" />
                                    <path d="M8 2v4" />
                                    <path d="M3 10h18" />
                                </svg>
                            </span>
                        </button>
                    </PopoverTrigger>

                    <span class="sr-only" aria-live="polite" aria-atomic="true">
                        {{ announcement }}
                    </span>

                    <PopoverPortal>
                        <PopoverContent
                            :side-offset="4"
                            align="start"
                            class="border-fb-border bg-fb-surface text-fb-foreground w-80 rounded-[var(--radius-fb-card)] border p-3 shadow-md"
                            :style="{ zIndex: 48 + Math.max(0, modalDepth - 1) * 10 }"
                        >
                            <div class="mb-2 flex items-center justify-between gap-2">
                                <button
                                    type="button"
                                    aria-label="Previous month"
                                    class="fb-touch-target text-fb-foreground hover:bg-fb-surface-muted focus-visible:ring-fb-ring inline-flex size-8 items-center justify-center rounded-[var(--radius-fb-input)] focus-visible:outline-none focus-visible:ring-2"
                                    @click="shiftMonth(-1)"
                                >
                                    <svg aria-hidden="true" class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                        <path d="m15 18-6-6 6-6" />
                                    </svg>
                                </button>
                                <span class="text-fb-foreground text-sm font-semibold">
                                    {{ monthHeading }}
                                </span>
                                <button
                                    type="button"
                                    aria-label="Next month"
                                    class="fb-touch-target text-fb-foreground hover:bg-fb-surface-muted focus-visible:ring-fb-ring inline-flex size-8 items-center justify-center rounded-[var(--radius-fb-input)] focus-visible:outline-none focus-visible:ring-2"
                                    @click="shiftMonth(1)"
                                >
                                    <svg aria-hidden="true" class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                        <path d="m9 18 6-6-6-6" />
                                    </svg>
                                </button>
                            </div>

                            <div role="grid" :aria-label="`ISO weeks for ${monthHeading}`" class="w-full">
                                <div role="row" class="mb-1 grid grid-cols-8 gap-0.5 text-center">
                                    <span role="columnheader" class="text-fb-muted text-xs font-medium">
                                        Wk
                                    </span>
                                    <span
                                        v-for="header in weekdayHeaders"
                                        :key="header.index"
                                        role="columnheader"
                                        :aria-label="header.long"
                                        class="text-fb-muted text-xs font-medium"
                                    >
                                        {{ header.short }}
                                    </span>
                                </div>

                                <div
                                    v-for="row in weekRows"
                                    :key="row.key"
                                    role="row"
                                    :data-iso-week="row.primaryIsoWeek"
                                    class="grid grid-cols-8 items-center gap-0.5"
                                >
                                    <div role="gridcell">
                                        <button
                                            type="button"
                                            :aria-label="calendar.formatIsoWeekLabel(row.primaryIsoWeek, true)"
                                            :aria-pressed="modelValue === row.primaryIsoWeek ? 'true' : 'false'"
                                            :aria-current="row.primaryIsoWeek === currentIsoWeek ? 'date' : undefined"
                                            :aria-disabled="isWeekDisabled(row.primaryIsoWeek) ? 'true' : undefined"
                                            :data-week="row.primaryIsoWeek"
                                            :class="
                                                cn(
                                                    'fb-touch-target focus-visible:ring-fb-ring flex w-full items-center justify-center rounded-[var(--radius-fb-input)] py-1 text-xs font-semibold tabular-nums focus-visible:outline-none focus-visible:ring-2',
                                                    modelValue === row.primaryIsoWeek
                                                        ? 'bg-fb-primary text-fb-primary-foreground'
                                                        : 'text-fb-muted hover:bg-fb-surface-muted',
                                                    isWeekDisabled(row.primaryIsoWeek) && 'cursor-not-allowed opacity-40',
                                                )
                                            "
                                            @click="selectIsoWeek(row.primaryIsoWeek)"
                                        >
                                            W{{ row.primaryIsoWeekNumber }}
                                        </button>
                                    </div>
                                    <div v-for="day in row.days" :key="day.isoDate" role="gridcell">
                                        <button
                                            type="button"
                                            :aria-label="`${day.isoDate}, ${calendar.formatIsoWeekLabel(day.isoWeekString, true)}`"
                                            :aria-pressed="modelValue === day.isoWeekString ? 'true' : 'false'"
                                            :aria-current="day.isoWeekString === currentIsoWeek ? 'date' : undefined"
                                            :aria-disabled="isWeekDisabled(day.isoWeekString) ? 'true' : undefined"
                                            :data-date="day.isoDate"
                                            :data-week="day.isoWeekString"
                                            :data-selected="modelValue === day.isoWeekString ? 'true' : undefined"
                                            :class="
                                                cn(
                                                    'fb-touch-target focus-visible:ring-fb-ring flex w-full items-center justify-center rounded-[var(--radius-fb-input)] py-1 text-xs tabular-nums focus-visible:outline-none focus-visible:ring-2',
                                                    modelValue === day.isoWeekString
                                                        ? 'bg-fb-primary/15 text-fb-foreground font-semibold'
                                                        : day.inCurrentMonth
                                                          ? 'text-fb-foreground hover:bg-fb-surface-muted'
                                                          : 'text-fb-muted/70 hover:bg-fb-surface-muted',
                                                    day.isToday && 'ring-fb-primary ring-1',
                                                    isWeekDisabled(day.isoWeekString) && 'cursor-not-allowed opacity-40',
                                                )
                                            "
                                            @click="selectIsoWeek(day.isoWeekString)"
                                        >
                                            {{ day.day }}
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </PopoverContent>
                    </PopoverPortal>
                </div>
            </PopoverRoot>
        </template>
    </FieldWrapper>
</template>
