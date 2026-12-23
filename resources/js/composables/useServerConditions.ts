import {
    computed,
    getCurrentScope,
    onScopeDispose,
    reactive,
    readonly,
    shallowRef,
    toValue,
    watch,
    type MaybeRefOrGetter,
} from 'vue';
import {
    FormHttpError,
    SERVER_TIME_HEADER,
    formFetch,
    isAbortError,
    readResponseHeader,
} from '../engine/http';
import {
    cloneValue,
    getByPath,
    isPlainObject,
    isSafeKey,
    resolveFieldPath,
    setByPathMutable,
} from '../engine/path';
import type { RepeaterRowScope, SchemaVariables } from '../types';

export type ServerConditionPending = 'keep_last' | 'assume_true' | 'assume_false';

export interface ServerConditionSpec {
    dependsOn: string[];
    debounceMs?: number;
    pending?: ServerConditionPending;
    scope?: string | null;
    value?: boolean;
    values?: Record<string, boolean>;
}

export interface ServerConditionEvaluateRequest {
    key: string;
    scope?: string;
}

export interface ServerConditionEvaluateResponse {
    flags: Record<string, boolean>;
    ttl?: number;
    meta?: {
        variables?: Record<string, unknown>;
    };
}

export interface ServerConditionDebugEntry {
    flagKey: string;
    key: string;
    scope: string | null;
    value: boolean;
    pending: boolean;
    cacheHit: boolean;
    latencyMs: number | null;
    errorStatus: number | null;
}

export interface UseServerConditionsOptions {
    specs: MaybeRefOrGetter<Record<string, ServerConditionSpec>>;
    state: MaybeRefOrGetter<Record<string, unknown>>;
    variables?: MaybeRefOrGetter<SchemaVariables | null | undefined>;
    endpoint: MaybeRefOrGetter<string | null>;
    contextToken: MaybeRefOrGetter<string>;
    debounceMs?: MaybeRefOrGetter<number>;
    maxKeysPerRequest?: MaybeRefOrGetter<number>;
    isHidden?: (concretePath: string) => boolean;
    enabled?: MaybeRefOrGetter<boolean>;
    timeoutMs?: number;
    fetchImpl?: typeof fetch;
    onServerTime?: (iso: string, rttMs: number) => void;
    onVariables?: (variables: Record<string, unknown>) => void;
    onEvaluated?: (payload: { keys: string[]; durationMs: number }) => void;
    onError?: (payload: { keys: string[]; status: number | null }) => void;
}

const DEFAULT_DEBOUNCE_MS = 300;
const DEFAULT_MAX_KEYS_PER_REQUEST = 50;
const MAX_CACHE_ENTRIES = 200;
const RETRY_DELAY_MS = 2000;
const MAX_SERVER_TIME_RTT_MS = 2000;

interface EvaluatedEntry {
    flagKey: string;
    key: string;
    scope: string | null;
    pending: ServerConditionPending;
    debounceMs: number;
    values: Record<string, unknown>;
    serializedDeps: string;
    cacheKey: string;
}

interface DirtyEntry extends EvaluatedEntry {
    dueAt: number;
}

interface PendingRetryState {
    timer: ReturnType<typeof setTimeout>;
    entries: Map<string, EvaluatedEntry>;
}

function makeFlagKey(key: string, scope?: string | null): string {
    return scope ? `${key}@${scope}` : key;
}

function clampDebounceMs(raw: number | undefined, fallback: number): number {
    const candidate = raw ?? fallback;
    if (!Number.isFinite(candidate)) {
        return DEFAULT_DEBOUNCE_MS;
    }
    return Math.max(0, Math.round(candidate));
}

function clampMaxKeys(raw: number | undefined): number {
    if (raw === undefined || !Number.isFinite(raw)) {
        return DEFAULT_MAX_KEYS_PER_REQUEST;
    }
    return Math.max(1, Math.floor(raw));
}

function normalizePending(raw: ServerConditionPending | undefined): ServerConditionPending {
    if (raw === 'assume_true' || raw === 'assume_false' || raw === 'keep_last') {
        return raw;
    }
    return 'keep_last';
}

