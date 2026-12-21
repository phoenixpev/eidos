<script setup lang="ts">
import { computed, onBeforeUnmount, shallowRef } from 'vue';
import FieldWrapper from '../../components/fields/shared/FieldWrapper.vue';
import { cn } from '../../engine/cn';
import type { FieldComponentProps } from '../../types';

type RatingIcon = 'star' | 'heart' | 'circle';

const props = defineProps<FieldComponentProps<number | null>>();

const emit = defineEmits<{
    'update:modelValue': [value: number | null];
    blur: [event: FocusEvent];
    focus: [event: FocusEvent];
}>();

const hoveredValue = shallowRef<number | null>(null);
const buttonRefs = new Map<number, HTMLButtonElement>();

onBeforeUnmount(() => {
    buttonRefs.clear();
});

const max = computed<number>(() => {
    const raw = props.field.props.max;
    if (typeof raw === 'number' && Number.isFinite(raw) && raw >= 1) {
        return Math.max(1, Math.floor(raw));
    }
    return 5;
});

const allowHalf = computed(() => props.field.props.allowHalf === true);

const icon = computed<RatingIcon>(() => {
    const raw = props.field.props.icon;
    if (raw === 'heart' || raw === 'circle' || raw === 'star') {
        return raw;
    }
    return 'star';
});

const clearable = computed(() => props.field.props.clearable !== false);

const minStep = computed(() => (allowHalf.value ? 0.5 : 1));

const steps = computed<number[]>(() => {
    const values: number[] = [];
    const total = allowHalf.value ? max.value * 2 : max.value;
    for (let i = 1; i <= total; i += 1) {
        values.push(allowHalf.value ? i / 2 : i);
    }
    return values;
});

const wholeUnits = computed<number[]>(() => {
    const units: number[] = [];
    for (let i = 1; i <= max.value; i += 1) {
        units.push(i);
    }
    return units;
});

const currentValue = computed<number | null>(() => {
    if (typeof props.modelValue !== 'number' || !Number.isFinite(props.modelValue)) {
        return null;
    }
    if (props.modelValue <= 0) {
        return null;
    }
    const clamped = Math.min(max.value, Math.max(minStep.value, props.modelValue));
    return allowHalf.value ? Math.round(clamped * 2) / 2 : Math.round(clamped);
});

const displayValue = computed<number>(() => hoveredValue.value ?? currentValue.value ?? 0);

const activeTabStopValue = computed<number>(() => currentValue.value ?? minStep.value);

const iconNoun = computed<string>(() => {
    const singular = icon.value;
    return max.value === 1 ? singular : `${singular}s`;
});

const groupAriaLabel = computed<string>(() => {
    const base = props.field.label.trim();
    return base || 'Rating';
});

function formatStepLabel(value: number): string {
    return `${value} of ${max.value} ${iconNoun.value}`;
}

function getFillRatio(unit: number): number {
    if (displayValue.value >= unit) {
        return 1;
    }
    if (allowHalf.value && displayValue.value >= unit - 0.5) {
        return 0.5;
    }
    return 0;
}

function setButtonRef(value: number, el: unknown): void {
    if (el instanceof HTMLButtonElement) {
        buttonRefs.set(value, el);
    } else {
        buttonRefs.delete(value);
    }
}

function focusStep(value: number): void {
    buttonRefs.get(value)?.focus();
}

function selectValue(value: number, fromPointer = false): void {
    if (props.disabled || props.readonly) {
        return;
    }
    if (fromPointer && clearable.value && currentValue.value === value) {
        emit('update:modelValue', null);
        return;
    }
    emit('update:modelValue', value);
}

function handleClear(): void {
    if (props.disabled || props.readonly || !clearable.value) {
        return;
    }
    emit('update:modelValue', null);
    focusStep(minStep.value);
}

