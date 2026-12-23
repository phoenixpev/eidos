<script lang="ts">
import type {
    DeferredSubmissionStatus,
    FormReceiptPayload,
    ReceiptActionItem,
    ReceiptEmailMeta,
    ReceiptSummaryItem,
} from '../../types';

export type {
    DeferredSubmissionStatus,
    FormReceiptPayload,
    ReceiptActionItem,
    ReceiptSummaryItem,
};

interface DeferredSubmissionStatusResponse {
    id?: string;
    status?: unknown;
    scheduledFor?: string | null;
    attempts?: number;
    completedAt?: string | null;
    failedAt?: string | null;
    result?: {
        message?: string | null;
        receipt?: Partial<FormReceiptPayload> | null;
        redirect?: string | null;
    } | null;
    error?: string | null;
}

const POLL_DELAYS_MS = [2000, 3000, 5000, 10_000] as const;
const MAX_POLLS = 60;
const VALID_STATUSES = new Set<string>([
    'queued',
    'scheduled',
    'processing',
    'completed',
    'failed',
    'cancelled',
]);

function isDeferredStatus(value: unknown): value is DeferredSubmissionStatus {
    return typeof value === 'string' && VALID_STATUSES.has(value);
}

function isPollableStatus(status: DeferredSubmissionStatus): boolean {
    return status === 'queued' || status === 'processing';
}
</script>

<script setup lang="ts">
import {
    computed,
    onBeforeUnmount,
    onMounted,
    shallowRef,
    useId,
    useTemplateRef,
    watch,
} from 'vue';
import { useFormBuilderRegistry } from '../../composables/context';
import { cn } from '../../engine/cn';
import { FormHttpError, formFetch, isAbortError, isSafeActionUrl } from '../../engine/http';
import { ACTION_VARIANT_CLASSES } from '../../engine/theme';
import { sanitizeSameOriginUrl } from '../../engine/urlSafety';
import FormReferenceDisplay from './FormReferenceDisplay.vue';

const props = defineProps<{
    receipt: FormReceiptPayload;
    contextToken?: string;
}>();

const emit = defineEmits<{
    'new-submission': [];
    'status-change': [status: DeferredSubmissionStatus];
}>();

const registry = useFormBuilderRegistry();
const headingRef = useTemplateRef<HTMLHeadingElement>('heading');
const headingId = useId();

const polledStatus = shallowRef<DeferredSubmissionStatus | null>(null);
const polledPatch = shallowRef<Partial<FormReceiptPayload> | null>(null);
const polledError = shallowRef<string | null>(null);
const pollingTimedOut = shallowRef<boolean>(false);

let pollTimer: ReturnType<typeof setTimeout> | null = null;
let activeAbort: AbortController | null = null;
let pollCount = 0;
let nextPollDueAt = 0;
let disposed = false;
let lastEmittedStatus: DeferredSubmissionStatus | null = null;

const effectiveStatus = computed<DeferredSubmissionStatus>(
    () => polledStatus.value ?? props.receipt.status ?? 'completed',
);

const effectiveTitle = computed<string>(
    () => polledPatch.value?.title ?? props.receipt.title,
);

const effectiveMessage = computed<string | null>(
    () => polledPatch.value?.message ?? props.receipt.message ?? null,
);

const effectiveReference = computed<string | null>(
    () => polledPatch.value?.reference ?? props.receipt.reference ?? null,
);

const effectiveReceiptEmail = computed<ReceiptEmailMeta | null>(
    () => polledPatch.value?.receiptEmail ?? props.receipt.receiptEmail ?? null,
);

const effectiveEmailedTo = computed<string | null>(() => {
    const raw = effectiveReceiptEmail.value?.emailedTo;
    return typeof raw === 'string' && raw.trim().length > 0 ? raw.trim() : null;
});

const effectiveSubmittedAt = computed<string | null>(
    () => polledPatch.value?.submittedAt ?? props.receipt.submittedAt ?? null,
);

const effectiveScheduledFor = computed<string | null>(
    () => polledPatch.value?.scheduledFor ?? props.receipt.scheduledFor ?? null,
);

const effectiveSummary = computed<ReceiptSummaryItem[]>(() => {
    const items = polledPatch.value?.summary ?? props.receipt.summary ?? [];
    return items.filter(
        (item) => typeof item.label === 'string' && typeof item.value === 'string',
    );
});

