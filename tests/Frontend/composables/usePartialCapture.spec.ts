import { flushPromises } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { effectScope } from 'vue';
import {
    usePartialCapture,
    type FormPartialCaptureConfig,
    type UsePartialCaptureReturn,
} from '@/composables/usePartialCapture';

function okNoContent(): Response {
    return new Response(null, { status: 204 });
}

interface ParsedCaptureCall {
    url: string;
    method: string;
    headers: Headers;
    keepalive: boolean | undefined;
    signal: AbortSignal | null | undefined;
    body: Record<string, unknown>;
}

function parseFetchCall(mock: ReturnType<typeof vi.fn<typeof fetch>>, index = 0): ParsedCaptureCall {
    const call = mock.mock.calls[index];
    expect(call).toBeDefined();
    const [rawUrl, init] = call ?? ['', undefined];
    return {
        url: String(rawUrl),
        method: init?.method ?? 'GET',
        headers: new Headers(init?.headers),
        keepalive: init?.keepalive,
        signal: init?.signal,
        body: JSON.parse(String(init?.body ?? '{}')) as Record<string, unknown>,
    };
}

const BASE_CONFIG: FormPartialCaptureConfig = {
    enabled: true,
    endpoint: '/_form-builder/intake/partial',
    fields: ['email', 'address.city'],
    onStepChange: true,
    onBlur: true,
};

