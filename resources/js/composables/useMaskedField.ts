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
import {
    CONTEXT_TOKEN_HEADER,
    FormHttpError,
    formFetch,
    isAbortError,
} from '../engine/http';
import { sanitizeSameOriginUrl } from '../engine/urlSafety';

export { CONTEXT_TOKEN_HEADER };

export const DEFAULT_REMASK_SECONDS = 30;
export const DEFAULT_MAX_EXTENSIONS = 3;
export const DEFAULT_REASON_MIN_LENGTH = 10;
export const TEN_SECOND_WARNING_THRESHOLD = 10;

export type Sensitivity = 'standard' | 'sensitive' | 'special';

export interface MaskedValue {
    $masked: true;
    maskToken: string;
    display: string;
}

export type MaskedReasonMode = 'none' | 'optional' | 'required';

export interface MaskedFieldConfig {
    display: string | null;
    maskToken: string | null;
    revealable: boolean;
    reasonRequired: boolean;
    remaskAfterSeconds: number;
    hasValue: boolean;
    revealEndpointTemplate?: string | null;
    reasonMode?: MaskedReasonMode;
    reasonMinLength?: number;
    maxExtensions?: number;
}

export interface MaskedFileReveal {
    url: string;
    expiresAt: string;
}

export interface MaskedFieldError {
    code: string;
    message: string;
    retryAfterMs?: number;
}

export type MaskedFieldState = 'masked' | 'requesting' | 'revealed' | 'error';

export type MaskedRemaskCause = 'timeout' | 'hidden' | 'navigation' | 'manual';

export interface RevealFieldResponse {
    value: string | null;
    file?: MaskedFileReveal | null;
    remaskAfterSeconds?: number;
    maxExtensions?: number;
    accessLogId?: string | null;
}

export interface MaskedRevealEventPayload {
    path: string;
    accessLogId: string | null;
    remaskAfterSeconds: number;
}

export interface MaskedRemaskEventPayload {
    path: string;
    cause: MaskedRemaskCause;
}

export interface MaskedWarningEventPayload {
    path: string;
    secondsLeft: number;
}

export interface UseMaskedFieldOptions {
    /** Same-origin POST endpoint for audited reveal (e.g. `/{formKey}/fields/{field}/reveal`). */
    revealEndpoint?: MaybeRefOrGetter<string | null | undefined>;
    /** Server-issued encrypted mask token for this concrete field path. */
    maskToken?: MaybeRefOrGetter<string | null | undefined>;
    /** Server-masked display string (e.g. `•••• 6789`). */
    display?: MaybeRefOrGetter<string>;
    /** Context token attached via `X-Form-Context-Token`. */
    contextToken?: MaybeRefOrGetter<string | null | undefined>;
    /** Optional locale attached via `X-Form-Locale`. */
    locale?: MaybeRefOrGetter<string | null | undefined>;
    /** Whether the current viewer is permitted to reveal this value (default true). */
    revealable?: MaybeRefOrGetter<boolean>;
    /** Whether the field currently holds a non-empty value (default true). */
    hasValue?: MaybeRefOrGetter<boolean>;
    /** Whether a justification reason is required before revealing (default false). */
    reasonRequired?: MaybeRefOrGetter<boolean>;
    /** Reason collection mode (`'none'`, `'optional'`, or `'required'`). Overrides `reasonRequired` when set. */
    reasonMode?: MaybeRefOrGetter<MaskedReasonMode | undefined>;
    /** Minimum trimmed length for a required reveal reason (default 10). */
    reasonMinLength?: MaybeRefOrGetter<number>;
    /** Auto re-mask duration in seconds (default 30). */
    remaskAfterSeconds?: MaybeRefOrGetter<number>;
    /** Maximum "Keep visible" extensions per reveal (default 10, WCAG 2.2.1). */
    maxExtensions?: MaybeRefOrGetter<number>;
    /** Automatically re-mask when `document.visibilityState === 'hidden'` (default true). */
    remaskOnHidden?: MaybeRefOrGetter<boolean>;
    /** Automatically re-mask on Inertia navigation (default true). */
    remaskOnNavigation?: MaybeRefOrGetter<boolean>;
    /** Injectable clock for deterministic testing (default `Date.now`). */
    now?: () => number;
    /** Invoked on successful reveal. NEVER includes the plaintext value. */
    onRevealed?: (payload: MaskedRevealEventPayload) => void;
    /** Invoked once when remaining visibility time reaches 10 seconds. */
    onTenSecondsRemaining?: (payload: MaskedWarningEventPayload) => void;
    /** Invoked whenever an active reveal is re-masked. */
    onRemasked?: (payload: MaskedRemaskEventPayload) => void;
    /** Invoked when Edit-mode "Change" starts. */
    onStartChange?: (path: string) => void;
    /** Invoked when Edit-mode "Cancel change" restores the masked state. */
    onCancelChange?: (path: string) => void;
}