const safeActions = computed<ReceiptActionItem[]>(() => {
    const raw = polledPatch.value?.actions ?? props.receipt.actions ?? [];
    return raw.filter(
        (action) =>
            typeof action.label === 'string' &&
            action.label.trim().length > 0 &&
            isSafeActionUrl(action.url),
    );
});

const showPrintButton = computed<boolean>(
    () => (polledPatch.value?.printable ?? props.receipt.printable) !== false,
);

const showNewSubmissionButton = computed<boolean>(
    () => (polledPatch.value?.allowNewSubmission ?? props.receipt.allowNewSubmission) !== false,
);

const statusLabel = computed<string>(() => {
    switch (effectiveStatus.value) {
        case 'queued':
            return 'Queued for processing';
        case 'processing':
            return 'Processing submission';
        case 'scheduled':
            return 'Scheduled for submission';
        case 'failed':
            return 'Submission failed';
        case 'cancelled':
            return 'Submission cancelled';
        default:
            return 'Submission received';
    }
});

const iconColorClass = computed<string>(() => {
    switch (effectiveStatus.value) {
        case 'completed':
            return 'text-fb-success';
        case 'failed':
            return 'text-fb-danger';
        case 'scheduled':
            return 'text-fb-warning';
        case 'queued':
        case 'processing':
            return 'text-fb-primary';
        default:
            return 'text-fb-muted';
    }
});

const containerBorderClass = computed<string>(() => {
    switch (effectiveStatus.value) {
        case 'failed':
            return 'border-fb-danger/40';
        case 'scheduled':
            return 'border-fb-warning/40';
        case 'completed':
            return 'border-fb-success/40';
        default:
            return 'border-fb-border';
    }
});

const checkIcon = computed(() => registry.resolveIcon('check-circle'));
const loaderIcon = computed(() => registry.resolveIcon('loader-circle'));
const clockIcon = computed(() => registry.resolveIcon('clock'));
const errorIcon = computed(() => registry.resolveIcon('x-circle'));
const alertIcon = computed(() => registry.resolveIcon('alert-circle'));
const externalLinkIcon = computed(() => registry.resolveIcon('external-link'));

const buttonBase =
    'inline-flex items-center justify-center gap-1.5 rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium fb-touch-target motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2';

function getActionClasses(variant?: ReceiptActionItem['variant']): string {
    return cn(buttonBase, ACTION_VARIANT_CLASSES[variant ?? 'outline']);
}

function getPollDelayMs(attemptIndex: number): number {
    const idx = Math.min(attemptIndex, POLL_DELAYS_MS.length - 1);
    return POLL_DELAYS_MS[idx] ?? 10_000;
}

function clearPollTimer(): void {
    if (pollTimer !== null) {
        clearTimeout(pollTimer);
        pollTimer = null;
    }
}

function abortActivePoll(): void {
    if (activeAbort) {
        activeAbort.abort();
        activeAbort = null;
    }
}

function stopPolling(): void {
    clearPollTimer();
    abortActivePoll();
}

function getSafeStatusEndpoint(): string | null {
    return sanitizeSameOriginUrl(props.receipt.statusEndpoint);
}

function emitStatusIfChanged(next: DeferredSubmissionStatus): void {
    if (next !== lastEmittedStatus) {
        lastEmittedStatus = next;
        emit('status-change', next);
    }
}

function sanitizeReceiptPatch(
    raw: Partial<FormReceiptPayload> | null | undefined,
    fallbackMessage?: string | null,
    completedAt?: string | null,
    scheduledFor?: string | null,
): Partial<FormReceiptPayload> {
    const patch: Partial<FormReceiptPayload> = {};
    if (raw && typeof raw === 'object') {
        if (typeof raw.title === 'string' && raw.title.length > 0) {
            patch.title = raw.title;
        }
        if (typeof raw.message === 'string' || raw.message === null) {
            patch.message = raw.message;
        }
        if (typeof raw.reference === 'string' || raw.reference === null) {
            patch.reference = raw.reference;
        }
        if (typeof raw.submittedAt === 'string' || raw.submittedAt === null) {
            patch.submittedAt = raw.submittedAt;
        }
        if (typeof raw.scheduledFor === 'string' || raw.scheduledFor === null) {
            patch.scheduledFor = raw.scheduledFor;
        }
        if (Array.isArray(raw.summary)) {
            patch.summary = raw.summary;
        }
        if (Array.isArray(raw.actions)) {
            patch.actions = raw.actions;
        }
        if (typeof raw.allowNewSubmission === 'boolean') {
            patch.allowNewSubmission = raw.allowNewSubmission;
        }
        if (typeof raw.printable === 'boolean') {
            patch.printable = raw.printable;
        }
        if (
            raw.receiptEmail &&
            typeof raw.receiptEmail === 'object' &&
            typeof raw.receiptEmail.reference === 'string'
        ) {
            patch.receiptEmail = {
                reference: raw.receiptEmail.reference,
                emailedTo:
                    typeof raw.receiptEmail.emailedTo === 'string'
                        ? raw.receiptEmail.emailedTo
                        : null,
                pdfAvailable: raw.receiptEmail.pdfAvailable === true,
            };
        } else if (raw.receiptEmail === null) {
            patch.receiptEmail = null;
        }
    }
    if (patch.message === undefined && typeof fallbackMessage === 'string') {
        patch.message = fallbackMessage;
    }
    if (patch.submittedAt === undefined && typeof completedAt === 'string') {
        patch.submittedAt = completedAt;
    }
    if (patch.scheduledFor === undefined && typeof scheduledFor === 'string') {
        patch.scheduledFor = scheduledFor;
    }
    return patch;
}

