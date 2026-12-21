<script setup lang="ts">
import {
    FormRenderer,
    getFormHeaders,
    isAbortError,
    sanitizeSameOriginUrl,
    type FormBuilderEvents,
    type FormSchema,
} from '@eidos/laravel-forms';
import { Head } from '@inertiajs/vue3';
import { Download, FileText, Shield } from '@lucide/vue';
import { computed, onBeforeUnmount, shallowRef, useTemplateRef } from 'vue';
import DemoLayout from '../../Layouts/DemoLayout.vue';

defineOptions({ layout: DemoLayout });

interface TelemetryEntry {
    key: string;
    label: string;
    value: string;
}

const props = defineProps<{
    form: FormSchema;
    featureFlags?: Record<string, boolean> | null;
    telemetrySummary?: Record<string, unknown> | null;
}>();

const formRef = useTemplateRef<InstanceType<typeof FormRenderer>>('formRef');

const exportingPdf = shallowRef<boolean>(false);
const pdfError = shallowRef<string | null>(null);
const pdfSuccessMessage = shallowRef<string | null>(null);
const submitFeedback = shallowRef<{ kind: 'idle' | 'success' | 'error'; message: string }>({
    kind: 'idle',
    message: 'Submit the form to test the custom StarRatingField and honeypot protection.',
});

let pdfAbortController: AbortController | null = null;
let revokeTimer: ReturnType<typeof setTimeout> | null = null;
let activeBlobUrl: string | null = null;
let isUnmounted = false;

function cleanupBlobUrl(): void {
    if (revokeTimer !== null) {
        clearTimeout(revokeTimer);
        revokeTimer = null;
    }
    if (activeBlobUrl !== null) {
        URL.revokeObjectURL(activeBlobUrl);
        activeBlobUrl = null;
    }
}

onBeforeUnmount(() => {
    isUnmounted = true;
    pdfAbortController?.abort();
    pdfAbortController = null;
    cleanupBlobUrl();
});

function humanizeKey(raw: string): string {
    return raw
        .replace(/([a-z0-9])([A-Z])/g, '$1 $2')
        .replace(/[_.-]+/g, ' ')
        .trim()
        .replace(/^\w/, (ch) => ch.toUpperCase());
}

const featureFlagEntries = computed<Array<{ key: string; label: string; enabled: boolean }>>(() => {
    const flags = props.featureFlags;
    if (!flags || typeof flags !== 'object') {
        return [];
    }
    return Object.entries(flags).map(([key, enabled]) => ({
        key,
        label: humanizeKey(key),
        enabled: Boolean(enabled),
    }));
});

const telemetryScalarEntries = computed<TelemetryEntry[]>(() => {
    const summary = props.telemetrySummary;
    if (!summary || typeof summary !== 'object') {
        return [];
    }
    const entries: TelemetryEntry[] = [];
    for (const [key, value] of Object.entries(summary)) {
        if (value === null || value === undefined) {
            entries.push({ key, label: humanizeKey(key), value: '—' });
        } else if (typeof value === 'string' || typeof value === 'number' || typeof value === 'boolean') {
            entries.push({
                key,
                label: humanizeKey(key),
                value: typeof value === 'boolean' ? (value ? 'Yes' : 'No') : String(value),
            });
        }
    }
    return entries;
});

const telemetryStructuredJson = computed<string | null>(() => {
    const summary = props.telemetrySummary;
    if (!summary || typeof summary !== 'object') {
        return null;
    }
    const nested: Record<string, unknown> = {};
    let hasNested = false;
    for (const [key, value] of Object.entries(summary)) {
        if (typeof value === 'object' && value !== null) {
            nested[key] = value;
            hasNested = true;
        }
    }
    if (!hasNested) {
        return null;
    }
    try {
        return JSON.stringify(nested, null, 2);
    } catch {
        return null;
    }
});

const safeTelemetryEndpoint = computed<string | null>(() =>
    props.form.telemetry?.enabled ? sanitizeSameOriginUrl(props.form.telemetry.endpoint) : null,
);

const safePdfEndpoint = computed<string | null>(() =>
    props.form.pdf?.enabled ? sanitizeSameOriginUrl(props.form.pdf.endpoint) : null,
);

