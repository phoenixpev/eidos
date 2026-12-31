<script setup lang="ts">
import { SwitchRoot, SwitchThumb } from 'reka-ui';
import { computed } from 'vue';
import { cn } from '../../engine/cn';
import type { FieldComponentProps } from '../../types';
import FieldWrapper from './shared/FieldWrapper.vue';

const props = defineProps<FieldComponentProps<boolean | null>>();

const emit = defineEmits<{
    'update:modelValue': [value: boolean];
    blur: [event: FocusEvent];
    focus: [event: FocusEvent];
}>();

const checked = computed(() => Boolean(props.modelValue));
const onLabel = computed<string | null>(() => {
    const raw = props.field.props.onLabel;
    return typeof raw === 'string' && raw.length > 0 ? raw : null;
});
const offLabel = computed<string | null>(() => {
    const raw = props.field.props.offLabel;
    return typeof raw === 'string' && raw.length > 0 ? raw : null;
});
const description = computed<string | null>(() => {
    const raw = props.field.props.description;
    return typeof raw === 'string' && raw.length > 0 ? raw : null;
});
const descriptionId = computed(() => `${props.id}-description`);

function mergeDescribedBy(base: string | undefined): string | undefined {
    const ids = [base, description.value ? descriptionId.value : undefined].filter(
        (item): item is string => Boolean(item),
    );
    return ids.length > 0 ? ids.join(' ') : undefined;
}

function handleUpdate(value: unknown): void {
    emit('update:modelValue', Boolean(value));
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
            <div class="fb-touch-target flex items-start gap-3">
                <SwitchRoot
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
                            'border-fb-border bg-fb-surface-muted data-[state=checked]:bg-fb-primary data-[state=checked]:border-fb-primary focus-visible:ring-fb-ring relative inline-flex h-6 w-11 shrink-0 cursor-pointer items-center rounded-full border p-0.5 transition-colors motion-safe:duration-150 disabled:cursor-not-allowed disabled:opacity-60 focus-visible:outline-none focus-visible:ring-2',
                            invalid && 'border-fb-danger focus-visible:ring-fb-danger',
                        )
                    "
                    @update:model-value="handleUpdate"
                    @blur="emit('blur', $event)"
                    @focus="emit('focus', $event)"
                >
                    <SwitchThumb
                        class="border-fb-border bg-fb-surface pointer-events-none block size-4 rounded-full border shadow-xs ring-0 transition-transform motion-safe:duration-150 data-[state=checked]:translate-x-5 data-[state=checked]:border-transparent rtl:data-[state=checked]:-translate-x-5 data-[state=unchecked]:translate-x-0"
                    />
                </SwitchRoot>

                <div class="flex min-w-0 flex-col gap-0.5 text-start">
                    <div class="flex items-center gap-2">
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
                        <span
                            v-if="onLabel || offLabel"
                            class="text-fb-muted text-xs"
                        >
                            {{ checked ? (onLabel ?? 'On') : (offLabel ?? 'Off') }}
                        </span>
                    </div>
                    <p v-if="description" :id="descriptionId" class="text-fb-muted text-xs leading-relaxed">
                        {{ description }}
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
