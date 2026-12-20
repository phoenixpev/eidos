import { effectScope, nextTick, reactive, ref } from 'vue';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { useRemoteOptions } from '@/composables/useRemoteOptions';
import type { OptionItem, RemoteOptionsConfig, RemoteOptionsResponse } from '@/types';

function makeRemoteConfig(overrides: Partial<RemoteOptionsConfig> = {}): RemoteOptionsConfig {
    return {
        endpoint: '/_form-builder/demo/fields/region/options',
        dependsOn: [],
        dependencyBehavior: 'clear_and_refetch',
        searchable: true,
        minChars: 0,
        debounceMs: 50,
        paginated: true,
        perPage: 2,
        optionTemplate: 'simple',
        waitingPlaceholder: 'Select a country first',
        hydratedSelected: [],
        ...overrides,
    };
}

function makeJsonResponse(body: RemoteOptionsResponse, status = 200): Response {
    return new Response(JSON.stringify(body), {
        status,
        headers: { 'content-type': 'application/json' },
    });
}

function createDeferred<T>() {
    let resolve!: (value: T) => void;
    let reject!: (reason?: unknown) => void;
    const promise = new Promise<T>((res, rej) => {
        resolve = res;
        reject = rej;
    });
    return { promise, resolve, reject };
}

async function flushAsync(): Promise<void> {
    await Promise.resolve();
    await Promise.resolve();
    await nextTick();
    await Promise.resolve();
}

