<script setup lang="ts">
import { computed } from 'vue';
import { cn } from '../../engine/cn';
import type { FieldComponentProps } from '../../types';
import FieldWrapper from './shared/FieldWrapper.vue';

const props = defineProps<FieldComponentProps<string | null>>();

const emit = defineEmits<{
    'update:modelValue': [value: string | null];
    blur: [event: FocusEvent];
    focus: [event: FocusEvent];
}>();

const min = computed(() =>
    typeof props.field.props.min === 'string' ? props.field.props.min : undefined,
);
const max = computed(() =>
    typeof props.field.props.max === 'string' ? props.field.props.max : undefined,
);
const step = computed(() => {
    const raw = props.field.props.step;
    return typeof raw === 'number' || typeof raw === 'string' ? raw : undefined;
});
const clearable = computed(() => props.field.props.clearable === true);

const normalizedValue = computed(() => {
    if (!props.modelValue) {
        return '';
    }
    // Convert SQL-style 'YYYY-MM-DD HH:mm:ss' or ISO timestamps to HTML datetime-local 'YYYY-MM-DDTHH:mm'
    const cleaned = props.modelValue
        .trim()
        .replace(' ', 'T')
        .replace(/(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})$/i, '');
    return cleaned.length > 16 ? cleaned.slice(0, 16) : cleaned;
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
                    :min="min"
                    :max="max"
                    :step="step"
                    :disabled="disabled"
                    :readonly="readonly"
                    :required="required"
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
