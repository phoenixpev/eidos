import {
    getCurrentScope,
    onScopeDispose,
    readonly,
    shallowRef,
    toValue,
    watch,
    type MaybeRefOrGetter,
    type Ref,
} from 'vue';
import { FormHttpError, formFetch, isAbortError } from '../engine/http';
import { sanitizeSameOriginUrl } from '../engine/urlSafety';
import type {
    FieldVerificationChannel,
    FieldVerificationPreverified,
    FieldVerificationSchema,
    VerificationStatus,
} from '../types/access-and-safety';
import type { BotPayload } from '../types/bot-detection';

export type {
    FieldVerificationChannel,
    FieldVerificationPreverified,
    FieldVerificationSchema,
    VerificationStatus,
};

interface OtpCredentialRequestOptions extends CredentialRequestOptions {
    otp?: {
        transport: readonly string[];
    };
}

export interface UseFieldVerificationOptions {
    fieldPath: string;
    fieldLabel?: string;
    config: MaybeRefOrGetter<FieldVerificationSchema | null | undefined>;
    value: MaybeRefOrGetter<string | null | undefined>;
    contextToken?: MaybeRefOrGetter<string | null | undefined>;
    locale?: MaybeRefOrGetter<string | null | undefined>;
    getBotPayload?: (endpoint: 'otp_send') => Promise<BotPayload | null>;
    onTokenChange?: (fieldPath: string, token: string | null) => void;
    onSessionExpires?: (expiresAtMs: number) => void;
    fetchImpl?: typeof fetch;
    now?: () => number;
}

export interface UseFieldVerificationReturn {
    status: Readonly<Ref<VerificationStatus>>;
    verificationId: Readonly<Ref<string | null>>;
    targetHint: Readonly<Ref<string | null>>;
    expiresAt: Readonly<Ref<string | null>>;
    resendAvailableAt: Readonly<Ref<string | null>>;
    sendsRemaining: Readonly<Ref<number | null>>;
    cooldownSecondsRemaining: Readonly<Ref<number>>;
    attemptsRemaining: Readonly<Ref<number | null>>;
    alreadySubmitted: Readonly<Ref<boolean>>;
    verificationToken: Readonly<Ref<string | null>>;
    otpCode: Readonly<Ref<string>>;
    error: Readonly<Ref<string | null>>;
    errorCode: Readonly<Ref<string | null>>;
    liveAnnouncement: Readonly<Ref<string>>;
    send: () => Promise<void>;
    confirm: (code: string) => Promise<void>;
    reset: (options?: { announce?: string }) => void;
    startWebOtp: () => void;
    stopWebOtp: () => void;
    dispose: () => void;
}

function readRecord(value: unknown): Record<string, unknown> | null {
    return typeof value === 'object' && value !== null && !Array.isArray(value)
        ? (value as Record<string, unknown>)
        : null;
}

function normalizeForComparison(raw: string | null | undefined, channel: string): string {
    const trimmed = typeof raw === 'string' ? raw.trim() : '';
    return channel === 'email' ? trimmed.toLowerCase() : trimmed;
}

function extractOtpCodeFromCredential(credential: Credential | null): string | null {
    if (!credential || !('code' in credential)) {
        return null;
    }
    const raw: unknown = Reflect.get(credential, 'code');
    return typeof raw === 'string' && raw.trim().length > 0 ? raw.trim() : null;
}

export function formatResendCountdown(seconds: number): string {
    const clamped = Math.max(0, Math.floor(seconds));
    const minutes = Math.floor(clamped / 60);
    const secs = clamped % 60;
    return `${minutes}:${String(secs).padStart(2, '0')}`;
}

