import {
    getCurrentScope,
    onMounted,
    onScopeDispose,
    readonly,
    shallowRef,
    toValue,
    type MaybeRefOrGetter,
} from 'vue';
import { indexedDbAutosaveDriver } from '../drivers/indexedDbAutosaveDriver';
import { FormHttpError, isAbortError } from '../engine/http';
import type {
    AutosaveController,
    AutosaveDriver,
    AutosaveDriverContext,
    AutosaveDriverType,
    AutosaveStatusState,
    AutosaveStoredEntry,
    FormAutosaveConfig,
    PendingAutosaveRestore,
} from '../types';
import { useFormBuilderRegistry } from './context';
import { stripExcludedPaths } from './internal/stripExcludedPaths';

export interface UseAutosaveOptions {
    formId: MaybeRefOrGetter<string>;
    version: MaybeRefOrGetter<number>;
    config: MaybeRefOrGetter<FormAutosaveConfig>;
    contextToken: MaybeRefOrGetter<string>;
    getValues: () => Record<string, unknown>;
    getActiveStep?: () => string | null;
    getMeta?: () => Record<string, unknown> | undefined;
    getBotClearance?: () => Promise<string | null | undefined>;
    excludePaths?: MaybeRefOrGetter<string[]>;
    driver?: AutosaveDriver | null;
    onRestore?: (entry: PendingAutosaveRestore) => void;
    onSaved?: (entry: AutosaveStoredEntry) => void;
    onError?: (err: unknown) => void;
    onStatusChange?: (payload: { status: AutosaveStatusState; savedAt: string | null; error?: string }) => void;
    referenceUpdatedAt?: MaybeRefOrGetter<string | null>;
}

function isServerDriver(driverType: AutosaveDriverType): boolean {
    return driverType === 'database' || driverType === 'cache';
}

function isOfflineQueueEnabled(cfg: FormAutosaveConfig): boolean {
    return cfg.enabled && cfg.offlineQueue === true && isServerDriver(cfg.driver);
}

function isBrowserOffline(): boolean {
    return typeof navigator !== 'undefined' && navigator.onLine === false;
}

function isNetworkTypeError(err: unknown): boolean {
    return !(err instanceof FormHttpError) && !isAbortError(err) && err instanceof TypeError;
}

