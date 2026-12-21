<script setup lang="ts">
import { SliderRange, SliderRoot, SliderThumb, SliderTrack } from 'reka-ui';
import { computed, shallowRef } from 'vue';
import FieldWrapper from '../../components/fields/shared/FieldWrapper.vue';
import { cn } from '../../engine/cn';
import type { FieldComponentProps } from '../../types';

interface NormalizedMark {
    value: number;
    label: string;
    percent: number;
}

type SliderValue = number | [number, number] | null;

const props = defineProps<FieldComponentProps<SliderValue>>();

const emit = defineEmits<{
    'update:modelValue': [value: SliderValue];
    blur: [event: FocusEvent];
    focus: [event: FocusEvent];
}>();

const focusedThumb = shallowRef<number | null>(null);
const hoveredThumb = shallowRef<number | null>(null);

function countDecimals(value: number): number {
    if (!Number.isFinite(value)) {
        return 0;
    }
    const text = value.toString();
    const expIndex = text.toLowerCase().indexOf('e-');
    if (expIndex !== -1) {
        const exponent = Number(text.slice(expIndex + 2));
        const mantissa = text.slice(0, expIndex);
        const dotIndex = mantissa.indexOf('.');
        const mantissaDecimals = dotIndex === -1 ? 0 : mantissa.length - dotIndex - 1;
        return Number.isFinite(exponent) ? exponent + mantissaDecimals : 0;
    }
    const dotIndex = text.indexOf('.');
    return dotIndex === -1 ? 0 : text.length - dotIndex - 1;
}

const min = computed<number>(() => {
    const raw = props.field.props.min;
    return typeof raw === 'number' && Number.isFinite(raw) ? raw : 0;
});

const step = computed<number>(() => {
    const raw = props.field.props.step;
    return typeof raw === 'number' && Number.isFinite(raw) && raw > 0 ? raw : 1;
});

const max = computed<number>(() => {
    const raw = props.field.props.max;
    const candidate = typeof raw === 'number' && Number.isFinite(raw) ? raw : 100;
    return candidate > min.value ? candidate : min.value + step.value;
});

const isRange = computed(() => props.field.props.range === true);
const showTooltip = computed(() => props.field.props.showTooltip === true);
const decimalCount = computed(() => Math.max(countDecimals(min.value), countDecimals(step.value)));

function roundAndClamp(value: number): number {
    const clamped = Math.min(max.value, Math.max(min.value, value));
    return Number(clamped.toFixed(decimalCount.value));
}

function toPercent(value: number): number {
    const span = max.value - min.value;
    if (span <= 0) {
        return 0;
    }
    return Math.min(100, Math.max(0, ((value - min.value) / span) * 100));
}

const marksList = computed<NormalizedMark[]>(() => {
    const raw = props.field.props.marks;
    if (!raw) {
        return [];
    }

    const entries: NormalizedMark[] = [];
    if (Array.isArray(raw)) {
        for (const item of raw as unknown[]) {
            if (typeof item === 'number' && Number.isFinite(item)) {
                if (item >= min.value && item <= max.value) {
                    entries.push({ value: item, label: String(item), percent: toPercent(item) });
                }
            } else if (
                typeof item === 'object' &&
                item !== null &&
                'value' in item &&
                typeof (item as { value: unknown }).value === 'number' &&
                Number.isFinite((item as { value: number }).value)
            ) {
                const val = (item as { value: number }).value;
                const rawLabel = 'label' in item ? (item as { label: unknown }).label : undefined;
                const label = typeof rawLabel === 'string' ? rawLabel : String(val);
                if (val >= min.value && val <= max.value) {
                    entries.push({ value: val, label, percent: toPercent(val) });
                }
            }
        }
    } else if (typeof raw === 'object') {
        for (const [key, label] of Object.entries(raw)) {
            const numeric = Number(key);
            if (Number.isFinite(numeric) && typeof label === 'string' && numeric >= min.value && numeric <= max.value) {
                entries.push({ value: numeric, label, percent: toPercent(numeric) });
            }
        }
    }

    return entries.sort((a, b) => a.value - b.value);
});

const markLabelsByValue = computed(() => {
    const map = new Map<number, string>();
    for (const mark of marksList.value) {
        map.set(roundAndClamp(mark.value), mark.label);
    }
    return map;
});

const hasValue = computed<boolean>(() => {
    if (isRange.value) {
        return (
            Array.isArray(props.modelValue) &&
            props.modelValue.length === 2 &&
            typeof props.modelValue[0] === 'number' &&
            Number.isFinite(props.modelValue[0]) &&
            typeof props.modelValue[1] === 'number' &&
            Number.isFinite(props.modelValue[1])
        );
    }
    return typeof props.modelValue === 'number' && Number.isFinite(props.modelValue);
});

