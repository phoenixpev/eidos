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
import {
    getBlockBuilderKeys,
    getBlockDefinitions,
    isBlockBuilderNode,
    isPlainObject,
} from '../engine/path';
import { sanitizeSameOriginUrl } from '../engine/urlSafety';
import { REPEATER_COMPONENTS } from '../registry/constants';
import type { BotPayload, BotProtectionMode } from '../types/bot-detection';
import type {
    GuestResumeConfig,
    GuestResumeIssuePayload,
    GuestResumeIssueResponse,
    GuestResumeResendPayload,
    GuestResumeResendResponse,
    GuestResumeStatus,
} from '../types/resume';
import type { SchemaNode } from '../types/schema';
import { stripExcludedPaths } from './internal/stripExcludedPaths';

export const RESUME_SESSION_SUPERSEDED_CODE = 'resume_session_superseded' as const;
export const DEFAULT_RESUME_ENDPOINT = 'resume-links' as const;
export const DEFAULT_RESUME_RESEND_ENDPOINT = 'resume-links/resend' as const;

const RELATIVE_ENDPOINT_RE = /^[A-Za-z0-9][A-Za-z0-9._\-/]*$/;
const SIMPLE_EMAIL_RE = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

export interface UseGuestResumeOptions {
    config?: MaybeRefOrGetter<GuestResumeConfig | null | undefined>;
    formKey?: MaybeRefOrGetter<string | null | undefined>;
    endpoint?: MaybeRefOrGetter<string | null | undefined>;
    resendEndpoint?: MaybeRefOrGetter<string | null | undefined>;
    contextToken?: MaybeRefOrGetter<string | null | undefined>;
    locale?: MaybeRefOrGetter<string | null | undefined>;
    getValues?: () => Record<string, unknown>;
    getActiveStep?: () => string | null;
    excludePaths?: MaybeRefOrGetter<readonly string[] | null | undefined>;
    schemaNodes?: MaybeRefOrGetter<readonly SchemaNode[] | null | undefined>;
    returnUrl?: MaybeRefOrGetter<string | null | undefined>;
    botClearance?: MaybeRefOrGetter<string | null | undefined>;
    getBotMode?: () => BotProtectionMode;
    getBotPayload?: () => Promise<BotPayload | null>;
    getBotClearance?: () => Promise<string | null>;
    fetchImpl?: typeof fetch;
    onSessionExpires?: (expiresAtMs: number) => void;
    onSent?: (response: GuestResumeIssueResponse) => void;
    onSuperseded?: () => void;
}

export interface GuestResumeSendOptions {
    reminderConsent?: boolean;
    values?: Record<string, unknown>;
    lastActiveStep?: string | null;
    returnUrl?: string | null;
    timezone?: string | null;
    botClearance?: string | null;
    botPayload?: BotPayload | Record<string, unknown> | null;
}

export interface GuestResumeResendOptions {
    botClearance?: string | null;
    botPayload?: BotPayload | Record<string, unknown> | null;
}

export interface UseGuestResumeReturn {
    status: Readonly<Ref<GuestResumeStatus>>;
    maskedEmail: Readonly<Ref<string | null>>;
    expiresAt: Readonly<Ref<string | null>>;
    superseded: Readonly<Ref<boolean>>;
    errorMessage: Readonly<Ref<string | null>>;
    errorCode: Readonly<Ref<string | null>>;
    responseMessage: Readonly<Ref<string | null>>;
    resumeUrl: Readonly<Ref<string | null>>;
    isBound: ComputedRef<boolean>;
    open: Readonly<Ref<boolean>>;
    openDialog: () => void;
    closeDialog: () => void;
    send: (
        email?: string,
        sendOptions?: GuestResumeSendOptions,
    ) => Promise<GuestResumeIssueResponse | null>;
    resend: (
        email: string,
        resendOptions?: GuestResumeResendOptions,
    ) => Promise<GuestResumeResendResponse | null>;
    reset: (resetOptions?: { clearBound?: boolean }) => void;
    markSuperseded: (message?: string) => void;
    dispose: () => void;
}

export function getBrowserTimezone(): string | null {
    try {
        const tz = Intl.DateTimeFormat().resolvedOptions().timeZone;
        return typeof tz === 'string' && tz.trim().length > 0 ? tz.trim() : null;
    } catch {
        return null;
    }
}

