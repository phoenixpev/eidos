import {
    getCurrentScope,
    onScopeDispose,
    shallowRef,
    toValue,
    type MaybeRefOrGetter,
    type Ref,
} from 'vue';
import { FormHttpError, formFetch, isAbortError } from '../engine/http';
import { sanitizeSameOriginUrl } from '../engine/urlSafety';
import type { SigningSessionProps } from '../types/signing';

export interface UseSigningSessionOptions {
    signUrl?: string;
    declineUrl?: string;
    fetchImpl?: typeof fetch;
    onSigned?: () => void;
    onDeclined?: () => void;
}

export interface UseSigningSessionReturn {
    processing: Readonly<Ref<boolean>>;
    error: Readonly<Ref<string | null>>;
    fieldErrors: Readonly<Ref<Record<string, string[]>>>;
    envelopeChanged: Readonly<Ref<boolean>>;
    expired: Readonly<Ref<boolean>>;
    sign: (values: Record<string, unknown>, consent?: boolean) => Promise<boolean>;
    decline: (reason: string) => Promise<boolean>;
    clearError: () => void;
}

function extractContextToken(props: SigningSessionProps): string | null {
    if (typeof props.contextToken === 'string' && props.contextToken.length > 0) {
        return props.contextToken;
    }
    const signerForm = props.signerForm;
    if (signerForm && typeof signerForm === 'object' && 'contextToken' in signerForm) {
        const candidate = (signerForm as { contextToken?: unknown }).contextToken;
        if (typeof candidate === 'string' && candidate.length > 0) {
            return candidate;
        }
    }
    return null;
}

function extractFieldErrors(payload: unknown): Record<string, string[]> {
    if (!payload || typeof payload !== 'object') {
        return {};
    }
    const root = payload as Record<string, unknown>;
    const raw =
        root.details &&
        typeof root.details === 'object' &&
        (root.details as Record<string, unknown>).errors &&
        typeof (root.details as Record<string, unknown>).errors === 'object'
            ? ((root.details as Record<string, unknown>).errors as Record<string, unknown>)
            : root.errors && typeof root.errors === 'object'
              ? (root.errors as Record<string, unknown>)
              : null;
    if (!raw) {
        return {};
    }
    const out: Record<string, string[]> = {};
    for (const [key, value] of Object.entries(raw)) {
        if (Array.isArray(value)) {
            const messages = value.filter((item): item is string => typeof item === 'string');
            if (messages.length > 0) {
                out[key] = messages;
            }
        } else if (typeof value === 'string') {
            out[key] = [value];
        }
    }
    return out;
}

export function useSigningSession(
    propsSource: MaybeRefOrGetter<SigningSessionProps>,
    options: UseSigningSessionOptions = {},
): UseSigningSessionReturn {
    const processing = shallowRef(false);
    const error = shallowRef<string | null>(null);
    const fieldErrors = shallowRef<Record<string, string[]>>({});
    const envelopeChanged = shallowRef(false);
    const expired = shallowRef(false);

    let activeAbort: AbortController | null = null;
    let disposed = false;

    function resolveBaseUrl(overrideUrl: string | undefined, explicitProp: string | null | undefined, suffix: string): string | null {
        if (overrideUrl) {
            return sanitizeSameOriginUrl(overrideUrl);
        }
        if (explicitProp) {
            return sanitizeSameOriginUrl(explicitProp);
        }
        if (typeof window !== 'undefined' && window.location) {
            return sanitizeSameOriginUrl(`${window.location.pathname.replace(/\/+$/, '')}${suffix}`);
        }
        return null;
    }

    function handleFailure(cause: unknown, fallback: string): void {
        if (cause instanceof FormHttpError) {
            if (cause.status === 409 || cause.code === 'envelope_changed') {
                envelopeChanged.value = true;
                error.value = 'This document changed or was withdrawn by the sender.';
                return;
            }
            if (cause.status === 410 || cause.code === 'envelope_expired') {
                expired.value = true;
                error.value = 'This signing request has expired.';
                return;
            }
            if (cause.status === 422) {
                fieldErrors.value = extractFieldErrors(cause.payload);
                error.value = cause.message || fallback;
                return;
            }
            error.value = cause.message || fallback;
            return;
        }
        error.value = cause instanceof Error ? cause.message : fallback;
    }

    async function sign(values: Record<string, unknown>, consent: boolean = true): Promise<boolean> {
        const props = toValue(propsSource);
        const url = resolveBaseUrl(options.signUrl, props.signUrl, '');
        if (!url) {
            error.value = 'Signing endpoint URL is unavailable.';
            return false;
        }
        if (!consent) {
            error.value = 'You must confirm the consent statement before signing.';
            return false;
        }

        if (activeAbort) {
            activeAbort.abort();
        }
        const controller = new AbortController();
        activeAbort = controller;

        processing.value = true;
        error.value = null;
        fieldErrors.value = {};
        envelopeChanged.value = false;
        expired.value = false;

        const contextToken = extractContextToken(props);

        try {
            await formFetch(url, {
                method: 'POST',
                contextToken,
                body: {
                    contextToken,
                    values,
                    consent: true,
                },
                signal: controller.signal,
                fetchImpl: options.fetchImpl,
            });
            if (disposed || controller.signal.aborted) {
                return false;
            }
            options.onSigned?.();
            return true;
        } catch (cause) {
            if (disposed || isAbortError(cause)) {
                return false;
            }
            handleFailure(cause, 'Unable to submit your signature.');
            return false;
        } finally {
            if (activeAbort === controller) {
                activeAbort = null;
                if (!disposed) {
                    processing.value = false;
                }
            }
        }
    }

    async function decline(reason: string): Promise<boolean> {
        const props = toValue(propsSource);
        const url = resolveBaseUrl(options.declineUrl, props.declineUrl, '/decline');
        if (!url) {
            error.value = 'Decline endpoint URL is unavailable.';
            return false;
        }
        if (props.declineReasonRequired && reason.trim().length === 0) {
            error.value = 'Please provide a reason for declining.';
            return false;
        }

        if (activeAbort) {
            activeAbort.abort();
        }
        const controller = new AbortController();
        activeAbort = controller;

        processing.value = true;
        error.value = null;
        fieldErrors.value = {};

        const contextToken = extractContextToken(props);

        try {
            await formFetch(url, {
                method: 'POST',
                contextToken,
                body: {
                    contextToken,
                    reason: reason.trim(),
                },
                signal: controller.signal,
                fetchImpl: options.fetchImpl,
            });
            if (disposed || controller.signal.aborted) {
                return false;
            }
            options.onDeclined?.();
            return true;
        } catch (cause) {
            if (disposed || isAbortError(cause)) {
                return false;
            }
            handleFailure(cause, 'Unable to decline this signing request.');
            return false;
        } finally {
            if (activeAbort === controller) {
                activeAbort = null;
                if (!disposed) {
                    processing.value = false;
                }
            }
        }
    }

    function clearError(): void {
        error.value = null;
        fieldErrors.value = {};
    }

    if (getCurrentScope()) {
        onScopeDispose(() => {
            disposed = true;
            if (activeAbort) {
                activeAbort.abort();
                activeAbort = null;
            }
        });
    }

    return {
        processing,
        error,
        fieldErrors,
        envelopeChanged,
        expired,
        sign,
        decline,
        clearError,
    };
}
