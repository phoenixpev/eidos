<script setup lang="ts">
import {
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogOverlay,
    DialogPortal,
    DialogRoot,
    DialogTitle,
} from 'reka-ui';
import { computed, onBeforeUnmount, shallowRef, watch } from 'vue';
import { FormHttpError, formFetch, isAbortError } from '../../engine/http';
import { sanitizeSameOriginUrl } from '../../engine/urlSafety';
import type { GeneratedDocumentSummary } from '../../types/notifications';

const props = withDefaults(
    defineProps<{
        documents: GeneratedDocumentSummary[];
        formKey?: string;
        submissionId?: string;
        baseUrl?: string;
        canRegenerate?: boolean;
        readOnly?: boolean;
    }>(),
    {
        formKey: undefined,
        submissionId: undefined,
        baseUrl: undefined,
        canRegenerate: false,
        readOnly: false,
    },
);

const emit = defineEmits<{
    updated: [document: GeneratedDocumentSummary];
}>();

const localDocs = shallowRef<GeneratedDocumentSummary[]>([...props.documents]);
const regeneratingKey = shallowRef<string | null>(null);
const confirmOpen = shallowRef(false);
const pendingTemplate = shallowRef<GeneratedDocumentSummary | null>(null);
const error = shallowRef<string | null>(null);
const announcement = shallowRef('');

let pollTimer: ReturnType<typeof setTimeout> | null = null;
let pollDelayMs = 3000;
let activeAbort: AbortController | null = null;
let disposed = false;

const hasPending = computed<boolean>(() =>
    localDocs.value.some((doc) => doc.status === 'pending' || doc.status === 'generating'),
);

watch(
    () => props.documents,
    (next) => {
        localDocs.value = [...next];
        if (hasPending.value) {
            schedulePoll();
        }
    },
    { deep: true },
);

function formatSize(bytes: number | null): string {
    if (bytes === null || bytes <= 0) {
        return '';
    }
    if (bytes < 1024) {
        return `${bytes} B`;
    }
    if (bytes < 1024 * 1024) {
        return `${(bytes / 1024).toFixed(1)} KB`;
    }
    return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
}

function safeDownloadHref(url: string | null): string | null {
    return url ? sanitizeSameOriginUrl(url) : null;
}

function resolveRegenerateUrl(templateKey: string): string | null {
    if (props.baseUrl) {
        return sanitizeSameOriginUrl(
            `${props.baseUrl.replace(/\/+$/, '')}/${encodeURIComponent(templateKey)}/regenerate`,
        );
    }
    if (props.formKey && props.submissionId) {
        return sanitizeSameOriginUrl(
            `/form-builder/admin/inbox/${encodeURIComponent(props.formKey)}/submissions/${encodeURIComponent(props.submissionId)}/documents/${encodeURIComponent(templateKey)}/regenerate`,
        );
    }
    return null;
}

function clearPoll(): void {
    if (pollTimer !== null) {
        clearTimeout(pollTimer);
        pollTimer = null;
    }
}

function schedulePoll(): void {
    clearPoll();
    if (disposed || !hasPending.value || !props.baseUrl) {
        return;
    }
    if (typeof document !== 'undefined' && document.hidden) {
        return;
    }
    const delay = pollDelayMs;
    pollDelayMs = Math.min(15_000, Math.round(pollDelayMs * 1.5));
    pollTimer = setTimeout(() => {
        pollTimer = null;
        void refreshDocuments();
    }, delay);
}

async function refreshDocuments(): Promise<void> {
    if (!props.baseUrl || disposed) {
        return;
    }
    const url = sanitizeSameOriginUrl(props.baseUrl);
    if (!url) {
        return;
    }
    if (activeAbort) {
        activeAbort.abort();
    }
    const controller = new AbortController();
    activeAbort = controller;
    try {
        const res = await formFetch<{ data?: GeneratedDocumentSummary[] }>(url, {
            method: 'GET',
            signal: controller.signal,
        });
        if (!disposed && Array.isArray(res?.data)) {
            localDocs.value = res.data;
            if (!hasPending.value) {
                announcement.value = 'Documents updated.';
                pollDelayMs = 3000;
            } else {
                schedulePoll();
            }
        }
    } catch (cause) {
        if (!disposed && !isAbortError(cause)) {
            schedulePoll();
        }
    } finally {
        if (activeAbort === controller) {
            activeAbort = null;
        }
    }
}

function requestRegenerate(doc: GeneratedDocumentSummary): void {
    pendingTemplate.value = doc;
    confirmOpen.value = true;
}

async function confirmRegenerate(): Promise<void> {
    if (regeneratingKey.value !== null) {
        return;
    }
    const doc = pendingTemplate.value;
    if (!doc) {
        return;
    }
    const url = resolveRegenerateUrl(doc.templateKey);
    if (!url) {
        error.value = 'Regeneration endpoint is not configured.';
        confirmOpen.value = false;
        return;
    }

    regeneratingKey.value = doc.templateKey;
    error.value = null;
    try {
        const res = await formFetch<{ document?: GeneratedDocumentSummary }>(url, {
            method: 'POST',
        });
        if (res?.document) {
            localDocs.value = localDocs.value.map((entry) =>
                entry.templateKey === doc.templateKey ? res.document! : entry,
            );
            emit('updated', res.document);
            announcement.value = `${doc.label} queued for regeneration.`;
            pollDelayMs = 3000;
            schedulePoll();
        }
    } catch (cause) {
        error.value =
            cause instanceof FormHttpError
                ? cause.message
                : 'Unable to regenerate document.';
    } finally {
        regeneratingKey.value = null;
        confirmOpen.value = false;
        pendingTemplate.value = null;
    }
}

