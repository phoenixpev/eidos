<script setup lang="ts">
import { PopoverContent, PopoverPortal, PopoverRoot, PopoverTrigger } from 'reka-ui';
import { computed, inject, nextTick, shallowRef, useTemplateRef, watch, type InjectionKey } from 'vue';
import { useOptionalFormRuntime } from '../../composables/context';
import { useCalendarUnits } from '../../composables/useCalendarUnits';
import {
    formatMonthKey,
    getCurrentMonthString,
    isMonthInRange,
    isValidMonthString,
    parseMonthString,
} from '../../engine/calendarUnits';
import { cn } from '../../engine/cn';
import { DENSITY_CLASSES, THEME_PRESET_CLASSES } from '../../engine/theme';
import type { MonthConfig } from '../../types/fields-additional';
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

function readMonthConfig(field: FieldSchema): MonthConfig {
    const raw =
        (field.props.month as Partial<MonthConfig> | undefined) ??
        ((field as FieldSchema & { month?: Partial<MonthConfig> }).month);
    const min =
        typeof raw?.min === 'string' && isValidMonthString(raw.min)
            ? raw.min
            : typeof field.props.minMonth === 'string' && isValidMonthString(field.props.minMonth)
              ? field.props.minMonth
              : typeof field.props.min === 'string' && isValidMonthString(field.props.min)
                ? field.props.min
                : null;
    const max =
        typeof raw?.max === 'string' && isValidMonthString(raw.max)
            ? raw.max
            : typeof field.props.maxMonth === 'string' && isValidMonthString(field.props.maxMonth)
              ? field.props.maxMonth
              : typeof field.props.max === 'string' && isValidMonthString(field.props.max)
                ? field.props.max
                : null;
    return {
        min,
        max,
        native: raw?.native ?? field.props.native === true,
    };
}

const config = computed<MonthConfig>(() => readMonthConfig(props.field));
const isViewMode = computed(() => runtime?.schema.value.mode === 'view');
const isControlDisabled = computed(() => props.disabled || props.readonly);
const isClearable = computed(() => props.field.props.clearable !== false);

const open = shallowRef(false);
const triggerRef = useTemplateRef<HTMLButtonElement>('triggerEl');
const gridRef = useTemplateRef<HTMLElement>('gridEl');
const currentMonthString = getCurrentMonthString();
const focusedMonth = shallowRef<number>(1);

function resolveInitialYear(): number {
    if (props.modelValue && isValidMonthString(props.modelValue)) {
        return parseMonthString(props.modelValue)?.year ?? new Date().getFullYear();
    }
    if (config.value.min && isValidMonthString(config.value.min)) {
        const minYear = parseMonthString(config.value.min)?.year;
        const nowYear = new Date().getFullYear();
        if (minYear !== undefined && nowYear < minYear) {
            return minYear;
        }
    }
    return new Date().getFullYear();
}

const viewYear = shallowRef<number>(resolveInitialYear());

watch(
    () => props.modelValue,
    (next) => {
        if (next && isValidMonthString(next)) {
            const parsed = parseMonthString(next);
            if (parsed) {
                viewYear.value = parsed.year;
            }
        }
    },
);

interface MonthCell {
    month: number;
    key: string;
    shortLabel: string;
    longLabel: string;
    disabled: boolean;
    selected: boolean;
    isCurrent: boolean;
}

const monthRows = computed<MonthCell[][]>(() => {
    const rows: MonthCell[][] = [];
    for (let row = 0; row < 4; row += 1) {
        const cells: MonthCell[] = [];
        for (let col = 0; col < 3; col += 1) {
            const month = row * 3 + col + 1;
            const key = formatMonthKey(viewYear.value, month);
            cells.push({
                month,
                key,
                shortLabel: calendar.formatMonthName(month, 'short'),
                longLabel: `${calendar.formatMonthName(month, 'long')} ${viewYear.value}`,
                disabled: !isMonthInRange(key, config.value.min, config.value.max),
                selected: props.modelValue === key,
                isCurrent: key === currentMonthString,
            });
        }
        rows.push(cells);
    }
    return rows;
});

