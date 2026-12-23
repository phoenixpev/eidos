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
import { isPlainObject } from '../engine/path';
import { sanitizeSameOriginUrl } from '../engine/urlSafety';
import type {
    TimerCommitStepResponse,
    TimerExpiredEventPayload,
    TimerExtendedEventPayload,
    TimerFormSpec,
    TimerPausedEventPayload,
    TimerResumedEventPayload,
    TimerScope,
    TimerStartedEventPayload,
    TimerState,
    TimerStatus,
    TimerSyncResponse,
    TimerVisualState,
    TimerWarningEventPayload,
} from '../types/timer';
import { parseServerTimeHeader } from './useSessionRecovery';

export const MIN_EXTENSION_PROMPT_SECONDS = 20 as const;
export const FINAL_ASSERTIVE_THRESHOLD_SECONDS = 60 as const;

export interface UseFormTimerOptions {
    spec: MaybeRefOrGetter<TimerFormSpec | null | undefined>;
    contextToken?: MaybeRefOrGetter<string | null | undefined>;
    baseEndpoint?: MaybeRefOrGetter<string | null | undefined>;
    locale?: MaybeRefOrGetter<string | null | undefined>;
    engineNow?: () => number;
    serverClockSkewMs?: MaybeRefOrGetter<number | undefined>;
    broadcastChannelName?: string | null;
    fetchImpl?: typeof fetch;
    onServerTime?: (rawHeader: string | null, rttMs?: number) => void;
    onStarted?: (payload: TimerStartedEventPayload) => void;
    onWarning?: (payload: TimerWarningEventPayload) => void;
    onExtended?: (payload: TimerExtendedEventPayload) => void;
    onPaused?: (payload: TimerPausedEventPayload) => void;
    onResumed?: (payload: TimerResumedEventPayload) => void;
    onExpired?: (payload: TimerExpiredEventPayload) => void;
}

export interface UseFormTimerReturn {
    timers: Readonly<Ref<readonly TimerState[]>>;
    primaryTimer: ComputedRef<TimerState | null>;
    syncing: Readonly<Ref<boolean>>;
    pendingAction: Readonly<Ref<boolean>>;
    error: Readonly<Ref<string | null>>;
    errorCode: Readonly<Ref<string | null>>;
    politeAnnouncement: Readonly<Ref<string>>;
    assertiveAnnouncement: Readonly<Ref<string>>;
    extensionPromptScope: ComputedRef<TimerScope | null>;
    getTimer: (scope?: TimerScope) => TimerState | null;
    remainingMs: (scope?: TimerScope) => number;
    formattedRemaining: (scope?: TimerScope) => string;
    status: (scope?: TimerScope) => TimerStatus | null;
    visualState: (scope?: TimerScope) => TimerVisualState;
    isExpired: (scope?: TimerScope) => boolean;
    sync: () => Promise<readonly TimerState[]>;
    start: (scope?: TimerScope, adjustMultiplier?: number | null) => Promise<TimerState | null>;
    pause: (scope?: TimerScope) => Promise<TimerState | null>;
    resume: (scope?: TimerScope) => Promise<TimerState | null>;
    extend: (scope?: TimerScope) => Promise<TimerState | null>;
    commitStep: (
        scope: TimerScope,
        values: Record<string, unknown>,
    ) => Promise<TimerCommitStepResponse | null>;
    dismissExtensionPrompt: (scope?: TimerScope) => void;
    dispose: () => void;
}

export function formatTimerDuration(ms: number): string {
    const totalSeconds = Math.max(0, Math.ceil(Number.isFinite(ms) ? ms / 1000 : 0));
    const hours = Math.floor(totalSeconds / 3600);
    const minutes = Math.floor((totalSeconds % 3600) / 60);
    const seconds = totalSeconds % 60;
    if (hours > 0) {
        return `${hours}:${String(minutes).padStart(2, '0')}:${String(seconds).padStart(2, '0')}`;
    }
    return `${String(minutes).padStart(2, '0')}:${String(seconds).padStart(2, '0')}`;
}