export interface UseMaskedFieldReturn {
    state: Readonly<Ref<MaskedFieldState>>;
    display: Readonly<Ref<string>>;
    revealed: Readonly<Ref<string | null>>;
    revealedFile: Readonly<Ref<Readonly<MaskedFileReveal> | null>>;
    secondsLeft: Readonly<Ref<number>>;
    extensionsUsed: Readonly<Ref<number>>;
    maxExtensions: Readonly<Ref<number>>;
    canExtend: ComputedRef<boolean>;
    changing: Readonly<Ref<boolean>>;
    error: Readonly<Ref<Readonly<MaskedFieldError> | null>>;
    reveal: (reason?: string) => Promise<void>;
    extend: () => boolean;
    hide: (cause?: MaskedRemaskCause) => void;
    startChange: () => void;
    cancelChange: () => void;
    clearError: () => void;
    dispose: () => void;
}

function isRecord(value: unknown): value is Record<string, unknown> {
    return typeof value === 'object' && value !== null && !Array.isArray(value);
}

export function isMaskedValue(value: unknown): value is MaskedValue {
    if (!isRecord(value)) {
        return false;
    }
    return (
        value.$masked === true &&
        typeof value.maskToken === 'string' &&
        value.maskToken.length > 0 &&
        typeof value.display === 'string'
    );
}

function normalizePositiveInt(value: number | undefined, fallback: number): number {
    if (typeof value === 'number' && Number.isFinite(value) && value > 0) {
        return Math.max(1, Math.floor(value));
    }
    return fallback;
}

function normalizeNonNegativeInt(value: number | undefined, fallback: number): number {
    if (typeof value === 'number' && Number.isFinite(value) && value >= 0) {
        return Math.floor(value);
    }
    return fallback;
}

function normalizeRevealFile(raw: unknown): MaskedFileReveal | null {
    if (!isRecord(raw)) {
        return null;
    }
    const rawUrl = typeof raw.url === 'string' ? raw.url : null;
    const safeUrl = sanitizeSameOriginUrl(rawUrl);
    if (safeUrl === null) {
        return null;
    }
    const expiresAt = typeof raw.expiresAt === 'string' ? raw.expiresAt : '';
    return { url: safeUrl, expiresAt };
}

function formatRevealedValue(raw: unknown): string | null {
    if (raw === null || raw === undefined) {
        return null;
    }
    if (typeof raw === 'string') {
        return raw;
    }
    if (typeof raw === 'number' || typeof raw === 'boolean') {
        return String(raw);
    }
    if (typeof raw === 'object') {
        try {
            return JSON.stringify(raw);
        } catch {
            return String(raw);
        }
    }
    return String(raw);
}

function normalizeRevealResponse(raw: unknown): RevealFieldResponse | null {
    if (!isRecord(raw)) {
        return null;
    }

    const file = normalizeRevealFile(raw.file);
    if (!Object.prototype.hasOwnProperty.call(raw, 'value') && file === null) {
        return null;
    }

    const value = formatRevealedValue(raw.value);
    if (value === null && file === null) {
        return null;
    }

    const remaskAfterSeconds =
        typeof raw.remaskAfterSeconds === 'number' &&
        Number.isFinite(raw.remaskAfterSeconds) &&
        raw.remaskAfterSeconds > 0
            ? Math.floor(raw.remaskAfterSeconds)
            : undefined;

    const maxExtensions =
        typeof raw.maxExtensions === 'number' &&
        Number.isFinite(raw.maxExtensions) &&
        raw.maxExtensions >= 0
            ? Math.floor(raw.maxExtensions)
            : undefined;

    const accessLogId =
        typeof raw.accessLogId === 'string' && raw.accessLogId.length > 0
            ? raw.accessLogId
            : null;

    return {
        value,
        file,
        remaskAfterSeconds,
        maxExtensions,
        accessLogId,
    };
}