function canonicalNormalize(value: unknown): unknown {
    if (value === undefined || value === null) {
        return null;
    }
    if (typeof value === 'number') {
        if (!Number.isFinite(value)) {
            return null;
        }
        return Object.is(value, -0) ? 0 : value;
    }
    if (typeof value === 'boolean' || typeof value === 'string') {
        return value;
    }
    if (Array.isArray(value)) {
        return value.map((item) => canonicalNormalize(item));
    }
    if (typeof value === 'object') {
        const record = value as Record<string, unknown>;
        const sorted: Record<string, unknown> = {};
        const keys = Object.keys(record).sort();
        for (const k of keys) {
            if (isSafeKey(k)) {
                sorted[k] = canonicalNormalize(record[k]);
            }
        }
        return sorted;
    }
    return null;
}

function canonicalSerialize(value: unknown): string {
    return JSON.stringify(canonicalNormalize(value));
}

function isBrowserOffline(): boolean {
    return typeof navigator !== 'undefined' && navigator.onLine === false;
}

function parseRowScope(scopePath: string, state: Record<string, unknown>): RepeaterRowScope | null {
    const match = /^(.*)\.(\d+)$/.exec(scopePath);
    if (!match) {
        return null;
    }
    const parentPath = match[1];
    const indexStr = match[2];
    if (!parentPath || !indexStr) {
        return null;
    }
    const rawRow = getByPath(state, scopePath);
    const row = isPlainObject(rawRow) ? rawRow : {};
    return {
        path: scopePath,
        index: Number(indexStr),
        row,
        parent: null,
    };
}

function deepMergeInto(target: Record<string, unknown>, source: Record<string, unknown>): void {
    for (const [key, value] of Object.entries(source)) {
        if (!isSafeKey(key)) {
            continue;
        }
        const existing = target[key];
        if (isPlainObject(existing) && isPlainObject(value)) {
            deepMergeInto(existing, value);
        } else {
            target[key] = cloneValue(value);
        }
    }
}

function mergeRequestValues(entries: readonly EvaluatedEntry[]): Record<string, unknown> {
    const merged: Record<string, unknown> = {};
    for (const entry of entries) {
        deepMergeInto(merged, entry.values);
    }
    return merged;
}

