import {
    getCurrentScope,
    isRef,
    onScopeDispose,
    readonly,
    shallowRef,
    toValue,
    type MaybeRefOrGetter,
    type Ref,
} from 'vue';
import {
    CONTEXT_TOKEN_HEADER,
    DEFAULT_FETCH_TIMEOUT_MS,
    FormHttpError,
    SERVER_TIME_HEADER,
    getFormHeaders,
    isAbortError,
    readResponseHeader,
} from '../engine/http';
import { sanitizeSameOriginUrl } from '../engine/urlSafety';

export { CONTEXT_TOKEN_HEADER, SERVER_TIME_HEADER };

export const RECOVERABLE_ERROR_CODES = [
    'invalid_context_token',
    'context_token_expired',
] as const;

export const NON_RETRYABLE_ERROR_CODES = [
    'preview_token_read_only',
    'guest_link_consumed',
] as const;

const RECOVERABLE_CODE_SET: ReadonlySet<string> = new Set(RECOVERABLE_ERROR_CODES);
const NON_RETRYABLE_CODE_SET: ReadonlySet<string> = new Set(NON_RETRYABLE_ERROR_CODES);

const NUMERIC_TIMESTAMP_RE = /^\d+(?:\.\d+)?$/;
const ISO_8601_DATE_RE =
    /^\d{4}-\d{2}-\d{2}(?:[T\s]\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?(?:Z|[+-]\d{2}:?\d{2})?)?$/i;
const UNIX_SECONDS_UPPER_BOUND = 1e11;
const MAX_DATE_MS = 8_640_000_000_000_000;

export interface UseSessionRecoveryOptions {
    contextRefreshEndpoint: MaybeRefOrGetter<string | null | undefined>;
    contextToken?: Ref<string> | string;
    onRecovered?: (token: string) => void;
    onRecoveryFailed?: (error: unknown) => void;
    now?: () => number;
    timeoutMs?: number;
}

export interface UseSessionRecoveryReturn {
    contextToken: Readonly<Ref<string>>;
    serverClockSkewMs: Readonly<Ref<number>>;
    recovering: Readonly<Ref<boolean>>;
    lastError: Readonly<Ref<string | null>>;
    recover: () => Promise<boolean>;
    withRecovery: <T>(fn: (contextToken: string) => Promise<T>) => Promise<T>;
    isRecoverableError: (error: unknown) => boolean;
    cancel: () => void;
    dispose: () => void;
}

function createTimeoutError(timeoutMs: number): Error {
    const message = `Session refresh timed out after ${timeoutMs} ms.`;
    if (typeof DOMException !== 'undefined') {
        return new DOMException(message, 'TimeoutError');
    }
    const err = new Error(message);
    err.name = 'TimeoutError';
    return err;
}

function nonEmptyString(value: unknown): string | null {
    return typeof value === 'string' && value.length > 0 ? value : null;
}

function readCodeFromRecord(record: Record<string, unknown>): string | null {
    return nonEmptyString(record.code) ?? nonEmptyString(record.error);
}

function extractErrorStatusAndCode(error: unknown): {
    status: number | null;
    code: string | null;
} {
    if (error instanceof FormHttpError) {
        const payloadCode =
            typeof error.payload === 'object' && error.payload !== null
                ? readCodeFromRecord(error.payload as Record<string, unknown>)
                : null;
        return {
            status: error.status,
            code: nonEmptyString(error.code) ?? payloadCode,
        };
    }

    if (typeof Response !== 'undefined' && error instanceof Response) {
        return { status: error.status, code: null };
    }

    if (typeof error === 'object' && error !== null) {
        const record = error as Record<string, unknown>;
        const status =
            typeof record.status === 'number' && Number.isFinite(record.status)
                ? record.status
                : null;
        const payloadCode =
            typeof record.payload === 'object' && record.payload !== null
                ? readCodeFromRecord(record.payload as Record<string, unknown>)
                : null;
        return {
            status,
            code: readCodeFromRecord(record) ?? payloadCode,
        };
    }

    return { status: null, code: null };
}

function isRecoverableStatusAndCode(status: number | null, code: string | null): boolean {
    // Non-retryable codes always win (including if paired with 419).
    if (code !== null && NON_RETRYABLE_CODE_SET.has(code)) {
        return false;
    }
    if (status === 410) {
        return false;
    }
    // VerifyFormContextToken returns 403 + invalid_context_token, so check code before rejecting 403.
    if (code !== null && RECOVERABLE_CODE_SET.has(code)) {
        return true;
    }
    return status === 419;
}

export function isRecoverableSessionError(error: unknown): boolean {
    if (isAbortError(error)) {
        return false;
    }
    const { status, code } = extractErrorStatusAndCode(error);
    return isRecoverableStatusAndCode(status, code);
}

/**
 * Safely parses `X-Form-Server-Time` (ISO-8601 or unix seconds/ms) to epoch ms.
 */
