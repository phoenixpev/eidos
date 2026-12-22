import {
    getCurrentScope,
    isRef,
    onScopeDispose,
    readonly,
    shallowRef,
    toValue,
    watch,
    type MaybeRefOrGetter,
    type Ref,
} from 'vue';
import {
    CONTEXT_TOKEN_HEADER,
    DEFAULT_FETCH_TIMEOUT_MS,
    FormHttpError,
    SERVER_TIME_HEADER,
    SESSION_EXPIRES_HEADER,
    getFormHeaders,
    isAbortError,
    readResponseHeader,
    readSessionExpiresHeader,
    parseSessionExpiresHeader,
} from '../engine/http';
import { sanitizeSameOriginUrl } from '../engine/urlSafety';
import type { FormSessionSchema, SessionRecoveryBannerKind } from '../types/access-and-safety';

export { CONTEXT_TOKEN_HEADER, SERVER_TIME_HEADER, SESSION_EXPIRES_HEADER };

export const RECOVERABLE_ERROR_CODES = [
    'invalid_context_token',
    'context_token_expired',
] as const;

export const NON_RETRYABLE_ERROR_CODES = [
    'preview_token_read_only',
    'guest_link_consumed',
    'context_user_mismatch',
] as const;

const RECOVERABLE_CODE_SET: ReadonlySet<string> = new Set(RECOVERABLE_ERROR_CODES);
const NON_RETRYABLE_CODE_SET: ReadonlySet<string> = new Set(NON_RETRYABLE_ERROR_CODES);

const NUMERIC_TIMESTAMP_RE = /^\d+(?:\.\d+)?$/;
const ISO_8601_DATE_RE =
    /^\d{4}-\d{2}-\d{2}(?:[T\s]\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?(?:Z|[+-]\d{2}:?\d{2})?)?$/i;
const UNIX_SECONDS_UPPER_BOUND = 1e11;
const MAX_DATE_MS = 8_640_000_000_000_000;
const ACTIVITY_THROTTLE_MS = 5_000;
const IDLE_TICK_MS = 1_000;
const POPUP_POLL_MS = 400;

export interface UseSessionRecoveryOptions {
    contextRefreshEndpoint: MaybeRefOrGetter<string | null | undefined>;
    contextToken?: Ref<string> | string;
    formId?: MaybeRefOrGetter<string | null | undefined>;
    session?: MaybeRefOrGetter<FormSessionSchema | null | undefined>;
    onRecovered?: (token: string) => void;
    onRecoveryFailed?: (error: unknown) => void;
    onAuthMismatch?: () => void;
    onIdleExpired?: () => void;
    onRedirect?: (url: string) => void;
    now?: () => number;
    timeoutMs?: number;
}

export interface UseSessionRecoveryReturn {
    contextToken: Readonly<Ref<string>>;
    serverClockSkewMs: Readonly<Ref<number>>;
    sessionExpiresAtMs: Readonly<Ref<number | null>>;
    recovering: Readonly<Ref<boolean>>;
    lastError: Readonly<Ref<string | null>>;
    reauthOpen: Readonly<Ref<boolean>>;
    popupBlocked: Readonly<Ref<boolean>>;
    resubmitConfirm: Readonly<Ref<boolean>>;
    authMismatch: Readonly<Ref<boolean>>;
    bannerKind: Readonly<Ref<SessionRecoveryBannerKind | null>>;
    idleWarningOpen: Readonly<Ref<boolean>>;
    idleSecondsRemaining: Readonly<Ref<number>>;
    keepalivePending: Readonly<Ref<boolean>>;
    recover: () => Promise<boolean>;
    withRecovery: <T>(fn: (contextToken: string) => Promise<T>) => Promise<T>;
    isRecoverableError: (error: unknown) => boolean;
    recordSessionExpires: (expiresAtMs: number | null) => void;
    refreshCsrf: () => Promise<string | null>;
    keepAlive: () => Promise<boolean>;
    recordActivity: (options?: { broadcast?: boolean; atMs?: number }) => void;
    startReauth: () => Promise<boolean>;
    completeReauth: (payload?: { authHash?: string | null; csrfToken?: string | null }) => void;
    cancelReauth: () => void;
    dismissResubmit: () => void;
    dismissBanner: () => void;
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

function extractAuthHash(payload: unknown): string | null {
    if (typeof payload !== 'object' || payload === null) {
        return null;
    }
    const record = payload as Record<string, unknown>;
    const candidate = record.authHash ?? record.auth_hash;
    return typeof candidate === 'string' && candidate.trim().length > 0 ? candidate.trim() : null;
}

function extractCsrfToken(payload: unknown): string | null {
    if (typeof payload !== 'object' || payload === null) {
        return null;
    }
    const record = payload as Record<string, unknown>;
    const candidate = record.csrfToken ?? record.csrf_token;
    return typeof candidate === 'string' && candidate.trim().length > 0 ? candidate.trim() : null;
}

function applyCsrfMetaToken(csrfToken: string): void {
    if (typeof document === 'undefined' || !csrfToken) {
        return;
    }
    const meta = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]');
    if (meta) {
        meta.content = csrfToken;
    }
}

