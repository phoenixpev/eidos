<script lang="ts">
import type { UploadItemState } from '../../../composables/useUploadStatus';

export type FormUploadScanDisplayState = UploadItemState | 'clean';

export interface FormUploadScanStatusProps {
    state: FormUploadScanDisplayState;
    fileName?: string;
    message?: string | null;
    retrying?: boolean;
    disabled?: boolean;
    showRetry?: boolean;
    showRemove?: boolean;
}

interface StatusPresentation {
    containerClass: string;
    iconClass: string;
    defaultMessage: string;
    showSpinner: boolean;
    showRetry: boolean;
    showRemove: boolean;
}

const STATUS_PRESENTATION: Record<UploadItemState, StatusPresentation> = {
    queued: {
        containerClass: 'border-fb-border-subtle bg-fb-surface-muted/60 text-fb-foreground',
        iconClass: 'text-fb-muted',
        defaultMessage: 'Queued for upload…',
        showSpinner: false,
        showRetry: false,
        showRemove: false,
    },
    uploading: {
        containerClass: 'border-fb-border-subtle bg-fb-surface-muted/60 text-fb-foreground',
        iconClass: 'text-fb-primary',
        defaultMessage: 'Uploading…',
        showSpinner: true,
        showRetry: false,
        showRemove: false,
    },
    paused: {
        containerClass: 'border-fb-border-subtle bg-fb-surface-muted/60 text-fb-foreground',
        iconClass: 'text-fb-muted',
        defaultMessage: 'Upload paused.',
        showSpinner: false,
        showRetry: false,
        showRemove: false,
    },
    processing: {
        containerClass: 'border-fb-border-subtle bg-fb-surface-muted/60 text-fb-foreground',
        iconClass: 'text-fb-primary',
        defaultMessage: 'Processing…',
        showSpinner: true,
        showRetry: false,
        showRemove: false,
    },
    scanning: {
        containerClass: 'border-fb-primary/40 bg-fb-primary/10 text-fb-foreground',
        iconClass: 'text-fb-primary',
        defaultMessage: 'Checking for viruses…',
        showSpinner: true,
        showRetry: false,
        showRemove: false,
    },
    ready: {
        containerClass: 'border-fb-success/60 bg-fb-success/10 text-fb-foreground',
        iconClass: 'text-fb-success',
        defaultMessage: 'Ready',
        showSpinner: false,
        showRetry: false,
        showRemove: false,
    },
    infected: {
        containerClass: 'border-fb-danger/80 bg-fb-danger/10 text-fb-foreground',
        iconClass: 'text-fb-danger',
        defaultMessage: 'This file was blocked because a threat was detected.',
        showSpinner: false,
        showRetry: false,
        showRemove: true,
    },
    scan_failed: {
        containerClass: 'border-fb-warning/80 bg-fb-warning/10 text-fb-foreground',
        iconClass: 'text-fb-warning',
        defaultMessage: 'Could not complete the security check. Please retry.',
        showSpinner: false,
        showRetry: true,
        showRemove: true,
    },
    rejected: {
        containerClass: 'border-fb-danger/70 bg-fb-danger/10 text-fb-foreground',
        iconClass: 'text-fb-danger',
        defaultMessage: 'This file was rejected.',
        showSpinner: false,
        showRetry: false,
        showRemove: true,
    },
    error: {
        containerClass: 'border-fb-danger/70 bg-fb-danger/10 text-fb-foreground',
        iconClass: 'text-fb-danger',
        defaultMessage: 'Upload failed. Please remove this file and try again.',
        showSpinner: false,
        showRetry: false,
        showRemove: true,
    },
};
</script>

<script setup lang="ts">
import { computed, nextTick, useTemplateRef, watch } from 'vue';
import { cn } from '../../../engine/cn';

const props = withDefaults(defineProps<FormUploadScanStatusProps>(), {
    fileName: undefined,
    message: null,
    retrying: false,
    disabled: false,
    showRetry: true,
    showRemove: true,
});

const emit = defineEmits<{
    retry: [];
    remove: [];
}>();

const rootEl = useTemplateRef<HTMLElement>('rootEl');
let awaitingScanningFocus = false;

const normalizedState = computed<UploadItemState>(() =>
    props.state === 'clean' ? 'ready' : props.state,
);