function resolveEndpointUrl(raw: string | null | undefined): string | null {
    if (typeof raw !== 'string') {
        return null;
    }
    const trimmed = raw.trim();
    if (trimmed.length === 0) {
        return null;
    }
    if (trimmed.startsWith('/') || /^https?:\/\//i.test(trimmed)) {
        return sanitizeSameOriginUrl(trimmed);
    }
    if (
        RELATIVE_ENDPOINT_RE.test(trimmed) &&
        !trimmed.includes('..') &&
        !trimmed.includes('//')
    ) {
        return trimmed;
    }
    return null;
}

function getDefaultReturnUrl(): string {
    if (typeof window === 'undefined' || !window.location) {
        return '/';
    }
    const candidate = `${window.location.pathname ?? '/'}${window.location.search ?? ''}`;
    return sanitizeSameOriginUrl(candidate) ?? '/';
}

function normalizeRelativeSegment(path: string, name: string): string {
    if (path.startsWith('$.')) {
        return path.slice(2);
    }
    return path || name;
}

function collectDraftExcludedPaths(nodes: readonly SchemaNode[]): string[] {
    const excluded: string[] = [];

    const walk = (list: readonly SchemaNode[], prefix: string): void => {
        for (const node of list) {
            if (node.nodeType === 'field') {
                if (
                    node.excludeFromDrafts === true ||
                    node.component === 'password' ||
                    Boolean(node.masked)
                ) {
                    const rel = normalizeRelativeSegment(node.path, node.name);
                    excluded.push(prefix ? `${prefix}.${rel}` : rel);
                }
            } else if (node.nodeType === 'container') {
                if (REPEATER_COMPONENTS.has(node.component)) {
                    const rel = normalizeRelativeSegment(node.path, node.name);
                    const containerPath = prefix ? `${prefix}.${rel}` : rel;
                    walk(node.children, `${containerPath}.*`);
                } else if (isBlockBuilderNode(node)) {
                    const rel = normalizeRelativeSegment(node.path, node.name);
                    const containerPath = prefix ? `${prefix}.${rel}` : rel;
                    const { dataKey } = getBlockBuilderKeys(node);
                    for (const block of getBlockDefinitions(node)) {
                        walk(block.children, `${containerPath}.*.${dataKey}`);
                    }
                } else {
                    walk(node.children, prefix);
                }
            }
        }
    };

    walk(nodes, '');
    return excluded;
}

function extractValidationErrorMessage(error: FormHttpError, fallback: string): string {
    if (isPlainObject(error.payload)) {
        const details = isPlainObject(error.payload.details) ? error.payload.details : null;
        const errors =
            details && isPlainObject(details.errors)
                ? details.errors
                : isPlainObject(error.payload.errors)
                  ? error.payload.errors
                  : null;
        if (errors) {
            const emailErrors = errors.email;
            if (Array.isArray(emailErrors)) {
                const first = emailErrors.find(
                    (item): item is string => typeof item === 'string' && item.trim().length > 0,
                );
                if (first) {
                    return first;
                }
            }
            for (const value of Object.values(errors)) {
                if (Array.isArray(value)) {
                    const first = value.find(
                        (item): item is string => typeof item === 'string' && item.trim().length > 0,
                    );
                    if (first) {
                        return first;
                    }
                } else if (typeof value === 'string' && value.trim().length > 0) {
                    return value;
                }
            }
        }
    }
    return error.message && error.message.trim().length > 0 ? error.message : fallback;
}