export function useFieldVerification(
    options: UseFieldVerificationOptions,
): UseFieldVerificationReturn {
    const getNow = options.now ?? Date.now;
    const fieldLabel = options.fieldLabel?.trim() || 'Field';

    const status = shallowRef<VerificationStatus>('unverified');
    const verificationId = shallowRef<string | null>(null);
    const targetHint = shallowRef<string | null>(null);
    const expiresAt = shallowRef<string | null>(null);
    const resendAvailableAt = shallowRef<string | null>(null);
    const sendsRemaining = shallowRef<number | null>(null);
    const cooldownSecondsRemaining = shallowRef(0);
    const attemptsRemaining = shallowRef<number | null>(null);
    const alreadySubmitted = shallowRef(false);
    const verificationToken = shallowRef<string | null>(null);
    const otpCode = shallowRef('');
    const error = shallowRef<string | null>(null);
    const errorCode = shallowRef<string | null>(null);
    const liveAnnouncement = shallowRef('');

    let verifiedNormalizedValue: string | null = null;
    let pendingNormalizedValue: string | null = null;
    let cooldownIntervalId: ReturnType<typeof setInterval> | null = null;
    let activeFetchAbort: AbortController | null = null;
    let webOtpAbort: AbortController | null = null;
    let disposed = false;

    function stopCooldownTimer(): void {
        if (cooldownIntervalId !== null) {
            clearInterval(cooldownIntervalId);
            cooldownIntervalId = null;
        }
    }

    function updateCooldown(): void {
        if (disposed) {
            stopCooldownTimer();
            return;
        }
        const raw = resendAvailableAt.value;
        if (!raw) {
            cooldownSecondsRemaining.value = 0;
            stopCooldownTimer();
            return;
        }
        const targetMs = Date.parse(raw);
        if (Number.isNaN(targetMs)) {
            cooldownSecondsRemaining.value = 0;
            stopCooldownTimer();
            return;
        }
        const seconds = Math.max(0, Math.ceil((targetMs - getNow()) / 1000));
        const wasCoolingDown = cooldownSecondsRemaining.value > 0;
        cooldownSecondsRemaining.value = seconds;
        if (seconds === 0) {
            stopCooldownTimer();
            // Announce only when resend becomes available, never every second.
            if (wasCoolingDown && (status.value === 'code_sent' || status.value === 'locked')) {
                liveAnnouncement.value = 'You can now request a new verification code.';
            }
        }
    }

    function startCooldown(untilIso: string | null, retryAfterSeconds?: number | null): void {
        let resolved = untilIso;
        if (!resolved && typeof retryAfterSeconds === 'number' && retryAfterSeconds > 0) {
            resolved = new Date(getNow() + retryAfterSeconds * 1000).toISOString();
        }
        resendAvailableAt.value = resolved;
        stopCooldownTimer();
        updateCooldown();
        if (cooldownSecondsRemaining.value > 0) {
            cooldownIntervalId = setInterval(updateCooldown, 1000);
        }
    }

    function stopWebOtp(): void {
        if (webOtpAbort) {
            webOtpAbort.abort();
            webOtpAbort = null;
        }
    }

    function startWebOtp(): void {
        const cfg = toValue(options.config);
        if (
            disposed ||
            !cfg ||
            cfg.channel !== 'sms' ||
            typeof navigator === 'undefined' ||
            !('credentials' in navigator) ||
            typeof navigator.credentials?.get !== 'function'
        ) {
            return;
        }

        stopWebOtp();
        const controller = new AbortController();
        webOtpAbort = controller;

        const requestOptions: OtpCredentialRequestOptions = {
            otp: { transport: ['sms'] },
            signal: controller.signal,
        };

        void navigator.credentials
            .get(requestOptions)
            .then((credential) => {
                if (disposed || controller.signal.aborted || status.value !== 'code_sent') {
                    return;
                }
                const code = extractOtpCodeFromCredential(credential);
                if (code) {
                    otpCode.value = code;
                    liveAnnouncement.value = 'Verification code autofilled.';
                    void confirm(code);
                }
            })
            .catch(() => {
                // WebOTP cancellation, unsupported environments, or permission denials are non-fatal.
            })
            .finally(() => {
                if (webOtpAbort === controller) {
                    webOtpAbort = null;
                }
            });
    }

    async function send(): Promise<void> {
        const cfg = toValue(options.config);
        if (disposed || !cfg) {
            return;
        }

        const endpoint = sanitizeSameOriginUrl(cfg.sendEndpoint);
        if (!endpoint) {
            status.value = 'error';
            errorCode.value = 'invalid_endpoint';
            error.value = 'Verification endpoint is missing or unsafe.';
            return;
        }

        const rawValue = toValue(options.value) ?? '';
        const normalizedTarget = normalizeForComparison(rawValue, cfg.channel);
        if (!normalizedTarget) {
            status.value = 'error';
            errorCode.value = 'validation_failed';
            error.value = `Please enter a valid ${fieldLabel.toLowerCase()} first.`;
            return;
        }

        activeFetchAbort?.abort();
        stopWebOtp();
        const controller = new AbortController();
        activeFetchAbort = controller;
        status.value = 'sending';
        error.value = null;
        errorCode.value = null;
        otpCode.value = '';
        alreadySubmitted.value = false;

        try {
            const contextToken = toValue(options.contextToken) ?? null;
            const botPayload = options.getBotPayload ? await options.getBotPayload('otp_send') : null;

            if (disposed || controller.signal.aborted) {
                return;
            }

            const body: Record<string, unknown> = {
                value: rawValue.trim(),
                ...(contextToken ? { contextToken } : {}),
                ...(botPayload ? { _fb_bot: botPayload } : {}),
            };

            let statusCode = 0;
            const parsed = await formFetch<unknown>(endpoint, {
                method: 'POST',
                contextToken,
                locale: toValue(options.locale) ?? null,
                body,
                signal: controller.signal,
                fetchImpl: options.fetchImpl,
                onSessionExpires: options.onSessionExpires,
                onResponse: (res) => {
                    statusCode = res.status;
                },
            });
            const record = readRecord(parsed);

            if (disposed || controller.signal.aborted) {
                return;
            }

            if (statusCode === 200 && record?.status === 'verified') {
                const token =
                    typeof record.verificationToken === 'string' ? record.verificationToken : null;
                verificationToken.value = token;
                verifiedNormalizedValue = normalizedTarget;
                pendingNormalizedValue = null;
                status.value = 'verified';
                liveAnnouncement.value = `${fieldLabel} verified.`;
                options.onTokenChange?.(options.fieldPath, token);
                return;
            }

            if (statusCode === 202 || record?.status === 'sent') {
                verificationId.value =
                    typeof record?.verificationId === 'string' ? record.verificationId : null;
                targetHint.value =
                    typeof record?.targetHint === 'string' ? record.targetHint : null;
                expiresAt.value =
                    typeof record?.expiresAt === 'string' ? record.expiresAt : null;
                sendsRemaining.value =
                    typeof record?.sendsRemaining === 'number' &&
                    Number.isFinite(record.sendsRemaining)
                        ? record.sendsRemaining
                        : null;
                attemptsRemaining.value = null;
                pendingNormalizedValue = normalizedTarget;
                const resendAt =
                    typeof record?.resendAvailableAt === 'string'
                        ? record.resendAvailableAt
                        : null;
                startCooldown(resendAt);
                status.value = 'code_sent';
                liveAnnouncement.value = targetHint.value
                    ? `We sent a code to ${targetHint.value}.`
                    : 'Verification code sent.';
                if (cfg.channel === 'sms') {
                    startWebOtp();
                }
                return;
            }

            const rawCode = typeof record?.code === 'string' ? record.code : null;
            const rawMessage =
                typeof record?.message === 'string' && record.message.trim().length > 0
                    ? record.message
                    : `Unable to send verification code (status ${statusCode}).`;

            status.value = 'error';
            errorCode.value = rawCode;
            error.value = rawMessage;
        } catch (err) {
            if (isAbortError(err) || disposed || controller.signal.aborted) {
                return;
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
                          : `Unable to send verification code (status ${err.status}).`;

                if (err.status === 429) {
                    const retryAfter =
                        typeof details?.retryAfter === 'number' && Number.isFinite(details.retryAfter)
                            ? details.retryAfter
                            : err.retryAfterMs !== undefined
                              ? Math.ceil(err.retryAfterMs / 1000)
                              : null;
                    const resendAt =
                        typeof details?.resendAvailableAt === 'string'
                            ? details.resendAvailableAt
                            : null;
                    startCooldown(resendAt, retryAfter);
                }

                status.value = 'error';
                errorCode.value = rawCode;
                error.value = rawMessage;
                return;
            }
            status.value = 'error';
            errorCode.value = 'network_error';
            error.value = 'Unable to send verification code. Please try again.';
        } finally {
            if (activeFetchAbort === controller) {
                activeFetchAbort = null;
            }
        }
    }

    async function confirm(code: string): Promise<void> {
        const cfg = toValue(options.config);
        if (disposed || !cfg) {
            return;
        }

        const endpoint = sanitizeSameOriginUrl(cfg.confirmEndpoint);
        if (!endpoint) {
            status.value = 'error';
            errorCode.value = 'invalid_endpoint';
            error.value = 'Verification confirmation endpoint is missing or unsafe.';
            return;
        }

        const trimmedCode = code.trim();
        otpCode.value = trimmedCode;
        if (!trimmedCode || !verificationId.value) {
            error.value = 'Please enter the verification code.';
            errorCode.value = 'verification_invalid';
            return;
        }

        activeFetchAbort?.abort();
        const controller = new AbortController();
        activeFetchAbort = controller;
        status.value = 'confirming';
        error.value = null;
        errorCode.value = null;

        try {
            const contextToken = toValue(options.contextToken) ?? null;
            const rawTarget = toValue(options.value);
            const trimmedTarget = typeof rawTarget === 'string' ? rawTarget.trim() : '';
            const body: Record<string, unknown> = {
                verificationId: verificationId.value,
                code: trimmedCode,
                ...(trimmedTarget.length > 0 ? { value: trimmedTarget } : {}),
                ...(contextToken ? { contextToken } : {}),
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
                return;
            }

            if (record?.status === 'verified') {
                const token =
                    typeof record.verificationToken === 'string' ? record.verificationToken : null;
                verificationToken.value = token;
                verifiedNormalizedValue = normalizeForComparison(
                    toValue(options.value),
                    cfg.channel,
                );
                pendingNormalizedValue = null;
                alreadySubmitted.value = record.alreadySubmitted === true;
                stopWebOtp();
                stopCooldownTimer();
                status.value = 'verified';
                liveAnnouncement.value = alreadySubmitted.value
                    ? `${fieldLabel} verified. You have already submitted this form.`
                    : `${fieldLabel} verified.`;
                options.onTokenChange?.(options.fieldPath, token);
                return;
            }

            const rawCode = typeof record?.code === 'string' ? record.code : null;
            const rawMessage =
                typeof record?.message === 'string' && record.message.trim().length > 0
                    ? record.message
                    : 'The verification code is incorrect.';
            errorCode.value = rawCode;
            error.value = rawMessage;
            status.value = 'code_sent';
        } catch (err) {
            if (isAbortError(err) || disposed || controller.signal.aborted) {
                return;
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
                          : 'The verification code is incorrect.';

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

                if (err.status === 423 || details?.reason === 'attempts_exhausted') {
                    stopWebOtp();
                    status.value = 'locked';
                    return;
                }

                status.value = 'code_sent';
                return;
            }
            status.value = 'code_sent';
            errorCode.value = 'network_error';
            error.value = 'Unable to confirm code. Please try again.';
        } finally {
            if (activeFetchAbort === controller) {
                activeFetchAbort = null;
            }
        }
    }

    function reset(resetOptions: { announce?: string } = {}): void {
        activeFetchAbort?.abort();
        activeFetchAbort = null;
        stopWebOtp();
        stopCooldownTimer();

        const hadToken = verificationToken.value !== null;
        verificationId.value = null;
        targetHint.value = null;
        expiresAt.value = null;
        resendAvailableAt.value = null;
        cooldownSecondsRemaining.value = 0;
        attemptsRemaining.value = null;
        alreadySubmitted.value = false;
        verificationToken.value = null;
        verifiedNormalizedValue = null;
        pendingNormalizedValue = null;
        otpCode.value = '';
        error.value = null;
        errorCode.value = null;
        status.value = 'unverified';
        if (resetOptions.announce !== undefined) {
            liveAnnouncement.value = resetOptions.announce;
        }
        if (hadToken) {
            options.onTokenChange?.(options.fieldPath, null);
        }
    }

    function dispose(): void {
        if (disposed) {
            return;
        }
        disposed = true;
        activeFetchAbort?.abort();
        activeFetchAbort = null;
        stopWebOtp();
        stopCooldownTimer();
    }

    // Initialize from preverified schema token when matching the initial value.
    watch(
        () => toValue(options.config)?.preverified ?? null,
        (preverified) => {
            const cfg = toValue(options.config);
            if (!preverified || !cfg || status.value === 'verified') {
                return;
            }
            const currentNorm = normalizeForComparison(toValue(options.value), cfg.channel);
            const preNorm = normalizeForComparison(preverified.value, cfg.channel);
            if (currentNorm && currentNorm === preNorm && preverified.token) {
                verificationToken.value = preverified.token;
                verifiedNormalizedValue = preNorm;
                status.value = 'verified';
                options.onTokenChange?.(options.fieldPath, preverified.token);
            }
        },
        { immediate: true },
    );

    // Invalidate verified/pending state when the user edits the field away from the target value.
    watch(
        () => toValue(options.value),
        (nextValue) => {
            const cfg = toValue(options.config);
            if (!cfg) {
                return;
            }
            const nextNorm = normalizeForComparison(nextValue, cfg.channel);
            if (status.value === 'verified' && verifiedNormalizedValue !== null) {
                if (nextNorm !== verifiedNormalizedValue) {
                    reset({ announce: `${fieldLabel} changed — please verify again.` });
                }
                return;
            }
            if (
                (status.value === 'code_sent' || status.value === 'locked') &&
                pendingNormalizedValue !== null &&
                nextNorm !== pendingNormalizedValue
            ) {
                reset({ announce: `${fieldLabel} changed — please verify again.` });
            }
        },
    );

    if (getCurrentScope()) {
        onScopeDispose(dispose);
    }

    return {
        status: readonly(status),
        verificationId: readonly(verificationId),
        targetHint: readonly(targetHint),
        expiresAt: readonly(expiresAt),
        resendAvailableAt: readonly(resendAvailableAt),
        sendsRemaining: readonly(sendsRemaining),
        cooldownSecondsRemaining: readonly(cooldownSecondsRemaining),
        attemptsRemaining: readonly(attemptsRemaining),
        alreadySubmitted: readonly(alreadySubmitted),
        verificationToken: readonly(verificationToken),
        otpCode: readonly(otpCode),
        error: readonly(error),
        errorCode: readonly(errorCode),
        liveAnnouncement: readonly(liveAnnouncement),
        send,
        confirm,
        reset,
        startWebOtp,
        stopWebOtp,
        dispose,
    };
}
