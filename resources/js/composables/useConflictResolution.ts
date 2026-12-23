import {
    computed,
    getCurrentScope,
    onScopeDispose,
    readonly,
    shallowRef,
    toValue,
    type ComputedRef,
    type DeepReadonly,
    type MaybeRefOrGetter,
    type Ref,
} from 'vue';
import { formFetch, FormHttpError, isAbortError } from '../engine/http';
import { cloneValue } from '../engine/path';
import { sanitizeSameOriginUrl } from '../engine/urlSafety';
import type { ActionableErrorPayload } from '../types/schema';
import type {
    ConflictChoice,
    ConflictField,
    ConflictPayload,
    ConflictResolutionMap,
    FormConflictsConfig,
    UxEmitEvent,
} from '../types/ux';

export const CONFLICT_RESOLUTION_KEY = '_fb_conflict_resolution' as const;

export function isOptimisticLockConflict(
    actionableErrors?: Record<string, ActionableErrorPayload[]> | null,
    httpStatus?: number | null,
): boolean {
    if (httpStatus === 409) {
        return true;
    }
    const formErrors = actionableErrors?._form;
    if (!Array.isArray(formErrors)) {
        return false;
    }
    return formErrors.some((entry) => entry.code === 'optimistic_lock_conflict');
}

export interface ConflictApplyPayload {
    resolutionToken: string;
    resolutionMap: ConflictResolutionMap;
    editedValues: Record<string, unknown>;
    displayUpdates: Record<string, unknown>;
}

export interface ConflictApplyResult {
    ok: boolean;
    unresolved: string[];
}

export interface UseConflictResolutionOptions {
    config: MaybeRefOrGetter<FormConflictsConfig | null | undefined>;
    getContextToken: () => string;
    getLocale?: () => string | null | undefined;
    getMineValues: () => Record<string, unknown>;
    getBaseValues?: () => Record<string, unknown> | undefined;
    onApplyValues?: (updates: Record<string, unknown>) => void;
    onResubmit?: (payload: ConflictApplyPayload) => Promise<void>;
    onNoConflict?: () => void;
    onDiscard?: () => void;
    onCreateNew?: () => void;
    fetchImpl?: typeof fetch;
    emitEvent?: UxEmitEvent;
}

export interface UseConflictResolutionReturn {
    open: Readonly<Ref<boolean>>;
    loading: Readonly<Ref<boolean>>;
    submitting: Readonly<Ref<boolean>>;
    error: Readonly<Ref<string | null>>;
    conflict: Readonly<Ref<DeepReadonly<ConflictPayload> | null>>;
    subjectDeleted: Readonly<Ref<boolean>>;
    canCreateNew: ComputedRef<boolean>;
    choices: Readonly<Ref<Record<string, ConflictChoice>>>;
    editedValues: Readonly<Ref<Record<string, unknown>>>;
    conflictFields: ComputedRef<ConflictField[]>;
    autoMergedFields: ComputedRef<ConflictField[]>;
    unresolved: ComputedRef<ConflictField[]>;
    submitAttempted: Readonly<Ref<boolean>>;
    loadConflict: (preserveChoices?: boolean) => Promise<boolean>;
    choose: (path: string, choice: ConflictChoice) => void;
    setEditedValue: (path: string, value: unknown) => void;
    apply: () => Promise<ConflictApplyResult>;
    close: () => void;
    discard: () => void;
    createAsNew: () => void;
}

