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
    FormHttpError,
    SERVER_TIME_HEADER,
    formFetch,
    isAbortError,
    readResponseHeader,
} from '../engine/http';
import { isPlainObject, isSafeKey } from '../engine/path';
import { sanitizeSameOriginUrl } from '../engine/urlSafety';
import type { BotPayload } from '../types/bot-detection';
import type {
    CapacityFieldSpec,
    CapacityHold,
    CapacityHoldChangedEventPayload,
    CapacityHoldResponsePayload,
    CapacityResponsePayload,
    CapacityState,
    CapacityUpdatedEventPayload,
    ChoiceOptionValue,
    OptionCapacity,
} from '../types/choice';

export const CAPACITY_BECAME_FULL_MESSAGE =
    'This option just filled up. Choose another or join the waitlist.' as const;

const HOLD_WARNING_THRESHOLD_MS = 120_000;
const MIN_POLL_SECONDS = 5;
const VALID_CAPACITY_STATES = new Set<string>(['available', 'low', 'full', 'waitlist']);

export interface EchoCapacityChannelLike {
    listen(event: string, callback: (payload: unknown) => void): unknown;
    stopListening?(event: string): unknown;
}

export interface EchoCapacityClientLike {
    channel(name: string): EchoCapacityChannelLike;
    leave(name: string): void;
}

export interface UseCapacityOptions {
    spec: MaybeRefOrGetter<CapacityFieldSpec | null | undefined>;
    contextToken?: MaybeRefOrGetter<string | null | undefined>;
    capacityEndpoint?: MaybeRefOrGetter<string | null | undefined>;
    holdsEndpoint?: MaybeRefOrGetter<string | null | undefined>;
    locale?: MaybeRefOrGetter<string | null | undefined>;
    visible?: MaybeRefOrGetter<boolean>;
    selectedValues?: MaybeRefOrGetter<ChoiceOptionValue | readonly ChoiceOptionValue[] | null | undefined>;
    getBotPayload?: () => Promise<BotPayload | null>;
    getBotClearance?: () => Promise<string | null | undefined>;
    onUpdated?: (payload: CapacityUpdatedEventPayload) => void;
    onHoldChanged?: (payload: CapacityHoldChangedEventPayload) => void;
    onServerTime?: (rawHeader: string | null, rttMs?: number) => void;
    echo?: EchoCapacityClientLike | null;
    fetchImpl?: typeof fetch;
    now?: () => number;
}

export interface UseCapacityReturn {
    options: Readonly<Ref<Record<string, OptionCapacity>>>;
    hold: Readonly<Ref<CapacityHold | null>>;
    holdRemainingMs: Readonly<Ref<number>>;
    holdRemainingText: ComputedRef<string>;
    holdAnnouncement: Readonly<Ref<string>>;
    loading: Readonly<Ref<boolean>>;
    holding: Readonly<Ref<boolean>>;
    polling: Readonly<Ref<boolean>>;
    echoConnected: Readonly<Ref<boolean>>;
    error: Readonly<Ref<string | null>>;
    errorCode: Readonly<Ref<string | null>>;
    waitlistAvailable: Readonly<Ref<boolean>>;
    becameFullWarning: Readonly<Ref<boolean>>;
    warningMessage: Readonly<Ref<string | null>>;
    getOptionCapacity: (value: ChoiceOptionValue) => OptionCapacity | null;
    isOptionDisabled: (value: ChoiceOptionValue) => boolean;
    isOptionHidden: (value: ChoiceOptionValue, isSelected: boolean) => boolean;
    refresh: () => Promise<void>;
    requestHold: (value: ChoiceOptionValue, quantity?: number) => Promise<CapacityHold | null>;
    releaseHold: () => Promise<void>;
    dispose: () => void;
}

export function formatHoldCountdown(ms: number): string {
    const clampedSeconds = Math.max(0, Math.ceil(Number.isFinite(ms) ? ms / 1000 : 0));
    const minutes = Math.floor(clampedSeconds / 60);
    const seconds = clampedSeconds % 60;
    return `${minutes}:${String(seconds).padStart(2, '0')}`;
}

export function isCapacityOptionFull(capacity: OptionCapacity | null | undefined): boolean {
    return capacity?.state === 'full';
}

function isCapacityState(value: unknown): value is CapacityState {
    return typeof value === 'string' && VALID_CAPACITY_STATES.has(value);
}

