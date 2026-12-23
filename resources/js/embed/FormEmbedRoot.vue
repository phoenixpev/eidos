<script setup lang="ts">
import { ConfigProvider } from 'reka-ui';
import {
    computed,
    getCurrentInstance,
    onBeforeUnmount,
    onMounted,
    shallowRef,
    useTemplateRef,
    watch,
} from 'vue';
import FormBrandLogo from '../components/ux/FormBrandLogo.vue';
import FormLocaleSwitcher from '../components/ux/FormLocaleSwitcher.vue';
import { useBranding } from '../composables/useBranding';
import { isSafeEmbedRedirectUrl, isValidEmbedOrigin } from '../composables/useEmbedBridge';
import { isValidLocaleCode, useLocale } from '../composables/useLocale';
import { isAbortError, LOCALE_HEADER } from '../engine/http';
import { isSafeKey } from '../engine/path';
import type { EmbedSessionResponse, FormSchemaWithUx, TextDirection } from '../types/ux';

const SAFE_FORM_KEY_RE = /^[A-Za-z0-9_-]{1,120}$/;

const {
    form,
    src,
    routePrefix = '_form-builder',
    locale = undefined,
    token = undefined,
    nonce = undefined,
    consent = false,
} = defineProps<{
    form: string;
    src: string;
    routePrefix?: string;
    locale?: string;
    token?: string;
    nonce?: string;
    consent?: boolean;
}>();

const instance = getCurrentInstance();
const portalEl = useTemplateRef<HTMLElement>('portalEl');
const rootEl = useTemplateRef<HTMLElement>('rootEl');

function resolveHostElement(): HTMLElement | null {
    const el = rootEl.value;
    if (el) {
        const root = el.getRootNode();
        if (
            typeof ShadowRoot !== 'undefined' &&
            root instanceof ShadowRoot &&
            root.host instanceof HTMLElement
        ) {
            return root.host;
        }
        return el;
    }
    const vnodeEl: unknown = instance?.vnode.el;
    return vnodeEl instanceof HTMLElement ? vnodeEl : null;
}

const loading = shallowRef<boolean>(false);
const errorMessage = shallowRef<string | null>(null);
const schema = shallowRef<FormSchemaWithUx | null>(null);
const embedSession = shallowRef<string | null>(null);

let activeController: AbortController | null = null;

const appOrigin = computed<string | null>(() => {
    try {
        const parsed = new URL(src);
        if (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') {
            return null;
        }
        if (parsed.username !== '' || parsed.password !== '') {
            return null;
        }
        return isValidEmbedOrigin(parsed.origin) ? parsed.origin : null;
    } catch {
        return null;
    }
});

const branding = useBranding({
    branding: () => schema.value?.ui?.branding ?? null,
    rootEl: () => rootEl.value,
});

const localeState = useLocale({
    i18n: () => schema.value?.i18n ?? null,
    structureHash: () => schema.value?.structureHash ?? null,
    getContextToken: () => schema.value?.contextToken ?? null,
    onStructureMismatch: () => fetchSession(localeState.locale.value),
});

const effectiveDir = computed<TextDirection>(() => localeState.dir.value);
const effectiveLocale = computed<string>(() => localeState.locale.value || locale || 'en');

const rootAttrs = computed(() => ({
    lang: effectiveLocale.value,
    dir: effectiveDir.value,
    'data-fb-dark': branding.isDark.value ? 'true' : undefined,
}));

function dispatchHostEvent(name: string, detail: Record<string, unknown>): void {
    const target = resolveHostElement();
    if (!target) {
        return;
    }
    if (
        name === 'redirect' &&
        (typeof detail.url !== 'string' || !isSafeEmbedRedirectUrl(detail.url))
    ) {
        return;
    }
    target.dispatchEvent(
        new CustomEvent(name, {
            detail,
            bubbles: true,
            composed: true,
        }),
    );
}

function collectHostPrefill(): Record<string, string> {
    const out: Record<string, string> = {};
    const el = resolveHostElement();
    if (!el) {
        return out;
    }
    for (const attr of Array.from(el.attributes)) {
        if (!attr.name.startsWith('prefill-')) {
            continue;
        }
        const key = attr.name.slice('prefill-'.length);
        if (isSafeKey(key)) {
            out[key] = attr.value;
        }
    }
    return out;
}