export function parseServerTimeHeader(rawHeader: string | null | undefined): number | null {
    if (typeof rawHeader !== 'string') {
        return null;
    }
    const trimmed = rawHeader.trim();
    if (trimmed.length === 0) {
        return null;
    }

    if (NUMERIC_TIMESTAMP_RE.test(trimmed)) {
        const numeric = Number(trimmed);
        if (!Number.isFinite(numeric) || numeric <= 0) {
            return null;
        }
        const ms = numeric < UNIX_SECONDS_UPPER_BOUND ? numeric * 1000 : numeric;
        if (!Number.isFinite(ms) || ms <= 0 || ms > MAX_DATE_MS) {
            return null;
        }
        return Math.round(ms);
    }

    if (!ISO_8601_DATE_RE.test(trimmed)) {
        return null;
    }

    const parsed = Date.parse(trimmed);
    if (!Number.isFinite(parsed) || parsed < 0 || parsed > MAX_DATE_MS) {
        return null;
    }
    return Math.round(parsed);
}

function extractContextToken(payload: unknown): string | null {
    if (typeof payload !== 'object' || payload === null) {
        return null;
    }
    const record = payload as Record<string, unknown>;
    const candidate = record.contextToken ?? record.context_token;
    if (typeof candidate === 'string' && candidate.trim().length > 0) {
        return candidate.trim();
    }
    return null;
}

async function isRecoverableResponse(response: Response): Promise<boolean> {
    if (response.ok || response.status === 410) {
        return false;
    }
    if (response.status !== 419 && response.status !== 403 && response.status !== 401) {
        return false;
    }

    let code: string | null = null;
    const contentType = readResponseHeader(response.headers, 'content-type') ?? '';
    if (
        contentType.toLowerCase().includes('application/json') &&
        typeof response.clone === 'function'
    ) {
        try {
            const body: unknown = await response.clone().json();
            if (typeof body === 'object' && body !== null) {
                code = readCodeFromRecord(body as Record<string, unknown>);
            }
        } catch {
            code = null;
        }
    }

    return isRecoverableStatusAndCode(response.status, code);
}

