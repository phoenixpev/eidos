import { router } from '@inertiajs/vue3';
import {
    computed,
    getCurrentScope,
    onScopeDispose,
    readonly,
    shallowRef,
    toValue,
    watch,
    type ComputedRef,
    type MaybeRefOrGetter,
    type Ref,
} from 'vue';
import { getCsrfHeaders, isAbortError } from '../engine/http';
import { sanitizeSameOriginUrl } from '../engine/urlSafety';
import {
    FORM_BUILDER_HEADER,
    FORM_CONTEXT_HEADER,
    type BotPayload,
} from './useBotDetection';

export type FormAccessGateState = 'locked' | 'denied';
export type FormAccessGateName = 'password' | 'invitation' | (string & {});

export interface FormAccessSchema {
    state: FormAccessGateState;
    gate: FormAccessGateName;
    reason: string | null;
    title: string;
    message: string;
    unlockEndpoint?: string | null;
    lockedUntil?: string | null;
    invitationResendEndpoint?: string | null;
}

export interface UnlockResult {
    granted: boolean;
    reload?: boolean;
    schema?: Record<string, unknown>;
    csrfToken?: string;
    attemptsRemaining?: number | null;
    lockedUntil?: string | null;
    retryAfterSeconds?: number | null;
    errorCode?: string | null;
    message?: string | null;
}

export interface ResendInvitationResult {
    accepted: boolean;
    message: string;
    errorCode?: string | null;
    retryAfterSeconds?: number | null;
}

export interface UseFormAccessOptions {
    contextToken?: MaybeRefOrGetter<string | null | undefined>;
    getBotPayload?: (endpoint: 'access_unlock' | 'invitation_resend') => Promise<BotPayload | null>;
    onReload?: () => void;
    onSchemaUnlocked?: (schema: Record<string, unknown>, csrfToken?: string) => void;
    fetchImpl?: typeof fetch;
    now?: () => number;
}

export interface UseFormAccessReturn {
    state: ComputedRef<FormAccessGateState>;
    gate: ComputedRef<FormAccessGateName>;
    reason: ComputedRef<string | null>;
    title: ComputedRef<string>;
    message: ComputedRef<string>;
    unlockEndpoint: ComputedRef<string | null>;
    invitationResendEndpoint: ComputedRef<string | null>;
    attemptsRemaining: Readonly<Ref<number | null>>;
    lockedUntil: Readonly<Ref<string | null>>;
    isLockedOut: Readonly<Ref<boolean>>;
    pending: Readonly<Ref<boolean>>;
    resendPending: Readonly<Ref<boolean>>;
    resendAccepted: Readonly<Ref<boolean>>;
    resendMessage: Readonly<Ref<string | null>>;
    error: Readonly<Ref<string | null>>;
    errorCode: Readonly<Ref<string | null>>;
    lockoutAnnouncement: Readonly<Ref<string>>;
    unlock: (password: string) => Promise<UnlockResult>;
    resendInvitation: (email: string) => Promise<ResendInvitationResult>;
    resetError: () => void;
    dispose: () => void;
}

const INVITATION_RESEND_CONFIRMATION =
    "If that address is on the invitation list, we've sent a new link.";
const MINUTE_INTERVAL_MS = 60_000;

function readRecord(value: unknown): Record<string, unknown> | null {
    return typeof value === 'object' && value !== null && !Array.isArray(value)
        ? (value as Record<string, unknown>)
        : null;
}

function parseRetryAfterSeconds(response: Response, details: Record<string, unknown> | null): number | null {
    const rawDetail = details?.retryAfter;
    if (typeof rawDetail === 'number' && Number.isFinite(rawDetail) && rawDetail >= 0) {
        return Math.ceil(rawDetail);
    }

    const header = response.headers.get('retry-after');
    if (typeof header === 'string' && header.trim().length > 0) {
        const trimmed = header.trim();
        if (/^\d+$/.test(trimmed)) {
            return Number(trimmed);
        }
        const parsedMs = Date.parse(trimmed);
        if (!Number.isNaN(parsedMs)) {
            return Math.max(0, Math.ceil((parsedMs - Date.now()) / 1000));
        }
    }
    return null;
}