function handleKeyDown(value: number, event: KeyboardEvent): void {
    if (props.disabled) {
        return;
    }

    const allSteps = steps.value;
    const currentIndex = allSteps.indexOf(value);
    const first = allSteps[0];
    const last = allSteps[allSteps.length - 1];
    if (currentIndex === -1 || first === undefined || last === undefined) {
        return;
    }

    const isRtl =
        typeof window !== 'undefined' &&
        typeof window.getComputedStyle === 'function' &&
        event.currentTarget instanceof Element &&
        window.getComputedStyle(event.currentTarget).direction === 'rtl';

    const isIncrementKey =
        event.key === 'ArrowUp' ||
        (isRtl ? event.key === 'ArrowLeft' : event.key === 'ArrowRight');
    const isDecrementKey =
        event.key === 'ArrowDown' ||
        (isRtl ? event.key === 'ArrowRight' : event.key === 'ArrowLeft');

    if (isIncrementKey) {
        event.preventDefault();
        if (props.readonly) {
            return;
        }
        const next = allSteps[Math.min(allSteps.length - 1, currentIndex + 1)] ?? last;
        emit('update:modelValue', next);
        focusStep(next);
        return;
    }

    if (isDecrementKey) {
        event.preventDefault();
        if (props.readonly) {
            return;
        }
        const prev = allSteps[Math.max(0, currentIndex - 1)] ?? first;
        emit('update:modelValue', prev);
        focusStep(prev);
        return;
    }

    if (event.key === 'Home') {
        event.preventDefault();
        if (props.readonly) {
            return;
        }
        emit('update:modelValue', first);
        focusStep(first);
        return;
    }

    if (event.key === 'End') {
        event.preventDefault();
        if (props.readonly) {
            return;
        }
        emit('update:modelValue', last);
        focusStep(last);
        return;
    }

    if ((event.key === 'Backspace' || event.key === 'Delete') && clearable.value) {
        event.preventDefault();
        if (props.readonly) {
            return;
        }
        emit('update:modelValue', null);
        focusStep(first);
    }
}