function getPayloadMessage(payload: unknown): string | null {
    if (!isRecord(payload) || typeof payload.message !== 'string') {
        return null;
    }
    const trimmed = payload.message.trim();
    return trimmed.length > 0 ? trimmed : null;
}

function normalizeRevealError(err: unknown, reasonMinLength: number): MaskedFieldError {
    if (err instanceof FormHttpError) {
        const serverMessage = getPayloadMessage(err.payload);
        const code = err.code ?? '';

        if (code === 'reveal_forbidden' || err.status === 403) {
            return {
                code: 'reveal_forbidden',
                message: serverMessage ?? 'You do not have permission to reveal this value.',
            };
        }

        if (code === 'rate_limited' || err.status === 429) {
            const retrySeconds =
                err.retryAfterMs !== undefined && err.retryAfterMs > 0
                    ? Math.ceil(err.retryAfterMs / 1000)
                    : null;
            const fallback =
                retrySeconds !== null
                    ? `Too many reveal attempts. Please wait ${retrySeconds} ${retrySeconds === 1 ? 'second' : 'seconds'} and try again.`
                    : 'Too many reveal attempts. Please wait and try again.';
            return {
                code: 'rate_limited',
                message: serverMessage ?? fallback,
                ...(err.retryAfterMs !== undefined ? { retryAfterMs: err.retryAfterMs } : {}),
            };
        }

        if (code === 'access_log_failed' || err.status === 500) {
            return {
                code: code === 'access_log_failed' || code === '' ? 'access_log_failed' : code,
                message:
                    serverMessage ??
                    'Could not record the audit log, so this value was not revealed.',
            };
        }

        if (code === 'reason_required') {
            return {
                code: 'reason_required',
                message: serverMessage ?? 'Please provide a reason before revealing this value.',
            };
        }

        if (code === 'reason_too_short') {
            return {
                code: 'reason_too_short',
                message:
                    serverMessage ?? `Please enter at least ${reasonMinLength} characters.`,
            };
        }

        if (code === 'mask_stale' || err.status === 409) {
            return {
                code: code || 'mask_stale',
                message:
                    serverMessage ??
                    'This value has changed since the page loaded. Please reload the page.',
            };
        }

        if (code === 'mask_token_expired' || err.status === 410) {
            return {
                code: code || 'mask_token_expired',
                message:
                    serverMessage ?? 'This masked value has expired. Please reload the page.',
            };
        }

        if (code === 'context_token_expired' || err.status === 419) {
            return {
                code: code || 'context_token_expired',
                message: serverMessage ?? 'Your session has expired. Please reload the page.',
            };
        }

        if (code === 'mask_invalid') {
            return {
                code: 'mask_invalid',
                message:
                    serverMessage ?? 'This masked value is invalid. Please reload the page.',
            };
        }

        return {
            code: code || 'reveal_failed',
            message:
                serverMessage ??
                (err.message.trim().length > 0
                    ? err.message
                    : 'Unable to reveal this value. Please try again.'),
        };
    }

    return {
        code: 'reveal_failed',
        message:
            err instanceof Error && err.message.trim().length > 0
                ? err.message
                : 'Unable to reveal this value. Please try again.',
    };
}

/**
 * Manages the ephemeral reveal lifecycle for a server-masked sensitive field.
 *
 * Plaintext is held strictly in an internal in-memory ref and wiped back to `null`
 * on TTL expiry, tab hidden (`visibilitychange`), Inertia navigation, manual hide,
 * Edit-mode change, or scope disposal / unmount. Never persists to Web Storage,
 * BroadcastChannel, URL, or history.
 */