describe('useRemoteOptions', () => {
    const fetchMock = vi.fn<typeof fetch>();

    beforeEach(() => {
        vi.useFakeTimers();
        fetchMock.mockReset();
        vi.stubGlobal('fetch', fetchMock);
    });

    afterEach(() => {
        vi.useRealTimers();
        vi.unstubAllGlobals();
    });

    it('aborts in-flight request when a newer fetch supersedes it', async () => {
        const firstSignal = ref<AbortSignal | undefined>();
        const firstDeferred = createDeferred<Response>();

        fetchMock.mockImplementationOnce(async (_input, init) => {
            firstSignal.value = init?.signal ?? undefined;
            return firstDeferred.promise;
        });
        fetchMock.mockResolvedValueOnce(
            makeJsonResponse({
                data: [{ value: 'ny', label: 'New York' }],
                meta: { current_page: 1, per_page: 2, has_more: false, total: 1 },
            }),
        );

        const scope = effectScope();
        const result = scope.run(() =>
            useRemoteOptions({
                path: 'region',
                remote: makeRemoteConfig(),
                contextToken: 'tok_1',
                state: {},
            }),
        )!;

        const firstCall = result.fetchOptions({ targetPage: 1, skipCache: true });
        expect(firstSignal.value?.aborted).toBe(false);

        const secondCall = result.fetchOptions({ targetPage: 1, skipCache: true });
        expect(firstSignal.value?.aborted).toBe(true);

        await secondCall;
        firstDeferred.resolve(
            makeJsonResponse({
                data: [{ value: 'stale', label: 'Stale' }],
                meta: { current_page: 1, per_page: 2, has_more: false, total: 1 },
            }),
        );
        await firstCall;

        expect(result.items.value).toEqual([{ value: 'ny', label: 'New York' }]);
        expect(result.loading.value).toBe(false);
        scope.stop();
    });

    it('discards out-of-order responses via monotonic requestSeq even when abort is ignored', async () => {
        const firstDeferred = createDeferred<Response>();
        const secondDeferred = createDeferred<Response>();

        fetchMock.mockReturnValueOnce(firstDeferred.promise);
        fetchMock.mockReturnValueOnce(secondDeferred.promise);

        const scope = effectScope();
        const result = scope.run(() =>
            useRemoteOptions({
                path: 'city',
                remote: makeRemoteConfig({ debounceMs: 0 }),
                contextToken: 'tok_seq',
                state: {},
            }),
        )!;

        result.setSearch('a');
        await vi.advanceTimersByTimeAsync(0);
        result.setSearch('ab');
        await vi.advanceTimersByTimeAsync(0);

        secondDeferred.resolve(
            makeJsonResponse({
                data: [{ value: 'aberdeen', label: 'Aberdeen' }],
                meta: { current_page: 1, per_page: 2, has_more: false, total: 1 },
            }),
        );
        await flushAsync();
        expect(result.items.value).toEqual([{ value: 'aberdeen', label: 'Aberdeen' }]);

        // Late response from request #1 resolves afterwards and MUST be ignored
        firstDeferred.resolve(
            makeJsonResponse({
                data: [{ value: 'austin', label: 'Austin' }],
                meta: { current_page: 1, per_page: 2, has_more: false, total: 1 },
            }),
        );
        await flushAsync();

        expect(result.items.value).toEqual([{ value: 'aberdeen', label: 'Aberdeen' }]);
        scope.stop();
    });

    it('suspends fetches when visible is false and lazily fetches when revealed', async () => {
        fetchMock.mockResolvedValue(
            makeJsonResponse({
                data: [{ value: 'ca', label: 'California' }],
                meta: { current_page: 1, per_page: 2, has_more: false, total: 1 },
            }),
        );

        const visible = ref(false);
        const state = reactive<{ country: string }>({ country: 'GB' });
        const onClearValue = vi.fn();

        const scope = effectScope();
        const result = scope.run(() =>
            useRemoteOptions({
                path: 'region',
                remote: makeRemoteConfig({ dependsOn: ['country'] }),
                contextToken: 'tok_vis',
                state,
                visible,
                onClearValue,
            }),
        )!;

        await result.fetchOptions({ targetPage: 1 });
        state.country = 'US';
        await flushAsync();

        expect(fetchMock).not.toHaveBeenCalled();
        expect(onClearValue).toHaveBeenCalledTimes(1);

        // Revealing triggers lazy fetch with latest dependency value
        visible.value = true;
        await flushAsync();

        expect(fetchMock).toHaveBeenCalledTimes(1);
        const init = fetchMock.mock.calls[0]?.[1];
        expect(JSON.parse(String(init?.body))).toMatchObject({
            dependencies: { country: 'US' },
        });
        expect(result.items.value).toEqual([{ value: 'ca', label: 'California' }]);
        scope.stop();
    });

    it('exposes waiting state when fetchAllowed is false and fetches once allowed', async () => {
        fetchMock.mockResolvedValue(
            makeJsonResponse({
                data: [{ value: 'ldn', label: 'London' }],
                meta: { current_page: 1, per_page: 2, has_more: false, total: 1 },
            }),
        );

        const fetchAllowed = ref(false);
        const scope = effectScope();
        const result = scope.run(() =>
            useRemoteOptions({
                path: 'city',
                remote: makeRemoteConfig({ waitingPlaceholder: 'Pick a country first' }),
                contextToken: 'tok_wait',
                state: {},
                fetchAllowed,
            }),
        )!;

        expect(result.isWaiting.value).toBe(true);
        expect(result.waitingPlaceholder.value).toBe('Pick a country first');

        await result.fetchOptions({ targetPage: 1 });
        expect(fetchMock).not.toHaveBeenCalled();

        fetchAllowed.value = true;
        await flushAsync();

        expect(result.isWaiting.value).toBe(false);
        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(result.items.value).toEqual([{ value: 'ldn', label: 'London' }]);
        scope.stop();
    });

    it('handles dependencyBehavior clear_and_refetch, keep_valid_only, and refetch_only', async () => {
        // 1. clear_and_refetch
        fetchMock.mockResolvedValueOnce(
            makeJsonResponse({
                data: [{ value: 'tx', label: 'Texas' }],
                meta: { current_page: 1, per_page: 2, has_more: false, total: 1 },
            }),
        );
        const state1 = reactive({ country: 'CA' });
        const clearSpy = vi.fn();
        const scope1 = effectScope();
        const r1 = scope1.run(() =>
            useRemoteOptions({
                path: 'region',
                remote: makeRemoteConfig({
                    dependsOn: ['country'],
                    dependencyBehavior: 'clear_and_refetch',
                    hydratedSelected: [{ value: 'on', label: 'Ontario' }],
                }),
                contextToken: 'tok_1',
                state: state1,
                currentValue: 'on',
                onClearValue: clearSpy,
            }),
        )!;
        state1.country = 'US';
        await flushAsync();
        expect(clearSpy).toHaveBeenCalledTimes(1);
        expect(r1.selectedOptions.value).toEqual([]);
        expect(r1.items.value).toEqual([{ value: 'tx', label: 'Texas' }]);
        scope1.stop();

        // 2. keep_valid_only
        fetchMock.mockResolvedValueOnce(
            makeJsonResponse({
                data: [
                    { value: 'a', label: 'Alpha' },
                    { value: 'b', label: 'Beta' },
                ],
                meta: { current_page: 1, per_page: 2, has_more: false, total: 2 },
            }),
        );
        const state2 = reactive({ group: 'g1' });
        const currentValues = ref<Array<string>>(['a', 'removed']);
        const filterSpy = vi.fn((valid: Array<string | number>) => {
            currentValues.value = valid.map(String);
        });
        const scope2 = effectScope();
        const r2 = scope2.run(() =>
            useRemoteOptions({
                path: 'tags',
                remote: makeRemoteConfig({
                    dependsOn: ['group'],
                    dependencyBehavior: 'keep_valid_only',
                    hydratedSelected: [
                        { value: 'a', label: 'Alpha' },
                        { value: 'removed', label: 'Removed' },
                    ],
                }),
                contextToken: 'tok_2',
                state: state2,
                currentValue: currentValues,
                onFilterValues: filterSpy,
            }),
        )!;
        state2.group = 'g2';
        await flushAsync();
        expect(filterSpy).toHaveBeenCalledWith(['a']);
        expect(r2.selectedOptions.value).toEqual([{ value: 'a', label: 'Alpha' }]);
        scope2.stop();

        // 3. refetch_only
        fetchMock.mockResolvedValueOnce(
            makeJsonResponse({
                data: [{ value: 'new_opt', label: 'New Option' }],
                meta: { current_page: 1, per_page: 2, has_more: false, total: 1 },
            }),
        );
        const state3 = reactive({ group: 'g1' });
        const clearSpy3 = vi.fn();
        const scope3 = effectScope();
        const r3 = scope3.run(() =>
            useRemoteOptions({
                path: 'tags',
                remote: makeRemoteConfig({
                    dependsOn: ['group'],
                    dependencyBehavior: 'refetch_only',
                    hydratedSelected: [{ value: 'keep', label: 'Keep Me' }],
                }),
                contextToken: 'tok_3',
                state: state3,
                currentValue: 'keep',
                onClearValue: clearSpy3,
            }),
        )!;
        state3.group = 'g2';
        await flushAsync();
        expect(clearSpy3).not.toHaveBeenCalled();
        expect(r3.selectedOptions.value).toEqual([{ value: 'keep', label: 'Keep Me' }]);
        expect(r3.items.value).toEqual([{ value: 'new_opt', label: 'New Option' }]);
        scope3.stop();
    });

    it('appends paginated results with loadMore and deduplicates overlapping entries', async () => {
        const onLoaded = vi.fn();
        fetchMock
            .mockResolvedValueOnce(
                makeJsonResponse({
                    data: [
                        { value: '1', label: 'One' },
                        { value: '2', label: 'Two' },
                    ],
                    meta: { current_page: 1, per_page: 2, has_more: true, total: 3 },
                }),
            )
            .mockResolvedValueOnce(
                makeJsonResponse({
                    data: [
                        { value: '2', label: 'Two' },
                        { value: '3', label: 'Three' },
                    ],
                    meta: { current_page: 2, per_page: 2, has_more: false, total: 3 },
                }),
            );

        const scope = effectScope();
        const result = scope.run(() =>
            useRemoteOptions({
                path: 'users',
                remote: makeRemoteConfig(),
                contextToken: 'tok_page',
                state: {},
                onLoaded,
            }),
        )!;

        await result.fetchOptions({ targetPage: 1 });
        expect(result.hasMore.value).toBe(true);
        expect(result.total.value).toBe(3);

        await result.loadMore();
        expect(result.page.value).toBe(2);
        expect(result.hasMore.value).toBe(false);
        expect(result.items.value).toEqual([
            { value: '1', label: 'One' },
            { value: '2', label: 'Two' },
            { value: '3', label: 'Three' },
        ]);
        expect(onLoaded).toHaveBeenLastCalledWith({
            path: 'users',
            count: 2,
            page: 2,
            hasMore: false,
        });
        // Calling loadMore when hasMore is false does not fire another request
        await result.loadMore();
        expect(fetchMock).toHaveBeenCalledTimes(2);
        scope.stop();
    });

    it('pins selected options across searches and preserves them on HTTP error with retry', async () => {
        const pinned: OptionItem[] = [{ value: 'u1', label: 'Alice Adams' }];
        fetchMock
            .mockResolvedValueOnce(
                makeJsonResponse({
                    data: [{ value: 'u2', label: 'Bob Brown' }],
                    meta: { current_page: 1, per_page: 2, has_more: false, total: 1 },
                }),
            )
            .mockResolvedValueOnce(
                new Response(JSON.stringify({ message: 'Server unavailable' }), {
                    status: 500,
                    headers: { 'content-type': 'application/json' },
                }),
            )
            .mockResolvedValueOnce(
                makeJsonResponse({
                    data: [{ value: 'u3', label: 'Carol Clark' }],
                    meta: { current_page: 1, per_page: 2, has_more: false, total: 1 },
                }),
            );

        const scope = effectScope();
        const result = scope.run(() =>
            useRemoteOptions({
                path: 'assignees',
                remote: makeRemoteConfig({ hydratedSelected: pinned, debounceMs: 0 }),
                contextToken: 'tok_pin',
                state: {},
                currentValue: ['u1'],
            }),
        )!;

        // First search returns Bob only; Alice stays pinned at the front
        result.setSearch('bob');
        await vi.advanceTimersByTimeAsync(0);
        await flushAsync();
        expect(result.optionsWithPinned.value).toEqual([
            { value: 'u1', label: 'Alice Adams' },
            { value: 'u2', label: 'Bob Brown' },
        ]);

        // Second search fails; spinner stops, error is set, pinned Alice stays intact
        result.setSearch('carol');
        await vi.advanceTimersByTimeAsync(0);
        await flushAsync();
        expect(result.loading.value).toBe(false);
        expect(result.error.value).toBe('Server unavailable');
        expect(result.selectedOptions.value).toEqual(pinned);
        expect(result.optionsWithPinned.value[0]).toEqual({ value: 'u1', label: 'Alice Adams' });

        // Retry skips cache and recovers cleanly
        await result.retry();
        expect(result.error.value).toBeNull();
        expect(result.items.value).toEqual([{ value: 'u3', label: 'Carol Clark' }]);
        expect(result.optionsWithPinned.value[0]).toEqual({ value: 'u1', label: 'Alice Adams' });
        scope.stop();
    });

    it('aborts in-flight request and clears loading when a cached search hits, ignoring delayed stale resolution', async () => {
        let slowSignal: AbortSignal | undefined;
        const slowDeferred = createDeferred<Response>();

        fetchMock
            .mockResolvedValueOnce(
                makeJsonResponse({
                    data: [{ value: 'aberdeen', label: 'Aberdeen' }],
                    meta: { current_page: 1, per_page: 2, has_more: false, total: 1 },
                }),
            )
            .mockImplementationOnce(async (_input, init) => {
                slowSignal = init?.signal ?? undefined;
                return slowDeferred.promise;
            });

        const scope = effectScope();
        const result = scope.run(() =>
            useRemoteOptions({
                path: 'city',
                remote: makeRemoteConfig({ debounceMs: 0 }),
                contextToken: 'tok_cache_race',
                state: {},
            }),
        )!;

        // Populate cache for "ab"
        result.setSearch('ab');
        await vi.advanceTimersByTimeAsync(0);
        await flushAsync();
        expect(result.items.value).toEqual([{ value: 'aberdeen', label: 'Aberdeen' }]);
        expect(fetchMock).toHaveBeenCalledTimes(1);

        // Start slow request for "abc"
        result.setSearch('abc');
        await vi.advanceTimersByTimeAsync(0);
        await flushAsync();
        expect(fetchMock).toHaveBeenCalledTimes(2);
        expect(result.loading.value).toBe(true);
        expect(slowSignal?.aborted).toBe(false);

        // Return to cached "ab" while "abc" is still in flight
        result.setSearch('ab');
        await vi.advanceTimersByTimeAsync(0);
        await flushAsync();

        expect(fetchMock).toHaveBeenCalledTimes(2);
        expect(slowSignal?.aborted).toBe(true);
        expect(result.loading.value).toBe(false);
        expect(result.items.value).toEqual([{ value: 'aberdeen', label: 'Aberdeen' }]);

        // Delayed "abc" resolution (ignoring abort) must NOT overwrite cached "ab" results
        slowDeferred.resolve(
            makeJsonResponse({
                data: [{ value: 'abc-stale', label: 'ABC Stale' }],
                meta: { current_page: 1, per_page: 2, has_more: false, total: 1 },
            }),
        );
        await flushAsync();

        expect(result.loading.value).toBe(false);
        expect(result.items.value).toEqual([{ value: 'aberdeen', label: 'Aberdeen' }]);
        scope.stop();
    });
});
