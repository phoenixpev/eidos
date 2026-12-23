import {
    computed,
    getCurrentScope,
    onScopeDispose,
    readonly,
    shallowRef,
    toValue,
    type ComputedRef,
    type MaybeRefOrGetter,
    type Ref,
} from 'vue';
import {
    CONTEXT_TOKEN_HEADER,
    FormHttpError,
    formFetch,
} from '../engine/http';
import { sanitizeSameOriginUrl } from '../engine/urlSafety';

export { CONTEXT_TOKEN_HEADER };

export const DEFAULT_POLL_INITIAL_MS = 1000;
export const DEFAULT_POLL_MAX_MS = 5000;
export const DEFAULT_POLL_TIMEOUT_SECONDS = 300;
export const DEFAULT_SCAN_TIMEOUT_MESSAGE = 'Still checking. Try again later.';
export const DEFAULT_RESCAN_NOT_ALLOWED_MESSAGE = 'This file cannot be rescanned.';
const MAX_RETRY_AFTER_MS = 60_000;
const MAX_POLL_JITTER_MS = 500;
const NATIVE_DATE_NOW = Date.now;
const NATIVE_SET_TIMEOUT = globalThis.setTimeout;

function isUsingRealClock(customNow: (() => number) | undefined): boolean {
    return (
        customNow === undefined &&
        Date.now === NATIVE_DATE_NOW &&
        globalThis.setTimeout === NATIVE_SET_TIMEOUT
    );
}

export type TempUploadWireStatus =
    | 'processing'
    | 'uploaded'
    | 'scanning'
    | 'clean'
    | 'infected'
    | 'quarantined'
    | 'scan_failed'
    | 'rejected'
    | 'promoted'
    | 'expired'
    | 'deleted';

export type UploadItemState =
    | 'queued'
    | 'uploading'
    | 'paused'
    | 'processing'
    | 'scanning'
    | 'ready'
    | 'infected'
    | 'scan_failed'
    | 'rejected'
    | 'error';

export type UploadScanStatusValue =
    | 'pending'
    | 'clean'
    | 'infected'
    | 'error'
    | 'unscannable'
    | 'skipped';

export interface UploadScanState {
    status: UploadScanStatusValue;
    message?: string;
}

export interface FileFieldScanSchema {
    enabled: boolean;
    statusEndpoint: string;
    rescanEndpoint: string;
    pollInitialMs: number;
    pollMaxMs: number;
    timeoutSeconds: number;
}

export interface TempUploadStatusResponse {
    token: string;
    status: TempUploadWireStatus;
    scan: UploadScanState | null;
    previewUrl: string | null;
    meta?: {
        width?: number | null;
        height?: number | null;
        sha256?: string | null;
        duration_seconds?: number | null;
    } | null;
}

export interface UseUploadStatusOptions {
    /** Same-origin status polling endpoint (e.g. `/{formKey}/uploads/temp/{token}/status`). */
    statusEndpoint: MaybeRefOrGetter<string | null | undefined>;
    /** Optional same-origin endpoint for retrying a failed scan (`POST`). */
    rescanEndpoint?: MaybeRefOrGetter<string | null | undefined>;
    /** Context token attached via `X-Form-Context-Token`. */
    contextToken?: MaybeRefOrGetter<string | null | undefined>;
    /** Initial wire status from the upload response. */
    initialStatus?: TempUploadWireStatus | null;
    /** Initial scan state from the upload response. */
    initialScan?: UploadScanState | null;
    /** Initial signed preview URL from the upload response. */
    initialPreviewUrl?: string | null;
    /** Initial backoff delay in milliseconds (default 1000). */
    pollInitialMs?: number;
    /** Maximum backoff delay in milliseconds (default 5000). */
    pollMaxMs?: number;
    /** Maximum total polling window in seconds (default 300). */
    timeoutSeconds?: number;
    /** Start polling immediately if initial state is non-terminal (default true). */
    immediate?: boolean;
    /** Injectable clock for deterministic testing (default `Date.now`). */
    now?: () => number;
    /** Invoked after each valid status response is applied. */
    onStatus?: (response: TempUploadStatusResponse, itemState: UploadItemState) => void;
    /** Invoked when a terminal wire status is reached. */
    onTerminal?: (response: TempUploadStatusResponse, itemState: UploadItemState) => void;
}

