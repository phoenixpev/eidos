<script setup lang="ts">
import {
    FormRenderer,
    type FormBuilderEvents,
    type FormSchema,
} from '@eidos/laravel-forms';
import { Head } from '@inertiajs/vue3';
import { Check, Copy } from '@lucide/vue';
import { computed, onBeforeUnmount, shallowRef, useTemplateRef } from 'vue';
import DemoLayout from '../../Layouts/DemoLayout.vue';

defineOptions({ layout: DemoLayout });

const props = defineProps<{
    form: FormSchema;
}>();

const PLUGIN_BADGES: readonly string[] = [
    'slider',
    'rating',
    'color',
    'otp',
    'key-value',
    'ranking',
    'matrix',
    'markdown',
    'signature',
    'rich-text',
    'image-upload (16:9 cropper)',
];

const formRef = useTemplateRef<InstanceType<typeof FormRenderer>>('formRef');

const previewMode = shallowRef<'submitted' | 'live'>('submitted');
const submittedJson = shallowRef<string | null>(null);
const submittedAt = shallowRef<string | null>(null);
const submitStatus = shallowRef<'idle' | 'success' | 'error'>('idle');
const submitErrorCount = shallowRef<number>(0);
const copyState = shallowRef<'idle' | 'copied' | 'error'>('idle');
let copyResetTimer: ReturnType<typeof setTimeout> | null = null;
let isUnmounted = false;

function formatJsonSafely(value: unknown): string {
    try {
        return JSON.stringify(value, null, 2);
    } catch {
        return '[Unable to serialize payload]';
    }
}

function captureCurrentJson(): string {
    const snapshot = formRef.value?.runtime.snapshotValues() ?? props.form.initialValues;
    return formatJsonSafely(snapshot);
}

onBeforeUnmount(() => {
    isUnmounted = true;
    if (copyResetTimer !== null) {
        clearTimeout(copyResetTimer);
        copyResetTimer = null;
    }
});

// Read runtime.values only while on the Live tab so Submitted avoids eager JSON.stringify.
const displayedJson = computed<string | null>(() => {
    if (previewMode.value !== 'live') {
        return submittedJson.value;
    }
    const values = formRef.value?.runtime.values ?? props.form.initialValues;
    return formatJsonSafely(values);
});

const copyButtonLabel = computed<string>(() => {
    if (copyState.value === 'copied') {
        return 'Copied';
    }
    if (copyState.value === 'error') {
        return 'Copy failed';
    }
    return 'Copy JSON';
});

const copyButtonAriaLabel = computed<string>(() => {
    if (copyState.value === 'copied') {
        return 'Copied JSON preview';
    }
    if (copyState.value === 'error') {
        return 'Copy failed — retry JSON preview';
    }
    return 'Copy JSON preview';
});

function handleSubmitSuccess(): void {
    submittedJson.value = captureCurrentJson();
    submittedAt.value = new Date().toLocaleTimeString();
    submitStatus.value = 'success';
    submitErrorCount.value = 0;
    previewMode.value = 'submitted';
}

function handleSubmitError(payload: FormBuilderEvents['submit-error'][0]): void {
    submitStatus.value = 'error';
    submitErrorCount.value = Object.keys(payload.errors).length;
}

function fallbackCopy(text: string): boolean {
    if (typeof document === 'undefined') {
        return false;
    }
    const textarea = document.createElement('textarea');
    textarea.value = text;
    textarea.setAttribute('readonly', '');
    textarea.style.position = 'fixed';
    textarea.style.opacity = '0';
    textarea.style.pointerEvents = 'none';
    document.body.appendChild(textarea);
    try {
        textarea.select();
        return document.execCommand('copy');
    } catch {
        return false;
    } finally {
        document.body.removeChild(textarea);
    }
}

async function copyPreviewJson(): Promise<void> {
    const text = displayedJson.value;
    if (!text) {
        return;
    }

    let ok = false;
    if (typeof navigator !== 'undefined' && navigator.clipboard?.writeText) {
        try {
            await navigator.clipboard.writeText(text);
            ok = true;
        } catch {
            ok = fallbackCopy(text);
        }
    } else {
        ok = fallbackCopy(text);
    }

    if (isUnmounted) {
        return;
    }
    copyState.value = ok ? 'copied' : 'error';
    if (copyResetTimer !== null) {
        clearTimeout(copyResetTimer);
    }
    copyResetTimer = setTimeout(() => {
        copyState.value = 'idle';
        copyResetTimer = null;
    }, ok ? 2000 : 5000);
}
</script>

