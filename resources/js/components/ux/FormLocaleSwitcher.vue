<script setup lang="ts">
import {
    SelectContent,
    SelectIcon,
    SelectItem,
    SelectItemIndicator,
    SelectItemText,
    SelectPortal,
    SelectRoot,
    SelectTrigger,
    SelectValue,
    SelectViewport,
} from 'reka-ui';
import { computed, useId } from 'vue';
import type { LocaleOption } from '../../types/ux';

const {
    locale,
    available,
    label = 'Language',
    disabled = false,
    switching = false,
    announcement = '',
    teleportTo = undefined,
} = defineProps<{
    locale: string;
    available: LocaleOption[];
    label?: string;
    disabled?: boolean;
    switching?: boolean;
    announcement?: string;
    teleportTo?: string | HTMLElement;
}>();

const emit = defineEmits<{
    change: [locale: string];
}>();

const labelId = useId();
const valueId = useId();
const triggerId = useId();

const activeOption = computed<LocaleOption | null>(
    () => available.find((opt) => opt.code === locale) ?? null,
);

function handleUpdate(raw: unknown): void {
    if (typeof raw === 'string' && raw.length > 0 && raw !== locale) {
        emit('change', raw);
    }
}
</script>

<template>
    <div
        v-if="available.length > 1"
        data-slot="locale-switcher"
        class="inline-flex items-center gap-2 text-start"
    >
        <label :id="labelId" :for="triggerId" class="text-xs font-medium text-fb-muted">
            {{ label }}
        </label>

        <SelectRoot
            :model-value="locale"
            :disabled="disabled || switching"
            @update:model-value="handleUpdate"
        >
            <SelectTrigger
                :id="triggerId"
                :aria-labelledby="`${labelId} ${valueId}`"
                :aria-busy="switching ? 'true' : undefined"
                class="fb-touch-target inline-flex min-w-32 items-center justify-between gap-2 rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-3 py-1.5 text-sm text-fb-foreground hover:bg-fb-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring disabled:cursor-not-allowed disabled:opacity-60"
            >
                <SelectValue :id="valueId" :placeholder="label">
                    <span v-if="activeOption" :lang="activeOption.code">
                        {{ activeOption.endonym }}
                    </span>
                </SelectValue>
                <SelectIcon aria-hidden="true">
                    <svg
                        class="size-4 text-fb-muted"
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke="currentColor"
                        stroke-width="2"
                        stroke-linecap="round"
                        stroke-linejoin="round"
                    >
                        <path d="m6 9 6 6 6-6" />
                    </svg>
                </SelectIcon>
            </SelectTrigger>

            <SelectPortal :to="teleportTo">
                <SelectContent
                    position="popper"
                    :side-offset="4"
                    class="z-50 max-h-60 min-w-[var(--reka-select-trigger-width)] overflow-hidden rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface p-1 text-fb-foreground shadow-lg"
                >
                    <SelectViewport class="space-y-0.5">
                        <SelectItem
                            v-for="option in available"
                            :key="option.code"
                            :value="option.code"
                            class="relative flex cursor-pointer items-center justify-between gap-2 rounded-[var(--radius-fb-input)] px-3 py-1.5 text-sm outline-none select-none data-[highlighted]:bg-fb-surface-muted data-[state=checked]:font-semibold"
                        >
                            <SelectItemText>
                                <span :lang="option.code">{{ option.endonym }}</span>
                            </SelectItemText>
                            <SelectItemIndicator aria-hidden="true">
                                <svg
                                    class="size-4 text-fb-primary"
                                    viewBox="0 0 24 24"
                                    fill="none"
                                    stroke="currentColor"
                                    stroke-width="2.25"
                                    stroke-linecap="round"
                                    stroke-linejoin="round"
                                >
                                    <path d="M20 6 9 17l-5-5" />
                                </svg>
                            </SelectItemIndicator>
                        </SelectItem>
                    </SelectViewport>
                </SelectContent>
            </SelectPortal>
        </SelectRoot>

        <span role="status" aria-live="polite" aria-atomic="true" class="sr-only">
            {{ announcement }}
        </span>
    </div>
</template>
