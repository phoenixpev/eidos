/**
 * Pure ES2022 validation coalescer with structural abort/timer adapters.
 * Zero DOM or Node globals required so tsconfig.json (`lib: ["ES2022"], types: []`) stays clean.
 */

export const DEFAULT_VALIDATION_DEBOUNCE_MS = 150;

export interface CoreAbortSignal {
    readonly aborted: boolean;
}

export interface CoreAbortController<TSignal extends CoreAbortSignal = CoreAbortSignal> {
    readonly signal: TSignal;
    abort(): void;
}

export interface CoreTimerAdapter<THandle = unknown> {
    setTimeout(callback: () => void, ms: number): THandle;
    clearTimeout(handle: THandle): void;
}

export interface ValidationCoalescerOptions<
    TSignal extends CoreAbortSignal = CoreAbortSignal,
    THandle = unknown,
> {
    execute: (paths: string[], signal: TSignal) => Promise<unknown> | unknown;
    debounceMs?: number;
    onError?: (error: unknown, paths: string[]) => void;
    createAbortController?: () => CoreAbortController<TSignal>;
    timers?: CoreTimerAdapter<THandle>;
    isAbortError?: (error: unknown) => boolean;
}

export interface ValidationCoalescer {
    schedule: (paths: string | readonly string[], delayMs?: number) => void;
    flush: () => Promise<void>;
    cancel: () => void;
    dispose: () => void;
}

function defaultIsAbortError(error: unknown): boolean {
    if (typeof error !== 'object' || error === null) {
        return false;
    }
    const maybe = error as { name?: unknown; code?: unknown };
    return maybe.name === 'AbortError' || maybe.code === 'ABORT_ERR';
}

function createFallbackAbortController<TSignal extends CoreAbortSignal>(): CoreAbortController<TSignal> {
    let aborted = false;
    const signal = {
        get aborted(): boolean {
            return aborted;
        },
    } as TSignal;
    return {
        signal,
        abort(): void {
            aborted = true;
        },
    };
}

function createFallbackTimerAdapter<THandle>(): CoreTimerAdapter<THandle> {
    const host = globalThis as unknown as {
        setTimeout?: (cb: () => void, ms: number) => THandle;
        clearTimeout?: (handle: THandle) => void;
    };
    return {
        setTimeout(cb, ms): THandle {
            if (typeof host.setTimeout === 'function') {
                return host.setTimeout(cb, ms);
            }
            cb();
            return undefined as THandle;
        },
        clearTimeout(handle): void {
            if (typeof host.clearTimeout === 'function') {
                host.clearTimeout(handle);
            }
        },
    };
}

function normalizeDebounceMs(
    value: number | undefined,
    fallback: number = DEFAULT_VALIDATION_DEBOUNCE_MS,
): number {
    if (value === undefined || !Number.isFinite(value)) {
        return fallback;
    }
    return Math.max(0, value);
}

/**
 * Coalesces burst field-validation requests within a debounce window, aborts
 * superseded in-flight executions, and carries unfinished paths forward so an
 * aborted request never drops pending validation coverage.
 */
export function createValidationCoalescer<
    TSignal extends CoreAbortSignal = CoreAbortSignal,
    THandle = unknown,
>(options: ValidationCoalescerOptions<TSignal, THandle>): ValidationCoalescer {
    const debounceMs = normalizeDebounceMs(options.debounceMs);
    const createAbort =
        options.createAbortController ?? createFallbackAbortController<TSignal>;
    const timers = options.timers ?? createFallbackTimerAdapter<THandle>();
    const checkAbort = options.isAbortError ?? defaultIsAbortError;

    const pendingPaths = new Set<string>();
    const activePaths = new Set<string>();

    let timer: THandle | null = null;
    let hasTimer = false;
    let activeController: CoreAbortController<TSignal> | null = null;
    let activePromise: Promise<void> | null = null;
    let activeRunId = 0;
    let disposed = false;

    function clearScheduledTimer(): void {
        if (hasTimer) {
            timers.clearTimeout(timer as THandle);
            timer = null;
            hasTimer = false;
        }
    }

    function dispatch(): Promise<void> {
        clearScheduledTimer();

        if (disposed) {
            return Promise.resolve();
        }

        const merged = new Set<string>();
        for (const path of activePaths) {
            merged.add(path);
        }
        for (const path of pendingPaths) {
            merged.add(path);
        }
        pendingPaths.clear();
        activePaths.clear();

        if (activeController !== null) {
            const controllerToAbort = activeController;
            const abortGuardRunId = activeRunId;
            activeController = null;
            controllerToAbort.abort();
            if (disposed || activeRunId !== abortGuardRunId) {
                return Promise.resolve();
            }
        }

        const paths = Array.from(merged);
        if (paths.length === 0) {
            activePromise = null;
            return Promise.resolve();
        }

        const controller = createAbort();
        const runId = ++activeRunId;
        activeController = controller;
        for (const path of paths) {
            activePaths.add(path);
        }

        const settleSuccess = (): void => {
            if (runId === activeRunId) {
                activeController = null;
                activePaths.clear();
                activePromise = null;
            }
        };

        const settleError = (err: unknown): void => {
            const isCurrent = runId === activeRunId;
            if (isCurrent) {
                activeController = null;
                activePaths.clear();
                activePromise = null;
            }
            if (disposed || !isCurrent || controller.signal.aborted || checkAbort(err)) {
                return;
            }
            options.onError?.(err, [...paths]);
        };

        let rawResult: Promise<unknown> | unknown;
        try {
            rawResult = options.execute(paths, controller.signal);
        } catch (err) {
            settleError(err);
            return Promise.resolve();
        }

        if (
            typeof rawResult === 'object' &&
            rawResult !== null &&
            typeof (rawResult as PromiseLike<unknown>).then === 'function'
        ) {
            const tracked = Promise.resolve(rawResult).then(settleSuccess, settleError);
            if (runId === activeRunId) {
                activePromise = tracked;
            }
            return tracked;
        }

        settleSuccess();
        return Promise.resolve();
    }

    function schedule(input: string | readonly string[], delayMs?: number): void {
        if (disposed) {
            return;
        }

        const list = typeof input === 'string' ? [input] : input;
        let added = false;
        for (const path of list) {
            if (typeof path === 'string' && path.length > 0) {
                pendingPaths.add(path);
                added = true;
            }
        }
        if (!added) {
            return;
        }

        const delay = normalizeDebounceMs(delayMs, debounceMs);
        clearScheduledTimer();
        hasTimer = true;
        timer = timers.setTimeout(() => {
            timer = null;
            hasTimer = false;
            void dispatch();
        }, delay);
    }

    function flush(): Promise<void> {
        if (disposed) {
            return Promise.resolve();
        }
        clearScheduledTimer();
        if (pendingPaths.size > 0) {
            return dispatch();
        }
        return activePromise ?? Promise.resolve();
    }

    function cancel(): void {
        activeRunId += 1;
        clearScheduledTimer();
        pendingPaths.clear();
        activePaths.clear();
        activePromise = null;
        if (activeController !== null) {
            const controllerToAbort = activeController;
            activeController = null;
            controllerToAbort.abort();
        }
    }

    function dispose(): void {
        if (disposed) {
            return;
        }
        disposed = true;
        cancel();
    }

    return {
        schedule,
        flush,
        cancel,
        dispose,
    };
}