const displayLabel = computed<string>(() => {
    if (!props.modelValue) {
        return props.field.placeholder ?? 'Select month';
    }
    return calendar.formatMonthValue(props.modelValue);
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

function selectMonth(cell: MonthCell): void {
    if (isControlDisabled.value || cell.disabled) {
        return;
    }
    emit('update:modelValue', cell.key);
    open.value = false;
    void nextTick(() => triggerRef.value?.focus());
}

function handleNativeInput(event: Event): void {
    const target = event.target as HTMLInputElement;
    emit('update:modelValue', target.value === '' ? null : target.value);
}

function handleClear(): void {
    if (isControlDisabled.value) {
        return;
    }
    emit('update:modelValue', null);
    void nextTick(() => triggerRef.value?.focus());
}

function shiftYear(delta: number): void {
    viewYear.value += delta;
}

function resolveInitialFocusedMonth(): number {
    if (props.modelValue && isValidMonthString(props.modelValue)) {
        const parsed = parseMonthString(props.modelValue);
        if (parsed && parsed.year === viewYear.value) {
            return parsed.month;
        }
    }
    const currentParsed = parseMonthString(currentMonthString);
    if (currentParsed && currentParsed.year === viewYear.value) {
        return currentParsed.month;
    }
    const firstEnabled = monthRows.value.flat().find((cell) => !cell.disabled);
    return firstEnabled ? firstEnabled.month : 1;
}

watch(open, (isOpen) => {
    if (isOpen) {
        focusedMonth.value = resolveInitialFocusedMonth();
    }
});

function focusMonthCell(year: number, month: number): void {
    const key = formatMonthKey(year, month);
    void nextTick(() => {
        gridRef.value?.querySelector<HTMLButtonElement>(`[data-month="${key}"]`)?.focus();
    });
}

function handleMonthGridKeydown(event: KeyboardEvent, month: number): void {
    let total = viewYear.value * 12 + (month - 1);
    switch (event.key) {
        case 'ArrowRight':
            total += 1;
            break;
        case 'ArrowLeft':
            total -= 1;
            break;
        case 'ArrowDown':
            total += 3;
            break;
        case 'ArrowUp':
            total -= 3;
            break;
        case 'Home': {
            const rowStart = Math.floor((month - 1) / 3) * 3;
            total = viewYear.value * 12 + rowStart;
            break;
        }
        case 'End': {
            const rowEnd = Math.floor((month - 1) / 3) * 3 + 2;
            total = viewYear.value * 12 + rowEnd;
            break;
        }
        case 'PageUp':
            total -= 12;
            break;
        case 'PageDown':
            total += 12;
            break;
        default:
            return;
    }
    event.preventDefault();
    const nextYear = Math.floor(total / 12);
    const nextMonth = (((total % 12) + 12) % 12) + 1;
    viewYear.value = nextYear;
    focusedMonth.value = nextMonth;
    focusMonthCell(nextYear, nextMonth);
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
        <template #default="{ describedBy, invalid, required: ariaRequired, inputClasses }">
            <div v-if="isViewMode" class="text-fb-foreground text-sm" data-slot="month-view">
                {{ modelValue ? calendar.formatMonthValue(modelValue) : (field.emptyDisplay ?? '—') }}
            </div>

            <!-- Native month input mode -->
            <input
                v-else-if="config.native"
                :id="id"
                :name="field.path"
                type="month"
                :value="modelValue ?? ''"
                :min="config.min ?? undefined"
                :max="config.max ?? undefined"
                :disabled="disabled"
                :readonly="readonly"
                :required="required"
                :aria-describedby="describedBy"
                :aria-invalid="invalid"
                :aria-required="ariaRequired"
                data-slot="field-input"
                :class="cn(inputClasses, 'tabular-nums')"
                @input="handleNativeInput"
                @blur="emit('blur', $event)"
                @focus="emit('focus', $event)"
            />

            <!-- Accessible 4x3 popover grid mode -->
            <PopoverRoot v-else v-model:open="open">
                <div class="flex w-full items-center gap-1">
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
                            :class="cn(triggerClasses, 'min-w-0 flex-1')"
                            @blur="emit('blur', $event)"
                            @focus="emit('focus', $event)"
                        >
                            <span :class="cn('truncate', !modelValue && 'text-fb-muted')">
                                {{ displayLabel }}
                            </span>
                            <svg aria-hidden="true" class="text-fb-muted size-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <rect width="18" height="18" x="3" y="4" rx="2" />
                                <path d="M16 2v4" />
                                <path d="M8 2v4" />
                                <path d="M3 10h18" />
                            </svg>
                        </button>
                    </PopoverTrigger>

                    <button
                        v-if="isClearable && !isControlDisabled && modelValue"
                        type="button"
                        aria-label="Clear month"
                        class="fb-touch-target text-fb-muted hover:text-fb-foreground focus-visible:ring-fb-ring inline-flex shrink-0 items-center justify-center rounded-full p-1 focus-visible:outline-none focus-visible:ring-2"
                        @click="handleClear"
                    >
                        <svg aria-hidden="true" class="size-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">
                            <path d="M18 6 6 18" />
                            <path d="m6 6 12 12" />
                        </svg>
                    </button>
                </div>

                <PopoverPortal>
                    <PopoverContent
                        :side-offset="4"
                        align="start"
                        class="border-fb-border bg-fb-surface text-fb-foreground w-64 rounded-[var(--radius-fb-card)] border p-3 shadow-md"
                        :style="{ zIndex: 48 + Math.max(0, modalDepth - 1) * 10 }"
                    >
                        <div class="mb-2 flex items-center justify-between gap-2">
                            <button
                                type="button"
                                aria-label="Previous year"
                                class="fb-touch-target text-fb-foreground hover:bg-fb-surface-muted focus-visible:ring-fb-ring inline-flex size-8 items-center justify-center rounded-[var(--radius-fb-input)] focus-visible:outline-none focus-visible:ring-2"
                                @click="shiftYear(-1)"
                            >
                                <svg aria-hidden="true" class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="m15 18-6-6 6-6" />
                                </svg>
                            </button>
                            <span
                                aria-live="polite"
                                aria-atomic="true"
                                class="text-fb-foreground text-sm font-semibold tabular-nums"
                            >
                                {{ viewYear }}
                            </span>
                            <button
                                type="button"
                                aria-label="Next year"
                                class="fb-touch-target text-fb-foreground hover:bg-fb-surface-muted focus-visible:ring-fb-ring inline-flex size-8 items-center justify-center rounded-[var(--radius-fb-input)] focus-visible:outline-none focus-visible:ring-2"
                                @click="shiftYear(1)"
                            >
                                <svg aria-hidden="true" class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="m9 18 6-6-6-6" />
                                </svg>
                            </button>
                        </div>

                        <div
                            ref="gridEl"
                            role="grid"
                            :aria-label="`Months in ${viewYear}`"
                            class="flex flex-col gap-1"
                        >
                            <div
                                v-for="(row, rowIdx) in monthRows"
                                :key="rowIdx"
                                role="row"
                                class="grid grid-cols-3 gap-1"
                            >
                                <div v-for="cell in row" :key="cell.key" role="gridcell">
                                    <button
                                        type="button"
                                        :tabindex="cell.month === focusedMonth ? 0 : -1"
                                        :aria-label="cell.longLabel"
                                        :aria-pressed="cell.selected ? 'true' : 'false'"
                                        :aria-current="cell.isCurrent ? 'date' : undefined"
                                        :aria-disabled="cell.disabled ? 'true' : undefined"
                                        :data-month="cell.key"
                                        :class="
                                            cn(
                                                'fb-touch-target focus-visible:ring-fb-ring flex w-full items-center justify-center rounded-[var(--radius-fb-input)] px-2 py-2 text-sm font-medium transition-colors focus-visible:outline-none focus-visible:ring-2',
                                                cell.selected
                                                    ? 'bg-fb-primary text-fb-primary-foreground'
                                                    : cell.isCurrent
                                                      ? 'border-fb-primary text-fb-foreground hover:bg-fb-surface-muted border'
                                                      : 'text-fb-foreground hover:bg-fb-surface-muted',
                                                cell.disabled &&
                                                    'text-fb-muted cursor-not-allowed opacity-45 hover:bg-transparent',
                                            )
                                        "
                                        @focus="focusedMonth = cell.month"
                                        @keydown="handleMonthGridKeydown($event, cell.month)"
                                        @click="selectMonth(cell)"
                                    >
                                        {{ cell.shortLabel }}
                                    </button>
                                </div>
                            </div>
                        </div>
                    </PopoverContent>
                </PopoverPortal>
            </PopoverRoot>
        </template>
    </FieldWrapper>
</template>
