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
import { FormHttpError, formFetch, isAbortError } from '../engine/http';
import { sanitizeSameOriginUrl } from '../engine/urlSafety';
import type {
    FormAccessGateName,
    FormAccessGateState,
    FormAccessSchema,
    ResendInvitationResult,
    UnlockResult,
} from '../types/access-and-safety';
import type { BotErrorDetails, BotFormErrorCode, BotPayload } from '../types/bot-detection';
import { isBotFormErrorCode } from './useBotDetection';

export type {
    FormAccessGateName,
    FormAccessGateState,
    FormAccessSchema,
    ResendInvitationResult,
    UnlockResult,
};

export interface UseFormAccessOptions {
    contextToken?: MaybeRefOrGetter<string | null | undefined>;
    locale?: MaybeRefOrGetter<string | null | undefined>;
    getBotPayload?: (endpoint: 'access_unlock' | 'invitation_resend') => Promise<BotPayload | null>;
    onBotError?: (
        code: BotFormErrorCode,
        details?: BotErrorDetails,
    ) => Promise<'retry' | 'challenge' | 'fail'>;
    onReload?: () => void;
    onSchemaUnlocked?: (schema: Record<string, unknown>, csrfToken?: string) => void;
    onSessionExpires?: (expiresAtMs: number) => void;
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

function parseRetryAfterSeconds(
    retryAfterMs: number | undefined,
    details: Record<string, unknown> | null,
): number | null {
    const rawDetail = details?.retryAfter;
    if (typeof rawDetail === 'number' && Number.isFinite(rawDetail) && rawDetail >= 0) {
        return Math.ceil(rawDetail);
    }

    if (typeof retryAfterMs === 'number' && Number.isFinite(retryAfterMs) && retryAfterMs >= 0) {
        return Math.ceil(retryAfterMs / 1000);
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

    async function unlock(password: string, retriedBot = false): Promise<UnlockResult> {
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

            const parsed = await formFetch<unknown>(endpoint, {
                method: 'POST',
                contextToken,
                locale: toValue(options.locale) ?? null,
                body,
                signal: controller.signal,
                fetchImpl: options.fetchImpl,
                onSessionExpires: options.onSessionExpires,
            });
            const record = readRecord(parsed);

            if (disposed || controller.signal.aborted) {
                return { granted: false };
            }

            if (record?.granted === true) {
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
                const accessGrant =
                    typeof record.accessGrant === 'string' ? record.accessGrant : undefined;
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
                    ...(accessGrant !== undefined ? { accessGrant } : {}),
                };
            }

            const rawCode = typeof record?.code === 'string' ? record.code : null;
            const rawMessage =
                typeof record?.message === 'string' && record.message.trim().length > 0
                    ? record.message
                    : 'Unable to unlock form.';
            errorCode.value = rawCode;
            error.value = rawMessage;
            return {
                granted: false,
                errorCode: rawCode,
                message: rawMessage,
            };
        } catch (err) {
            if (isAbortError(err) || disposed || controller.signal.aborted) {
                return { granted: false };
            }
            if (err instanceof FormHttpError) {
                const record = readRecord(err.payload);
                const details = readRecord(record?.details);
                const rawCode = err.code ?? (typeof record?.code === 'string' ? record.code : null);
                const rawMessage =
                    typeof record?.message === 'string' && record.message.trim().length > 0
                        ? record.message
                        : err.message.trim().length > 0
                          ? err.message
                          : `Unable to unlock form (status ${err.status}).`;

                if (isBotFormErrorCode(rawCode) && options.onBotError) {
                    const outcome = await options.onBotError(rawCode, {
                        reason: typeof details?.reason === 'string' ? details.reason : undefined,
                        message: rawMessage,
                    });
                    if (outcome === 'retry' && !retriedBot && !disposed && !controller.signal.aborted) {
                        if (activeAbort === controller) {
                            activeAbort = null;
                        }
                        return await unlock(password, true);
                    }
                }

                if (err.status === 429) {
                    const retryAfterSeconds = parseRetryAfterSeconds(err.retryAfterMs, details);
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

    async function resendInvitation(
        email: string,
        retriedBot = false,
    ): Promise<ResendInvitationResult> {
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

            let status = 0;
            const parsed = await formFetch<unknown>(endpoint, {
                method: 'POST',
                contextToken,
                locale: toValue(options.locale) ?? null,
                body,
                signal: controller.signal,
                fetchImpl: options.fetchImpl,
                onSessionExpires: options.onSessionExpires,
                onResponse: (res) => {
                    status = res.status;
                },
            });

            if (disposed || controller.signal.aborted) {
                return { accepted: false, message: '' };
            }

            // Enumeration-safe 202 response always renders identical confirmation copy.
            if (status === 202) {
                resendAccepted.value = true;
                resendMessage.value = INVITATION_RESEND_CONFIRMATION;
                return {
                    accepted: true,
                    message: INVITATION_RESEND_CONFIRMATION,
                };
            }

            const record = readRecord(parsed);
            const rawCode = typeof record?.code === 'string' ? record.code : null;
            const rawMessage =
                typeof record?.message === 'string' && record.message.trim().length > 0
                    ? record.message
                    : 'Unable to send a new invitation link. Please try again.';
            errorCode.value = rawCode;
            error.value = rawMessage;
            return {
                accepted: false,
                errorCode: rawCode,
                message: rawMessage,
            };
        } catch (err) {
            if (isAbortError(err) || disposed || controller.signal.aborted) {
                return { accepted: false, message: '' };
            }
            if (err instanceof FormHttpError) {
                const record = readRecord(err.payload);
                const details = readRecord(record?.details);
                const rawCode = err.code ?? (typeof record?.code === 'string' ? record.code : null);
                const rawMessage =
                    typeof record?.message === 'string' && record.message.trim().length > 0
                        ? record.message
                        : err.message.trim().length > 0
                          ? err.message
                          : 'Unable to send a new invitation link. Please try again.';

                if (isBotFormErrorCode(rawCode) && options.onBotError) {
                    const outcome = await options.onBotError(rawCode, {
                        reason: typeof details?.reason === 'string' ? details.reason : undefined,
                        message: rawMessage,
                    });
                    if (outcome === 'retry' && !retriedBot && !disposed && !controller.signal.aborted) {
                        if (resendAbort === controller) {
                            resendAbort = null;
                        }
                        return await resendInvitation(email, true);
                    }
                }

                const retryAfterSeconds =
                    err.status === 429 ? parseRetryAfterSeconds(err.retryAfterMs, details) : null;
                errorCode.value = rawCode;
                error.value = rawMessage;
                return {
                    accepted: false,
                    errorCode: rawCode,
                    message: rawMessage,
                    retryAfterSeconds,
                };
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
