import {
    computed,
    getCurrentScope,
    onScopeDispose,
    shallowRef,
    watch,
    type ComputedRef,
    type Ref,
} from 'vue';
import { FormHttpError, formFetch, isAbortError } from '../engine/http';
import { sanitizeSameOriginUrl } from '../engine/urlSafety';
import type { QueuedSubmissionState } from '../types/submissions';

export type UndoSendStatus = 'idle' | 'pending' | 'cancelling' | 'cancelled' | 'expired' | 'error';

export interface UseUndoSendOptions {
    contextToken?: Readonly<Ref<string | null>> | string | null;
    clockSkewMs?: number;
    fetchImpl?: typeof fetch;
    onCancelled?: (payload: { id: string }) => void;
    onExpired?: (payload: { id: string; reference: string }) => void;
    onConflict?: (payload: { id: string }) => void;
}

export interface UseUndoSendReturn {
    remainingMs: Readonly<Ref<number>>;
    remainingSeconds: ComputedRef<number>;
    canUndo: ComputedRef<boolean>;
    status: Readonly<Ref<UndoSendStatus>>;
    error: Readonly<Ref<string | null>>;
    announcement: Readonly<Ref<string>>;
    undo: () => Promise<boolean>;
}

const DEFAULT_CLOCK_SKEW_MS = 500;
const TICK_INTERVAL_MS = 250;

export function useUndoSend(
    queuedState: Readonly<Ref<QueuedSubmissionState | null>>,
    options: UseUndoSendOptions = {},
): UseUndoSendReturn {
    const clockSkewMs = options.clockSkewMs ?? DEFAULT_CLOCK_SKEW_MS;
    const remainingMs = shallowRef(0);
    const status = shallowRef<UndoSendStatus>('idle');
    const error = shallowRef<string | null>(null);
    const announcement = shallowRef('');

    let tickTimer: ReturnType<typeof setInterval> | null = null;
    let activeAbort: AbortController | null = null;
    let serverOffsetMs = 0;
    let releaseAtMs: number | null = null;
    let announcedStart = false;
    let announcedThreeSeconds = false;
    let emittedExpired = false;
    let disposed = false;

    const remainingSeconds = computed<number>(() =>
        remainingMs.value > 0 ? Math.ceil(remainingMs.value / 1000) : 0,
    );

    const canUndo = computed<boolean>(() => {
        const current = queuedState.value;
        if (!current || current.processingStatus !== 'pending' || !current.cancelUrl) {
            return false;
        }
        return status.value === 'pending' && remainingMs.value > clockSkewMs;
    });

    function clearTimer(): void {
        if (tickTimer !== null) {
            clearInterval(tickTimer);
            tickTimer = null;
        }
    }

    function updateCountdown(): void {
        if (releaseAtMs === null) {
            remainingMs.value = 0;
            return;
        }
        const estimatedServerNow = Date.now() + serverOffsetMs;
        const left = Math.max(0, releaseAtMs - estimatedServerNow);
        remainingMs.value = left;

        const secs = Math.ceil(left / 1000);
        if (!announcedThreeSeconds && secs <= 3 && secs > 0 && status.value === 'pending') {
            announcedThreeSeconds = true;
            announcement.value = '3 seconds left to undo';
        }

        if (left <= clockSkewMs && status.value === 'pending') {
            status.value = 'expired';
            clearTimer();
            const current = queuedState.value;
            if (current && !emittedExpired) {
                emittedExpired = true;
                options.onExpired?.({ id: current.id, reference: current.reference });
            }
        }
    }

    watch(
        queuedState,
        (next) => {
            clearTimer();
            error.value = null;
            announcedStart = false;
            announcedThreeSeconds = false;
            emittedExpired = false;

            if (!next || next.processingStatus !== 'pending' || !next.releaseAt || !next.cancelUrl) {
                releaseAtMs = null;
                remainingMs.value = 0;
                status.value = 'idle';
                announcement.value = '';
                return;
            }

            const parsedRelease = Date.parse(next.releaseAt);
            const parsedServerNow = Date.parse(next.serverNow);
            if (Number.isNaN(parsedRelease)) {
                releaseAtMs = null;
                remainingMs.value = 0;
                status.value = 'expired';
                return;
            }

            serverOffsetMs = Number.isNaN(parsedServerNow) ? 0 : parsedServerNow - Date.now();
            releaseAtMs = parsedRelease;
            status.value = 'pending';
            updateCountdown();

            if (!announcedStart && status.value === 'pending') {
                announcedStart = true;
                const initialSecs = Math.max(1, Math.ceil(remainingMs.value / 1000));
                announcement.value = `Submission sent. You can undo for ${initialSecs} seconds.`;
            }

            if (status.value === 'pending') {
                tickTimer = setInterval(updateCountdown, TICK_INTERVAL_MS);
            }
        },
        { immediate: true },
    );

    function resolveContextToken(): string | null {
        const raw = options.contextToken;
        if (typeof raw === 'string') {
            return raw;
        }
        return raw?.value ?? null;
    }

    async function undo(): Promise<boolean> {
        const current = queuedState.value;
        if (!current || !current.cancelUrl || !canUndo.value) {
            return false;
        }

        const safeUrl = sanitizeSameOriginUrl(current.cancelUrl);
        if (!safeUrl) {
            error.value = 'Invalid cancel URL.';
            status.value = 'error';
            return false;
        }

        if (activeAbort) {
            activeAbort.abort();
        }
        const controller = new AbortController();
        activeAbort = controller;

        status.value = 'cancelling';
        error.value = null;
        clearTimer();

        try {
            await formFetch<{ processingStatus: string }>(safeUrl, {
                method: 'POST',
                contextToken: resolveContextToken(),
                signal: controller.signal,
                fetchImpl: options.fetchImpl,
            });
            if (disposed || controller.signal.aborted) {
                return false;
            }
            status.value = 'cancelled';
            remainingMs.value = 0;
            announcement.value = 'Submission cancelled. Your answers are still here.';
            options.onCancelled?.({ id: current.id });
            return true;
        } catch (cause) {
            if (disposed || isAbortError(cause)) {
                return false;
            }
            if (cause instanceof FormHttpError && cause.status === 409) {
                status.value = 'expired';
                remainingMs.value = 0;
                const msg = 'Too late to undo — your submission is being processed.';
                error.value = msg;
                announcement.value = msg;
                options.onConflict?.({ id: current.id });
                return false;
            }
            status.value = 'error';
            error.value =
                cause instanceof FormHttpError
                    ? cause.message
                    : 'Unable to cancel submission.';
            announcement.value = error.value;
            return false;
        } finally {
            if (activeAbort === controller) {
                activeAbort = null;
            }
        }
    }

    if (getCurrentScope()) {
        onScopeDispose(() => {
            disposed = true;
            clearTimer();
            if (activeAbort) {
                activeAbort.abort();
                activeAbort = null;
            }
        });
    }

    return {
        remainingMs,
        remainingSeconds,
        canUndo,
        status,
        error,
        announcement,
        undo,
    };
}