function normalizeOptionCapacity(raw: unknown): OptionCapacity | null {
    if (!isPlainObject(raw) || !isCapacityState(raw.state)) {
        return null;
    }
    const remaining =
        typeof raw.remaining === 'number' && Number.isFinite(raw.remaining) && raw.remaining >= 0
            ? Math.floor(raw.remaining)
            : null;
    return { state: raw.state, remaining };
}

function normalizeCapacityMap(raw: unknown): Record<string, OptionCapacity> {
    if (!isPlainObject(raw)) {
        return {};
    }
    const out: Record<string, OptionCapacity> = {};
    for (const [key, value] of Object.entries(raw)) {
        if (!isSafeKey(key)) {
            continue;
        }
        const entry = normalizeOptionCapacity(value);
        if (entry) {
            out[key] = entry;
        }
    }
    return out;
}

function normalizeSelectedList(
    raw: ChoiceOptionValue | readonly ChoiceOptionValue[] | null | undefined,
): string[] {
    if (raw === null || raw === undefined) {
        return [];
    }
    if (Array.isArray(raw)) {
        return raw.map((item) => String(item));
    }
    return [String(raw)];
}

function resolveEchoClient(explicit: EchoCapacityClientLike | null | undefined): EchoCapacityClientLike | null {
    if (explicit !== undefined) {
        return explicit;
    }
    if (typeof window === 'undefined') {
        return null;
    }
    const candidate = (globalThis as { Echo?: unknown }).Echo;
    if (
        typeof candidate !== 'object' ||
        candidate === null ||
        typeof (candidate as Partial<EchoCapacityClientLike>).channel !== 'function' ||
        typeof (candidate as Partial<EchoCapacityClientLike>).leave !== 'function'
    ) {
        return null;
    }
    return candidate as EchoCapacityClientLike;
}

function appendFieldQueryParam(baseUrl: string, fieldPath: string): string {
    const separator = baseUrl.includes('?') ? '&' : '?';
    return `${baseUrl}${separator}fields[]=${encodeURIComponent(fieldPath)}`;
}

function isDocumentVisible(): boolean {
    if (typeof document === 'undefined') {
        return false;
    }
    return document.visibilityState === 'visible';
}

