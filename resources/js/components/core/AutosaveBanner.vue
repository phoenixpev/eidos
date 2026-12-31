<script setup lang="ts">
import { computed } from 'vue';
import {
    useFormBuilderRegistry,
    useOptionalFormRuntime,
} from '../../composables/context';
import { cn } from '../../engine/cn';
import { formatDisplayDateTime } from '../../engine/dates';
import { ACTION_VARIANT_CLASSES } from '../../engine/theme';
import { DATA_SLOT } from '../../registry/constants';
import type { PendingAutosaveRestore } from '../../types';

const props = defineProps<{
    pending?: PendingAutosaveRestore | null;
}>();

const emit = defineEmits<{
    restore: [];
    discard: [];
}>();

const runtime = useOptionalFormRuntime();
const registry = useFormBuilderRegistry();

const isControlled = computed(() => props.pending !== undefined);

const activePending = computed<PendingAutosaveRestore | null>(() => {
    if (isControlled.value) {
        return props.pending ?? null;
    }
    return runtime?.autosave.pendingRestore.value ?? null;
});

const infoIcon = computed(() => registry.resolveIcon('info'));

const formattedSavedAt = computed<string>(() =>
    formatDisplayDateTime(activePending.value?.savedAt) ?? activePending.value?.savedAt ?? '',
);

const buttonBase =
    'inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-3 py-1.5 text-xs font-medium fb-touch-target motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2';

function handleRestore(): void {
    emit('restore');
    if (!isControlled.value) {
        runtime?.autosave.restore();
    }
}

function handleDiscard(): void {
    emit('discard');
    if (!isControlled.value) {
        void runtime?.autosave.discard();
    }
}
</script>

<template>
    <div
        v-if="activePending"
        :data-slot="DATA_SLOT.autosaveBanner"
        role="status"
        aria-live="polite"
        class="flex flex-col gap-3 rounded-[var(--radius-fb-card)] border border-fb-warning/40 bg-fb-surface-muted px-4 py-3 text-sm text-fb-foreground sm:flex-row sm:items-center sm:justify-between print:hidden"
    >
        <div class="flex items-start gap-2.5 text-start">
            <component
                :is="infoIcon"
                v-if="infoIcon"
                class="mt-0.5 size-4 shrink-0 text-fb-warning"
                aria-hidden="true"
            />
            <svg
                v-else
                class="mt-0.5 size-4 shrink-0 text-fb-warning"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
                aria-hidden="true"
            >
                <circle cx="12" cy="12" r="9" />
                <path d="M12 16v-4m0-4h.01" stroke-linecap="round" />
            </svg>
            <div class="space-y-0.5">
                <p class="font-medium">You have unsaved changes from an earlier session.</p>
                <p class="text-xs text-fb-muted">
                    Saved at
                    <time :datetime="activePending.savedAt" :title="formattedSavedAt">
                        {{ formattedSavedAt }}
                    </time>
                </p>
            </div>
        </div>

        <div class="flex shrink-0 items-center gap-2">
            <button
                type="button"
                :class="cn(buttonBase, ACTION_VARIANT_CLASSES.primary)"
                @click="handleRestore"
            >
                Restore
            </button>
            <button
                type="button"
                :class="cn(buttonBase, ACTION_VARIANT_CLASSES.outline)"
                @click="handleDiscard"
            >
                Discard
            </button>
        </div>
    </div>
</template>