function scheduleNextPoll(delayOverrideMs?: number): void {
    clearPollTimer();

    if (disposed) {
        return;
    }
    if (typeof document !== 'undefined' && document.hidden) {
        return;
    }
    const endpoint = getSafeStatusEndpoint();
    if (!endpoint || !isPollableStatus(effectiveStatus.value)) {
        return;
    }
    if (pollCount >= MAX_POLLS) {
        pollingTimedOut.value = true;
        return;
    }

    const delay = delayOverrideMs ?? getPollDelayMs(pollCount);
    nextPollDueAt = Date.now() + delay;
    pollTimer = setTimeout(() => {
        pollTimer = null;
        void runPoll(endpoint);
    }, delay);
}

async function runPoll(endpoint: string): Promise<void> {
    if (disposed || (typeof document !== 'undefined' && document.hidden)) {
        return;
    }
    if (!isPollableStatus(effectiveStatus.value) || pollCount >= MAX_POLLS) {
        if (pollCount >= MAX_POLLS && isPollableStatus(effectiveStatus.value)) {
            pollingTimedOut.value = true;
        }
        return;
    }

    abortActivePoll();
    const controller = new AbortController();
    activeAbort = controller;
    pollCount += 1;

    try {
        const response = await formFetch<DeferredSubmissionStatusResponse | undefined>(endpoint, {
            method: 'GET',
            contextToken: props.contextToken,
            signal: controller.signal,
        });

        if (disposed || controller.signal.aborted || !response) {
            return;
        }

        if (isDeferredStatus(response.status)) {
            const patch = sanitizeReceiptPatch(
                response.result?.receipt,
                response.result?.message,
                response.completedAt,
                response.scheduledFor,
            );
            if (Object.keys(patch).length > 0) {
                polledPatch.value = { ...(polledPatch.value ?? {}), ...patch };
            }

            if (response.status === 'failed') {
                polledError.value =
                    typeof response.error === 'string' && response.error.trim().length > 0
                        ? response.error
                        : 'Your submission could not be processed. Please try again.';
            } else {
                polledError.value = null;
            }

            polledStatus.value = response.status;
            emitStatusIfChanged(response.status);

            if (!isPollableStatus(response.status)) {
                stopPolling();
                return;
            }
        }
    } catch (error) {
        if (disposed || isAbortError(error)) {
            return;
        }
        if (
            error instanceof FormHttpError &&
            (error.status === 401 || error.status === 403 || error.status === 404)
        ) {
            polledError.value = error.message || 'Unable to check submission status.';
            stopPolling();
            return;
        }
    } finally {
        if (activeAbort === controller) {
            activeAbort = null;
        }
    }

    if (!disposed && isPollableStatus(effectiveStatus.value)) {
        if (pollCount >= MAX_POLLS) {
            pollingTimedOut.value = true;
            return;
        }
        scheduleNextPoll();
    }
}

function handleVisibilityChange(): void {
    if (disposed || typeof document === 'undefined') {
        return;
    }
    if (document.hidden) {
        stopPolling();
        return;
    }
    if (getSafeStatusEndpoint() && isPollableStatus(effectiveStatus.value)) {
        const remainingMs = Math.max(0, nextPollDueAt - Date.now());
        scheduleNextPoll(remainingMs);
    }
}

function handlePrint(): void {
    if (typeof window !== 'undefined' && typeof window.print === 'function') {
        window.print();
    }
}

function handleNewSubmission(): void {
    emit('new-submission');
}

