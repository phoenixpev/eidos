import {
    computed,
    getCurrentScope,
    onScopeDispose,
    readonly,
    ref,
    shallowRef,
    toValue,
    watch,
    type ComputedRef,
    type MaybeRefOrGetter,
    type Ref,
} from 'vue';
import { formFetch, FormHttpError, isAbortError, LOCALE_HEADER } from '../engine/http';
import { sanitizeSameOriginUrl } from '../engine/urlSafety';
import type {
    I18nSchema,
    LocaleOption,
    LocaleOverlay,
    TextDirection,
    UxEmitEvent,
} from '../types/ux';

const BCP47_RE = /^[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8})*$/;
const FALLBACK_RTL_LOCALES = new Set<string>(['ar', 'he', 'fa', 'ur']);

export function isValidLocaleCode(code: string | null | undefined): code is string {
    return typeof code === 'string' && code.length >= 2 && code.length <= 32 && BCP47_RE.test(code);
}

function inferDirection(code: string): TextDirection {
    const primary = code.split('-')[0]?.toLowerCase() ?? '';
    return FALLBACK_RTL_LOCALES.has(primary) ? 'rtl' : 'ltr';
}

function buildOverlayEndpoint(template: string, locale: string): string | null {
    const encoded = encodeURIComponent(locale);
    const raw = template.includes('{locale}')
        ? template.replace('{locale}', encoded)
        : `${template.replace(/\/+$/, '')}/${encoded}`;
    return sanitizeSameOriginUrl(raw);
}

export interface LocaleSwitchResult {
    ok: boolean;
    status: 'applied' | 'structure_mismatch' | 'unavailable' | 'aborted' | 'error';
    overlay?: LocaleOverlay;
    error?: string;
}

export interface UseLocaleOptions {
    i18n: MaybeRefOrGetter<I18nSchema | null | undefined>;
    structureHash?: MaybeRefOrGetter<string | null | undefined>;
    getContextToken?: () => string | null | undefined;
    targetEl?: MaybeRefOrGetter<HTMLElement | null | undefined>;
    syncDocument?: MaybeRefOrGetter<boolean>;
    fetchImpl?: typeof fetch;
    onApplyOverlay?: (overlay: LocaleOverlay) => void;
    onStructureMismatch?: (locale: string) => void | Promise<void>;
    onRehydrateRemote?: (locale: string) => void | Promise<void>;
    onRevalidateErrored?: (locale: string) => void | Promise<void>;
    emitEvent?: UxEmitEvent;
}

export interface UseLocaleReturn {
    locale: Readonly<Ref<string>>;
    dir: Readonly<Ref<TextDirection>>;
    isRtl: ComputedRef<boolean>;
    available: ComputedRef<LocaleOption[]>;
    switcherVisible: ComputedRef<boolean>;
    switching: Readonly<Ref<boolean>>;
    error: Readonly<Ref<string | null>>;
    messages: Readonly<Ref<Record<string, string>>>;
    announcement: Readonly<Ref<string>>;
    localeHeader: ComputedRef<Record<string, string>>;
    rootAttrs: ComputedRef<{ lang: string; dir: TextDirection }>;
    t: (key: string, fallback?: string) => string;
    switchTo: (nextLocale: string) => Promise<LocaleSwitchResult>;
    abort: () => void;
}

