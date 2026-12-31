<script setup lang="ts">
import { computed, nextTick, onMounted, useTemplateRef, watch } from 'vue';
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

const textareaRef = useTemplateRef<HTMLTextAreaElement>('textarea');

const rows = computed(() => {
    const raw = props.field.props.rows;
    return typeof raw === 'number' && Number.isFinite(raw) && raw > 0 ? raw : 3;
});

const autosize = computed(
    () => (props.field.props.autoResize ?? props.field.props.autosize) === true,
);
const resizable = computed(() => props.field.props.resizable !== false);

const maxLength = computed<number | null>(() => {
    const raw = props.field.props.maxLength ?? props.field.props.maxlength;
    return typeof raw === 'number' && Number.isFinite(raw) ? raw : null;
});

const showCharacterCount = computed(() => props.field.props.showCharacterCount === true);

const textValue = computed(() =>
    props.modelValue === null || props.modelValue === undefined ? '' : String(props.modelValue),
);

function adjustHeight(): void {
    if (!autosize.value) {
        return;
    }
    const el = textareaRef.value;
    if (!el) {
        return;
    }
    el.style.height = 'auto';
    el.style.height = `${el.scrollHeight}px`;
}

onMounted(() => {
    void nextTick(adjustHeight);
});

watch(textValue, () => {
    void nextTick(adjustHeight);
});

function handleInput(event: Event): void {
    const target = event.target as HTMLTextAreaElement;
    emit('update:modelValue', target.value);
    adjustHeight();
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
        :hide-chrome="true"
        :character-count="textValue.length"
        :max-length="maxLength"
        :show-character-count="showCharacterCount"
    >
        <template #default="{ describedBy, invalid, required: ariaRequired, inputClasses }">
            <textarea
                :id="id"
                ref="textarea"
                :name="field.path"
                :value="textValue"
                :rows="rows"
                :placeholder="field.placeholder ?? undefined"
                :disabled="disabled"
                :readonly="readonly"
                :required="nativeRequired"
                :autocomplete="props.nativeAttrs?.autocomplete"
                :inputmode="props.nativeAttrs?.inputmode"
                :enterkeyhint="props.nativeAttrs?.enterkeyhint"
                :spellcheck="props.nativeAttrs?.spellcheck"
                :maxlength="props.nativeAttrs?.maxlength ?? maxLength ?? undefined"
                :minlength="props.nativeAttrs?.minlength"
                :aria-describedby="describedBy"
                :aria-invalid="invalid"
                :aria-required="ariaRequired"
                data-slot="field-input"
                :class="
                    cn(
                        inputClasses,
                        autosize ? 'resize-none overflow-hidden' : resizable ? 'resize-y' : 'resize-none',
                    )
                "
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
