import { flushPromises } from '@vue/test-utils';
import { effectScope, ref } from 'vue';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
    CONTEXT_TOKEN_HEADER,
    DEFAULT_RESCAN_NOT_ALLOWED_MESSAGE,
    DEFAULT_SCAN_TIMEOUT_MESSAGE,
    deriveUploadItemState,
    isTerminalUploadStatus,
    useUploadStatus,
    type TempUploadStatusResponse,
    type TempUploadWireStatus,
} from '@/composables/useUploadStatus';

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

function makeStatusResponse(
    status: TempUploadWireStatus,
    overrides: Partial<TempUploadStatusResponse> = {},
): TempUploadStatusResponse {
    return {
        token: 'tmp_11111111-1111-1111-1111-111111111111',
        status,
        scan:
            status === 'clean'
                ? { status: 'clean' }
                : status === 'quarantined' || status === 'infected'
                  ? { status: 'infected', message: 'Threat detected.' }
                  : status === 'scan_failed'
                    ? { status: 'error', message: 'Scanner timeout.' }
                    : status === 'rejected'
                      ? { status: 'unscannable', message: 'File too large to scan.' }
                      : { status: 'pending' },
        previewUrl:
            status === 'clean'
                ? '/_form-builder/demo/uploads/temp/tmp_11111111-1111-1111-1111-111111111111/preview?signature=abc'
                : null,
        ...overrides,
    };
}