async function fetchSession(requestedLocale?: string): Promise<void> {
    if (!appOrigin.value || !SAFE_FORM_KEY_RE.test(form)) {
        errorMessage.value = 'Invalid embed configuration.';
        return;
    }
    if (typeof window === 'undefined') {
        return;
    }

    activeController?.abort();
    const controller = new AbortController();
    activeController = controller;
    loading.value = true;
    errorMessage.value = null;

    const cleanPrefix = routePrefix.replace(/^\/+|\/+$/g, '');
    const sessionUrl = `${appOrigin.value}/${cleanPrefix}/${encodeURIComponent(form)}/embed/session`;
    const activeLocale = requestedLocale ?? locale;

    try {
        const headers: Record<string, string> = {
            Accept: 'application/json',
            'Content-Type': 'application/json',
        };
        const safeLocale = isValidLocaleCode(activeLocale) ? activeLocale : null;
        if (safeLocale) {
            headers[LOCALE_HEADER] = safeLocale;
        }
        if (embedSession.value) {
            headers['X-Form-Embed-Session'] = embedSession.value;
        }

        // Stateless cookieless CORS fetch: never send credentials/cookies.
        const response = await fetch(sessionUrl, {
            method: 'POST',
            headers,
            credentials: 'omit',
            body: JSON.stringify({
                origin: window.location.origin,
                ...(safeLocale ? { locale: safeLocale } : {}),
                ...(token ? { token } : {}),
                ...(schema.value?.contextToken ? { contextToken: schema.value.contextToken } : {}),
            }),
            signal: controller.signal,
        });

        if (!response.ok) {
            errorMessage.value =
                response.status === 403
                    ? 'This form is not authorized to embed on this domain.'
                    : response.status === 401
                      ? 'Your embed session has expired.'
                      : 'Unable to load embedded form.';
            dispatchHostEvent('submit-error', { code: `http_${response.status}` });
            return;
        }

        const data = (await response.json()) as EmbedSessionResponse;
        if (controller.signal.aborted) {
            return;
        }
        schema.value = data.schema;
        embedSession.value = data.embedSession;
        dispatchHostEvent('ready', {
            title: data.schema.id,
            locale: data.schema.i18n?.locale ?? activeLocale ?? 'en',
            prefill: collectHostPrefill(),
            consent,
        });
    } catch (err) {
        if (!isAbortError(err)) {
            errorMessage.value = 'Network error while loading form.';
            dispatchHostEvent('submit-error', { code: 'network_error' });
        }
    } finally {
        if (activeController === controller) {
            activeController = null;
            loading.value = false;
        }
    }
}

watch(
    () => [form, src, locale, token],
    ([nextForm, nextSrc], [prevForm, prevSrc]) => {
        if (nextForm !== prevForm || nextSrc !== prevSrc) {
            schema.value = null;
            embedSession.value = null;
        }
        void fetchSession(locale);
    },
);

onMounted(() => {
    void fetchSession(locale);
});

onBeforeUnmount(() => {
    activeController?.abort();
    activeController = null;
});

defineExpose({
    schema,
    embedSession,
    refreshSession: () => fetchSession(effectiveLocale.value),
    portalEl,
});
</script>

<template>
    <ConfigProvider
        :dir="effectiveDir"
        :locale="effectiveLocale"
        :nonce="nonce"
        :teleport-to="portalEl ?? undefined"
    >
        <div
            ref="rootEl"
            data-slot="form-root"
            :data-form-id="schema?.id ?? form"
            v-bind="rootAttrs"
            :style="branding.rootStyle.value"
            class="bg-fb-surface text-fb-foreground relative rounded-[var(--radius-fb-card)] p-4 text-start"
        >
            <div
                v-if="branding.logo.value || localeState.switcherVisible.value"
                class="mb-4 flex flex-wrap items-center justify-between gap-3"
            >
                <FormBrandLogo :logo="branding.logo.value" :above-fold="true" />
                <FormLocaleSwitcher
                    v-if="localeState.switcherVisible.value"
                    :locale="localeState.locale.value"
                    :available="localeState.available.value"
                    :switching="localeState.switching.value"
                    :announcement="localeState.announcement.value"
                    :teleport-to="portalEl ?? undefined"
                    @change="localeState.switchTo"
                />
            </div>

            <div v-if="loading && !schema" aria-busy="true" class="space-y-3">
                <span class="sr-only">Loading form</span>
                <div class="bg-fb-surface-muted h-6 w-1/3 rounded motion-safe:animate-pulse" />
                <div class="bg-fb-surface-muted h-10 w-full rounded motion-safe:animate-pulse" />
                <div class="bg-fb-surface-muted h-10 w-full rounded motion-safe:animate-pulse" />
            </div>

            <div
                v-else-if="errorMessage"
                role="alert"
                class="border-fb-danger bg-fb-danger/10 text-fb-foreground space-y-2 rounded-[var(--radius-fb-input)] border p-4 text-sm"
            >
                <p>{{ errorMessage }}</p>
                <button
                    type="button"
                    class="border-fb-border bg-fb-surface rounded-[var(--radius-fb-input)] border px-3 py-1.5 text-xs font-medium"
                    @click="fetchSession(effectiveLocale)"
                >
                    Retry
                </button>
            </div>

            <div v-else-if="schema">
                <slot
                    :schema="schema"
                    :embed-session="embedSession"
                    :portal-el="portalEl"
                    :refresh-session="() => fetchSession(effectiveLocale)"
                    :dispatch-host-event="dispatchHostEvent"
                />
            </div>

            <!-- Reka UI Teleport target kept inside the Shadow DOM encapsulation boundary. -->
            <div ref="portalEl" data-slot="embed-portal" />
        </div>
    </ConfigProvider>
</template>
