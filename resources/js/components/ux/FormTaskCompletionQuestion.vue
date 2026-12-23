<script setup lang="ts">
import { RadioGroupIndicator, RadioGroupItem, RadioGroupRoot } from 'reka-ui';
import { computed, useId } from 'vue';
import { cn } from '../../engine/cn';

const {
    modelValue = null,
    legend = 'Have you completed this section?',
    yesLabel = "Yes, I've completed this section",
    noLabel = "No, I'll come back later",
    disabled = false,
} = defineProps<{
    modelValue?: boolean | null;
    legend?: string;
    yesLabel?: string;
    noLabel?: string;
    disabled?: boolean;
}>();

const emit = defineEmits<{
    'update:modelValue': [value: boolean];
}>();

const groupId = useId();
const yesId = `${groupId}-yes`;
const noId = `${groupId}-no`;

const selectedValue = computed<string | undefined>(() => {
    if (modelValue === true) {
        return 'yes';
    }
    if (modelValue === false) {
        return 'no';
    }
    return undefined;
});

function handleUpdate(raw: unknown): void {
    if (raw === 'yes') {
        emit('update:modelValue', true);
    } else if (raw === 'no') {
        emit('update:modelValue', false);
    }
}
</script>

<template>
    <fieldset
        data-slot="task-completion-question"
        class="space-y-3 rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-4 text-start"
    >
        <legend class="px-1 text-sm font-semibold text-fb-foreground">
            {{ legend }}
        </legend>

        <RadioGroupRoot
            :model-value="selectedValue"
            :disabled="disabled"
            orientation="vertical"
            class="flex flex-col gap-2"
            @update:model-value="handleUpdate"
        >
            <label
                :for="yesId"
                :class="
                    cn(
                        'fb-touch-target flex cursor-pointer items-center gap-2.5 rounded-[var(--radius-fb-input)] border border-fb-border-subtle px-3 py-2 text-sm text-fb-foreground hover:bg-fb-surface-muted/60',
                        selectedValue === 'yes' && 'border-fb-primary bg-fb-primary/5',
                        disabled && 'cursor-not-allowed opacity-60',
                    )
                "
            >
                <RadioGroupItem
                    :id="yesId"
                    value="yes"
                    class="inline-flex size-4 shrink-0 items-center justify-center rounded-full border border-fb-border bg-fb-surface focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring data-[state=checked]:border-fb-primary"
                >
                    <RadioGroupIndicator class="block size-2 rounded-full bg-fb-primary" />
                </RadioGroupItem>
                <span>{{ yesLabel }}</span>
            </label>

            <label
                :for="noId"
                :class="
                    cn(
                        'fb-touch-target flex cursor-pointer items-center gap-2.5 rounded-[var(--radius-fb-input)] border border-fb-border-subtle px-3 py-2 text-sm text-fb-foreground hover:bg-fb-surface-muted/60',
                        selectedValue === 'no' && 'border-fb-primary bg-fb-primary/5',
                        disabled && 'cursor-not-allowed opacity-60',
                    )
                "
            >
                <RadioGroupItem
                    :id="noId"
                    value="no"
                    class="inline-flex size-4 shrink-0 items-center justify-center rounded-full border border-fb-border bg-fb-surface focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring data-[state=checked]:border-fb-primary"
                >
                    <RadioGroupIndicator class="block size-2 rounded-full bg-fb-primary" />
                </RadioGroupItem>
                <span>{{ noLabel }}</span>
            </label>
        </RadioGroupRoot>
    </fieldset>
</template>
