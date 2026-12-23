import {
    computed,
    getCurrentScope,
    onScopeDispose,
    shallowRef,
    toValue,
    type ComputedRef,
    type MaybeRefOrGetter,
    type Ref,
} from 'vue';
import { FormHttpError, formFetch, isAbortError } from '../engine/http';
import { sanitizeSameOriginUrl } from '../engine/urlSafety';
import type {
    SubmissionDetail,
    TransitionFieldComment,
    TransitionOption,
    TransitionRequest,
} from '../types/submissions';

export interface UseSubmissionTransitionsOptions {
    formKey?: string;
    endpoint?: string;
    fetchImpl?: typeof fetch;
    onSuccess?: (result: { transition: string; status?: string; lockVersion?: number }) => void;
    onConflict?: () => void;
}

export interface TransitionApplyInput {
    comment?: string;
    fieldComments?: TransitionFieldComment[];
    lockVersion?: number;
}

export interface UseSubmissionTransitionsReturn {
    options: ComputedRef<TransitionOption[]>;
    processing: Readonly<Ref<boolean>>;
    activeTransition: Readonly<Ref<string | null>>;
    error: Readonly<Ref<string | null>>;
    conflict: Readonly<Ref<boolean>>;
    apply: (name: string, payload?: TransitionApplyInput) => Promise<boolean>;
    clearError: () => void;
}

export function useSubmissionTransitions(
    detailSource: MaybeRefOrGetter<SubmissionDetail>,
    optionsSource: MaybeRefOrGetter<TransitionOption[]> = [],
    config: UseSubmissionTransitionsOptions = {},
): UseSubmissionTransitionsReturn {
    const processing = shallowRef(false);
    const activeTransition = shallowRef<string | null>(null);
    const error = shallowRef<string | null>(null);
    const conflict = shallowRef(false);

    let activeAbort: AbortController | null = null;
    let disposed = false;

    const options = computed<TransitionOption[]>(() => toValue(optionsSource));

    function resolveEndpoint(): string | null {
        if (config.endpoint) {
            return sanitizeSameOriginUrl(config.endpoint);
        }
        const detail = toValue(detailSource);
        const formKey = config.formKey ?? '';
        if (!formKey || !detail.id) {
            return null;
        }
        return sanitizeSameOriginUrl(
            `/form-builder/admin/inbox/${encodeURIComponent(formKey)}/submissions/${encodeURIComponent(detail.id)}/transitions`,
        );
    }

    async function apply(name: string, payload: TransitionApplyInput = {}): Promise<boolean> {
        const endpoint = resolveEndpoint();
        if (!endpoint) {
            error.value = 'Transition endpoint is not configured.';
            return false;
        }

        if (activeAbort) {
            activeAbort.abort();
        }
        const controller = new AbortController();
        activeAbort = controller;

        processing.value = true;
        activeTransition.value = name;
        error.value = null;
        conflict.value = false;

        const detail = toValue(detailSource);
        const body: TransitionRequest = {
            transition: name,
            lockVersion: payload.lockVersion ?? detail.lockVersion,
            ...(payload.comment !== undefined ? { comment: payload.comment } : {}),
            ...(payload.fieldComments && payload.fieldComments.length > 0
                ? { fieldComments: payload.fieldComments }
                : {}),
        };

        try {
            const response = await formFetch<{
                submission?: { status?: string; lockVersion?: number };
            } | undefined>(endpoint, {
                method: 'POST',
                body,
                signal: controller.signal,
                fetchImpl: config.fetchImpl,
            });
            if (disposed || controller.signal.aborted) {
                return false;
            }
            config.onSuccess?.({
                transition: name,
                status: response?.submission?.status,
                lockVersion: response?.submission?.lockVersion,
            });
            return true;
        } catch (cause) {
            if (disposed || isAbortError(cause)) {
                return false;
            }
            if (cause instanceof FormHttpError && cause.status === 409) {
                conflict.value = true;
                error.value = 'This submission changed since you opened it.';
                config.onConflict?.();
                return false;
            }
            error.value =
                cause instanceof FormHttpError
                    ? cause.message
                    : 'Unable to apply transition.';
            return false;
        } finally {
            if (activeAbort === controller) {
                activeAbort = null;
                if (!disposed) {
                    processing.value = false;
                    activeTransition.value = null;
                }
            }
        }
    }

    function clearError(): void {
        error.value = null;
        conflict.value = false;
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
        options,
        processing,
        activeTransition,
        error,
        conflict,
        apply,
        clearError,
    };
}