export interface UseUploadStatusReturn {
    status: Readonly<Ref<TempUploadWireStatus | null>>;
    scan: Readonly<Ref<Readonly<UploadScanState> | null>>;
    previewUrl: Readonly<Ref<string | null>>;
    itemState: ComputedRef<UploadItemState>;
    isTerminal: ComputedRef<boolean>;
    polling: Readonly<Ref<boolean>>;
    paused: Readonly<Ref<boolean>>;
    rescanning: Readonly<Ref<boolean>>;
    rescanBlocked: Readonly<Ref<boolean>>;
    timedOut: Readonly<Ref<boolean>>;
    error: Readonly<Ref<string | null>>;
    start: () => void;
    stop: () => void;
    dispose: () => void;
    pollOnce: () => Promise<boolean>;
    rescan: () => Promise<boolean>;
}

const WIRE_STATUS_SET: ReadonlySet<string> = new Set<TempUploadWireStatus>([
    'processing',
    'uploaded',
    'scanning',
    'clean',
    'infected',
    'quarantined',
    'scan_failed',
    'rejected',
    'promoted',
    'expired',
    'deleted',
]);

const TERMINAL_WIRE_STATUS_SET: ReadonlySet<TempUploadWireStatus> = new Set<TempUploadWireStatus>([
    'clean',
    'infected',
    'quarantined',
    'scan_failed',
    'rejected',
    'promoted',
    'expired',
    'deleted',
]);

const SCAN_STATUS_SET: ReadonlySet<string> = new Set<UploadScanStatusValue>([
    'pending',
    'clean',
    'infected',
    'error',
    'unscannable',
    'skipped',
]);

