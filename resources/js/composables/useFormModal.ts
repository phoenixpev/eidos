import { getCurrentScope, onScopeDispose, readonly, shallowRef, type Ref } from 'vue';
import { formFetch, isAbortError } from '../engine/http';
import type { FormSchema } from '../types';

export interface LazySchemaRequest {
    url: string;
    token: string;
}

export interface UseFormModalOptions {
    schema?: FormSchema | null;
    lazy?: LazySchemaRequest | null;
    dirtyGuard?: boolean;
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

export function useFormModal(options: UseFormModalOptions = {}): UseFormModalReturn {
    const isOpen = shallowRef(false);
    const schema = shallowRef<FormSchema | null>(options.schema ?? null);
    const loading = shallowRef(false);
    const error = shallowRef<string | null>(null);
    const isDirty = shallowRef(false);
    const showDiscardConfirm = shallowRef(false);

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

    function buildSchemaUrl(req: LazySchemaRequest): string {
        const separator = req.url.includes('?') ? '&' : '?';
        return `${req.url}${separator}token=${encodeURIComponent(req.token)}`;
    }

    async function loadSchema(req: LazySchemaRequest): Promise<FormSchema | null> {
        abortFetch();
        const controller = new AbortController();
        activeAbort = controller;
        const seq = ++fetchSeq;
        loading.value = true;
        error.value = null;

        try {
            const loaded = await formFetch<FormSchema>(buildSchemaUrl(req), {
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

    async function open(override?: { schema?: FormSchema; lazy?: LazySchemaRequest }): Promise<void> {
        showDiscardConfirm.value = false;
        isDirty.value = false;
        error.value = null;
        isOpen.value = true;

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

    async function retry(): Promise<void> {
        if (!lastLazyRequest) {
            return;
        }
        await loadSchema(lastLazyRequest);
    }

    function forceClose(): void {
        abortFetch();
        fetchSeq += 1;
        loading.value = false;
        showDiscardConfirm.value = false;
        isDirty.value = false;
        isOpen.value = false;
        options.onClosed?.();
    }

    function requestClose(): void {
        const guardEnabled = options.dirtyGuard ?? schema.value?.ui.dirtyGuard ?? true;
        if (guardEnabled && isDirty.value) {
            showDiscardConfirm.value = true;
            return;
        }
        forceClose();
    }

    function confirmDiscardClose(): void {
        forceClose();
    }

    function cancelDiscardClose(): void {
        showDiscardConfirm.value = false;
    }

    function setDirty(dirty: boolean): void {
        isDirty.value = dirty;
    }

    if (getCurrentScope()) {
        onScopeDispose(() => {
            disposed = true;
            abortFetch();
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