export function useLocale(options: UseLocaleOptions): UseLocaleReturn {
    const config = computed<I18nSchema | null>(() => toValue(options.i18n) ?? null);
    const locale = shallowRef<string>(config.value?.locale ?? 'en');
    const dir = shallowRef<TextDirection>(config.value?.dir ?? inferDirection(locale.value));
    const switching = shallowRef<boolean>(false);
    const error = shallowRef<string | null>(null);
    const messages = ref<Record<string, string>>({});
    const announcement = shallowRef<string>('');

    let activeController: AbortController | null = null;
    let requestSeq = 0;

    const available = computed<LocaleOption[]>(() => config.value?.available ?? []);
    const switcherVisible = computed<boolean>(
        () => config.value?.switcher === true && available.value.length > 1,
    );
    const isRtl = computed<boolean>(() => dir.value === 'rtl');
    const localeHeader = computed<Record<string, string>>(() => {
        const headers: Record<string, string> = {};
        if (isValidLocaleCode(locale.value)) {
            headers[LOCALE_HEADER] = locale.value;
        }
        return headers;
    });
    const rootAttrs = computed<{ lang: string; dir: TextDirection }>(() => ({
        lang: locale.value,
        dir: dir.value,
    }));

    function applyDomAttributes(nextLocale: string, nextDir: TextDirection): void {
        const el = toValue(options.targetEl);
        if (el) {
            el.setAttribute('lang', nextLocale);
            el.setAttribute('dir', nextDir);
        }
        if (toValue(options.syncDocument) === true && typeof document !== 'undefined') {
            document.documentElement.setAttribute('lang', nextLocale);
            document.documentElement.setAttribute('dir', nextDir);
        }
    }

    watch(
        config,
        (next) => {
            if (!next) {
                return;
            }
            if (isValidLocaleCode(next.locale)) {
                locale.value = next.locale;
                dir.value = next.dir === 'rtl' ? 'rtl' : 'ltr';
                applyDomAttributes(locale.value, dir.value);
            }
        },
        { immediate: true },
    );

    watch(
        () => toValue(options.targetEl),
        () => {
            applyDomAttributes(locale.value, dir.value);
        },
    );

    function abort(): void {
        if (activeController) {
            activeController.abort();
            activeController = null;
        }
    }

    if (getCurrentScope()) {
        onScopeDispose(() => {
            abort();
        });
    }

    function t(key: string, fallback?: string): string {
        const mapped = messages.value[key];
        return typeof mapped === 'string' && mapped.length > 0 ? mapped : (fallback ?? key);
    }

    async function switchTo(nextLocale: string): Promise<LocaleSwitchResult> {
        const currentConfig = config.value;
        if (!currentConfig || !isValidLocaleCode(nextLocale)) {
            error.value = 'Selected language is not available.';
            return { ok: false, status: 'unavailable', error: error.value };
        }

        const matchedOption = currentConfig.available.find((item) => item.code === nextLocale);
        if (!matchedOption) {
            error.value = 'Selected language is not available.';
            return { ok: false, status: 'unavailable', error: error.value };
        }

        if (nextLocale === locale.value) {
            return { ok: true, status: 'applied' };
        }

        const endpoint = buildOverlayEndpoint(currentConfig.endpoint, nextLocale);
        if (!endpoint) {
            error.value = 'Invalid locale endpoint.';
            return { ok: false, status: 'error', error: error.value };
        }

        abort();
        const controller = new AbortController();
        activeController = controller;
        const seq = ++requestSeq;

        switching.value = true;
        error.value = null;

        try {
            const contextToken = options.getContextToken?.() ?? undefined;
            const overlay = await formFetch<LocaleOverlay>(endpoint, {
                method: 'GET',
                contextToken,
                locale: nextLocale,
                signal: controller.signal,
                fetchImpl: options.fetchImpl,
            });

            if (seq !== requestSeq) {
                return { ok: false, status: 'aborted' };
            }

            const expectedHash = toValue(options.structureHash);
            if (
                typeof expectedHash === 'string' &&
                expectedHash.length > 0 &&
                typeof overlay.structureHash === 'string' &&
                overlay.structureHash.length > 0 &&
                overlay.structureHash !== expectedHash
            ) {
                await options.onStructureMismatch?.(nextLocale);
                return { ok: false, status: 'structure_mismatch' };
            }

            const previousLocale = locale.value;
            const resolvedDir: TextDirection =
                overlay.dir === 'rtl' || overlay.dir === 'ltr'
                    ? overlay.dir
                    : inferDirection(nextLocale);

            locale.value = nextLocale;
            dir.value = resolvedDir;
            messages.value = { ...(overlay.messages ?? {}) };
            applyDomAttributes(nextLocale, resolvedDir);

            options.onApplyOverlay?.(overlay);
            await Promise.all([
                options.onRehydrateRemote?.(nextLocale),
                options.onRevalidateErrored?.(nextLocale),
            ]);

            if (seq === requestSeq) {
                announcement.value = `Language changed to ${matchedOption.endonym}`;
                options.emitEvent?.('locale-change', {
                    from: previousLocale,
                    to: nextLocale,
                });
            }

            return { ok: true, status: 'applied', overlay };
        } catch (err) {
            if (seq !== requestSeq || isAbortError(err)) {
                return { ok: false, status: 'aborted' };
            }
            if (
                err instanceof FormHttpError &&
                err.status === 409 &&
                err.code === 'structure_mismatch'
            ) {
                await options.onStructureMismatch?.(nextLocale);
                return { ok: false, status: 'structure_mismatch' };
            }
            if (err instanceof FormHttpError && err.status === 404) {
                error.value = 'Selected language is not available.';
                return { ok: false, status: 'unavailable', error: error.value };
            }
            error.value = err instanceof Error ? err.message : 'Unable to switch language.';
            return { ok: false, status: 'error', error: error.value };
        } finally {
            if (seq === requestSeq) {
                switching.value = false;
                activeController = null;
            }
        }
    }

    return {
        locale: readonly(locale),
        dir: readonly(dir),
        isRtl,
        available,
        switcherVisible,
        switching: readonly(switching),
        error: readonly(error),
        messages: readonly(messages),
        announcement: readonly(announcement),
        localeHeader,
        rootAttrs,
        t,
        switchTo,
        abort,
    };
}
