<script setup lang="ts">
import { computed } from 'vue';
import { applyMask, unmaskValue } from '../../engine/mask';
import type { FieldComponentProps } from '../../types';
import FieldWrapper from './shared/FieldWrapper.vue';

const props = defineProps<FieldComponentProps<string | null>>();

const emit = defineEmits<{
    'update:modelValue': [value: string | null];
    blur: [event: FocusEvent];
    focus: [event: FocusEvent];
}>();

const inputType = computed(() => {
    const raw = props.field.props.type;
    if (
        raw === 'email' ||
        raw === 'url' ||
        raw === 'tel' ||
        raw === 'search' ||
        raw === 'text'
    ) {
        return raw;
    }
    return 'text';
});

const autocomplete = computed(() =>
    typeof props.field.props.autocomplete === 'string'
        ? props.field.props.autocomplete
        : undefined,
);

const inputMode = computed(() => {
    const raw = props.field.props.inputmode ?? props.field.props.inputMode;
    return typeof raw === 'string'
        ? (raw as 'none' | 'text' | 'tel' | 'url' | 'email' | 'numeric' | 'decimal' | 'search')
        : undefined;
});

const maxLength = computed<number | null>(() => {
    const raw = props.field.props.maxLength ?? props.field.props.maxlength;
    return typeof raw === 'number' && Number.isFinite(raw) ? raw : null;
});

const minLength = computed<number | undefined>(() => {
    const raw = props.field.props.minLength ?? props.field.props.minlength;
    return typeof raw === 'number' && Number.isFinite(raw) ? raw : undefined;
});

const pattern = computed(() =>
    typeof props.field.props.pattern === 'string' ? props.field.props.pattern : undefined,
);

const showCharacterCount = computed(() => props.field.props.showCharacterCount === true);

const displayValue = computed(() => {
    const raw = props.modelValue === null || props.modelValue === undefined ? '' : String(props.modelValue);
    return props.field.inputMask ? applyMask(raw, props.field.inputMask) : raw;
});

const characterCount = computed(() => displayValue.value.length);

function handleInput(event: Event): void {
    const target = event.target as HTMLInputElement;
    const raw = target.value;
    const mask = props.field.inputMask;

    if (!mask) {
        emit('update:modelValue', raw);
        return;
    }

    const masked = applyMask(raw, mask);
    if (target.value !== masked) {
        target.value = masked;
    }
    const stored = props.field.unmaskOnSubmit ? unmaskValue(masked, mask) : masked;
    emit('update:modelValue', stored);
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
        :character-count="characterCount"
        :max-length="maxLength"
        :show-character-count="showCharacterCount"
        :copy-value="displayValue"
    >
        <template #default="{ describedBy, invalid, required: ariaRequired, inputClasses }">
            <input
                :id="id"
                :name="field.path"
                :type="inputType"
                :value="displayValue"
                :placeholder="field.placeholder ?? undefined"
                :disabled="disabled"
                :readonly="readonly"
                :required="required"
                :autocomplete="autocomplete"
                :inputmode="inputMode"
                :maxlength="maxLength ?? undefined"
                :minlength="minLength"
                :pattern="pattern"
                :aria-describedby="describedBy"
                :aria-invalid="invalid"
                :aria-required="ariaRequired"
                data-slot="field-input"
                :class="inputClasses"
                @input="handleInput"
                @blur="emit('blur', $event)"
                @focus="emit('focus', $event)"
            />
        </template>
    </FieldWrapper>
</template>