const presentation = computed<StatusPresentation>(
    () => STATUS_PRESENTATION[normalizedState.value],
);

const isInfected = computed<boolean>(() => normalizedState.value === 'infected');

const trimmedFileName = computed<string>(() => props.fileName?.trim() ?? '');

const statusText = computed<string>(() => {
    const custom = props.message?.trim();
    return custom && custom.length > 0 ? custom : presentation.value.defaultMessage;
});

const canRetry = computed<boolean>(
    () => props.showRetry && presentation.value.showRetry && !props.disabled,
);

const canRemove = computed<boolean>(
    () => props.showRemove && presentation.value.showRemove && !props.disabled,
);

const retryLabel = computed<string>(() => (props.retrying ? 'Retrying…' : 'Retry check'));

const retryAriaLabel = computed<string>(() => {
    if (!trimmedFileName.value) {
        return retryLabel.value;
    }
    return props.retrying
        ? `Retrying check for ${trimmedFileName.value}`
        : `Retry check for ${trimmedFileName.value}`;
});

const removeAriaLabel = computed<string>(() =>
    trimmedFileName.value ? `Remove ${trimmedFileName.value}` : 'Remove file',
);

function focusParentUploadItem(): void {
    const parent = rootEl.value?.closest<HTMLElement>('[data-slot="upload-item"]');
    if (!parent) {
        return;
    }
    if (!parent.hasAttribute('tabindex')) {
        parent.setAttribute('tabindex', '-1');
    }
    parent.focus();
}

watch(normalizedState, (next, prev) => {
    if (prev === 'scan_failed' && next !== 'scan_failed') {
        const active = typeof document !== 'undefined' ? document.activeElement : null;
        const focusedInside =
            active instanceof Node && Boolean(rootEl.value?.contains(active));
        const focusLost =
            typeof document !== 'undefined' &&
            (!active || active === document.body || active === document.documentElement);
        const shouldFocus = focusedInside || (awaitingScanningFocus && focusLost);
        awaitingScanningFocus = false;
        if (shouldFocus) {
            void nextTick(focusParentUploadItem);
        }
        return;
    }
    if (next !== 'scan_failed' && next !== 'scanning') {
        awaitingScanningFocus = false;
    }
});

watch(
    () => props.retrying,
    (retrying, prevRetrying) => {
        if (prevRetrying && !retrying && normalizedState.value === 'scan_failed') {
            awaitingScanningFocus = false;
        }
    },
);

watch(
    () => props.showRetry,
    (showRetry, prevShowRetry) => {
        if (prevShowRetry && !showRetry && canRemove.value) {
            const focusedInsideRetry =
                typeof document !== 'undefined' &&
                document.activeElement instanceof Element &&
                document.activeElement.getAttribute('data-action') === 'retry-scan' &&
                Boolean(rootEl.value?.contains(document.activeElement));
            if (focusedInsideRetry) {
                void nextTick(() => {
                    rootEl.value?.querySelector<HTMLElement>('[data-action="remove-upload"]')?.focus();
                });
            }
        }
    },
);

function handleRetry(): void {
    if (props.disabled || props.retrying || !props.showRetry || normalizedState.value !== 'scan_failed') {
        return;
    }
    awaitingScanningFocus = true;
    emit('retry');
}

function handleRemove(): void {
    if (props.disabled || !props.showRemove || !presentation.value.showRemove) {
        return;
    }
    emit('remove');
}
</script>

