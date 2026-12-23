import {
    computed,
    getCurrentScope,
    onScopeDispose,
    shallowRef,
    toValue,
    watch,
    type ComputedRef,
    type MaybeRefOrGetter,
} from 'vue';
import type { SubmissionFormContext } from '../types/submissions';

export interface UseEditWindowOptions {
    intervalMs?: number;
}

export interface UseEditWindowReturn {
    editableUntil: ComputedRef<string | null>;
    remainingMs: ComputedRef<number>;
    remaining: ComputedRef<string>;
    isOpen: ComputedRef<boolean>;
}

const DEFAULT_TICK_MS = 60_000;

function formatRemaining(ms: number): string {
    if (ms <= 0) {
        return 'Closed';
    }
    const totalMinutes = Math.ceil(ms / 60_000);
    if (totalMinutes < 60) {
        return totalMinutes === 1 ? '1 minute' : `${totalMinutes} minutes`;
    }
    const totalHours = Math.floor(totalMinutes / 60);
    const minutes = totalMinutes % 60;
    if (totalHours < 24) {
        return minutes > 0 ? `${totalHours}h ${minutes}m` : `${totalHours}h`;
    }
    const days = Math.floor(totalHours / 24);
    const hours = totalHours % 24;
    return hours > 0 ? `${days}d ${hours}h` : `${days}d`;
}

export function useEditWindow(
    submissionMeta: MaybeRefOrGetter<Pick<SubmissionFormContext, 'editableUntil'> | null | undefined>,
    options: UseEditWindowOptions = {},
): UseEditWindowReturn {
    const nowMs = shallowRef(Date.now());
    const tickMs = options.intervalMs ?? DEFAULT_TICK_MS;
    let timer: ReturnType<typeof setInterval> | null = null;

    const editableUntil = computed<string | null>(() => {
        const raw = toValue(submissionMeta)?.editableUntil;
        return typeof raw === 'string' && raw.trim().length > 0 ? raw.trim() : null;
    });

    const deadlineMs = computed<number | null>(() => {
        if (!editableUntil.value) {
            return null;
        }
        const parsed = Date.parse(editableUntil.value);
        return Number.isFinite(parsed) ? parsed : null;
    });

    const remainingMs = computed<number>(() => {
        if (deadlineMs.value === null) {
            return 0;
        }
        return Math.max(0, deadlineMs.value - nowMs.value);
    });

    const isOpen = computed<boolean>(() => deadlineMs.value !== null && remainingMs.value > 0);
    const remaining = computed<string>(() => formatRemaining(remainingMs.value));

    function stopTimer(): void {
        if (timer !== null) {
            clearInterval(timer);
            timer = null;
        }
    }

    function startTimer(): void {
        stopTimer();
        if (deadlineMs.value === null || deadlineMs.value <= Date.now()) {
            return;
        }
        timer = setInterval(() => {
            nowMs.value = Date.now();
            if (deadlineMs.value !== null && nowMs.value >= deadlineMs.value) {
                stopTimer();
            }
        }, tickMs);
    }

    watch(
        editableUntil,
        () => {
            nowMs.value = Date.now();
            startTimer();
        },
        { immediate: true },
    );

    if (getCurrentScope()) {
        onScopeDispose(() => {
            stopTimer();
        });
    }

    return {
        editableUntil,
        remainingMs,
        remaining,
        isOpen,
    };
}