export function useGuestResume(options: UseGuestResumeOptions = {}): UseGuestResumeReturn {
    const initialBound = toValue(options.config)?.bound ?? null;

    const status = shallowRef<GuestResumeStatus>('idle');
    const maskedEmail = shallowRef<string | null>(initialBound?.maskedEmail ?? null);
    const expiresAt = shallowRef<string | null>(initialBound?.expiresAt ?? null);
    const superseded = shallowRef<boolean>(false);
    const errorMessage = shallowRef<string | null>(null);
    const errorCode = shallowRef<string | null>(null);
    const responseMessage = shallowRef<string | null>(null);
    const resumeUrl = shallowRef<string | null>(null);
    const open = shallowRef<boolean>(false);

    const isBound = computed<boolean>(() => maskedEmail.value !== null && maskedEmail.value.length > 0);

    let activeAbort: AbortController | null = null;
    let requestSeq = 0;
    let disposed = false;

    watch(
        () => {
            const bound = toValue(options.config)?.bound ?? null;
            return bound ? `${bound.maskedEmail}|${bound.expiresAt}` : null;
        },
        () => {
            const bound = toValue(options.config)?.bound ?? null;
            if (bound) {
                maskedEmail.value = bound.maskedEmail;
                expiresAt.value = bound.expiresAt;
            }
        },
    );

    function abortInFlight(): void {
        if (activeAbort) {
            activeAbort.abort();
            activeAbort = null;
        }
    }

    function resolveSendEndpoint(): string | null {
        const cfg = toValue(options.config);
        const explicit = toValue(options.endpoint) ?? cfg?.endpoint;
        if (typeof explicit === 'string' && explicit.trim().length > 0) {
            return resolveEndpointUrl(explicit);
        }
        const formKey = toValue(options.formKey);
        if (typeof formKey === 'string' && formKey.trim().length > 0) {
            return resolveEndpointUrl(
                `/_form-builder/${encodeURIComponent(formKey.trim())}/resume-links`,
            );
        }
        return DEFAULT_RESUME_ENDPOINT;
    }

    function resolveResendEndpoint(): string | null {
        const cfg = toValue(options.config);
        const explicit = toValue(options.resendEndpoint) ?? cfg?.resendEndpoint;
        if (typeof explicit === 'string' && explicit.trim().length > 0) {
            return resolveEndpointUrl(explicit);
        }
        const formKey = toValue(options.formKey);
        if (typeof formKey === 'string' && formKey.trim().length > 0) {
            return resolveEndpointUrl(
                `/_form-builder/${encodeURIComponent(formKey.trim())}/resume-links/resend`,
            );
        }
        return DEFAULT_RESUME_RESEND_ENDPOINT;
    }

    function collectAllExcludedPaths(): string[] {
        const combined = new Set<string>();
        const explicitPaths = toValue(options.excludePaths);
        if (explicitPaths) {
            for (const path of explicitPaths) {
                if (typeof path === 'string' && path.trim().length > 0) {
                    const normalized = path.trim();
                    combined.add(normalized.startsWith('$.') ? normalized.slice(2) : normalized);
                }
            }
        }
        const nodes = toValue(options.schemaNodes);
        if (nodes && nodes.length > 0) {
            for (const path of collectDraftExcludedPaths(nodes)) {
                combined.add(path);
            }
        }
        return Array.from(combined);
    }

    function handleRequestError(err: unknown, seq: number, fallbackMessage: string): void {
        if (disposed || seq !== requestSeq || isAbortError(err)) {
            return;
        }
        if (err instanceof FormHttpError) {
            if (err.status === 409 && err.code === RESUME_SESSION_SUPERSEDED_CODE) {
                superseded.value = true;
                options.onSuperseded?.();
            }
            errorCode.value = err.code;
            errorMessage.value = extractValidationErrorMessage(err, fallbackMessage);
            status.value = 'error';
            return;
        }
        errorCode.value = null;
        errorMessage.value =
            err instanceof Error && err.message.trim().length > 0 ? err.message : fallbackMessage;
        status.value = 'error';
    }

    async function send(
        email?: string,
        sendOptions: GuestResumeSendOptions = {},
    ): Promise<GuestResumeIssueResponse | null> {
        if (disposed) {
            return null;
        }

        const trimmedEmail = typeof email === 'string' ? email.trim() : '';
        if (!isBound.value) {
            if (trimmedEmail.length === 0) {
                status.value = 'error';
                errorCode.value = 'validation_error';
                errorMessage.value = 'Please enter your email address.';
                return null;
            }
            if (!SIMPLE_EMAIL_RE.test(trimmedEmail)) {
                status.value = 'error';
                errorCode.value = 'validation_error';
                errorMessage.value = 'Please enter a valid email address.';
                return null;
            }
        }

        const endpoint = resolveSendEndpoint();
        if (!endpoint) {
            status.value = 'error';
            errorCode.value = 'invalid_endpoint';
            errorMessage.value = 'Unable to determine the resume link endpoint.';
            return null;
        }

        abortInFlight();
        const controller = new AbortController();
        activeAbort = controller;
        const seq = ++requestSeq;

        status.value = 'sending';
        errorMessage.value = null;
        errorCode.value = null;

        const rawValues = sendOptions.values ?? options.getValues?.() ?? {};
        const excludedPaths = collectAllExcludedPaths();
        const sanitizedValues =
            excludedPaths.length > 0 ? stripExcludedPaths(rawValues, excludedPaths) : { ...rawValues };

        const contextToken = toValue(options.contextToken) ?? null;
        const explicitReturnUrl = sendOptions.returnUrl ?? toValue(options.returnUrl);
        const safeReturnUrl =
            explicitReturnUrl !== null && explicitReturnUrl !== undefined
                ? (sanitizeSameOriginUrl(explicitReturnUrl) ?? getDefaultReturnUrl())
                : getDefaultReturnUrl();
        const timezone =
            sendOptions.timezone !== undefined ? sendOptions.timezone : getBrowserTimezone();
        const lastActiveStep =
            sendOptions.lastActiveStep !== undefined
                ? sendOptions.lastActiveStep
                : (options.getActiveStep?.() ?? null);

        try {
            let resolvedBotPayload: Record<string, unknown> | BotPayload | null =
                sendOptions.botPayload ?? null;
            let resolvedBotClearance: string | null =
                sendOptions.botClearance ?? toValue(options.botClearance) ?? null;

            if (sendOptions.botPayload === undefined && sendOptions.botClearance === undefined) {
                const botMode = options.getBotMode?.() ?? 'off';
                if (botMode === 'token' && options.getBotPayload) {
                    resolvedBotPayload = await options.getBotPayload();
                } else if (botMode === 'clearance' && options.getBotClearance) {
                    resolvedBotClearance = await options.getBotClearance();
                }
            }

            if (disposed || seq !== requestSeq || controller.signal.aborted) {
                return null;
            }

            const body: GuestResumeIssuePayload = {
                ...(resolvedBotPayload ? { _fb_bot: resolvedBotPayload } : {}),
                ...(contextToken ? { contextToken } : {}),
                ...(trimmedEmail.length > 0 ? { email: trimmedEmail } : {}),
                values: sanitizedValues,
                returnUrl: safeReturnUrl,
                ...(lastActiveStep !== null ? { lastActiveStep } : {}),
                ...(timezone ? { timezone } : {}),
                reminderConsent: sendOptions.reminderConsent === true,
            };

            const response = await formFetch<GuestResumeIssueResponse>(endpoint, {
                method: 'POST',
                body,
                contextToken,
                botClearance: resolvedBotClearance,
                locale: toValue(options.locale) ?? null,
                signal: controller.signal,
                fetchImpl: options.fetchImpl,
                onSessionExpires: options.onSessionExpires,
            });

            if (disposed || seq !== requestSeq || controller.signal.aborted) {
                return null;
            }

            maskedEmail.value =
                typeof response?.maskedEmail === 'string' && response.maskedEmail.length > 0
                    ? response.maskedEmail
                    : maskedEmail.value;
            expiresAt.value =
                typeof response?.expiresAt === 'string' && response.expiresAt.length > 0
                    ? response.expiresAt
                    : expiresAt.value;
            responseMessage.value =
                typeof response?.message === 'string' ? response.message : null;
            resumeUrl.value = sanitizeSameOriginUrl(response?.resumeUrl) ?? null;
            status.value = 'sent';
            options.onSent?.(response);
            return response;
        } catch (err) {
            handleRequestError(err, seq, 'Unable to send resume link. Please try again.');
            return null;
        } finally {
            if (activeAbort === controller) {
                activeAbort = null;
            }
        }
    }

    async function resend(
        email: string,
        resendOptions: GuestResumeResendOptions = {},
    ): Promise<GuestResumeResendResponse | null> {
        if (disposed) {
            return null;
        }

        const trimmedEmail = typeof email === 'string' ? email.trim() : '';
        if (trimmedEmail.length === 0) {
            status.value = 'error';
            errorCode.value = 'validation_error';
            errorMessage.value = 'Please enter your email address.';
            return null;
        }
        if (!SIMPLE_EMAIL_RE.test(trimmedEmail)) {
            status.value = 'error';
            errorCode.value = 'validation_error';
            errorMessage.value = 'Please enter a valid email address.';
            return null;
        }

        const endpoint = resolveResendEndpoint();
        if (!endpoint) {
            status.value = 'error';
            errorCode.value = 'invalid_endpoint';
            errorMessage.value = 'Unable to determine the resume link endpoint.';
            return null;
        }

        abortInFlight();
        const controller = new AbortController();
        activeAbort = controller;
        const seq = ++requestSeq;

        status.value = 'sending';
        errorMessage.value = null;
        errorCode.value = null;

        const contextToken = toValue(options.contextToken) ?? null;

        try {
            let resolvedBotPayload: Record<string, unknown> | BotPayload | null =
                resendOptions.botPayload ?? null;
            let resolvedBotClearance: string | null =
                resendOptions.botClearance ?? toValue(options.botClearance) ?? null;

            if (resendOptions.botPayload === undefined && resendOptions.botClearance === undefined) {
                const botMode = options.getBotMode?.() ?? 'off';
                if (botMode === 'token' && options.getBotPayload) {
                    resolvedBotPayload = await options.getBotPayload();
                } else if (botMode === 'clearance' && options.getBotClearance) {
                    resolvedBotClearance = await options.getBotClearance();
                }
            }

            if (disposed || seq !== requestSeq || controller.signal.aborted) {
                return null;
            }

            const body: GuestResumeResendPayload = {
                ...(resolvedBotPayload ? { _fb_bot: resolvedBotPayload } : {}),
                ...(contextToken ? { contextToken } : {}),
                email: trimmedEmail,
            };

            const response = await formFetch<GuestResumeResendResponse>(endpoint, {
                method: 'POST',
                body,
                contextToken,
                botClearance: resolvedBotClearance,
                locale: toValue(options.locale) ?? null,
                signal: controller.signal,
                fetchImpl: options.fetchImpl,
                onSessionExpires: options.onSessionExpires,
            });

            if (disposed || seq !== requestSeq || controller.signal.aborted) {
                return null;
            }

            responseMessage.value =
                typeof response?.message === 'string' ? response.message : null;
            status.value = 'sent';
            return response;
        } catch (err) {
            handleRequestError(err, seq, 'Unable to resend resume link. Please try again.');
            return null;
        } finally {
            if (activeAbort === controller) {
                activeAbort = null;
            }
        }
    }

    function clearTransientState(): void {
        status.value = 'idle';
        errorMessage.value = null;
        errorCode.value = null;
        responseMessage.value = null;
        resumeUrl.value = null;
    }

    function openDialog(): void {
        if (disposed) {
            return;
        }
        clearTransientState();
        open.value = true;
    }

    function closeDialog(): void {
        if (status.value === 'sending') {
            requestSeq += 1;
            abortInFlight();
            clearTransientState();
        }
        open.value = false;
    }

    function markSuperseded(message?: string): void {
        superseded.value = true;
        if (typeof message === 'string' && message.trim().length > 0) {
            errorMessage.value = message;
        }
        options.onSuperseded?.();
    }

    function reset(resetOptions: { clearBound?: boolean } = {}): void {
        requestSeq += 1;
        abortInFlight();
        status.value = 'idle';
        superseded.value = false;
        errorMessage.value = null;
        errorCode.value = null;
        responseMessage.value = null;
        resumeUrl.value = null;
        if (resetOptions.clearBound === true) {
            maskedEmail.value = null;
            expiresAt.value = null;
        }
    }

    function dispose(): void {
        disposed = true;
        requestSeq += 1;
        abortInFlight();
    }

    if (getCurrentScope()) {
        onScopeDispose(dispose);
    }

    return {
        status: readonly(status),
        maskedEmail: readonly(maskedEmail),
        expiresAt: readonly(expiresAt),
        superseded: readonly(superseded),
        errorMessage: readonly(errorMessage),
        errorCode: readonly(errorCode),
        responseMessage: readonly(responseMessage),
        resumeUrl: readonly(resumeUrl),
        isBound,
        open: readonly(open),
        openDialog,
        closeDialog,
        send,
        resend,
        reset,
        markSuperseded,
        dispose,
    };
}
