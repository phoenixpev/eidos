import { router } from '@inertiajs/vue3';
import { flushPromises } from '@vue/test-utils';
import { effectScope, nextTick, ref } from 'vue';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
    CONTEXT_TOKEN_HEADER,
    isMaskedValue,
    useMaskedField,
    type MaskedRemaskEventPayload,
    type MaskedRevealEventPayload,
    type MaskedWarningEventPayload,
} from '@/composables/useMaskedField';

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

function getHeader(init: RequestInit | undefined, name: string): string | null {
    return new Headers(init?.headers).get(name);
}

describe('useMaskedField', () => {
    const fetchMock = vi.fn<typeof fetch>();
    let originalVisibilityDescriptor: PropertyDescriptor | undefined;

    function setVisibilityState(state: DocumentVisibilityState): void {
        Object.defineProperty(document, 'visibilityState', {
            configurable: true,
            value: state,
        });
        document.dispatchEvent(new Event('visibilitychange'));
    }

    beforeEach(() => {
        vi.useFakeTimers();
        vi.setSystemTime(new Date('2026-12-22T00:00:00.000Z'));
        originalVisibilityDescriptor = Object.getOwnPropertyDescriptor(
            document,
            'visibilityState',
        );
        Object.defineProperty(document, 'visibilityState', {
            configurable: true,
            value: 'visible',
        });
        fetchMock.mockReset();
        vi.stubGlobal('fetch', fetchMock);
        window.localStorage.clear();
        window.sessionStorage.clear();
    });

    afterEach(() => {
        vi.useRealTimers();
        vi.restoreAllMocks();
        vi.unstubAllGlobals();
        if (originalVisibilityDescriptor) {
            Object.defineProperty(document, 'visibilityState', originalVisibilityDescriptor);
        } else {
            Object.defineProperty(document, 'visibilityState', {
                configurable: true,
                value: 'visible',
            });
        }
    });

    it('validates MaskedValue objects with isMaskedValue', () => {
        expect(
            isMaskedValue({
                $masked: true,
                maskToken: 'mt_abc123',
                display: '•••• 6789',
            }),
        ).toBe(true);

        expect(isMaskedValue({ $masked: true, maskToken: '', display: '••••' })).toBe(false);
        expect(isMaskedValue({ $masked: false, maskToken: 'mt_1', display: '••••' })).toBe(false);
        expect(isMaskedValue({ maskToken: 'mt_1', display: '••••' })).toBe(false);
        expect(isMaskedValue('plain text')).toBe(false);
        expect(isMaskedValue(null)).toBe(false);
        expect(isMaskedValue([])).toBe(false);
    });

    it('reveals via same-origin POST with X-Form-Context-Token and keeps plaintext strictly ephemeral', async () => {
        const revealedEvents: MaskedRevealEventPayload[] = [];
        const localSetSpy = vi.spyOn(Storage.prototype, 'setItem');
        const historyPushSpy = vi.spyOn(window.history, 'pushState');
        const historyReplaceSpy = vi.spyOn(window.history, 'replaceState');

        fetchMock.mockResolvedValueOnce(
            makeJsonResponse({
                value: 'AB123456C',
                remaskAfterSeconds: 30,
                maxExtensions: 3,
                accessLogId: '01JLOG00000000000000000001',
            }),
        );

        const scope = effectScope();
        const field = scope.run(() =>
            useMaskedField('tax_id', {
                revealEndpoint: '/forms/vendor/fields/tax_id/reveal',
                maskToken: 'mt_token_1',
                display: '•••• 456C',
                contextToken: 'ctx_secret_123',
                onRevealed: (payload) => revealedEvents.push(payload),
            }),
        )!;

        try {
            expect(field.state.value).toBe('masked');
            expect(field.revealed.value).toBeNull();
            expect(field.display.value).toBe('•••• 456C');

            await field.reveal();

            expect(fetchMock).toHaveBeenCalledTimes(1);
            const [url, init] = fetchMock.mock.calls[0] ?? [];
            expect(url).toBe('/forms/vendor/fields/tax_id/reveal');
            expect(init?.method).toBe('POST');
            expect(getHeader(init, CONTEXT_TOKEN_HEADER)).toBe('ctx_secret_123');
            expect(getHeader(init, 'Cache-Control')).toBe('no-store');
            expect(JSON.parse(String(init?.body))).toEqual({ maskToken: 'mt_token_1' });

            expect(field.state.value).toBe('revealed');
            expect(field.revealed.value).toBe('AB123456C');
            expect(field.secondsLeft.value).toBe(30);
            expect(field.maxExtensions.value).toBe(3);
            expect(field.error.value).toBeNull();

            // Callback payload must never include plaintext.
            expect(revealedEvents).toEqual([
                {
                    path: 'tax_id',
                    accessLogId: '01JLOG00000000000000000001',
                    remaskAfterSeconds: 30,
                },
            ]);
            expect(JSON.stringify(revealedEvents)).not.toContain('AB123456C');
            expect(localSetSpy).not.toHaveBeenCalled();
            expect(historyPushSpy).not.toHaveBeenCalled();
            expect(historyReplaceSpy).not.toHaveBeenCalled();
            expect(window.location.href).not.toContain('AB123456C');
        } finally {
            scope.stop();
        }
    });

    it('rejects unsafe or cross-origin reveal endpoints and sanitizes file reveal URLs', async () => {
        const unsafeEndpoints = [
            'https://evil.example/reveal',
            'javascript:alert(1)',
            '//evil.example/reveal',
            'data:text/html,hi',
        ];

        for (const badEndpoint of unsafeEndpoints) {
            const scope = effectScope();
            const field = scope.run(() =>
                useMaskedField('tax_id', {
                    revealEndpoint: badEndpoint,
                    maskToken: 'mt_1',
                    display: '•••• 1234',
                }),
            )!;
            await field.reveal();
            expect(field.state.value).toBe('error');
            expect(field.error.value?.code).toBe('reveal_endpoint_invalid');
            expect(field.revealed.value).toBeNull();
            scope.stop();
        }
        expect(fetchMock).not.toHaveBeenCalled();

        // Safe same-origin file reveal URL passes; unsafe URL is dropped (fails closed).
        fetchMock.mockResolvedValueOnce(
            makeJsonResponse({
                value: null,
                file: {
                    url: '/forms/vendor/fields/passport/reveal-file?signature=sig1',
                    expiresAt: '2026-12-22T00:01:00Z',
                },
                remaskAfterSeconds: 30,
            }),
        );
        fetchMock.mockResolvedValueOnce(
            makeJsonResponse({
                value: null,
                file: {
                    url: 'javascript:alert(1)',
                    expiresAt: '2026-12-22T00:01:00Z',
                },
                remaskAfterSeconds: 30,
            }),
        );

        const scope = effectScope();
        const fileField = scope.run(() =>
            useMaskedField('passport', {
                revealEndpoint: '/forms/vendor/fields/passport/reveal',
                maskToken: 'mt_file',
                display: 'Hidden file (PDF)',
            }),
        )!;
        try {
            await fileField.reveal();
            expect(fileField.state.value).toBe('revealed');
            expect(fileField.revealed.value).toBeNull();
            expect(fileField.revealedFile.value).toEqual({
                url: '/forms/vendor/fields/passport/reveal-file?signature=sig1',
                expiresAt: '2026-12-22T00:01:00Z',
            });

            fileField.hide();
            expect(fileField.revealedFile.value).toBeNull();

            await fileField.reveal();
            expect(fileField.state.value).toBe('error');
            expect(fileField.error.value?.code).toBe('reveal_invalid_response');
            expect(fileField.revealedFile.value).toBeNull();
        } finally {
            scope.stop();
        }
    });

    it('enforces reasonRequired and reasonMinLength before issuing a network request', async () => {
        fetchMock.mockResolvedValueOnce(
            makeJsonResponse({
                value: 'MEDICAL-INFO',
                remaskAfterSeconds: 30,
                accessLogId: 'log_2',
            }),
        );

        const scope = effectScope();
        const field = scope.run(() =>
            useMaskedField('medical_notes', {
                revealEndpoint: '/forms/intake/fields/medical_notes/reveal',
                maskToken: 'mt_med',
                display: '••••••••',
                reasonRequired: true,
                reasonMinLength: 10,
            }),
        )!;

        try {
            await field.reveal('   ');
            expect(field.state.value).toBe('error');
            expect(field.error.value?.code).toBe('reason_required');
            expect(fetchMock).not.toHaveBeenCalled();

            await field.reveal('too short');
            expect(field.state.value).toBe('error');
            expect(field.error.value?.code).toBe('reason_too_short');
            expect(field.error.value?.message).toContain('10');
            expect(fetchMock).not.toHaveBeenCalled();

            await field.reveal('  KYC review ticket #8812  ');
            expect(fetchMock).toHaveBeenCalledTimes(1);
            const init = fetchMock.mock.calls[0]?.[1];
            expect(JSON.parse(String(init?.body))).toEqual({
                maskToken: 'mt_med',
                reason: 'KYC review ticket #8812',
            });
            expect(field.state.value).toBe('revealed');
            expect(field.revealed.value).toBe('MEDICAL-INFO');
        } finally {
            scope.stop();
        }
    });

    it('handles 403 reveal_forbidden, 429 rate_limited, 500 access_log_failed, and stale errors fail-closed', async () => {
        const cases: Array<{
            status: number;
            body: Record<string, unknown>;
            headers?: Record<string, string>;
            expectedCode: string;
            expectRetryAfter?: number;
        }> = [
            {
                status: 403,
                body: { code: 'reveal_forbidden', message: 'Forbidden by policy.' },
                expectedCode: 'reveal_forbidden',
            },
            {
                status: 429,
                body: { code: 'rate_limited', message: 'Slow down.' },
                headers: { 'Retry-After': '45' },
                expectedCode: 'rate_limited',
                expectRetryAfter: 45_000,
            },
            {
                status: 500,
                body: { code: 'access_log_failed', message: 'Audit log unavailable.' },
                expectedCode: 'access_log_failed',
            },
            {
                status: 500,
                body: { message: 'Internal failure' },
                expectedCode: 'access_log_failed',
            },
            {
                status: 409,
                body: { code: 'mask_stale', message: 'Value changed.' },
                expectedCode: 'mask_stale',
            },
            {
                status: 410,
                body: { code: 'mask_token_expired', message: 'Token expired.' },
                expectedCode: 'mask_token_expired',
            },
        ];

        const scope = effectScope();
        const field = scope.run(() =>
            useMaskedField('tax_id', {
                revealEndpoint: '/forms/vendor/fields/tax_id/reveal',
                maskToken: 'mt_1',
                display: '•••• 456C',
            }),
        )!;

        try {
            for (const testCase of cases) {
                fetchMock.mockResolvedValueOnce(
                    makeJsonResponse(testCase.body, testCase.status, testCase.headers),
                );
                await field.reveal();
                expect(field.state.value).toBe('error');
                expect(field.revealed.value).toBeNull();
                expect(field.error.value?.code).toBe(testCase.expectedCode);
                if (testCase.expectRetryAfter !== undefined) {
                    expect(field.error.value?.retryAfterMs).toBe(testCase.expectRetryAfter);
                }
            }
        } finally {
            scope.stop();
        }
    });

    it('emits 10s warning once, auto re-masks at TTL expiry, and clears plaintext to null', async () => {
        const warnings: MaskedWarningEventPayload[] = [];
        const remasks: MaskedRemaskEventPayload[] = [];

        fetchMock.mockResolvedValueOnce(
            makeJsonResponse({
                value: 'SECRET-9999',
                remaskAfterSeconds: 30,
                accessLogId: 'log_ttl',
            }),
        );

        const scope = effectScope();
        const field = scope.run(() =>
            useMaskedField('ssn', {
                revealEndpoint: '/forms/hr/fields/ssn/reveal',
                maskToken: 'mt_ssn',
                display: '•••• 9999',
                onTenSecondsRemaining: (payload) => warnings.push(payload),
                onRemasked: (payload) => remasks.push(payload),
            }),
        )!;

        try {
            await field.reveal();
            expect(field.revealed.value).toBe('SECRET-9999');

            await vi.advanceTimersByTimeAsync(19_000);
            expect(field.secondsLeft.value).toBe(11);
            expect(warnings).toHaveLength(0);

            await vi.advanceTimersByTimeAsync(1_000);
            expect(field.secondsLeft.value).toBe(10);
            expect(warnings).toEqual([{ path: 'ssn', secondsLeft: 10 }]);

            await vi.advanceTimersByTimeAsync(9_000);
            expect(field.secondsLeft.value).toBe(1);
            expect(warnings).toHaveLength(1);
            expect(field.state.value).toBe('revealed');

            await vi.advanceTimersByTimeAsync(1_000);
            expect(field.state.value).toBe('masked');
            expect(field.revealed.value).toBeNull();
            expect(field.secondsLeft.value).toBe(0);
            expect(remasks).toEqual([{ path: 'ssn', cause: 'timeout' }]);
        } finally {
            scope.stop();
        }
    });

    it('extends TTL via extend() up to maxExtensions and re-arms the 10s warning', async () => {
        const warnings: MaskedWarningEventPayload[] = [];
        fetchMock.mockResolvedValueOnce(
            makeJsonResponse({
                value: 'IBAN-1234',
                remaskAfterSeconds: 30,
                maxExtensions: 2,
                accessLogId: 'log_ext',
            }),
        );

        const scope = effectScope();
        const field = scope.run(() =>
            useMaskedField('iban', {
                revealEndpoint: '/forms/pay/fields/iban/reveal',
                maskToken: 'mt_iban',
                display: '•••• 1234',
                onTenSecondsRemaining: (payload) => warnings.push(payload),
            }),
        )!;

        try {
            await field.reveal();

            await vi.advanceTimersByTimeAsync(25_000);
            expect(field.secondsLeft.value).toBe(5);
            expect(warnings).toHaveLength(1);
            expect(field.canExtend.value).toBe(true);

            // First extension: +30s -> 35s left
            expect(field.extend()).toBe(true);
            expect(field.extensionsUsed.value).toBe(1);
            expect(field.secondsLeft.value).toBe(35);
            expect(field.canExtend.value).toBe(true);

            await vi.advanceTimersByTimeAsync(25_000);
            expect(field.secondsLeft.value).toBe(10);
            expect(warnings).toHaveLength(2);

            // Second extension: +30s -> 40s left, limit reached
            expect(field.extend()).toBe(true);
            expect(field.extensionsUsed.value).toBe(2);
            expect(field.canExtend.value).toBe(false);
            expect(field.secondsLeft.value).toBe(40);

            // Third extension refused
            expect(field.extend()).toBe(false);
            expect(field.extensionsUsed.value).toBe(2);
            expect(field.secondsLeft.value).toBe(40);

            await vi.advanceTimersByTimeAsync(40_000);
            expect(field.state.value).toBe('masked');
            expect(field.revealed.value).toBeNull();
        } finally {
            scope.stop();
        }
    });

    it('re-masks on document visibility hidden and Inertia navigation, and aborts on unmount', async () => {
        const remasks: MaskedRemaskEventPayload[] = [];
        const unsubscribe = vi.fn();
        const beforeHandlers: Array<() => void> = [];
        vi.spyOn(router, 'on').mockImplementation((event, callback) => {
            if (event === 'before') {
                beforeHandlers.push(callback as () => void);
            }
            return unsubscribe;
        });

        fetchMock
            .mockResolvedValueOnce(
                makeJsonResponse({ value: 'VAL-1', remaskAfterSeconds: 30, accessLogId: 'l1' }),
            )
            .mockResolvedValueOnce(
                makeJsonResponse({ value: 'VAL-2', remaskAfterSeconds: 30, accessLogId: 'l2' }),
            );

        const scope = effectScope();
        const field = scope.run(() =>
            useMaskedField('tax_id', {
                revealEndpoint: '/forms/vendor/fields/tax_id/reveal',
                maskToken: 'mt_1',
                display: '•••• 456C',
                onRemasked: (payload) => remasks.push(payload),
            }),
        )!;

        // 1) visibilitychange -> hidden
        await field.reveal();
        expect(field.revealed.value).toBe('VAL-1');
        setVisibilityState('hidden');
        expect(field.state.value).toBe('masked');
        expect(field.revealed.value).toBeNull();
        expect(unsubscribe).toHaveBeenCalledTimes(1);

        // 2) Inertia navigation
        setVisibilityState('visible');
        await field.reveal();
        expect(field.revealed.value).toBe('VAL-2');
        beforeHandlers[beforeHandlers.length - 1]?.();
        expect(field.state.value).toBe('masked');
        expect(field.revealed.value).toBeNull();
        expect(remasks).toEqual([
            { path: 'tax_id', cause: 'hidden' },
            { path: 'tax_id', cause: 'navigation' },
        ]);

        // 3) Abort in-flight fetch on scope disposal
        let capturedSignal: AbortSignal | undefined;
        fetchMock.mockImplementationOnce((_url, init) => {
            capturedSignal = init?.signal ?? undefined;
            return new Promise<Response>((_resolve, reject) => {
                init?.signal?.addEventListener(
                    'abort',
                    () => reject(new DOMException('The operation was aborted.', 'AbortError')),
                    { once: true },
                );
            });
        });
        const pendingReveal = field.reveal();
        expect(field.state.value).toBe('requesting');
        scope.stop();
        await pendingReveal;
        await flushPromises();
        expect(capturedSignal?.aborted).toBe(true);
        expect(field.revealed.value).toBeNull();
        expect(field.state.value).toBe('masked');
    });

    it('re-masks on Edit-mode startChange and when path/maskToken changes reactively', async () => {
        const remasks: MaskedRemaskEventPayload[] = [];
        const pathRef = ref('items.0.passport');
        const tokenRef = ref('mt_row_0');

        fetchMock
            .mockResolvedValueOnce(
                makeJsonResponse({ value: 'PASS-0', remaskAfterSeconds: 30 }),
            )
            .mockResolvedValueOnce(
                makeJsonResponse({ value: 'PASS-1', remaskAfterSeconds: 30 }),
            );

        const scope = effectScope();
        const field = scope.run(() =>
            useMaskedField(pathRef, {
                revealEndpoint: '/forms/team/fields/items.0.passport/reveal',
                maskToken: tokenRef,
                display: '•••• SS-0',
                onRemasked: (payload) => remasks.push(payload),
            }),
        )!;

        try {
            await field.reveal();
            expect(field.revealed.value).toBe('PASS-0');

            field.startChange();
            expect(field.changing.value).toBe(true);
            expect(field.state.value).toBe('masked');
            expect(field.revealed.value).toBeNull();

            field.cancelChange();
            expect(field.changing.value).toBe(false);

            await field.reveal();
            expect(field.revealed.value).toBe('PASS-1');

            pathRef.value = 'items.1.passport';
            tokenRef.value = 'mt_row_1';
            await nextTick();

            expect(field.state.value).toBe('masked');
            expect(field.revealed.value).toBeNull();
            expect(remasks).toEqual([
                { path: 'items.0.passport', cause: 'manual' },
                { path: 'items.0.passport', cause: 'manual' },
            ]);
        } finally {
            scope.stop();
        }
    });

    it('refuses reveal when revealable is false, hasValue is false, or maskToken is missing', async () => {
        const scope = effectScope();
        const forbidden = scope.run(() =>
            useMaskedField('secret', {
                revealEndpoint: '/forms/a/fields/secret/reveal',
                maskToken: 'mt_1',
                display: '••••••••',
                revealable: false,
            }),
        )!;
        const empty = scope.run(() =>
            useMaskedField('empty_field', {
                revealEndpoint: '/forms/a/fields/empty_field/reveal',
                maskToken: 'mt_2',
                display: '—',
                hasValue: false,
            }),
        )!;
        const missingToken = scope.run(() =>
            useMaskedField('broken', {
                revealEndpoint: '/forms/a/fields/broken/reveal',
                maskToken: '',
                display: '••••',
            }),
        )!;

        try {
            await forbidden.reveal();
            expect(forbidden.state.value).toBe('error');
            expect(forbidden.error.value?.code).toBe('reveal_forbidden');

            await empty.reveal();
            expect(empty.state.value).toBe('masked');

            await missingToken.reveal();
            expect(missingToken.state.value).toBe('error');
            expect(missingToken.error.value?.code).toBe('mask_invalid');

            expect(fetchMock).not.toHaveBeenCalled();
        } finally {
            scope.stop();
        }
    });
});
