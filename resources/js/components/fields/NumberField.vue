<script setup lang="ts">
import { computed } from 'vue';
import { useOptionalFormRuntime } from '../../composables/context';
import { cn } from '../../engine/cn';
import type { FieldComponentProps } from '../../types';
import FieldWrapper from './shared/FieldWrapper.vue';

const props = defineProps<FieldComponentProps<number | string | null>>();
const runtime = useOptionalFormRuntime();
const isNativeOff = computed(() => runtime?.schema.value.validation?.validationMode === 'off');
const nativeRequired = computed<boolean | undefined>(() =>
    isNativeOff.value ? undefined : (props.nativeAttrs?.required ?? props.required),
);

const emit = defineEmits<{
    'update:modelValue': [value: number | null];
    blur: [event: FocusEvent];
    focus: [event: FocusEvent];
}>();

const min = computed<number | undefined>(() => {
    const raw = props.field.props.min;
    return typeof raw === 'number' && Number.isFinite(raw) ? raw : undefined;
});

const max = computed<number | undefined>(() => {
    const raw = props.field.props.max;
    return typeof raw === 'number' && Number.isFinite(raw) ? raw : undefined;
});

const step = computed<number>(() => {
    const raw = props.field.props.step;
    return typeof raw === 'number' && Number.isFinite(raw) && raw > 0 ? raw : 1;
});

const precision = computed<number | null>(() => {
    const raw = props.field.props.precision;
    return typeof raw === 'number' && Number.isInteger(raw) && raw >= 0 ? raw : null;
});

const showSteppers = computed(() => props.field.props.showSteppers === true);

const numericValue = computed<number | null>(() => {
    if (props.modelValue === null || props.modelValue === undefined || props.modelValue === '') {
        return null;
    }
    const parsed = Number(props.modelValue);
    return Number.isFinite(parsed) ? parsed : null;
});

const stringValue = computed(() =>
    numericValue.value === null ? '' : String(numericValue.value),
);

function roundPrecision(value: number): number {
    if (precision.value !== null) {
        return Number(value.toFixed(precision.value));
    }
    const stepStr = String(step.value);
    const dotIndex = stepStr.indexOf('.');
    if (dotIndex === -1) {
        return value;
    }
    const decimals = stepStr.length - dotIndex - 1;
    return Number(value.toFixed(decimals));
}

function clamp(value: number): number {
    let next = value;
    if (min.value !== undefined && next < min.value) {
        next = min.value;
    }
    if (max.value !== undefined && next > max.value) {
        next = max.value;
    }
    return roundPrecision(next);
}

function handleInput(event: Event): void {
    const target = event.target as HTMLInputElement;
    const raw = target.value.trim();
    if (raw === '') {
        emit('update:modelValue', null);
        return;
    }
    const parsed = Number(raw);
    if (Number.isFinite(parsed)) {
        emit('update:modelValue', parsed);
    }
}

function adjust(delta: number): void {
    if (props.disabled || props.readonly) {
        return;
    }
    const current = numericValue.value ?? min.value ?? 0;
    emit('update:modelValue', clamp(current + delta));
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
        :hide-chrome="showSteppers"
    >
        <template #default="{ describedBy, invalid, required: ariaRequired, inputClasses }">
            <div v-if="showSteppers" class="flex items-stretch gap-1">
                <button
                    type="button"
                    :disabled="disabled || readonly || (min !== undefined && numericValue !== null && numericValue <= min)"
                    aria-label="Decrease value"
                    class="fb-touch-target border-fb-border bg-fb-surface text-fb-foreground hover:bg-fb-surface-muted focus-visible:ring-fb-ring inline-flex shrink-0 items-center justify-center rounded-[var(--radius-fb-input)] border px-2.5 disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-none focus-visible:ring-2"
                    @click="adjust(-step)"
                >
                    <svg
                        aria-hidden="true"
                        class="size-3.5"
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke="currentColor"
                        stroke-width="2"
                        stroke-linecap="round"
                    >
                        <path d="M5 12h14" />
                    </svg>
                </button>

                <input
                    :id="id"
                    :name="field.path"
                    type="number"
                    :value="stringValue"
                    :min="props.nativeAttrs?.min ?? min"
                    :max="props.nativeAttrs?.max ?? max"
                    :step="props.nativeAttrs?.step ?? step"
                    :placeholder="field.placeholder ?? undefined"
                    :disabled="disabled"
                    :readonly="readonly"
                    :required="nativeRequired"
                    :autocomplete="props.nativeAttrs?.autocomplete"
                    :enterkeyhint="props.nativeAttrs?.enterkeyhint"
                    :spellcheck="props.nativeAttrs?.spellcheck"
                    :inputmode="props.nativeAttrs?.inputmode ?? (precision === 0 ? 'numeric' : 'decimal')"
                    :aria-describedby="describedBy"
                    :aria-invalid="invalid"
                    :aria-required="ariaRequired"
                    data-slot="field-input"
                    :class="cn(inputClasses, 'tabular-nums')"
                    @input="handleInput"
                    @blur="emit('blur', $event)"
                    @focus="emit('focus', $event)"
                />

                <button
                    type="button"
                    :disabled="disabled || readonly || (max !== undefined && numericValue !== null && numericValue >= max)"
                    aria-label="Increase value"
                    class="fb-touch-target border-fb-border bg-fb-surface text-fb-foreground hover:bg-fb-surface-muted focus-visible:ring-fb-ring inline-flex shrink-0 items-center justify-center rounded-[var(--radius-fb-input)] border px-2.5 disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline-none focus-visible:ring-2"
                    @click="adjust(step)"
                >
                    <svg
                        aria-hidden="true"
                        class="size-3.5"
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke="currentColor"
                        stroke-width="2"
                        stroke-linecap="round"
                    >
                        <path d="M5 12h14" />
                        <path d="M12 5v14" />
                    </svg>
                </button>
            </div>

            <input
                v-else
                :id="id"
                :name="field.path"
                type="number"
                :value="stringValue"
                :min="props.nativeAttrs?.min ?? min"
                :max="props.nativeAttrs?.max ?? max"
                :step="props.nativeAttrs?.step ?? step"
                :placeholder="field.placeholder ?? undefined"
                :disabled="disabled"
                :readonly="readonly"
                :required="nativeRequired"
                :autocomplete="props.nativeAttrs?.autocomplete"
                :enterkeyhint="props.nativeAttrs?.enterkeyhint"
                :spellcheck="props.nativeAttrs?.spellcheck"
                :inputmode="props.nativeAttrs?.inputmode ?? (precision === 0 ? 'numeric' : 'decimal')"
                :aria-describedby="describedBy"
                :aria-invalid="invalid"
                :aria-required="ariaRequired"
                data-slot="field-input"
                :class="cn(inputClasses, 'tabular-nums')"
                @input="handleInput"
                @blur="emit('blur', $event)"
                @focus="emit('focus', $event)"
            />
        </template>
        <template v-if="$slots.label" #label="slotProps">
            <slot name="label" v-bind="slotProps" />
        </template>
        <template v-if="$slots.error" #error="slotProps">
            <slot name="error" v-bind="slotProps" />
        </template>
    </FieldWrapper>
</template>