export function useMaskedField(
    path: MaybeRefOrGetter<string>,
    options: UseMaskedFieldOptions = {},
): UseMaskedFieldReturn {
    const getNow = options.now ?? Date.now;

    // Ephemeral internal plaintext ref — never persisted outside component memory.
    const _revealed = shallowRef<string | null>(null);
    const _revealedFile = shallowRef<MaskedFileReveal | null>(null);
    const _state = shallowRef<MaskedFieldState>('masked');
    const _secondsLeft = shallowRef(0);
    const _extensionsUsed = shallowRef(0);
    const _maxExtensions = shallowRef(
        normalizeNonNegativeInt(toValue(options.maxExtensions), DEFAULT_MAX_EXTENSIONS),
    );
    const _changing = shallowRef(false);
    const _error = shallowRef<MaskedFieldError | null>(null);

    const display = computed<string>(() => toValue(options.display) ?? '');
    const canExtend = computed<boolean>(
        () => _state.value === 'revealed' && _extensionsUsed.value < _maxExtensions.value,
    );

    let disposed = false;
    let requestSeq = 0;
    let activeRemaskSeconds = normalizePositiveInt(
        toValue(options.remaskAfterSeconds),
        DEFAULT_REMASK_SECONDS,
    );
    let expiresAtMs = 0;
    let tenSecondWarningEmitted = false;
    let inFlightController: AbortController | null = null;
    let remaskTimerId: ReturnType<typeof setTimeout> | null = null;
    let tickTimerId: ReturnType<typeof setInterval> | null = null;
    let visibilityListenerAttached = false;
    let removeRouterListener: VoidFunction | null = null;

    function clearTimers(): void {
        if (remaskTimerId !== null) {
            clearTimeout(remaskTimerId);
            remaskTimerId = null;
        }
        if (tickTimerId !== null) {
            clearInterval(tickTimerId);
            tickTimerId = null;
        }
    }

    function abortInFlight(): void {
        const controller = inFlightController;
        inFlightController = null;
        if (controller !== null) {
            controller.abort();
        }
    }

    function handleVisibilityChange(): void {
        if (disposed) {
            return;
        }
        if (!toValue(options.remaskOnHidden ?? true)) {
            return;
        }
        if (typeof document !== 'undefined' && document.visibilityState === 'hidden') {
            hide('hidden');
        }
    }

    function handleRouterBefore(): void {
        if (disposed) {
            return;
        }
        if (!toValue(options.remaskOnNavigation ?? true)) {
            return;
        }
        hide('navigation');
    }

    function attachListeners(): void {
        if (
            !visibilityListenerAttached &&
            typeof document !== 'undefined' &&
            toValue(options.remaskOnHidden ?? true)
        ) {
            document.addEventListener('visibilitychange', handleVisibilityChange);
            visibilityListenerAttached = true;
        }

        if (
            removeRouterListener === null &&
            toValue(options.remaskOnNavigation ?? true) &&
            typeof router?.on === 'function'
        ) {
            const unsubscribe = router.on('before', handleRouterBefore);
            removeRouterListener = typeof unsubscribe === 'function' ? unsubscribe : null;
        }
    }

    function detachListeners(): void {
        if (visibilityListenerAttached && typeof document !== 'undefined') {
            document.removeEventListener('visibilitychange', handleVisibilityChange);
            visibilityListenerAttached = false;
        }
        if (removeRouterListener !== null) {
            removeRouterListener();
            removeRouterListener = null;
        }
    }

    function wipePlaintext(): void {
        _revealed.value = null;
        _revealedFile.value = null;
        _secondsLeft.value = 0;
        _extensionsUsed.value = 0;
        expiresAtMs = 0;
        tenSecondWarningEmitted = false;
    }

    function handleCountdownTick(): void {
        if (disposed || _state.value !== 'revealed') {
            clearTimers();
            return;
        }
        const remainingMs = expiresAtMs - getNow();
        if (remainingMs <= 0) {
            hide('timeout');
            return;
        }
        const remainingSeconds = Math.max(1, Math.ceil(remainingMs / 1000));
        _secondsLeft.value = remainingSeconds;

        if (!tenSecondWarningEmitted && remainingSeconds <= TEN_SECOND_WARNING_THRESHOLD) {
            tenSecondWarningEmitted = true;
            options.onTenSecondsRemaining?.({
                path: toValue(path),
                secondsLeft: remainingSeconds,
            });
        }
    }

    function armTimers(): void {
        clearTimers();
        const remainingMs = expiresAtMs - getNow();
        if (remainingMs <= 0) {
            hide('timeout');
            return;
        }
        remaskTimerId = setTimeout(() => {
            remaskTimerId = null;
            hide('timeout');
        }, remainingMs);

        tickTimerId = setInterval(() => {
            handleCountdownTick();
        }, 1000);
    }

    function performHide(cause: MaskedRemaskCause, targetPath?: string): void {
        const wasRevealed =
            _state.value === 'revealed' ||
            _revealed.value !== null ||
            _revealedFile.value !== null;

        requestSeq += 1;
        abortInFlight();
        clearTimers();
        detachListeners();
        wipePlaintext();
        _error.value = null;
        _state.value = 'masked';

        if (!disposed && wasRevealed) {
            options.onRemasked?.({
                path: targetPath ?? toValue(path),
                cause,
            });
        }
    }

    function hide(cause: MaskedRemaskCause = 'manual'): void {
        performHide(cause);
    }

    function clearError(): void {
        _error.value = null;
        if (_state.value === 'error') {
            _state.value = 'masked';
        }
    }

    function extend(): boolean {
        if (disposed || _state.value !== 'revealed') {
            return false;
        }
        if (_extensionsUsed.value >= _maxExtensions.value) {
            return false;
        }

        _extensionsUsed.value += 1;
        const currentNow = getNow();
        expiresAtMs = Math.max(expiresAtMs, currentNow) + activeRemaskSeconds * 1000;
        const remainingSeconds = Math.max(1, Math.ceil((expiresAtMs - currentNow) / 1000));
        _secondsLeft.value = remainingSeconds;
        if (remainingSeconds > TEN_SECOND_WARNING_THRESHOLD) {
            tenSecondWarningEmitted = false;
        }

        armTimers();
        return true;
    }

    function startChange(): void {
        if (disposed) {
            return;
        }
        hide('manual');
        _changing.value = true;
        options.onStartChange?.(toValue(path));
    }

    function cancelChange(): void {
        if (disposed) {
            return;
        }
        _error.value = null;
        _changing.value = false;
        options.onCancelChange?.(toValue(path));
    }

    async function reveal(reason?: string): Promise<void> {
        if (disposed) {
            return;
        }

        const revealable = toValue(options.revealable ?? true);
        if (!revealable) {
            wipePlaintext();
            _state.value = 'error';
            _error.value = {
                code: 'reveal_forbidden',
                message: 'You do not have permission to reveal this value.',
            };
            return;
        }

        const hasValue = toValue(options.hasValue ?? true);
        if (!hasValue) {
            return;
        }

        const minReasonLen = normalizeNonNegativeInt(
            toValue(options.reasonMinLength),
            DEFAULT_REASON_MIN_LENGTH,
        );
        const trimmedReason = typeof reason === 'string' ? reason.trim() : '';
        const rawReasonMode = toValue(options.reasonMode);
        const isReasonRequired =
            rawReasonMode !== undefined
                ? rawReasonMode === 'required'
                : toValue(options.reasonRequired ?? false);
        if (isReasonRequired) {
            if (trimmedReason.length === 0) {
                wipePlaintext();
                _state.value = 'error';
                _error.value = {
                    code: 'reason_required',
                    message: 'Please provide a reason before revealing this value.',
                };
                return;
            }
            if (trimmedReason.length < minReasonLen) {
                wipePlaintext();
                _state.value = 'error';
                _error.value = {
                    code: 'reason_too_short',
                    message: `Please enter at least ${minReasonLen} characters.`,
                };
                return;
            }
        }

        const endpoint = sanitizeSameOriginUrl(toValue(options.revealEndpoint));
        if (endpoint === null) {
            wipePlaintext();
            _state.value = 'error';
            _error.value = {
                code: 'reveal_endpoint_invalid',
                message: 'Invalid reveal endpoint.',
            };
            return;
        }

        const maskToken = toValue(options.maskToken);
        if (typeof maskToken !== 'string' || maskToken.trim().length === 0) {
            wipePlaintext();
            _state.value = 'error';
            _error.value = {
                code: 'mask_invalid',
                message: 'This masked value is invalid. Please reload the page.',
            };
            return;
        }

        abortInFlight();
        clearTimers();
        wipePlaintext();

        const currentSeq = ++requestSeq;
        const controller = new AbortController();
        inFlightController = controller;
        _error.value = null;
        _state.value = 'requesting';
        attachListeners();

        const body: Record<string, string> =
            trimmedReason.length > 0
                ? { maskToken, reason: trimmedReason }
                : { maskToken };

        try {
            const raw = await formFetch<unknown>(endpoint, {
                method: 'POST',
                contextToken: toValue(options.contextToken) ?? null,
                locale: toValue(options.locale) ?? null,
                body,
                headers: { 'Cache-Control': 'no-store' },
                signal: controller.signal,
            });

            if (disposed || currentSeq !== requestSeq || controller.signal.aborted) {
                return;
            }

            if (
                toValue(options.remaskOnHidden ?? true) &&
                typeof document !== 'undefined' &&
                document.visibilityState === 'hidden'
            ) {
                hide('hidden');
                return;
            }

            inFlightController = null;

            const normalized = normalizeRevealResponse(raw);
            if (normalized === null) {
                detachListeners();
                wipePlaintext();
                _state.value = 'error';
                _error.value = {
                    code: 'reveal_invalid_response',
                    message: 'Received an invalid response while revealing this value.',
                };
                return;
            }

            activeRemaskSeconds = normalizePositiveInt(
                normalized.remaskAfterSeconds,
                normalizePositiveInt(
                    toValue(options.remaskAfterSeconds),
                    DEFAULT_REMASK_SECONDS,
                ),
            );
            _maxExtensions.value = normalizeNonNegativeInt(
                normalized.maxExtensions,
                normalizeNonNegativeInt(
                    toValue(options.maxExtensions),
                    DEFAULT_MAX_EXTENSIONS,
                ),
            );
            _extensionsUsed.value = 0;
            _revealed.value = normalized.value;
            _revealedFile.value = normalized.file ?? null;
            _error.value = null;
            _state.value = 'revealed';

            expiresAtMs = getNow() + activeRemaskSeconds * 1000;
            _secondsLeft.value = activeRemaskSeconds;
            tenSecondWarningEmitted = activeRemaskSeconds <= TEN_SECOND_WARNING_THRESHOLD;

            armTimers();

            options.onRevealed?.({
                path: toValue(path),
                accessLogId: normalized.accessLogId ?? null,
                remaskAfterSeconds: activeRemaskSeconds,
            });
        } catch (err) {
            if (
                disposed ||
                currentSeq !== requestSeq ||
                controller.signal.aborted ||
                isAbortError(err)
            ) {
                return;
            }

            inFlightController = null;
            detachListeners();
            wipePlaintext();
            _state.value = 'error';
            _error.value = normalizeRevealError(err, minReasonLen);
        }
    }

    function dispose(): void {
        if (disposed) {
            return;
        }
        disposed = true;
        requestSeq += 1;
        abortInFlight();
        clearTimers();
        detachListeners();
        wipePlaintext();
        _error.value = null;
        _state.value = 'masked';
    }

    watch(
        [() => toValue(path), () => toValue(options.maskToken)],
        (_next, [prevPath]) => {
            if (
                _state.value !== 'masked' ||
                inFlightController !== null ||
                _revealed.value !== null ||
                _revealedFile.value !== null ||
                _error.value !== null ||
                _changing.value
            ) {
                performHide('manual', prevPath);
                _changing.value = false;
            }
        },
    );

    if (getCurrentScope()) {
        onScopeDispose(dispose);
    }

    return {
        state: readonly(_state),
        display: readonly(display),
        revealed: readonly(_revealed),
        revealedFile: readonly(_revealedFile),
        secondsLeft: readonly(_secondsLeft),
        extensionsUsed: readonly(_extensionsUsed),
        maxExtensions: readonly(_maxExtensions),
        canExtend,
        changing: readonly(_changing),
        error: readonly(_error),
        reveal,
        extend,
        hide,
        startChange,
        cancelChange,
        clearError,
        dispose,
    };
}