export function useConflictResolution(
    options: UseConflictResolutionOptions,
): UseConflictResolutionReturn {
    const open = shallowRef<boolean>(false);
    const loading = shallowRef<boolean>(false);
    const submitting = shallowRef<boolean>(false);
    const error = shallowRef<string | null>(null);
    const conflict = shallowRef<ConflictPayload | null>(null);
    const subjectDeleted = shallowRef<boolean>(false);
    const submitAttempted = shallowRef<boolean>(false);
    const choices = shallowRef<Record<string, ConflictChoice>>({});
    const editedValues = shallowRef<Record<string, unknown>>({});

    let activeController: AbortController | null = null;

    const config = computed<FormConflictsConfig | null>(() => toValue(options.config) ?? null);
    const canCreateNew = computed<boolean>(() => config.value?.supportsCreateFromConflict === true);

    const conflictFields = computed<ConflictField[]>(
        () => conflict.value?.fields.filter((field) => field.status === 'conflict') ?? [],
    );

    const autoMergedFields = computed<ConflictField[]>(
        () => conflict.value?.fields.filter((field) => field.status !== 'conflict') ?? [],
    );

    const unresolved = computed<ConflictField[]>(() =>
        conflictFields.value.filter((field) => choices.value[field.path] === undefined),
    );

    function abortInFlight(): void {
        if (activeController) {
            activeController.abort();
            activeController = null;
        }
    }

    if (getCurrentScope()) {
        onScopeDispose(() => {
            abortInFlight();
        });
    }

    function seedChoices(payload: ConflictPayload, preserveChoices: boolean): void {
        const autoMerge = config.value?.autoMerge !== false;
        const nextChoices: Record<string, ConflictChoice> = {};
        const nextEdited: Record<string, unknown> = {};

        for (const field of payload.fields) {
            const prevChoice = choices.value[field.path];
            if (preserveChoices && prevChoice !== undefined) {
                nextChoices[field.path] = prevChoice;
                if (field.path in editedValues.value) {
                    nextEdited[field.path] = cloneValue(editedValues.value[field.path]);
                }
                continue;
            }
            if (autoMerge) {
                if (field.status === 'theirs_only' || field.status === 'same_change') {
                    nextChoices[field.path] = 'theirs';
                } else if (field.status === 'mine_only') {
                    nextChoices[field.path] = 'mine';
                }
            } else if (field.suggested) {
                nextChoices[field.path] = field.suggested;
            }
        }

        choices.value = nextChoices;
        editedValues.value = nextEdited;
    }

    async function loadConflict(preserveChoices = false): Promise<boolean> {
        const endpointRaw = config.value?.endpoint;
        const endpoint = sanitizeSameOriginUrl(endpointRaw);
        if (!endpoint) {
            error.value = 'Conflict resolution endpoint is unavailable.';
            return false;
        }

        abortInFlight();
        const controller = new AbortController();
        activeController = controller;

        loading.value = true;
        error.value = null;
        subjectDeleted.value = false;
        submitAttempted.value = false;

        try {
            const response = await formFetch<{ conflict: ConflictPayload }>(endpoint, {
                method: 'POST',
                contextToken: options.getContextToken(),
                locale: options.getLocale?.() ?? undefined,
                body: {
                    contextToken: options.getContextToken(),
                    mine: options.getMineValues(),
                    ...(options.getBaseValues ? { base: options.getBaseValues() } : {}),
                },
                signal: controller.signal,
                fetchImpl: options.fetchImpl,
            });

            if (controller.signal.aborted) {
                return false;
            }

            const payload = response.conflict;
            conflict.value = payload;
            seedChoices(payload, preserveChoices);
            open.value = true;
            options.emitEvent?.('conflict-detected', {
                fields: payload.fields.length,
            });
            return true;
        } catch (err) {
            if (isAbortError(err)) {
                return false;
            }
            if (err instanceof FormHttpError) {
                if (err.status === 409 && err.code === 'no_conflict') {
                    conflict.value = null;
                    open.value = false;
                    options.onNoConflict?.();
                    return false;
                }
                if (err.status === 410 && err.code === 'subject_deleted') {
                    subjectDeleted.value = true;
                    conflict.value = null;
                    open.value = true;
                    return false;
                }
                if (err.status === 403 && err.code === 'preview_token_read_only') {
                    error.value = 'Conflicts cannot be resolved in preview mode.';
                    return false;
                }
            }
            error.value = err instanceof Error ? err.message : 'Unable to load conflict details.';
            return false;
        } finally {
            if (activeController === controller) {
                activeController = null;
                loading.value = false;
            }
        }
    }

    function choose(path: string, choice: ConflictChoice): void {
        const field = conflict.value?.fields.find((item) => item.path === path);
        if (!field) {
            return;
        }
        if (choice === 'edit' && (!field.editable || field.masked)) {
            return;
        }
        choices.value = {
            ...choices.value,
            [path]: choice,
        };
        if (choice === 'edit' && !(path in editedValues.value)) {
            editedValues.value = {
                ...editedValues.value,
                [path]: cloneValue(field.mine ?? ''),
            };
        }
    }

    function setEditedValue(path: string, value: unknown): void {
        editedValues.value = {
            ...editedValues.value,
            [path]: cloneValue(value),
        };
    }

    async function apply(): Promise<ConflictApplyResult> {
        const current = conflict.value;
        if (!current || submitting.value) {
            return { ok: false, unresolved: [] };
        }

        submitAttempted.value = true;
        const remaining = unresolved.value.map((field) => field.path);
        if (remaining.length > 0) {
            return { ok: false, unresolved: remaining };
        }

        const resolutionMap: ConflictResolutionMap = {};
        const displayUpdates: Record<string, unknown> = {};
        const editedOut: Record<string, unknown> = {};
        let mineCount = 0;
        let theirsCount = 0;
        let editedCount = 0;

        for (const field of current.fields) {
            const choice = choices.value[field.path] ?? 'mine';
            if (choice === 'theirs') {
                resolutionMap[field.path] = 'theirs';
                theirsCount += 1;
                // Never apply or expose masked values locally.
                if (!field.masked) {
                    displayUpdates[field.path] = cloneValue(field.theirs);
                }
            } else if (choice === 'edit') {
                resolutionMap[field.path] = 'mine';
                editedCount += 1;
                const val = cloneValue(editedValues.value[field.path] ?? field.mine);
                editedOut[field.path] = val;
                displayUpdates[field.path] = val;
            } else {
                resolutionMap[field.path] = 'mine';
                mineCount += 1;
                displayUpdates[field.path] = cloneValue(field.mine);
            }
        }

        options.onApplyValues?.(displayUpdates);

        submitting.value = true;
        error.value = null;
        try {
            await options.onResubmit?.({
                resolutionToken: current.resolutionToken,
                resolutionMap,
                editedValues: editedOut,
                displayUpdates,
            });
            options.emitEvent?.('conflict-resolved', {
                mine: mineCount,
                theirs: theirsCount,
                edited: editedCount,
            });
            open.value = false;
            conflict.value = null;
            return { ok: true, unresolved: [] };
        } catch (err) {
            if (
                err instanceof FormHttpError &&
                (err.status === 419 || err.code === 'context_token_expired')
            ) {
                await loadConflict(true);
                return { ok: false, unresolved: [] };
            }
            error.value = err instanceof Error ? err.message : 'Unable to resubmit changes.';
            return { ok: false, unresolved: [] };
        } finally {
            submitting.value = false;
        }
    }

    function close(): void {
        abortInFlight();
        open.value = false;
    }

    function discard(): void {
        close();
        conflict.value = null;
        subjectDeleted.value = false;
        options.onDiscard?.();
    }

    function createAsNew(): void {
        if (!canCreateNew.value) {
            return;
        }
        close();
        conflict.value = null;
        subjectDeleted.value = false;
        options.onCreateNew?.();
    }

    return {
        open: readonly(open),
        loading: readonly(loading),
        submitting: readonly(submitting),
        error: readonly(error),
        conflict: readonly(conflict),
        subjectDeleted: readonly(subjectDeleted),
        canCreateNew,
        choices: readonly(choices),
        editedValues: readonly(editedValues),
        conflictFields,
        autoMergedFields,
        unresolved,
        submitAttempted: readonly(submitAttempted),
        loadConflict,
        choose,
        setEditedValue,
        apply,
        close,
        discard,
        createAsNew,
    };
}
