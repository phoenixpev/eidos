// @vitest-environment node
import { afterEach, describe, expect, it, vi } from 'vitest';
import {
    DEFAULT_VALIDATION_DEBOUNCE_MS,
    createValidationCoalescer,
    type CoreAbortController,
    type CoreAbortSignal,
    type CoreTimerAdapter,
} from '../src';

interface Deferred<T> {
    promise: Promise<T>;
    resolve: (value: T) => void;
    reject: (reason?: unknown) => void;
}

function createDeferred<T>(): Deferred<T> {
    let resolve!: (value: T) => void;
    let reject!: (reason?: unknown) => void;
    const promise = new Promise<T>((res, rej) => {
        resolve = res;
        reject = rej;
    });
    return { promise, resolve, reject };
}

interface FakeSignal extends CoreAbortSignal {
    readonly abortCount: number;
    onAbort(listener: () => void): void;
}

interface FakeTimerHarness {
    readonly adapter: CoreTimerAdapter<number>;
    readonly pendingCount: number;
    advanceBy(ms: number): void;
}

function createFakeTimers(): FakeTimerHarness {
    let now = 0;
    let nextId = 1;
    const tasks = new Map<number, { due: number; callback: () => void }>();

    const adapter: CoreTimerAdapter<number> = {
        setTimeout(callback, ms) {
            const id = nextId;
            nextId += 1;
            tasks.set(id, { due: now + ms, callback });
            return id;
        },
        clearTimeout(handle) {
            tasks.delete(handle);
        },
    };

    return {
        adapter,
        get pendingCount(): number {
            return tasks.size;
        },
        advanceBy(ms: number): void {
            const target = now + ms;
            while (true) {
                let earliestId: number | null = null;
                let earliestDue = Number.POSITIVE_INFINITY;
                for (const [id, task] of tasks.entries()) {
                    if (task.due <= target && task.due < earliestDue) {
                        earliestDue = task.due;
                        earliestId = id;
                    }
                }
                if (earliestId === null) {
                    break;
                }
                const task = tasks.get(earliestId);
                tasks.delete(earliestId);
                now = earliestDue;
                task?.callback();
            }
            now = target;
        },
    };
}

function createFakeAbortController(): CoreAbortController<FakeSignal> {
    let aborted = false;
    let abortCount = 0;
    const listeners: Array<() => void> = [];

    const signal: FakeSignal = {
        get aborted(): boolean {
            return aborted;
        },
        get abortCount(): number {
            return abortCount;
        },
        onAbort(listener: () => void): void {
            if (aborted) {
                listener();
                return;
            }
            listeners.push(listener);
        },
    };

    return {
        signal,
        abort(): void {
            if (aborted) {
                return;
            }
            aborted = true;
            abortCount += 1;
            for (const listener of listeners.splice(0)) {
                listener();
            }
        },
    };
}

async function drainMicrotasks(): Promise<void> {
    await Promise.resolve();
    await Promise.resolve();
    await Promise.resolve();
}

