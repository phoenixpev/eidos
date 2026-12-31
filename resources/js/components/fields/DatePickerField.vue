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

const min = computed(() => {
    const raw = props.field.props.minDate ?? props.field.props.min;
    return typeof raw === 'string' && raw.length > 0 ? raw : undefined;
});
const max = computed(() => {
    const raw = props.field.props.maxDate ?? props.field.props.max;
    return typeof raw === 'string' && raw.length > 0 ? raw : undefined;
});
const step = computed(() => {
    const raw = props.field.props.step;
    return typeof raw === 'number' || typeof raw === 'string' ? raw : undefined;
});
const clearable = computed(() => props.field.props.clearable === true);

const normalizedValue = computed(() => {
    if (!props.modelValue) {
        return '';
    }
    return props.modelValue.slice(0, 10);
});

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
        :warnings="warnings"
        :positive="positiveMessage"
        :info="infoMessage"
        :actionable-errors="actionableErrors"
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
                    type="date"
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
                    aria-label="Clear date"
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
        <template v-if="$slots.label" #label="slotProps">
            <slot name="label" v-bind="slotProps" />
        </template>
        <template v-if="$slots.error" #error="slotProps">
            <slot name="error" v-bind="slotProps" />
        </template>
    </FieldWrapper>
</template>
