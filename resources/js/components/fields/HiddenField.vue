<script setup lang="ts">
import { computed } from 'vue';
import type { FieldComponentProps } from '../../types';

const props = defineProps<FieldComponentProps<unknown>>();

defineEmits<{
    'update:modelValue': [value: unknown];
    blur: [event: FocusEvent];
    focus: [event: FocusEvent];
}>();

const serializedValue = computed(() => {
    const val = props.modelValue;
    if (val === null || val === undefined) {
        return '';
    }
    if (typeof val === 'object') {
        return JSON.stringify(val);
    }
    return String(val);
});
</script>

<template>
    <input
        :id="id"
        type="hidden"
        :name="field.path"
        :value="serializedValue"
        :disabled="disabled"
        :data-form-field="field.path"
    />
</template>
