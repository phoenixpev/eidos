<script setup lang="ts">
import {
    EMBED_MESSAGE_SOURCE,
    EMBED_PROTOCOL_VERSION,
    createEmbedMessage,
    isSafeEmbedRedirectUrl,
    isValidEmbedMessage,
    isValidEmbedOrigin,
    type EmbedMessageType,
} from '@eidos/form-builder-core/embed-protocol';
import {
    FormRenderer,
    sanitizeSameOriginUrl,
    type FormSchema,
} from '@eidos/laravel-forms';
import { Head } from '@inertiajs/vue3';
import { Check, Copy, ExternalLink, Shield } from '@lucide/vue';
import { computed, onBeforeUnmount, onMounted, shallowRef, useId } from 'vue';
import DemoLayout from '../../Layouts/DemoLayout.vue';

defineOptions({ layout: DemoLayout });

interface LoggedEmbedEvent {
    id: number;
    time: string;
    direction: 'outbound' | 'inbound';
    type: EmbedMessageType;
    valid: boolean;
    payload: string;
}

const props = defineProps<{
    form?: FormSchema | null;
    formKey?: string | null;
    embedHostUrl?: string | null;
    embedEndpoint?: string | null;
    embedSessionEndpoint?: string | null;
    embedEnabled?: boolean;
    allowedOrigins?: string[] | null;
    embedUrl?: string | null;
    embedFormKey?: string | null;
    parentOrigin?: string | null;
    instanceId?: string | null;
    scriptUrl?: string | null;
}>();

const idBase = useId();
const originInputId = `${idBase}-origin`;
const originFeedbackId = `${idBase}-origin-feedback`;
const redirectInputId = `${idBase}-redirect`;
const redirectFeedbackId = `${idBase}-redirect-feedback`;

const activeFormKey = computed<string>(
    () => props.formKey ?? props.embedFormKey ?? props.form?.id ?? 'embed-contact-form',
);
const activeInstance = computed<string>(() => props.instanceId ?? 'demo-instance-1');

const originInput = shallowRef<string>(
    props.parentOrigin ??
        (typeof window !== 'undefined' && window.location?.origin
            ? window.location.origin
            : props.allowedOrigins?.[0] ?? 'https://app.example.com'),
);
const redirectInput = shallowRef<string>('https://app.example.com/thank-you');
const activeSnippet = shallowRef<'iframe' | 'element'>('iframe');
const copyState = shallowRef<'idle' | 'copied' | 'error'>('idle');
const eventLog = shallowRef<LoggedEmbedEvent[]>([]);
let eventSeq = 0;
let copyResetTimer: ReturnType<typeof setTimeout> | null = null;
let isUnmounted = false;

const isOriginValid = computed<boolean>(() => isValidEmbedOrigin(originInput.value));
const isRedirectSafe = computed<boolean>(() => isSafeEmbedRedirectUrl(redirectInput.value));
const activeEmbedEndpoint = computed<string>(
    () =>
        sanitizeSameOriginUrl(props.embedEndpoint ?? props.embedUrl) ??
        `/_form-builder/${encodeURIComponent(activeFormKey.value)}/embed`,
);
const safeEmbedHostUrl = computed<string | null>(() =>
    sanitizeSameOriginUrl(
        props.embedHostUrl ?? `/embed-host.html?form=${encodeURIComponent(activeFormKey.value)}`,
    ),
);
const safeEmbedSessionEndpoint = computed<string | null>(() =>
    sanitizeSameOriginUrl(props.embedSessionEndpoint),
);
const isServerEmbedEnabled = computed<boolean>(() => props.embedEnabled === true);
const liveIframeSrc = computed<string | null>(() => {
    if (!isServerEmbedEnabled.value || typeof window === 'undefined' || !window.location?.origin) {
        return null;
    }
    const base = activeEmbedEndpoint.value;
    if (!isValidEmbedOrigin(window.location.origin)) {
        return null;
    }
    try {
        const url = new URL(base, window.location.origin);
        url.searchParams.set('origin', window.location.origin);
        url.searchParams.set('instance', activeInstance.value);
        url.searchParams.set('locale', 'en');
        return sanitizeSameOriginUrl(`${url.pathname}${url.search}`);
    } catch {
        return null;
    }
});

const copyAnnouncement = computed<string>(() => {
    if (copyState.value === 'copied') {
        return 'Embed snippet copied to clipboard.';
    }
    if (copyState.value === 'error') {
        return 'Could not copy embed snippet. Select the code block and copy it manually.';
    }
    return '';
});

