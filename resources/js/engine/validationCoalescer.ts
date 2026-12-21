import { isAbortError } from './http';

export const DEFAULT_VALIDATION_DEBOUNCE_MS = 150;

export interface ValidationCoalescerOptions {
    execute: (paths: string[], signal: AbortSignal) => Promise<unknown> | unknown;
    debounceMs?: number;
    onError?: (error: unknown, paths: string[]) => void;
}

export interface ValidationCoalescer {
    schedule: (paths: string | readonly string[], delayMs?: number) => void;
    flush: () => Promise<void>;
    cancel: () => void;
    dispose: () => void;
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
export function createValidationCoalescer(
    options: ValidationCoalescerOptions,
): ValidationCoalescer {
    const debounceMs = normalizeDebounceMs(options.debounceMs);
    const pendingPaths = new Set<string>();
    const activePaths = new Set<string>();

    let timer: ReturnType<typeof setTimeout> | null = null;
    let activeController: AbortController | null = null;
    let activePromise: Promise<void> | null = null;
    let activeRunId = 0;
    let disposed = false;

    function clearTimer(): void {
        if (timer !== null) {
            clearTimeout(timer);
            timer = null;
        }
    }

    function dispatch(): Promise<void> {
        clearTimer();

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

        const controller = new AbortController();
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
            if (disposed || !isCurrent || controller.signal.aborted || isAbortError(err)) {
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
        clearTimer();
        timer = setTimeout(() => {
            timer = null;
            void dispatch();
        }, delay);
    }

    function flush(): Promise<void> {
        if (disposed) {
            return Promise.resolve();
        }
        clearTimer();
        if (pendingPaths.size > 0) {
            return dispatch();
        }
        return activePromise ?? Promise.resolve();
    }

    function cancel(): void {
        activeRunId += 1;
        clearTimer();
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