function isRecord(value: unknown): value is Record<string, unknown> {
    return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function isWireStatus(value: unknown): value is TempUploadWireStatus {
    return typeof value === 'string' && WIRE_STATUS_SET.has(value);
}

function isScanStatusValue(value: unknown): value is UploadScanStatusValue {
    return typeof value === 'string' && SCAN_STATUS_SET.has(value);
}

function normalizePositiveMs(value: number | undefined, fallback: number): number {
    return typeof value === 'number' && Number.isFinite(value) && value > 0
        ? value
        : fallback;
}

function normalizeScanState(raw: unknown): UploadScanState | null {
    if (!isRecord(raw) || !isScanStatusValue(raw.status)) {
        return null;
    }
    const message =
        typeof raw.message === 'string' && raw.message.trim().length > 0
            ? raw.message.trim()
            : undefined;
    return message !== undefined ? { status: raw.status, message } : { status: raw.status };
}

const SHA256_HEX_RE = /^[0-9a-f]{64}$/;

function normalizeUploadMeta(
    raw: unknown,
): NonNullable<TempUploadStatusResponse['meta']> | undefined {
    if (!isRecord(raw)) {
        return undefined;
    }
    const meta: NonNullable<TempUploadStatusResponse['meta']> = {};
    let hasField = false;

    if (typeof raw.width === 'number' && Number.isFinite(raw.width) && raw.width > 0) {
        meta.width = raw.width;
        hasField = true;
    }
    if (typeof raw.height === 'number' && Number.isFinite(raw.height) && raw.height > 0) {
        meta.height = raw.height;
        hasField = true;
    }
    if (typeof raw.sha256 === 'string') {
        const sha = raw.sha256.trim().toLowerCase();
        if (SHA256_HEX_RE.test(sha)) {
            meta.sha256 = sha;
            hasField = true;
        }
    }
    if (
        typeof raw.duration_seconds === 'number' &&
        Number.isFinite(raw.duration_seconds) &&
        raw.duration_seconds >= 0
    ) {
        meta.duration_seconds = raw.duration_seconds;
        hasField = true;
    }

    return hasField ? meta : undefined;
}

function normalizeStatusResponse(raw: unknown): TempUploadStatusResponse | null {
    if (!isRecord(raw) || !isWireStatus(raw.status)) {
        return null;
    }
    const token = typeof raw.token === 'string' ? raw.token : '';
    const scan = normalizeScanState(raw.scan);
    const rawPreviewUrl = typeof raw.previewUrl === 'string' ? raw.previewUrl : null;
    const previewUrl = rawPreviewUrl !== null ? sanitizeSameOriginUrl(rawPreviewUrl) : null;
    const meta = normalizeUploadMeta(raw.meta);
    return {
        token,
        status: raw.status,
        scan,
        previewUrl,
        ...(meta !== undefined ? { meta } : {}),
    };
}

function extractRescanErrorMessage(err: unknown): string {
    if (err instanceof FormHttpError) {
        if (isRecord(err.payload) && typeof err.payload.message === 'string') {
            const payloadMessage = err.payload.message.trim();
            if (payloadMessage.length > 0) {
                return payloadMessage;
            }
        }
        if (err.code === 'rescan_not_allowed') {
            return DEFAULT_RESCAN_NOT_ALLOWED_MESSAGE;
        }
        return err.message.trim().length > 0
            ? err.message
            : 'Unable to retry file scan.';
    }
    return err instanceof Error && err.message.trim().length > 0
        ? err.message
        : 'Unable to retry file scan.';
}

function isDocumentHidden(): boolean {
    return typeof document !== 'undefined' && document.visibilityState === 'hidden';
}

export function isTerminalUploadStatus(
    status: TempUploadWireStatus | null,
    scan: Readonly<UploadScanState> | null = null,
): boolean {
    if (status === null) {
        return false;
    }
    if (TERMINAL_WIRE_STATUS_SET.has(status)) {
        return true;
    }
    if (status === 'uploaded' && scan !== null && scan.status !== 'pending') {
        return true;
    }
    return false;
}

export function deriveUploadItemState(
    status: TempUploadWireStatus | null,
    scan: Readonly<UploadScanState> | null = null,
): UploadItemState {
    switch (status) {
        case 'clean':
        case 'promoted':
            return 'ready';
        case 'infected':
            return 'infected';
        case 'quarantined':
            return scan?.status === 'unscannable' ? 'rejected' : 'infected';
        case 'scan_failed':
            return scan?.status === 'infected' ? 'infected' : 'scan_failed';
        case 'rejected':
            return 'rejected';
        case 'expired':
        case 'deleted':
            return 'error';
        case 'processing':
            return 'processing';
        case 'scanning':
            return 'scanning';
        case 'uploaded':
            if (scan?.status === 'infected') {
                return 'infected';
            }
            if (scan?.status === 'error') {
                return 'scan_failed';
            }
            if (scan?.status === 'unscannable') {
                return 'rejected';
            }
            if (scan?.status === 'clean' || scan?.status === 'skipped') {
                return 'ready';
            }
            return 'scanning';
        default:
            return 'scanning';
    }
}

export function useUploadStatus(options: UseUploadStatusOptions): UseUploadStatusReturn {
    const initialMs = normalizePositiveMs(options.pollInitialMs, DEFAULT_POLL_INITIAL_MS);
    const maxMs = Math.max(
        initialMs,
        normalizePositiveMs(options.pollMaxMs, DEFAULT_POLL_MAX_MS),
    );
    const timeoutMs =
        normalizePositiveMs(options.timeoutSeconds, DEFAULT_POLL_TIMEOUT_SECONDS) * 1000;
    const getNow = options.now ?? Date.now;

    const status = shallowRef<TempUploadWireStatus | null>(options.initialStatus ?? null);
    const scan = shallowRef<UploadScanState | null>(
        options.initialScan ? { ...options.initialScan } : null,
    );
    const previewUrl = shallowRef<string | null>(
        options.initialPreviewUrl ? sanitizeSameOriginUrl(options.initialPreviewUrl) : null,
    );
    const polling = shallowRef(false);
    const paused = shallowRef(false);
    const rescanning = shallowRef(false);
    const rescanBlocked = shallowRef(false);
    const timedOut = shallowRef(false);
    const error = shallowRef<string | null>(null);
    const endpointInvalid = shallowRef(false);

    const isTerminal = computed<boolean>(() => isTerminalUploadStatus(status.value, scan.value));
    const itemState = computed<UploadItemState>(() => {
        if (endpointInvalid.value) {
            return 'error';
        }
        if (status.value === null && error.value !== null) {
            return 'error';
        }
        return deriveUploadItemState(status.value, scan.value);
    });

    let active = false;
    let disposed = false;
    let currentDelayMs = initialMs;
    let startedAtMs = 0;
    let pollTimerId: ReturnType<typeof setTimeout> | null = null;
    let timeoutTimerId: ReturnType<typeof setTimeout> | null = null;
    let pollAbortController: AbortController | null = null;
    let rescanAbortController: AbortController | null = null;
    let inFlightPoll: Promise<boolean> | null = null;
    let inFlightRescan: Promise<boolean> | null = null;
    let visibilityListenerAttached = false;

    function clearPollTimer(): void {
        if (pollTimerId !== null) {
            clearTimeout(pollTimerId);
            pollTimerId = null;
        }
    }

    function clearTimeoutTimer(): void {
        if (timeoutTimerId !== null) {
            clearTimeout(timeoutTimerId);
            timeoutTimerId = null;
        }
    }

    function abortInFlightPoll(): void {
        const controller = pollAbortController;
        pollAbortController = null;
        inFlightPoll = null;
        if (controller !== null) {
            controller.abort();
        }
    }

    function abortInFlightRescan(): void {
        const controller = rescanAbortController;
        rescanAbortController = null;
        inFlightRescan = null;
        if (controller !== null) {
            controller.abort();
        }
        rescanning.value = false;
    }

    function detachVisibilityListener(): void {
        if (visibilityListenerAttached && typeof document !== 'undefined') {
            document.removeEventListener('visibilitychange', handleVisibilityChange);
            visibilityListenerAttached = false;
        }
    }

    function clearPollLifecycle(): void {
        clearPollTimer();
        clearTimeoutTimer();
        abortInFlightPoll();
        detachVisibilityListener();
    }

    function handleTimeout(): void {
        if (disposed) {
            return;
        }
        active = false;
        clearPollLifecycle();
        polling.value = false;
        paused.value = false;
        timedOut.value = true;
        endpointInvalid.value = false;
        status.value = 'scan_failed';
        scan.value = { status: 'error', message: DEFAULT_SCAN_TIMEOUT_MESSAGE };
        error.value = DEFAULT_SCAN_TIMEOUT_MESSAGE;
    }

    function armTimeoutTimer(): number {
        clearTimeoutTimer();
        const remainingMs = timeoutMs - (getNow() - startedAtMs);
        if (remainingMs <= 0) {
            handleTimeout();
            return 0;
        }
        timeoutTimerId = setTimeout(() => {
            timeoutTimerId = null;
            handleTimeout();
        }, remainingMs);
        return remainingMs;
    }

    function scheduleNextPoll(retryAfterMs?: number): void {
        if (disposed || !active || paused.value || isTerminal.value || timedOut.value) {
            return;
        }
        clearPollTimer();
        const remainingMs = timeoutMs - (getNow() - startedAtMs);
        if (remainingMs <= 0) {
            handleTimeout();
            return;
        }
        const baseDelayMs =
            retryAfterMs !== undefined && Number.isFinite(retryAfterMs)
                ? Math.min(Math.max(retryAfterMs, initialMs), MAX_RETRY_AFTER_MS)
                : currentDelayMs;
        // Avoid scheduling a redundant poll right at or past the overall timeout boundary.
        if (baseDelayMs >= remainingMs) {
            return;
        }
        let delayMs = baseDelayMs;
        if (isUsingRealClock(options.now)) {
            const maxJitterMs = Math.min(
                Math.round(baseDelayMs * 0.1),
                MAX_POLL_JITTER_MS,
                Math.max(0, remainingMs - baseDelayMs - 1),
            );
            if (maxJitterMs > 0) {
                delayMs = baseDelayMs + Math.round(Math.random() * maxJitterMs);
            }
        }
        currentDelayMs = Math.min(currentDelayMs * 2, maxMs);
        pollTimerId = setTimeout(() => {
            pollTimerId = null;
            void executePoll();
        }, delayMs);
    }

    function handleVisibilityChange(): void {
        if (disposed || !active || isTerminal.value || timedOut.value) {
            return;
        }
        if (isDocumentHidden()) {
            clearPollTimer();
            clearTimeoutTimer();
            abortInFlightPoll();
            paused.value = true;
            polling.value = false;
            return;
        }
        if (!paused.value && (pollTimerId !== null || inFlightPoll !== null)) {
            return;
        }
        paused.value = false;
        const remainingMs = timeoutMs - (getNow() - startedAtMs);
        if (remainingMs <= 0) {
            clearPollTimer();
            clearTimeoutTimer();
            polling.value = true;
            void executePoll().then(() => {
                if (
                    !disposed &&
                    active &&
                    !paused.value &&
                    !isTerminal.value &&
                    !timedOut.value &&
                    timeoutMs - (getNow() - startedAtMs) <= 0
                ) {
                    handleTimeout();
                }
            });
            return;
        }
        armTimeoutTimer();
        if (disposed || !active) {
            return;
        }
        polling.value = true;
        void executePoll();
    }

    function attachVisibilityListener(): void {
        if (!visibilityListenerAttached && typeof document !== 'undefined') {
            document.addEventListener('visibilitychange', handleVisibilityChange);
            visibilityListenerAttached = true;
        }
    }

    function stop(): void {
        active = false;
        clearPollLifecycle();
        abortInFlightRescan();
        polling.value = false;
        paused.value = false;
    }

    function dispose(): void {
        if (disposed) {
            return;
        }
        disposed = true;
        stop();
    }

    function executePoll(): Promise<boolean> {
        if (disposed) {
            return Promise.resolve(false);
        }
        if (inFlightPoll !== null) {
            return inFlightPoll;
        }

        const endpoint = sanitizeSameOriginUrl(toValue(options.statusEndpoint));
        if (!endpoint) {
            active = false;
            clearPollLifecycle();
            polling.value = false;
            paused.value = false;
            endpointInvalid.value = true;
            error.value = 'Invalid upload status endpoint.';
            return Promise.resolve(false);
        }

        endpointInvalid.value = false;
        clearPollTimer();

        const controller = new AbortController();
        pollAbortController = controller;

        const task = (async (): Promise<boolean> => {
            try {
                const raw = await formFetch<unknown>(endpoint, {
                    method: 'GET',
                    contextToken: toValue(options.contextToken) ?? null,
                    signal: controller.signal,
                });

                if (
                    disposed ||
                    controller.signal.aborted ||
                    pollAbortController !== controller
                ) {
                    return false;
                }

                const normalized = normalizeStatusResponse(raw);
                if (!normalized) {
                    error.value = 'Invalid upload status response.';
                    if (active && !paused.value && !timedOut.value) {
                        scheduleNextPoll();
                    }
                    return false;
                }

                const nextTerminal = isTerminalUploadStatus(normalized.status, normalized.scan);
                if (nextTerminal) {
                    active = false;
                    clearPollTimer();
                    clearTimeoutTimer();
                    detachVisibilityListener();
                    polling.value = false;
                    paused.value = false;
                }

                pollAbortController = null;
                inFlightPoll = null;

                error.value = null;
                timedOut.value = false;
                if (normalized.status !== 'scan_failed') {
                    rescanBlocked.value = false;
                }
                status.value = normalized.status;
                scan.value = normalized.scan;
                previewUrl.value = normalized.previewUrl;

                const nextItemState = deriveUploadItemState(normalized.status, normalized.scan);
                options.onStatus?.(normalized, nextItemState);

                if (nextTerminal) {
                    options.onTerminal?.(normalized, nextItemState);
                } else if (active && !paused.value && !timedOut.value) {
                    scheduleNextPoll();
                }

                return true;
            } catch (err) {
                if (
                    disposed ||
                    controller.signal.aborted ||
                    pollAbortController !== controller
                ) {
                    return false;
                }

                pollAbortController = null;
                inFlightPoll = null;

                if (err instanceof FormHttpError && err.status === 404) {
                    active = false;
                    clearPollTimer();
                    clearTimeoutTimer();
                    detachVisibilityListener();
                    polling.value = false;
                    paused.value = false;
                    status.value = 'expired';
                    scan.value = null;
                    previewUrl.value = null;
                    error.value =
                        err.message.trim().length > 0 ? err.message : 'Upload not found.';
                    return false;
                }

                if (err instanceof FormHttpError && err.status === 403) {
                    active = false;
                    clearPollTimer();
                    clearTimeoutTimer();
                    detachVisibilityListener();
                    polling.value = false;
                    paused.value = false;
                    status.value = 'scan_failed';
                    scan.value = {
                        status: 'error',
                        message:
                            err.message.trim().length > 0
                                ? err.message
                                : 'Unable to check upload status.',
                    };
                    error.value =
                        err.message.trim().length > 0
                            ? err.message
                            : 'Unable to check upload status.';
                    return false;
                }

                error.value =
                    err instanceof Error && err.message.trim().length > 0
                        ? err.message
                        : 'Unable to check upload status.';

                const retryAfterMs =
                    err instanceof FormHttpError &&
                    (err.status === 429 || err.status === 503)
                        ? err.retryAfterMs
                        : undefined;

                if (active && !paused.value && !timedOut.value) {
                    scheduleNextPoll(retryAfterMs);
                }

                return false;
            } finally {
                if (pollAbortController === controller) {
                    pollAbortController = null;
                    inFlightPoll = null;
                }
            }
        })();

        inFlightPoll = task;
        return task;
    }

    function start(): void {
        if (disposed || active || isTerminal.value) {
            return;
        }

        const endpoint = sanitizeSameOriginUrl(toValue(options.statusEndpoint));
        if (!endpoint) {
            polling.value = false;
            paused.value = false;
            endpointInvalid.value = true;
            error.value = 'Invalid upload status endpoint.';
            return;
        }

        endpointInvalid.value = false;
        active = true;
        timedOut.value = false;
        currentDelayMs = initialMs;
        startedAtMs = getNow();
        attachVisibilityListener();

        if (isDocumentHidden()) {
            paused.value = true;
            polling.value = false;
            return;
        }

        paused.value = false;
        const remainingMs = armTimeoutTimer();
        if (remainingMs <= 0 || disposed || !active) {
            return;
        }

        polling.value = true;
        scheduleNextPoll();
    }

    function pollOnce(): Promise<boolean> {
        return executePoll();
    }

    function rescan(): Promise<boolean> {
        if (disposed) {
            return Promise.resolve(false);
        }
        if (inFlightRescan !== null) {
            return inFlightRescan;
        }

        const wasTimedOut = timedOut.value;
        if (!wasTimedOut) {
            const initialEndpoint = sanitizeSameOriginUrl(toValue(options.rescanEndpoint));
            if (!initialEndpoint) {
                error.value = 'Invalid rescan endpoint.';
                return Promise.resolve(false);
            }
        }

        rescanning.value = true;
        error.value = null;

        const controller = new AbortController();
        rescanAbortController = controller;

        const task = (async (): Promise<boolean> => {
            try {
                if (wasTimedOut) {
                    const polled = await pollOnce();
                    if (
                        disposed ||
                        controller.signal.aborted ||
                        rescanAbortController !== controller
                    ) {
                        return false;
                    }
                    if (!polled) {
                        return false;
                    }
                    if (!isTerminal.value) {
                        timedOut.value = false;
                        rescanBlocked.value = false;
                        start();
                        return true;
                    }
                    if (itemState.value !== 'scan_failed') {
                        rescanBlocked.value = false;
                        return true;
                    }
                }

                const endpoint = sanitizeSameOriginUrl(toValue(options.rescanEndpoint));
                if (!endpoint) {
                    error.value = 'Invalid rescan endpoint.';
                    return false;
                }

                const raw = await formFetch<unknown>(endpoint, {
                    method: 'POST',
                    contextToken: toValue(options.contextToken) ?? null,
                    signal: controller.signal,
                });

                if (
                    disposed ||
                    controller.signal.aborted ||
                    rescanAbortController !== controller
                ) {
                    return false;
                }

                const payload = isRecord(raw) ? raw : null;
                const nextStatus: TempUploadWireStatus =
                    payload && isWireStatus(payload.status) ? payload.status : 'scanning';
                const nextScan =
                    (payload ? normalizeScanState(payload.scan) : null) ?? {
                        status: 'pending' as const,
                    };

                active = false;
                clearPollLifecycle();
                polling.value = false;
                paused.value = false;
                endpointInvalid.value = false;
                timedOut.value = false;
                rescanBlocked.value = false;
                error.value = null;
                status.value = nextStatus;
                scan.value = nextScan;
                previewUrl.value = null;

                rescanAbortController = null;
                inFlightRescan = null;
                rescanning.value = false;

                start();
                return true;
            } catch (err) {
                if (
                    disposed ||
                    controller.signal.aborted ||
                    rescanAbortController !== controller
                ) {
                    return false;
                }

                if (
                    err instanceof FormHttpError &&
                    err.status === 409 &&
                    err.code === 'rescan_not_allowed'
                ) {
                    rescanBlocked.value = true;
                }
                error.value = extractRescanErrorMessage(err);
                return false;
            } finally {
                if (rescanAbortController === controller) {
                    rescanAbortController = null;
                    inFlightRescan = null;
                    if (!disposed) {
                        rescanning.value = false;
                    }
                }
            }
        })();

        inFlightRescan = task;
        return task;
    }

    if (getCurrentScope()) {
        onScopeDispose(dispose);
    }

    if (options.immediate !== false) {
        start();
    }

    return {
        status: readonly(status),
        scan: readonly(scan),
        previewUrl: readonly(previewUrl),
        itemState,
        isTerminal,
        polling: readonly(polling),
        paused: readonly(paused),
        rescanning: readonly(rescanning),
        rescanBlocked: readonly(rescanBlocked),
        timedOut: readonly(timedOut),
        error: readonly(error),
        start,
        stop,
        dispose,
        pollOnce,
        rescan,
    };
}
