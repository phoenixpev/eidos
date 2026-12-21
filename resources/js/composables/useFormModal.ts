import { getCurrentScope, onScopeDispose, readonly, shallowRef, type Ref } from 'vue';
import { formFetch, isAbortError } from '../engine/http';
import { isPlainObject } from '../engine/path';
import { buildQueryParamUrl, sanitizeSameOriginUrl } from '../engine/urlSafety';
import type { FormSchema } from '../types';

export interface LazySchemaRequest {
    url: string;
    token: string;
}

export interface RoutableModalConfig {
    url?: string;
    baseUrl?: string;
    historyMode?: 'push' | 'replace';
    openOnMatch?: boolean;
    queryParam?: string;
    queryValue?: string;
}

export interface UseFormModalOptions {
    schema?: FormSchema | null;
    lazy?: LazySchemaRequest | null;
    dirtyGuard?: boolean;
    routable?: RoutableModalConfig | null;
    onClosed?: () => void;
}

export interface UseFormModalReturn {
    isOpen: Readonly<Ref<boolean>>;
    schema: Readonly<Ref<FormSchema | null>>;
    loading: Readonly<Ref<boolean>>;
    error: Readonly<Ref<string | null>>;
    isDirty: Readonly<Ref<boolean>>;
    showDiscardConfirm: Readonly<Ref<boolean>>;
    open: (override?: { schema?: FormSchema; lazy?: LazySchemaRequest }) => Promise<void>;
    retry: () => Promise<void>;
    requestClose: () => void;
    forceClose: () => void;
    confirmDiscardClose: () => void;
    cancelDiscardClose: () => void;
    setDirty: (dirty: boolean) => void;
}

interface EidosHistoryMeta {
    id: string;
    open: boolean;
    baseUrl: string | null;
}

let modalInstanceCounter = 0;

function readHistoryStateRecord(): Record<string, unknown> {
    if (typeof window === 'undefined' || !isPlainObject(window.history.state)) {
        return {};
    }
    return { ...window.history.state };
}

function readEidosMeta(): EidosHistoryMeta | null {
    if (typeof window === 'undefined' || !isPlainObject(window.history.state)) {
        return null;
    }
    const raw = window.history.state.__eidosModal;
    if (!isPlainObject(raw) || typeof raw.id !== 'string' || typeof raw.open !== 'boolean') {
        return null;
    }
    return {
        id: raw.id,
        open: raw.open,
        baseUrl: typeof raw.baseUrl === 'string' ? sanitizeSameOriginUrl(raw.baseUrl) : null,
    };
}

function warnUnsafeUrl(label: string, rawUrl: string): void {
    if (
        typeof console !== 'undefined' &&
        typeof process !== 'undefined' &&
        process.env?.NODE_ENV !== 'production'
    ) {
        console.warn(`[@eidos/laravel-forms] Ignoring unsafe routable modal ${label}: ${rawUrl}`);
    }
}