<template>
    <div
        ref="rootEl"
        data-slot="upload-scan-status"
        :data-state="normalizedState"
        :class="
            cn(
                'flex flex-wrap items-center justify-between gap-2 rounded-[var(--radius-fb-input)] border px-2.5 py-1.5 text-start text-xs',
                presentation.containerClass,
            )
        "
    >
        <div
            v-if="isInfected"
            role="alert"
            aria-live="assertive"
            aria-atomic="true"
            class="flex min-w-0 flex-1 items-center gap-1.5"
        >
            <svg
                aria-hidden="true"
                :class="cn('size-4 shrink-0', presentation.iconClass)"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
                stroke-linecap="round"
                stroke-linejoin="round"
            >
                <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10" />
                <path d="M12 8v4" />
                <path d="M12 16h.01" />
            </svg>
            <span class="min-w-0 break-words font-medium">
                <span v-if="trimmedFileName" class="sr-only">{{ trimmedFileName }}: </span>
                {{ statusText }}
            </span>
        </div>

        <div
            v-else
            role="status"
            aria-live="polite"
            aria-atomic="true"
            class="flex min-w-0 flex-1 items-center gap-1.5"
        >
            <svg
                v-if="presentation.showSpinner"
                aria-hidden="true"
                :class="cn('size-4 shrink-0 motion-safe:animate-spin', presentation.iconClass)"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
                stroke-linecap="round"
            >
                <path d="M21 12a9 9 0 1 1-6.219-8.56" />
            </svg>
            <svg
                v-else-if="normalizedState === 'ready'"
                aria-hidden="true"
                :class="cn('size-4 shrink-0', presentation.iconClass)"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
                stroke-linecap="round"
                stroke-linejoin="round"
            >
                <circle cx="12" cy="12" r="9" />
                <path d="m8.5 12 2.5 2.5 4.5-5" />
            </svg>
            <svg
                v-else-if="normalizedState === 'scan_failed' || normalizedState === 'error'"
                aria-hidden="true"
                :class="cn('size-4 shrink-0', presentation.iconClass)"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
                stroke-linecap="round"
                stroke-linejoin="round"
            >
                <path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z" />
                <path d="M12 9v4" />
                <path d="M12 17h.01" />
            </svg>
            <svg
                v-else-if="normalizedState === 'rejected'"
                aria-hidden="true"
                :class="cn('size-4 shrink-0', presentation.iconClass)"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
                stroke-linecap="round"
                stroke-linejoin="round"
            >
                <circle cx="12" cy="12" r="9" />
                <path d="m15 9-6 6" />
                <path d="m9 9 6 6" />
            </svg>
            <svg
                v-else-if="normalizedState === 'paused'"
                aria-hidden="true"
                :class="cn('size-4 shrink-0', presentation.iconClass)"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
                stroke-linecap="round"
                stroke-linejoin="round"
            >
                <rect x="6" y="4" width="4" height="16" rx="1" />
                <rect x="14" y="4" width="4" height="16" rx="1" />
            </svg>
            <svg
                v-else
                aria-hidden="true"
                :class="cn('size-4 shrink-0', presentation.iconClass)"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
                stroke-linecap="round"
                stroke-linejoin="round"
            >
                <circle cx="12" cy="12" r="9" />
                <polyline points="12 7 12 12 15 15" />
            </svg>

            <span class="min-w-0 break-words font-medium">
                <span v-if="trimmedFileName" class="sr-only">{{ trimmedFileName }}: </span>
                {{ statusText }}
            </span>
        </div>

        <div v-if="canRetry || canRemove" class="flex max-w-full flex-wrap items-center gap-1.5">
            <button
                v-if="canRetry"
                type="button"
                data-action="retry-scan"
                :aria-disabled="props.retrying ? 'true' : undefined"
                :aria-busy="props.retrying ? 'true' : undefined"
                :aria-label="retryAriaLabel"
                class="fb-touch-target inline-flex cursor-pointer items-center justify-center gap-1 rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-2.5 py-1 text-xs font-medium text-fb-foreground transition-colors hover:bg-fb-surface-muted aria-disabled:cursor-not-allowed aria-disabled:opacity-60 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                @click="handleRetry"
            >
                <svg
                    v-if="props.retrying"
                    aria-hidden="true"
                    class="size-3.5 shrink-0 text-fb-primary motion-safe:animate-spin"
                    viewBox="0 0 24 24"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="2"
                    stroke-linecap="round"
                >
                    <path d="M21 12a9 9 0 1 1-6.219-8.56" />
                </svg>
                <span>{{ retryLabel }}</span>
            </button>

            <button
                v-if="canRemove"
                type="button"
                data-action="remove-upload"
                :aria-label="removeAriaLabel"
                class="fb-touch-target inline-flex cursor-pointer items-center justify-center rounded-[var(--radius-fb-input)] border border-fb-danger/80 bg-fb-surface px-2.5 py-1 text-xs font-medium text-fb-foreground transition-colors hover:bg-fb-danger/10 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-danger"
                @click="handleRemove"
            >
                Remove
            </button>
        </div>
    </div>
</template>