function isAuthMismatchError(error: unknown): boolean {
    if (isAbortError(error)) {
        return false;
    }
    const { code } = extractErrorStatusAndCode(error);
    return code === 'context_user_mismatch';
}

function isUnauthorizedError(error: unknown): boolean {
    if (isAbortError(error)) {
        return false;
    }
    const { status } = extractErrorStatusAndCode(error);
    return status === 401;
}

function buildActivityChannelName(formId: string): string {
    return `eidos:fb:activity:${formId}`;
}

export function useSessionRecovery(
    options: UseSessionRecoveryOptions,
): UseSessionRecoveryReturn {
    const tokenRef: Ref<string> = isRef(options.contextToken)
        ? options.contextToken
        : shallowRef(options.contextToken ?? '');
    const serverClockSkewMs = shallowRef(0);
    const sessionExpiresAtMs = shallowRef<number | null>(null);
    const recovering = shallowRef(false);
    const lastError = shallowRef<string | null>(null);
    const reauthOpen = shallowRef(false);
    const popupBlocked = shallowRef(false);
    const resubmitConfirm = shallowRef(false);
    const authMismatch = shallowRef(false);
    const bannerKind = shallowRef<SessionRecoveryBannerKind | null>(null);
    const idleWarningOpen = shallowRef(false);
    const idleSecondsRemaining = shallowRef(0);
    const keepalivePending = shallowRef(false);

    const getNow = options.now ?? Date.now;
    const rawTimeoutMs = options.timeoutMs ?? DEFAULT_FETCH_TIMEOUT_MS;
    const shouldTimeout = Number.isFinite(rawTimeoutMs) && rawTimeoutMs > 0;

    let initialAuthHash: string | null = nonEmptyString(toValue(options.session)?.authHash);
    let inFlightRecovery: Promise<boolean> | null = null;
    let activeAbort: AbortController | null = null;
    let activeCancel: (() => void) | null = null;
    let keepaliveAbort: AbortController | null = null;
    let csrfAbort: AbortController | null = null;
    let popupRef: Window | null = null;
    let popupPollId: ReturnType<typeof setInterval> | null = null;
    let messageListenerAttached = false;
    let resolveReauthPromise: ((ok: boolean) => void) | null = null;

    let lastActivityMs = getNow();
    let lastBroadcastMs = 0;
    let idleIntervalId: ReturnType<typeof setInterval> | null = null;
    let activityListenersAttached = false;
    let activityChannel: BroadcastChannel | null = null;
    let activityChannelFormId: string | null = null;
    let disposed = false;

    function recordSessionExpires(expiresAtMs: number | null): void {
        if (disposed) {
            return;
        }
        if (expiresAtMs !== null && Number.isFinite(expiresAtMs) && expiresAtMs > 0) {
            sessionExpiresAtMs.value = Math.round(expiresAtMs);
        }
    }

    function updateClockSkew(headers: unknown): void {
        if (disposed) {
            return;
        }
        const raw = readResponseHeader(headers, SERVER_TIME_HEADER);
        const serverTimeMs = parseServerTimeHeader(raw);
        if (serverTimeMs !== null) {
            serverClockSkewMs.value = Math.round(serverTimeMs - getNow());
        }
        const expiresAtMs = readSessionExpiresHeader(headers);
        if (expiresAtMs !== null) {
            sessionExpiresAtMs.value = expiresAtMs;
        }
    }

    function stopIdleTimer(): void {
        if (idleIntervalId !== null) {
            clearInterval(idleIntervalId);
            idleIntervalId = null;
        }
    }

    function detachActivityListeners(): void {
        if (!activityListenersAttached || typeof window === 'undefined') {
            return;
        }
        window.removeEventListener('pointerdown', handleUserActivity);
        window.removeEventListener('keydown', handleUserActivity);
        window.removeEventListener('input', handleUserActivity);
        window.removeEventListener('focus', handleUserActivity);
        activityListenersAttached = false;
    }

    function closeActivityChannel(): void {
        if (activityChannel !== null) {
            activityChannel.onmessage = null;
            activityChannel.close();
            activityChannel = null;
            activityChannelFormId = null;
        }
    }

    function cleanupPopup(): void {
        if (popupPollId !== null) {
            clearInterval(popupPollId);
            popupPollId = null;
        }
        if (messageListenerAttached && typeof window !== 'undefined') {
            window.removeEventListener('message', handleReauthMessage);
            messageListenerAttached = false;
        }
        popupRef = null;
    }

    function triggerAuthMismatch(): void {
        if (disposed) {
            return;
        }
        authMismatch.value = true;
        bannerKind.value = 'mismatch';
        reauthOpen.value = false;
        resubmitConfirm.value = false;
        idleWarningOpen.value = false;
        stopIdleTimer();
        cleanupPopup();
        if (resolveReauthPromise) {
            const finish = resolveReauthPromise;
            resolveReauthPromise = null;
            finish(false);
        }
        options.onAuthMismatch?.();
    }

    function checkAuthHash(nextHash: string | null): boolean {
        if (!nextHash) {
            return true;
        }
        if (!initialAuthHash) {
            initialAuthHash = nextHash;
            return true;
        }
        if (nextHash !== initialAuthHash) {
            triggerAuthMismatch();
            return false;
        }
        return true;
    }

    function evaluateIdleTick(): void {
        if (disposed || authMismatch.value) {
            stopIdleTimer();
            return;
        }
        const session = toValue(options.session);
        const timeoutSeconds = session?.idleTimeoutSeconds ?? 0;
        if (!Number.isFinite(timeoutSeconds) || timeoutSeconds <= 0) {
            idleWarningOpen.value = false;
            idleSecondsRemaining.value = 0;
            stopIdleTimer();
            return;
        }

        const timeoutMs = timeoutSeconds * 1000;
        const rawWarnSeconds = session?.idleWarningSeconds;
        const warnMs =
            typeof rawWarnSeconds === 'number' && Number.isFinite(rawWarnSeconds) && rawWarnSeconds > 0
                ? Math.min(timeoutMs, rawWarnSeconds * 1000)
                : Math.min(120_000, timeoutMs / 2);

        const elapsedMs = Math.max(0, getNow() - lastActivityMs);
        const remainingMs = timeoutMs - elapsedMs;

        if (remainingMs <= 0) {
            idleWarningOpen.value = false;
            idleSecondsRemaining.value = 0;
            bannerKind.value = 'expired';
            stopIdleTimer();
            options.onIdleExpired?.();
            return;
        }

        if (remainingMs <= warnMs) {
            idleWarningOpen.value = true;
            idleSecondsRemaining.value = Math.max(1, Math.ceil(remainingMs / 1000));
        } else if (idleWarningOpen.value) {
            idleWarningOpen.value = false;
            idleSecondsRemaining.value = 0;
        }
    }

    function recordActivity(activityOptions: { broadcast?: boolean; atMs?: number } = {}): void {
        if (disposed) {
            return;
        }
        const nextAt =
            typeof activityOptions.atMs === 'number' && Number.isFinite(activityOptions.atMs)
                ? Math.min(getNow(), activityOptions.atMs)
                : getNow();
        if (nextAt > lastActivityMs) {
            lastActivityMs = nextAt;
        } else if (activityOptions.atMs === undefined) {
            lastActivityMs = getNow();
        }
        if (idleWarningOpen.value && activityOptions.broadcast !== false) {
            evaluateIdleTick();
        }
        if (
            activityOptions.broadcast !== false &&
            activityChannel !== null &&
            getNow() - lastBroadcastMs >= ACTIVITY_THROTTLE_MS
        ) {
            lastBroadcastMs = getNow();
            try {
                activityChannel.postMessage({
                    type: 'fb_activity',
                    formId: activityChannelFormId,
                    at: lastActivityMs,
                });
            } catch {
                // Ignore closed or unsupported BroadcastChannel errors.
            }
        }
    }

    function handleUserActivity(): void {
        if (disposed || idleWarningOpen.value) {
            return;
        }
        const now = getNow();
        if (now - lastActivityMs < ACTIVITY_THROTTLE_MS) {
            return;
        }
        recordActivity({ broadcast: true, atMs: now });
    }

    function syncActivityChannel(): void {
        if (typeof window === 'undefined' || typeof BroadcastChannel === 'undefined') {
            return;
        }
        const session = toValue(options.session);
        const timeoutSeconds = session?.idleTimeoutSeconds ?? 0;
        const formId = nonEmptyString(toValue(options.formId));
        if (!formId || !Number.isFinite(timeoutSeconds) || timeoutSeconds <= 0) {
            closeActivityChannel();
            return;
        }
        if (activityChannel !== null && activityChannelFormId === formId) {
            return;
        }
        closeActivityChannel();
        try {
            const channel = new BroadcastChannel(buildActivityChannelName(formId));
            channel.onmessage = (event: MessageEvent<unknown>) => {
                if (disposed || typeof event.data !== 'object' || event.data === null) {
                    return;
                }
                const data = event.data as Record<string, unknown>;
                if (data.type === 'fb_activity' && typeof data.at === 'number') {
                    recordActivity({ broadcast: false, atMs: data.at });
                    evaluateIdleTick();
                }
            };
            activityChannel = channel;
            activityChannelFormId = formId;
        } catch {
            activityChannel = null;
            activityChannelFormId = null;
        }
    }

    function syncIdleMonitoring(): void {
        if (disposed || typeof window === 'undefined') {
            return;
        }
        const session = toValue(options.session);
        const timeoutSeconds = session?.idleTimeoutSeconds ?? 0;
        if (!session || !Number.isFinite(timeoutSeconds) || timeoutSeconds <= 0) {
            stopIdleTimer();
            detachActivityListeners();
            closeActivityChannel();
            idleWarningOpen.value = false;
            idleSecondsRemaining.value = 0;
            return;
        }

        if (!activityListenersAttached) {
            window.addEventListener('pointerdown', handleUserActivity, { passive: true });
            window.addEventListener('keydown', handleUserActivity, { passive: true });
            window.addEventListener('input', handleUserActivity, { passive: true });
            window.addEventListener('focus', handleUserActivity, { passive: true });
            activityListenersAttached = true;
        }
        syncActivityChannel();
        lastActivityMs = getNow();
        if (idleIntervalId === null) {
            idleIntervalId = setInterval(evaluateIdleTick, IDLE_TICK_MS);
        }
        evaluateIdleTick();
    }

    async function refreshCsrf(): Promise<string | null> {
        if (disposed) {
            return null;
        }
        const endpoint = sanitizeSameOriginUrl(toValue(options.session)?.csrfEndpoint ?? null);
        if (!endpoint) {
            return null;
        }
        csrfAbort?.abort();
        const controller = new AbortController();
        csrfAbort = controller;
        try {
            const response = await fetch(endpoint, {
                method: 'GET',
                headers: getFormHeaders(tokenRef.value),
                credentials: 'same-origin',
                signal: controller.signal,
            });
            if (disposed || controller.signal.aborted) {
                return null;
            }
            updateClockSkew(response.headers);
            if (!response.ok) {
                return null;
            }
            const payload: unknown = await response.json().catch(() => null);
            if (!checkAuthHash(extractAuthHash(payload))) {
                return null;
            }
            const csrfToken = extractCsrfToken(payload);
            if (csrfToken) {
                applyCsrfMetaToken(csrfToken);
            }
            return csrfToken;
        } catch {
            return null;
        } finally {
            if (csrfAbort === controller) {
                csrfAbort = null;
            }
        }
    }

    async function keepAlive(): Promise<boolean> {
        if (disposed) {
            return false;
        }
        lastActivityMs = getNow();
        lastBroadcastMs = lastActivityMs;
        if (activityChannel !== null) {
            try {
                activityChannel.postMessage({
                    type: 'fb_activity',
                    formId: activityChannelFormId,
                    at: lastActivityMs,
                });
            } catch {
                // Ignore closed channel errors.
            }
        }

        const endpoint = sanitizeSameOriginUrl(toValue(options.session)?.keepaliveEndpoint ?? null);
        if (!endpoint) {
            idleWarningOpen.value = false;
            idleSecondsRemaining.value = 0;
            return true;
        }

        keepaliveAbort?.abort();
        const controller = new AbortController();
        keepaliveAbort = controller;
        keepalivePending.value = true;
        try {
            const response = await fetch(endpoint, {
                method: 'POST',
                headers: getFormHeaders(tokenRef.value),
                credentials: 'same-origin',
                signal: controller.signal,
            });
            if (disposed || controller.signal.aborted) {
                return false;
            }
            updateClockSkew(response.headers);
            if (response.status === 401) {
                bannerKind.value = 'expired';
                return false;
            }
            const payload: unknown = await response.json().catch(() => null);
            if (!checkAuthHash(extractAuthHash(payload))) {
                return false;
            }
            if (response.ok) {
                idleWarningOpen.value = false;
                idleSecondsRemaining.value = 0;
                if (bannerKind.value === 'expired') {
                    bannerKind.value = null;
                }
                return true;
            }
            bannerKind.value = 'error';
            return false;
        } catch (err) {
            if (isAbortError(err) || disposed) {
                return false;
            }
            bannerKind.value = 'error';
            return false;
        } finally {
            if (keepaliveAbort === controller) {
                keepaliveAbort = null;
                if (!disposed) {
                    keepalivePending.value = false;
                }
            }
        }
    }

    function completeReauth(
        payload: { authHash?: string | null; csrfToken?: string | null } = {},
    ): void {
        if (disposed) {
            return;
        }
        cleanupPopup();
        popupBlocked.value = false;
        if (payload.authHash && !checkAuthHash(payload.authHash)) {
            return;
        }
        if (payload.csrfToken) {
            applyCsrfMetaToken(payload.csrfToken);
        } else if (toValue(options.session)?.csrfEndpoint) {
            void refreshCsrf();
        }
        bannerKind.value = bannerKind.value === 'expired' || bannerKind.value === 'popup-blocked'
            ? null
            : bannerKind.value;
        resubmitConfirm.value = true;
        reauthOpen.value = true;
        recordActivity({ broadcast: true });
        if (resolveReauthPromise) {
            const finish = resolveReauthPromise;
            resolveReauthPromise = null;
            finish(true);
        }
    }

    function cancelReauth(): void {
        cleanupPopup();
        reauthOpen.value = false;
        popupBlocked.value = false;
        resubmitConfirm.value = false;
        if (resolveReauthPromise) {
            const finish = resolveReauthPromise;
            resolveReauthPromise = null;
            finish(false);
        }
    }

    function dismissResubmit(): void {
        resubmitConfirm.value = false;
        reauthOpen.value = false;
    }

    function dismissBanner(): void {
        bannerKind.value = null;
    }

    function handleReauthMessage(event: MessageEvent<unknown>): void {
        if (disposed) {
            return;
        }
        const session = toValue(options.session);
        const expectedOrigin =
            nonEmptyString(session?.reauthCompleteOrigin) ??
            (typeof window !== 'undefined' ? window.location.origin : null);
        if (!expectedOrigin || event.origin !== expectedOrigin) {
            return;
        }
        if (popupRef !== null && event.source !== popupRef) {
            return;
        }
        if (typeof event.data !== 'object' || event.data === null) {
            return;
        }
        const data = event.data as Record<string, unknown>;
        if (data.type !== 'fb_reauth_complete') {
            return;
        }
        const nextHash = extractAuthHash(data);
        const nextCsrf = extractCsrfToken(data);
        completeReauth({ authHash: nextHash, csrfToken: nextCsrf });
    }

    function startReauth(): Promise<boolean> {
        if (disposed || authMismatch.value) {
            return Promise.resolve(false);
        }
        const session = toValue(options.session);
        const mode = session?.reauthMode ?? 'none';

        if (mode === 'none') {
            bannerKind.value = 'expired';
            return Promise.resolve(false);
        }

        if (mode === 'redirect') {
            const target = sanitizeSameOriginUrl(session?.reauthStartUrl ?? null);
            bannerKind.value = 'expired';
            if (target) {
                if (options.onRedirect) {
                    options.onRedirect(target);
                } else if (typeof window !== 'undefined') {
                    window.location.assign(target);
                }
            }
            return Promise.resolve(false);
        }

        if (mode === 'modal') {
            popupBlocked.value = false;
            resubmitConfirm.value = false;
            reauthOpen.value = true;
            return new Promise<boolean>((resolve) => {
                resolveReauthPromise = resolve;
            });
        }

        // Popup mode with automatic modal fallback when blocked.
        const startUrl = sanitizeSameOriginUrl(session?.reauthStartUrl ?? null);
        if (!startUrl || typeof window === 'undefined') {
            popupBlocked.value = true;
            bannerKind.value = 'popup-blocked';
            resubmitConfirm.value = false;
            reauthOpen.value = true;
            return Promise.resolve(false);
        }

        cleanupPopup();
        const opened = window.open(startUrl, 'fb_reauth', 'popup,width=520,height=640');
        if (!opened) {
            popupBlocked.value = true;
            bannerKind.value = 'popup-blocked';
            resubmitConfirm.value = false;
            reauthOpen.value = true;
            return new Promise<boolean>((resolve) => {
                resolveReauthPromise = resolve;
            });
        }

        popupRef = opened;
        popupBlocked.value = false;
        window.addEventListener('message', handleReauthMessage);
        messageListenerAttached = true;

        return new Promise<boolean>((resolve) => {
            resolveReauthPromise = resolve;
            popupPollId = setInterval(() => {
                if (disposed || !popupRef || popupRef.closed) {
                    cleanupPopup();
                    if (resolveReauthPromise) {
                        const finish = resolveReauthPromise;
                        resolveReauthPromise = null;
                        finish(false);
                    }
                }
            }, POPUP_POLL_MS);
        });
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

                    if (!checkAuthHash(extractAuthHash(payload))) {
                        const err = new FormHttpError(
                            'Authenticated user changed.',
                            409,
                            'context_user_mismatch',
                            payload,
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
            if (isAuthMismatchError(error)) {
                triggerAuthMismatch();
                throw error;
            }
            if (isUnauthorizedError(error) && toValue(options.session)?.reauthMode && toValue(options.session)?.reauthMode !== 'none') {
                const reauthed = await startReauth();
                if (reauthed && !disposed && !authMismatch.value) {
                    return await fn(tokenRef.value);
                }
                throw error;
            }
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
            if (result.status === 401 && toValue(options.session)?.reauthMode && toValue(options.session)?.reauthMode !== 'none') {
                const reauthed = await startReauth();
                if (reauthed && !disposed && !authMismatch.value) {
                    const retryResult = await fn(tokenRef.value);
                    if (retryResult instanceof Response) {
                        updateClockSkew(retryResult.headers);
                    }
                    return retryResult;
                }
                return result;
            }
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
        keepaliveAbort?.abort();
        keepaliveAbort = null;
        csrfAbort?.abort();
        csrfAbort = null;
        stopIdleTimer();
        detachActivityListeners();
        closeActivityChannel();
        cleanupPopup();
        if (resolveReauthPromise) {
            const finish = resolveReauthPromise;
            resolveReauthPromise = null;
            finish(false);
        }
        recovering.value = false;
        keepalivePending.value = false;
    }

    watch(
        () => toValue(options.session)?.expiresAt ?? null,
        (nextExpires) => {
            if (nextExpires) {
                const parsed = parseSessionExpiresHeader(nextExpires);
                if (parsed !== null) {
                    sessionExpiresAtMs.value = parsed;
                }
            }
        },
        { immediate: true },
    );

    watch(
        () => toValue(options.session)?.authHash ?? null,
        (nextHash) => {
            const normalized = nonEmptyString(nextHash);
            if (normalized && !initialAuthHash) {
                initialAuthHash = normalized;
            }
        },
        { immediate: true },
    );

    watch(
        () =>
            [
                toValue(options.session)?.idleTimeoutSeconds ?? 0,
                toValue(options.session)?.idleWarningSeconds ?? 0,
                toValue(options.formId) ?? '',
            ] as const,
        () => {
            syncIdleMonitoring();
        },
        { immediate: true },
    );

    if (getCurrentScope()) {
        onScopeDispose(dispose);
    }

    return {
        contextToken: readonly(tokenRef),
        serverClockSkewMs: readonly(serverClockSkewMs),
        sessionExpiresAtMs: readonly(sessionExpiresAtMs),
        recovering: readonly(recovering),
        lastError: readonly(lastError),
        reauthOpen: readonly(reauthOpen),
        popupBlocked: readonly(popupBlocked),
        resubmitConfirm: readonly(resubmitConfirm),
        authMismatch: readonly(authMismatch),
        bannerKind: readonly(bannerKind),
        idleWarningOpen: readonly(idleWarningOpen),
        idleSecondsRemaining: readonly(idleSecondsRemaining),
        keepalivePending: readonly(keepalivePending),
        recover,
        withRecovery,
        isRecoverableError: isRecoverableSessionError,
        recordSessionExpires,
        refreshCsrf,
        keepAlive,
        recordActivity,
        startReauth,
        completeReauth,
        cancelReauth,
        dismissResubmit,
        dismissBanner,
        cancel,
        dispose,
    };
}