describe('usePartialCapture', () => {
    afterEach(() => {
        vi.useRealTimers();
        vi.unstubAllGlobals();
        vi.restoreAllMocks();
    });

    it('strictly filters payload to allowlisted dot-path fields, guards prototype keys, sends X-Form-Context-Token and keepalive: true', async () => {
        const fetchMock = vi.fn<typeof fetch>().mockImplementation(async () => okNoContent());
        vi.stubGlobal('fetch', fetchMock);

        const capture = usePartialCapture({
            config: {
                ...BASE_CONFIG,
                fields: ['email', 'address.city', 'meta', '__proto__.polluted', 'constructor.name'],
            },
            getContextToken: () => 'ctx-partial-1',
        });

        const rawMeta = JSON.parse('{"source":"web","__proto__":{"polluted":true}}') as Record<
            string,
            unknown
        >;

        await capture.captureNow(
            {
                email: 'alice@example.com',
                password: 'super-secret-password',
                address: { city: 'Austin', street: '123 Main St' },
                meta: rawMeta,
            },
            'contact',
        );

        expect(fetchMock).toHaveBeenCalledTimes(1);
        const call = parseFetchCall(fetchMock, 0);
        expect(call.url).toBe('/_form-builder/intake/partial');
        expect(call.method).toBe('POST');
        expect(call.headers.get('X-Form-Context-Token')).toBe('ctx-partial-1');
        expect(call.keepalive).toBe(true);
        expect(call.body).toEqual({
            values: {
                email: 'alice@example.com',
                address: { city: 'Austin' },
                meta: { source: 'web' },
            },
            lastStep: 'contact',
        });
        expect(({} as Record<string, unknown>).polluted).toBeUndefined();
    });

    it('is a complete no-op when disabled, endpoint is null, allowlist is empty, or only non-allowlisted fields are set', async () => {
        const fetchMock = vi.fn<typeof fetch>().mockImplementation(async () => okNoContent());
        vi.stubGlobal('fetch', fetchMock);

        const disabled = usePartialCapture({ config: { ...BASE_CONFIG, enabled: false } });
        await disabled.captureNow({ email: 'a@b.com' }, 's1');

        const noEndpoint = usePartialCapture({ config: { ...BASE_CONFIG, endpoint: null } });
        await noEndpoint.captureNow({ email: 'a@b.com' }, 's1');

        const emptyAllowlist = usePartialCapture({ config: { ...BASE_CONFIG, fields: [] } });
        await emptyAllowlist.captureNow({ email: 'a@b.com' }, 's1');
        emptyAllowlist.onStepChange({ email: 'a@b.com' }, 's2');
        emptyAllowlist.onFieldBlur({ email: 'a@b.com' }, 'email', 's2');

        const onlySecrets = usePartialCapture({ config: BASE_CONFIG });
        await onlySecrets.captureNow({ password: 'secret', ssn: '123-45-6789' }, 's1');

        await flushPromises();
        expect(fetchMock).not.toHaveBeenCalled();
    });

    it('rejects protocol-relative, cross-origin, relative, and unsafe endpoints', async () => {
        const fetchMock = vi.fn<typeof fetch>().mockImplementation(async () => okNoContent());
        vi.stubGlobal('fetch', fetchMock);

        const unsafeEndpoints = [
            '//evil.example/partial',
            '/\\evil.example/partial',
            'https://evil.example/partial',
            'http://attacker.invalid/partial',
            'javascript:alert(1)',
            'relative/partial',
            '',
            ' /_form-builder/intake/partial ',
        ];

        for (const endpoint of unsafeEndpoints) {
            const capture = usePartialCapture({
                config: { ...BASE_CONFIG, endpoint },
                getContextToken: () => 'secret-ctx',
            });
            await capture.captureNow({ email: 'alice@example.com' }, 'step-1');
            capture.onStepChange({ email: 'alice@example.com' }, 'step-2');
            capture.onFieldBlur({ email: 'alice@example.com' }, 'email', 'step-2');
        }

        await flushPromises();
        expect(fetchMock).not.toHaveBeenCalled();
    });

    it('deduplicates identical consecutive snapshots across blur and step events', async () => {
        const fetchMock = vi.fn<typeof fetch>().mockImplementation(async () => okNoContent());
        vi.stubGlobal('fetch', fetchMock);

        const capture = usePartialCapture({ config: BASE_CONFIG, debounceMs: 0 });

        await capture.captureNow({ email: 'alice@example.com', ignored: '1' }, 'step-1');
        // Unrelated field changed and same allowlisted snapshot repeated -> deduplicated
        await capture.captureNow({ email: 'alice@example.com', ignored: '2' }, 'step-1');
        capture.onFieldBlur({ email: 'alice@example.com' }, 'email', 'step-1');
        capture.onStepChange({ email: 'alice@example.com' }, 'step-1');

        await flushPromises();
        expect(fetchMock).toHaveBeenCalledTimes(1);

        // Changing step sends a fresh snapshot
        capture.onStepChange({ email: 'alice@example.com' }, 'step-2');
        await flushPromises();
        expect(fetchMock).toHaveBeenCalledTimes(2);
    });

    it('respects onStepChange and onBlur flags and debounces allowlisted blur events', async () => {
        vi.useFakeTimers();
        const fetchMock = vi.fn<typeof fetch>().mockImplementation(async () => okNoContent());
        vi.stubGlobal('fetch', fetchMock);

        const capture = usePartialCapture({
            config: { ...BASE_CONFIG, onStepChange: false, onBlur: true },
            debounceMs: 250,
        });

        capture.onStepChange({ email: 'alice@example.com' }, 'step-2');
        await flushPromises();
        expect(fetchMock).not.toHaveBeenCalled();

        // Non-allowlisted blur ignored
        capture.onFieldBlur({ email: 'alice@example.com', password: 'pw' }, 'password', 'step-1');
        vi.advanceTimersByTime(300);
        await flushPromises();
        expect(fetchMock).not.toHaveBeenCalled();

        // Rapid allowlisted blurs coalesce into one request
        capture.onFieldBlur({ email: 'a@example.com' }, 'email', 'step-1');
        vi.advanceTimersByTime(100);
        capture.onFieldBlur(
            { email: 'a@example.com', address: { city: 'Denver' } },
            'address.city',
            'step-1',
        );
        vi.advanceTimersByTime(249);
        expect(fetchMock).not.toHaveBeenCalled();

        vi.advanceTimersByTime(1);
        await flushPromises();
        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(parseFetchCall(fetchMock, 0).body).toEqual({
            values: { email: 'a@example.com', address: { city: 'Denver' } },
            lastStep: 'step-1',
        });
    });

    it('cancels pending debounced timers and aborts in-flight requests on stop() / onScopeDispose()', async () => {
        vi.useFakeTimers();
        let capturedSignal: AbortSignal | null | undefined;
        const fetchMock = vi.fn<typeof fetch>().mockImplementation(async (_url, init) => {
            capturedSignal = init?.signal;
            return new Promise<Response>((_resolve, reject) => {
                init?.signal?.addEventListener('abort', () => {
                    reject(new DOMException('Aborted', 'AbortError'));
                });
            });
        });
        vi.stubGlobal('fetch', fetchMock);

        const scope = effectScope();
        let capture!: UsePartialCaptureReturn;
        scope.run(() => {
            capture = usePartialCapture({ config: BASE_CONFIG, debounceMs: 250 });
        });

        // Pending blur timer canceled on scope dispose
        capture.onFieldBlur({ email: 'alice@example.com' }, 'email', 'step-1');
        scope.stop();
        vi.advanceTimersByTime(500);
        await flushPromises();
        expect(fetchMock).not.toHaveBeenCalled();

        // In-flight request aborted on manual stop()
        const second = usePartialCapture({ config: BASE_CONFIG, debounceMs: 250 });
        const pending = second.captureNow({ email: 'bob@example.com' }, 'step-1');
        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(capturedSignal?.aborted).toBe(false);

        second.stop();
        expect(capturedSignal?.aborted).toBe(true);
        await expect(pending).resolves.toBeUndefined();
    });

    it('swallows network and HTTP failures gracefully without throwing', async () => {
        const fetchMock = vi
            .fn<typeof fetch>()
            .mockRejectedValueOnce(new TypeError('Failed to fetch'))
            .mockResolvedValueOnce(new Response('Server Error', { status: 500 }))
            .mockImplementationOnce(() => {
                throw new Error('Sync failure');
            });
        vi.stubGlobal('fetch', fetchMock);

        const capture = usePartialCapture({ config: BASE_CONFIG });

        await expect(capture.captureNow({ email: 'one@example.com' }, 's1')).resolves.toBeUndefined();
        await expect(capture.captureNow({ email: 'two@example.com' }, 's1')).resolves.toBeUndefined();
        await expect(capture.captureNow({ email: 'three@example.com' }, 's1')).resolves.toBeUndefined();
        expect(fetchMock).toHaveBeenCalledTimes(3);
    });

    it('is a safe no-op during SSR when window is undefined', async () => {
        const fetchMock = vi.fn<typeof fetch>().mockImplementation(async () => okNoContent());
        vi.stubGlobal('fetch', fetchMock);
        vi.stubGlobal('window', undefined);

        const capture = usePartialCapture({ config: BASE_CONFIG });
        await expect(capture.captureNow({ email: 'ssr@example.com' }, 's1')).resolves.toBeUndefined();
        capture.onStepChange({ email: 'ssr@example.com' }, 's2');
        capture.onFieldBlur({ email: 'ssr@example.com' }, 'email', 's2');
        capture.stop();
        expect(fetchMock).not.toHaveBeenCalled();
    });

    it('supports non-disposing cancelPending() to clear timer and abort in-flight capture without disabling future captures', async () => {
        vi.useFakeTimers();
        let capturedSignal: AbortSignal | null | undefined;
        let callIndex = 0;
        const fetchMock = vi.fn<typeof fetch>().mockImplementation(async (_url, init) => {
            callIndex += 1;
            if (callIndex === 1) {
                capturedSignal = init?.signal;
                return new Promise<Response>((_resolve, reject) => {
                    init?.signal?.addEventListener('abort', () => {
                        reject(new DOMException('Aborted', 'AbortError'));
                    });
                });
            }
            return okNoContent();
        });
        vi.stubGlobal('fetch', fetchMock);
        const onError = vi.fn();

        const capture = usePartialCapture({ config: BASE_CONFIG, debounceMs: 250, onError });

        // Cancel pending debounced blur without disposing
        capture.onFieldBlur({ email: 'draft@example.com' }, 'email', 'step-1');
        capture.cancelPending();
        vi.advanceTimersByTime(500);
        await flushPromises();
        expect(fetchMock).not.toHaveBeenCalled();

        // Abort in-flight capture without disposing or calling onError
        const pending = capture.captureNow({ email: 'inflight@example.com' }, 'step-1');
        expect(fetchMock).toHaveBeenCalledTimes(1);
        capture.cancelPending();
        expect(capturedSignal?.aborted).toBe(true);
        await expect(pending).resolves.toBeUndefined();
        expect(onError).not.toHaveBeenCalled();

        // Future captures still work because cancelPending() is non-disposing
        await capture.captureNow({ email: 'inflight@example.com' }, 'step-1');
        expect(fetchMock).toHaveBeenCalledTimes(2);
    });

    it('commits lastSignature only after resolve, deduplicates in-flight, and retries after non-abort errors', async () => {
        let resolveFirst!: (res: Response) => void;
        const fetchMock = vi
            .fn<typeof fetch>()
            .mockImplementationOnce(
                () =>
                    new Promise<Response>((resolve) => {
                        resolveFirst = resolve;
                    }),
            )
            .mockRejectedValueOnce(new TypeError('Transient network failure'))
            .mockImplementationOnce(async () => okNoContent());
        vi.stubGlobal('fetch', fetchMock);
        const onError = vi.fn();

        const capture = usePartialCapture({ config: BASE_CONFIG, onError });

        // While first request is in flight, identical duplicate is suppressed
        const first = capture.captureNow({ email: 'a@example.com' }, 'step-1');
        const duplicate = capture.captureNow({ email: 'a@example.com' }, 'step-1');
        await duplicate;
        expect(fetchMock).toHaveBeenCalledTimes(1);

        resolveFirst(okNoContent());
        await first;

        // Identical snapshot after resolve is deduplicated
        await capture.captureNow({ email: 'a@example.com' }, 'step-1');
        expect(fetchMock).toHaveBeenCalledTimes(1);

        // Non-abort failure resets lastSignature and reports via onError so retry succeeds
        await capture.captureNow({ email: 'b@example.com' }, 'step-1');
        expect(fetchMock).toHaveBeenCalledTimes(2);
        expect(onError).toHaveBeenCalledTimes(1);

        await capture.captureNow({ email: 'b@example.com' }, 'step-1');
        expect(fetchMock).toHaveBeenCalledTimes(3);
        expect(onError).toHaveBeenCalledTimes(1);
    });

    it('extracts allowlisted values inside the blur debounce callback to send fresh post-debounce state', async () => {
        vi.useFakeTimers();
        const fetchMock = vi.fn<typeof fetch>().mockImplementation(async () => okNoContent());
        vi.stubGlobal('fetch', fetchMock);

        const capture = usePartialCapture({ config: BASE_CONFIG, debounceMs: 250 });
        const values: Record<string, unknown> = { email: 'stale@example.com' };

        capture.onFieldBlur(values, 'email', 'step-1');
        // Mutate values before the debounce window closes
        values.email = 'fresh@example.com';
        values.address = { city: 'Seattle' };
        values.secret = 'must-not-leak';

        vi.advanceTimersByTime(250);
        await flushPromises();

        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(parseFetchCall(fetchMock, 0).body).toEqual({
            values: { email: 'fresh@example.com', address: { city: 'Seattle' } },
            lastStep: 'step-1',
        });
    });

    it('sets keepalive: false when serialized payload exceeds 60,000 bytes', async () => {
        const fetchMock = vi.fn<typeof fetch>().mockImplementation(async () => okNoContent());
        vi.stubGlobal('fetch', fetchMock);

        const capture = usePartialCapture({ config: BASE_CONFIG });

        await capture.captureNow({ email: 'a'.repeat(59_000) }, 'step-1');
        expect(parseFetchCall(fetchMock, 0).keepalive).toBe(true);

        await capture.captureNow({ email: 'b'.repeat(60_500) }, 'step-1');
        expect(parseFetchCall(fetchMock, 1).keepalive).toBe(false);
    });
});