watch(
    () =>
        [
            props.receipt.statusEndpoint,
            props.receipt.submissionId,
            props.receipt.status,
        ] as const,
    () => {
        stopPolling();
        polledStatus.value = null;
        polledPatch.value = null;
        polledError.value = null;
        pollingTimedOut.value = false;
        pollCount = 0;
        nextPollDueAt = 0;
        lastEmittedStatus = props.receipt.status ?? 'completed';
        if (typeof window !== 'undefined') {
            scheduleNextPoll();
        }
    },
);

onMounted(() => {
    lastEmittedStatus = props.receipt.status ?? 'completed';
    headingRef.value?.focus();
    if (typeof document !== 'undefined') {
        document.addEventListener('visibilitychange', handleVisibilityChange);
    }
    scheduleNextPoll();
});

onBeforeUnmount(() => {
    disposed = true;
    stopPolling();
    if (typeof document !== 'undefined') {
        document.removeEventListener('visibilitychange', handleVisibilityChange);
    }
});
</script>

<template>
    <div
        data-slot="receipt-view"
        :data-state="effectiveStatus"
        role="region"
        aria-live="polite"
        :aria-labelledby="headingId"
        :class="
            cn(
                'space-y-5 rounded-[var(--radius-fb-card)] border bg-fb-surface p-6 text-start text-fb-foreground shadow-xs',
                containerBorderClass,
            )
        "
    >
        <div class="flex items-start gap-3">
            <span :class="cn('mt-0.5 shrink-0', iconColorClass)">
                <template v-if="effectiveStatus === 'completed'">
                    <component :is="checkIcon" v-if="checkIcon" class="size-6" aria-hidden="true" />
                    <svg
                        v-else
                        class="size-6"
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke="currentColor"
                        stroke-width="2"
                        aria-hidden="true"
                    >
                        <circle cx="12" cy="12" r="9" />
                        <path
                            d="m8.5 12 2.5 2.5 4.5-5"
                            stroke-linecap="round"
                            stroke-linejoin="round"
                        />
                    </svg>
                </template>
                <template v-else-if="effectiveStatus === 'queued' || effectiveStatus === 'processing'">
                    <component
                        :is="loaderIcon"
                        v-if="loaderIcon"
                        class="size-6 motion-safe:animate-spin"
                        aria-hidden="true"
                    />
                    <svg
                        v-else
                        class="size-6 motion-safe:animate-spin"
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke="currentColor"
                        stroke-width="2"
                        aria-hidden="true"
                    >
                        <circle cx="12" cy="12" r="9" class="opacity-25" />
                        <path d="M21 12a9 9 0 0 0-9-9" stroke-linecap="round" />
                    </svg>
                </template>
                <template v-else-if="effectiveStatus === 'scheduled'">
                    <component :is="clockIcon" v-if="clockIcon" class="size-6" aria-hidden="true" />
                    <svg
                        v-else
                        class="size-6"
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke="currentColor"
                        stroke-width="2"
                        aria-hidden="true"
                    >
                        <circle cx="12" cy="12" r="9" />
                        <path d="M12 7v5l3 2" stroke-linecap="round" stroke-linejoin="round" />
                    </svg>
                </template>
                <template v-else-if="effectiveStatus === 'failed'">
                    <component :is="errorIcon" v-if="errorIcon" class="size-6" aria-hidden="true" />
                    <svg
                        v-else
                        class="size-6"
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke="currentColor"
                        stroke-width="2"
                        aria-hidden="true"
                    >
                        <circle cx="12" cy="12" r="9" />
                        <path d="m15 9-6 6m0-6 6 6" stroke-linecap="round" />
                    </svg>
                </template>
                <template v-else>
                    <component :is="alertIcon" v-if="alertIcon" class="size-6" aria-hidden="true" />
                    <svg
                        v-else
                        class="size-6"
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke="currentColor"
                        stroke-width="2"
                        aria-hidden="true"
                    >
                        <circle cx="12" cy="12" r="9" />
                        <path d="M12 8v4m0 4h.01" stroke-linecap="round" />
                    </svg>
                </template>
            </span>

            <div class="min-w-0 flex-1 space-y-1">
                <p :class="cn('text-xs font-medium uppercase tracking-wide', iconColorClass)">
                    {{ statusLabel }}
                </p>
                <h2
                    :id="headingId"
                    ref="heading"
                    tabindex="-1"
                    class="text-lg font-semibold text-fb-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                >
                    {{ effectiveTitle }}
                </h2>
                <p v-if="effectiveMessage" class="text-sm text-fb-muted">
                    {{ effectiveMessage }}
                </p>
            </div>
        </div>

        <div
            v-if="polledError"
            role="alert"
            class="rounded-[var(--radius-fb-input)] border border-fb-danger/40 bg-fb-danger/5 px-4 py-3 text-sm text-fb-danger"
        >
            {{ polledError }}
        </div>

        <p
            v-if="pollingTimedOut && (effectiveStatus === 'queued' || effectiveStatus === 'processing')"
            class="text-xs text-fb-muted"
        >
            This submission is still processing. Please check back shortly using your reference number.
        </p>

        <div
            v-if="effectiveReference || effectiveSubmittedAt || effectiveScheduledFor"
            class="flex flex-wrap gap-x-6 gap-y-2 rounded-[var(--radius-fb-input)] border border-fb-border-subtle bg-fb-surface-muted px-4 py-3 text-xs text-fb-muted"
        >
            <FormReferenceDisplay
                v-if="effectiveReference"
                :reference="effectiveReference"
            />
            <div v-if="effectiveSubmittedAt" class="space-y-0.5">
                <span class="block font-medium text-fb-foreground">Submitted</span>
                <time :datetime="effectiveSubmittedAt" class="text-sm text-fb-foreground">{{ effectiveSubmittedAt }}</time>
            </div>
            <div v-if="effectiveScheduledFor && effectiveStatus === 'scheduled'" class="space-y-0.5">
                <span class="block font-medium text-fb-foreground">Scheduled for</span>
                <time :datetime="effectiveScheduledFor" class="text-sm text-fb-foreground">{{ effectiveScheduledFor }}</time>
            </div>
        </div>

        <p
            v-if="effectiveEmailedTo"
            data-slot="receipt-emailed-copy"
            class="text-sm text-fb-muted"
        >
            We emailed a copy
            <template v-if="effectiveReceiptEmail?.pdfAvailable"> (with PDF)</template>
            to <span class="font-medium text-fb-foreground">{{ effectiveEmailedTo }}</span>.
        </p>

        <dl
            v-if="effectiveSummary.length > 0"
            class="divide-y divide-fb-border-subtle rounded-[var(--radius-fb-input)] border border-fb-border-subtle"
        >
            <div
                v-for="(item, idx) in effectiveSummary"
                :key="`${item.label}-${idx}`"
                class="grid grid-cols-1 gap-1 px-4 py-2.5 text-sm sm:grid-cols-3 sm:gap-4"
            >
                <dt class="font-medium text-fb-muted">{{ item.label }}</dt>
                <dd class="text-fb-foreground sm:col-span-2">{{ item.value }}</dd>
            </div>
        </dl>

        <div
            v-if="safeActions.length > 0 || showPrintButton || showNewSubmissionButton"
            class="flex flex-wrap items-center gap-2 pt-1 print:hidden"
        >
            <button
                v-if="showNewSubmissionButton"
                type="button"
                data-receipt-action="new-submission"
                :class="cn(buttonBase, ACTION_VARIANT_CLASSES.primary)"
                @click="handleNewSubmission"
            >
                Submit another
            </button>

            <button
                v-if="showPrintButton"
                type="button"
                data-receipt-action="print"
                :class="cn(buttonBase, ACTION_VARIANT_CLASSES.outline)"
                @click="handlePrint"
            >
                <svg
                    class="size-4"
                    viewBox="0 0 24 24"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="2"
                    stroke-linecap="round"
                    stroke-linejoin="round"
                    aria-hidden="true"
                >
                    <path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2" />
                    <path d="M6 9V3a1 1 0 0 1 1-1h10a1 1 0 0 1 1 1v6" />
                    <rect x="6" y="14" width="12" height="8" rx="1" />
                </svg>
                <span>Print</span>
            </button>

            <a
                v-for="(action, idx) in safeActions"
                :key="`${action.url}-${idx}`"
                :href="action.url"
                :target="action.external ? '_blank' : undefined"
                :rel="action.external ? 'noopener noreferrer' : undefined"
                :class="getActionClasses(action.variant)"
            >
                <span>{{ action.label }}</span>
                <template v-if="action.external">
                    <component
                        :is="externalLinkIcon"
                        v-if="externalLinkIcon"
                        class="size-3.5"
                        aria-hidden="true"
                    />
                    <span class="sr-only"> (opens in a new tab)</span>
                </template>
            </a>
        </div>
    </div>
</template>
