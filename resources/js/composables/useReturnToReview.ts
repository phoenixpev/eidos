import {
    computed,
    getCurrentScope,
    onScopeDispose,
    readonly,
    shallowRef,
    toValue,
    type ComputedRef,
    type MaybeRefOrGetter,
    type Ref,
} from 'vue';
import { isEmptyValue } from '../engine/evaluateCondition';
import { cloneValue, deleteByPathMutable, getByPath, isPlainObject } from '../engine/path';
import { buildQueryParamUrl } from '../engine/urlSafety';
import type { ReturnToReviewState, ReviewReturnMode, UxEmitEvent } from '../types/ux';

export interface ReviewStepDescriptor {
    name: string;
    visible: boolean;
    requiredFieldPaths: string[];
}

export type ReturnDestination =
    | { kind: 'step'; stepName: string; actionLabel: string }
    | { kind: 'review'; origin: string; fieldPath: string };

export interface EnterReturnToReviewOptions {
    origin?: string;
    stepName?: string | null;
    values: Record<string, unknown>;
    isDirty?: boolean;
}

export interface UseReturnToReviewOptions {
    origin?: MaybeRefOrGetter<string>;
    returnMode?: MaybeRefOrGetter<ReviewReturnMode>;
    returnLabel?: MaybeRefOrGetter<string>;
    cancelRestoresSnapshot?: MaybeRefOrGetter<boolean>;
    excludedSnapshotPaths?: MaybeRefOrGetter<readonly string[]>;
    visibleSteps?: MaybeRefOrGetter<readonly ReviewStepDescriptor[]>;
    getCurrentValues?: () => Record<string, unknown>;
    getErrors?: () => Record<string, string[]>;
    restoreValues?: (snapshot: Record<string, unknown>, wasDirty: boolean) => void;
    validateCurrentStep?: () => Promise<boolean>;
    navigateToStep?: (stepName: string) => void | Promise<void>;
    navigateToReview?: (origin: string, fieldPath: string) => void | Promise<void>;
    emitEvent?: UxEmitEvent;
}

export interface UseReturnToReviewReturn {
    active: ComputedRef<boolean>;
    state: Readonly<Ref<ReturnToReviewState | null>>;
    hasSnapshot: ComputedRef<boolean>;
    returnLabel: ComputedRef<string>;
    nextDestination: ComputedRef<ReturnDestination | null>;
    announcement: Readonly<Ref<string>>;
    enter: (fieldPath: string, opts: EnterReturnToReviewOptions) => ReturnToReviewState;
    cancel: () => void;
    complete: (currentStepName?: string | null) => Promise<ReturnDestination | null>;
    clear: () => void;
}

interface SnapshotEntry {
    values: Record<string, unknown>;
    wasDirty: boolean;
}

let snapshotCounter = 0;

function createSnapshotId(): string {
    if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
        return crypto.randomUUID();
    }
    snapshotCounter += 1;
    return `snap-${Date.now()}-${snapshotCounter}`;
}

function readReturnStateFromLocation(): ReturnToReviewState | null {
    if (typeof window === 'undefined') {
        return null;
    }
    const rawState: unknown = window.history?.state;
    const candidate = isPlainObject(rawState) && isPlainObject(rawState.fbReturnToReview)
        ? rawState.fbReturnToReview
        : undefined;
    if (
        candidate &&
        candidate.returnTo === 'review' &&
        typeof candidate.origin === 'string' &&
        typeof candidate.fieldPath === 'string' &&
        typeof candidate.snapshotId === 'string'
    ) {
        return {
            returnTo: 'review',
            origin: candidate.origin,
            fieldPath: candidate.fieldPath,
            snapshotId: candidate.snapshotId,
        };
    }

    const params = new URLSearchParams(window.location.search);
    if (params.get('return') === 'review') {
        const focus = params.get('focus') ?? '';
        return {
            returnTo: 'review',
            origin: 'review',
            fieldPath: focus,
            snapshotId: '',
        };
    }
    return null;
}

function pushReturnHistory(meta: ReturnToReviewState | null, stepName?: string | null): void {
    if (typeof window === 'undefined' || !window.history) {
        return;
    }
    let nextUrl = buildQueryParamUrl(
        window.location.href,
        'return',
        meta ? 'review' : null,
    );
    if (nextUrl === null) {
        return;
    }
    nextUrl = buildQueryParamUrl(nextUrl, 'focus', meta ? meta.fieldPath : null);
    if (nextUrl === null) {
        return;
    }
    if (stepName !== undefined) {
        nextUrl = buildQueryParamUrl(nextUrl, 'step', stepName);
        if (nextUrl === null) {
            return;
        }
    }
    const baseState =
        typeof window.history.state === 'object' && window.history.state !== null
            ? { ...(window.history.state as Record<string, unknown>) }
            : {};
    if (meta) {
        // Store only non-sensitive metadata in history.state; values live strictly in memory.
        baseState.fbReturnToReview = {
            returnTo: meta.returnTo,
            origin: meta.origin,
            fieldPath: meta.fieldPath,
            snapshotId: meta.snapshotId,
        };
        window.history.pushState(baseState, '', nextUrl);
    } else {
        delete baseState.fbReturnToReview;
        window.history.replaceState(baseState, '', nextUrl);
    }
}

