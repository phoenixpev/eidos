<script setup lang="ts">
import { computed } from 'vue';
import { useOptionalFormRuntime } from '../../composables/context';
import { cn } from '../../engine/cn';
import type { FieldComponentProps } from '../../types';
import FieldWrapper from './shared/FieldWrapper.vue';

const props = defineProps<FieldComponentProps<string | null>>();
const runtime = useOptionalFormRuntime();
const isNativeOff = computed(() => runtime?.schema.value.validation?.validationMode === 'off');
const nativeRequired = computed<boolean | undefined>(() =>
    isNativeOff.value ? undefined : (props.nativeAttrs?.required ?? props.required),
);

const emit = defineEmits<{
    'update:modelValue': [value: string | null];
    blur: [event: FocusEvent];
    focus: [event: FocusEvent];
}>();

const step = computed(() => {
    const raw = props.field.props.step;
    return typeof raw === 'number' || typeof raw === 'string' ? raw : undefined;
});
const hasSecondsStep = computed(() => {
    const num = Number(step.value);
    return Number.isFinite(num) && num > 0 && num % 60 !== 0;
});
const clearable = computed(() => props.field.props.clearable === true);

function normalizeDateTimeValue(raw: unknown): string {
    if (typeof raw !== 'string' || raw.length === 0) {
        return '';
    }
    // Convert SQL-style 'YYYY-MM-DD HH:mm:ss' or ISO timestamps to HTML datetime-local format
    const cleaned = raw
        .trim()
        .replace(' ', 'T')
        .replace(/(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})$/i, '');
    const maxLen = hasSecondsStep.value ? 19 : 16;
    return cleaned.length > maxLen ? cleaned.slice(0, maxLen) : cleaned;
}

const min = computed(() => {
    const val = normalizeDateTimeValue(props.field.props.minDateTime ?? props.field.props.min);
    return val || undefined;
});
const max = computed(() => {
    const val = normalizeDateTimeValue(props.field.props.maxDateTime ?? props.field.props.max);
    return val || undefined;
});

const normalizedValue = computed(() => normalizeDateTimeValue(props.modelValue));

function handleInput(event: Event): void {
    const target = event.target as HTMLInputElement;
    emit('update:modelValue', target.value === '' ? null : target.value);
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
            <div class="relative flex w-full items-center">
                <input
                    :id="id"
                    :name="field.path"
                    type="datetime-local"
                    :value="normalizedValue"
                    :min="props.nativeAttrs?.min ?? min"
                    :max="props.nativeAttrs?.max ?? max"
                    :step="props.nativeAttrs?.step ?? step"
                    :disabled="disabled"
                    :readonly="readonly"
                    :required="nativeRequired"
                    :autocomplete="props.nativeAttrs?.autocomplete"
                    :enterkeyhint="props.nativeAttrs?.enterkeyhint"
                    :aria-describedby="describedBy"
                    :aria-invalid="invalid"
                    :aria-required="ariaRequired"
                    data-slot="field-input"
                    :class="cn(inputClasses, clearable && normalizedValue && 'pe-10')"
                    @input="handleInput"
                    @blur="emit('blur', $event)"
                    @focus="emit('focus', $event)"
                />
                <button
                    v-if="clearable && normalizedValue && !disabled && !readonly"
                    type="button"
                    aria-label="Clear date and time"
                    class="fb-touch-target text-fb-muted hover:text-fb-foreground focus-visible:ring-fb-ring absolute end-1 inline-flex items-center justify-center rounded-full p-1 focus-visible:outline-none focus-visible:ring-2"
                    @click="emit('update:modelValue', null)"
                >
                    <svg aria-hidden="true" class="size-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M18 6 6 18" />
                        <path d="m6 6 12 12" />
                    </svg>
                </button>
            </div>
        </template>
    </FieldWrapper>
</template>