const sliderModelValue = computed<number[]>(() => {
    if (isRange.value) {
        if (
            Array.isArray(props.modelValue) &&
            typeof props.modelValue[0] === 'number' &&
            Number.isFinite(props.modelValue[0]) &&
            typeof props.modelValue[1] === 'number' &&
            Number.isFinite(props.modelValue[1])
        ) {
            const first = roundAndClamp(props.modelValue[0]);
            const second = roundAndClamp(props.modelValue[1]);
            return first <= second ? [first, second] : [second, first];
        }
        return [min.value, max.value];
    }

    if (typeof props.modelValue === 'number' && Number.isFinite(props.modelValue)) {
        return [roundAndClamp(props.modelValue)];
    }
    return [min.value];
});

const thumbIndices = computed<number[]>(() => (isRange.value ? [0, 1] : [0]));

const readoutText = computed<string>(() => {
    if (!hasValue.value) {
        return '—';
    }
    const vals = sliderModelValue.value;
    if (isRange.value) {
        const low = vals[0];
        const high = vals[1];
        if (low === undefined || high === undefined) {
            return '—';
        }
        return `${formatValueLabel(low)} – ${formatValueLabel(high)}`;
    }
    const current = vals[0];
    return current === undefined ? '—' : formatValueLabel(current);
});

function formatValueLabel(value: number): string {
    const rounded = roundAndClamp(value);
    const markLabel = markLabelsByValue.value.get(rounded);
    if (markLabel && markLabel !== String(rounded)) {
        return `${rounded} (${markLabel})`;
    }
    return String(rounded);
}

function getValueText(index: number): string {
    if (!hasValue.value) {
        return 'Not set';
    }
    const val = sliderModelValue.value[index];
    if (val === undefined) {
        return 'Not set';
    }
    return formatValueLabel(val);
}

function getThumbLabel(index: number): string | undefined {
    const baseLabel = props.field.label.trim();
    if (!isRange.value) {
        return undefined;
    }
    if (index === 0) {
        return baseLabel ? `${baseLabel} minimum` : 'Minimum value';
    }
    return baseLabel ? `${baseLabel} maximum` : 'Maximum value';
}

function handleSliderUpdate(next: number[] | undefined): void {
    if (props.disabled || props.readonly || !next || next.length === 0) {
        return;
    }
    if (isRange.value) {
        const first = next[0];
        const second = next[1];
        if (first === undefined || second === undefined) {
            return;
        }
        const low = roundAndClamp(first);
        const high = roundAndClamp(second);
        emit('update:modelValue', low <= high ? [low, high] : [high, low]);
        return;
    }
    const first = next[0];
    if (first === undefined) {
        return;
    }
    emit('update:modelValue', roundAndClamp(first));
}

function handleReadonlyPointerDown(event: PointerEvent): void {
    if (!props.readonly || props.disabled) {
        return;
    }
    event.preventDefault();
    event.stopPropagation();
    const target = event.target;
    if (target instanceof HTMLElement && target.getAttribute('role') === 'slider') {
        target.focus();
    }
}

const BLOCKED_READONLY_KEYS = new Set([
    'ArrowLeft',
    'ArrowRight',
    'ArrowUp',
    'ArrowDown',
    'Home',
    'End',
    'PageUp',
    'PageDown',
]);

function handleReadonlyKeyDown(event: KeyboardEvent): void {
    if (!props.readonly || props.disabled) {
        return;
    }
    if (BLOCKED_READONLY_KEYS.has(event.key)) {
        event.preventDefault();
        event.stopPropagation();
    }
}

function handleThumbFocus(index: number, event: FocusEvent): void {
    focusedThumb.value = index;
    emit('focus', event);
}

function handleThumbBlur(index: number, event: FocusEvent): void {
    if (focusedThumb.value === index) {
        focusedThumb.value = null;
    }
    emit('blur', event);
}
</script>

