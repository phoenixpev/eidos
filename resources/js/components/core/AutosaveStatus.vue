<script setup lang="ts">
import { computed } from 'vue';
import {
    useFormBuilderRegistry,
    useOptionalFormRuntime,
} from '../../composables/context';
import { cn } from '../../engine/cn';
import { DATA_SLOT } from '../../registry/constants';
import type { AutosaveStatusState } from '../../types';

const props = defineProps<{
    status?: AutosaveStatusState;
    savedAt?: string | null;
    error?: string | null;
}>();

const runtime = useOptionalFormRuntime();
const registry = useFormBuilderRegistry();

const currentStatus = computed<AutosaveStatusState>(
    () => props.status ?? runtime?.autosave.status.value ?? 'idle',
);

const currentSavedAt = computed<string | null>(
    () => props.savedAt ?? runtime?.autosave.savedAt.value ?? null,
);

const currentError = computed<string | null>(
    () => props.error ?? runtime?.autosave.error.value ?? null,
);

const loaderIcon = computed(() => registry.resolveIcon('loader-circle'));
const checkIcon = computed(() => registry.resolveIcon('check-circle'));
const alertIcon = computed(() => registry.resolveIcon('alert-circle'));

const label = computed<string>(() => {
    switch (currentStatus.value) {
        case 'saving':
            return 'Saving changes...';
        case 'saved':
            return 'All changes saved';
        case 'error':
            return currentError.value || 'Could not save changes';
        default:
            return '';
    }
});

const statusClasses = computed<string>(() =>
    cn(
        'inline-flex items-center gap-1.5 text-xs motion-safe:transition-colors print:hidden',
        currentStatus.value === 'error'
            ? 'text-fb-danger'
            : currentStatus.value === 'saved'
              ? 'text-fb-success'
              : 'text-fb-muted',
    ),
);
</script>

<template>
    <div
        :data-slot="DATA_SLOT.autosaveStatus"
        :data-state="currentStatus"
        role="status"
        aria-live="polite"
        :title="currentSavedAt ?? undefined"
        :class="statusClasses"
    >
        <template v-if="currentStatus === 'saving'">
            <component
                :is="loaderIcon"
                v-if="loaderIcon"
                class="size-3.5 motion-safe:animate-spin"
                aria-hidden="true"
            />
            <svg
                v-else
                class="size-3.5 motion-safe:animate-spin"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
                aria-hidden="true"
            >
                <circle cx="12" cy="12" r="9" class="opacity-25" />
                <path d="M21 12a9 9 0 0 0-9-9" stroke-linecap="round" />
            </svg>
            <span>{{ label }}</span>
        </template>

        <template v-else-if="currentStatus === 'saved'">
            <component
                :is="checkIcon"
                v-if="checkIcon"
                class="size-3.5"
                aria-hidden="true"
            />
            <svg
                v-else
                class="size-3.5"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
                aria-hidden="true"
            >
                <circle cx="12" cy="12" r="9" />
                <path d="m8.5 12 2.5 2.5 4.5-5" stroke-linecap="round" stroke-linejoin="round" />
            </svg>
            <span>{{ label }}</span>
        </template>

        <template v-else-if="currentStatus === 'error'">
            <component
                :is="alertIcon"
                v-if="alertIcon"
                class="size-3.5"
                aria-hidden="true"
            />
            <svg
                v-else
                class="size-3.5"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
                aria-hidden="true"
            >
                <circle cx="12" cy="12" r="9" />
                <path d="M12 8v4m0 4h.01" stroke-linecap="round" />
            </svg>
            <span>{{ label }}</span>
        </template>
    </div>
</template>