const activeScriptSrc = computed<string>(
    () => props.scriptUrl ?? 'https://forms.example.com/vendor/form-builder/embed.js',
);

const iframeSnippet = computed<string>(() => {
    const src = activeEmbedEndpoint.value;
    return [
        `<iframe`,
        `  src="${src}"`,
        `  title="Embedded form"`,
        `  sandbox="allow-scripts allow-forms allow-same-origin"`,
        `  style="width:100%;min-height:420px;border:0"`,
        `></iframe>`,
    ].join('\n');
});

const customElementSnippet = computed<string>(() =>
    [
        `<script type="module" src="${activeScriptSrc.value}"><\/script>`,
        `<eidos-form`,
        `  form="${activeFormKey.value}"`,
        `  src="${isOriginValid.value ? originInput.value : 'https://forms.example.com'}"`,
        `  locale="en"`,
        `></eidos-form>`,
    ].join('\n'),
);

const displayedSnippet = computed<string>(() =>
    activeSnippet.value === 'iframe' ? iframeSnippet.value : customElementSnippet.value,
);

function recordMessage(
    direction: 'outbound' | 'inbound',
    candidate: unknown,
    typeHint: EmbedMessageType,
): void {
    const valid = isValidEmbedMessage(candidate, activeInstance.value, activeFormKey.value);
    eventSeq += 1;
    let payloadText = '';
    try {
        payloadText = JSON.stringify(candidate);
    } catch {
        payloadText = '[unserializable payload]';
    }
    eventLog.value = [
        {
            id: eventSeq,
            time: new Date().toLocaleTimeString(),
            direction,
            type: valid ? candidate.type : typeHint,
            valid,
            payload: payloadText,
        },
        ...eventLog.value.slice(0, 9),
    ];
}

function emitSimulatedEvent(type: EmbedMessageType): void {
    switch (type) {
        case 'ready':
            recordMessage(
                'outbound',
                createEmbedMessage(activeInstance.value, activeFormKey.value, 'ready', {
                    title: 'Embedded Intake',
                    locale: 'en',
                }),
                'ready',
            );
            return;
        case 'resize':
            recordMessage(
                'outbound',
                createEmbedMessage(activeInstance.value, activeFormKey.value, 'resize', {
                    height: 540,
                }),
                'resize',
            );
            return;
        case 'step-change':
            recordMessage(
                'outbound',
                createEmbedMessage(activeInstance.value, activeFormKey.value, 'step-change', {
                    step: 'details',
                    index: 1,
                }),
                'step-change',
            );
            return;
        case 'submit-success':
            recordMessage(
                'outbound',
                createEmbedMessage(activeInstance.value, activeFormKey.value, 'submit-success', {
                    reference: 'FB-2026-0042',
                    receipt: true,
                }),
                'submit-success',
            );
            return;
        case 'set-locale':
            recordMessage(
                'outbound',
                createEmbedMessage(activeInstance.value, activeFormKey.value, 'set-locale', {
                    locale: 'fr',
                }),
                'set-locale',
            );
            return;
        default:
            return;
    }
}

