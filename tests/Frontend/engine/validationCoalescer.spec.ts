import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
    createValidationCoalescer,
    DEFAULT_VALIDATION_DEBOUNCE_MS,
} from '@/engine/validationCoalescer';

function createDeferred<T>() {
    let resolve!: (value: T) => void;
    let reject!: (reason?: unknown) => void;
    const promise = new Promise<T>((res, rej) => {
        resolve = res;
        reject = rej;
    });
    return { promise, resolve, reject };
}

describe('createValidationCoalescer', () => {
    beforeEach(() => {
        vi.useFakeTimers();
    });

    afterEach(() => {
        vi.useRealTimers();
    });

    it('uses a 150ms default debounce window and merges unique field paths in insertion order', async () => {
        const execute = vi.fn<(paths: string[], signal: AbortSignal) => Promise<void>>(
            async () => undefined,
        );
        const coalescer = createValidationCoalescer({ execute });

        expect(DEFAULT_VALIDATION_DEBOUNCE_MS).toBe(150);

        coalescer.schedule('email');
        await vi.advanceTimersByTimeAsync(100);
        coalescer.schedule(['name', 'email', '']);
        await vi.advanceTimersByTimeAsync(100);
        coalescer.schedule(['phone', 'name']);

        await vi.advanceTimersByTimeAsync(149);
        expect(execute).not.toHaveBeenCalled();

        await vi.advanceTimersByTimeAsync(1);
        expect(execute).toHaveBeenCalledTimes(1);
        expect(execute.mock.calls[0]?.[0]).toEqual(['email', 'name', 'phone']);
        expect(execute.mock.calls[0]?.[1].aborted).toBe(false);

        coalescer.dispose();
    });

    it('ignores empty inputs without starting or resetting timers', async () => {
        const execute = vi.fn<(paths: string[], signal: AbortSignal) => void>();
        const coalescer = createValidationCoalescer({ execute, debounceMs: 50 });

        coalescer.schedule('');
        coalescer.schedule(['', '']);
        await vi.advanceTimersByTimeAsync(100);
        expect(execute).not.toHaveBeenCalled();

        coalescer.schedule('email');
        await vi.advanceTimersByTimeAsync(30);
        coalescer.schedule([]);
        await vi.advanceTimersByTimeAsync(20);
        expect(execute).toHaveBeenCalledTimes(1);
        expect(execute.mock.calls[0]?.[0]).toEqual(['email']);

        coalescer.dispose();
    });

    it('aborts superseded in-flight requests and carries unfinished paths into the next batch', async () => {
        const firstDeferred = createDeferred<void>();
        const secondDeferred = createDeferred<void>();
        const signals: AbortSignal[] = [];

        const execute = vi.fn<(paths: string[], signal: AbortSignal) => Promise<void>>(
            (_paths, signal) => {
                signals.push(signal);
                return signals.length === 1 ? firstDeferred.promise : secondDeferred.promise;
            },
        );
        const onError = vi.fn();

        const coalescer = createValidationCoalescer({
            execute,
            debounceMs: 50,
            onError,
        });

        coalescer.schedule('email');
        await vi.advanceTimersByTimeAsync(50);
        expect(execute).toHaveBeenCalledTimes(1);
        expect(signals[0]?.aborted).toBe(false);

        coalescer.schedule('name');
        await vi.advanceTimersByTimeAsync(50);
        expect(execute).toHaveBeenCalledTimes(2);
        expect(signals[0]?.aborted).toBe(true);
        expect(signals[1]?.aborted).toBe(false);
        expect(execute.mock.calls[1]?.[0]).toEqual(['email', 'name']);

        // Late abort/error rejection from the superseded request must not invoke onError.
        firstDeferred.reject(new DOMException('Aborted', 'AbortError'));
        secondDeferred.resolve();
        await Promise.resolve();
        await Promise.resolve();
        expect(onError).not.toHaveBeenCalled();

        // Subsequent batch after completion only contains newly scheduled paths.
        coalescer.schedule('phone');
        await vi.advanceTimersByTimeAsync(50);
        expect(execute).toHaveBeenCalledTimes(3);
        expect(execute.mock.calls[2]?.[0]).toEqual(['phone']);

        coalescer.dispose();
    });

    it('supports flush() to dispatch pending paths immediately and await completion', async () => {
        const deferred = createDeferred<void>();
        const execute = vi.fn<(paths: string[], signal: AbortSignal) => Promise<void>>(
            () => deferred.promise,
        );
        const coalescer = createValidationCoalescer({ execute, debounceMs: 500 });

        coalescer.schedule(['email', 'company']);
        expect(execute).not.toHaveBeenCalled();

        let flushed = false;
        const flushPromise = coalescer.flush().then(() => {
            flushed = true;
        });

        expect(execute).toHaveBeenCalledTimes(1);
        expect(execute.mock.calls[0]?.[0]).toEqual(['email', 'company']);
        expect(flushed).toBe(false);

        deferred.resolve();
        await flushPromise;
        expect(flushed).toBe(true);

        // Advancing timers afterwards must not fire a duplicate execution.
        await vi.advanceTimersByTimeAsync(1000);
        expect(execute).toHaveBeenCalledTimes(1);

        // flush() when idle resolves cleanly with zero calls.
        await coalescer.flush();
        expect(execute).toHaveBeenCalledTimes(1);

        coalescer.dispose();
    });

    it('clears pending timers and aborts active requests on cancel() while remaining reusable', async () => {
        const activeDeferred = createDeferred<void>();
        const signals: AbortSignal[] = [];
        const execute = vi.fn<(paths: string[], signal: AbortSignal) => Promise<void>>(
            (_paths, signal) => {
                signals.push(signal);
                return signals.length === 1 ? activeDeferred.promise : Promise.resolve();
            },
        );
        const coalescer = createValidationCoalescer({ execute, debounceMs: 50 });

        coalescer.schedule('first');
        await vi.advanceTimersByTimeAsync(50);
        expect(execute).toHaveBeenCalledTimes(1);

        coalescer.schedule('second');
        coalescer.cancel();

        expect(signals[0]?.aborted).toBe(true);
        await vi.advanceTimersByTimeAsync(200);
        expect(execute).toHaveBeenCalledTimes(1);

        // After cancel(), newly scheduled paths do not include previously cancelled paths.
        coalescer.schedule('third');
        await vi.advanceTimersByTimeAsync(50);
        expect(execute).toHaveBeenCalledTimes(2);
        expect(execute.mock.calls[1]?.[0]).toEqual(['third']);

        coalescer.dispose();
    });

    it('cleans up timers, aborts in-flight work, and ignores future calls after dispose()', async () => {
        const deferred = createDeferred<void>();
        const signals: AbortSignal[] = [];
        const onError = vi.fn();
        const execute = vi.fn<(paths: string[], signal: AbortSignal) => Promise<void>>(
            (_paths, signal) => {
                signals.push(signal);
                return deferred.promise;
            },
        );
        const coalescer = createValidationCoalescer({ execute, debounceMs: 50, onError });

        coalescer.schedule('a');
        await vi.advanceTimersByTimeAsync(50);
        coalescer.schedule('b');
        coalescer.dispose();
        coalescer.dispose();

        expect(signals[0]?.aborted).toBe(true);

        // Non-abort rejection arriving after dispose must still be suppressed.
        deferred.reject(new Error('Late failure'));
        await Promise.resolve();
        await Promise.resolve();
        expect(onError).not.toHaveBeenCalled();

        coalescer.schedule('c');
        await coalescer.flush();
        await vi.advanceTimersByTimeAsync(500);
        expect(execute).toHaveBeenCalledTimes(1);
    });

    it('handles async and synchronous non-abort errors cleanly without breaking subsequent batches', async () => {
        const asyncFailure = new Error('Server 500');
        const syncFailure = new TypeError('Sync boom');
        const onError = vi.fn();

        const execute = vi
            .fn<(paths: string[], signal: AbortSignal) => Promise<void>>()
            .mockRejectedValueOnce(asyncFailure)
            .mockImplementationOnce(() => {
                throw syncFailure;
            })
            .mockResolvedValueOnce(undefined);

        const coalescer = createValidationCoalescer({
            execute,
            debounceMs: 50,
            onError,
        });

        coalescer.schedule('field_1');
        await coalescer.flush();
        expect(onError).toHaveBeenNthCalledWith(1, asyncFailure, ['field_1']);

        coalescer.schedule('field_2');
        await coalescer.flush();
        expect(onError).toHaveBeenNthCalledWith(2, syncFailure, ['field_2']);

        coalescer.schedule('field_3');
        await vi.advanceTimersByTimeAsync(50);
        expect(execute).toHaveBeenCalledTimes(3);
        expect(execute.mock.calls[2]?.[0]).toEqual(['field_3']);
        expect(onError).toHaveBeenCalledTimes(2);

        coalescer.dispose();
    });

    it('aborts and stops cleanly if an abort listener calls dispose() synchronously', async () => {
        const deferred = createDeferred<void>();
        const execute = vi.fn<(paths: string[], signal: AbortSignal) => Promise<void>>(
            (_paths, signal) => {
                signal.addEventListener('abort', () => {
                    coalescer.dispose();
                });
                return deferred.promise;
            },
        );
        const coalescer = createValidationCoalescer({
            debounceMs: 50,
            execute,
        });

        coalescer.schedule('a');
        await vi.advanceTimersByTimeAsync(50);
        coalescer.schedule('b');
        await vi.advanceTimersByTimeAsync(50);

        // No second dispatch after dispose fired inside the abort handler.
        await vi.advanceTimersByTimeAsync(200);
        expect(execute).toHaveBeenCalledTimes(1);
        deferred.resolve();
    });
});