export function formatRemainingAnnouncement(seconds: number): string {
    const clamped = Math.max(0, Math.floor(Number.isFinite(seconds) ? seconds : 0));
    if (clamped === 0) {
        return 'Time has expired.';
    }
    if (clamped >= 3600) {
        const hours = Math.floor(clamped / 3600);
        const mins = Math.floor((clamped % 3600) / 60);
        const hourLabel = hours === 1 ? '1 hour' : `${hours} hours`;
        if (mins === 0) {
            return `${hourLabel} remaining.`;
        }
        return `${hourLabel} ${mins === 1 ? '1 minute' : `${mins} minutes`} remaining.`;
    }
    if (clamped >= 60) {
        const mins = Math.floor(clamped / 60);
        const secs = clamped % 60;
        const minLabel = mins === 1 ? '1 minute' : `${mins} minutes`;
        if (secs === 0) {
            return `${minLabel} remaining.`;
        }
        return `${minLabel} ${secs === 1 ? '1 second' : `${secs} seconds`} remaining.`;
    }
    return clamped === 1 ? '1 second remaining.' : `${clamped} seconds remaining.`;
}

export function getEffectivePromptSeconds(timer: TimerState): number {
    if (!timer.extension) {
        return 0;
    }
    return Math.max(MIN_EXTENSION_PROMPT_SECONDS, Math.floor(timer.extension.promptSeconds));
}

export function computeTimerVisualState(
    timer: TimerState,
    remainingMs: number,
): TimerVisualState {
    if (timer.status === 'submitted') {
        return 'submitted';
    }
    if (timer.status === 'committed') {
        return 'committed';
    }
    if (timer.status === 'paused') {
        return 'paused';
    }
    if (timer.status === 'pending') {
        return 'pending';
    }
    if (timer.status === 'expired' || remainingMs <= 0) {
        return 'expired';
    }
    const remainingSec = Math.ceil(remainingMs / 1000);
    if (remainingSec <= FINAL_ASSERTIVE_THRESHOLD_SECONDS) {
        return 'critical';
    }
    if (timer.warnAt.some((threshold) => remainingSec <= threshold)) {
        return 'warning';
    }
    return 'running';
}

function normalizeEndpointJoin(base: string, suffix: string): string | null {
    const cleanBase = base.split('?')[0]?.replace(/\/+$/, '') ?? '';
    if (!cleanBase) {
        return null;
    }
    return sanitizeSameOriginUrl(suffix ? `${cleanBase}/${suffix}` : cleanBase);
}

function isTimerStateLike(raw: unknown): raw is TimerState {
    return (
        isPlainObject(raw) &&
        typeof raw.id === 'string' &&
        typeof raw.scope === 'string' &&
        typeof raw.status === 'string'
    );
}

