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
import { cloneValue, deepEqual } from '../engine/path';

export interface FormHistoryController {
    canUndo: ComputedRef<boolean>;
    canRedo: ComputedRef<boolean>;
    undoCount: ComputedRef<number>;
    redoCount: ComputedRef<number>;
    undo: () => boolean;
    redo: () => boolean;
    record: () => void;
    recordImmediate: () => void;
    clear: (baseline?: Record<string, unknown>) => void;
}

export interface UseFormHistoryOptions {
    getSnapshot: () => Record<string, unknown>;
    applySnapshot: (snapshot: Record<string, unknown>) => void;
    enabled?: MaybeRefOrGetter<boolean>;
    maxEntries?: MaybeRefOrGetter<number>;
    debounceMs?: MaybeRefOrGetter<number>;
}

const MIN_MAX_ENTRIES = 1;
const MAX_MAX_ENTRIES = 200;
const DEFAULT_MAX_ENTRIES = 50;

const MIN_DEBOUNCE_MS = 0;
const MAX_DEBOUNCE_MS = 5000;
const DEFAULT_DEBOUNCE_MS = 300;

function clampMaxEntries(value: number | undefined): number {
    if (value === undefined || !Number.isFinite(value)) {
        return DEFAULT_MAX_ENTRIES;
    }
    return Math.min(MAX_MAX_ENTRIES, Math.max(MIN_MAX_ENTRIES, Math.floor(value)));
}

function clampDebounceMs(value: number | undefined): number {
    if (value === undefined || !Number.isFinite(value)) {
        return DEFAULT_DEBOUNCE_MS;
    }
    return Math.min(MAX_DEBOUNCE_MS, Math.max(MIN_DEBOUNCE_MS, Math.round(value)));
}

export function useFormHistory(options: UseFormHistoryOptions): FormHistoryController {
    const past: Record<string, unknown>[] = [];
    const future: Record<string, unknown>[] = [];
    let present: Record<string, unknown> = cloneValue(options.getSnapshot());

    const undoCountRef = shallowRef<number>(0);
    const redoCountRef = shallowRef<number>(0);

    let debounceTimer: ReturnType<typeof setTimeout> | null = null;
    let isApplying = false;
    let disposed = false;

    const isEnabled = (): boolean => toValue(options.enabled) ?? true;
    const getMaxEntries = (): number => clampMaxEntries(toValue(options.maxEntries));
    const getDebounceMs = (): number => clampDebounceMs(toValue(options.debounceMs));

    const undoCount = computed<number>(() => undoCountRef.value);
    const redoCount = computed<number>(() => redoCountRef.value);
    const canUndo = computed<boolean>(() => isEnabled() && undoCountRef.value > 0);
    const canRedo = computed<boolean>(() => isEnabled() && redoCountRef.value > 0);

    function syncCounts(): void {
        undoCountRef.value = past.length;
        redoCountRef.value = future.length;
    }

    function clearTimer(): void {
        if (debounceTimer !== null) {
            clearTimeout(debounceTimer);
            debounceTimer = null;
        }
    }

    function enforceStackLimit(stack: Record<string, unknown>[]): void {
        const limit = getMaxEntries();
        while (stack.length > limit) {
            stack.shift();
        }
    }

    function commitSnapshot(): void {
        clearTimer();
        if (disposed || !isEnabled() || isApplying) {
            return;
        }

        const next = cloneValue(options.getSnapshot());
        if (deepEqual(next, present)) {
            return;
        }

        past.push(present);
        enforceStackLimit(past);
        present = next;
        future.length = 0;
        syncCounts();
    }

    function record(): void {
        if (disposed || !isEnabled() || isApplying) {
            return;
        }

        clearTimer();
        const delay = getDebounceMs();
        if (delay <= 0) {
            commitSnapshot();
            return;
        }

        debounceTimer = setTimeout(() => {
            debounceTimer = null;
            commitSnapshot();
        }, delay);
    }

    function recordImmediate(): void {
        commitSnapshot();
    }

    function undo(): boolean {
        if (disposed || !isEnabled() || isApplying) {
            return false;
        }

        if (debounceTimer !== null) {
            commitSnapshot();
        }

        const target = past.pop();
        if (!target) {
            return false;
        }

        future.push(present);
        enforceStackLimit(future);
        present = target;
        syncCounts();

        isApplying = true;
        try {
            options.applySnapshot(cloneValue(target));
        } finally {
            isApplying = false;
        }

        return true;
    }

    function redo(): boolean {
        if (disposed || !isEnabled() || isApplying) {
            return false;
        }

        if (debounceTimer !== null) {
            commitSnapshot();
        }

        const target = future.pop();
        if (!target) {
            return false;
        }

        past.push(present);
        enforceStackLimit(past);
        present = target;
        syncCounts();

        isApplying = true;
        try {
            options.applySnapshot(cloneValue(target));
        } finally {
            isApplying = false;
        }

        return true;
    }

    function clear(baseline?: Record<string, unknown>): void {
        clearTimer();
        past.length = 0;
        future.length = 0;
        present = cloneValue(baseline ?? options.getSnapshot());
        syncCounts();
    }

    watch(isEnabled, (enabled) => {
        if (!enabled) {
            clearTimer();
        }
    });

    if (getCurrentScope()) {
        onScopeDispose(() => {
            disposed = true;
            clearTimer();
        });
    }

    return {
        canUndo,
        canRedo,
        undoCount,
        redoCount,
        undo,
        redo,
        record,
        recordImmediate,
        clear,
    };
}