export function useSessionRecovery(
    options: UseSessionRecoveryOptions,
): UseSessionRecoveryReturn {
    const tokenRef: Ref<string> = isRef(options.contextToken)
        ? options.contextToken
        : shallowRef(options.contextToken ?? '');
    const serverClockSkewMs = shallowRef(0);
    const recovering = shallowRef(false);
    const lastError = shallowRef<string | null>(null);
    const getNow = options.now ?? Date.now;
    const rawTimeoutMs = options.timeoutMs ?? DEFAULT_FETCH_TIMEOUT_MS;
    const shouldTimeout = Number.isFinite(rawTimeoutMs) && rawTimeoutMs > 0;

    let inFlightRecovery: Promise<boolean> | null = null;
    let activeAbort: AbortController | null = null;
    let activeCancel: (() => void) | null = null;
    let disposed = false;

    function updateClockSkew(headers: unknown): void {
        if (disposed) {
            return;
        }
        const raw = readResponseHeader(headers, SERVER_TIME_HEADER);
        const serverTimeMs = parseServerTimeHeader(raw);
        if (serverTimeMs !== null) {
            serverClockSkewMs.value = Math.round(serverTimeMs - getNow());
        }
    }

    function recover(): Promise<boolean> {
        if (disposed) {
            return Promise.resolve(false);
        }
        if (inFlightRecovery !== null) {
            return inFlightRecovery;
        }

        const endpoint = sanitizeSameOriginUrl(toValue(options.contextRefreshEndpoint));
        if (!endpoint) {
            return Promise.resolve(false);
        }

        const controller = new AbortController();
        activeAbort = controller;
        recovering.value = true;
        lastError.value = null;

        let settled = false;
        let timedOut = false;
        let timeoutId: ReturnType<typeof setTimeout> | null = null;

        const clearRefreshTimeout = (): void => {
            if (timeoutId !== null) {
                clearTimeout(timeoutId);
                timeoutId = null;
            }
        };

        const releaseSlot = (): void => {
            if (activeAbort === controller) {
                activeAbort = null;
                activeCancel = null;
                inFlightRecovery = null;
                if (!disposed) {
                    recovering.value = false;
                }
            }
        };

        const task = new Promise<boolean>((resolve) => {
            const settle = (ok: boolean): void => {
                if (settled) {
                    return;
                }
                settled = true;
                clearRefreshTimeout();
                releaseSlot();
                resolve(ok);
            };

            const fail = (error: unknown, message: string): void => {
                if (settled || disposed) {
                    settle(false);
                    return;
                }
                settled = true;
                clearRefreshTimeout();
                releaseSlot();
                lastError.value = message;
                try {
                    options.onRecoveryFailed?.(error);
                } finally {
                    resolve(false);
                }
            };

            activeCancel = (): void => {
                if (settled) {
                    return;
                }
                settled = true;
                clearRefreshTimeout();
                releaseSlot();
                controller.abort();
                resolve(false);
            };

            if (shouldTimeout) {
                timeoutId = setTimeout(() => {
                    timeoutId = null;
                    if (disposed || settled || activeAbort !== controller) {
                        return;
                    }
                    timedOut = true;
                    const timeoutError = createTimeoutError(rawTimeoutMs);
                    settled = true;
                    releaseSlot();
                    lastError.value = timeoutError.message;
                    controller.abort(timeoutError);
                    try {
                        options.onRecoveryFailed?.(timeoutError);
                    } finally {
                        resolve(false);
                    }
                }, rawTimeoutMs);
            }

            void (async (): Promise<void> => {
                try {
                    const response = await fetch(endpoint, {
                        method: 'POST',
                        headers: getFormHeaders(tokenRef.value),
                        credentials: 'same-origin',
                        signal: controller.signal,
                    });

                    if (disposed || timedOut || settled || controller.signal.aborted) {
                        settle(false);
                        return;
                    }

                    updateClockSkew(response.headers);

                    if (response.status !== 200) {
                        const err = new FormHttpError(
                            `Session refresh failed with status ${response.status}.`,
                            response.status,
                        );
                        fail(err, err.message);
                        return;
                    }

                    let payload: unknown;
                    try {
                        payload = await response.json();
                    } catch (parseErr) {
                        if (disposed || timedOut || settled || controller.signal.aborted) {
                            settle(false);
                            return;
                        }
                        fail(parseErr, 'Invalid session refresh response.');
                        return;
                    }

                    if (disposed || timedOut || settled || controller.signal.aborted) {
                        settle(false);
                        return;
                    }

                    const nextToken = extractContextToken(payload);
                    if (!nextToken) {
                        const err = new Error(
                            'Session refresh response did not include a context token.',
                        );
                        fail(err, err.message);
                        return;
                    }

                    settled = true;
                    clearRefreshTimeout();
                    releaseSlot();
                    tokenRef.value = nextToken;
                    try {
                        options.onRecovered?.(nextToken);
                    } finally {
                        resolve(true);
                    }
                } catch (err) {
                    if (
                        disposed ||
                        timedOut ||
                        settled ||
                        controller.signal.aborted ||
                        isAbortError(err)
                    ) {
                        settle(false);
                        return;
                    }
                    const message = err instanceof Error ? err.message : 'Session refresh failed.';
                    fail(err, message);
                } finally {
                    clearRefreshTimeout();
                    if (!settled) {
                        settle(false);
                    } else {
                        releaseSlot();
                    }
                }
            })();
        });

        inFlightRecovery = task;
        return task;
    }

    async function withRecovery<T>(fn: (contextToken: string) => Promise<T>): Promise<T> {
        const usedToken = tokenRef.value;
        const ensureFreshToken = async (): Promise<boolean> => {
            if (disposed) {
                return false;
            }
            // Reuse a token already rotated by another concurrent call without a redundant refresh POST.
            if (tokenRef.value !== '' && tokenRef.value !== usedToken) {
                return true;
            }
            const recovered = await recover();
            return recovered && !disposed;
        };

        let result: T;
        try {
            result = await fn(usedToken);
        } catch (error) {
            if (isAbortError(error) || !isRecoverableSessionError(error)) {
                throw error;
            }
            if (!(await ensureFreshToken())) {
                throw error;
            }
            // Strictly cap retries at 1 per failing call.
            return await fn(tokenRef.value);
        }

        if (typeof Response !== 'undefined' && result instanceof Response) {
            updateClockSkew(result.headers);
            if (await isRecoverableResponse(result)) {
                if (!(await ensureFreshToken())) {
                    return result;
                }
                // Strictly cap retries at 1 per failing call.
                const retryResult = await fn(tokenRef.value);
                if (retryResult instanceof Response) {
                    updateClockSkew(retryResult.headers);
                }
                return retryResult;
            }
        }

        return result;
    }

    function cancel(): void {
        if (activeCancel !== null) {
            const cancelActive = activeCancel;
            activeCancel = null;
            cancelActive();
        } else if (activeAbort !== null) {
            const controllerToAbort = activeAbort;
            activeAbort = null;
            inFlightRecovery = null;
            if (!disposed) {
                recovering.value = false;
            }
            controllerToAbort.abort();
        } else {
            inFlightRecovery = null;
            if (!disposed) {
                recovering.value = false;
            }
        }
    }

    function dispose(): void {
        if (disposed) {
            return;
        }
        disposed = true;
        cancel();
        recovering.value = false;
    }

    if (getCurrentScope()) {
        onScopeDispose(dispose);
    }

    return {
        contextToken: readonly(tokenRef),
        serverClockSkewMs: readonly(serverClockSkewMs),
        recovering: readonly(recovering),
        lastError: readonly(lastError),
        recover,
        withRecovery,
        isRecoverableError: isRecoverableSessionError,
        cancel,
        dispose,
    };
}
