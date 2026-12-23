<script setup lang="ts">
import { RadioGroupItem, RadioGroupRoot } from 'reka-ui';
import { computed } from 'vue';
import { useFormBuilderRegistry, useOptionalFormRuntime, useRepeaterRow } from '../../composables/context';
import { cn } from '../../engine/cn';
import type { FieldComponentProps, OptionItem } from '../../types';
import FieldWrapper from './shared/FieldWrapper.vue';

const props = defineProps<FieldComponentProps<string | number | null>>();

const emit = defineEmits<{
    'update:modelValue': [value: string | number | null];
    blur: [event: FocusEvent];
    focus: [event: FocusEvent];
}>();

const registry = useFormBuilderRegistry();
const runtime = useOptionalFormRuntime();
const rowScope = useRepeaterRow();

const effectiveFieldState = computed(() =>
    runtime ? runtime.getFieldState(props.field, rowScope.value) : null,
);

const options = computed<OptionItem[]>(
    () => effectiveFieldState.value?.options ?? props.field.options,
);

const fullWidth = computed(() => props.field.props.fullWidth === true);

const valueLookup = computed(() => {
    const map = new Map<string, string | number>();
    for (const opt of options.value) {
        map.set(String(opt.value), opt.value);
    }
    return map;
});

const radioModelValue = computed<string | undefined>(() => {
    if (props.modelValue === null || props.modelValue === undefined) {
        return undefined;
    }
    return String(props.modelValue);
});

function resolveOptionIcon(opt: OptionItem) {
    const raw = opt.meta?.icon;
    return typeof raw === 'string' ? registry.resolveIcon(raw) : null;
}

function handleUpdate(raw: unknown): void {
    if (raw === null || raw === undefined) {
        emit('update:modelValue', null);
        return;
    }
    const key = String(raw);
    emit('update:modelValue', valueLookup.value.get(key) ?? key);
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
        :use-fieldset="true"
        :hide-chrome="true"
    >
        <template #default="{ describedBy, invalid, required: ariaRequired }">
            <RadioGroupRoot
                :model-value="radioModelValue"
                :name="field.path"
                orientation="horizontal"
                :disabled="disabled || readonly"
                :required="required"
                :aria-describedby="describedBy"
                :aria-invalid="invalid"
                :aria-required="ariaRequired"
                data-slot="field-input"
                :class="
                    cn(
                        'bg-fb-surface-muted inline-flex flex-wrap gap-1 rounded-[var(--radius-fb-input)] border p-1',
                        fullWidth && 'flex w-full',
                        invalid
                            ? 'border-fb-danger'
                            : disabled || readonly
                              ? 'border-fb-border-subtle'
                              : 'border-fb-border',
                        (disabled || readonly) && 'cursor-not-allowed',
                    )
                "
                @update:model-value="handleUpdate"
            >
                <RadioGroupItem
                    v-for="opt in options"
                    :key="`${typeof opt.value}:${String(opt.value)}`"
                    :value="String(opt.value)"
                    :disabled="disabled || readonly || opt.disabled"
                    :class="
                        cn(
                            'fb-touch-target text-fb-muted data-[state=checked]:bg-fb-surface data-[state=checked]:text-fb-foreground hover:text-fb-foreground focus-visible:ring-fb-ring inline-flex cursor-pointer items-center justify-center gap-1.5 rounded-[calc(var(--radius-fb-input)-2px)] px-3 py-1.5 text-sm font-medium transition-colors motion-safe:duration-150 disabled:cursor-not-allowed disabled:opacity-50 data-[state=checked]:shadow-xs focus-visible:outline-none focus-visible:ring-2',
                            fullWidth && 'flex-1',
                        )
                    "
                    @blur="emit('blur', $event)"
                    @focus="emit('focus', $event)"
                >
                    <component
                        :is="resolveOptionIcon(opt)"
                        v-if="resolveOptionIcon(opt)"
                        aria-hidden="true"
                        class="size-4 shrink-0"
                    />
                    <span>{{ opt.label }}</span>
                </RadioGroupItem>
            </RadioGroupRoot>
        </template>
    </FieldWrapper>
</template>