export function useCapacity(
    fieldPath: string,
    composableOptions: UseCapacityOptions,
): UseCapacityReturn {
    const getNow = composableOptions.now ?? Date.now;

    const specRef = computed<CapacityFieldSpec | null>(
        () => toValue(composableOptions.spec) ?? null,
    );
    const isVisibleRef = computed<boolean>(() =>
        composableOptions.visible !== undefined ? toValue(composableOptions.visible) : true,
    );

    const optionsMap = shallowRef<Record<string, OptionCapacity>>(
        normalizeCapacityMap(specRef.value?.options),
    );
    const hold = shallowRef<CapacityHold | null>(null);
    const holdRemainingMs = shallowRef<number>(0);
    const holdAnnouncement = shallowRef<string>('');
    const loading = shallowRef<boolean>(false);
    const holding = shallowRef<boolean>(false);
    const polling = shallowRef<boolean>(false);
    const echoConnected = shallowRef<boolean>(false);
    const error = shallowRef<string | null>(null);
    const errorCode = shallowRef<string | null>(null);
    const waitlistAvailable = shallowRef<boolean>(false);
    const becameFullWarning = shallowRef<boolean>(false);
    const warningMessage = shallowRef<string | null>(null);

    const holdRemainingText = computed<string>(() =>
        formatHoldCountdown(holdRemainingMs.value),
    );

    let pollTimer: ReturnType<typeof setTimeout> | null = null;
    let holdTickTimer: ReturnType<typeof setTimeout> | null = null;
    let refreshAbort: AbortController | null = null;
    let holdAbort: AbortController | null = null;
    let holdRequestSeq = 0;
    let lastHoldQuantity = 1;
    let holdAnnounced2Min = false;
    let holdAnnouncedExpired = false;
    let holdRetryUsedForToken = false;
    let subscribedChannel: string | null = null;
    let activeEchoClient: EchoCapacityClientLike | null = null;
    let visibilityListenerAttached = false;
    let disposed = false;

    function resolveCapacityUrl(): string | null {
        const raw =
            composableOptions.capacityEndpoint !== undefined
                ? toValue(composableOptions.capacityEndpoint)
                : specRef.value?.endpoint ?? null;
        return sanitizeSameOriginUrl(raw);
    }

    function resolveHoldsUrl(): string | null {
        const explicit =
            composableOptions.holdsEndpoint !== undefined
                ? toValue(composableOptions.holdsEndpoint)
                : null;
        if (explicit !== null) {
            return sanitizeSameOriginUrl(explicit);
        }
        const base = resolveCapacityUrl();
        if (!base) {
            return null;
        }
        const trimmed = base.split('?')[0]?.replace(/\/+$/, '') ?? '';
        return trimmed ? sanitizeSameOriginUrl(`${trimmed}/holds`) : null;
    }

    function clearPollTimer(): void {
        if (pollTimer !== null) {
            clearTimeout(pollTimer);
            pollTimer = null;
        }
        polling.value = false;
    }

    function clearHoldTickTimer(): void {
        if (holdTickTimer !== null) {
            clearTimeout(holdTickTimer);
            holdTickTimer = null;
        }
    }

    function abortRefresh(): void {
        if (refreshAbort) {
            refreshAbort.abort();
            refreshAbort = null;
        }
    }

    function abortHold(): void {
        if (holdAbort) {
            holdAbort.abort();
            holdAbort = null;
        }
    }

    function leaveEchoChannel(): void {
        if (subscribedChannel && activeEchoClient) {
            try {
                activeEchoClient.leave(subscribedChannel);
            } catch {
                // Ignore Echo teardown errors during unmount.
            }
        }
        subscribedChannel = null;
        activeEchoClient = null;
        echoConnected.value = false;
    }

    function evaluateSelectedFullWarning(): void {
        const selectedKeys = normalizeSelectedList(toValue(composableOptions.selectedValues));
        if (selectedKeys.length === 0) {
            becameFullWarning.value = false;
            warningMessage.value = null;
            return;
        }
        const currentMap = optionsMap.value;
        const anyFull = selectedKeys.some((key) => currentMap[key]?.state === 'full');
        if (anyFull) {
            becameFullWarning.value = true;
            warningMessage.value = CAPACITY_BECAME_FULL_MESSAGE;
        } else if (becameFullWarning.value && errorCode.value !== 'capacity_full') {
            becameFullWarning.value = false;
            warningMessage.value = null;
        }
    }

    function applyCapacityMap(next: Record<string, OptionCapacity>): void {
        if (disposed) {
            return;
        }
        optionsMap.value = next;
        evaluateSelectedFullWarning();
        composableOptions.onUpdated?.({ path: fieldPath, options: next });
    }

    function handleEchoPayload(payload: unknown): void {
        if (disposed || !isPlainObject(payload)) {
            return;
        }
        if (isPlainObject(payload.fields)) {
            const fieldMap = payload.fields[fieldPath];
            if (isPlainObject(fieldMap)) {
                applyCapacityMap({
                    ...optionsMap.value,
                    ...normalizeCapacityMap(fieldMap),
                });
                return;
            }
        }
        if (isPlainObject(payload.options)) {
            applyCapacityMap({
                ...optionsMap.value,
                ...normalizeCapacityMap(payload.options),
            });
            return;
        }
        const optionValue = payload.optionValue ?? payload.option_value;
        const parsed = normalizeOptionCapacity(payload);
        if (
            parsed &&
            (typeof optionValue === 'string' || typeof optionValue === 'number') &&
            isSafeKey(String(optionValue))
        ) {
            applyCapacityMap({
                ...optionsMap.value,
                [String(optionValue)]: parsed,
            });
        }
    }

    function syncEchoSubscription(): void {
        const desiredChannel =
            isVisibleRef.value && specRef.value?.broadcastChannel
                ? specRef.value.broadcastChannel.trim()
                : '';

        if (!desiredChannel) {
            leaveEchoChannel();
            return;
        }

        if (subscribedChannel === desiredChannel && echoConnected.value) {
            return;
        }

        leaveEchoChannel();
        const echo = resolveEchoClient(composableOptions.echo);
        if (!echo) {
            return;
        }

        try {
            const channel = echo.channel(desiredChannel);
            channel.listen('.CapacityChanged', handleEchoPayload);
            subscribedChannel = desiredChannel;
            activeEchoClient = echo;
            echoConnected.value = true;
            clearPollTimer();
        } catch {
            subscribedChannel = null;
            activeEchoClient = null;
            echoConnected.value = false;
        }
    }

    function canPoll(): boolean {
        const spec = specRef.value;
        return (
            !disposed &&
            isVisibleRef.value &&
            isDocumentVisible() &&
            spec !== null &&
            spec.poll &&
            !echoConnected.value &&
            resolveCapacityUrl() !== null
        );
    }

    function scheduleNextPoll(): void {
        clearPollTimer();
        if (!canPoll()) {
            return;
        }
        const rawSeconds = specRef.value?.pollSeconds ?? 30;
        const delayMs =
            Math.max(MIN_POLL_SECONDS, Number.isFinite(rawSeconds) ? rawSeconds : 30) * 1000;
        polling.value = true;
        pollTimer = setTimeout(() => {
            pollTimer = null;
            if (!canPoll()) {
                polling.value = false;
                return;
            }
            void refresh().finally(() => {
                if (canPoll()) {
                    scheduleNextPoll();
                } else {
                    polling.value = false;
                }
            });
        }, delayMs);
    }

    function getPollResponseHook(): (response: Response) => void {
        const startedAt = getNow();
        return (response: Response) => {
            const header = readResponseHeader(response.headers, SERVER_TIME_HEADER);
            if (header !== null) {
                const rttMs = Math.max(0, getNow() - startedAt);
                composableOptions.onServerTime?.(header, rttMs);
            }
        };
    }

    async function refresh(): Promise<void> {
        const baseUrl = resolveCapacityUrl();
        if (disposed || !baseUrl || !isVisibleRef.value) {
            return;
        }
        abortRefresh();
        const controller = new AbortController();
        refreshAbort = controller;
        loading.value = true;

        try {
            const url = appendFieldQueryParam(baseUrl, fieldPath);
            const payload = await formFetch<CapacityResponsePayload | undefined>(url, {
                method: 'GET',
                contextToken: toValue(composableOptions.contextToken) ?? null,
                locale: toValue(composableOptions.locale) ?? null,
                signal: controller.signal,
                fetchImpl: composableOptions.fetchImpl,
                onResponse: getPollResponseHook(),
            });

            if (disposed || controller.signal.aborted || !payload || !isPlainObject(payload.fields)) {
                return;
            }
            const fieldEntries = payload.fields[fieldPath];
            if (isPlainObject(fieldEntries)) {
                error.value = null;
                errorCode.value = null;
                applyCapacityMap(normalizeCapacityMap(fieldEntries));
            }
        } catch (err) {
            if (disposed || isAbortError(err)) {
                return;
            }
            if (err instanceof FormHttpError) {
                error.value = err.message;
                errorCode.value = err.code;
            } else {
                error.value = 'Unable to refresh availability.';
            }
        } finally {
            if (refreshAbort === controller) {
                refreshAbort = null;
            }
            if (!disposed) {
                loading.value = false;
            }
        }
    }

    function updateHoldCountdown(): void {
        clearHoldTickTimer();
        const currentHold = hold.value;
        if (disposed || !currentHold) {
            holdRemainingMs.value = 0;
            return;
        }

        const expiresAtMs = Date.parse(currentHold.expiresAt);
        if (!Number.isFinite(expiresAtMs)) {
            holdRemainingMs.value = 0;
            return;
        }

        const remaining = Math.max(0, expiresAtMs - getNow());
        holdRemainingMs.value = remaining;

        if (remaining <= HOLD_WARNING_THRESHOLD_MS && remaining > 0 && !holdAnnounced2Min) {
            holdAnnounced2Min = true;
            holdAnnouncement.value = 'Your hold expires in 2 minutes.';
        }

        if (remaining <= 0) {
            if (!holdAnnouncedExpired) {
                holdAnnouncedExpired = true;
                holdAnnouncement.value = 'Your hold has expired.';
            }
            if (!holdRetryUsedForToken) {
                holdRetryUsedForToken = true;
                const retryValue = currentHold.value;
                const retryQty = lastHoldQuantity;
                void requestHold(retryValue, retryQty, true);
            }
            return;
        }

        const nextDelay = remaining % 1000 === 0 ? 1000 : Math.min(1000, remaining % 1000);
        holdTickTimer = setTimeout(() => {
            holdTickTimer = null;
            updateHoldCountdown();
        }, Math.max(50, nextDelay));
    }

    async function deleteHoldToken(token: string): Promise<void> {
        const holdsUrl = resolveHoldsUrl();
        if (!holdsUrl) {
            return;
        }
        try {
            await formFetch(`${holdsUrl.replace(/\/+$/, '')}/${encodeURIComponent(token)}`, {
                method: 'DELETE',
                contextToken: toValue(composableOptions.contextToken) ?? null,
                locale: toValue(composableOptions.locale) ?? null,
                fetchImpl: composableOptions.fetchImpl,
                onResponse: getPollResponseHook(),
            });
        } catch {
            // Best-effort release; server expires holds automatically.
        }
    }

    async function requestHold(
        value: ChoiceOptionValue,
        quantity = 1,
        isExpiryRetry = false,
    ): Promise<CapacityHold | null> {
        const holdsUrl = resolveHoldsUrl();
        if (disposed || !holdsUrl) {
            return null;
        }

        abortHold();
        const controller = new AbortController();
        holdAbort = controller;
        const seq = ++holdRequestSeq;
        lastHoldQuantity = Math.max(1, Math.floor(quantity));
        if (!isExpiryRetry) {
            holdRetryUsedForToken = false;
        }
        holding.value = true;
        error.value = null;
        errorCode.value = null;
        waitlistAvailable.value = false;

        try {
            const [botPayload, rawClearance] = await Promise.all([
                composableOptions.getBotPayload
                    ? composableOptions.getBotPayload()
                    : Promise.resolve(null),
                composableOptions.getBotClearance
                    ? composableOptions.getBotClearance()
                    : Promise.resolve(null),
            ]);
            const botClearance =
                typeof rawClearance === 'string' && rawClearance.length > 0 ? rawClearance : null;

            if (disposed || controller.signal.aborted || seq !== holdRequestSeq) {
                return null;
            }

            const contextToken = toValue(composableOptions.contextToken) ?? null;
            const body: Record<string, unknown> = {
                contextToken,
                field: fieldPath,
                value,
                quantity: lastHoldQuantity,
            };
            if (botPayload) {
                body._fb_bot = botPayload;
            }
            const res = await formFetch<CapacityHoldResponsePayload | undefined>(holdsUrl, {
                method: 'POST',
                body,
                contextToken,
                botClearance,
                locale: toValue(composableOptions.locale) ?? null,
                signal: controller.signal,
                fetchImpl: composableOptions.fetchImpl,
                onResponse: getPollResponseHook(),
            });

            if (!res || typeof res.holdToken !== 'string' || typeof res.expiresAt !== 'string') {
                return null;
            }

            if (disposed || controller.signal.aborted || seq !== holdRequestSeq) {
                void deleteHoldToken(res.holdToken);
                return null;
            }

            const nextHold: CapacityHold = {
                field: res.field || fieldPath,
                value: res.value,
                holdToken: res.holdToken,
                expiresAt: res.expiresAt,
            };

            holdAnnounced2Min = false;
            holdAnnouncedExpired = false;
            hold.value = nextHold;
            composableOptions.onHoldChanged?.({ path: fieldPath, hold: nextHold });

            if (isCapacityState(res.state)) {
                const nextRemaining =
                    typeof res.remaining === 'number' && Number.isFinite(res.remaining)
                        ? Math.floor(res.remaining)
                        : null;
                applyCapacityMap({
                    ...optionsMap.value,
                    [String(res.value)]: { state: res.state, remaining: nextRemaining },
                });
            }

            becameFullWarning.value = false;
            warningMessage.value = null;
            updateHoldCountdown();
            return nextHold;
        } catch (err) {
            if (disposed || isAbortError(err) || seq !== holdRequestSeq) {
                return null;
            }
            if (err instanceof FormHttpError && err.status === 409) {
                const payload = isPlainObject(err.payload) ? err.payload : null;
                const code = err.code ?? (typeof payload?.code === 'string' ? payload.code : null);
                if (code === 'capacity_full') {
                    const hasWaitlist = payload?.waitlist === true;
                    errorCode.value = 'capacity_full';
                    error.value = err.message;
                    waitlistAvailable.value = hasWaitlist;
                    hold.value = null;
                    clearHoldTickTimer();
                    holdRemainingMs.value = 0;
                    composableOptions.onHoldChanged?.({ path: fieldPath, hold: null });
                    optionsMap.value = {
                        ...optionsMap.value,
                        [String(value)]: {
                            state: hasWaitlist ? 'waitlist' : 'full',
                            remaining: 0,
                        },
                    };
                    becameFullWarning.value = true;
                    warningMessage.value = CAPACITY_BECAME_FULL_MESSAGE;
                    return null;
                }
            }
            if (err instanceof FormHttpError) {
                error.value = err.message;
                errorCode.value = err.code;
            } else {
                error.value = 'Unable to hold this option.';
            }
            return null;
        } finally {
            if (holdAbort === controller) {
                holdAbort = null;
            }
            if (!disposed) {
                holding.value = false;
            }
        }
    }

    async function releaseHold(): Promise<void> {
        holdRequestSeq += 1;
        abortHold();
        clearHoldTickTimer();
        const currentHold = hold.value;
        hold.value = null;
        holdRemainingMs.value = 0;
        holdAnnounced2Min = false;
        holdAnnouncedExpired = false;
        holdRetryUsedForToken = false;
        composableOptions.onHoldChanged?.({ path: fieldPath, hold: null });

        if (!currentHold || disposed) {
            return;
        }
        await deleteHoldToken(currentHold.holdToken);
    }

    function getOptionCapacity(value: ChoiceOptionValue): OptionCapacity | null {
        const key = String(value);
        return Object.hasOwn(optionsMap.value, key) ? (optionsMap.value[key] ?? null) : null;
    }

    function isOptionDisabled(value: ChoiceOptionValue): boolean {
        const spec = specRef.value;
        if (!spec || spec.whenFull !== 'disable') {
            return false;
        }
        return isCapacityOptionFull(getOptionCapacity(value));
    }

    function isOptionHidden(value: ChoiceOptionValue, isSelected: boolean): boolean {
        if (isSelected) {
            return false;
        }
        const spec = specRef.value;
        if (!spec || spec.whenFull !== 'hide') {
            return false;
        }
        return isCapacityOptionFull(getOptionCapacity(value));
    }

    function handleVisibilityChange(): void {
        if (disposed || typeof document === 'undefined') {
            return;
        }
        if (hold.value) {
            updateHoldCountdown();
        }
        if (isDocumentVisible()) {
            syncEchoSubscription();
            if (canPoll()) {
                void refresh().finally(() => {
                    if (canPoll()) {
                        scheduleNextPoll();
                    }
                });
            }
        } else {
            clearPollTimer();
            abortRefresh();
        }
    }

    function attachVisibilityListener(): void {
        if (!visibilityListenerAttached && typeof document !== 'undefined') {
            document.addEventListener('visibilitychange', handleVisibilityChange);
            visibilityListenerAttached = true;
        }
    }

    function detachVisibilityListener(): void {
        if (visibilityListenerAttached && typeof document !== 'undefined') {
            document.removeEventListener('visibilitychange', handleVisibilityChange);
            visibilityListenerAttached = false;
        }
    }

    watch(
        () => [specRef.value?.options] as const,
        ([nextOptions]) => {
            if (nextOptions) {
                optionsMap.value = normalizeCapacityMap(nextOptions);
                evaluateSelectedFullWarning();
            }
        },
    );

    watch(
        () => normalizeSelectedList(toValue(composableOptions.selectedValues)).join('\0'),
        () => {
            evaluateSelectedFullWarning();
        },
    );

    watch(
        () => [isVisibleRef.value, specRef.value?.broadcastChannel ?? null, specRef.value?.poll ?? false] as const,
        () => {
            if (disposed) {
                return;
            }
            syncEchoSubscription();
            if (canPoll()) {
                scheduleNextPoll();
            } else {
                clearPollTimer();
                abortRefresh();
            }
        },
        { immediate: true },
    );

    attachVisibilityListener();

    function dispose(): void {
        if (disposed) {
            return;
        }
        disposed = true;
        holdRequestSeq += 1;
        clearPollTimer();
        clearHoldTickTimer();
        abortRefresh();
        abortHold();
        leaveEchoChannel();
        detachVisibilityListener();
    }

    if (getCurrentScope()) {
        onScopeDispose(dispose);
    }

    return {
        options: readonly(optionsMap),
        hold: readonly(hold),
        holdRemainingMs: readonly(holdRemainingMs),
        holdRemainingText,
        holdAnnouncement: readonly(holdAnnouncement),
        loading: readonly(loading),
        holding: readonly(holding),
        polling: readonly(polling),
        echoConnected: readonly(echoConnected),
        error: readonly(error),
        errorCode: readonly(errorCode),
        waitlistAvailable: readonly(waitlistAvailable),
        becameFullWarning: readonly(becameFullWarning),
        warningMessage: readonly(warningMessage),
        getOptionCapacity,
        isOptionDisabled,
        isOptionHidden,
        refresh,
        requestHold,
        releaseHold,
        dispose,
    };
}
