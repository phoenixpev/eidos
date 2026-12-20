import {
    getCurrentScope,
    onMounted,
    onScopeDispose,
    readonly,
    shallowRef,
    toValue,
    type MaybeRefOrGetter,
} from 'vue';
import { isAbortError } from '../engine/http';
import { cloneValue, deleteByPathMutable } from '../engine/path';
import type {
    AutosaveController,
    AutosaveDriver,
    AutosaveDriverContext,
    AutosaveStatusState,
    FormAutosaveConfig,
    PendingAutosaveRestore,
} from '../types';
import { useFormBuilderRegistry } from './context';

export interface UseAutosaveOptions {
    formId: MaybeRefOrGetter<string>;
    version: MaybeRefOrGetter<number>;
    config: MaybeRefOrGetter<FormAutosaveConfig>;
    contextToken: MaybeRefOrGetter<string>;
    getValues: () => Record<string, unknown>;
    getActiveStep?: () => string | null;
    excludePaths?: MaybeRefOrGetter<string[]>;
    driver?: AutosaveDriver | null;
    onRestore?: (entry: PendingAutosaveRestore) => void;
    onStatusChange?: (payload: { status: AutosaveStatusState; savedAt: string | null; error?: string }) => void;
    referenceUpdatedAt?: MaybeRefOrGetter<string | null>;
}

function createClientTabId(): string {
    if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
        return crypto.randomUUID();
    }
    return 'tab-ssr';
}

function deleteWildcardPath(target: unknown, segments: string[], idx: number): void {
    const segment = segments[idx];
    if (segment === undefined || typeof target !== 'object' || target === null) {
        return;
    }
    const isLast = idx === segments.length - 1;
    if (segment === '*') {
        if (Array.isArray(target)) {
            if (isLast) {
                target.length = 0;
            } else {
                for (const item of target) {
                    deleteWildcardPath(item, segments, idx + 1);
                }
            }
        }
        return;
    }
    if (Array.isArray(target)) {
        return;
    }
    const rec = target as Record<string, unknown>;
    if (isLast) {
        delete rec[segment];
        return;
    }
    deleteWildcardPath(rec[segment], segments, idx + 1);
}

function stripExcludedPaths(
    values: Record<string, unknown>,
    excludePaths: string[],
): Record<string, unknown> {
    const cloned = cloneValue(values);
    for (const path of excludePaths) {
        if (path.includes('.*')) {
            deleteWildcardPath(cloned, path.split('.').filter(Boolean), 0);
        } else {
            deleteByPathMutable(cloned, path);
        }
    }
    return cloned;
}

function isNewerThan(candidateIso: string, baselineIso: string | null | undefined): boolean {
    if (!baselineIso) {
        return true;
    }
    const candidateMs = Date.parse(candidateIso);
    const baselineMs = Date.parse(baselineIso);
    if (Number.isNaN(candidateMs)) {
        return false;
    }
    if (Number.isNaN(baselineMs)) {
        return true;
    }
    return candidateMs > baselineMs;
}