export function useFormModal(options: UseFormModalOptions = {}): UseFormModalReturn {
    const isOpen = shallowRef(false);
    const schema = shallowRef<FormSchema | null>(options.schema ?? null);
    const loading = shallowRef(false);
    const error = shallowRef<string | null>(null);
    const isDirty = shallowRef(false);
    const showDiscardConfirm = shallowRef(false);

    const instanceId = `eidos-modal-${++modalInstanceCounter}`;
    const routable = options.routable ?? null;
    let pushedBySelf = false;
    let capturedBaseUrl: string | null = null;
    let lastLazyRequest: LazySchemaRequest | null = options.lazy ?? null;
    let activeAbort: AbortController | null = null;
    let fetchSeq = 0;
    let disposed = false;

    function abortFetch(): void {
        if (activeAbort) {
            activeAbort.abort();
            activeAbort = null;
        }
    }

    function isOwnHistoryEntry(): boolean {
        const meta = readEidosMeta();
        return meta !== null && meta.id === instanceId && meta.open;
    }

    function resolveTargetModalUrl(cfg: RoutableModalConfig): string | null {
        if (cfg.url !== undefined && cfg.url !== '') {
            const safe = sanitizeSameOriginUrl(cfg.url);
            if (safe === null) {
                warnUnsafeUrl('url', cfg.url);
            }
            return safe;
        }
        if (cfg.queryParam && typeof window !== 'undefined') {
            return buildQueryParamUrl(window.location.href, cfg.queryParam, cfg.queryValue ?? '1');
        }
        return null;
    }

    function resolveSafeBaseUrl(cfg: RoutableModalConfig): string | null {
        if (cfg.baseUrl !== undefined && cfg.baseUrl !== '') {
            const safe = sanitizeSameOriginUrl(cfg.baseUrl);
            if (safe === null) {
                warnUnsafeUrl('baseUrl', cfg.baseUrl);
            } else {
                return safe;
            }
        }
        if (capturedBaseUrl !== null) {
            return sanitizeSameOriginUrl(capturedBaseUrl);
        }
        if (cfg.queryParam && typeof window !== 'undefined') {
            return buildQueryParamUrl(window.location.href, cfg.queryParam, null);
        }
        return null;
    }

    function matchesCurrentLocation(cfg: RoutableModalConfig): boolean {
        if (typeof window === 'undefined') {
            return false;
        }
        if (cfg.url !== undefined && cfg.url !== '') {
            const safeTarget = sanitizeSameOriginUrl(cfg.url);
            const safeCurrent = sanitizeSameOriginUrl(window.location.href);
            if (safeTarget === null || safeCurrent === null) {
                return false;
            }
            try {
                const origin = window.location.origin;
                const targetParsed = new URL(safeTarget, origin);
                const currentParsed = new URL(safeCurrent, origin);
                return (
                    currentParsed.pathname === targetParsed.pathname &&
                    currentParsed.search === targetParsed.search &&
                    (targetParsed.hash === '' || currentParsed.hash === targetParsed.hash)
                );
            } catch {
                return false;
            }
        }
        if (cfg.queryParam) {
            const params = new URLSearchParams(window.location.search);
            const actual = params.get(cfg.queryParam);
            if (cfg.queryValue !== undefined) {
                return actual === cfg.queryValue;
            }
            return actual !== null && actual.length > 0;
        }
        return false;
    }

    function syncHistoryOnOpen(): void {
        if (!routable || typeof window === 'undefined') {
            return;
        }
        const targetUrl = resolveTargetModalUrl(routable);
        if (targetUrl === null) {
            return;
        }

        if (isOwnHistoryEntry()) {
            return;
        }

        const alreadyAtTarget = matchesCurrentLocation(routable);
        if (!alreadyAtTarget) {
            capturedBaseUrl = sanitizeSameOriginUrl(window.location.href);
        } else if (routable.queryParam && !routable.url) {
            capturedBaseUrl = buildQueryParamUrl(window.location.href, routable.queryParam, null);
        }

        const baseForMeta = resolveSafeBaseUrl(routable);
        const nextState: Record<string, unknown> = {
            ...readHistoryStateRecord(),
            __eidosModal: {
                id: instanceId,
                open: true,
                baseUrl: baseForMeta,
            } satisfies EidosHistoryMeta,
        };

        const mode = routable.historyMode ?? 'push';
        if (mode === 'push' && !alreadyAtTarget) {
            window.history.pushState(nextState, '', targetUrl);
            pushedBySelf = true;
        } else {
            window.history.replaceState(nextState, '', targetUrl);
            pushedBySelf = false;
        }
    }

    function syncHistoryOnClose(): void {
        if (!routable || typeof window === 'undefined') {
            return;
        }

        // Only unwind via history.back() when THIS instance pushed the current entry.
        if (pushedBySelf && isOwnHistoryEntry()) {
            pushedBySelf = false;
            window.history.back();
            return;
        }

        pushedBySelf = false;
        if (matchesCurrentLocation(routable) || isOwnHistoryEntry()) {
            const safeBase = resolveSafeBaseUrl(routable);
            if (safeBase !== null) {
                const nextState = readHistoryStateRecord();
                delete nextState.__eidosModal;
                window.history.replaceState(nextState, '', safeBase);
            }
        }
    }

    async function loadSchema(req: LazySchemaRequest): Promise<FormSchema | null> {
        const safeUrl = sanitizeSameOriginUrl(req.url);
        if (safeUrl === null) {
            warnUnsafeUrl('lazy url', req.url);
            abortFetch();
            fetchSeq += 1;
            loading.value = false;
            schema.value = null;
            error.value = 'Unsafe form schema URL.';
            return null;
        }

        abortFetch();
        const controller = new AbortController();
        activeAbort = controller;
        const seq = ++fetchSeq;
        loading.value = true;
        error.value = null;

        try {
            const loaded = await formFetch<FormSchema>(safeUrl, {
                method: 'GET',
                contextToken: req.token,
                signal: controller.signal,
            });
            if (disposed || seq !== fetchSeq) {
                return null;
            }
            schema.value = loaded;
            return loaded;
        } catch (err) {
            if (disposed || seq !== fetchSeq) {
                return null;
            }
            if (isAbortError(err)) {
                return null;
            }
            error.value = err instanceof Error ? err.message : 'Unable to load form schema.';
            return null;
        } finally {
            if (!disposed && seq === fetchSeq) {
                loading.value = false;
                if (activeAbort === controller) {
                    activeAbort = null;
                }
            }
        }
    }

    async function openInternal(
        override: { schema?: FormSchema; lazy?: LazySchemaRequest } | undefined,
        skipHistorySync: boolean,
    ): Promise<void> {
        showDiscardConfirm.value = false;
        isDirty.value = false;
        error.value = null;
        isOpen.value = true;

        if (!skipHistorySync) {
            syncHistoryOnOpen();
        }

        if (override?.schema) {
            abortFetch();
            fetchSeq += 1;
            loading.value = false;
            schema.value = override.schema;
            return;
        }

        const lazyReq = override?.lazy ?? lastLazyRequest;
        if (lazyReq) {
            lastLazyRequest = lazyReq;
            schema.value = null;
            await loadSchema(lazyReq);
        }
    }

    async function open(override?: { schema?: FormSchema; lazy?: LazySchemaRequest }): Promise<void> {
        await openInternal(override, false);
    }

    async function retry(): Promise<void> {
        if (!lastLazyRequest) {
            return;
        }
        await loadSchema(lastLazyRequest);
    }

    function forceCloseInternal(fromPopstate: boolean): void {
        abortFetch();
        fetchSeq += 1;
        loading.value = false;
        showDiscardConfirm.value = false;
        isDirty.value = false;
        isOpen.value = false;
        if (!fromPopstate) {
            syncHistoryOnClose();
        } else {
            pushedBySelf = false;
        }
        options.onClosed?.();
    }

    function forceClose(): void {
        forceCloseInternal(false);
    }

    function requestClose(): void {
        const guardEnabled = options.dirtyGuard ?? schema.value?.ui.dirtyGuard ?? true;
        if (guardEnabled && isDirty.value) {
            showDiscardConfirm.value = true;
            return;
        }
        forceCloseInternal(false);
    }

    function confirmDiscardClose(): void {
        forceCloseInternal(false);
    }

    function cancelDiscardClose(): void {
        showDiscardConfirm.value = false;
    }

    function setDirty(dirty: boolean): void {
        isDirty.value = dirty;
    }

    function handlePopstate(): void {
        if (disposed || !routable || typeof window === 'undefined') {
            return;
        }
        const matched = matchesCurrentLocation(routable) || isOwnHistoryEntry();
        if (!matched && isOpen.value) {
            const guardEnabled = options.dirtyGuard ?? schema.value?.ui.dirtyGuard ?? true;
            if (guardEnabled && isDirty.value) {
                const targetUrl = resolveTargetModalUrl(routable);
                if (targetUrl !== null) {
                    const nextState: Record<string, unknown> = {
                        ...readHistoryStateRecord(),
                        __eidosModal: {
                            id: instanceId,
                            open: true,
                            baseUrl: resolveSafeBaseUrl(routable),
                        } satisfies EidosHistoryMeta,
                    };
                    window.history.pushState(nextState, '', targetUrl);
                    pushedBySelf = true;
                }
                showDiscardConfirm.value = true;
                return;
            }
            forceCloseInternal(true);
            return;
        }

        if (matched && !isOpen.value) {
            const meta = readEidosMeta();
            if (meta?.baseUrl) {
                capturedBaseUrl = meta.baseUrl;
            }
            pushedBySelf = isOwnHistoryEntry();
            void openInternal(undefined, true);
        }
    }

    if (routable && typeof window !== 'undefined') {
        window.addEventListener('popstate', handlePopstate);

        if ((routable.openOnMatch ?? true) && matchesCurrentLocation(routable)) {
            const meta = readEidosMeta();
            if (meta?.baseUrl) {
                capturedBaseUrl = meta.baseUrl;
            } else if (routable.queryParam && !routable.url) {
                capturedBaseUrl = buildQueryParamUrl(
                    window.location.href,
                    routable.queryParam,
                    null,
                );
            }
            void openInternal(undefined, true);
        }
    }

    if (getCurrentScope()) {
        onScopeDispose(() => {
            disposed = true;
            abortFetch();
            if (routable && typeof window !== 'undefined') {
                window.removeEventListener('popstate', handlePopstate);
            }
        });
    }

    return {
        isOpen: readonly(isOpen),
        schema: readonly(schema) as Readonly<Ref<FormSchema | null>>,
        loading: readonly(loading),
        error: readonly(error),
        isDirty: readonly(isDirty),
        showDiscardConfirm: readonly(showDiscardConfirm),
        open,
        retry,
        requestClose,
        forceClose,
        confirmDiscardClose,
        cancelDiscardClose,
        setDirty,
    };
}