describe('useUploadStatus', () => {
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
        vi.setSystemTime(new Date('2026-12-21T20:00:00.000Z'));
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
    });

    afterEach(() => {
        vi.useRealTimers();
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

    it('derives upload item states and terminal status accurately', () => {
        expect(deriveUploadItemState('processing', { status: 'pending' })).toBe('processing');
        expect(deriveUploadItemState('scanning', { status: 'pending' })).toBe('scanning');
        expect(deriveUploadItemState('uploaded', { status: 'pending' })).toBe('scanning');
        expect(deriveUploadItemState('uploaded', { status: 'skipped' })).toBe('ready');
        expect(deriveUploadItemState('clean', { status: 'clean' })).toBe('ready');
        // on_oversize: 'allow' returns clean + unscannable and must stay ready.
        expect(deriveUploadItemState('clean', { status: 'unscannable' })).toBe('ready');
        expect(deriveUploadItemState('promoted', { status: 'clean' })).toBe('ready');
        expect(deriveUploadItemState('infected', { status: 'infected' })).toBe('infected');
        expect(deriveUploadItemState('quarantined', { status: 'infected' })).toBe('infected');
        expect(deriveUploadItemState('quarantined', null)).toBe('infected');
        // Oversize quarantined files must map to polite 'rejected', not assertive malware 'infected'.
        expect(deriveUploadItemState('quarantined', { status: 'unscannable' })).toBe('rejected');
        expect(deriveUploadItemState('scan_failed', { status: 'error' })).toBe('scan_failed');
        // Quarantine-copy double-fault (scan_failed + scan.status: infected) must still derive 'infected'.
        expect(deriveUploadItemState('scan_failed', { status: 'infected' })).toBe('infected');
        expect(deriveUploadItemState('uploaded', { status: 'infected' })).toBe('infected');
        expect(deriveUploadItemState('rejected', { status: 'unscannable' })).toBe('rejected');
        expect(deriveUploadItemState('expired', null)).toBe('error');
        expect(deriveUploadItemState('deleted', null)).toBe('error');

        expect(isTerminalUploadStatus('processing', { status: 'pending' })).toBe(false);
        expect(isTerminalUploadStatus('scanning', { status: 'pending' })).toBe(false);
        expect(isTerminalUploadStatus('uploaded', { status: 'pending' })).toBe(false);
        expect(isTerminalUploadStatus('uploaded', { status: 'skipped' })).toBe(true);
        expect(isTerminalUploadStatus('clean')).toBe(true);
        expect(isTerminalUploadStatus('quarantined')).toBe(true);
        expect(isTerminalUploadStatus('scan_failed')).toBe(true);
        expect(isTerminalUploadStatus('rejected')).toBe(true);
        expect(isTerminalUploadStatus('promoted')).toBe(true);
        expect(isTerminalUploadStatus('expired')).toBe(true);
        expect(isTerminalUploadStatus('deleted')).toBe(true);
    });

    it('polls with exponential backoff (1000 -> 2000 -> 4000 -> 5000) and attaches X-Form-Context-Token', async () => {
        fetchMock
            .mockResolvedValueOnce(makeJsonResponse(makeStatusResponse('scanning')))
            .mockResolvedValueOnce(makeJsonResponse(makeStatusResponse('scanning')))
            .mockResolvedValueOnce(makeJsonResponse(makeStatusResponse('scanning')))
            .mockResolvedValueOnce(makeJsonResponse(makeStatusResponse('clean')));

        const contextToken = ref('ctx_initial');
        const onStatus = vi.fn();
        const onTerminal = vi.fn();

        const scope = effectScope();
        const state = scope.run(() =>
            useUploadStatus({
                statusEndpoint: '/_form-builder/demo/uploads/temp/tmp_1/status',
                contextToken,
                initialStatus: 'scanning',
                initialScan: { status: 'pending' },
                pollInitialMs: 1000,
                pollMaxMs: 5000,
                timeoutSeconds: 60,
                onStatus,
                onTerminal,
            }),
        );
        expect(state).toBeDefined();
        if (!state) {
            return;
        }

        expect(state.polling.value).toBe(true);
        expect(fetchMock).toHaveBeenCalledTimes(0);

        // 1st poll at +1000ms
        await vi.advanceTimersByTimeAsync(999);
        expect(fetchMock).toHaveBeenCalledTimes(0);
        await vi.advanceTimersByTimeAsync(1);
        expect(fetchMock).toHaveBeenCalledTimes(1);

        const firstCall = fetchMock.mock.calls[0];
        expect(firstCall?.[0]).toBe('/_form-builder/demo/uploads/temp/tmp_1/status');
        expect(firstCall?.[1]?.method).toBe('GET');
        expect(firstCall?.[1]?.credentials).toBe('same-origin');
        expect(new Headers(firstCall?.[1]?.headers).get(CONTEXT_TOKEN_HEADER)).toBe(
            'ctx_initial',
        );

        // Rotate token dynamically; next polls pick it up.
        contextToken.value = 'ctx_rotated';

        // 2nd poll at +2000ms
        await vi.advanceTimersByTimeAsync(1999);
        expect(fetchMock).toHaveBeenCalledTimes(1);
        await vi.advanceTimersByTimeAsync(1);
        expect(fetchMock).toHaveBeenCalledTimes(2);
        expect(new Headers(fetchMock.mock.calls[1]?.[1]?.headers).get(CONTEXT_TOKEN_HEADER)).toBe(
            'ctx_rotated',
        );

        // 3rd poll at +4000ms
        await vi.advanceTimersByTimeAsync(3999);
        expect(fetchMock).toHaveBeenCalledTimes(2);
        await vi.advanceTimersByTimeAsync(1);
        expect(fetchMock).toHaveBeenCalledTimes(3);

        // 4th poll capped at +5000ms (returns clean -> stops)
        await vi.advanceTimersByTimeAsync(4999);
        expect(fetchMock).toHaveBeenCalledTimes(3);
        await vi.advanceTimersByTimeAsync(1);
        expect(fetchMock).toHaveBeenCalledTimes(4);

        expect(state.status.value).toBe('clean');
        expect(state.itemState.value).toBe('ready');
        expect(state.isTerminal.value).toBe(true);
        expect(state.polling.value).toBe(false);
        expect(state.previewUrl.value).toBe(
            '/_form-builder/demo/uploads/temp/tmp_11111111-1111-1111-1111-111111111111/preview?signature=abc',
        );
        expect(onStatus).toHaveBeenCalledTimes(4);
        expect(onTerminal).toHaveBeenCalledTimes(1);

        // No further polling after reaching terminal state.
        await vi.advanceTimersByTimeAsync(30_000);
        expect(fetchMock).toHaveBeenCalledTimes(4);

        scope.stop();
    });

    it('stops polling immediately for every terminal status', async () => {
        const terminalCases: Array<{
            status: TempUploadWireStatus;
            expectedItemState: string;
        }> = [
            { status: 'clean', expectedItemState: 'ready' },
            { status: 'quarantined', expectedItemState: 'infected' },
            { status: 'scan_failed', expectedItemState: 'scan_failed' },
            { status: 'rejected', expectedItemState: 'rejected' },
            { status: 'promoted', expectedItemState: 'ready' },
            { status: 'expired', expectedItemState: 'error' },
        ];

        for (const testCase of terminalCases) {
            fetchMock.mockReset();
            fetchMock.mockResolvedValueOnce(
                makeJsonResponse(makeStatusResponse(testCase.status)),
            );

            const scope = effectScope();
            const state = scope.run(() =>
                useUploadStatus({
                    statusEndpoint: '/_form-builder/demo/uploads/temp/tmp_term/status',
                    initialStatus: 'scanning',
                    pollInitialMs: 500,
                    pollMaxMs: 2000,
                }),
            );
            if (!state) {
                throw new Error('Expected composable state');
            }

            await vi.advanceTimersByTimeAsync(500);
            expect(fetchMock).toHaveBeenCalledTimes(1);
            expect(state.status.value).toBe(testCase.status);
            expect(state.itemState.value).toBe(testCase.expectedItemState);
            expect(state.isTerminal.value).toBe(true);
            expect(state.polling.value).toBe(false);

            await vi.advanceTimersByTimeAsync(15_000);
            expect(fetchMock).toHaveBeenCalledTimes(1);

            scope.stop();
        }
    });

    it('does not start polling when initialStatus is already terminal', async () => {
        const scope = effectScope();
        const state = scope.run(() =>
            useUploadStatus({
                statusEndpoint: '/_form-builder/demo/uploads/temp/tmp_done/status',
                initialStatus: 'clean',
                initialScan: { status: 'clean' },
            }),
        );
        if (!state) {
            throw new Error('Expected composable state');
        }

        expect(state.polling.value).toBe(false);
        expect(state.isTerminal.value).toBe(true);
        await vi.advanceTimersByTimeAsync(10_000);
        expect(fetchMock).not.toHaveBeenCalled();

        scope.stop();
    });

    it('pauses polling while document.visibilityState is hidden and resumes when visible', async () => {
        fetchMock
            .mockResolvedValueOnce(makeJsonResponse(makeStatusResponse('scanning')))
            .mockResolvedValueOnce(makeJsonResponse(makeStatusResponse('clean')));

        const scope = effectScope();
        const state = scope.run(() =>
            useUploadStatus({
                statusEndpoint: '/_form-builder/demo/uploads/temp/tmp_vis/status',
                initialStatus: 'scanning',
                pollInitialMs: 1000,
                pollMaxMs: 5000,
                timeoutSeconds: 300,
            }),
        );
        if (!state) {
            throw new Error('Expected composable state');
        }

        // First poll completes while visible.
        await vi.advanceTimersByTimeAsync(1000);
        expect(fetchMock).toHaveBeenCalledTimes(1);

        // Hide tab before second poll.
        setVisibilityState('hidden');
        expect(state.paused.value).toBe(true);
        expect(state.polling.value).toBe(false);

        await vi.advanceTimersByTimeAsync(30_000);
        expect(fetchMock).toHaveBeenCalledTimes(1);

        // Resume tab -> polls immediately and finishes cleanly.
        setVisibilityState('visible');
        expect(state.paused.value).toBe(false);
        expect(fetchMock).toHaveBeenCalledTimes(2);
        await flushPromises();

        expect(state.status.value).toBe('clean');
        expect(state.polling.value).toBe(false);
        expect(state.itemState.value).toBe('ready');

        scope.stop();
    });

    it('waits to start polling if mounted while document is already hidden', async () => {
        setVisibilityState('hidden');
        fetchMock.mockResolvedValueOnce(makeJsonResponse(makeStatusResponse('clean')));

        const scope = effectScope();
        const state = scope.run(() =>
            useUploadStatus({
                statusEndpoint: '/_form-builder/demo/uploads/temp/tmp_hidden/status',
                initialStatus: 'scanning',
                pollInitialMs: 1000,
                pollMaxMs: 5000,
            }),
        );
        if (!state) {
            throw new Error('Expected composable state');
        }

        expect(state.paused.value).toBe(true);
        expect(state.polling.value).toBe(false);
        await vi.advanceTimersByTimeAsync(10_000);
        expect(fetchMock).not.toHaveBeenCalled();

        setVisibilityState('visible');
        expect(fetchMock).toHaveBeenCalledTimes(1);
        await flushPromises();
        expect(state.status.value).toBe('clean');

        scope.stop();
    });

    it('stops and sets timeout error state cleanly after timeoutSeconds', async () => {
        fetchMock
            .mockResolvedValueOnce(makeJsonResponse(makeStatusResponse('scanning')))
            .mockResolvedValueOnce(makeJsonResponse(makeStatusResponse('scanning')));

        const scope = effectScope();
        const state = scope.run(() =>
            useUploadStatus({
                statusEndpoint: '/_form-builder/demo/uploads/temp/tmp_timeout/status',
                initialStatus: 'scanning',
                pollInitialMs: 1000,
                pollMaxMs: 5000,
                timeoutSeconds: 5,
            }),
        );
        if (!state) {
            throw new Error('Expected composable state');
        }

        await vi.advanceTimersByTimeAsync(1000);
        expect(fetchMock).toHaveBeenCalledTimes(1);

        await vi.advanceTimersByTimeAsync(2000);
        expect(fetchMock).toHaveBeenCalledTimes(2);

        // Next backoff (4000ms) exceeds remaining 2000ms -> times out at t=5000ms without extra poll.
        await vi.advanceTimersByTimeAsync(2000);
        expect(fetchMock).toHaveBeenCalledTimes(2);
        expect(state.timedOut.value).toBe(true);
        expect(state.polling.value).toBe(false);
        expect(state.status.value).toBe('scan_failed');
        expect(state.itemState.value).toBe('scan_failed');
        expect(state.error.value).toBe(DEFAULT_SCAN_TIMEOUT_MESSAGE);
        expect(state.scan.value?.message).toBe(DEFAULT_SCAN_TIMEOUT_MESSAGE);

        scope.stop();
    });

    it('handles rescan() 202 by resetting backoff and resuming polling', async () => {
        fetchMock
            .mockResolvedValueOnce(makeJsonResponse({ status: 'scanning' }, 202))
            .mockResolvedValueOnce(makeJsonResponse(makeStatusResponse('clean')));

        const scope = effectScope();
        const state = scope.run(() =>
            useUploadStatus({
                statusEndpoint: '/_form-builder/demo/uploads/temp/tmp_retry/status',
                rescanEndpoint: '/_form-builder/demo/uploads/temp/tmp_retry/rescan',
                contextToken: 'ctx_rescan',
                initialStatus: 'scan_failed',
                initialScan: { status: 'error', message: 'Temporary error' },
                pollInitialMs: 1000,
                pollMaxMs: 5000,
            }),
        );
        if (!state) {
            throw new Error('Expected composable state');
        }

        expect(state.polling.value).toBe(false);

        const ok = await state.rescan();
        expect(ok).toBe(true);
        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(fetchMock.mock.calls[0]?.[0]).toBe(
            '/_form-builder/demo/uploads/temp/tmp_retry/rescan',
        );
        expect(fetchMock.mock.calls[0]?.[1]?.method).toBe('POST');
        expect(new Headers(fetchMock.mock.calls[0]?.[1]?.headers).get(CONTEXT_TOKEN_HEADER)).toBe(
            'ctx_rescan',
        );

        expect(state.status.value).toBe('scanning');
        expect(state.itemState.value).toBe('scanning');
        expect(state.polling.value).toBe(true);
        expect(state.error.value).toBeNull();

        await vi.advanceTimersByTimeAsync(1000);
        expect(fetchMock).toHaveBeenCalledTimes(2);
        expect(state.status.value).toBe('clean');
        expect(state.itemState.value).toBe('ready');
        expect(state.polling.value).toBe(false);

        scope.stop();
    });

    it('handles rescan() 409 rescan_not_allowed by surfacing error and staying stopped', async () => {
        fetchMock.mockResolvedValueOnce(
            makeJsonResponse(
                {
                    error: 'rescan_not_allowed',
                    code: 'rescan_not_allowed',
                    message: 'Maximum scan attempts reached.',
                },
                409,
            ),
        );

        const scope = effectScope();
        const state = scope.run(() =>
            useUploadStatus({
                statusEndpoint: '/_form-builder/demo/uploads/temp/tmp_409/status',
                rescanEndpoint: '/_form-builder/demo/uploads/temp/tmp_409/rescan',
                initialStatus: 'scan_failed',
                initialScan: { status: 'error', message: 'Failed earlier' },
            }),
        );
        if (!state) {
            throw new Error('Expected composable state');
        }

        const ok = await state.rescan();
        expect(ok).toBe(false);
        expect(state.polling.value).toBe(false);
        expect(state.status.value).toBe('scan_failed');
        expect(state.error.value).toBe('Maximum scan attempts reached.');

        // Fallback message when payload omits message.
        fetchMock.mockResolvedValueOnce(
            makeJsonResponse({ code: 'rescan_not_allowed' }, 409),
        );
        const okFallback = await state.rescan();
        expect(okFallback).toBe(false);
        expect(state.error.value).toBe(DEFAULT_RESCAN_NOT_ALLOWED_MESSAGE);

        await vi.advanceTimersByTimeAsync(10_000);
        expect(fetchMock).toHaveBeenCalledTimes(2);

        scope.stop();
    });

    it('rejects cross-origin and unsafe status and rescan URLs without calling fetch', async () => {
        const unsafeUrls = [
            'https://evil.example/uploads/temp/tmp_1/status',
            '//evil.example/uploads/temp/tmp_1/status',
            'javascript:alert(1)',
            'data:application/json,{}',
        ];

        for (const badUrl of unsafeUrls) {
            const scope = effectScope();
            const state = scope.run(() =>
                useUploadStatus({
                    statusEndpoint: badUrl,
                    rescanEndpoint: badUrl,
                    initialStatus: 'scanning',
                }),
            );
            if (!state) {
                throw new Error('Expected composable state');
            }

            expect(state.polling.value).toBe(false);
            expect(state.itemState.value).toBe('error');
            expect(state.error.value).toBe('Invalid upload status endpoint.');

            const rescanned = await state.rescan();
            expect(rescanned).toBe(false);
            expect(state.error.value).toBe('Invalid rescan endpoint.');

            await vi.advanceTimersByTimeAsync(5000);
            expect(fetchMock).not.toHaveBeenCalled();

            scope.stop();
        }
    });

    it('strips cross-origin previewUrl from server status responses', async () => {
        fetchMock.mockResolvedValueOnce(
            makeJsonResponse(
                makeStatusResponse('clean', {
                    previewUrl: 'https://evil.example/preview.png',
                }),
            ),
        );

        const scope = effectScope();
        const state = scope.run(() =>
            useUploadStatus({
                statusEndpoint: '/_form-builder/demo/uploads/temp/tmp_prev/status',
                initialStatus: 'scanning',
                pollInitialMs: 500,
            }),
        );
        if (!state) {
            throw new Error('Expected composable state');
        }

        await vi.advanceTimersByTimeAsync(500);
        expect(state.status.value).toBe('clean');
        expect(state.previewUrl.value).toBeNull();

        scope.stop();
    });

    it('aborts in-flight fetch, clears timers, and removes visibilitychange listener on scope unmount', async () => {
        let capturedSignal: AbortSignal | undefined;
        fetchMock.mockImplementationOnce((_input, init) => {
            capturedSignal = init?.signal ?? undefined;
            return new Promise<Response>(() => {
                // Intentionally unresolved to test abort on unmount.
            });
        });

        const removeListenerSpy = vi.spyOn(document, 'removeEventListener');

        const scope = effectScope();
        const state = scope.run(() =>
            useUploadStatus({
                statusEndpoint: '/_form-builder/demo/uploads/temp/tmp_abort/status',
                initialStatus: 'scanning',
                pollInitialMs: 500,
                pollMaxMs: 2000,
            }),
        );
        if (!state) {
            throw new Error('Expected composable state');
        }

        await vi.advanceTimersByTimeAsync(500);
        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(capturedSignal?.aborted).toBe(false);

        scope.stop();

        expect(capturedSignal?.aborted).toBe(true);
        expect(state.polling.value).toBe(false);
        expect(removeListenerSpy).toHaveBeenCalledWith(
            'visibilitychange',
            expect.any(Function),
        );

        // Visibility events after unmount must not trigger new polls.
        setVisibilityState('hidden');
        setVisibilityState('visible');
        await vi.advanceTimersByTimeAsync(10_000);
        expect(fetchMock).toHaveBeenCalledTimes(1);

        removeListenerSpy.mockRestore();
    });

    it('retries with backoff on transient 500 errors and stops on 404', async () => {
        fetchMock
            .mockResolvedValueOnce(makeJsonResponse({ message: 'Server error' }, 500))
            .mockResolvedValueOnce(makeJsonResponse({ message: 'Not found' }, 404));

        const scope = effectScope();
        const state = scope.run(() =>
            useUploadStatus({
                statusEndpoint: '/_form-builder/demo/uploads/temp/tmp_err/status',
                initialStatus: 'scanning',
                pollInitialMs: 1000,
                pollMaxMs: 5000,
            }),
        );
        if (!state) {
            throw new Error('Expected composable state');
        }

        await vi.advanceTimersByTimeAsync(1000);
        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(state.polling.value).toBe(true);
        expect(state.status.value).toBe('scanning');
        expect(state.error.value).toBe('Server error');

        await vi.advanceTimersByTimeAsync(2000);
        expect(fetchMock).toHaveBeenCalledTimes(2);
        expect(state.polling.value).toBe(false);
        expect(state.status.value).toBe('expired');
        expect(state.itemState.value).toBe('error');
        expect(state.error.value).toBe('Not found');

        await vi.advanceTimersByTimeAsync(10_000);
        expect(fetchMock).toHaveBeenCalledTimes(2);

        scope.stop();
    });

    it('runs one grace poll on visibility resume past timeout and accepts clean or times out if still scanning', async () => {
        fetchMock
            .mockResolvedValueOnce(makeJsonResponse(makeStatusResponse('scanning')))
            .mockResolvedValueOnce(makeJsonResponse(makeStatusResponse('clean')));

        const cleanScope = effectScope();
        const cleanState = cleanScope.run(() =>
            useUploadStatus({
                statusEndpoint: '/_form-builder/demo/uploads/temp/tmp_vis_clean/status',
                initialStatus: 'scanning',
                pollInitialMs: 1000,
                pollMaxMs: 5000,
                timeoutSeconds: 10,
            }),
        );
        if (!cleanState) {
            throw new Error('Expected composable state');
        }

        await vi.advanceTimersByTimeAsync(1000);
        expect(fetchMock).toHaveBeenCalledTimes(1);

        setVisibilityState('hidden');
        await vi.advanceTimersByTimeAsync(20_000);
        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(cleanState.timedOut.value).toBe(false);

        setVisibilityState('visible');
        expect(fetchMock).toHaveBeenCalledTimes(2);
        await flushPromises();

        expect(cleanState.status.value).toBe('clean');
        expect(cleanState.itemState.value).toBe('ready');
        expect(cleanState.timedOut.value).toBe(false);
        expect(cleanState.polling.value).toBe(false);
        cleanScope.stop();

        // Still scanning on resume past timeout -> transitions cleanly to timedOut.
        fetchMock.mockReset();
        fetchMock
            .mockResolvedValueOnce(makeJsonResponse(makeStatusResponse('scanning')))
            .mockResolvedValueOnce(makeJsonResponse(makeStatusResponse('scanning')));

        const timeoutScope = effectScope();
        const timeoutState = timeoutScope.run(() =>
            useUploadStatus({
                statusEndpoint: '/_form-builder/demo/uploads/temp/tmp_vis_timeout/status',
                initialStatus: 'scanning',
                pollInitialMs: 1000,
                pollMaxMs: 5000,
                timeoutSeconds: 10,
            }),
        );
        if (!timeoutState) {
            throw new Error('Expected composable state');
        }

        await vi.advanceTimersByTimeAsync(1000);
        setVisibilityState('hidden');
        await vi.advanceTimersByTimeAsync(20_000);
        setVisibilityState('visible');
        await flushPromises();

        expect(fetchMock).toHaveBeenCalledTimes(2);
        expect(timeoutState.timedOut.value).toBe(true);
        expect(timeoutState.status.value).toBe('scan_failed');
        expect(timeoutState.error.value).toBe(DEFAULT_SCAN_TIMEOUT_MESSAGE);
        expect(timeoutState.rescanBlocked.value).toBe(false);
        expect(timeoutState.polling.value).toBe(false);
        timeoutScope.stop();
    });

    it('polls status first when retrying after client timeout: accepts clean, resumes scanning, or posts rescan only on scan_failed', async () => {
        // Branch 1: timedOut -> Retry -> pollOnce returns clean (no POST /rescan).
        fetchMock.mockResolvedValueOnce(makeJsonResponse(makeStatusResponse('clean')));
        const cleanScope = effectScope();
        const cleanState = cleanScope.run(() =>
            useUploadStatus({
                statusEndpoint: '/_form-builder/demo/uploads/temp/tmp_to_clean/status',
                rescanEndpoint: '/_form-builder/demo/uploads/temp/tmp_to_clean/rescan',
                initialStatus: 'scanning',
                pollInitialMs: 1000,
                pollMaxMs: 5000,
                timeoutSeconds: 1,
            }),
        );
        if (!cleanState) {
            throw new Error('Expected composable state');
        }
        await vi.advanceTimersByTimeAsync(1000);
        expect(cleanState.timedOut.value).toBe(true);
        expect(cleanState.rescanBlocked.value).toBe(false);

        const cleanOk = await cleanState.rescan();
        expect(cleanOk).toBe(true);
        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(fetchMock.mock.calls[0]?.[1]?.method).toBe('GET');
        expect(cleanState.status.value).toBe('clean');
        expect(cleanState.itemState.value).toBe('ready');
        expect(cleanState.timedOut.value).toBe(false);
        cleanScope.stop();

        // Branch 2: timedOut -> Retry -> pollOnce returns scanning -> resumes polling without POST /rescan.
        fetchMock.mockReset();
        fetchMock
            .mockResolvedValueOnce(makeJsonResponse(makeStatusResponse('scanning')))
            .mockResolvedValueOnce(makeJsonResponse(makeStatusResponse('scanning')))
            .mockResolvedValueOnce(makeJsonResponse(makeStatusResponse('clean')));
        const resumeScope = effectScope();
        const resumeState = resumeScope.run(() =>
            useUploadStatus({
                statusEndpoint: '/_form-builder/demo/uploads/temp/tmp_to_scan/status',
                rescanEndpoint: '/_form-builder/demo/uploads/temp/tmp_to_scan/rescan',
                initialStatus: 'scanning',
                pollInitialMs: 1000,
                pollMaxMs: 5000,
                timeoutSeconds: 2,
            }),
        );
        if (!resumeState) {
            throw new Error('Expected composable state');
        }
        await vi.advanceTimersByTimeAsync(2000);
        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(resumeState.timedOut.value).toBe(true);

        const resumeOk = await resumeState.rescan();
        expect(resumeOk).toBe(true);
        expect(fetchMock).toHaveBeenCalledTimes(2);
        expect(fetchMock.mock.calls[1]?.[1]?.method).toBe('GET');
        expect(resumeState.timedOut.value).toBe(false);
        expect(resumeState.polling.value).toBe(true);
        // start() resets the 2s window so the resumed +1000ms poll fires automatically.
        await vi.advanceTimersByTimeAsync(1000);
        expect(fetchMock).toHaveBeenCalledTimes(3);
        expect(fetchMock.mock.calls[2]?.[1]?.method).toBe('GET');
        expect(resumeState.status.value).toBe('clean');
        expect(resumeState.polling.value).toBe(false);
        resumeScope.stop();

        // Branch 3: timedOut -> Retry -> pollOnce confirms scan_failed -> POST /rescan 202 -> resumes.
        fetchMock.mockReset();
        fetchMock
            .mockResolvedValueOnce(makeJsonResponse(makeStatusResponse('scan_failed')))
            .mockResolvedValueOnce(makeJsonResponse({ status: 'scanning' }, 202));
        const failScope = effectScope();
        const failState = failScope.run(() =>
            useUploadStatus({
                statusEndpoint: '/_form-builder/demo/uploads/temp/tmp_to_fail/status',
                rescanEndpoint: '/_form-builder/demo/uploads/temp/tmp_to_fail/rescan',
                initialStatus: 'scanning',
                pollInitialMs: 1000,
                pollMaxMs: 5000,
                timeoutSeconds: 1,
            }),
        );
        if (!failState) {
            throw new Error('Expected composable state');
        }
        await vi.advanceTimersByTimeAsync(1000);
        expect(failState.timedOut.value).toBe(true);

        const failOk = await failState.rescan();
        expect(failOk).toBe(true);
        expect(fetchMock).toHaveBeenCalledTimes(2);
        expect(fetchMock.mock.calls[0]?.[1]?.method).toBe('GET');
        expect(fetchMock.mock.calls[1]?.[1]?.method).toBe('POST');
        expect(failState.status.value).toBe('scanning');
        expect(failState.timedOut.value).toBe(false);
        expect(failState.polling.value).toBe(true);
        failScope.stop();

        // Branch 4: timedOut -> Retry -> pollOnce returns scan_failed + infected -> stays infected without POST /rescan.
        fetchMock.mockReset();
        fetchMock.mockResolvedValueOnce(
            makeJsonResponse(
                makeStatusResponse('scan_failed', {
                    scan: { status: 'infected', message: 'Threat detected.' },
                }),
            ),
        );
        const infectedScope = effectScope();
        const infectedState = infectedScope.run(() =>
            useUploadStatus({
                statusEndpoint: '/_form-builder/demo/uploads/temp/tmp_to_infected/status',
                rescanEndpoint: '/_form-builder/demo/uploads/temp/tmp_to_infected/rescan',
                initialStatus: 'scanning',
                pollInitialMs: 1000,
                pollMaxMs: 5000,
                timeoutSeconds: 1,
            }),
        );
        if (!infectedState) {
            throw new Error('Expected composable state');
        }
        await vi.advanceTimersByTimeAsync(1000);
        expect(infectedState.timedOut.value).toBe(true);

        const infectedOk = await infectedState.rescan();
        expect(infectedOk).toBe(true);
        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(fetchMock.mock.calls[0]?.[1]?.method).toBe('GET');
        expect(infectedState.status.value).toBe('scan_failed');
        expect(infectedState.itemState.value).toBe('infected');
        expect(infectedState.timedOut.value).toBe(false);
        expect(infectedState.rescanBlocked.value).toBe(false);
        expect(infectedState.polling.value).toBe(false);
        infectedScope.stop();
    });

    it('sets rescanBlocked on 409 rescan_not_allowed, dedups concurrent rescan() calls, and resets rescanning on dispose()', async () => {
        let resolveRescan!: (res: Response) => void;
        fetchMock.mockImplementationOnce(
            () =>
                new Promise<Response>((resolve) => {
                    resolveRescan = resolve;
                }),
        );

        const scope = effectScope();
        const state = scope.run(() =>
            useUploadStatus({
                statusEndpoint: '/_form-builder/demo/uploads/temp/tmp_dedup/status',
                rescanEndpoint: '/_form-builder/demo/uploads/temp/tmp_dedup/rescan',
                initialStatus: 'scan_failed',
                initialScan: { status: 'error', message: 'Temporary outage' },
            }),
        );
        if (!state) {
            throw new Error('Expected composable state');
        }

        const first = state.rescan();
        const second = state.rescan();
        expect(state.rescanning.value).toBe(true);
        expect(fetchMock).toHaveBeenCalledTimes(1);

        resolveRescan(
            makeJsonResponse({ code: 'rescan_not_allowed', message: 'No retries left.' }, 409),
        );
        const [r1, r2] = await Promise.all([first, second]);
        expect(r1).toBe(false);
        expect(r2).toBe(false);
        expect(state.rescanning.value).toBe(false);
        expect(state.rescanBlocked.value).toBe(true);
        expect(state.error.value).toBe('No retries left.');
        scope.stop();

        // Dispose while rescan is in flight must unconditionally reset rescanning = false.
        fetchMock.mockReset();
        fetchMock.mockImplementationOnce(() => new Promise<Response>(() => {}));
        const disposeScope = effectScope();
        const disposeState = disposeScope.run(() =>
            useUploadStatus({
                statusEndpoint: '/_form-builder/demo/uploads/temp/tmp_dispose_rescan/status',
                rescanEndpoint: '/_form-builder/demo/uploads/temp/tmp_dispose_rescan/rescan',
                initialStatus: 'scan_failed',
            }),
        );
        if (!disposeState) {
            throw new Error('Expected composable state');
        }
        void disposeState.rescan();
        expect(disposeState.rescanning.value).toBe(true);
        disposeScope.stop();
        expect(disposeState.rescanning.value).toBe(false);
    });

    it('retries polling and surfaces rescan errors on internal AbortError when own signal is not aborted', async () => {
        const abortErr = new DOMException('Internal request timed out', 'AbortError');
        fetchMock
            .mockRejectedValueOnce(abortErr)
            .mockResolvedValueOnce(makeJsonResponse(makeStatusResponse('clean')));

        const scope = effectScope();
        const state = scope.run(() =>
            useUploadStatus({
                statusEndpoint: '/_form-builder/demo/uploads/temp/tmp_int_abort/status',
                rescanEndpoint: '/_form-builder/demo/uploads/temp/tmp_int_abort/rescan',
                initialStatus: 'scanning',
                pollInitialMs: 1000,
                pollMaxMs: 5000,
                timeoutSeconds: 30,
            }),
        );
        if (!state) {
            throw new Error('Expected composable state');
        }

        await vi.advanceTimersByTimeAsync(1000);
        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(state.polling.value).toBe(true);
        expect(state.error.value).toBe('Internal request timed out');

        await vi.advanceTimersByTimeAsync(2000);
        expect(fetchMock).toHaveBeenCalledTimes(2);
        expect(state.status.value).toBe('clean');
        expect(state.error.value).toBeNull();
        scope.stop();

        // Rescan internal AbortError surfaces instead of being swallowed.
        fetchMock.mockReset();
        fetchMock.mockRejectedValueOnce(abortErr);
        const rescanScope = effectScope();
        const rescanState = rescanScope.run(() =>
            useUploadStatus({
                statusEndpoint: '/_form-builder/demo/uploads/temp/tmp_rescan_abort/status',
                rescanEndpoint: '/_form-builder/demo/uploads/temp/tmp_rescan_abort/rescan',
                initialStatus: 'scan_failed',
            }),
        );
        if (!rescanState) {
            throw new Error('Expected composable state');
        }
        const ok = await rescanState.rescan();
        expect(ok).toBe(false);
        expect(rescanState.rescanning.value).toBe(false);
        expect(rescanState.error.value).toBe('Internal request timed out');
        rescanScope.stop();
    });

    it('stops polling immediately on 403 responses', async () => {
        fetchMock.mockResolvedValueOnce(makeJsonResponse({ message: 'Forbidden.' }, 403));

        const scope = effectScope();
        const state = scope.run(() =>
            useUploadStatus({
                statusEndpoint: '/_form-builder/demo/uploads/temp/tmp_403/status',
                initialStatus: 'scanning',
                pollInitialMs: 1000,
                pollMaxMs: 5000,
            }),
        );
        if (!state) {
            throw new Error('Expected composable state');
        }

        await vi.advanceTimersByTimeAsync(1000);
        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(state.polling.value).toBe(false);
        expect(state.status.value).toBe('scan_failed');
        expect(state.itemState.value).toBe('scan_failed');
        expect(state.error.value).toBe('Forbidden.');

        await vi.advanceTimersByTimeAsync(20_000);
        expect(fetchMock).toHaveBeenCalledTimes(1);
        scope.stop();
    });

    it('honors HTTP Retry-After header (seconds and HTTP-date) on 429 and 503 responses', async () => {
        // 429 with numeric Retry-After: 8 (8000ms > pollMaxMs 5000ms)
        const httpDate503 = new Date(Date.now() + 1000 + 8000 + 5000).toUTCString();
        fetchMock
            .mockResolvedValueOnce(
                makeJsonResponse({ message: 'Rate limited.' }, 429, { 'Retry-After': '8' }),
            )
            .mockResolvedValueOnce(
                makeJsonResponse({ message: 'Service busy.' }, 503, { 'Retry-After': httpDate503 }),
            )
            .mockResolvedValueOnce(makeJsonResponse(makeStatusResponse('clean')));

        const scope = effectScope();
        const state = scope.run(() =>
            useUploadStatus({
                statusEndpoint: '/_form-builder/demo/uploads/temp/tmp_429/status',
                initialStatus: 'scanning',
                pollInitialMs: 1000,
                pollMaxMs: 5000,
                timeoutSeconds: 60,
            }),
        );
        if (!state) {
            throw new Error('Expected composable state');
        }

        // First poll at +1000ms returns 429 with Retry-After: 8
        await vi.advanceTimersByTimeAsync(1000);
        expect(fetchMock).toHaveBeenCalledTimes(1);

        // Must wait 8000ms (not normal 2000ms backoff).
        await vi.advanceTimersByTimeAsync(7999);
        expect(fetchMock).toHaveBeenCalledTimes(1);
        await vi.advanceTimersByTimeAsync(1);
        expect(fetchMock).toHaveBeenCalledTimes(2);

        // Second poll at +9000ms returns 503 with HTTP-date +5000ms -> polls at +14000ms.
        await vi.advanceTimersByTimeAsync(4999);
        expect(fetchMock).toHaveBeenCalledTimes(2);
        await vi.advanceTimersByTimeAsync(1);
        expect(fetchMock).toHaveBeenCalledTimes(3);

        expect(state.status.value).toBe('clean');
        expect(state.itemState.value).toBe('ready');
        scope.stop();
    });
});
