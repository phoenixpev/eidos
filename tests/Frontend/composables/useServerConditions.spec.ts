import { flushPromises } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { effectScope, nextTick, reactive, ref } from 'vue';
import {
    useServerConditions,
    type ServerConditionSpec,
    type UseServerConditionsOptions,
} from '@/composables/useServerConditions';

function jsonResponse(
    body: unknown,
    init: { status?: number; headers?: Record<string, string> } = {},
): Response {
    return new Response(JSON.stringify(body), {
        status: init.status ?? 200,
        headers: {
            'Content-Type': 'application/json',
            ...(init.headers ?? {}),
        },
    });
}

function getHeaderValue(headers: HeadersInit | undefined, name: string): string | null {
    if (!headers) {
        return null;
    }
    if (headers instanceof Headers) {
        return headers.get(name);
    }
    const lower = name.toLowerCase();
    const entries = Array.isArray(headers) ? headers : Object.entries(headers);
    for (const [k, v] of entries) {
        if (k.toLowerCase() === lower) {
            return v;
        }
    }
    return null;
}

function createHarness(
    options: Omit<UseServerConditionsOptions, 'endpoint' | 'contextToken'> & {
        endpoint?: string | null;
        contextToken?: string;
    },
) {
    const scope = effectScope();
    const controller = scope.run(() =>
        useServerConditions({
            endpoint: options.endpoint ?? '/forms/order/conditions/evaluate',
            contextToken: options.contextToken ?? 'ctx-token-123',
            ...options,
        }),
    );
    if (!controller) {
        throw new Error('Failed to create effectScope for useServerConditions');
    }
    return {
        sc: controller,
        dispose: () => scope.stop(),
    };
}

function setNavigatorOnline(online: boolean): void {
    Object.defineProperty(window.navigator, 'onLine', {
        configurable: true,
        value: online,
    });
}