export function useFormTimer(options: UseFormTimerOptions): UseFormTimerReturn {
    const specRef = computed<TimerFormSpec | null>(() => toValue(options.spec) ?? null);
    const timers = shallowRef<readonly TimerState[]>([]);
    const syncing = shallowRef<boolean>(false);
    const pendingAction = shallowRef<boolean>(false);
    let activePendingActions = 0;
    const error = shallowRef<string | null>(null);
    const errorCode = shallowRef<string | null>(null);
    const politeAnnouncement = shallowRef<string>('');
    const assertiveAnnouncement = shallowRef<string>('');
    const dismissedPromptKeys = shallowRef<ReadonlySet<string>>(new Set());

    const localSkewMs = shallowRef<number>(0);

    function getEngineNow(): number {
        if (options.engineNow) {
            return options.engineNow();
        }
        const externalSkew =
            options.serverClockSkewMs !== undefined ? toValue(options.serverClockSkewMs) : undefined;
        const skew =
            typeof externalSkew === 'number' && Number.isFinite(externalSkew)
                ? externalSkew
                : localSkewMs.value;
        return Date.now() + skew;
    }

    const nowTick = shallowRef<number>(getEngineNow());

    const announcedThresholds = new Map<string, Set<number>>();
    const assertiveFiredForKey = new Set<string>();
    const expiredFiredForKey = new Set<string>();
    const pausedFrozenRemainingMs = new Map<string, number>();
    const activeControllers = new Set<AbortController>();

    let tickTimer: ReturnType<typeof setTimeout> | null = null;
    let channel: BroadcastChannel | null = null;
    let listenersAttached = false;
    let disposed = false;

    function timerKey(timer: TimerState): string {
        return `${timer.id}|${timer.deadlineAt ?? 'none'}`;
    }

    function resolveBaseUrl(): string | null {
        const raw =
            options.baseEndpoint !== undefined
                ? toValue(options.baseEndpoint)
                : specRef.value?.baseEndpoint ?? null;
        return sanitizeSameOriginUrl(raw);
    }

    function getTimer(scope: TimerScope = 'form'): TimerState | null {
        return timers.value.find((timer) => timer.scope === scope) ?? null;
    }

    function computeRemainingForTimer(timer: TimerState, referenceNow: number): number {
        if (timer.status === 'expired' || timer.status === 'submitted' || timer.status === 'committed') {
            return 0;
        }
        if (timer.status === 'pending') {
            return Math.max(0, Math.round(timer.durationSeconds * timer.multiplier * 1000));
        }
        if (timer.status === 'paused') {
            const frozen = pausedFrozenRemainingMs.get(timer.id);
            if (frozen !== undefined) {
                return frozen;
            }
            if (timer.deadlineAt) {
                const parsed = Date.parse(timer.deadlineAt);
                if (Number.isFinite(parsed)) {
                    return Math.max(0, parsed - referenceNow);
                }
            }
            return Math.max(0, Math.round(timer.durationSeconds * timer.multiplier * 1000));
        }
        if (!timer.deadlineAt) {
            return Math.max(0, Math.round(timer.durationSeconds * timer.multiplier * 1000));
        }
        const deadlineMs = Date.parse(timer.deadlineAt);
        if (!Number.isFinite(deadlineMs)) {
            return 0;
        }
        return Math.max(0, deadlineMs - referenceNow);
    }

    function remainingMs(scope: TimerScope = 'form'): number {
        const timer = getTimer(scope);
        if (!timer) {
            return 0;
        }
        return computeRemainingForTimer(timer, nowTick.value);
    }

    function formattedRemaining(scope: TimerScope = 'form'): string {
        return formatTimerDuration(remainingMs(scope));
    }

    function status(scope: TimerScope = 'form'): TimerStatus | null {
        return getTimer(scope)?.status ?? null;
    }

    function visualState(scope: TimerScope = 'form'): TimerVisualState {
        const timer = getTimer(scope);
        if (!timer) {
            return 'pending';
        }
        return computeTimerVisualState(timer, computeRemainingForTimer(timer, nowTick.value));
    }

    function isExpired(scope: TimerScope = 'form'): boolean {
        const timer = getTimer(scope);
        if (!timer) {
            return false;
        }
        if (timer.status === 'expired') {
            return true;
        }
        return timer.status === 'running' && computeRemainingForTimer(timer, nowTick.value) <= 0;
    }

    const primaryTimer = computed<TimerState | null>(() => {
        return timers.value.find((timer) => timer.scope === 'form') ?? timers.value[0] ?? null;
    });

    const extensionPromptScope = computed<TimerScope | null>(() => {
        const now = nowTick.value;
        for (const timer of timers.value) {
            if (
                timer.status !== 'running' ||
                !timer.extension ||
                timer.extension.remaining <= 0
            ) {
                continue;
            }
            const key = timerKey(timer);
            if (dismissedPromptKeys.value.has(key)) {
                continue;
            }
            const remaining = computeRemainingForTimer(timer, now);
            const promptMs = getEffectivePromptSeconds(timer) * 1000;
            if (remaining > 0 && remaining <= promptMs) {
                return timer.scope;
            }
        }
        return null;
    });

    function dismissExtensionPrompt(scope: TimerScope = 'form'): void {
        const timer = getTimer(scope);
        if (!timer) {
            return;
        }
        const next = new Set(dismissedPromptKeys.value);
        next.add(timerKey(timer));
        dismissedPromptKeys.value = next;
    }

    function clearTickTimer(): void {
        if (tickTimer !== null) {
            clearTimeout(tickTimer);
            tickTimer = null;
        }
    }

    function evaluateTimers(): void {
        const now = getEngineNow();
        nowTick.value = now;

        for (const timer of timers.value) {
            if (timer.status !== 'running') {
                continue;
            }
            const remMs = computeRemainingForTimer(timer, now);
            const key = timerKey(timer);

            if (remMs <= 0) {
                if (!expiredFiredForKey.has(key)) {
                    expiredFiredForKey.add(key);
                    assertiveFiredForKey.add(key);
                    assertiveAnnouncement.value = formatRemainingAnnouncement(0);
                    options.onExpired?.({ scope: timer.scope, onExpire: timer.onExpire });
                }
                continue;
            }

            const remSeconds = Math.ceil(remMs / 1000);
            const seen = announcedThresholds.get(key) ?? new Set<number>();
            const sorted = [...timer.warnAt]
                .filter((val) => Number.isFinite(val) && val > 0)
                .sort((a, b) => b - a);

            let mostUrgentCrossed: number | null = null;
            for (const threshold of sorted) {
                if (remSeconds <= threshold && !seen.has(threshold)) {
                    seen.add(threshold);
                    mostUrgentCrossed = threshold;
                }
            }
            announcedThresholds.set(key, seen);

            if (mostUrgentCrossed !== null) {
                const message = formatRemainingAnnouncement(mostUrgentCrossed);
                if (
                    mostUrgentCrossed <= FINAL_ASSERTIVE_THRESHOLD_SECONDS &&
                    !assertiveFiredForKey.has(key)
                ) {
                    assertiveFiredForKey.add(key);
                    assertiveAnnouncement.value = message;
                } else {
                    politeAnnouncement.value = message;
                }
                options.onWarning?.({ scope: timer.scope, remainingSeconds: mostUrgentCrossed });
            }
        }
    }

    function scheduleNextTick(): void {
        clearTickTimer();
        if (disposed) {
            return;
        }
        const hasRunning = timers.value.some((timer) => timer.status === 'running');
        if (!hasRunning) {
            return;
        }
        const now = getEngineNow();
        const msIntoSecond = ((now % 1000) + 1000) % 1000;
        const delay = 1000 - msIntoSecond;
        tickTimer = setTimeout(() => {
            tickTimer = null;
            if (disposed) {
                return;
            }
            evaluateTimers();
            scheduleNextTick();
        }, Math.max(50, delay));
    }

    function upsertTimer(updated: TimerState, broadcast = true): void {
        const prev = getTimer(updated.scope);
        if (updated.status === 'paused' && prev) {
            pausedFrozenRemainingMs.set(
                updated.id,
                computeRemainingForTimer(prev, getEngineNow()),
            );
        } else if (updated.status !== 'paused') {
            pausedFrozenRemainingMs.delete(updated.id);
        }

        const idx = timers.value.findIndex((item) => item.scope === updated.scope);
        if (idx === -1) {
            timers.value = [...timers.value, updated];
        } else {
            const copy = [...timers.value];
            copy[idx] = updated;
            timers.value = copy;
        }

        evaluateTimers();
        scheduleNextTick();

        if (broadcast && channel) {
            try {
                channel.postMessage({ type: 'timer_updated', timer: updated });
            } catch {
                // Ignore cross-tab channel posting errors.
            }
        }
    }

    function replaceAllTimers(next: readonly TimerState[]): void {
        timers.value = [...next];
        evaluateTimers();
        scheduleNextTick();
    }

    function createServerTimeHook(): (response: Response) => void {
        const sentAtLocal = Date.now();
        return (response: Response) => {
            const rawHeader = readResponseHeader(response.headers, SERVER_TIME_HEADER);
            if (rawHeader === null) {
                return;
            }
            const rttMs = Math.max(0, Date.now() - sentAtLocal);
            const serverMs = parseServerTimeHeader(rawHeader);
            if (serverMs !== null) {
                const midpointLocalMs = sentAtLocal + rttMs / 2;
                localSkewMs.value = Math.round(serverMs - midpointLocalMs);
            }
            options.onServerTime?.(rawHeader, rttMs);
            if (!disposed) {
                evaluateTimers();
            }
        };
    }

    function registerController(): AbortController {
        const controller = new AbortController();
        activeControllers.add(controller);
        return controller;
    }

    function releaseController(controller: AbortController): void {
        activeControllers.delete(controller);
    }

    async function sync(): Promise<readonly TimerState[]> {
        const base = resolveBaseUrl();
        if (disposed || !base) {
            return timers.value;
        }
        const url = normalizeEndpointJoin(base, '');
        if (!url) {
            return timers.value;
        }

        const controller = registerController();
        syncing.value = true;
        error.value = null;
        errorCode.value = null;

        try {
            const res = await formFetch<TimerSyncResponse | undefined>(url, {
                method: 'GET',
                contextToken: toValue(options.contextToken) ?? null,
                locale: toValue(options.locale) ?? null,
                signal: controller.signal,
                fetchImpl: options.fetchImpl,
                onResponse: createServerTimeHook(),
            });

            if (disposed || controller.signal.aborted || !res || !Array.isArray(res.timers)) {
                return timers.value;
            }
            replaceAllTimers(res.timers.filter(isTimerStateLike));
            return timers.value;
        } catch (err) {
            if (disposed || isAbortError(err)) {
                return timers.value;
            }
            if (err instanceof FormHttpError) {
                errorCode.value = err.code;
                error.value = err.message;
            } else {
                error.value = 'Unable to sync timer state.';
            }
            return timers.value;
        } finally {
            releaseController(controller);
            if (!disposed) {
                syncing.value = false;
            }
        }
    }

    function beginPendingAction(): void {
        activePendingActions += 1;
        pendingAction.value = true;
    }

    function endPendingAction(): void {
        activePendingActions = Math.max(0, activePendingActions - 1);
        if (!disposed) {
            pendingAction.value = activePendingActions > 0;
        }
    }

    async function postTimerAction(
        suffix: string,
        bodyPayload: Record<string, unknown>,
    ): Promise<TimerState | null> {
        const base = resolveBaseUrl();
        if (disposed || !base) {
            return null;
        }
        const url = normalizeEndpointJoin(base, suffix);
        if (!url) {
            return null;
        }

        const controller = registerController();
        beginPendingAction();
        error.value = null;
        errorCode.value = null;

        try {
            const contextToken = toValue(options.contextToken) ?? null;
            const res = await formFetch<TimerState | undefined>(url, {
                method: 'POST',
                body: { contextToken, ...bodyPayload },
                contextToken,
                locale: toValue(options.locale) ?? null,
                signal: controller.signal,
                fetchImpl: options.fetchImpl,
                onResponse: createServerTimeHook(),
            });

            if (disposed || controller.signal.aborted || !isTimerStateLike(res)) {
                return null;
            }
            upsertTimer(res);
            return res;
        } catch (err) {
            if (disposed || isAbortError(err)) {
                return null;
            }
            if (err instanceof FormHttpError) {
                errorCode.value = err.code;
                error.value = err.message;
                if (suffix === 'resume' && err.code === 'pause_budget_exhausted') {
                    // Server auto-resumes when the pause budget is exhausted.
                    void sync();
                }
            } else {
                error.value = 'Unable to update timer.';
            }
            return null;
        } finally {
            releaseController(controller);
            endPendingAction();
        }
    }

    async function start(
        scope: TimerScope = 'form',
        adjustMultiplier?: number | null,
    ): Promise<TimerState | null> {
        const payload: Record<string, unknown> = { scope };
        if (typeof adjustMultiplier === 'number' && Number.isFinite(adjustMultiplier)) {
            payload.adjustMultiplier = adjustMultiplier;
        }
        const updated = await postTimerAction('start', payload);
        if (updated) {
            options.onStarted?.({ scope: updated.scope, timer: updated });
        }
        return updated;
    }

    async function pause(scope: TimerScope = 'form'): Promise<TimerState | null> {
        const timer = getTimer(scope);
        if (!timer) {
            return null;
        }
        const updated = await postTimerAction('pause', { timerId: timer.id });
        if (updated) {
            options.onPaused?.({ scope: updated.scope, timer: updated });
        }
        return updated;
    }

    async function resume(scope: TimerScope = 'form'): Promise<TimerState | null> {
        const timer = getTimer(scope);
        if (!timer) {
            return null;
        }
        const updated = await postTimerAction('resume', { timerId: timer.id });
        if (updated) {
            options.onResumed?.({ scope: updated.scope, timer: updated });
        }
        return updated;
    }

    async function extend(scope: TimerScope = 'form'): Promise<TimerState | null> {
        const timer = getTimer(scope);
        if (!timer) {
            return null;
        }
        const updated = await postTimerAction('extend', { timerId: timer.id });
        if (updated) {
            politeAnnouncement.value = 'Extra time added.';
            options.onExtended?.({ scope: updated.scope, timer: updated });
        }
        return updated;
    }

    async function commitStep(
        scope: TimerScope,
        values: Record<string, unknown>,
    ): Promise<TimerCommitStepResponse | null> {
        const timer = getTimer(scope);
        const base = resolveBaseUrl();
        if (disposed || !timer || !base) {
            return null;
        }
        const url = normalizeEndpointJoin(base, 'commit-step');
        if (!url) {
            return null;
        }

        const controller = registerController();
        beginPendingAction();
        error.value = null;
        errorCode.value = null;

        try {
            const contextToken = toValue(options.contextToken) ?? null;
            const res = await formFetch<TimerCommitStepResponse | undefined>(url, {
                method: 'POST',
                body: { contextToken, timerId: timer.id, values },
                contextToken,
                locale: toValue(options.locale) ?? null,
                signal: controller.signal,
                fetchImpl: options.fetchImpl,
                onResponse: createServerTimeHook(),
            });

            if (disposed || controller.signal.aborted || !res || !isTimerStateLike(res.timer)) {
                return null;
            }
            upsertTimer(res.timer);
            return res;
        } catch (err) {
            if (disposed || isAbortError(err)) {
                return null;
            }
            if (err instanceof FormHttpError) {
                errorCode.value = err.code;
                error.value = err.message;
            } else {
                error.value = 'Unable to save step.';
            }
            return null;
        } finally {
            releaseController(controller);
            endPendingAction();
        }
    }

    function handleVisibilityChange(): void {
        if (disposed || typeof document === 'undefined') {
            return;
        }
        evaluateTimers();
        scheduleNextTick();
        if (document.visibilityState === 'visible' && resolveBaseUrl()) {
            void sync();
        }
    }

    function handleOnline(): void {
        if (disposed) {
            return;
        }
        evaluateTimers();
        scheduleNextTick();
        if (resolveBaseUrl()) {
            void sync();
        }
    }

    function attachListeners(): void {
        if (listenersAttached) {
            return;
        }
        if (typeof document !== 'undefined') {
            document.addEventListener('visibilitychange', handleVisibilityChange);
        }
        if (typeof window !== 'undefined') {
            window.addEventListener('online', handleOnline);
        }
        listenersAttached = true;
    }

    function detachListeners(): void {
        if (!listenersAttached) {
            return;
        }
        if (typeof document !== 'undefined') {
            document.removeEventListener('visibilitychange', handleVisibilityChange);
        }
        if (typeof window !== 'undefined') {
            window.removeEventListener('online', handleOnline);
        }
        listenersAttached = false;
    }

    function setupBroadcastChannel(): void {
        if (
            !options.broadcastChannelName ||
            typeof BroadcastChannel === 'undefined' ||
            typeof window === 'undefined'
        ) {
            return;
        }
        try {
            channel = new BroadcastChannel(options.broadcastChannelName);
            channel.onmessage = (event: MessageEvent<unknown>) => {
                if (disposed || !isPlainObject(event.data)) {
                    return;
                }
                if (event.data.type === 'timer_updated' && isTimerStateLike(event.data.timer)) {
                    upsertTimer(event.data.timer, false);
                }
            };
        } catch {
            channel = null;
        }
    }

    watch(
        () => specRef.value?.timers,
        (nextTimers) => {
            if (nextTimers && !disposed && timers.value.length === 0) {
                replaceAllTimers(nextTimers);
            }
        },
        { immediate: true },
    );

    attachListeners();
    setupBroadcastChannel();

    function dispose(): void {
        if (disposed) {
            return;
        }
        disposed = true;
        activePendingActions = 0;
        pendingAction.value = false;
        clearTickTimer();
        detachListeners();
        for (const controller of activeControllers) {
            controller.abort();
        }
        activeControllers.clear();
        if (channel) {
            try {
                channel.close();
            } catch {
                // Ignore close failures during teardown.
            }
            channel = null;
        }
    }

    if (getCurrentScope()) {
        onScopeDispose(dispose);
    }

    return {
        timers: readonly(timers),
        primaryTimer,
        syncing: readonly(syncing),
        pendingAction: readonly(pendingAction),
        error: readonly(error),
        errorCode: readonly(errorCode),
        politeAnnouncement: readonly(politeAnnouncement),
        assertiveAnnouncement: readonly(assertiveAnnouncement),
        extensionPromptScope,
        getTimer,
        remainingMs,
        formattedRemaining,
        status,
        visualState,
        isExpired,
        sync,
        start,
        pause,
        resume,
        extend,
        commitStep,
        dismissExtensionPrompt,
        dispose,
    };
}