export function useAutosave(options: UseAutosaveOptions): AutosaveController {
    const registry = useFormBuilderRegistry();
    const status = shallowRef<AutosaveStatusState>('idle');
    const savedAt = shallowRef<string | null>(null);
    const error = shallowRef<string | null>(null);
    const pendingRestore = shallowRef<PendingAutosaveRestore | null>(null);

    const clientTabId = createClientTabId();
    let debounceTimer: ReturnType<typeof setTimeout> | null = null;
    let maxWaitTimer: ReturnType<typeof setTimeout> | null = null;
    let activeAbort: AbortController | null = null;
    let saveSeq = 0;
    let disposed = false;

    function resolveDriver(): AutosaveDriver | null {
        const cfg = toValue(options.config);
        if (!cfg.enabled) {
            return null;
        }
        if (options.driver) {
            return options.driver;
        }
        return registry.resolveAutosaveDriver(cfg.driver);
    }

    function buildContext(signal?: AbortSignal): AutosaveDriverContext {
        const cfg = toValue(options.config);
        return {
            formId: toValue(options.formId),
            version: toValue(options.version),
            endpoint: cfg.endpoint,
            contextToken: toValue(options.contextToken),
            ttlHours: cfg.ttlHours,
            clientTabId,
            signal,
        };
    }

    function setStatus(nextStatus: AutosaveStatusState, nextSavedAt: string | null, nextError?: string): void {
        status.value = nextStatus;
        savedAt.value = nextSavedAt;
        error.value = nextError ?? null;
        options.onStatusChange?.({
            status: nextStatus,
            savedAt: nextSavedAt,
            ...(nextError ? { error: nextError } : {}),
        });
    }

    function clearTimers(): void {
        if (debounceTimer !== null) {
            clearTimeout(debounceTimer);
            debounceTimer = null;
        }
        if (maxWaitTimer !== null) {
            clearTimeout(maxWaitTimer);
            maxWaitTimer = null;
        }
    }

    function cancelPending(): void {
        saveSeq += 1;
        clearTimers();
        if (activeAbort) {
            activeAbort.abort();
            activeAbort = null;
        }
    }

    async function checkPendingRestore(): Promise<void> {
        const cfg = toValue(options.config);
        if (!cfg.enabled) {
            pendingRestore.value = null;
            return;
        }

        const referenceAt = toValue(options.referenceUpdatedAt) ?? null;
        let candidate: PendingAutosaveRestore | null = cfg.pendingRestore ?? null;

        const driver = resolveDriver();
        if (driver) {
            try {
                const localEntry = await driver.load(buildContext());
                if (localEntry) {
                    if (!candidate || isNewerThan(localEntry.savedAt, candidate.savedAt)) {
                        candidate = {
                            savedAt: localEntry.savedAt,
                            lastActiveStep: localEntry.lastActiveStep,
                            version: localEntry.version,
                            values: localEntry.values,
                        };
                    }
                }
            } catch (err) {
                if (!disposed) {
                    const message =
                        err instanceof Error ? err.message : 'Unable to read saved draft.';
                    setStatus('error', savedAt.value, message);
                }
            }
        }

        if (disposed) {
            return;
        }

        if (candidate && isNewerThan(candidate.savedAt, referenceAt)) {
            pendingRestore.value = candidate;
        } else {
            pendingRestore.value = null;
        }
    }

    async function saveNow(): Promise<void> {
        clearTimers();

        const cfg = toValue(options.config);
        const driver = resolveDriver();
        if (!cfg.enabled || !driver) {
            return;
        }

        if (activeAbort) {
            activeAbort.abort();
        }
        const controller = new AbortController();
        activeAbort = controller;
        const seq = ++saveSeq;

        setStatus('saving', savedAt.value);

        const excluded = toValue(options.excludePaths) ?? [];
        const entry = {
            savedAt: new Date().toISOString(),
            version: toValue(options.version),
            lastActiveStep: options.getActiveStep?.() ?? null,
            clientTabId,
            values: stripExcludedPaths(options.getValues(), excluded),
        };

        try {
            const result = await driver.save(entry, buildContext(controller.signal));
            if (disposed || seq !== saveSeq) {
                return;
            }
            if (result) {
                pendingRestore.value = null;
                setStatus('saved', result.savedAt);
            } else {
                setStatus('idle', savedAt.value);
            }
        } catch (err) {
            if (disposed || seq !== saveSeq) {
                return;
            }
            if (isAbortError(err)) {
                return;
            }
            const message = err instanceof Error ? err.message : 'Autosave failed.';
            setStatus('error', savedAt.value, message);
        } finally {
            if (activeAbort === controller) {
                activeAbort = null;
            }
        }
    }

    function scheduleSave(): void {
        const cfg = toValue(options.config);
        if (!cfg.enabled || cfg.driver === 'null') {
            return;
        }
        if (debounceTimer !== null) {
            clearTimeout(debounceTimer);
        }
        const delay = Math.max(0, cfg.debounceMs);
        const maxWait = Math.max(delay * 4, 10_000);
        debounceTimer = setTimeout(() => {
            clearTimers();
            void saveNow();
        }, delay);
        if (maxWaitTimer === null && delay > 0) {
            maxWaitTimer = setTimeout(() => {
                clearTimers();
                void saveNow();
            }, maxWait);
        }
    }

    function restore(): void {
        const entry = pendingRestore.value;
        if (!entry) {
            return;
        }
        pendingRestore.value = null;
        options.onRestore?.(entry);
    }

    async function clear(): Promise<void> {
        cancelPending();
        const driver = resolveDriver();
        if (!driver) {
            pendingRestore.value = null;
            setStatus('idle', null);
            return;
        }
        try {
            await driver.clear(buildContext());
        } catch (err) {
            if (!disposed) {
                const message = err instanceof Error ? err.message : 'Unable to clear autosave.';
                setStatus('error', savedAt.value, message);
                return;
            }
        }
        if (!disposed) {
            pendingRestore.value = null;
            setStatus('idle', null);
        }
    }

    async function discard(): Promise<void> {
        pendingRestore.value = null;
        await clear();
    }

    // Initialize pending restore immediately on client mount (and seed server pendingRestore for SSR)
    const initialCfg = toValue(options.config);
    if (initialCfg.enabled && initialCfg.pendingRestore) {
        const refAt = toValue(options.referenceUpdatedAt) ?? null;
        if (isNewerThan(initialCfg.pendingRestore.savedAt, refAt)) {
            pendingRestore.value = initialCfg.pendingRestore;
        }
    }

    if (typeof window !== 'undefined') {
        onMounted(() => {
            void checkPendingRestore();
        });
    }

    if (getCurrentScope()) {
        onScopeDispose(() => {
            disposed = true;
            cancelPending();
        });
    }

    return {
        status: readonly(status),
        savedAt: readonly(savedAt),
        error: readonly(error),
        pendingRestore: readonly(pendingRestore),
        scheduleSave,
        saveNow,
        restore,
        discard,
        clear,
        cancelPending,
    };
}