describe('useServerConditions', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        vi.setSystemTime(new Date('2026-12-22T12:00:00.000Z'));
        setNavigatorOnline(true);
        document.cookie = 'XSRF-TOKEN=test-csrf-token';
    });

    afterEach(() => {
        vi.useRealTimers();
        vi.unstubAllGlobals();
        setNavigatorOnline(true);
        document.cookie = 'XSRF-TOKEN=; max-age=0';
    });

    it('watches only declared dependsOn paths and masks hidden deps as null', async () => {
        const fetchMock = vi.fn<typeof fetch>(async () =>
            jsonResponse({ flags: { eligible: true } }),
        );
        const state = reactive<Record<string, unknown>>({
            income: 20000,
            country: 'GB',
            unrelated: 'initial',
        });
        const hidden = ref(new Set<string>());
        const specs: Record<string, ServerConditionSpec> = {
            eligible: {
                dependsOn: ['income', 'country'],
                debounceMs: 300,
                pending: 'keep_last',
                scope: null,
                value: false,
            },
        };

        const { sc, dispose } = createHarness({
            specs,
            state,
            fetchImpl: fetchMock,
            isHidden: (path) => hidden.value.has(path),
        });

        // Hydrated initial value does not trigger a fetch.
        await vi.advanceTimersByTimeAsync(1000);
        expect(fetchMock).not.toHaveBeenCalled();
        expect(sc.getValue('eligible')).toBe(false);

        // Unrelated field change triggers zero requests.
        state.unrelated = 'changed';
        await nextTick();
        await vi.advanceTimersByTimeAsync(1000);
        expect(fetchMock).not.toHaveBeenCalled();

        // Declared dependency change triggers a POST with only declared values.
        hidden.value.add('country');
        state.income = 55000;
        await nextTick();
        await vi.advanceTimersByTimeAsync(299);
        expect(fetchMock).not.toHaveBeenCalled();

        await vi.advanceTimersByTimeAsync(1);
        await flushPromises();
        expect(fetchMock).toHaveBeenCalledTimes(1);

        const firstCall = fetchMock.mock.calls[0];
        if (!firstCall) {
            throw new Error('Expected fetch to have been called');
        }
        const [url, init] = firstCall;
        expect(url).toBe('/forms/order/conditions/evaluate');
        expect(init?.method).toBe('POST');
        expect(getHeaderValue(init?.headers, 'X-Form-Context-Token')).toBe('ctx-token-123');
        expect(getHeaderValue(init?.headers, 'X-Form-Builder')).toBe('1');
        expect(getHeaderValue(init?.headers, 'X-XSRF-TOKEN')).toBe('test-csrf-token');

        const body = JSON.parse(String(init?.body)) as {
            contextToken: string;
            requests: Array<{ key: string }>;
            values: Record<string, unknown>;
        };
        expect(body.contextToken).toBe('ctx-token-123');
        expect(body.requests).toEqual([{ key: 'eligible' }]);
        expect(body.values).toEqual({ income: 55000, country: null });
        expect(sc.getValue('eligible')).toBe(true);

        dispose();
    });

    it('batches multiple dirty keys changed within the debounce window into a single POST', async () => {
        const fetchMock = vi.fn<typeof fetch>(async () =>
            jsonResponse({
                flags: {
                    eligible_for_finance: true,
                    loyalty_code: false,
                },
            }),
        );
        const state = reactive<Record<string, unknown>>({
            income: 10000,
            email: 'a@example.test',
        });
        const specs: Record<string, ServerConditionSpec> = {
            eligible_for_finance: {
                dependsOn: ['income'],
                debounceMs: 300,
                pending: 'keep_last',
                value: false,
            },
            loyalty_code: {
                dependsOn: ['email'],
                debounceMs: 400,
                pending: 'assume_false',
                value: false,
            },
        };

        const onEvaluated = vi.fn();
        const { sc, dispose } = createHarness({
            specs,
            state,
            fetchImpl: fetchMock,
            onEvaluated,
        });

        state.income = 50000;
        await nextTick();
        await vi.advanceTimersByTimeAsync(100);

        state.email = 'vip@example.test';
        await nextTick();
        await vi.advanceTimersByTimeAsync(200);
        await flushPromises();

        expect(fetchMock).toHaveBeenCalledTimes(1);
        const call = fetchMock.mock.calls[0];
        const body = JSON.parse(String(call?.[1]?.body)) as {
            requests: Array<{ key: string }>;
            values: Record<string, unknown>;
        };
        expect(body.requests.map((r) => r.key).sort()).toEqual([
            'eligible_for_finance',
            'loyalty_code',
        ]);
        expect(body.values).toEqual({
            income: 50000,
            email: 'vip@example.test',
        });
        expect(sc.getValue('eligible_for_finance')).toBe(true);
        expect(sc.getValue('loyalty_code')).toBe(false);
        expect(onEvaluated).toHaveBeenCalledTimes(1);

        dispose();
    });

    it('aborts superseded in-flight requests via AbortController and ignores stale responses', async () => {
        const signals: AbortSignal[] = [];
        const resolvers: Array<(res: Response) => void> = [];
        const fetchMock = vi.fn<typeof fetch>((_input, init) => {
            if (init?.signal) {
                signals.push(init.signal);
            }
            return new Promise<Response>((resolve) => {
                resolvers.push(resolve);
            });
        });

        const state = reactive<Record<string, unknown>>({ income: 10000 });
        const { sc, dispose } = createHarness({
            specs: {
                eligible: {
                    dependsOn: ['income'],
                    debounceMs: 300,
                    pending: 'keep_last',
                    value: false,
                },
            },
            state,
            fetchImpl: fetchMock,
        });

        state.income = 30000;
        await nextTick();
        await vi.advanceTimersByTimeAsync(300);

        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(signals[0]?.aborted).toBe(false);
        expect(sc.isPending('eligible')).toBe(true);

        // Superseded while first request is still in flight.
        state.income = 75000;
        await nextTick();
        expect(signals[0]?.aborted).toBe(true);

        // Resolve stale first response; must be ignored.
        resolvers[0]?.(jsonResponse({ flags: { eligible: true } }));
        await flushPromises();
        expect(sc.getValue('eligible')).toBe(false);

        // Flush second request and resolve it.
        await vi.advanceTimersByTimeAsync(300);
        expect(fetchMock).toHaveBeenCalledTimes(2);
        resolvers[1]?.(jsonResponse({ flags: { eligible: true } }));
        await flushPromises();
        expect(sc.getValue('eligible')).toBe(true);
        expect(sc.isPending('eligible')).toBe(false);

        dispose();
    });

    it('evicts the least-recently-used entry once the cache exceeds 200 entries', async () => {
        const fetchMock = vi.fn<typeof fetch>(async (_input, init) => {
            const body = JSON.parse(String(init?.body)) as { values: { n: number } };
            return jsonResponse({ flags: { check: body.values.n % 2 === 0 } });
        });

        const state = reactive<Record<string, unknown>>({ n: 0 });
        const { sc, dispose } = createHarness({
            specs: {
                check: {
                    dependsOn: ['n'],
                    debounceMs: 0,
                    pending: 'keep_last',
                    value: false,
                },
            },
            state,
            fetchImpl: fetchMock,
        });

        // Fill cache with 200 distinct values (1..200).
        for (let i = 1; i <= 200; i += 1) {
            state.n = i;
            await nextTick();
            await vi.advanceTimersByTimeAsync(0);
            await flushPromises();
        }
        expect(fetchMock).toHaveBeenCalledTimes(200);
        expect(sc.cacheSize.value).toBe(200);

        // Access entry 1 -> refreshes it to MRU (entry 2 becomes LRU).
        state.n = 1;
        await nextTick();
        await vi.advanceTimersByTimeAsync(0);
        await flushPromises();
        expect(fetchMock).toHaveBeenCalledTimes(200);

        // Insert entry 201 -> evicts entry 2, keeps entry 1.
        state.n = 201;
        await nextTick();
        await vi.advanceTimersByTimeAsync(0);
        await flushPromises();
        expect(fetchMock).toHaveBeenCalledTimes(201);
        expect(sc.cacheSize.value).toBe(200);

        // Entry 1 is still cached (no fetch).
        state.n = 1;
        await nextTick();
        await vi.advanceTimersByTimeAsync(0);
        await flushPromises();
        expect(fetchMock).toHaveBeenCalledTimes(201);

        // Entry 2 was evicted -> triggers fetch.
        state.n = 2;
        await nextTick();
        await vi.advanceTimersByTimeAsync(0);
        await flushPromises();
        expect(fetchMock).toHaveBeenCalledTimes(202);

        dispose();
    });

    it('applies keep_last, assume_true, and assume_false fallback modes while pending and on failure/offline', async () => {
        const rejectors: Array<(reason?: unknown) => void> = [];
        const fetchMock = vi.fn<typeof fetch>(
            () =>
                new Promise<Response>((_resolve, reject) => {
                    rejectors.push(reject);
                }),
        );

        const state = reactive<Record<string, unknown>>({ x: 1 });
        const { sc, dispose } = createHarness({
            specs: {
                keep_cond: { dependsOn: ['x'], debounceMs: 100, pending: 'keep_last', value: true },
                true_cond: { dependsOn: ['x'], debounceMs: 100, pending: 'assume_true', value: false },
                false_cond: { dependsOn: ['x'], debounceMs: 100, pending: 'assume_false', value: true },
            },
            state,
            fetchImpl: fetchMock,
        });

        state.x = 2;
        await nextTick();
        await vi.advanceTimersByTimeAsync(100);

        // Pending fallbacks while in flight.
        expect(sc.getValue('keep_cond')).toBe(true);
        expect(sc.getValue('true_cond')).toBe(true);
        expect(sc.getValue('false_cond')).toBe(false);

        // Network failure keeps fallback modes without throwing.
        rejectors[rejectors.length - 1]?.(new TypeError('Failed to fetch'));
        await flushPromises();
        expect(sc.getValue('keep_cond')).toBe(true);
        expect(sc.getValue('true_cond')).toBe(true);
        expect(sc.getValue('false_cond')).toBe(false);

        // Offline skips fetch completely and never rejects.
        dispose();
        fetchMock.mockClear();
        setNavigatorOnline(false);
        const onError = vi.fn();
        const offlineHarness = createHarness({
            specs: {
                keep_cond: { dependsOn: ['x'], debounceMs: 100, pending: 'keep_last', value: true },
                true_cond: { dependsOn: ['x'], debounceMs: 100, pending: 'assume_true', value: false },
                false_cond: { dependsOn: ['x'], debounceMs: 100, pending: 'assume_false', value: true },
            },
            state,
            fetchImpl: fetchMock,
            onError,
        });

        state.x = 3;
        await nextTick();
        await vi.advanceTimersByTimeAsync(5000);
        expect(fetchMock).not.toHaveBeenCalled();
        expect(onError).toHaveBeenCalledTimes(1);
        expect(offlineHarness.sc.getValue('keep_cond')).toBe(true);
        expect(offlineHarness.sc.getValue('true_cond')).toBe(true);
        expect(offlineHarness.sc.getValue('false_cond')).toBe(false);

        offlineHarness.dispose();
    });

    it('retries once after 2000ms on 5xx responses and does not retry a second time', async () => {
        const fetchMock = vi
            .fn<typeof fetch>()
            .mockResolvedValueOnce(jsonResponse({ message: 'Server error' }, { status: 503 }))
            .mockResolvedValueOnce(jsonResponse({ message: 'Still failing' }, { status: 500 }));

        const onError = vi.fn();
        const state = reactive<Record<string, unknown>>({ income: 1000 });
        const { dispose } = createHarness({
            specs: {
                eligible: { dependsOn: ['income'], debounceMs: 100, pending: 'keep_last', value: false },
            },
            state,
            fetchImpl: fetchMock,
            onError,
        });

        state.income = 2000;
        await nextTick();
        await vi.advanceTimersByTimeAsync(100);
        await flushPromises();
        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(onError).toHaveBeenCalledWith({ keys: ['eligible'], status: 503 });

        await vi.advanceTimersByTimeAsync(1999);
        expect(fetchMock).toHaveBeenCalledTimes(1);

        await vi.advanceTimersByTimeAsync(1);
        await flushPromises();
        expect(fetchMock).toHaveBeenCalledTimes(2);
        expect(onError).toHaveBeenCalledWith({ keys: ['eligible'], status: 500 });

        // Must NOT retry a second time.
        await vi.advanceTimersByTimeAsync(10_000);
        expect(fetchMock).toHaveBeenCalledTimes(2);

        dispose();
    });

    it('syncs X-Form-Server-Time header and meta.variables, ignoring slow RTT responses (>2s)', async () => {
        const onServerTime = vi.fn();
        const onVariables = vi.fn();
        const fetchMock = vi
            .fn<typeof fetch>()
            .mockResolvedValueOnce(
                jsonResponse(
                    {
                        flags: { eligible: true },
                        meta: { variables: { context: { is_open: false } } },
                    },
                    { headers: { 'X-Form-Server-Time': '2026-12-22T12:05:00.000Z' } },
                ),
            )
            .mockImplementationOnce(
                () =>
                    new Promise<Response>((resolve) => {
                        setTimeout(() => {
                            resolve(
                                jsonResponse(
                                    { flags: { eligible: false } },
                                    { headers: { 'X-Form-Server-Time': '2026-12-22T12:10:00.000Z' } },
                                ),
                            );
                        }, 2500);
                    }),
            );

        const state = reactive<Record<string, unknown>>({ income: 1000 });
        const { sc, dispose } = createHarness({
            specs: {
                eligible: { dependsOn: ['income'], debounceMs: 100, pending: 'keep_last', value: false },
            },
            state,
            fetchImpl: fetchMock,
            onServerTime,
            onVariables,
        });

        state.income = 2000;
        await nextTick();
        await vi.advanceTimersByTimeAsync(100);
        await flushPromises();
        expect(onServerTime).toHaveBeenCalledTimes(1);
        expect(onServerTime).toHaveBeenCalledWith('2026-12-22T12:05:00.000Z', 0);
        expect(onVariables).toHaveBeenCalledWith({ context: { is_open: false } });
        expect(sc.getValue('eligible')).toBe(true);

        state.income = 3000;
        await nextTick();
        await vi.advanceTimersByTimeAsync(2600);
        await flushPromises();
        expect(sc.getValue('eligible')).toBe(false);
        expect(onServerTime).toHaveBeenCalledTimes(1);

        dispose();
    });

    it('clears pending debounce timers, retry timers, and aborts in-flight requests on dispose', async () => {
        const signals: AbortSignal[] = [];
        const fetchMock = vi
            .fn<typeof fetch>()
            .mockResolvedValueOnce(jsonResponse({ message: 'err' }, { status: 502 }))
            .mockImplementationOnce((_input, init) => {
                if (init?.signal) {
                    signals.push(init.signal);
                }
                return new Promise<Response>(() => {});
            });

        const state = reactive<Record<string, unknown>>({ x: 1, y: 1 });
        const { dispose } = createHarness({
            specs: {
                a: { dependsOn: ['x'], debounceMs: 200, pending: 'keep_last', value: false },
                b: { dependsOn: ['y'], debounceMs: 200, pending: 'keep_last', value: false },
            },
            state,
            fetchImpl: fetchMock,
        });

        state.x = 2;
        await nextTick();
        await vi.advanceTimersByTimeAsync(200);
        await flushPromises();
        expect(fetchMock).toHaveBeenCalledTimes(1);

        // Retry timer is pending; start an in-flight request for b, then dispose.
        state.y = 2;
        await nextTick();
        await vi.advanceTimersByTimeAsync(200);
        expect(fetchMock).toHaveBeenCalledTimes(2);
        expect(signals[0]?.aborted).toBe(false);

        dispose();
        expect(signals[0]?.aborted).toBe(true);

        // Advancing timers must not trigger the scheduled 5xx retry.
        await vi.advanceTimersByTimeAsync(5000);
        expect(fetchMock).toHaveBeenCalledTimes(2);
    });

    it('re-schedules re-queued siblings on abortInFlight, omits $context/$user from values, and consumes hydration once', async () => {
        const fetchMock = vi.fn<typeof fetch>(async (_input, init) => {
            const body = JSON.parse(String(init?.body)) as {
                requests: Array<{ key: string; scope?: string }>;
                values: Record<string, unknown>;
            };
            const flags: Record<string, boolean> = {};
            for (const req of body.requests) {
                flags[req.scope ? `${req.key}@${req.scope}` : req.key] = true;
            }
            return jsonResponse({ flags });
        });

        const state = reactive<Record<string, unknown>>({
            a: 1,
            b: 1,
            items: [{ flag: 'yes' }, { flag: 'no' }],
        });
        const specs: Record<string, ServerConditionSpec> = {
            cond_a: { dependsOn: ['a', '$context.tier', '$user.role'], debounceMs: 100, pending: 'keep_last', value: false },
            cond_b: { dependsOn: ['b'], debounceMs: 100, pending: 'keep_last', value: false },
            row_ok: {
                dependsOn: ['$.flag'],
                debounceMs: 50,
                pending: 'assume_false',
                scope: 'items',
                values: { 'items.0': true, 'items.1': true },
            },
        };

        const { sc, dispose } = createHarness({
            specs,
            state,
            fetchImpl: fetchMock,
        });

        // Remove and re-add items.1 -> must NOT reuse consumed hydration value; must fetch.
        state.items = [{ flag: 'yes' }];
        await nextTick();
        state.items = [{ flag: 'yes' }, { flag: 'no' }];
        await nextTick();
        await vi.advanceTimersByTimeAsync(50);
        await flushPromises();
        expect(fetchMock).toHaveBeenCalledTimes(1);
        const readdedBody = JSON.parse(String(fetchMock.mock.calls[0]?.[1]?.body)) as {
            requests: Array<{ key: string; scope?: string }>;
        };
        expect(readdedBody.requests).toEqual([{ key: 'row_ok', scope: 'items.1' }]);

        // Batch cond_a + cond_b in flight, then supersede only cond_a.
        fetchMock.mockClear();
        const batchResolvers: Array<(res: Response) => void> = [];
        fetchMock.mockImplementationOnce(
            () =>
                new Promise<Response>((resolve) => {
                    batchResolvers.push(resolve);
                }),
        );
        state.a = 2;
        state.b = 2;
        await nextTick();
        await vi.advanceTimersByTimeAsync(100);
        expect(fetchMock).toHaveBeenCalledTimes(1);
        const batchedBody = JSON.parse(String(fetchMock.mock.calls[0]?.[1]?.body)) as {
            values: Record<string, unknown>;
        };
        expect(batchedBody.values).toEqual({ a: 2, b: 2 });

        state.a = 3;
        await nextTick();
        await vi.advanceTimersByTimeAsync(100);
        await flushPromises();
        expect(fetchMock).toHaveBeenCalledTimes(2);
        const retryBody = JSON.parse(String(fetchMock.mock.calls[1]?.[1]?.body)) as {
            requests: Array<{ key: string }>;
        };
        expect(retryBody.requests.map((r) => r.key).sort()).toEqual(['cond_a', 'cond_b']);
        expect(sc.getValue('cond_a')).toBe(true);
        expect(sc.getValue('cond_b')).toBe(true);

        dispose();
    });
});