function handleGroupFocusOut(event: FocusEvent): void {
    const nextFocused = event.relatedTarget as Node | null;
    const currentTarget = event.currentTarget as HTMLElement | null;
    if (nextFocused && currentTarget?.contains(nextFocused)) {
        return;
    }
    hoveredValue.value = null;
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
        :use-fieldset="true"
        :hide-chrome="true"
    >
        <template #default="{ describedBy, invalid, required: ariaRequired }">
            <div
                class="flex flex-wrap items-center gap-2"
                @focusout="handleGroupFocusOut"
            >
                <div
                    :id="id"
                    role="radiogroup"
                    :aria-label="groupAriaLabel"
                    :aria-describedby="describedBy"
                    :aria-invalid="invalid"
                    :aria-required="ariaRequired"
                    :aria-readonly="readonly ? 'true' : undefined"
                    :aria-disabled="disabled ? 'true' : undefined"
                    class="inline-flex flex-wrap items-center gap-1"
                    @mouseleave="hoveredValue = null"
                >
                    <template v-if="allowHalf">
                        <div
                            v-for="unit in wholeUnits"
                            :key="unit"
                            class="relative inline-flex items-center"
                        >
                            <!-- Visual icon layer (unfilled base + half/full clipped fill) -->
                            <span
                                aria-hidden="true"
                                class="pointer-events-none absolute inset-0 flex items-center justify-center"
                            >
                                <span class="relative inline-flex size-7 items-center justify-center">
                                    <svg
                                        v-if="icon === 'star'"
                                        class="text-fb-border size-7"
                                        viewBox="0 0 24 24"
                                        fill="none"
                                        stroke="currentColor"
                                        stroke-width="1.75"
                                        stroke-linejoin="round"
                                    >
                                        <path d="m12 2 3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2Z" />
                                    </svg>
                                    <svg
                                        v-else-if="icon === 'heart'"
                                        class="text-fb-border size-7"
                                        viewBox="0 0 24 24"
                                        fill="none"
                                        stroke="currentColor"
                                        stroke-width="1.75"
                                        stroke-linejoin="round"
                                    >
                                        <path d="M19 14c1.49-1.46 3-3.21 3-5.5A5.5 5.5 0 0 0 16.5 3c-1.76 0-3 .5-4.5 2-1.5-1.5-2.74-2-4.5-2A5.5 5.5 0 0 0 2 8.5c0 2.3 1.5 4.05 3 5.5l7 7Z" />
                                    </svg>
                                    <svg
                                        v-else
                                        class="text-fb-border size-7"
                                        viewBox="0 0 24 24"
                                        fill="none"
                                        stroke="currentColor"
                                        stroke-width="1.75"
                                    >
                                        <circle cx="12" cy="12" r="9" />
                                    </svg>

                                    <span
                                        v-if="getFillRatio(unit) > 0"
                                        :class="
                                            cn(
                                                'absolute inset-y-0 start-0 overflow-hidden',
                                                getFillRatio(unit) === 0.5 ? 'w-1/2' : 'w-full',
                                            )
                                        "
                                    >
                                        <svg
                                            v-if="icon === 'star'"
                                            class="text-fb-warning size-7 max-w-none"
                                            viewBox="0 0 24 24"
                                            fill="currentColor"
                                            stroke="currentColor"
                                            stroke-width="1.75"
                                            stroke-linejoin="round"
                                        >
                                            <path d="m12 2 3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2Z" />
                                        </svg>
                                        <svg
                                            v-else-if="icon === 'heart'"
                                            class="text-fb-danger size-7 max-w-none"
                                            viewBox="0 0 24 24"
                                            fill="currentColor"
                                            stroke="currentColor"
                                            stroke-width="1.75"
                                            stroke-linejoin="round"
                                        >
                                            <path d="M19 14c1.49-1.46 3-3.21 3-5.5A5.5 5.5 0 0 0 16.5 3c-1.76 0-3 .5-4.5 2-1.5-1.5-2.74-2-4.5-2A5.5 5.5 0 0 0 2 8.5c0 2.3 1.5 4.05 3 5.5l7 7Z" />
                                        </svg>
                                        <svg
                                            v-else
                                            class="text-fb-primary size-7 max-w-none"
                                            viewBox="0 0 24 24"
                                            fill="currentColor"
                                            stroke="currentColor"
                                            stroke-width="1.75"
                                        >
                                            <circle cx="12" cy="12" r="9" />
                                        </svg>
                                    </span>
                                </span>
                            </span>

                            <!-- Two WCAG 2.2 SC 2.5.8 touch-target radio buttons (half & full) -->
                            <button
                                :ref="(el) => setButtonRef(unit - 0.5, el)"
                                type="button"
                                role="radio"
                                data-slot="field-input"
                                :disabled="disabled"
                                :tabindex="disabled ? undefined : activeTabStopValue === unit - 0.5 ? 0 : -1"
                                :aria-checked="currentValue === unit - 0.5 ? 'true' : 'false'"
                                :aria-label="formatStepLabel(unit - 0.5)"
                                :class="
                                    cn(
                                        'fb-touch-target focus-visible:ring-fb-ring h-9 w-6 cursor-pointer rounded-s-[var(--radius-fb-input)] bg-transparent focus-visible:z-10 focus-visible:outline-none focus-visible:ring-2',
                                        disabled && 'cursor-not-allowed opacity-60',
                                        readonly && !disabled && 'cursor-default',
                                    )
                                "
                                @mouseenter="!disabled && !readonly && (hoveredValue = unit - 0.5)"
                                @click="selectValue(unit - 0.5, true)"
                                @keydown="handleKeyDown(unit - 0.5, $event)"
                                @focus="emit('focus', $event)"
                            />
                            <button
                                :ref="(el) => setButtonRef(unit, el)"
                                type="button"
                                role="radio"
                                data-slot="field-input"
                                :disabled="disabled"
                                :tabindex="disabled ? undefined : activeTabStopValue === unit ? 0 : -1"
                                :aria-checked="currentValue === unit ? 'true' : 'false'"
                                :aria-label="formatStepLabel(unit)"
                                :class="
                                    cn(
                                        'fb-touch-target focus-visible:ring-fb-ring h-9 w-6 cursor-pointer rounded-e-[var(--radius-fb-input)] bg-transparent focus-visible:z-10 focus-visible:outline-none focus-visible:ring-2',
                                        disabled && 'cursor-not-allowed opacity-60',
                                        readonly && !disabled && 'cursor-default',
                                    )
                                "
                                @mouseenter="!disabled && !readonly && (hoveredValue = unit)"
                                @click="selectValue(unit, true)"
                                @keydown="handleKeyDown(unit, $event)"
                                @focus="emit('focus', $event)"
                            />
                        </div>
                    </template>

                    <template v-else>
                        <button
                            v-for="unit in wholeUnits"
                            :key="unit"
                            :ref="(el) => setButtonRef(unit, el)"
                            type="button"
                            role="radio"
                            data-slot="field-input"
                            :disabled="disabled"
                            :tabindex="disabled ? undefined : activeTabStopValue === unit ? 0 : -1"
                            :aria-checked="currentValue === unit ? 'true' : 'false'"
                            :aria-label="formatStepLabel(unit)"
                            :class="
                                cn(
                                    'fb-touch-target focus-visible:ring-fb-ring inline-flex size-9 cursor-pointer items-center justify-center rounded-[var(--radius-fb-input)] transition-transform motion-safe:duration-150 focus-visible:outline-none focus-visible:ring-2',
                                    !disabled && !readonly && 'hover:scale-105',
                                    disabled && 'cursor-not-allowed opacity-60',
                                    readonly && !disabled && 'cursor-default',
                                )
                            "
                            @mouseenter="!disabled && !readonly && (hoveredValue = unit)"
                            @click="selectValue(unit, true)"
                            @keydown="handleKeyDown(unit, $event)"
                            @focus="emit('focus', $event)"
                        >
                            <svg
                                v-if="icon === 'star'"
                                aria-hidden="true"
                                :class="
                                    cn(
                                        'size-6',
                                        getFillRatio(unit) >= 1 ? 'text-fb-warning' : 'text-fb-border',
                                    )
                                "
                                viewBox="0 0 24 24"
                                :fill="getFillRatio(unit) >= 1 ? 'currentColor' : 'none'"
                                stroke="currentColor"
                                stroke-width="1.75"
                                stroke-linejoin="round"
                            >
                                <path d="m12 2 3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2Z" />
                            </svg>
                            <svg
                                v-else-if="icon === 'heart'"
                                aria-hidden="true"
                                :class="
                                    cn(
                                        'size-6',
                                        getFillRatio(unit) >= 1 ? 'text-fb-danger' : 'text-fb-border',
                                    )
                                "
                                viewBox="0 0 24 24"
                                :fill="getFillRatio(unit) >= 1 ? 'currentColor' : 'none'"
                                stroke="currentColor"
                                stroke-width="1.75"
                                stroke-linejoin="round"
                            >
                                <path d="M19 14c1.49-1.46 3-3.21 3-5.5A5.5 5.5 0 0 0 16.5 3c-1.76 0-3 .5-4.5 2-1.5-1.5-2.74-2-4.5-2A5.5 5.5 0 0 0 2 8.5c0 2.3 1.5 4.05 3 5.5l7 7Z" />
                            </svg>
                            <svg
                                v-else
                                aria-hidden="true"
                                :class="
                                    cn(
                                        'size-6',
                                        getFillRatio(unit) >= 1 ? 'text-fb-primary' : 'text-fb-border',
                                    )
                                "
                                viewBox="0 0 24 24"
                                :fill="getFillRatio(unit) >= 1 ? 'currentColor' : 'none'"
                                stroke="currentColor"
                                stroke-width="1.75"
                            >
                                <circle cx="12" cy="12" r="9" />
                            </svg>
                        </button>
                    </template>
                </div>

                <span
                    data-slot="rating-readout"
                    class="text-fb-muted text-xs tabular-nums"
                >
                    {{ currentValue === null ? `0 / ${max}` : `${currentValue} / ${max}` }}
                </span>

                <button
                    v-if="clearable && currentValue !== null && !disabled && !readonly"
                    type="button"
                    aria-label="Clear rating"
                    class="fb-touch-target text-fb-muted hover:text-fb-foreground focus-visible:ring-fb-ring inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-2 text-xs underline-offset-2 hover:underline focus-visible:outline-none focus-visible:ring-2"
                    @click="handleClear"
                >
                    Clear
                </button>
            </div>
        </template>
    </FieldWrapper>
</template>
