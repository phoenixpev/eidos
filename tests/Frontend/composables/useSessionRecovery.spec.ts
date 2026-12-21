import { effectScope, ref } from 'vue';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
    CONTEXT_TOKEN_HEADER,
    parseServerTimeHeader,
    SERVER_TIME_HEADER,
    useSessionRecovery,
} from '@/composables/useSessionRecovery';
import {
    CONTEXT_TOKEN_HEADER as HTTP_CONTEXT_TOKEN_HEADER,
    DEFAULT_FETCH_TIMEOUT_MS,
    FormHttpError,
    SERVER_TIME_HEADER as HTTP_SERVER_TIME_HEADER,
} from '@/engine/http';

function createDeferred<T>() {
    let resolve!: (value: T) => void;
    let reject!: (reason?: unknown) => void;
    const promise = new Promise<T>((res, rej) => {
        resolve = res;
        reject = rej;
    });
    return { promise, resolve, reject };
}

function makeJsonResponse(
    body: unknown,
    status = 200,
    extraHeaders: Record<string, string> = {},
): Response {
    return new Response(JSON.stringify(body), {
        status,
        headers: {
            'content-type': 'application/json',
            ...extraHeaders,
        },
    });
}

describe('useSessionRecovery', () => {
    const fetchMock = vi.fn<typeof fetch>();

    beforeEach(() => {
        vi.useFakeTimers();
        vi.setSystemTime(new Date('2026-12-21T19:00:00.000Z'));
        fetchMock.mockReset();
        vi.stubGlobal('fetch', fetchMock);
    });

    afterEach(() => {
        vi.useRealTimers();
        vi.unstubAllGlobals();
    });

    describe('parseServerTimeHeader', () => {
        it('parses ISO-8601, unix seconds, and unix milliseconds safely', () => {
            expect(parseServerTimeHeader('2026-12-21T19:00:05.000Z')).toBe(
                Date.parse('2026-12-21T19:00:05.000Z'),
            );
            expect(parseServerTimeHeader('2026-12-21T20:00:05+01:00')).toBe(
                Date.parse('2026-12-21T19:00:05.000Z'),
            );
            expect(parseServerTimeHeader('1797879605')).toBe(1_797_879_605_000);
            expect(parseServerTimeHeader('1797879605.25')).toBe(1_797_879_605_250);
            expect(parseServerTimeHeader('1797879605123')).toBe(1_797_879_605_123);
        });

        it.each<string | null | undefined>([
            null,
            undefined,
            '',
            '   ',
            'not-a-date',
            '0',
            '-1797879605',
            '2026-13-45T99:99:99Z',
            '99999999999999999999',
        ])('returns null for invalid header value %j', (raw) => {
            expect(parseServerTimeHeader(raw)).toBeNull();
        });
    });

    it('deduplicates concurrent recover() calls into one shared in-flight request with required headers', async () => {
        const refreshDeferred = createDeferred<Response>();
        fetchMock.mockReturnValueOnce(refreshDeferred.promise);

        const tokenRef = ref('tok_old');
        const onRecovered = vi.fn();
        const scope = effectScope();
        const recovery = scope.run(() =>
            useSessionRecovery({
                contextRefreshEndpoint: '/_form-builder/demo/context',
                contextToken: tokenRef,
                onRecovered,
            }),
        )!;

        const p1 = recovery.recover();
        const p2 = recovery.recover();
        const p3 = recovery.recover();

        expect(p1).toBe(p2);
        expect(p2).toBe(p3);
        expect(recovery.recovering.value).toBe(true);
        expect(fetchMock).toHaveBeenCalledTimes(1);

        const firstCall = fetchMock.mock.calls[0];
        const url = firstCall?.[0];
        const init = firstCall?.[1];
        expect(url).toBe('/_form-builder/demo/context');
        expect(init?.method).toBe('POST');
        expect(init?.credentials).toBe('same-origin');
        const headers = new Headers(init?.headers);
        expect(headers.get('Accept')).toBe('application/json');
        expect(headers.get(CONTEXT_TOKEN_HEADER)).toBe('tok_old');

        refreshDeferred.resolve(
            makeJsonResponse(
                { contextToken: 'tok_new' },
                200,
                { [SERVER_TIME_HEADER]: '2026-12-21T19:00:07.500Z' },
            ),
        );

        expect(await Promise.all([p1, p2, p3])).toEqual([true, true, true]);
        expect(tokenRef.value).toBe('tok_new');
        expect(recovery.contextToken.value).toBe('tok_new');
        expect(recovery.serverClockSkewMs.value).toBe(7500);
        expect(recovery.recovering.value).toBe(false);
        expect(onRecovered).toHaveBeenCalledWith('tok_new');

        scope.stop();
    });

    it('tracks clock skew from unix seconds and milliseconds headers and ignores invalid headers', async () => {
        const nowSeconds = Math.floor(Date.now() / 1000);
        const nowMs = Date.now();
        fetchMock
            .mockResolvedValueOnce(
                makeJsonResponse(
                    { contextToken: 'tok_2' },
                    200,
                    { [SERVER_TIME_HEADER]: String(nowSeconds - 12) },
                ),
            )
            .mockResolvedValueOnce(
                makeJsonResponse(
                    { contextToken: 'tok_3' },
                    200,
                    { [SERVER_TIME_HEADER]: String(nowMs + 3456) },
                ),
            )
            .mockResolvedValueOnce(
                makeJsonResponse(
                    { contextToken: 'tok_4' },
                    200,
                    { [SERVER_TIME_HEADER]: 'invalid-time' },
                ),
            );

        const scope = effectScope();
        const recovery = scope.run(() =>
            useSessionRecovery({
                contextRefreshEndpoint: '/_form-builder/demo/context',
                contextToken: 'tok_1',
            }),
        )!;

        expect(await recovery.recover()).toBe(true);
        expect(recovery.serverClockSkewMs.value).toBe(-12_000);

        expect(await recovery.recover()).toBe(true);
        expect(recovery.serverClockSkewMs.value).toBe(3456);

        expect(await recovery.recover()).toBe(true);
        // Invalid header preserves the last valid skew measurement.
        expect(recovery.serverClockSkewMs.value).toBe(3456);

        scope.stop();
    });

    it('retries once on 419, invalid_context_token, and context_token_expired with the refreshed token', async () => {
        fetchMock
            .mockResolvedValueOnce(makeJsonResponse({ contextToken: 'tok_refreshed_1' }, 200))
            .mockResolvedValueOnce(makeJsonResponse({ contextToken: 'tok_refreshed_2' }, 200))
            .mockResolvedValueOnce(makeJsonResponse({ contextToken: 'tok_refreshed_3' }, 200));

        const scope = effectScope();
        const recovery = scope.run(() =>
            useSessionRecovery({
                contextRefreshEndpoint: '/_form-builder/demo/context',
                contextToken: 'tok_initial',
            }),
        )!;

        // 1. 419 FormHttpError
        const fn419 = vi
            .fn<(token: string) => Promise<string>>()
            .mockRejectedValueOnce(new FormHttpError('Page expired', 419))
            .mockResolvedValueOnce('ok-419');
        expect(await recovery.withRecovery(fn419)).toBe('ok-419');
        expect(fn419).toHaveBeenCalledTimes(2);
        expect(fn419).toHaveBeenNthCalledWith(1, 'tok_initial');
        expect(fn419).toHaveBeenNthCalledWith(2, 'tok_refreshed_1');

        // 2. 403 invalid_context_token (matches VerifyFormContextToken)
        const fnInvalid = vi
            .fn<(token: string) => Promise<string>>()
            .mockRejectedValueOnce(
                new FormHttpError('Invalid token', 403, 'invalid_context_token'),
            )
            .mockResolvedValueOnce('ok-invalid');
        expect(await recovery.withRecovery(fnInvalid)).toBe('ok-invalid');
        expect(fnInvalid).toHaveBeenNthCalledWith(2, 'tok_refreshed_2');

        // 3. context_token_expired
        const fnExpired = vi
            .fn<(token: string) => Promise<string>>()
            .mockRejectedValueOnce(
                new FormHttpError('Expired token', 403, 'context_token_expired'),
            )
            .mockResolvedValueOnce('ok-expired');
        expect(await recovery.withRecovery(fnExpired)).toBe('ok-expired');
        expect(fnExpired).toHaveBeenNthCalledWith(2, 'tok_refreshed_3');
        expect(fetchMock).toHaveBeenCalledTimes(3);

        scope.stop();
    });

    it('strictly caps retries at 1 even when the retried call fails with 419 again', async () => {
        fetchMock.mockImplementation(async () =>
            makeJsonResponse({ contextToken: 'tok_new' }, 200),
        );

        const scope = effectScope();
        const recovery = scope.run(() =>
            useSessionRecovery({
                contextRefreshEndpoint: '/_form-builder/demo/context',
                contextToken: 'tok_old',
            }),
        )!;

        const persistentError = new FormHttpError('Still expired', 419);
        const fn = vi
            .fn<(token: string) => Promise<string>>()
            .mockRejectedValue(persistentError);

        await expect(recovery.withRecovery(fn)).rejects.toBe(persistentError);
        expect(fn).toHaveBeenCalledTimes(2);
        expect(fetchMock).toHaveBeenCalledTimes(1);

        // Also enforce single-retry cap for raw Response returns.
        const responseFn = vi
            .fn<(token: string) => Promise<Response>>()
            .mockImplementation(async () => makeJsonResponse({ message: 'Expired' }, 419));

        const res = await recovery.withRecovery(responseFn);
        expect(res.status).toBe(419);
        expect(responseFn).toHaveBeenCalledTimes(2);
        expect(fetchMock).toHaveBeenCalledTimes(2);

        scope.stop();
    });

    it('never retries 403 preview_token_read_only or 410 guest_link_consumed (thrown or Response)', async () => {
        const scope = effectScope();
        const recovery = scope.run(() =>
            useSessionRecovery({
                contextRefreshEndpoint: '/_form-builder/demo/context',
                contextToken: 'tok_preview',
            }),
        )!;

        // Thrown FormHttpError cases
        const previewErr = new FormHttpError(
            'Preview tokens are read-only.',
            403,
            'preview_token_read_only',
        );
        const previewErrWith419 = new FormHttpError(
            'Preview tokens are read-only.',
            419,
            'preview_token_read_only',
        );
        const guestConsumedErr = new FormHttpError(
            'This guest link has already been used.',
            410,
            'guest_link_consumed',
        );

        expect(recovery.isRecoverableError(previewErr)).toBe(false);
        expect(recovery.isRecoverableError(previewErrWith419)).toBe(false);
        expect(recovery.isRecoverableError(guestConsumedErr)).toBe(false);

        const fnPreview = vi.fn(async () => {
            throw previewErr;
        });
        await expect(recovery.withRecovery(fnPreview)).rejects.toBe(previewErr);
        expect(fnPreview).toHaveBeenCalledTimes(1);

        const fnGuest = vi.fn(async () => {
            throw guestConsumedErr;
        });
        await expect(recovery.withRecovery(fnGuest)).rejects.toBe(guestConsumedErr);
        expect(fnGuest).toHaveBeenCalledTimes(1);

        // Raw Response cases (body must remain readable / unconsumed)
        const fnPreviewResp = vi.fn(async () =>
            makeJsonResponse({ error: 'preview_token_read_only' }, 403),
        );
        const previewRes = await recovery.withRecovery(fnPreviewResp);
        expect(previewRes.status).toBe(403);
        expect(await previewRes.json()).toEqual({ error: 'preview_token_read_only' });
        expect(fnPreviewResp).toHaveBeenCalledTimes(1);

        const fnGuestResp = vi.fn(async () =>
            makeJsonResponse({ error: 'guest_link_consumed' }, 410),
        );
        const guestRes = await recovery.withRecovery(fnGuestResp);
        expect(guestRes.status).toBe(410);
        expect(await guestRes.json()).toEqual({ error: 'guest_link_consumed' });
        expect(fnGuestResp).toHaveBeenCalledTimes(1);

        expect(fetchMock).not.toHaveBeenCalled();
        scope.stop();
    });

    it('rejects unsafe refresh endpoints and aborts in-flight refresh cleanly on scope dispose', async () => {
        const unsafeScope = effectScope();
        const unsafeRecovery = unsafeScope.run(() =>
            useSessionRecovery({
                contextRefreshEndpoint: 'https://evil.example/refresh',
                contextToken: 'tok_1',
            }),
        )!;

        expect(await unsafeRecovery.recover()).toBe(false);
        expect(fetchMock).not.toHaveBeenCalled();
        unsafeScope.stop();

        let capturedSignal: AbortSignal | undefined;
        const pendingDeferred = createDeferred<Response>();
        fetchMock.mockImplementationOnce(async (_url, init) => {
            capturedSignal = init?.signal ?? undefined;
            return pendingDeferred.promise;
        });

        const tokenRef = ref('tok_initial');
        const scope = effectScope();
        const recovery = scope.run(() =>
            useSessionRecovery({
                contextRefreshEndpoint: '/_form-builder/demo/context',
                contextToken: tokenRef,
            }),
        )!;

        const inFlight = recovery.recover();
        expect(capturedSignal?.aborted).toBe(false);

        scope.stop();
        expect(capturedSignal?.aborted).toBe(true);
        expect(recovery.recovering.value).toBe(false);

        pendingDeferred.resolve(makeJsonResponse({ contextToken: 'tok_after_dispose' }, 200));
        expect(await inFlight).toBe(false);
        expect(tokenRef.value).toBe('tok_initial');
        expect(await recovery.recover()).toBe(false);
        expect(fetchMock).toHaveBeenCalledTimes(1);
    });

    it('re-exports header constants from engine/http', () => {
        expect(CONTEXT_TOKEN_HEADER).toBe(HTTP_CONTEXT_TOKEN_HEADER);
        expect(SERVER_TIME_HEADER).toBe(HTTP_SERVER_TIME_HEADER);
    });

    it('times out a hung refresh, invokes onRecoveryFailed, and releases inFlightRecovery', async () => {
        const signals: AbortSignal[] = [];
        fetchMock
            .mockImplementationOnce(async (_url, init) => {
                if (init?.signal) {
                    signals.push(init.signal);
                }
                return new Promise<Response>(() => {});
            })
            .mockResolvedValueOnce(makeJsonResponse({ contextToken: 'tok_after_timeout' }, 200));

        const onRecoveryFailed = vi.fn();
        const tokenRef = ref('tok_initial');
        const scope = effectScope();
        const recovery = scope.run(() =>
            useSessionRecovery({
                contextRefreshEndpoint: '/_form-builder/demo/context',
                contextToken: tokenRef,
                timeoutMs: 250,
                onRecoveryFailed,
            }),
        )!;

        const timedOutAttempt = recovery.recover();
        expect(recovery.recovering.value).toBe(true);

        await vi.advanceTimersByTimeAsync(249);
        expect(onRecoveryFailed).not.toHaveBeenCalled();
        expect(signals[0]?.aborted).toBe(false);

        await vi.advanceTimersByTimeAsync(1);
        expect(await timedOutAttempt).toBe(false);
        expect(signals[0]?.aborted).toBe(true);
        expect(recovery.recovering.value).toBe(false);
        expect(recovery.lastError.value).toBe('Session refresh timed out after 250 ms.');
        expect(onRecoveryFailed).toHaveBeenCalledTimes(1);
        expect((onRecoveryFailed.mock.calls[0]?.[0] as Error | undefined)?.name).toBe(
            'TimeoutError',
        );

        // Single-flight slot is released so a subsequent refresh succeeds cleanly.
        expect(await recovery.recover()).toBe(true);
        expect(fetchMock).toHaveBeenCalledTimes(2);
        expect(tokenRef.value).toBe('tok_after_timeout');
        expect(recovery.lastError.value).toBeNull();
        scope.stop();
    });

    it('uses DEFAULT_FETCH_TIMEOUT_MS when timeoutMs is omitted', async () => {
        let capturedSignal: AbortSignal | undefined;
        fetchMock.mockImplementationOnce(async (_url, init) => {
            capturedSignal = init?.signal ?? undefined;
            return new Promise<Response>(() => {});
        });

        const onRecoveryFailed = vi.fn();
        const scope = effectScope();
        const recovery = scope.run(() =>
            useSessionRecovery({
                contextRefreshEndpoint: '/_form-builder/demo/context',
                contextToken: 'tok_initial',
                onRecoveryFailed,
            }),
        )!;

        const pending = recovery.recover();
        await vi.advanceTimersByTimeAsync(DEFAULT_FETCH_TIMEOUT_MS - 1);
        expect(capturedSignal?.aborted).toBe(false);

        await vi.advanceTimersByTimeAsync(1);
        expect(await pending).toBe(false);
        expect(capturedSignal?.aborted).toBe(true);
        expect(onRecoveryFailed).toHaveBeenCalledTimes(1);
        scope.stop();
    });

    it('cancels an in-flight refresh via cancel() without disposing the composable', async () => {
        const staleDeferred = createDeferred<Response>();
        let firstSignal: AbortSignal | undefined;
        fetchMock
            .mockImplementationOnce(async (_url, init) => {
                firstSignal = init?.signal ?? undefined;
                return staleDeferred.promise;
            })
            .mockResolvedValueOnce(makeJsonResponse({ contextToken: 'tok_after_cancel' }, 200));

        const onRecoveryFailed = vi.fn();
        const tokenRef = ref('tok_initial');
        const scope = effectScope();
        const recovery = scope.run(() =>
            useSessionRecovery({
                contextRefreshEndpoint: '/_form-builder/demo/context',
                contextToken: tokenRef,
                onRecoveryFailed,
            }),
        )!;

        const first = recovery.recover();
        expect(firstSignal?.aborted).toBe(false);
        expect(recovery.recovering.value).toBe(true);

        recovery.cancel();
        expect(firstSignal?.aborted).toBe(true);
        expect(recovery.recovering.value).toBe(false);
        expect(await first).toBe(false);

        staleDeferred.resolve(makeJsonResponse({ contextToken: 'tok_stale' }, 200));
        await Promise.resolve();
        expect(tokenRef.value).toBe('tok_initial');
        expect(recovery.lastError.value).toBeNull();
        expect(onRecoveryFailed).not.toHaveBeenCalled();

        // Composable remains usable after cancel().
        expect(await recovery.recover()).toBe(true);
        expect(fetchMock).toHaveBeenCalledTimes(2);
        expect(tokenRef.value).toBe('tok_after_cancel');
        scope.stop();
    });

    it('reuses a concurrently rotated token on staggered withRecovery() failures (1 refresh POST)', async () => {
        fetchMock.mockResolvedValueOnce(makeJsonResponse({ contextToken: 'tok_rotated' }, 200));

        const tokenRef = ref('tok_initial');
        const scope = effectScope();
        const recovery = scope.run(() =>
            useSessionRecovery({
                contextRefreshEndpoint: '/_form-builder/demo/context',
                contextToken: tokenRef,
            }),
        )!;

        const reqAFirst = createDeferred<string>();
        const reqBFirst = createDeferred<string>();

        const fnA = vi.fn<(token: string) => Promise<string>>((token) =>
            token === 'tok_initial' ? reqAFirst.promise : Promise.resolve(`A:${token}`),
        );
        const fnB = vi.fn<(token: string) => Promise<string>>((token) =>
            token === 'tok_initial' ? reqBFirst.promise : Promise.resolve(`B:${token}`),
        );

        const pA = recovery.withRecovery(fnA);
        const pB = recovery.withRecovery(fnB);

        // Request A fails first and refreshes tok_initial -> tok_rotated.
        reqAFirst.reject(new FormHttpError('Expired A', 419));
        expect(await pA).toBe('A:tok_rotated');
        expect(fetchMock).toHaveBeenCalledTimes(1);

        // Request B fails after A already rotated the token; must retry directly without refreshing again.
        reqBFirst.reject(new FormHttpError('Expired B', 419));
        expect(await pB).toBe('B:tok_rotated');
        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(fnA).toHaveBeenNthCalledWith(1, 'tok_initial');
        expect(fnA).toHaveBeenNthCalledWith(2, 'tok_rotated');
        expect(fnB).toHaveBeenNthCalledWith(1, 'tok_initial');
        expect(fnB).toHaveBeenNthCalledWith(2, 'tok_rotated');

        // Same reuse applies to raw Response returns.
        const respAFirst = createDeferred<Response>();
        const respBFirst = createDeferred<Response>();
        fetchMock.mockResolvedValueOnce(makeJsonResponse({ contextToken: 'tok_rotated_2' }, 200));

        const rFnA = vi.fn<(token: string) => Promise<Response>>((token) =>
            token === 'tok_rotated'
                ? respAFirst.promise
                : Promise.resolve(makeJsonResponse({ ok: true, token }, 200)),
        );
        const rFnB = vi.fn<(token: string) => Promise<Response>>((token) =>
            token === 'tok_rotated'
                ? respBFirst.promise
                : Promise.resolve(makeJsonResponse({ ok: true, token }, 200)),
        );

        const prA = recovery.withRecovery(rFnA);
        const prB = recovery.withRecovery(rFnB);

        respAFirst.resolve(makeJsonResponse({ message: 'Expired' }, 419));
        expect(await (await prA).json()).toEqual({ ok: true, token: 'tok_rotated_2' });
        expect(fetchMock).toHaveBeenCalledTimes(2);

        respBFirst.resolve(makeJsonResponse({ message: 'Expired' }, 419));
        expect(await (await prB).json()).toEqual({ ok: true, token: 'tok_rotated_2' });
        expect(fetchMock).toHaveBeenCalledTimes(2);

        scope.stop();
    });
});