function handleVisibilityChange(): void {
    if (typeof document === 'undefined') {
        return;
    }
    if (document.hidden) {
        clearPoll();
    } else if (hasPending.value) {
        schedulePoll();
    }
}

if (typeof document !== 'undefined') {
    document.addEventListener('visibilitychange', handleVisibilityChange);
}
if (hasPending.value) {
    schedulePoll();
}

onBeforeUnmount(() => {
    disposed = true;
    clearPoll();
    if (activeAbort) {
        activeAbort.abort();
        activeAbort = null;
    }
    if (typeof document !== 'undefined') {
        document.removeEventListener('visibilitychange', handleVisibilityChange);
    }
});
</script>

<template>
    <section
        data-slot="submission-documents"
        class="space-y-3 rounded-[var(--radius-fb-card)] border border-fb-border-subtle bg-fb-surface p-4"
        aria-label="Generated documents"
    >
        <div class="flex items-center justify-between gap-2">
            <h2 class="text-sm font-semibold text-fb-foreground">Documents</h2>
            <span role="status" aria-live="polite" class="sr-only">
                {{ announcement }}
            </span>
        </div>

        <div
            v-if="error"
            role="alert"
            class="rounded-[var(--radius-fb-input)] border border-fb-danger/40 bg-fb-danger/5 px-3 py-2 text-xs text-fb-danger"
        >
            {{ error }}
        </div>

        <p v-if="localDocs.length === 0" class="text-sm text-fb-muted">
            No generated documents yet.
        </p>

        <ul v-else class="divide-y divide-fb-border-subtle">
            <li
                v-for="doc in localDocs"
                :key="doc.id"
                class="flex flex-wrap items-center justify-between gap-3 py-2.5 text-sm"
            >
                <div class="min-w-0 flex-1">
                    <p class="font-medium text-fb-foreground">
                        {{ doc.label }}
                        <span class="ms-1 text-xs font-normal uppercase text-fb-muted">
                            {{ doc.format }}
                        </span>
                    </p>
                    <p class="text-xs text-fb-muted">
                        <span>Status: {{ doc.status }}</span>
                        <span v-if="doc.revision > 1"> · Rev {{ doc.revision }}</span>
                        <span v-if="formatSize(doc.sizeBytes)"> · {{ formatSize(doc.sizeBytes) }}</span>
                    </p>
                </div>

                <div class="flex items-center gap-2">
                    <a
                        v-if="doc.status === 'completed' && safeDownloadHref(doc.downloadUrl)"
                        :href="safeDownloadHref(doc.downloadUrl)!"
                        class="inline-flex items-center rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-3 py-1.5 text-xs font-medium fb-touch-target hover:bg-fb-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                    >
                        Download {{ doc.format.toUpperCase() }}
                    </a>
                    <button
                        v-if="!props.readOnly && props.canRegenerate"
                        type="button"
                        :disabled="regeneratingKey === doc.templateKey"
                        class="inline-flex items-center rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-3 py-1.5 text-xs font-medium fb-touch-target hover:bg-fb-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring disabled:opacity-50"
                        @click="requestRegenerate(doc)"
                    >
                        {{ regeneratingKey === doc.templateKey ? 'Queuing…' : 'Regenerate' }}
                    </button>
                </div>
            </li>
        </ul>

        <DialogRoot :open="confirmOpen" @update:open="(v) => { if (!v && regeneratingKey === null) confirmOpen = false; else if (v) confirmOpen = true; }">
            <DialogPortal>
                <DialogOverlay class="fixed inset-0 z-50 bg-black/50 backdrop-blur-[1px]" />
                <DialogContent
                    class="fixed start-1/2 top-1/2 z-50 max-h-[calc(100vh-2rem)] w-[calc(100vw-2rem)] max-w-md -translate-x-1/2 -translate-y-1/2 overflow-y-auto overscroll-contain rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-6 text-fb-foreground shadow-xl focus:outline-none rtl:translate-x-1/2"
                    @escape-key-down="(event) => { if (regeneratingKey !== null) event.preventDefault(); }"
                    @pointer-down-outside="(event) => { if (regeneratingKey !== null) event.preventDefault(); }"
                >
                    <DialogTitle class="text-base font-semibold">
                        Regenerate document
                    </DialogTitle>
                    <DialogDescription class="mt-1 text-sm text-fb-muted">
                        Create a new revision of "{{ pendingTemplate?.label }}"? Previous revisions are preserved.
                    </DialogDescription>
                    <div class="mt-5 flex justify-end gap-2">
                        <DialogClose as-child>
                            <button
                                type="button"
                                :disabled="regeneratingKey !== null"
                                class="rounded-[var(--radius-fb-input)] border border-fb-border px-3.5 py-2 text-sm font-medium fb-touch-target hover:bg-fb-surface-muted disabled:opacity-50"
                            >
                                Cancel
                            </button>
                        </DialogClose>
                        <button
                            type="button"
                            :disabled="regeneratingKey !== null"
                            class="rounded-[var(--radius-fb-input)] bg-fb-primary px-3.5 py-2 text-sm font-medium text-fb-primary-foreground fb-touch-target hover:opacity-90 disabled:opacity-50"
                            @click="confirmRegenerate"
                        >
                            {{ regeneratingKey !== null ? 'Queuing…' : 'Regenerate' }}
                        </button>
                    </div>
                </DialogContent>
            </DialogPortal>
        </DialogRoot>
    </section>
</template>