const spamDrivers = computed<string[]>(() => {
    const raw = props.form.spam?.drivers;
    return Array.isArray(raw) ? raw.filter((driver) => typeof driver === 'string' && driver.length > 0) : [];
});

async function handleExportPdf(): Promise<void> {
    const endpoint = safePdfEndpoint.value;
    if (!endpoint || exportingPdf.value) {
        return;
    }

    pdfAbortController?.abort();
    const controller = new AbortController();
    pdfAbortController = controller;
    exportingPdf.value = true;
    pdfError.value = null;
    pdfSuccessMessage.value = null;

    try {
        const snapshot = formRef.value?.runtime.snapshotValues() ?? props.form.initialValues;
        const safeFilename = `${props.form.id.replace(/[^a-zA-Z0-9_-]/g, '-') || 'form'}.pdf`;

        const token = formRef.value?.runtime.contextToken.value ?? props.form.contextToken;
        const response = await fetch(endpoint, {
            method: 'POST',
            credentials: 'same-origin',
            headers: getFormHeaders(token, {
                Accept: 'application/pdf, application/json',
                'Content-Type': 'application/json',
            }),
            body: JSON.stringify({
                values: snapshot,
                options: { filename: safeFilename },
            }),
            signal: controller.signal,
        });

        if (isUnmounted || controller.signal.aborted) {
            return;
        }

        if (!response.ok) {
            let message = `PDF export failed with status ${response.status}.`;
            try {
                const payload: unknown = await response.json();
                if (
                    typeof payload === 'object' &&
                    payload !== null &&
                    'message' in payload &&
                    typeof payload.message === 'string' &&
                    payload.message.trim().length > 0
                ) {
                    message = payload.message;
                }
            } catch {
                // Keep generic HTTP error message when body is not JSON.
            }
            pdfError.value = message;
            return;
        }

        const blob = await response.blob();
        if (isUnmounted || controller.signal.aborted) {
            return;
        }

        cleanupBlobUrl();
        const blobUrl = URL.createObjectURL(blob);
        activeBlobUrl = blobUrl;

        const anchor = document.createElement('a');
        anchor.href = blobUrl;
        anchor.download = safeFilename;
        anchor.style.display = 'none';
        document.body.appendChild(anchor);
        anchor.click();
        document.body.removeChild(anchor);

        pdfSuccessMessage.value = `Downloaded ${safeFilename}.`;
        revokeTimer = setTimeout(() => {
            cleanupBlobUrl();
        }, 5000);
    } catch (error) {
        if (isUnmounted || isAbortError(error)) {
            return;
        }
        pdfError.value =
            error instanceof Error && error.message
                ? error.message
                : 'Unable to export PDF right now.';
    } finally {
        if (pdfAbortController === controller) {
            pdfAbortController = null;
        }
        if (!isUnmounted) {
            exportingPdf.value = false;
        }
    }
}

function handleSubmitSuccess(): void {
    submitFeedback.value = {
        kind: 'success',
        message: 'Extensibility form submitted successfully.',
    };
}

function handleSubmitError(payload: FormBuilderEvents['submit-error'][0]): void {
    const count = Object.keys(payload.errors).length;
    submitFeedback.value = {
        kind: 'error',
        message: `Submission failed with ${count} validation ${count === 1 ? 'error' : 'errors'}.`,
    };
}
</script>