<template>
    <Head title="Plugins" />

    <div class="space-y-6">
        <header class="space-y-3">
            <div class="space-y-2">
                <h1 class="text-2xl font-semibold tracking-tight text-slate-900 dark:text-slate-100">
                    Plugins
                </h1>
                <p class="max-w-2xl text-sm leading-relaxed text-slate-600 dark:text-slate-400">
                    Showcases all 10 opt-in Tier 2 plugin fields and the 16:9 image cropper modal,
                    paired with a plain-text JSON payload preview.
                </p>
            </div>

            <ul aria-label="Registered plugin fields" class="flex flex-wrap gap-1.5">
                <li
                    v-for="badge in PLUGIN_BADGES"
                    :key="badge"
                    class="rounded-full border border-fb-border-subtle bg-white px-2.5 py-0.5 font-mono text-xs text-slate-700 dark:bg-slate-900 dark:text-slate-300"
                >
                    {{ badge }}
                </li>
            </ul>
        </header>

        <div class="grid grid-cols-1 items-start gap-6 xl:grid-cols-12">
            <section
                aria-labelledby="plugins-form-heading"
                class="min-w-0 space-y-4 rounded-lg border border-slate-200 bg-fb-surface p-5 sm:p-6 xl:col-span-8 dark:border-slate-800"
            >
                <div class="space-y-1 border-b border-slate-200 pb-3 dark:border-slate-800">
                    <h2
                        id="plugins-form-heading"
                        class="text-base font-semibold text-slate-900 dark:text-slate-100"
                    >
                        Tier 2 plugin fields
                    </h2>
                    <p class="text-xs text-slate-600 dark:text-slate-400">
                        Interact with each plugin control, crop a 16:9 image, and submit to inspect
                        the serialized JSON output.
                    </p>
                </div>

                <FormRenderer
                    ref="formRef"
                    :schema="props.form"
                    :base-heading-level="3"
                    @submit-success="handleSubmitSuccess"
                    @submit-error="handleSubmitError"
                />
            </section>

            <aside
                aria-labelledby="json-preview-heading"
                class="min-w-0 space-y-3 rounded-lg border border-slate-200 bg-white p-5 xl:sticky xl:top-20 xl:col-span-4 dark:border-slate-800 dark:bg-slate-900"
            >
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2
                        id="json-preview-heading"
                        class="text-sm font-semibold text-slate-900 dark:text-slate-100"
                    >
                        JSON preview
                    </h2>

                    <div
                        role="group"
                        aria-label="Preview source"
                        class="inline-flex rounded-md border border-slate-200 bg-slate-50 p-0.5 dark:border-slate-700 dark:bg-slate-800"
                    >
                        <button
                            type="button"
                            :aria-pressed="previewMode === 'submitted'"
                            class="fb-touch-target rounded px-2.5 py-1 text-xs font-medium motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                            :class="
                                previewMode === 'submitted'
                                    ? 'bg-white text-slate-900 shadow-xs dark:bg-slate-900 dark:text-slate-100'
                                    : 'text-slate-600 hover:text-slate-900 dark:text-slate-400 dark:hover:text-slate-100'
                            "
                            @click="previewMode = 'submitted'"
                        >
                            Submitted
                        </button>
                        <button
                            type="button"
                            :aria-pressed="previewMode === 'live'"
                            class="fb-touch-target rounded px-2.5 py-1 text-xs font-medium motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                            :class="
                                previewMode === 'live'
                                    ? 'bg-white text-slate-900 shadow-xs dark:bg-slate-900 dark:text-slate-100'
                                    : 'text-slate-600 hover:text-slate-900 dark:text-slate-400 dark:hover:text-slate-100'
                            "
                            @click="previewMode = 'live'"
                        >
                            Live
                        </button>
                    </div>
                </div>

                <p
                    v-if="submitStatus === 'error'"
                    role="alert"
                    class="rounded-[var(--radius-fb-input)] border border-fb-danger/40 bg-fb-danger/10 px-3 py-2 text-xs text-fb-danger"
                >
                    Submission failed with {{ submitErrorCount }} validation
                    {{ submitErrorCount === 1 ? 'error' : 'errors' }}.
                </p>

                <p
                    v-else-if="submitStatus === 'success' && submittedAt"
                    class="text-xs text-fb-success"
                >
                    Submitted at {{ submittedAt }}.
                </p>

                <span class="sr-only" role="status" aria-live="polite" aria-atomic="true">
                    {{ submitStatus === 'success' && submittedAt ? `Submitted at ${submittedAt}.` : '' }}
                </span>

                <span class="sr-only" role="status" aria-live="polite" aria-atomic="true">
                    {{ copyState === 'copied' ? 'JSON copied to clipboard.' : copyState === 'error' ? 'Failed to copy JSON.' : '' }}
                </span>

                <div v-if="displayedJson" class="space-y-2">
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-xs text-slate-500 dark:text-slate-400">
                            {{ previewMode === 'submitted' ? 'Last submitted snapshot' : 'Current form values' }}
                        </span>
                        <button
                            type="button"
                            :aria-label="copyButtonAriaLabel"
                            class="fb-touch-target inline-flex items-center gap-1.5 rounded-[var(--radius-fb-input)] border border-slate-300 bg-white px-2.5 py-1 text-xs font-medium text-slate-800 motion-safe:transition-colors hover:bg-slate-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring dark:border-slate-700 dark:bg-slate-800 dark:text-slate-100 dark:hover:bg-slate-700"
                            @click="copyPreviewJson"
                        >
                            <Check v-if="copyState === 'copied'" class="size-3.5 text-fb-success" aria-hidden="true" />
                            <Copy v-else class="size-3.5" aria-hidden="true" />
                            <span>{{ copyButtonLabel }}</span>
                        </button>
                    </div>

                    <pre
                        tabindex="0"
                        role="region"
                        aria-label="Form JSON payload preview"
                        class="max-h-[36rem] overflow-auto rounded-[var(--radius-fb-input)] border border-slate-200 bg-slate-50 p-3 font-mono text-xs whitespace-pre-wrap break-words text-slate-800 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring dark:border-slate-700 dark:bg-slate-800/70 dark:text-slate-200"
                    >{{ displayedJson }}</pre>
                </div>

                <div
                    v-else
                    class="rounded-[var(--radius-fb-input)] border border-dashed border-slate-300 bg-slate-50 p-4 text-center text-xs text-slate-600 dark:border-slate-700 dark:bg-slate-800/50 dark:text-slate-400"
                >
                    Submit the form to capture the JSON payload here, or switch to Live to inspect
                    values as you edit.
                </div>
            </aside>
        </div>
    </div>
</template>