<template>
    <FieldWrapper
        :field="field"
        :id="id"
        :errors="errors"
        :warnings="warnings"
        :positive="positiveMessage"
        :info="infoMessage"
        :actionable-errors="actionableErrors"
        :disabled="disabled"
        :readonly="readonly"
        :required="required"
        :loading="loading"
        :use-fieldset="isRange"
        :hide-chrome="true"
    >
        <template #default="{ describedBy, invalid, required: ariaRequired }">
            <div
                class="space-y-2"
                :data-readonly="readonly && !disabled ? 'true' : undefined"
            >
                <div class="flex items-center justify-between gap-2 text-xs">
                    <span class="text-fb-muted tabular-nums">{{ min }}</span>
                    <span
                        data-slot="slider-value"
                        class="text-fb-foreground font-medium tabular-nums"
                    >
                        {{ readoutText }}
                    </span>
                    <span class="text-fb-muted tabular-nums">{{ max }}</span>
                </div>

                <div
                    :class="cn('py-2', showTooltip && 'pt-8')"
                    @pointerdown.capture="handleReadonlyPointerDown"
                    @keydown.capture="handleReadonlyKeyDown"
                >
                    <SliderRoot
                        :model-value="sliderModelValue"
                        :min="min"
                        :max="max"
                        :step="step"
                        :disabled="disabled"
                        :required="required"
                        class="relative flex w-full touch-none select-none items-center data-[disabled]:opacity-60"
                        @update:model-value="handleSliderUpdate"
                    >
                        <SliderTrack
                            :class="
                                cn(
                                    'bg-fb-surface-muted border-fb-border-subtle relative h-2 w-full grow overflow-hidden rounded-full border',
                                    invalid && 'border-fb-danger',
                                    readonly && 'opacity-85',
                                )
                            "
                        >
                            <SliderRange
                                :class="
                                    cn(
                                        'bg-fb-primary absolute h-full',
                                        invalid && 'bg-fb-danger',
                                    )
                                "
                            />

                            <span
                                v-for="mark in marksList"
                                :key="`tick-${mark.value}`"
                                aria-hidden="true"
                                class="bg-fb-border pointer-events-none absolute top-1/2 h-2 w-0.5 -translate-x-1/2 -translate-y-1/2 rtl:translate-x-1/2"
                                :style="{ insetInlineStart: `${mark.percent}%` }"
                            />
                        </SliderTrack>

                        <SliderThumb
                            v-for="thumbIndex in thumbIndices"
                            :key="thumbIndex"
                            :id="thumbIndex === 0 ? id : `${id}-max`"
                            :aria-label="getThumbLabel(thumbIndex)"
                            :aria-valuetext="getValueText(thumbIndex)"
                            :aria-describedby="describedBy"
                            :aria-invalid="invalid"
                            :aria-required="ariaRequired"
                            :aria-readonly="readonly ? 'true' : undefined"
                            data-slot="field-input"
                            :class="
                                cn(
                                    'fb-touch-target border-fb-primary bg-fb-surface focus-visible:ring-fb-ring relative flex size-6 items-center justify-center rounded-full border-2 shadow-sm transition-colors motion-safe:duration-150 focus-visible:outline-none focus-visible:ring-2',
                                    disabled && 'cursor-not-allowed',
                                    readonly && !disabled && 'bg-fb-surface-muted cursor-default',
                                    invalid && 'border-fb-danger focus-visible:ring-fb-danger',
                                )
                            "
                            @focus="handleThumbFocus(thumbIndex, $event)"
                            @blur="handleThumbBlur(thumbIndex, $event)"
                            @mouseenter="hoveredThumb = thumbIndex"
                            @mouseleave="hoveredThumb === thumbIndex && (hoveredThumb = null)"
                        >
                            <span
                                v-if="showTooltip"
                                data-slot="slider-tooltip"
                                aria-hidden="true"
                                :class="
                                    cn(
                                        'bg-fb-foreground text-fb-surface pointer-events-none absolute bottom-full start-1/2 mb-2 -translate-x-1/2 whitespace-nowrap rounded-[var(--radius-fb-input)] px-1.5 py-0.5 text-xs font-medium tabular-nums shadow-sm rtl:translate-x-1/2',
                                        (focusedThumb === thumbIndex || hoveredThumb === thumbIndex) &&
                                            'ring-fb-ring ring-1',
                                    )
                                "
                            >
                                {{ sliderModelValue[thumbIndex] }}
                            </span>
                        </SliderThumb>
                    </SliderRoot>
                </div>

                <div
                    v-if="marksList.length > 0"
                    aria-hidden="true"
                    class="relative h-5 w-full"
                >
                    <span
                        v-for="mark in marksList"
                        :key="`label-${mark.value}`"
                        class="text-fb-muted absolute top-0 -translate-x-1/2 whitespace-nowrap text-xs tabular-nums rtl:translate-x-1/2"
                        :style="{ insetInlineStart: `${mark.percent}%` }"
                    >
                        {{ mark.label }}
                    </span>
                </div>
            </div>
        </template>
    </FieldWrapper>
</template>