export function useReturnToReview(
    options: UseReturnToReviewOptions = {},
): UseReturnToReviewReturn {
    // Strictly in-memory map keyed by snapshotId; never serialized into history.state.
    const snapshots = new Map<string, SnapshotEntry>();
    const state = shallowRef<ReturnToReviewState | null>(readReturnStateFromLocation());
    const announcement = shallowRef<string>('');
    const visitedViaSteps: string[] = [];

    const active = computed<boolean>(() => state.value !== null);
    const hasSnapshot = computed<boolean>(() => {
        const id = state.value?.snapshotId;
        return typeof id === 'string' && id.length > 0 && snapshots.has(id);
    });
    const returnLabel = computed<string>(() => {
        const custom = toValue(options.returnLabel);
        return typeof custom === 'string' && custom.trim().length > 0
            ? custom.trim()
            : 'Save and return to check your answers';
    });

    function computeNextStep(currentStepName?: string | null): ReturnDestination | null {
        const current = state.value;
        if (!current) {
            return null;
        }
        const mode = toValue(options.returnMode) ?? 'via_new_questions';
        if (mode === 'direct') {
            return { kind: 'review', origin: current.origin, fieldPath: current.fieldPath };
        }

        const steps = (toValue(options.visibleSteps) ?? []).filter((step) => step.visible);
        const values = options.getCurrentValues?.() ?? {};
        const errors = options.getErrors?.() ?? {};
        const startIdx = currentStepName
            ? steps.findIndex((step) => step.name === currentStepName)
            : -1;

        for (let i = startIdx + 1; i < steps.length; i += 1) {
            const step = steps[i];
            if (!step || step.name === current.origin) {
                continue;
            }
            const needsAttention = step.requiredFieldPaths.some((path) => {
                const fieldErrors = errors[path];
                if (Array.isArray(fieldErrors) && fieldErrors.length > 0) {
                    return true;
                }
                return isEmptyValue(getByPath(values, path, null));
            });
            if (needsAttention) {
                return { kind: 'step', stepName: step.name, actionLabel: 'Continue' };
            }
        }

        return { kind: 'review', origin: current.origin, fieldPath: current.fieldPath };
    }

    const nextDestination = computed<ReturnDestination | null>(() => computeNextStep(null));

    const onPopState = (): void => {
        state.value = readReturnStateFromLocation();
    };

    if (getCurrentScope() && typeof window !== 'undefined') {
        window.addEventListener('popstate', onPopState);
        onScopeDispose(() => {
            window.removeEventListener('popstate', onPopState);
            snapshots.clear();
        });
    }

    function enter(fieldPath: string, opts: EnterReturnToReviewOptions): ReturnToReviewState {
        const origin = opts.origin ?? toValue(options.origin) ?? 'review';
        const snapshotId = createSnapshotId();
        const cloned = cloneValue(opts.values);
        const excluded = toValue(options.excludedSnapshotPaths) ?? [];
        for (const path of excluded) {
            deleteByPathMutable(cloned, path);
        }

        snapshots.set(snapshotId, {
            values: cloned,
            wasDirty: opts.isDirty === true,
        });
        visitedViaSteps.length = 0;

        const nextState: ReturnToReviewState = {
            returnTo: 'review',
            origin,
            fieldPath,
            snapshotId,
        };
        state.value = nextState;
        pushReturnHistory(nextState, opts.stepName);
        options.emitEvent?.('review-change-start', { field: fieldPath });
        return nextState;
    }

    function clear(): void {
        const current = state.value;
        if (current?.snapshotId) {
            snapshots.delete(current.snapshotId);
        }
        state.value = null;
        visitedViaSteps.length = 0;
        pushReturnHistory(null);
    }

    function cancel(): void {
        const current = state.value;
        if (!current) {
            return;
        }
        const shouldRestore = toValue(options.cancelRestoresSnapshot) !== false;
        const entry = current.snapshotId ? snapshots.get(current.snapshotId) : undefined;
        if (shouldRestore && entry && options.restoreValues) {
            options.restoreValues(cloneValue(entry.values), entry.wasDirty);
        }
        const field = current.fieldPath;
        const origin = current.origin;
        clear();
        options.emitEvent?.('review-change-cancel', { field });
        void options.navigateToReview?.(origin, field);
    }

    async function complete(currentStepName?: string | null): Promise<ReturnDestination | null> {
        const current = state.value;
        if (!current) {
            return null;
        }
        if (options.validateCurrentStep) {
            const valid = await options.validateCurrentStep();
            if (!valid) {
                return null;
            }
        }

        const destination = computeNextStep(currentStepName);
        if (!destination) {
            return null;
        }

        if (destination.kind === 'step') {
            if (!visitedViaSteps.includes(destination.stepName)) {
                visitedViaSteps.push(destination.stepName);
            }
            await options.navigateToStep?.(destination.stepName);
            return destination;
        }

        const field = current.fieldPath;
        const viaSteps = [...visitedViaSteps];
        clear();
        announcement.value = 'Your answers have been updated';
        options.emitEvent?.('review-change-complete', { field, viaSteps });
        await options.navigateToReview?.(destination.origin, field);
        return destination;
    }

    return {
        active,
        state: readonly(state),
        hasSnapshot,
        returnLabel,
        nextDestination,
        announcement: readonly(announcement),
        enter,
        cancel,
        complete,
        clear,
    };
}
