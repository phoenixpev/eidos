import { effectScope, nextTick, reactive, ref } from 'vue';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { useLookup } from '@/composables/useLookup';
import { getByPath, setByPathMutable } from '@/engine/path';
import type {
    FieldLookupConfig,
    FieldSchema,
    FormBuilderRuntime,
    LookupResponsePayload,
    RepeaterRowScope,
    SetValueOptions,
} from '@/types';

function makeLookupConfig(overrides: Partial<FieldLookupConfig> = {}): FieldLookupConfig {
    return {
        endpoint: '/_form-builder/address-form/fields/postcode/lookup',
        trigger: 'action_button',
        buttonLabel: 'Find Address',
        mapsTo: ['street', 'city', 'county'],
        dependsOn: ['country'],
        overwriteDirty: false,
        debounceMs: 400,
        minChars: 2,
        ...overrides,
    };
}

function makeJsonResponse(body: unknown, status = 200): Response {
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

function makeMockRuntime(
    initialValues: Record<string, unknown> = {},
    initialTouchedByUser: string[] = [],
) {
    const values = reactive<Record<string, unknown>>({ ...initialValues });
    const contextToken = ref('ctx_lookup_token');
    const touchedByUser = new Set<string>(initialTouchedByUser);

    const setValue = vi.fn(
        (
            path: string,
            value: unknown,
            _field?: FieldSchema,
            options?: SetValueOptions,
        ): void => {
            setByPathMutable(values, path, value);
            if ((options?.source ?? 'user') === 'user') {
                touchedByUser.add(path);
            }
        },
    );
    const getValue = vi.fn((path: string): unknown => getByPath(values, path));
    const isTouchedByUser = vi.fn((path: string): boolean => touchedByUser.has(path));
    const emitEvent = vi.fn();

    const runtime = {
        values,
        contextToken,
        getValue,
        setValue,
        isTouchedByUser,
        emitEvent,
    } as unknown as FormBuilderRuntime;

    return {
        runtime,
        values,
        contextToken,
        touchedByUser,
        getValue,
        setValue,
        isTouchedByUser,
        emitEvent,
    };
}

describe('useLookup', () => {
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

    it('fires POST with X-Form-Context-Token on action_button trigger and applies mapped values with source=lookup', async () => {
        const mock = makeMockRuntime({
            postcode: 'SW1A 1AA',
            country: 'GB',
            street: null,
            city: null,
            county: null,
        });
        const payload: LookupResponsePayload = {
            found: true,
            values: {
                street: '10 Downing Street',
                city: 'London',
                county: 'Greater London',
            },
            message: 'Address found.',
            meta: {},
        };
        const deferred = createDeferred<Response>();
        fetchMock.mockReturnValueOnce(deferred.promise);

        const scope = effectScope();
        const lookup = scope.run(() =>
            useLookup({
                path: 'postcode',
                lookup: makeLookupConfig({ trigger: 'action_button' }),
                runtime: mock.runtime,
            }),
        )!;

        // Wrong trigger methods must be ignored for action_button fields.
        lookup.onBlurLookup();
        lookup.onValueChangeLookup('SW1A 1AA');
        await vi.advanceTimersByTimeAsync(1000);
        expect(fetchMock).not.toHaveBeenCalled();

        const triggerPromise = lookup.triggerLookup();
        expect(lookup.loading.value).toBe(true);
        expect(fetchMock).toHaveBeenCalledTimes(1);

        const call = fetchMock.mock.calls[0];
        expect(call).toBeDefined();
        const [url, init] = call!;
        expect(url).toBe('/_form-builder/address-form/fields/postcode/lookup');
        expect(init?.method).toBe('POST');
        const headers = new Headers(init?.headers);
        expect(headers.get('Accept')).toBe('application/json');
        expect(headers.get('Content-Type')).toBe('application/json');
        expect(headers.get('X-Form-Context-Token')).toBe('ctx_lookup_token');
        expect(JSON.parse(String(init?.body))).toEqual({
            contextToken: 'ctx_lookup_token',
            value: 'SW1A 1AA',
            dependencies: { country: 'GB' },
        });

        deferred.resolve(makeJsonResponse(payload));
        await triggerPromise;

        expect(lookup.loading.value).toBe(false);
        expect(lookup.error.value).toBeNull();
        expect(lookup.notFound.value).toBe(false);
        expect(lookup.statusMessage.value).toBe('Address found.');
        expect(mock.values.street).toBe('10 Downing Street');
        expect(mock.values.city).toBe('London');
        expect(mock.values.county).toBe('Greater London');

        // Lookup writes never mark targets as touchedByUser.
        expect(mock.touchedByUser.size).toBe(0);
        expect(mock.setValue).toHaveBeenCalledWith(
            'street',
            '10 Downing Street',
            undefined,
            { source: 'lookup' },
        );
        expect(mock.emitEvent).toHaveBeenCalledWith('lookup-completed', {
            path: 'postcode',
            found: true,
            appliedFields: ['street', 'city', 'county'],
            message: 'Address found.',
        });

        scope.stop();
    });

    it('supports on_blur trigger and skips blank or below-minChars values', async () => {
        const mock = makeMockRuntime({
            postcode: '   ',
            country: 'GB',
            city: null,
        });
        fetchMock.mockResolvedValueOnce(
            makeJsonResponse({
                found: true,
                values: { city: 'Manchester' },
                message: null,
                meta: {},
            }),
        );

        const scope = effectScope();
        const lookup = scope.run(() =>
            useLookup({
                path: 'postcode',
                lookup: makeLookupConfig({ trigger: 'on_blur', minChars: 3 }),
                runtime: mock.runtime,
            }),
        )!;

        // Blank value skipped.
        lookup.onBlurLookup();
        await flushAsync();
        expect(fetchMock).not.toHaveBeenCalled();

        // Below minChars skipped.
        mock.values.postcode = 'M1';
        lookup.onBlurLookup();
        await flushAsync();
        expect(fetchMock).not.toHaveBeenCalled();

        // Change trigger ignored for on_blur config.
        lookup.onValueChangeLookup('M1 1AE');
        await vi.advanceTimersByTimeAsync(1000);
        expect(fetchMock).not.toHaveBeenCalled();

        // Valid value triggers lookup on blur.
        mock.values.postcode = 'M1 1AE';
        lookup.onBlurLookup();
        await flushAsync();

        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(mock.values.city).toBe('Manchester');
        expect(lookup.loading.value).toBe(false);

        scope.stop();
    });

    it('debounces debounced_change trigger and respects minChars', async () => {
        const mock = makeMockRuntime({
            postcode: '',
            country: 'GB',
            city: null,
        });
        fetchMock.mockResolvedValueOnce(
            makeJsonResponse({
                found: true,
                values: { city: 'Edinburgh' },
                message: null,
                meta: {},
            }),
        );

        const scope = effectScope();
        const lookup = scope.run(() =>
            useLookup({
                path: 'postcode',
                lookup: makeLookupConfig({
                    trigger: 'debounced_change',
                    debounceMs: 250,
                    minChars: 3,
                }),
                runtime: mock.runtime,
            }),
        )!;

        // onBlur ignored for debounced_change trigger.
        mock.values.postcode = 'EH1 1YZ';
        lookup.onBlurLookup();
        await flushAsync();
        expect(fetchMock).not.toHaveBeenCalled();

        // Below minChars does not schedule request.
        lookup.onValueChangeLookup('EH');
        await vi.advanceTimersByTimeAsync(500);
        expect(fetchMock).not.toHaveBeenCalled();

        // Rapid typing debounces to the last value only.
        lookup.onValueChangeLookup('EH1');
        await vi.advanceTimersByTimeAsync(150);
        lookup.onValueChangeLookup('EH1 1Y');
        await vi.advanceTimersByTimeAsync(150);
        expect(fetchMock).not.toHaveBeenCalled();

        lookup.onValueChangeLookup('EH1 1YZ');
        await vi.advanceTimersByTimeAsync(249);
        expect(fetchMock).not.toHaveBeenCalled();

        await vi.advanceTimersByTimeAsync(1);
        await flushAsync();

        expect(fetchMock).toHaveBeenCalledTimes(1);
        const call = fetchMock.mock.calls[0];
        expect(call).toBeDefined();
        expect(JSON.parse(String(call![1]?.body))).toEqual({
            contextToken: 'ctx_lookup_token',
            value: 'EH1 1YZ',
            dependencies: { country: 'GB' },
        });
        expect(mock.values.city).toBe('Edinburgh');

        scope.stop();
    });

    it('aborts superseded requests and discards out-of-order late responses', async () => {
        const mock = makeMockRuntime({ postcode: 'FIRST', city: null });
        let firstSignal: AbortSignal | undefined;
        const firstDeferred = createDeferred<Response>();
        const secondDeferred = createDeferred<Response>();

        fetchMock.mockImplementationOnce(async (_url, init) => {
            firstSignal = init?.signal ?? undefined;
            return firstDeferred.promise;
        });
        fetchMock.mockImplementationOnce(async () => secondDeferred.promise);

        const scope = effectScope();
        const lookup = scope.run(() =>
            useLookup({
                path: 'postcode',
                lookup: makeLookupConfig(),
                runtime: mock.runtime,
            }),
        )!;

        const firstCall = lookup.triggerLookup();
        expect(firstSignal?.aborted).toBe(false);

        mock.values.postcode = 'SECOND';
        const secondCall = lookup.triggerLookup();
        expect(firstSignal?.aborted).toBe(true);

        secondDeferred.resolve(
            makeJsonResponse({
                found: true,
                values: { city: 'New City' },
                message: 'Second won.',
                meta: {},
            }),
        );
        await secondCall;

        // Even if the first request ignores AbortSignal and resolves later, it must be discarded.
        firstDeferred.resolve(
            makeJsonResponse({
                found: true,
                values: { city: 'Stale City' },
                message: 'First stale.',
                meta: {},
            }),
        );
        await firstCall;

        expect(mock.values.city).toBe('New City');
        expect(lookup.statusMessage.value).toBe('Second won.');
        expect(lookup.loading.value).toBe(false);
        expect(mock.emitEvent).toHaveBeenCalledTimes(1);

        scope.stop();
    });

    it('aborts in-flight requests and discards late responses when hidden or unmounted', async () => {
        const mock = makeMockRuntime({ postcode: 'SW1A 1AA', city: null });
        const visible = ref(true);
        let hideSignal: AbortSignal | undefined;
        const hideDeferred = createDeferred<Response>();

        fetchMock.mockImplementationOnce(async (_url, init) => {
            hideSignal = init?.signal ?? undefined;
            return hideDeferred.promise;
        });

        const scope = effectScope();
        const lookup = scope.run(() =>
            useLookup({
                path: 'postcode',
                lookup: makeLookupConfig(),
                visible,
                runtime: mock.runtime,
            }),
        )!;

        const hiddenCall = lookup.triggerLookup();
        expect(lookup.loading.value).toBe(true);
        expect(hideSignal?.aborted).toBe(false);

        visible.value = false;
        await nextTick();
        expect(hideSignal?.aborted).toBe(true);
        expect(lookup.loading.value).toBe(false);

        hideDeferred.resolve(
            makeJsonResponse({
                found: true,
                values: { city: 'Should Not Apply' },
                message: null,
                meta: {},
            }),
        );
        await hiddenCall;
        expect(mock.values.city).toBeNull();
        expect(mock.setValue).not.toHaveBeenCalled();

        // Also test scope disposal aborting an in-flight request and pending debounce timer.
        visible.value = true;
        await nextTick();

        let disposeSignal: AbortSignal | undefined;
        const disposeDeferred = createDeferred<Response>();
        fetchMock.mockImplementationOnce(async (_url, init) => {
            disposeSignal = init?.signal ?? undefined;
            return disposeDeferred.promise;
        });

        const disposedLookup = scope.run(() =>
            useLookup({
                path: 'postcode',
                lookup: makeLookupConfig({ trigger: 'debounced_change', debounceMs: 200 }),
                runtime: mock.runtime,
            }),
        )!;

        const inFlight = disposedLookup.triggerLookup();
        expect(disposeSignal?.aborted).toBe(false);
        disposedLookup.onValueChangeLookup('NEW1 2AB');

        scope.stop();
        expect(disposeSignal?.aborted).toBe(true);

        disposeDeferred.resolve(
            makeJsonResponse({
                found: true,
                values: { city: 'After Unmount' },
                message: null,
                meta: {},
            }),
        );
        await inFlight;
        await vi.advanceTimersByTimeAsync(500);

        expect(fetchMock).toHaveBeenCalledTimes(2);
        expect(mock.values.city).toBeNull();
        expect(mock.emitEvent).not.toHaveBeenCalled();
    });

    it('cancels pending debounce timer and in-flight request when input shrinks below minChars', async () => {
        const mock = makeMockRuntime({ postcode: 'SW1', city: null });
        let firstSignal: AbortSignal | undefined;
        const firstDeferred = createDeferred<Response>();

        fetchMock.mockImplementationOnce(async (_url, init) => {
            firstSignal = init?.signal ?? undefined;
            return firstDeferred.promise;
        });

        const scope = effectScope();
        const lookup = scope.run(() =>
            useLookup({
                path: 'postcode',
                lookup: makeLookupConfig({
                    trigger: 'debounced_change',
                    debounceMs: 100,
                    minChars: 3,
                }),
                runtime: mock.runtime,
            }),
        )!;

        lookup.onValueChangeLookup('SW1');
        await vi.advanceTimersByTimeAsync(100);
        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(lookup.loading.value).toBe(true);

        lookup.onValueChangeLookup('S');
        expect(firstSignal?.aborted).toBe(true);
        expect(lookup.loading.value).toBe(false);

        firstDeferred.resolve(
            makeJsonResponse({
                found: true,
                values: { city: 'Late London' },
                message: null,
                meta: {},
            }),
        );
        await flushAsync();
        await vi.advanceTimersByTimeAsync(500);

        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(mock.values.city).toBeNull();

        scope.stop();
    });

    it('enforces mapsTo allowlist client-side as defense-in-depth', async () => {
        const mock = makeMockRuntime({
            postcode: 'EC1A 1BB',
            street: null,
            city: null,
            is_admin: false,
            secret_note: 'keep',
        });

        fetchMock.mockResolvedValueOnce(
            makeJsonResponse({
                found: true,
                values: {
                    street: '1 St Martins Le Grand',
                    city: 'London',
                    is_admin: true,
                    secret_note: 'overwritten',
                },
                message: null,
                meta: {},
            }),
        );

        const scope = effectScope();
        const lookup = scope.run(() =>
            useLookup({
                path: 'postcode',
                lookup: makeLookupConfig({ mapsTo: ['street', 'city'] }),
                runtime: mock.runtime,
            }),
        )!;

        await lookup.triggerLookup();

        expect(mock.values.street).toBe('1 St Martins Le Grand');
        expect(mock.values.city).toBe('London');
        expect(mock.values.is_admin).toBe(false);
        expect(mock.values.secret_note).toBe('keep');
        expect(mock.emitEvent).toHaveBeenCalledWith('lookup-completed', {
            path: 'postcode',
            found: true,
            appliedFields: ['street', 'city'],
            message: null,
        });

        scope.stop();
    });

    it('respects touchedByUser when overwriteDirty is false, and allows forceOverwrite or overwriteDirty=true', async () => {
        const mock = makeMockRuntime(
            {
                postcode: 'SW1A 1AA',
                street: null,
                city: 'Custom City',
                county: null,
            },
            ['city'],
        );

        const responseBody: LookupResponsePayload = {
            found: true,
            values: {
                street: '10 Downing Street',
                city: 'London',
                county: 'Greater London',
            },
            message: null,
            meta: {},
        };

        fetchMock
            .mockResolvedValueOnce(makeJsonResponse(responseBody))
            .mockResolvedValueOnce(makeJsonResponse(responseBody))
            .mockResolvedValueOnce(makeJsonResponse(responseBody));

        const overwriteDirty = ref(false);
        const scope = effectScope();
        const lookup = scope.run(() =>
            useLookup({
                path: 'postcode',
                lookup: () =>
                    makeLookupConfig({
                        overwriteDirty: overwriteDirty.value,
                    }),
                runtime: mock.runtime,
            }),
        )!;

        // 1. overwriteDirty: false preserves touchedByUser `city`.
        await lookup.triggerLookup();
        expect(mock.values.street).toBe('10 Downing Street');
        expect(mock.values.city).toBe('Custom City');
        expect(mock.values.county).toBe('Greater London');
        expect(mock.emitEvent).toHaveBeenLastCalledWith('lookup-completed', {
            path: 'postcode',
            found: true,
            appliedFields: ['street', 'county'],
            message: null,
        });

        // 2. forceOverwrite: true overrides touchedByUser even when overwriteDirty is false.
        await lookup.triggerLookup({ forceOverwrite: true });
        expect(mock.values.city).toBe('London');
        expect(mock.emitEvent).toHaveBeenLastCalledWith('lookup-completed', {
            path: 'postcode',
            found: true,
            appliedFields: ['street', 'city', 'county'],
            message: null,
        });

        // 3. overwriteDirty: true overrides touchedByUser without forceOverwrite.
        mock.values.city = 'Another Manual Edit';
        overwriteDirty.value = true;
        await lookup.triggerLookup();
        expect(mock.values.city).toBe('London');

        scope.stop();
    });

    it('resolves repeater-relative mapsTo and dependsOn paths using rowScope', async () => {
        const mock = makeMockRuntime({
            currency: 'GBP',
            items: [{ sku: 'WIDGET-1', unit_price: null, label: null }],
        });
        const items = mock.values.items as Array<Record<string, unknown>>;
        const row = items[0]!;
        const rowScope: RepeaterRowScope = {
            path: 'items.0',
            index: 0,
            row,
            parent: null,
        };

        fetchMock.mockResolvedValueOnce(
            makeJsonResponse({
                found: true,
                values: {
                    '$.unit_price': 49.99,
                    '$.label': 'Premium Widget',
                },
                message: null,
                meta: {},
            }),
        );

        const scope = effectScope();
        const lookup = scope.run(() =>
            useLookup({
                path: 'items.0.sku',
                lookup: makeLookupConfig({
                    mapsTo: ['$.unit_price', '$.label'],
                    dependsOn: ['../currency'],
                }),
                rowScope,
                runtime: mock.runtime,
            }),
        )!;

        await lookup.triggerLookup();

        const call = fetchMock.mock.calls[0];
        expect(call).toBeDefined();
        expect(JSON.parse(String(call![1]?.body))).toEqual({
            contextToken: 'ctx_lookup_token',
            value: 'WIDGET-1',
            dependencies: { '../currency': 'GBP' },
        });
        expect(row.unit_price).toBe(49.99);
        expect(row.label).toBe('Premium Widget');
        expect(mock.emitEvent).toHaveBeenCalledWith('lookup-completed', {
            path: 'items.0.sku',
            found: true,
            appliedFields: ['items.0.unit_price', 'items.0.label'],
            message: null,
        });

        scope.stop();
    });

    it('handles found: false without overwriting existing values and clears notFound on subsequent hit', async () => {
        const mock = makeMockRuntime({
            postcode: 'ZZ99 9ZZ',
            street: 'Existing Street',
            city: 'Existing City',
        });

        fetchMock
            .mockResolvedValueOnce(
                makeJsonResponse({
                    found: false,
                    values: {},
                    message: 'No matching record found.',
                    meta: {},
                }),
            )
            .mockResolvedValueOnce(
                makeJsonResponse({
                    found: true,
                    values: { street: '221B Baker Street', city: 'London' },
                    message: null,
                    meta: {},
                }),
            );

        const scope = effectScope();
        const lookup = scope.run(() =>
            useLookup({
                path: 'postcode',
                lookup: makeLookupConfig(),
                runtime: mock.runtime,
            }),
        )!;

        await lookup.triggerLookup();

        expect(lookup.notFound.value).toBe(true);
        expect(lookup.statusMessage.value).toBe('No matching record found.');
        expect(lookup.error.value).toBeNull();
        expect(lookup.loading.value).toBe(false);
        expect(mock.values.street).toBe('Existing Street');
        expect(mock.values.city).toBe('Existing City');
        expect(mock.setValue).not.toHaveBeenCalled();
        expect(mock.emitEvent).toHaveBeenCalledWith('lookup-completed', {
            path: 'postcode',
            found: false,
            appliedFields: [],
            message: 'No matching record found.',
        });

        mock.values.postcode = 'NW1 6XE';
        await lookup.triggerLookup();

        expect(lookup.notFound.value).toBe(false);
        expect(lookup.statusMessage.value).toBeNull();
        expect(mock.values.street).toBe('221B Baker Street');
        expect(mock.values.city).toBe('London');

        scope.stop();
    });

    it('surfaces HTTP and network errors cleanly without mutating fields or emitting lookup-completed', async () => {
        const mock = makeMockRuntime({ postcode: 'SW1A 1AA', city: 'Kept' });

        fetchMock
            .mockResolvedValueOnce(
                makeJsonResponse({ error: 'forbidden_lookup', message: 'Lookup forbidden.' }, 403),
            )
            .mockRejectedValueOnce(new TypeError('Failed to fetch'))
            .mockResolvedValueOnce(
                makeJsonResponse({
                    found: true,
                    values: { city: 'London' },
                    message: null,
                    meta: {},
                }),
            );

        const scope = effectScope();
        const lookup = scope.run(() =>
            useLookup({
                path: 'postcode',
                lookup: makeLookupConfig(),
                runtime: mock.runtime,
            }),
        )!;

        await lookup.triggerLookup();
        expect(lookup.loading.value).toBe(false);
        expect(lookup.notFound.value).toBe(false);
        expect(lookup.error.value).toBe('Lookup forbidden.');
        expect(mock.values.city).toBe('Kept');
        expect(mock.setValue).not.toHaveBeenCalled();
        expect(mock.emitEvent).not.toHaveBeenCalled();

        await lookup.triggerLookup();
        expect(lookup.loading.value).toBe(false);
        expect(lookup.error.value).toBe('Failed to fetch');
        expect(mock.emitEvent).not.toHaveBeenCalled();

        await lookup.triggerLookup();
        expect(lookup.error.value).toBeNull();
        expect(mock.values.city).toBe('London');
        expect(mock.emitEvent).toHaveBeenCalledTimes(1);

        scope.stop();
    });

    it('does not trigger requests while disabled or readonly', async () => {
        const mock = makeMockRuntime({ postcode: 'SW1A 1AA' });
        const disabled = ref(true);
        const readonly = ref(false);

        const scope = effectScope();
        const lookup = scope.run(() =>
            useLookup({
                path: 'postcode',
                lookup: makeLookupConfig({ trigger: 'action_button' }),
                disabled,
                readonly,
                runtime: mock.runtime,
            }),
        )!;

        await lookup.triggerLookup();
        expect(fetchMock).not.toHaveBeenCalled();

        disabled.value = false;
        readonly.value = true;
        await lookup.triggerLookup();
        expect(fetchMock).not.toHaveBeenCalled();

        scope.stop();
    });
});