<template>
    <Head title="Extensibility" />

    <div class="space-y-6">
        <header class="space-y-2">
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900 dark:text-slate-100">
                Extensibility
            </h1>
            <p class="max-w-2xl text-sm leading-relaxed text-slate-600 dark:text-slate-400">
                Demonstrates a custom registered field plugin (StarRatingField), honeypot spam
                protection, feature-flagged sections, telemetry status tracking, and PDF export.
            </p>
        </header>

        <div class="grid grid-cols-1 items-start gap-6 lg:grid-cols-12">
            <section
                aria-labelledby="extensibility-form-heading"
                class="min-w-0 space-y-4 rounded-lg border border-slate-200 bg-fb-surface p-5 sm:p-6 lg:col-span-8 dark:border-slate-800"
            >
                <div class="space-y-1 border-b border-slate-200 pb-3 dark:border-slate-800">
                    <h2
                        id="extensibility-form-heading"
                        class="text-base font-semibold text-slate-900 dark:text-slate-100"
                    >
                        Extensible form schema
                    </h2>
                    <p class="text-xs text-slate-600 dark:text-slate-400">
                        Includes custom star-rating plugin, hidden honeypot protection, and gated
                        sections controlled by feature flags.
                    </p>
                </div>

                <FormRenderer
                    ref="formRef"
                    :schema="props.form"
                    :base-heading-level="3"
                    @submit-success="handleSubmitSuccess"
                    @submit-error="handleSubmitError"
                />

                <p
                    class="border-t border-slate-100 pt-3 text-xs dark:border-slate-800"
                    :class="
                        submitFeedback.kind === 'error'
                            ? 'text-fb-danger'
                            : submitFeedback.kind === 'success'
                              ? 'text-fb-success'
                              : 'text-slate-600 dark:text-slate-400'
                    "
                >
                    {{ submitFeedback.message }}
                </p>

                <span class="sr-only" role="alert">
                    {{ submitFeedback.kind === 'error' ? submitFeedback.message : '' }}
                </span>

                <span class="sr-only" role="status" aria-live="polite" aria-atomic="true">
                    {{ submitFeedback.kind === 'success' ? submitFeedback.message : '' }}
                </span>
            </section>

            <aside
                aria-label="Extensibility runtime status"
                class="min-w-0 space-y-4 lg:col-span-4"
            >
                <section
                    aria-labelledby="feature-flags-heading"
                    class="space-y-3 rounded-lg border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900"
                >
                    <h2
                        id="feature-flags-heading"
                        class="text-sm font-semibold text-slate-900 dark:text-slate-100"
                    >
                        Feature flags
                    </h2>

                    <ul
                        v-if="featureFlagEntries.length > 0"
                        class="divide-y divide-slate-100 text-xs dark:divide-slate-800"
                    >
                        <li
                            v-for="flag in featureFlagEntries"
                            :key="flag.key"
                            class="flex items-center justify-between gap-2 py-2"
                        >
                            <span class="min-w-0 truncate text-slate-700 dark:text-slate-300">
                                {{ flag.label }}
                            </span>
                            <span
                                class="shrink-0 rounded-full border px-2 py-0.5 font-medium"
                                :class="
                                    flag.enabled
                                        ? 'border-fb-success/50 bg-fb-success/10 text-fb-foreground'
                                        : 'border-fb-border-subtle bg-fb-surface-muted text-fb-muted'
                                "
                            >
                                {{ flag.enabled ? 'Enabled' : 'Disabled' }}
                            </span>
                        </li>
                    </ul>

                    <p
                        v-else
                        class="text-xs text-slate-500 dark:text-slate-400"
                    >
                        No feature flags were reported for this form.
                    </p>
                </section>

                <section
                    aria-labelledby="spam-status-heading"
                    class="space-y-2.5 rounded-lg border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900"
                >
                    <div class="flex items-center gap-2">
                        <Shield class="size-4 text-fb-primary" aria-hidden="true" />
                        <h2
                            id="spam-status-heading"
                            class="text-sm font-semibold text-slate-900 dark:text-slate-100"
                        >
                            Spam protection
                        </h2>
                    </div>

                    <div v-if="spamDrivers.length > 0" class="flex flex-wrap gap-1.5">
                        <span
                            v-for="driver in spamDrivers"
                            :key="driver"
                            class="rounded-full border border-fb-border-subtle bg-fb-surface-muted px-2.5 py-0.5 text-xs font-medium capitalize text-fb-foreground"
                        >
                            {{ driver }}
                        </span>
                    </div>
                    <p v-else class="text-xs text-slate-500 dark:text-slate-400">
                        No spam protection drivers are active on this schema.
                    </p>
                </section>

                <section
                    aria-labelledby="telemetry-status-heading"
                    class="space-y-3 rounded-lg border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900"
                >
                    <div class="flex items-center justify-between gap-2">
                        <h2
                            id="telemetry-status-heading"
                            class="text-sm font-semibold text-slate-900 dark:text-slate-100"
                        >
                            Telemetry status
                        </h2>
                        <span
                            class="rounded-full border px-2 py-0.5 text-xs font-medium"
                            :class="
                                props.form.telemetry?.enabled
                                    ? 'border-fb-success/50 bg-fb-success/10 text-fb-foreground'
                                    : 'border-fb-border-subtle bg-fb-surface-muted text-fb-muted'
                            "
                        >
                            {{ props.form.telemetry?.enabled ? 'Active' : 'Off' }}
                        </span>
                    </div>

                    <p
                        v-if="safeTelemetryEndpoint"
                        class="break-all font-mono text-xs text-slate-500 dark:text-slate-400"
                    >
                        {{ safeTelemetryEndpoint }}
                    </p>

                    <dl
                        v-if="telemetryScalarEntries.length > 0"
                        class="divide-y divide-slate-100 text-xs dark:divide-slate-800"
                    >
                        <div
                            v-for="entry in telemetryScalarEntries"
                            :key="entry.key"
                            class="flex items-center justify-between gap-2 py-1.5"
                        >
                            <dt class="text-slate-600 dark:text-slate-400">{{ entry.label }}</dt>
                            <dd class="font-medium tabular-nums text-slate-900 dark:text-slate-100">
                                {{ entry.value }}
                            </dd>
                        </div>
                    </dl>

                    <pre
                        v-if="telemetryStructuredJson"
                        tabindex="0"
                        role="region"
                        aria-label="Telemetry JSON summary"
                        class="max-h-48 overflow-auto whitespace-pre-wrap break-words rounded-[var(--radius-fb-input)] border border-slate-200 bg-slate-50 p-2.5 font-mono text-xs text-slate-800 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring dark:border-slate-700 dark:bg-slate-800/70 dark:text-slate-200"
                    >{{ telemetryStructuredJson }}</pre>

                    <p
                        v-if="telemetryScalarEntries.length === 0 && !telemetryStructuredJson"
                        class="text-xs text-slate-500 dark:text-slate-400"
                    >
                        No telemetry events have been summarized yet.
                    </p>
                </section>

                <section
                    aria-labelledby="pdf-export-heading"
                    class="space-y-3 rounded-lg border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900"
                >
                    <div class="flex items-center gap-2">
                        <FileText class="size-4 text-fb-primary" aria-hidden="true" />
                        <h2
                            id="pdf-export-heading"
                            class="text-sm font-semibold text-slate-900 dark:text-slate-100"
                        >
                            PDF export
                        </h2>
                    </div>

                    <p
                        v-if="safePdfEndpoint"
                        class="text-xs leading-relaxed text-slate-600 dark:text-slate-400"
                    >
                        Generates a PDF snapshot via
                        <code class="break-all rounded bg-slate-100 px-1 py-0.5 font-mono text-xs dark:bg-slate-800">
                            {{ safePdfEndpoint }}
                        </code>
                        using the current form state.
                    </p>
                    <p
                        v-else
                        class="text-xs text-slate-500 dark:text-slate-400"
                    >
                        PDF export is not enabled on this schema.
                    </p>

                    <button
                        type="button"
                        :disabled="!safePdfEndpoint"
                        :aria-disabled="exportingPdf ? 'true' : undefined"
                        :aria-busy="exportingPdf ? 'true' : undefined"
                        class="fb-touch-target inline-flex w-full items-center justify-center gap-1.5 rounded-[var(--radius-fb-input)] bg-fb-primary px-3 py-2 text-xs font-medium text-fb-primary-foreground motion-safe:transition-colors hover:opacity-90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50 aria-disabled:cursor-not-allowed aria-disabled:opacity-50"
                        @click="handleExportPdf"
                    >
                        <Download class="size-3.5" aria-hidden="true" />
                        <span>{{ exportingPdf ? 'Exporting PDF...' : 'Export PDF' }}</span>
                    </button>

                    <p
                        role="alert"
                        :class="
                            pdfError
                                ? 'rounded-[var(--radius-fb-input)] border border-fb-danger/40 bg-fb-danger/5 px-3 py-2 text-xs text-fb-danger'
                                : 'sr-only'
                        "
                    >
                        {{ pdfError ?? '' }}
                    </p>

                    <p
                        v-if="pdfSuccessMessage"
                        class="text-xs text-fb-success"
                    >
                        {{ pdfSuccessMessage }}
                    </p>

                    <span class="sr-only" role="status" aria-live="polite" aria-atomic="true">
                        {{ pdfSuccessMessage ?? '' }}
                    </span>
                </section>
            </aside>
        </div>
    </div>
</template>
