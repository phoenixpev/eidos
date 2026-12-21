<script setup lang="ts">
import { FieldWrapper, cn, type FieldComponentProps } from '@eidos/laravel-forms';
import { Star } from '@lucide/vue';
import { computed, onBeforeUnmount, shallowRef } from 'vue';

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

const clearable = computed<boolean>(() => props.field.props.clearable !== false);

const stars = computed<number[]>(() => {
    const items: number[] = [];
    for (let i = 1; i <= max.value; i += 1) {
        items.push(i);
    }
    return items;
});

const currentValue = computed<number | null>(() => {
    if (typeof props.modelValue !== 'number' || !Number.isFinite(props.modelValue)) {
        return null;
    }
    if (props.modelValue <= 0) {
        return null;
    }
    return Math.min(max.value, Math.max(1, Math.round(props.modelValue)));
});

const displayValue = computed<number>(() => hoveredValue.value ?? currentValue.value ?? 0);

const activeTabStopValue = computed<number>(() => currentValue.value ?? 1);

const starNoun = computed<string>(() => (max.value === 1 ? 'star' : 'stars'));

const groupAriaLabel = computed<string>(() => {
    const base = props.field.label.trim();
    return base || 'Star rating';
});

const readoutText = computed<string>(() =>
    currentValue.value === null ? `0 / ${max.value}` : `${currentValue.value} / ${max.value}`,
);

function formatStarLabel(star: number): string {
    return `${star} of ${max.value} ${starNoun.value}`;
}

function setButtonRef(star: number, el: unknown): void {
    if (el instanceof HTMLButtonElement) {
        buttonRefs.set(star, el);
    } else {
        buttonRefs.delete(star);
    }
}

function focusStar(star: number): void {
    buttonRefs.get(star)?.focus();
}

function selectStar(star: number, fromPointer = false): void {
    if (props.disabled || props.readonly) {
        return;
    }
    if (fromPointer && clearable.value && currentValue.value === star) {
        emit('update:modelValue', null);
        return;
    }
    emit('update:modelValue', star);
}

function handleClear(): void {
    if (props.disabled || props.readonly || !clearable.value) {
        return;
    }
    emit('update:modelValue', null);
    focusStar(1);
}

function handleKeyDown(star: number, event: KeyboardEvent): void {
    if (props.disabled) {
        return;
    }

    const isRtl =
        typeof window !== 'undefined' &&
        typeof window.getComputedStyle === 'function' &&
        event.currentTarget instanceof Element &&
        window.getComputedStyle(event.currentTarget).direction === 'rtl';

    const isIncrement =
        event.key === 'ArrowUp' ||
        (isRtl ? event.key === 'ArrowLeft' : event.key === 'ArrowRight');
    const isDecrement =
        event.key === 'ArrowDown' ||
        (isRtl ? event.key === 'ArrowRight' : event.key === 'ArrowLeft');

    if (isIncrement) {
        event.preventDefault();
        if (props.readonly) {
            return;
        }
        const next = Math.min(max.value, star + 1);
        emit('update:modelValue', next);
        focusStar(next);
        return;
    }

    if (isDecrement) {
        event.preventDefault();
        if (props.readonly) {
            return;
        }
        const prev = Math.max(1, star - 1);
        emit('update:modelValue', prev);
        focusStar(prev);
        return;
    }

    if (event.key === 'Home') {
        event.preventDefault();
        if (props.readonly) {
            return;
        }
        emit('update:modelValue', 1);
        focusStar(1);
        return;
    }

    if (event.key === 'End') {
        event.preventDefault();
        if (props.readonly) {
            return;
        }
        emit('update:modelValue', max.value);
        focusStar(max.value);
        return;
    }

    if ((event.key === 'Backspace' || event.key === 'Delete') && clearable.value) {
        event.preventDefault();
        if (props.readonly) {
            return;
        }
        emit('update:modelValue', null);
        focusStar(1);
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
                    :aria-busy="loading ? 'true' : undefined"
                    class="inline-flex flex-wrap items-center gap-1"
                    @mouseleave="hoveredValue = null"
                >
                    <button
                        v-for="star in stars"
                        :key="star"
                        :ref="(el) => setButtonRef(star, el)"
                        type="button"
                        role="radio"
                        data-slot="field-input"
                        :disabled="disabled"
                        :tabindex="disabled ? undefined : activeTabStopValue === star ? 0 : -1"
                        :aria-checked="currentValue === star ? 'true' : 'false'"
                        :aria-label="formatStarLabel(star)"
                        :class="
                            cn(
                                'fb-touch-target inline-flex size-9 cursor-pointer items-center justify-center rounded-[var(--radius-fb-input)] motion-safe:transition-transform motion-safe:duration-150 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring',
                                !disabled && !readonly && 'hover:scale-105',
                                disabled && 'cursor-not-allowed opacity-60',
                                readonly && !disabled && 'cursor-default',
                            )
                        "
                        @mouseenter="!disabled && !readonly && (hoveredValue = star)"
                        @click="selectStar(star, true)"
                        @keydown="handleKeyDown(star, $event)"
                        @focus="emit('focus', $event)"
                    >
                        <Star
                            aria-hidden="true"
                            :class="
                                cn(
                                    'size-6',
                                    displayValue >= star
                                        ? 'fill-current text-fb-warning'
                                        : 'text-fb-border',
                                )
                            "
                        />
                    </button>
                </div>

                <span
                    data-slot="star-rating-readout"
                    class="text-xs tabular-nums text-fb-muted"
                >
                    {{ readoutText }}
                </span>

                <button
                    v-if="clearable && currentValue !== null && !disabled && !readonly"
                    type="button"
                    aria-label="Clear star rating"
                    class="fb-touch-target inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-2 text-xs text-fb-muted underline-offset-2 hover:text-fb-foreground hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                    @click="handleClear"
                >
                    Clear
                </button>
            </div>
        </template>
    </FieldWrapper>
</template>
