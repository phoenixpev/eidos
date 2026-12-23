<script setup lang="ts">
import { computed } from 'vue';
import { sanitizeSameOriginUrl } from '../../engine/urlSafety';
import type { ExportStatus } from '../../types/submissions';

const props = withDefaults(
    defineProps<{
        status: ExportStatus | null;
        announcement?: string;
        error?: string | null;
    }>(),
    {
        announcement: '',
        error: null,
    },
);

const emit = defineEmits<{
    dismiss: [];
}>();

const safeDownloadUrl = computed<string | null>(() => {
    const raw = props.status?.downloadUrl;
    if (!raw) {
        return null;
    }
    return sanitizeSameOriginUrl(raw);
});

const statusMessage = computed<string>(() => {
    if (props.error && !props.status) {
        return props.error;
    }
    if (!props.status) {
        return '';
    }
    switch (props.status.status) {
        case 'queued':
            return `Export queued (${props.status.format.toUpperCase()}). Preparing file…`;
        case 'running':
            return `Generating ${props.status.format.toUpperCase()} export…`;
        case 'completed':
            return props.status.rowCount !== null
                ? `Export ready (${props.status.rowCount} rows).`
                : 'Export ready.';
        case 'failed':
            return props.status.error ?? props.error ?? 'Export failed.';
        case 'expired':
            return 'This export has expired. Start a new export to download again.';
    }
});
</script>

<template>
    <div
        v-if="props.status || props.error"
        data-slot="export-status"
        :data-state="props.status?.status ?? 'error'"
        role="status"
        aria-live="polite"
        class="flex flex-wrap items-center justify-between gap-3 rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface-muted px-4 py-3 text-sm text-fb-foreground"
    >
        <span class="sr-only">{{ props.announcement || statusMessage }}</span>
        <div class="flex min-w-0 flex-1 items-center gap-2">
            <svg
                v-if="props.status?.status === 'queued' || props.status?.status === 'running'"
                class="size-4 shrink-0 text-fb-primary motion-safe:animate-spin"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
                aria-hidden="true"
            >
                <circle cx="12" cy="12" r="9" class="opacity-25" />
                <path d="M21 12a9 9 0 0 0-9-9" stroke-linecap="round" />
            </svg>
            <svg
                v-else-if="props.status?.status === 'completed'"
                class="size-4 shrink-0 text-fb-success"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
                aria-hidden="true"
            >
                <path d="M20 6 9 17l-5-5" stroke-linecap="round" stroke-linejoin="round" />
            </svg>
            <svg
                v-else
                class="size-4 shrink-0 text-fb-danger"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
                aria-hidden="true"
            >
                <circle cx="12" cy="12" r="9" />
                <path d="M12 8v4m0 4h.01" stroke-linecap="round" />
            </svg>
            <span class="truncate">{{ statusMessage }}</span>
        </div>

        <div class="flex items-center gap-2">
            <a
                v-if="props.status?.status === 'completed' && safeDownloadUrl"
                :href="safeDownloadUrl"
                class="inline-flex items-center justify-center rounded-[var(--radius-fb-input)] bg-fb-primary px-3 py-1.5 text-xs font-medium text-fb-primary-foreground fb-touch-target hover:opacity-90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
            >
                Download {{ props.status.format.toUpperCase() }}
            </a>
            <button
                type="button"
                aria-label="Dismiss export status"
                class="inline-flex items-center justify-center rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-2.5 py-1.5 text-xs font-medium text-fb-foreground fb-touch-target hover:bg-fb-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                @click="emit('dismiss')"
            >
                Dismiss
            </button>
        </div>
    </div>
</template>
