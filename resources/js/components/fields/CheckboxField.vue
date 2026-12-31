<script setup lang="ts">
import { CheckboxIndicator, CheckboxRoot } from 'reka-ui';
import { computed } from 'vue';
import { useOptionalFormRuntime, useRepeaterRow } from '../../composables/context';
import { cn } from '../../engine/cn';
import type { FieldComponentProps } from '../../types';
import FieldWrapper from './shared/FieldWrapper.vue';

const props = defineProps<FieldComponentProps<boolean | null>>();

const emit = defineEmits<{
    'update:modelValue': [value: boolean];
    blur: [event: FocusEvent];
    focus: [event: FocusEvent];
}>();

const runtime = useOptionalFormRuntime();
const rowScope = useRepeaterRow();

const checked = computed(() => Boolean(props.modelValue));
const description = computed<string | null>(() => {
    const raw = props.field.props.description;
    return typeof raw === 'string' && raw.length > 0 ? raw : null;
});
const descriptionId = computed(() => `${props.id}-description`);
const resolvedConsentText = computed<string | null>(() => {
    const raw = props.field.props.consentText;
    if (typeof raw !== 'string' || raw.trim().length === 0) {
        return null;
    }
    const resolved = runtime ? runtime.interpolate(raw, rowScope.value) : raw;
    const trimmed = resolved.trim();
    return trimmed.length > 0 ? trimmed : null;
});
const consentTextId = computed(() => `${props.id}-consent-text`);

function mergeDescribedBy(base: string | undefined): string | undefined {
    const ids = [
        base,
        description.value ? descriptionId.value : undefined,
        resolvedConsentText.value ? consentTextId.value : undefined,
    ].filter((item): item is string => Boolean(item));
    return ids.length > 0 ? ids.join(' ') : undefined;
}

function handleUpdate(value: unknown): void {
    emit('update:modelValue', value === true);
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
        :inline-label="true"
        :hide-chrome="true"
    >
        <template #default="{ describedBy, invalid, required: ariaRequired }">
            <div class="fb-touch-target flex items-start gap-2.5">
                <CheckboxRoot
                    :id="id"
                    :name="field.path"
                    :model-value="checked"
                    :disabled="disabled || readonly"
                    :required="required"
                    :aria-describedby="mergeDescribedBy(describedBy)"
                    :aria-invalid="invalid"
                    :aria-required="ariaRequired"
                    data-slot="field-input"
                    :class="
                        cn(
                            'border-fb-border bg-fb-surface data-[state=checked]:border-fb-primary data-[state=checked]:bg-fb-primary data-[state=checked]:text-fb-primary-foreground focus-visible:ring-fb-ring mt-0.5 inline-flex size-4 shrink-0 items-center justify-center rounded-[4px] border transition-colors motion-safe:duration-150 disabled:cursor-not-allowed disabled:opacity-60 focus-visible:outline-none focus-visible:ring-2',
                            invalid && 'border-fb-danger focus-visible:ring-fb-danger',
                        )
                    "
                    @update:model-value="handleUpdate"
                    @blur="emit('blur', $event)"
                    @focus="emit('focus', $event)"
                >
                    <CheckboxIndicator class="flex items-center justify-center">
                        <svg
                            aria-hidden="true"
                            class="size-3"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="3"
                            stroke-linecap="round"
                            stroke-linejoin="round"
                        >
                            <path d="M20 6 9 17l-5-5" />
                        </svg>
                    </CheckboxIndicator>
                </CheckboxRoot>

                <div class="flex min-w-0 flex-col gap-0.5 text-start">
                    <label
                        :for="id"
                        data-slot="field-label"
                        :class="
                            cn(
                                'text-fb-foreground cursor-pointer text-sm leading-snug font-medium',
                                (disabled || readonly) && 'cursor-not-allowed opacity-60',
                            )
                        "
                    >
                        <span>{{ field.label }}</span>
                        <span v-if="required" aria-hidden="true" class="text-fb-danger ms-1 font-semibold">*</span>
                    </label>
                    <p v-if="description" :id="descriptionId" class="text-fb-muted text-xs leading-relaxed">
                        {{ description }}
                    </p>
                    <p
                        v-if="resolvedConsentText"
                        :id="consentTextId"
                        data-slot="checkbox-consent-text"
                        class="text-fb-foreground text-xs leading-relaxed"
                    >
                        {{ resolvedConsentText }}
                    </p>
                </div>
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