describe('createValidationCoalescer (pure Node)', () => {
    afterEach(() => {
        vi.useRealTimers();
    });

    it('coalesces burst paths across the 150ms default debounce window', () => {
        const timers = createFakeTimers();
        const signals: FakeSignal[] = [];
        const execute = vi.fn<(paths: string[], signal: FakeSignal) => void>((_paths, signal) => {
            signals.push(signal);
        });

        const coalescer = createValidationCoalescer<FakeSignal, number>({
            execute,
            timers: timers.adapter,
            createAbortController: createFakeAbortController,
        });

        expect(DEFAULT_VALIDATION_DEBOUNCE_MS).toBe(150);

        coalescer.schedule('email');
        timers.advanceBy(100);
        coalescer.schedule(['name', 'email', '']);
        timers.advanceBy(100);
        coalescer.schedule(['phone', 'name']);

        timers.advanceBy(149);
        expect(execute).not.toHaveBeenCalled();

        timers.advanceBy(1);
        expect(execute).toHaveBeenCalledTimes(1);
        expect(execute.mock.calls[0]?.[0]).toEqual(['email', 'name', 'phone']);
        expect(signals[0]?.aborted).toBe(false);

        coalescer.dispose();
    });

    it('supports per-call delayMs overrides and ignores empty schedules', () => {
        const timers = createFakeTimers();
        const execute = vi.fn<(paths: string[], signal: FakeSignal) => void>();

        const coalescer = createValidationCoalescer<FakeSignal, number>({
            execute,
            debounceMs: 200,
            timers: timers.adapter,
            createAbortController: createFakeAbortController,
        });

        coalescer.schedule('');
        coalescer.schedule(['', '']);
        timers.advanceBy(500);
        expect(execute).not.toHaveBeenCalled();

        coalescer.schedule('postal_code', 40);
        timers.advanceBy(20);
        coalescer.schedule([]);
        timers.advanceBy(20);

        expect(execute).toHaveBeenCalledTimes(1);
        expect(execute.mock.calls[0]?.[0]).toEqual(['postal_code']);

        coalescer.dispose();
    });

    it('aborts superseded in-flight executions, preserves pending paths, and suppresses abort errors', async () => {
        const timers = createFakeTimers();
        const first = createDeferred<void>();
        const second = createDeferred<void>();
        const signals: FakeSignal[] = [];
        const onError = vi.fn<(error: unknown, paths: string[]) => void>();

        const execute = vi.fn<(paths: string[], signal: FakeSignal) => Promise<void>>(
            (_paths, signal) => {
                signals.push(signal);
                return signals.length === 1 ? first.promise : second.promise;
            },
        );

        const coalescer = createValidationCoalescer<FakeSignal, number>({
            execute,
            debounceMs: 50,
            onError,
            timers: timers.adapter,
            createAbortController: createFakeAbortController,
        });

        coalescer.schedule('email');
        timers.advanceBy(50);
        expect(execute).toHaveBeenCalledTimes(1);
        expect(signals[0]?.aborted).toBe(false);

        coalescer.schedule('country');
        timers.advanceBy(50);
        expect(execute).toHaveBeenCalledTimes(2);
        expect(signals[0]?.aborted).toBe(true);
        expect(signals[0]?.abortCount).toBe(1);
        expect(signals[1]?.aborted).toBe(false);
        expect(execute.mock.calls[1]?.[0]).toEqual(['email', 'country']);

        first.reject({ name: 'AbortError' });
        second.resolve();
        await drainMicrotasks();
        expect(onError).not.toHaveBeenCalled();

        // After settling, a new batch contains only newly scheduled paths.
        coalescer.schedule('city');
        timers.advanceBy(50);
        expect(execute.mock.calls[2]?.[0]).toEqual(['city']);

        coalescer.dispose();
    });

    it('treats Node ABORT_ERR codes as non-reportable aborts and reports real errors', async () => {
        const timers = createFakeTimers();
        const onError = vi.fn<(error: unknown, paths: string[]) => void>();
        const serverErr = new Error('500 internal error');

        const execute = vi
            .fn<(paths: string[], signal: FakeSignal) => Promise<void>>()
            .mockRejectedValueOnce({ code: 'ABORT_ERR' })
            .mockRejectedValueOnce(serverErr)
            .mockImplementationOnce(() => {
                throw new TypeError('sync failure');
            });

        const coalescer = createValidationCoalescer<FakeSignal, number>({
            execute,
            onError,
            timers: timers.adapter,
            createAbortController: createFakeAbortController,
        });

        coalescer.schedule('a');
        await coalescer.flush();
        expect(onError).not.toHaveBeenCalled();

        coalescer.schedule('b');
        await coalescer.flush();
        expect(onError).toHaveBeenNthCalledWith(1, serverErr, ['b']);

        coalescer.schedule('c');
        await coalescer.flush();
        expect(onError).toHaveBeenCalledTimes(2);
        expect(onError.mock.calls[1]?.[1]).toEqual(['c']);

        coalescer.dispose();
    });

    it('cancels timers, aborts active calls, and handles re-entrant dispose inside abort()', async () => {
        const timers = createFakeTimers();
        const active = createDeferred<void>();
        const signals: FakeSignal[] = [];

        const execute = vi.fn<(paths: string[], signal: FakeSignal) => Promise<void>>(
            (_paths, signal) => {
                signals.push(signal);
                signal.onAbort(() => {
                    coalescer.dispose();
                });
                return active.promise;
            },
        );

        const coalescer = createValidationCoalescer<FakeSignal, number>({
            execute,
            debounceMs: 25,
            timers: timers.adapter,
            createAbortController: createFakeAbortController,
        });

        coalescer.schedule('first');
        timers.advanceBy(25);
        expect(execute).toHaveBeenCalledTimes(1);

        coalescer.schedule('second');
        timers.advanceBy(25);
        expect(signals[0]?.aborted).toBe(true);
        expect(execute).toHaveBeenCalledTimes(1);
        expect(timers.pendingCount).toBe(0);

        coalescer.schedule('after-dispose');
        await coalescer.flush();
        timers.advanceBy(500);
        expect(execute).toHaveBeenCalledTimes(1);

        active.resolve();
    });

    it('works with fallback timers and abort controllers in pure Node', async () => {
        vi.useFakeTimers();
        const execute = vi.fn<(paths: string[], signal: CoreAbortSignal) => Promise<void>>(
            async () => undefined,
        );

        const coalescer = createValidationCoalescer({
            execute,
            debounceMs: 30,
        });

        coalescer.schedule(['x', 'y']);
        await vi.advanceTimersByTimeAsync(29);
        expect(execute).not.toHaveBeenCalled();

        await vi.advanceTimersByTimeAsync(1);
        expect(execute).toHaveBeenCalledTimes(1);
        expect(execute.mock.calls[0]?.[0]).toEqual(['x', 'y']);
        expect(execute.mock.calls[0]?.[1].aborted).toBe(false);

        coalescer.dispose();
    });
});