export function useServerConditions(options: UseServerConditionsOptions) {
    const flags = reactive<Record<string, boolean>>({});
    const pendingKeysMap = reactive<Record<string, true>>({});
    const debugMap = reactive<Record<string, ServerConditionDebugEntry>>({});
    const cacheSizeRef = shallowRef<number>(0);

    const lastValues = new Map<string, boolean>();
    const previousDeps = new Map<string, string>();
    const consumedHydrationKeys = new Set<string>();
    const activeSpecs = new Map<string, ServerConditionSpec>();
    const activeEntries = new Map<string, EvaluatedEntry>();
    const dirty = new Map<string, DirtyEntry>();
    const inFlightEntries = new Map<string, EvaluatedEntry>();
    const cache = new Map<string, boolean>();

    let flushTimer: ReturnType<typeof setTimeout> | null = null;
    const activeControllers = new Set<AbortController>();
    const controllerKeys = new WeakMap<AbortController, Set<string>>();
    const latestSeqByKey = new Map<string, number>();
    let requestSeqCounter = 0;
    let retryState: PendingRetryState | null = null;
    let disposed = false;

    const getDefaultDebounceMs = (): number => clampDebounceMs(toValue(options.debounceMs), DEFAULT_DEBOUNCE_MS);
    const isEnabled = (): boolean => toValue(options.enabled) ?? true;

    const pendingKeys = computed<string[]>(() => Object.keys(pendingKeysMap));
    const cacheSize = computed<number>(() => cacheSizeRef.value);
    const debugEntries = computed<ServerConditionDebugEntry[]>(() => Object.values(debugMap));

    function cacheGet(cacheKey: string): boolean | undefined {
        const hit = cache.get(cacheKey);
        if (hit === undefined) {
            return undefined;
        }
        // Refresh position to maintain LRU order.
        cache.delete(cacheKey);
        cache.set(cacheKey, hit);
        return hit;
    }

    function cacheSet(cacheKey: string, value: boolean): void {
        if (cache.has(cacheKey)) {
            cache.delete(cacheKey);
        } else {
            while (cache.size >= MAX_CACHE_ENTRIES) {
                const oldestKey = cache.keys().next().value;
                if (oldestKey === undefined) {
                    break;
                }
                cache.delete(oldestKey);
            }
        }
        cache.set(cacheKey, value);
        cacheSizeRef.value = cache.size;
    }

    function resolveFallback(pending: ServerConditionPending, flagKey: string): boolean {
        if (pending === 'assume_true') {
            return true;
        }
        if (pending === 'assume_false') {
            return false;
        }
        return lastValues.get(flagKey) ?? false;
    }

    function resolveInitialValue(
        spec: ServerConditionSpec,
        scope: string | null,
    ): boolean {
        if (scope !== null && spec.values && Object.prototype.hasOwnProperty.call(spec.values, scope)) {
            const scopedVal = spec.values[scope];
            if (typeof scopedVal === 'boolean') {
                return scopedVal;
            }
        }
        if (scope === null && typeof spec.value === 'boolean') {
            return spec.value;
        }
        return normalizePending(spec.pending) === 'assume_true';
    }

    function ensureDebugEntry(
        entry: Pick<EvaluatedEntry, 'flagKey' | 'key' | 'scope'>,
        value: boolean,
    ): ServerConditionDebugEntry {
        const existing = debugMap[entry.flagKey];
        if (existing) {
            return existing;
        }
        const created: ServerConditionDebugEntry = {
            flagKey: entry.flagKey,
            key: entry.key,
            scope: entry.scope,
            value,
            pending: false,
            cacheHit: false,
            latencyMs: null,
            errorStatus: null,
        };
        debugMap[entry.flagKey] = created;
        return created;
    }

    function setPendingState(entry: EvaluatedEntry, isPending: boolean): void {
        if (isPending) {
            const fallback = resolveFallback(entry.pending, entry.flagKey);
            pendingKeysMap[entry.flagKey] = true;
            flags[entry.flagKey] = fallback;
            const dbg = ensureDebugEntry(entry, fallback);
            dbg.pending = true;
            dbg.value = fallback;
        } else {
            delete pendingKeysMap[entry.flagKey];
            const dbg = debugMap[entry.flagKey];
            if (dbg) {
                dbg.pending = false;
            }
        }
    }

    function readEffectiveValue(
        state: Record<string, unknown>,
        dep: string,
        rowScope: RepeaterRowScope | null,
    ): unknown {
        const concretePath = resolveFieldPath(dep, rowScope);
        if (options.isHidden?.(concretePath)) {
            return null;
        }
        return getByPath(state, dep, rowScope);
    }

    function buildEntry(
        key: string,
        spec: ServerConditionSpec,
        scope: string | null,
        state: Record<string, unknown>,
        defaultDebounceMs: number,
    ): EvaluatedEntry {
        const flagKey = makeFlagKey(key, scope);
        const rowScope = scope ? parseRowScope(scope, state) : null;
        const values: Record<string, unknown> = {};

        const runtimeVars = options.variables ? toValue(options.variables) : null;
        const runtimeDeps: Record<string, unknown> = {};

        for (const dep of spec.dependsOn) {
            if (!dep) {
                continue;
            }
            if (dep.startsWith('$context.') || dep.startsWith('$user.')) {
                if (runtimeVars) {
                    const isCtx = dep.startsWith('$context.');
                    const subPath = dep.slice(isCtx ? '$context.'.length : '$user.'.length);
                    const root = isCtx ? runtimeVars.context : runtimeVars.user;
                    const varVal =
                        root && isPlainObject(root)
                            ? getByPath(root as Record<string, unknown>, subPath)
                            : undefined;
                    runtimeDeps[dep] = cloneValue(varVal);
                }
                continue;
            }
            const value = readEffectiveValue(state, dep, rowScope);
            if (scope && dep.startsWith('$.')) {
                const relPath = dep.slice(2);
                const existingBag = values[scope];
                const rowBag = isPlainObject(existingBag) ? existingBag : {};
                setByPathMutable(rowBag, relPath, cloneValue(value));
                values[scope] = rowBag;
            } else {
                const targetPath = rowScope ? resolveFieldPath(dep, rowScope) : dep;
                setByPathMutable(values, targetPath, cloneValue(value));
            }
        }

        const serializedDeps =
            Object.keys(runtimeDeps).length > 0
                ? canonicalSerialize({ values, vars: runtimeDeps })
                : canonicalSerialize(values);
        const cacheKey = JSON.stringify([flagKey, serializedDeps]);

        return {
            flagKey,
            key,
            scope,
            pending: normalizePending(spec.pending),
            debounceMs: clampDebounceMs(spec.debounceMs, defaultDebounceMs),
            values,
            serializedDeps,
            cacheKey,
        };
    }

    function collectCurrentEntries(): Map<string, EvaluatedEntry> {
        const specs = toValue(options.specs);
        const state = toValue(options.state);
        const defaultDebounceMs = getDefaultDebounceMs();
        const result = new Map<string, EvaluatedEntry>();
        activeSpecs.clear();

        for (const [key, spec] of Object.entries(specs)) {
            if (!isSafeKey(key)) {
                continue;
            }
            activeSpecs.set(key, spec);
            const scopeRoot = spec.scope ?? null;
            if (!scopeRoot) {
                const entry = buildEntry(key, spec, null, state, defaultDebounceMs);
                result.set(entry.flagKey, entry);
                continue;
            }

            const rawRows = getByPath(state, scopeRoot);
            if (!Array.isArray(rawRows)) {
                continue;
            }
            for (let i = 0; i < rawRows.length; i += 1) {
                const rowPath = `${scopeRoot}.${i}`;
                const entry = buildEntry(key, spec, rowPath, state, defaultDebounceMs);
                result.set(entry.flagKey, entry);
            }
        }

        return result;
    }

    function clearFlushTimer(): void {
        if (flushTimer !== null) {
            clearTimeout(flushTimer);
            flushTimer = null;
        }
    }

    function clearRetryTimer(): void {
        if (retryState !== null) {
            clearTimeout(retryState.timer);
            retryState = null;
        }
    }

    function removeFromRetry(flagKeys: Iterable<string>): void {
        if (!retryState) {
            return;
        }
        for (const flagKey of flagKeys) {
            retryState.entries.delete(flagKey);
        }
        if (retryState.entries.size === 0) {
            clearRetryTimer();
        }
    }

    function abortInFlight(
        requeueExcluding?: ReadonlySet<string>,
        targetFlagKeys?: ReadonlySet<string>,
    ): void {
        const toAbort: AbortController[] = [];
        for (const controller of activeControllers) {
            if (!targetFlagKeys) {
                toAbort.push(controller);
                continue;
            }
            const keys = controllerKeys.get(controller);
            if (!keys) {
                continue;
            }
            for (const targetKey of targetFlagKeys) {
                if (keys.has(targetKey)) {
                    toAbort.push(controller);
                    break;
                }
            }
        }

        const abortedKeys = new Set<string>();
        for (const controller of toAbort) {
            activeControllers.delete(controller);
            const keys = controllerKeys.get(controller);
            if (keys) {
                for (const key of keys) {
                    abortedKeys.add(key);
                }
            }
            controller.abort();
        }

        if (abortedKeys.size > 0) {
            const now = Date.now();
            const earliestDirtyDue = computeEarliestDirtyDue();
            let requeuedAny = false;
            for (const flagKey of abortedKeys) {
                const entry = inFlightEntries.get(flagKey);
                inFlightEntries.delete(flagKey);
                delete pendingKeysMap[flagKey];
                const dbg = debugMap[flagKey];
                if (dbg) {
                    dbg.pending = false;
                }
                if (
                    entry &&
                    requeueExcluding &&
                    !requeueExcluding.has(flagKey) &&
                    activeEntries.has(flagKey) &&
                    !dirty.has(flagKey)
                ) {
                    dirty.set(flagKey, {
                        ...entry,
                        dueAt: earliestDirtyDue ?? now + entry.debounceMs,
                    });
                    requeuedAny = true;
                }
            }
            if (requeuedAny) {
                scheduleFlushTimer();
            }
        }
    }

    function computeEarliestDirtyDue(): number | null {
        let minDue: number | null = null;
        for (const entry of dirty.values()) {
            if (minDue === null || entry.dueAt < minDue) {
                minDue = entry.dueAt;
            }
        }
        return minDue;
    }

    function scheduleFlushTimer(): void {
        clearFlushTimer();
        if (disposed || !isEnabled() || dirty.size === 0) {
            return;
        }
        const minDue = computeEarliestDirtyDue();
        if (minDue === null) {
            return;
        }
        const delay = Math.max(0, minDue - Date.now());
        flushTimer = setTimeout(() => {
            flushTimer = null;
            void flush();
        }, delay);
    }

    function scheduleRetry(failedEntries: readonly EvaluatedEntry[]): void {
        if (disposed || !isEnabled() || isBrowserOffline() || failedEntries.length === 0) {
            return;
        }
        const nextEntries = new Map<string, EvaluatedEntry>(retryState?.entries ?? []);
        for (const entry of failedEntries) {
            if (activeEntries.has(entry.flagKey) && !dirty.has(entry.flagKey)) {
                nextEntries.set(entry.flagKey, entry);
            }
        }
        clearRetryTimer();
        if (nextEntries.size === 0) {
            return;
        }
        const timer = setTimeout(() => {
            const batch = retryState ? Array.from(retryState.entries.values()) : [];
            retryState = null;
            const stillCurrent = batch.filter(
                (entry) =>
                    activeEntries.get(entry.flagKey)?.cacheKey === entry.cacheKey &&
                    !dirty.has(entry.flagKey),
            );
            if (stillCurrent.length > 0) {
                void executeBatch(stillCurrent, true);
            }
        }, RETRY_DELAY_MS);
        retryState = { timer, entries: nextEntries };
    }

    function applyEntryFailure(entry: EvaluatedEntry, status: number | null, latencyMs: number | null): void {
        if (!activeEntries.has(entry.flagKey)) {
            return;
        }
        const fallback = resolveFallback(entry.pending, entry.flagKey);
        flags[entry.flagKey] = fallback;
        delete pendingKeysMap[entry.flagKey];
        const dbg = ensureDebugEntry(entry, fallback);
        dbg.value = fallback;
        dbg.pending = false;
        dbg.cacheHit = false;
        dbg.latencyMs = latencyMs;
        dbg.errorStatus = status;
    }

    async function executeBatch(entries: readonly EvaluatedEntry[], isRetry: boolean): Promise<void> {
        if (disposed || !isEnabled() || entries.length === 0) {
            return;
        }

        const endpoint = toValue(options.endpoint);
        if (!endpoint) {
            for (const entry of entries) {
                applyEntryFailure(entry, null, null);
            }
            return;
        }

        if (isBrowserOffline()) {
            const keys: string[] = [];
            for (const entry of entries) {
                applyEntryFailure(entry, null, null);
                keys.push(entry.flagKey);
            }
            options.onError?.({ keys, status: null });
            return;
        }

        const incomingKeys = new Set(entries.map((entry) => entry.flagKey));
        if (!isRetry) {
            // Supersede any existing in-flight requests overlapping these keys.
            if (activeControllers.size > 0) {
                abortInFlight(incomingKeys, incomingKeys);
            }
            removeFromRetry(incomingKeys);
        }

        const maxKeys = clampMaxKeys(toValue(options.maxKeysPerRequest));
        const chunks: EvaluatedEntry[][] = [];
        for (let i = 0; i < entries.length; i += maxKeys) {
            chunks.push(entries.slice(i, i + maxKeys));
        }

        const seq = ++requestSeqCounter;
        const controller = new AbortController();
        activeControllers.add(controller);
        controllerKeys.set(controller, new Set(incomingKeys));
        for (const flagKey of incomingKeys) {
            latestSeqByKey.set(flagKey, seq);
        }

        try {
            for (const chunk of chunks) {
                if (disposed || controller.signal.aborted) {
                    return;
                }

                if (isBrowserOffline()) {
                    const keys: string[] = [];
                    for (const entry of chunk) {
                        inFlightEntries.delete(entry.flagKey);
                        if (latestSeqByKey.get(entry.flagKey) === seq) {
                            applyEntryFailure(entry, null, null);
                            keys.push(entry.flagKey);
                        }
                    }
                    if (keys.length > 0) {
                        options.onError?.({ keys, status: null });
                    }
                    continue;
                }

                for (const entry of chunk) {
                    inFlightEntries.set(entry.flagKey, entry);
                    setPendingState(entry, true);
                }

                const requests: ServerConditionEvaluateRequest[] = chunk.map((entry) =>
                    entry.scope ? { key: entry.key, scope: entry.scope } : { key: entry.key },
                );
                const values = mergeRequestValues(chunk);
                const contextToken = toValue(options.contextToken);
                const startedAt = Date.now();

                try {
                    const response = await formFetch<ServerConditionEvaluateResponse>(endpoint, {
                        method: 'POST',
                        body: {
                            contextToken,
                            requests,
                            values,
                        },
                        contextToken,
                        signal: controller.signal,
                        timeoutMs: options.timeoutMs,
                        fetchImpl: options.fetchImpl,
                        onResponse: (res) => {
                            if (disposed || controller.signal.aborted) {
                                return;
                            }
                            const rttMs = Date.now() - startedAt;
                            const serverTime = readResponseHeader(res.headers, SERVER_TIME_HEADER);
                            if (
                                serverTime &&
                                serverTime.trim().length > 0 &&
                                rttMs <= MAX_SERVER_TIME_RTT_MS
                            ) {
                                options.onServerTime?.(serverTime.trim(), rttMs);
                            }
                        },
                    });

                    if (disposed || controller.signal.aborted) {
                        return;
                    }

                    const durationMs = Date.now() - startedAt;
                    if (response?.meta?.variables && isPlainObject(response.meta.variables)) {
                        options.onVariables?.(response.meta.variables);
                    }

                    const returnedFlags =
                        response && isPlainObject(response.flags) ? response.flags : {};
                    const evaluatedKeys: string[] = [];

                    for (const entry of chunk) {
                        if (latestSeqByKey.get(entry.flagKey) !== seq) {
                            continue;
                        }
                        inFlightEntries.delete(entry.flagKey);
                        // Discard flags for rows/keys removed while the request was in flight.
                        if (!activeEntries.has(entry.flagKey)) {
                            delete pendingKeysMap[entry.flagKey];
                            continue;
                        }
                        const nextVal = Object.prototype.hasOwnProperty.call(
                            returnedFlags,
                            entry.flagKey,
                        )
                            ? returnedFlags[entry.flagKey]
                            : undefined;
                        if (typeof nextVal === 'boolean') {
                            lastValues.set(entry.flagKey, nextVal);
                            flags[entry.flagKey] = nextVal;
                            cacheSet(entry.cacheKey, nextVal);
                            const dbg = ensureDebugEntry(entry, nextVal);
                            dbg.value = nextVal;
                            dbg.pending = false;
                            dbg.cacheHit = false;
                            dbg.latencyMs = durationMs;
                            dbg.errorStatus = null;
                            evaluatedKeys.push(entry.flagKey);
                        } else {
                            applyEntryFailure(entry, null, durationMs);
                        }
                        delete pendingKeysMap[entry.flagKey];
                    }

                    if (evaluatedKeys.length > 0) {
                        options.onEvaluated?.({ keys: evaluatedKeys, durationMs });
                    }
                } catch (err) {
                    if (disposed || isAbortError(err) || controller.signal.aborted) {
                        return;
                    }

                    const durationMs = Date.now() - startedAt;
                    const status = err instanceof FormHttpError ? err.status : null;
                    const failedKeys: string[] = [];
                    const retryableEntries: EvaluatedEntry[] = [];

                    for (const entry of chunk) {
                        if (latestSeqByKey.get(entry.flagKey) !== seq) {
                            continue;
                        }
                        inFlightEntries.delete(entry.flagKey);
                        if (!activeEntries.has(entry.flagKey)) {
                            delete pendingKeysMap[entry.flagKey];
                            continue;
                        }
                        applyEntryFailure(entry, status, durationMs);
                        failedKeys.push(entry.flagKey);
                        retryableEntries.push(entry);
                    }

                    if (failedKeys.length > 0) {
                        options.onError?.({ keys: failedKeys, status });
                    }

                    if (
                        status !== null &&
                        status >= 500 &&
                        status <= 599 &&
                        !isRetry &&
                        !isBrowserOffline() &&
                        !disposed &&
                        retryableEntries.length > 0
                    ) {
                        scheduleRetry(retryableEntries);
                    }
                }
            }
        } finally {
            activeControllers.delete(controller);
        }
    }

    async function flush(): Promise<void> {
        clearFlushTimer();
        if (disposed || !isEnabled() || dirty.size === 0) {
            return;
        }

        const batch = Array.from(dirty.values());
        dirty.clear();

        const toFetch: EvaluatedEntry[] = [];
        for (const entry of batch) {
            if (!activeEntries.has(entry.flagKey)) {
                continue;
            }
            const cached = cacheGet(entry.cacheKey);
            if (cached !== undefined) {
                lastValues.set(entry.flagKey, cached);
                flags[entry.flagKey] = cached;
                delete pendingKeysMap[entry.flagKey];
                removeFromRetry([entry.flagKey]);
                const dbg = ensureDebugEntry(entry, cached);
                dbg.value = cached;
                dbg.pending = false;
                dbg.cacheHit = true;
                dbg.latencyMs = 0;
                dbg.errorStatus = null;
            } else {
                toFetch.push(entry);
            }
        }

        if (toFetch.length > 0) {
            await executeBatch(toFetch, false);
        }
    }

    function applyServerFlags(nextFlags: Record<string, boolean>): void {
        if (disposed) {
            return;
        }
        const appliedKeys: string[] = [];
        for (const [flagKey, value] of Object.entries(nextFlags)) {
            if (typeof value !== 'boolean' || !isSafeKey(flagKey)) {
                continue;
            }
            const entry = activeEntries.get(flagKey);
            if (!entry) {
                continue;
            }
            lastValues.set(flagKey, value);
            flags[flagKey] = value;
            cacheSet(entry.cacheKey, value);
            dirty.delete(flagKey);
            inFlightEntries.delete(flagKey);
            delete pendingKeysMap[flagKey];
            appliedKeys.push(flagKey);
            const dbg = ensureDebugEntry(entry, value);
            dbg.value = value;
            dbg.pending = false;
            dbg.errorStatus = null;
        }
        if (appliedKeys.length > 0) {
            removeFromRetry(appliedKeys);
        }
    }

    function hasInitialHydrationValue(spec: ServerConditionSpec | undefined, scope: string | null): boolean {
        if (!spec) {
            return false;
        }
        if (scope !== null) {
            return Boolean(spec.values && Object.prototype.hasOwnProperty.call(spec.values, scope));
        }
        return typeof spec.value === 'boolean';
    }

    function seedInitial(): void {
        const current = collectCurrentEntries();
        for (const [flagKey, entry] of current) {
            activeEntries.set(flagKey, entry);
            previousDeps.set(flagKey, entry.serializedDeps);
            const spec = activeSpecs.get(entry.key);
            if (hasInitialHydrationValue(spec, entry.scope)) {
                consumedHydrationKeys.add(flagKey);
            }
            const initialValue = spec ? resolveInitialValue(spec, entry.scope) : false;
            lastValues.set(flagKey, initialValue);
            flags[flagKey] = initialValue;
            ensureDebugEntry(entry, initialValue);
        }
    }

    function handleEntriesUpdate(current: Map<string, EvaluatedEntry>): void {
        if (disposed) {
            return;
        }

        // Remove entries whose key or repeater row no longer exists.
        const removedKeys: string[] = [];
        for (const flagKey of activeEntries.keys()) {
            if (!current.has(flagKey)) {
                removedKeys.push(flagKey);
            }
        }
        for (const flagKey of removedKeys) {
            activeEntries.delete(flagKey);
            previousDeps.delete(flagKey);
            dirty.delete(flagKey);
            inFlightEntries.delete(flagKey);
            lastValues.delete(flagKey);
            delete flags[flagKey];
            delete pendingKeysMap[flagKey];
            delete debugMap[flagKey];
        }
        if (removedKeys.length > 0) {
            removeFromRetry(removedKeys);
        }

        const now = Date.now();
        const changedFlagKeys = new Set<string>();
        let abortedForInFlight = false;

        for (const [flagKey, entry] of current) {
            const prevSerialized = previousDeps.get(flagKey);
            activeEntries.set(flagKey, entry);

            if (prevSerialized === undefined) {
                // Newly added key or repeater row.
                previousDeps.set(flagKey, entry.serializedDeps);
                const spec = activeSpecs.get(entry.key);
                const hasHydrated =
                    !consumedHydrationKeys.has(flagKey) &&
                    hasInitialHydrationValue(spec, entry.scope);
                if (hasHydrated && spec) {
                    consumedHydrationKeys.add(flagKey);
                    const initialValue = resolveInitialValue(spec, entry.scope);
                    lastValues.set(flagKey, initialValue);
                    flags[flagKey] = initialValue;
                    ensureDebugEntry(entry, initialValue);
                } else {
                    const fallback = resolveFallback(entry.pending, flagKey);
                    flags[flagKey] = fallback;
                    ensureDebugEntry(entry, fallback);
                    changedFlagKeys.add(flagKey);
                    dirty.set(flagKey, {
                        ...entry,
                        dueAt: now + entry.debounceMs,
                    });
                }
                continue;
            }

            if (prevSerialized !== entry.serializedDeps) {
                previousDeps.set(flagKey, entry.serializedDeps);
                changedFlagKeys.add(flagKey);
                if (inFlightEntries.has(flagKey)) {
                    abortedForInFlight = true;
                }
                dirty.set(flagKey, {
                    ...entry,
                    dueAt: now + entry.debounceMs,
                });
            }
        }

        if (changedFlagKeys.size > 0) {
            removeFromRetry(changedFlagKeys);
            if (abortedForInFlight) {
                abortInFlight(changedFlagKeys, changedFlagKeys);
            }
            scheduleFlushTimer();
        }
    }

    function getValue(key: string, scope?: string | null): boolean {
        const flagKey = makeFlagKey(key, scope);
        if (Object.prototype.hasOwnProperty.call(flags, flagKey)) {
            return flags[flagKey] ?? false;
        }
        const spec = toValue(options.specs)[key];
        if (!spec) {
            return false;
        }
        return resolveFallback(normalizePending(spec.pending), flagKey);
    }

    function isPending(key: string, scope?: string | null): boolean {
        return Boolean(pendingKeysMap[makeFlagKey(key, scope)]);
    }

    function clearCache(): void {
        cache.clear();
        cacheSizeRef.value = 0;
    }

    function dispose(): void {
        if (disposed) {
            return;
        }
        disposed = true;
        clearFlushTimer();
        clearRetryTimer();
        abortInFlight();
        dirty.clear();
    }

    seedInitial();

    // Reads only each spec's declared dependsOn paths (and repeater row count when scoped).
    watch(
        () => {
            const current = collectCurrentEntries();
            return Array.from(current.entries());
        },
        (pairs) => {
            if (!isEnabled()) {
                return;
            }
            handleEntriesUpdate(new Map(pairs));
        },
    );

    watch(isEnabled, (enabled) => {
        if (!enabled) {
            clearFlushTimer();
            clearRetryTimer();
            abortInFlight();
            dirty.clear();
        }
    });

    if (getCurrentScope()) {
        onScopeDispose(dispose);
    }

    return {
        flags: readonly(flags),
        pendingKeys,
        cacheSize,
        debugEntries,
        getValue,
        isPending,
        flush,
        applyServerFlags,
        clearCache,
        dispose,
    };
}