function formatLockoutAnnouncement(minutesRemaining: number): string {
    const clamped = Math.max(1, Math.ceil(minutesRemaining));
    return clamped === 1
        ? 'Too many attempts. Try again in 1 minute.'
        : `Too many attempts. Try again in ${clamped} minutes.`;
}

export function useFormAccess(
    accessSource: MaybeRefOrGetter<FormAccessSchema>,
    options: UseFormAccessOptions = {},
): UseFormAccessReturn {
    const getNow = options.now ?? Date.now;
    const doFetch: typeof fetch = options.fetchImpl ?? fetch;

    const attemptsRemaining = shallowRef<number | null>(null);
    const lockedUntil = shallowRef<string | null>(null);
    const isLockedOut = shallowRef(false);
    const pending = shallowRef(false);
    const resendPending = shallowRef(false);
    const resendAccepted = shallowRef(false);
    const resendMessage = shallowRef<string | null>(null);
    const error = shallowRef<string | null>(null);
    const errorCode = shallowRef<string | null>(null);
    const lockoutAnnouncement = shallowRef('');

    const accessRef = computed<FormAccessSchema>(() => toValue(accessSource));
    const state = computed<FormAccessGateState>(() => accessRef.value.state);
    const gate = computed<FormAccessGateName>(() => accessRef.value.gate);
    const reason = computed<string | null>(() => accessRef.value.reason ?? null);
    const title = computed<string>(() => accessRef.value.title);
    const message = computed<string>(() => accessRef.value.message);
    const unlockEndpoint = computed<string | null>(() =>
        sanitizeSameOriginUrl(accessRef.value.unlockEndpoint ?? null),
    );
    const invitationResendEndpoint = computed<string | null>(() =>
        sanitizeSameOriginUrl(accessRef.value.invitationResendEndpoint ?? null),
    );

    let lockoutIntervalId: ReturnType<typeof setInterval> | null = null;
    let activeAbort: AbortController | null = null;
    let resendAbort: AbortController | null = null;
    let disposed = false;

    function stopLockoutTimer(): void {
        if (lockoutIntervalId !== null) {
            clearInterval(lockoutIntervalId);
            lockoutIntervalId = null;
        }
    }

    function updateLockoutTick(): void {
        if (disposed) {
            stopLockoutTimer();
            return;
        }
        const rawUntil = lockedUntil.value;
        if (!rawUntil) {
            isLockedOut.value = false;
            stopLockoutTimer();
            return;
        }
        const targetMs = Date.parse(rawUntil);
        if (Number.isNaN(targetMs)) {
            isLockedOut.value = false;
            stopLockoutTimer();
            return;
        }
        const remainingMs = targetMs - getNow();
        if (remainingMs <= 0) {
            isLockedOut.value = false;
            lockedUntil.value = null;
            lockoutAnnouncement.value = 'You can try again now.';
            error.value = null;
            errorCode.value = null;
            stopLockoutTimer();
            return;
        }
        isLockedOut.value = true;
        const announcement = formatLockoutAnnouncement(remainingMs / 60_000);
        lockoutAnnouncement.value = announcement;
        if (errorCode.value === 'rate_limited') {
            error.value = announcement;
        }
    }

    function applyLockout(untilIso: string | null, retryAfterSeconds: number | null): void {
        let resolvedUntil = untilIso;
        if (!resolvedUntil && retryAfterSeconds !== null && retryAfterSeconds > 0) {
            resolvedUntil = new Date(getNow() + retryAfterSeconds * 1000).toISOString();
        }
        if (!resolvedUntil) {
            return;
        }
        lockedUntil.value = resolvedUntil;
        errorCode.value = 'rate_limited';
        updateLockoutTick();
        stopLockoutTimer();
        if (isLockedOut.value) {
            lockoutIntervalId = setInterval(updateLockoutTick, MINUTE_INTERVAL_MS);
        }
    }

    function buildHeaders(contextToken: string | null): Record<string, string> {
        return {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            [FORM_BUILDER_HEADER]: '1',
            ...getCsrfHeaders(),
            ...(contextToken ? { [FORM_CONTEXT_HEADER]: contextToken } : {}),
        };
    }

    async function unlock(password: string): Promise<UnlockResult> {
        if (disposed) {
            return { granted: false, message: 'Access gate is no longer active.' };
        }
        const endpoint = unlockEndpoint.value;
        if (!endpoint) {
            const msg = 'Unlock endpoint is missing or unsafe.';
            error.value = msg;
            errorCode.value = 'invalid_endpoint';
            return { granted: false, errorCode: 'invalid_endpoint', message: msg };
        }

        activeAbort?.abort();
        const controller = new AbortController();
        activeAbort = controller;
        pending.value = true;
        error.value = null;
        errorCode.value = null;

        try {
            const contextToken = toValue(options.contextToken) ?? null;
            const botPayload = options.getBotPayload
                ? await options.getBotPayload('access_unlock')
                : null;

            if (disposed || controller.signal.aborted) {
                return { granted: false };
            }

            const body: Record<string, unknown> = {
                password,
                ...(contextToken ? { contextToken } : {}),
                ...(botPayload ? { _fb_bot: botPayload } : {}),
            };

            const response = await doFetch(endpoint, {
                method: 'POST',
                headers: buildHeaders(contextToken),
                credentials: 'same-origin',
                body: JSON.stringify(body),
                signal: controller.signal,
            });

            const parsed: unknown = await response.json().catch(() => null);
            const record = readRecord(parsed);
            const details = readRecord(record?.details);

            if (disposed || controller.signal.aborted) {
                return { granted: false };
            }

            if (response.ok && record?.granted === true) {
                stopLockoutTimer();
                isLockedOut.value = false;
                lockedUntil.value = null;
                attemptsRemaining.value = null;
                lockoutAnnouncement.value = '';
                error.value = null;
                errorCode.value = null;

                const schemaPayload = readRecord(record.schema) ?? undefined;
                const csrfToken =
                    typeof record.csrfToken === 'string' ? record.csrfToken : undefined;
                const shouldReload = record.reload !== false && !schemaPayload;

                if (schemaPayload && options.onSchemaUnlocked) {
                    options.onSchemaUnlocked(schemaPayload, csrfToken);
                } else if (shouldReload) {
                    if (options.onReload) {
                        options.onReload();
                    } else if (typeof router?.reload === 'function') {
                        router.reload();
                    }
                }

                return {
                    granted: true,
                    reload: shouldReload,
                    schema: schemaPayload,
                    csrfToken,
                };
            }

            const rawCode = typeof record?.code === 'string' ? record.code : null;
            const rawMessage =
                typeof record?.message === 'string' && record.message.trim().length > 0
                    ? record.message
                    : `Unable to unlock form (status ${response.status}).`;

            if (response.status === 429) {
                const retryAfterSeconds = parseRetryAfterSeconds(response, details);
                const untilIso =
                    typeof details?.lockedUntil === 'string' ? details.lockedUntil : null;
                applyLockout(untilIso, retryAfterSeconds);
                if (!error.value) {
                    error.value = rawMessage;
                }
                return {
                    granted: false,
                    errorCode: rawCode ?? 'rate_limited',
                    message: error.value,
                    lockedUntil: lockedUntil.value,
                    retryAfterSeconds,
                };
            }

            const remaining =
                typeof details?.attemptsRemaining === 'number' &&
                Number.isFinite(details.attemptsRemaining)
                    ? details.attemptsRemaining
                    : null;
            if (remaining !== null) {
                attemptsRemaining.value = remaining;
            }
            errorCode.value = rawCode;
            error.value = rawMessage;

            return {
                granted: false,
                errorCode: rawCode,
                message: rawMessage,
                attemptsRemaining: remaining,
            };
        } catch (err) {
            if (isAbortError(err) || disposed) {
                return { granted: false };
            }
            const msg = 'Unable to reach the server. Please try again.';
            error.value = msg;
            errorCode.value = 'network_error';
            return { granted: false, errorCode: 'network_error', message: msg };
        } finally {
            if (activeAbort === controller) {
                activeAbort = null;
                if (!disposed) {
                    pending.value = false;
                }
            }
        }
    }

    async function resendInvitation(email: string): Promise<ResendInvitationResult> {
        if (disposed) {
            return { accepted: false, message: 'Access gate is no longer active.' };
        }
        const endpoint = invitationResendEndpoint.value;
        if (!endpoint) {
            const msg = 'Invitation resend endpoint is missing or unsafe.';
            error.value = msg;
            errorCode.value = 'invalid_endpoint';
            return { accepted: false, errorCode: 'invalid_endpoint', message: msg };
        }

        resendAbort?.abort();
        const controller = new AbortController();
        resendAbort = controller;
        resendPending.value = true;
        resendAccepted.value = false;
        resendMessage.value = null;
        error.value = null;
        errorCode.value = null;

        try {
            const contextToken = toValue(options.contextToken) ?? null;
            const botPayload = options.getBotPayload
                ? await options.getBotPayload('invitation_resend')
                : null;

            if (disposed || controller.signal.aborted) {
                return { accepted: false, message: '' };
            }

            const body: Record<string, unknown> = {
                email: email.trim(),
                ...(contextToken ? { contextToken } : {}),
                ...(botPayload ? { _fb_bot: botPayload } : {}),
            };

            const response = await doFetch(endpoint, {
                method: 'POST',
                headers: buildHeaders(contextToken),
                credentials: 'same-origin',
                body: JSON.stringify(body),
                signal: controller.signal,
            });

            if (disposed || controller.signal.aborted) {
                return { accepted: false, message: '' };
            }

            // Enumeration-safe 202 response always renders identical confirmation copy.
            if (response.status === 202) {
                resendAccepted.value = true;
                resendMessage.value = INVITATION_RESEND_CONFIRMATION;
                return {
                    accepted: true,
                    message: INVITATION_RESEND_CONFIRMATION,
                };
            }

            const parsed: unknown = await response.json().catch(() => null);
            const record = readRecord(parsed);
            const details = readRecord(record?.details);
            const rawCode = typeof record?.code === 'string' ? record.code : null;
            const rawMessage =
                typeof record?.message === 'string' && record.message.trim().length > 0
                    ? record.message
                    : 'Unable to send a new invitation link. Please try again.';
            const retryAfterSeconds =
                response.status === 429 ? parseRetryAfterSeconds(response, details) : null;

            errorCode.value = rawCode;
            error.value = rawMessage;
            return {
                accepted: false,
                errorCode: rawCode,
                message: rawMessage,
                retryAfterSeconds,
            };
        } catch (err) {
            if (isAbortError(err) || disposed) {
                return { accepted: false, message: '' };
            }
            const msg = 'Unable to reach the server. Please try again.';
            error.value = msg;
            errorCode.value = 'network_error';
            return { accepted: false, errorCode: 'network_error', message: msg };
        } finally {
            if (resendAbort === controller) {
                resendAbort = null;
                if (!disposed) {
                    resendPending.value = false;
                }
            }
        }
    }

    function resetError(): void {
        error.value = null;
        errorCode.value = null;
    }

    function dispose(): void {
        if (disposed) {
            return;
        }
        disposed = true;
        stopLockoutTimer();
        activeAbort?.abort();
        activeAbort = null;
        resendAbort?.abort();
        resendAbort = null;
    }

    watch(
        () => accessRef.value.lockedUntil ?? null,
        (nextUntil) => {
            if (nextUntil) {
                applyLockout(nextUntil, null);
            } else {
                stopLockoutTimer();
                isLockedOut.value = false;
                lockedUntil.value = null;
            }
        },
        { immediate: true },
    );

    if (getCurrentScope()) {
        onScopeDispose(dispose);
    }

    return {
        state,
        gate,
        reason,
        title,
        message,
        unlockEndpoint,
        invitationResendEndpoint,
        attemptsRemaining: readonly(attemptsRemaining),
        lockedUntil: readonly(lockedUntil),
        isLockedOut: readonly(isLockedOut),
        pending: readonly(pending),
        resendPending: readonly(resendPending),
        resendAccepted: readonly(resendAccepted),
        resendMessage: readonly(resendMessage),
        error: readonly(error),
        errorCode: readonly(errorCode),
        lockoutAnnouncement: readonly(lockoutAnnouncement),
        unlock,
        resendInvitation,
        resetError,
        dispose,
    };
}