function createClientTabId(): string {
    if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
        return crypto.randomUUID();
    }
    return 'tab-ssr';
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
    let hasQueuedOfflineEntry = false;
    let flushingOfflineQueue = false;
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

    function resolveOfflineQueueDriver(): AutosaveDriver {
        return registry.resolveAutosaveDriver('indexed_db') ?? indexedDbAutosaveDriver;
    }

    function buildContext(signal?: AbortSignal, botClearance?: string | null): AutosaveDriverContext {
        const cfg = toValue(options.config);
        return {
            formId: toValue(options.formId),
            version: toValue(options.version),
            endpoint: cfg.endpoint,
            contextToken: toValue(options.contextToken),
            ttlHours: cfg.ttlHours,
            clientTabId,
            storageScope: cfg.storageScope ?? null,
            subjectKey: cfg.subjectKey ?? null,
            botClearance: botClearance ?? null,
            signal,
        };
    }

    async function resolveBotClearanceForServer(cfg: FormAutosaveConfig): Promise<string | null> {
        if (!isServerDriver(cfg.driver) || !options.getBotClearance) {
            return null;
        }
        const raw = await options.getBotClearance();
        return typeof raw === 'string' && raw.length > 0 ? raw : null;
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

        if (isOfflineQueueEnabled(cfg)) {
            try {
                const queuedEntry = await resolveOfflineQueueDriver().load(buildContext());
                if (queuedEntry) {
                    hasQueuedOfflineEntry = true;
                    if (!candidate || isNewerThan(queuedEntry.savedAt, candidate.savedAt)) {
                        candidate = {
                            savedAt: queuedEntry.savedAt,
                            lastActiveStep: queuedEntry.lastActiveStep,
                            version: queuedEntry.version,
                            values: queuedEntry.values,
                        };
                    }
                }
            } catch (err) {
                if (!disposed) {
                    const message =
                        err instanceof Error ? err.message : 'Unable to read offline autosave.';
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

    async function safeClearOfflineQueue(): Promise<void> {
        try {
            await resolveOfflineQueueDriver().clear(buildContext());
            hasQueuedOfflineEntry = false;
        } catch {
            // Ignore cleanup failure after server save succeeds
        }
    }

    async function persistOfflineQueue(
        entry: AutosaveStoredEntry,
        ctx: AutosaveDriverContext,
        seq: number,
    ): Promise<boolean> {
        const queueDriver = resolveOfflineQueueDriver();
        try {
            const queued = await queueDriver.save(entry, ctx);
            if (disposed || seq !== saveSeq) {
                return false;
            }
            if (queued) {
                pendingRestore.value = null;
                hasQueuedOfflineEntry = true;
                setStatus('offline', queued.savedAt);
                options.onSaved?.(entry);
                return true;
            }
            setStatus('error', savedAt.value, 'Offline — local storage is unavailable.');
            return false;
        } catch (queueErr) {
            if (disposed || seq !== saveSeq || isAbortError(queueErr)) {
                return false;
            }
            const message =
                queueErr instanceof Error
                    ? queueErr.message
                    : 'Offline — unable to save draft locally.';
            setStatus('error', savedAt.value, message);
            return false;
        }
    }

    async function flushOfflineQueue(): Promise<void> {
        if (disposed || flushingOfflineQueue) {
            return;
        }
        const cfg = toValue(options.config);
        if (!isOfflineQueueEnabled(cfg) || isBrowserOffline()) {
            return;
        }
        const serverDriver = resolveDriver();
        if (!serverDriver) {
            return;
        }

        flushingOfflineQueue = true;
        if (activeAbort) {
            activeAbort.abort();
        }
        const controller = new AbortController();
        activeAbort = controller;
        const seq = ++saveSeq;

        try {
            const queueDriver = resolveOfflineQueueDriver();
            const queued = await queueDriver.load(buildContext(controller.signal));
            if (disposed || seq !== saveSeq || controller.signal.aborted) {
                return;
            }
            if (!queued) {
                hasQueuedOfflineEntry = false;
                return;
            }

            const referenceAt = toValue(options.referenceUpdatedAt) ?? null;
            if (!isNewerThan(queued.savedAt, referenceAt)) {
                // Server copy is newer than queued offline edits — surface conflict instead of overwriting.
                pendingRestore.value = {
                    savedAt: queued.savedAt,
                    lastActiveStep: queued.lastActiveStep,
                    version: queued.version,
                    values: queued.values,
                };
                setStatus('idle', savedAt.value);
                return;
            }

            setStatus('saving', savedAt.value);
            const botClearance = await resolveBotClearanceForServer(cfg);
            if (disposed || seq !== saveSeq || controller.signal.aborted) {
                return;
            }
            const result = await serverDriver.save(
                queued,
                buildContext(controller.signal, botClearance),
            );
            if (disposed || seq !== saveSeq || controller.signal.aborted) {
                return;
            }
            if (result) {
                await safeClearOfflineQueue();
                if (disposed || seq !== saveSeq) {
                    return;
                }
                pendingRestore.value = null;
                setStatus('saved', result.savedAt);
                options.onSaved?.(queued);
            } else {
                setStatus('idle', savedAt.value);
            }
        } catch (err) {
            if (disposed || seq !== saveSeq || isAbortError(err)) {
                return;
            }
            if (isNetworkTypeError(err)) {
                setStatus('offline', savedAt.value);
                return;
            }
            const message = err instanceof Error ? err.message : 'Autosave sync failed.';
            setStatus('error', savedAt.value, message);
            options.onError?.(err);
        } finally {
            flushingOfflineQueue = false;
            if (activeAbort === controller) {
                activeAbort = null;
            }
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
        const meta = options.getMeta?.();
        const entry: AutosaveStoredEntry = {
            savedAt: new Date().toISOString(),
            version: toValue(options.version),
            lastActiveStep: options.getActiveStep?.() ?? null,
            clientTabId,
            values: stripExcludedPaths(options.getValues(), excluded),
            ...(meta && Object.keys(meta).length > 0 ? { meta } : {}),
        };
        const offlineEnabled = isOfflineQueueEnabled(cfg);

        try {
            if (offlineEnabled && isBrowserOffline()) {
                await persistOfflineQueue(entry, buildContext(controller.signal), seq);
                return;
            }

            const botClearance = await resolveBotClearanceForServer(cfg);
            if (disposed || seq !== saveSeq || controller.signal.aborted) {
                return;
            }

            const result = await driver.save(entry, buildContext(controller.signal, botClearance));
            if (disposed || seq !== saveSeq) {
                return;
            }
            if (result) {
                if (offlineEnabled && hasQueuedOfflineEntry) {
                    await safeClearOfflineQueue();
                    if (disposed || seq !== saveSeq) {
                        return;
                    }
                }
                pendingRestore.value = null;
                setStatus('saved', result.savedAt);
                options.onSaved?.(entry);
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
            if (offlineEnabled && isNetworkTypeError(err)) {
                await persistOfflineQueue(entry, buildContext(controller.signal), seq);
                return;
            }
            const message = err instanceof Error ? err.message : 'Autosave failed.';
            setStatus('error', savedAt.value, message);
            options.onError?.(err);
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
        const cfg = toValue(options.config);
        const driver = resolveDriver();
        if (!driver) {
            pendingRestore.value = null;
            setStatus('idle', null);
            return;
        }
        if (isOfflineQueueEnabled(cfg)) {
            await safeClearOfflineQueue();
        }
        try {
            await driver.clear(buildContext());
        } catch (err) {
            if (!disposed) {
                const message = err instanceof Error ? err.message : 'Unable to clear autosave.';
                setStatus('error', savedAt.value, message);
                options.onError?.(err);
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

    function handleOnline(): void {
        if (!disposed) {
            void flushOfflineQueue();
        }
    }

    function handleOffline(): void {
        if (disposed) {
            return;
        }
        if (hasQueuedOfflineEntry && isOfflineQueueEnabled(toValue(options.config))) {
            setStatus('offline', savedAt.value);
        }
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
        window.addEventListener('online', handleOnline);
        window.addEventListener('offline', handleOffline);
        onMounted(() => {
            void checkPendingRestore();
        });
    }

    if (getCurrentScope()) {
        onScopeDispose(() => {
            disposed = true;
            if (typeof window !== 'undefined') {
                window.removeEventListener('online', handleOnline);
                window.removeEventListener('offline', handleOffline);
            }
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
