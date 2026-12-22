export const TIMER_START_HEADER = 'X-Form-Timer-Start' as const;
export const TIMER_EXPIRED_HEADER = 'X-Form-Timer-Expired' as const;

export type TimerStatus =
    | 'pending'
    | 'running'
    | 'paused'
    | 'expired'
    | 'committed'
    | 'submitted';

export type TimerScope = 'form' | `step:${string}`;

export type TimerOnExpire = 'auto_submit' | 'lock' | 'warn_only' | 'lock_and_advance';

export type TimerStartMode = 'render' | 'start_button' | 'first_interaction';

export type TimerVisualState =
    | 'pending'
    | 'running'
    | 'paused'
    | 'warning'
    | 'critical'
    | 'expired'
    | 'committed'
    | 'submitted';

export interface TimerExtensionSpec {
    seconds: number;
    remaining: number;
    promptSeconds: number;
}

export interface TimerPauseSpec {
    remainingPauses: number;
    remainingSeconds: number;
}

export interface TimerState {
    id: string;
    scope: TimerScope;
    status: TimerStatus;
    startedAt: string | null;
    deadlineAt: string | null;
    durationSeconds: number;
    multiplier: number;
    onExpire: TimerOnExpire;
    warnAt: readonly number[];
    graceSeconds: number;
    extension: TimerExtensionSpec | null;
    pause: TimerPauseSpec | null;
    essential: boolean;
}

export interface TimerFormSpec {
    startOn: TimerStartMode;
    adjustable: { maxMultiplier: number } | null;
    timers: TimerState[];
    baseEndpoint?: string | null;
}

export interface TimerSyncResponse {
    timers: TimerState[];
    serverNow?: string;
}

export interface TimerCommitStepResponse {
    committedAt: string;
    timer: TimerState;
}

export interface TimerStartedEventPayload {
    scope: TimerScope;
    timer: TimerState;
}

export interface TimerWarningEventPayload {
    scope: TimerScope;
    remainingSeconds: number;
}

export interface TimerExtendedEventPayload {
    scope: TimerScope;
    timer: TimerState;
}

export interface TimerPausedEventPayload {
    scope: TimerScope;
    timer: TimerState;
}

export interface TimerResumedEventPayload {
    scope: TimerScope;
    timer: TimerState;
}

export interface TimerExpiredEventPayload {
    scope: TimerScope;
    onExpire: TimerOnExpire;
}