function handleWindowMessage(event: MessageEvent): void {
    if (!isOriginValid.value || event.origin !== originInput.value) {
        return;
    }
    if (!isValidEmbedMessage(event.data, activeInstance.value, activeFormKey.value)) {
        return;
    }
    recordMessage('inbound', event.data, event.data.type);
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

async function copySnippet(): Promise<void> {
    let ok = false;
    if (typeof navigator !== 'undefined' && navigator.clipboard?.writeText) {
        try {
            await navigator.clipboard.writeText(displayedSnippet.value);
            ok = true;
        } catch {
            ok = fallbackCopy(displayedSnippet.value);
        }
    } else {
        ok = fallbackCopy(displayedSnippet.value);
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

onMounted(() => {
    if (typeof window !== 'undefined') {
        window.addEventListener('message', handleWindowMessage);
    }
});

onBeforeUnmount(() => {
    isUnmounted = true;
    if (typeof window !== 'undefined') {
        window.removeEventListener('message', handleWindowMessage);
    }
    if (copyResetTimer !== null) {
        clearTimeout(copyResetTimer);
        copyResetTimer = null;
    }
});
</script>

<template>
    <Head title="Embeddable forms" />

    <div class="space-y-8">
        <header class="flex flex-wrap items-start justify-between gap-4">
            <div class="space-y-2">
                <h1 class="text-2xl font-semibold tracking-tight text-slate-900 dark:text-slate-100">
                    Embeddable forms
                </h1>
                <p class="max-w-2xl text-sm leading-relaxed text-slate-600 dark:text-slate-400">
                    Inspect the strict <code class="font-mono text-xs">{{ EMBED_MESSAGE_SOURCE }}</code>
                    v{{ EMBED_PROTOCOL_VERSION }} postMessage protocol from
                    <code class="font-mono text-xs">@eidos/form-builder-core/embed-protocol</code>,
                    validate origins and redirect URLs, and compare iframe vs. custom element embeds.
                </p>
            </div>

            <a
                v-if="safeEmbedHostUrl"
                :href="safeEmbedHostUrl"
                target="_blank"
                rel="noopener noreferrer"
                class="fb-touch-target inline-flex items-center gap-1.5 rounded-[var(--radius-fb-input)] border border-slate-300 bg-white px-3 py-1.5 text-xs font-medium text-slate-800 hover:bg-slate-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring dark:border-slate-700 dark:bg-slate-800 dark:text-slate-100 dark:hover:bg-slate-700"
            >
                <ExternalLink class="size-3.5" aria-hidden="true" />
                <span>Open standalone embed host</span>
            </a>
        </header>

        <div
            v-if="!isServerEmbedEnabled"
            role="note"
            class="space-y-1.5 rounded-lg border border-fb-warning/50 bg-fb-warning/10 px-4 py-3 text-xs text-fb-foreground"
        >
            <p class="font-semibold">
                Server-side embed routes are currently disabled (<code>embed.enabled = false</code>).
            </p>
            <p>
                Set <code class="font-mono">FORM_BUILDER_EMBED_ENABLED=true</code> in your environment
                to enable <code class="font-mono break-all">{{ activeEmbedEndpoint }}</code>
                <template v-if="safeEmbedSessionEndpoint">
                    and <code class="font-mono break-all">{{ safeEmbedSessionEndpoint }}</code>
                </template>
                for live iframe rendering in the standalone embed host.
            </p>
        </div>

        <div class="grid grid-cols-1 gap-6 lg:grid-cols-12">
            <section
                aria-labelledby="embed-validators-heading"
                class="space-y-4 rounded-lg border border-slate-200 bg-white p-5 lg:col-span-6 dark:border-slate-800 dark:bg-slate-900"
            >
                <div class="flex items-center gap-2">
                    <Shield class="size-4 text-fb-primary" aria-hidden="true" />
                    <h2
                        id="embed-validators-heading"
                        class="text-base font-semibold text-slate-900 dark:text-slate-100"
                    >
                        Protocol security validators
                    </h2>
                </div>

                <div class="space-y-1.5">
                    <label
                        :for="originInputId"
                        class="block text-xs font-medium text-slate-700 dark:text-slate-300"
                    >
                        Allowed parent origin
                    </label>
                    <input
                        :id="originInputId"
                        v-model="originInput"
                        type="text"
                        :aria-invalid="!isOriginValid ? 'true' : undefined"
                        :aria-describedby="originFeedbackId"
                        class="w-full rounded-[var(--radius-fb-input)] border border-slate-300 bg-white px-3 py-2 font-mono text-xs text-slate-900 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring dark:border-slate-700 dark:bg-slate-800 dark:text-slate-100"
                    />
                    <p
                        :id="originFeedbackId"
                        class="text-xs font-medium"
                        :class="isOriginValid ? 'text-fb-success' : 'text-fb-danger'"
                    >
                        {{
                            isOriginValid
                                ? 'Valid exact origin (no wildcard, credentials, path, or default port).'
                                : 'Rejected: use an exact http(s) origin without wildcards, paths, or default ports.'
                        }}
                    </p>
                </div>

                <div class="space-y-1.5">
                    <label
                        :for="redirectInputId"
                        class="block text-xs font-medium text-slate-700 dark:text-slate-300"
                    >
                        Candidate redirect URL
                    </label>
                    <input
                        :id="redirectInputId"
                        v-model="redirectInput"
                        type="text"
                        :aria-invalid="!isRedirectSafe ? 'true' : undefined"
                        :aria-describedby="redirectFeedbackId"
                        class="w-full rounded-[var(--radius-fb-input)] border border-slate-300 bg-white px-3 py-2 font-mono text-xs text-slate-900 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring dark:border-slate-700 dark:bg-slate-800 dark:text-slate-100"
                    />
                    <p
                        :id="redirectFeedbackId"
                        class="text-xs font-medium"
                        :class="isRedirectSafe ? 'text-fb-success' : 'text-fb-danger'"
                    >
                        {{
                            isRedirectSafe
                                ? 'Safe http(s) redirect target.'
                                : 'Blocked: only http(s) URLs without credentials or backslashes are allowed.'
                        }}
                    </p>
                </div>

                <div class="flex flex-wrap gap-2 pt-2">
                    <button
                        type="button"
                        class="fb-touch-target rounded-[var(--radius-fb-input)] border border-slate-300 bg-white px-3 py-1.5 text-xs font-medium text-slate-800 hover:bg-slate-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring dark:border-slate-700 dark:bg-slate-800 dark:text-slate-100 dark:hover:bg-slate-700"
                        @click="originInput = '*'"
                    >
                        Test wildcard (*)
                    </button>
                    <button
                        type="button"
                        class="fb-touch-target rounded-[var(--radius-fb-input)] border border-slate-300 bg-white px-3 py-1.5 text-xs font-medium text-slate-800 hover:bg-slate-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring dark:border-slate-700 dark:bg-slate-800 dark:text-slate-100 dark:hover:bg-slate-700"
                        @click="redirectInput = 'javascript:alert(1)'"
                    >
                        Test javascript: URL
                    </button>
                </div>
            </section>

            <section
                aria-labelledby="embed-snippet-heading"
                class="space-y-4 rounded-lg border border-slate-200 bg-white p-5 lg:col-span-6 dark:border-slate-800 dark:bg-slate-900"
            >
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div class="flex items-center gap-2">
                        <ExternalLink class="size-4 text-fb-primary" aria-hidden="true" />
                        <h2
                            id="embed-snippet-heading"
                            class="text-base font-semibold text-slate-900 dark:text-slate-100"
                        >
                            Embed snippet
                        </h2>
                    </div>

                    <div
                        role="group"
                        aria-label="Embed mode"
                        class="inline-flex rounded-md border border-slate-200 bg-slate-50 p-0.5 dark:border-slate-700 dark:bg-slate-800"
                    >
                        <button
                            type="button"
                            :aria-pressed="activeSnippet === 'iframe'"
                            class="rounded px-2.5 py-1 text-xs font-medium focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                            :class="
                                activeSnippet === 'iframe'
                                    ? 'bg-white text-slate-900 shadow-xs dark:bg-slate-900 dark:text-slate-100'
                                    : 'text-slate-600 hover:text-slate-900 dark:text-slate-400 dark:hover:text-slate-100'
                            "
                            @click="activeSnippet = 'iframe'"
                        >
                            iframe
                        </button>
                        <button
                            type="button"
                            :aria-pressed="activeSnippet === 'element'"
                            class="rounded px-2.5 py-1 text-xs font-medium focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                            :class="
                                activeSnippet === 'element'
                                    ? 'bg-white text-slate-900 shadow-xs dark:bg-slate-900 dark:text-slate-100'
                                    : 'text-slate-600 hover:text-slate-900 dark:text-slate-400 dark:hover:text-slate-100'
                            "
                            @click="activeSnippet = 'element'"
                        >
                            &lt;eidos-form&gt;
                        </button>
                    </div>
                </div>

                <pre
                    tabindex="0"
                    role="region"
                    aria-label="Generated embed code"
                    class="overflow-x-auto rounded-[var(--radius-fb-input)] border border-slate-200 bg-slate-50 p-3 font-mono text-xs text-slate-800 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring dark:border-slate-700 dark:bg-slate-800/70 dark:text-slate-200"
                ><code>{{ displayedSnippet }}</code></pre>

                <div class="flex flex-wrap items-center gap-3">
                    <button
                        type="button"
                        class="fb-touch-target inline-flex items-center gap-1.5 rounded-[var(--radius-fb-input)] bg-fb-primary px-3 py-1.5 text-xs font-medium text-fb-primary-foreground hover:opacity-90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                        @click="copySnippet"
                    >
                        <Check v-if="copyState === 'copied'" class="size-3.5" aria-hidden="true" />
                        <Copy v-else class="size-3.5" aria-hidden="true" />
                        <span>
                            {{
                                copyState === 'copied'
                                    ? 'Copied'
                                    : copyState === 'error'
                                      ? 'Copy failed'
                                      : 'Copy snippet'
                            }}
                        </span>
                    </button>
                    <span
                        role="status"
                        aria-live="polite"
                        aria-atomic="true"
                        class="text-xs text-slate-600 dark:text-slate-400"
                    >
                        {{ copyAnnouncement }}
                    </span>
                </div>
            </section>
        </div>

        <section
            aria-labelledby="embed-simulator-heading"
            class="space-y-4 rounded-lg border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900"
        >
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2
                        id="embed-simulator-heading"
                        class="text-base font-semibold text-slate-900 dark:text-slate-100"
                    >
                        Message protocol simulator
                    </h2>
                    <p class="text-xs text-slate-600 dark:text-slate-400">
                        Generates typed envelopes with <code class="font-mono">createEmbedMessage</code>
                        and verifies them using <code class="font-mono">isValidEmbedMessage</code>.
                    </p>
                </div>

                <div class="flex flex-wrap gap-2">
                    <button
                        v-for="msgType in (['ready', 'resize', 'step-change', 'submit-success', 'set-locale'] as const)"
                        :key="msgType"
                        type="button"
                        class="fb-touch-target rounded-[var(--radius-fb-input)] border border-slate-300 bg-white px-2.5 py-1 text-xs font-medium text-slate-800 hover:bg-slate-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring dark:border-slate-700 dark:bg-slate-800 dark:text-slate-100 dark:hover:bg-slate-700"
                        @click="emitSimulatedEvent(msgType)"
                    >
                        {{ msgType }}
                    </button>
                </div>
            </div>

            <div
                v-if="eventLog.length === 0"
                class="rounded-[var(--radius-fb-input)] border border-dashed border-slate-300 bg-slate-50 p-4 text-xs text-slate-600 dark:border-slate-700 dark:bg-slate-800/50 dark:text-slate-400"
            >
                No protocol messages recorded yet. Trigger an event above to inspect its validated
                envelope.
            </div>

            <ul v-else class="divide-y divide-slate-100 text-xs dark:divide-slate-800">
                <li
                    v-for="entry in eventLog"
                    :key="entry.id"
                    class="space-y-1 py-2.5"
                >
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="font-mono font-semibold text-slate-900 dark:text-slate-100">
                            {{ entry.type }}
                        </span>
                        <span
                            class="rounded-full border px-2 py-0.5 font-medium"
                            :class="
                                entry.valid
                                    ? 'border-fb-success/50 bg-fb-success/10 text-fb-foreground'
                                    : 'border-fb-danger/50 bg-fb-danger/10 text-fb-danger'
                            "
                        >
                            {{ entry.valid ? 'Valid' : 'Rejected' }}
                        </span>
                        <span class="text-slate-500 dark:text-slate-400">
                            {{ entry.direction }} · {{ entry.time }}
                        </span>
                    </div>
                    <code class="block break-all rounded bg-slate-50 px-2.5 py-1 font-mono text-[11px] text-slate-700 dark:bg-slate-800 dark:text-slate-300">
                        {{ entry.payload }}
                    </code>
                </li>
            </ul>
        </section>

        <section
            v-if="liveIframeSrc"
            aria-labelledby="embed-iframe-heading"
            class="space-y-3 rounded-lg border border-slate-200 bg-white p-5 dark:border-slate-800 dark:bg-slate-900"
        >
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2
                    id="embed-iframe-heading"
                    class="text-base font-semibold text-slate-900 dark:text-slate-100"
                >
                    Live iframe preview
                </h2>
                <a
                    v-if="safeEmbedHostUrl"
                    :href="safeEmbedHostUrl"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="text-xs font-medium text-fb-primary underline underline-offset-4 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                >
                    Open in standalone host
                </a>
            </div>
            <iframe
                :src="liveIframeSrc"
                title="Embedded form live preview"
                referrerpolicy="no-referrer"
                sandbox="allow-scripts allow-forms allow-same-origin"
                class="min-h-[420px] w-full rounded-[var(--radius-fb-input)] border border-slate-200 bg-fb-surface dark:border-slate-700"
            />
        </section>

        <section
            v-else-if="props.form"
            aria-labelledby="embed-inline-form-heading"
            class="space-y-3 rounded-lg border border-slate-200 bg-fb-surface p-5 sm:p-6 dark:border-slate-800"
        >
            <h2
                id="embed-inline-form-heading"
                class="text-base font-semibold text-slate-900 dark:text-slate-100"
            >
                Inline embedded schema preview
            </h2>
            <FormRenderer :schema="props.form" :base-heading-level="3" />
        </section>
    </div>
</template>
