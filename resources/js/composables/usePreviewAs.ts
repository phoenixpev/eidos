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
import { cloneValue, isPlainObject, isSafeKey } from '../engine/path';
import { sanitizeSameOriginUrl } from '../engine/urlSafety';
import type {
    PreviewAsChangedEventPayload,
    PreviewAsDiff,
    PreviewAsResponse,
    PreviewSubjectOption,
    PreviewSubjectsResponse,
    PreviewTarget,
} from '../types/dev-tooling';
import type { FormBuilderRuntime } from '../types/runtime';
import type { FormSchema } from '../types/schema';
import { useFormRuntime } from './context';

export interface UsePreviewAsOptions {
    endpoint?: MaybeRefOrGetter<string | null | undefined>;
    subjectsEndpoint?: MaybeRefOrGetter<string | null | undefined>;
    personas?: MaybeRefOrGetter<readonly PreviewSubjectOption[]>;
    allowRealUsers?: MaybeRefOrGetter<boolean>;
    onPreviewChange?: (payload: PreviewAsChangedEventPayload) => void;
    fetchImpl?: typeof fetch;
}

export interface UsePreviewAsReturn {
    personas: ComputedRef<readonly PreviewSubjectOption[]>;
    allowRealUsers: ComputedRef<boolean>;
    subjects: Readonly<Ref<readonly PreviewSubjectOption[]>>;
    searching: Readonly<Ref<boolean>>;
    loading: Readonly<Ref<boolean>>;
    active: Readonly<Ref<boolean>>;
    isReadOnlyPreview: ComputedRef<boolean>;
    targetKey: Readonly<Ref<string | null>>;
    targetLabel: Readonly<Ref<string | null>>;
    previewToken: Readonly<Ref<string | null>>;
    previewSchema: Readonly<Ref<FormSchema | null>>;
    diff: Readonly<Ref<PreviewAsDiff | null>>;
    error: Readonly<Ref<string | null>>;
    errorCode: Readonly<Ref<string | null>>;
    searchSubjects: (query: string, page?: number) => Promise<PreviewSubjectOption[]>;
    start: (target: PreviewTarget, label?: string) => Promise<PreviewAsResponse | null>;
    exit: () => void;
}

function targetIdentifier(target: PreviewTarget): string {
    return target.persona !== undefined ? `persona:${target.persona}` : `subject:${target.subjectId}`;
}

function scrubToken(message: string, token: string | null | undefined): string {
    if (!token || token.length < 4) {
        return message;
    }
    const encoded = encodeURIComponent(token);
    const scrubbed = encoded !== token ? message.split(encoded).join('[REDACTED]') : message;
    return scrubbed.split(token).join('[REDACTED]');
}

function snapshotValuesMap(values: Record<string, unknown>): Record<string, unknown> {
    const out: Record<string, unknown> = {};
    for (const [key, value] of Object.entries(values)) {
        if (!isSafeKey(key)) {
            continue;
        }
        out[key] = cloneValue(value);
    }
    return out;
}

function restoreValuesMap(
    runtime: FormBuilderRuntime,
    snapshot: Record<string, unknown>,
): void {
    const targetValues = runtime.values;
    for (const key of Object.keys(targetValues)) {
        if (!isSafeKey(key)) {
            continue;
        }
        if (!Object.prototype.hasOwnProperty.call(snapshot, key)) {
            delete targetValues[key];
        }
    }

    for (const [key, value] of Object.entries(snapshot)) {
        if (!isSafeKey(key)) {
            continue;
        }
        runtime.setValue(key, cloneValue(value), undefined, { source: 'system' });
    }
}

export function usePreviewAs(
    runtimeOrUndefined?: FormBuilderRuntime | null,
    options: UsePreviewAsOptions = {},
): UsePreviewAsReturn {
    const runtime = runtimeOrUndefined ?? useFormRuntime();

    const subjects = shallowRef<readonly PreviewSubjectOption[]>([]);
    const searching = shallowRef(false);
    const loading = shallowRef(false);
    const active = shallowRef(false);
    const targetKey = shallowRef<string | null>(null);
    const targetLabel = shallowRef<string | null>(null);
    const previewToken = shallowRef<string | null>(null);
    const previewSchema = shallowRef<FormSchema | null>(null);
    const diff = shallowRef<PreviewAsDiff | null>(null);
    const error = shallowRef<string | null>(null);
    const errorCode = shallowRef<string | null>(null);

    let viewerSnapshot: Record<string, unknown> | null = null;
    let viewerStep: string | null = null;
    let startAbort: AbortController | null = null;
    let searchAbort: AbortController | null = null;
    let startSeq = 0;
    let searchSeq = 0;
    let disposed = false;

    const personas = computed<readonly PreviewSubjectOption[]>(() => toValue(options.personas) ?? []);
    const allowRealUsers = computed<boolean>(() => toValue(options.allowRealUsers) ?? true);
    const isReadOnlyPreview = computed<boolean>(() => active.value);

    function dispose(): void {
        disposed = true;
        startSeq += 1;
        searchSeq += 1;
        startAbort?.abort();
        startAbort = null;
        searchAbort?.abort();
        searchAbort = null;
    }

    if (getCurrentScope()) {
        onScopeDispose(dispose);
    }

    function resolveSafeEndpoint(raw: string | null | undefined, label: string): string | null {
        if (!raw) {
            error.value = `No ${label} endpoint is configured for this form.`;
            errorCode.value = 'preview_invalid_target';
            return null;
        }
        const safe = sanitizeSameOriginUrl(raw);
        if (!safe) {
            error.value = `Invalid or cross-origin ${label} endpoint.`;
            errorCode.value = 'preview_invalid_target';
            return null;
        }
        return safe;
    }

    async function searchSubjects(query: string, page = 1): Promise<PreviewSubjectOption[]> {
        if (!allowRealUsers.value) {
            subjects.value = [];
            return [];
        }

        const safeBase = resolveSafeEndpoint(toValue(options.subjectsEndpoint), 'subject search');
        if (!safeBase) {
            subjects.value = [];
            return [];
        }

        searchAbort?.abort();
        const controller = new AbortController();
        searchAbort = controller;
        const seq = ++searchSeq;

        searching.value = true;
        error.value = null;
        errorCode.value = null;

        const separator = safeBase.includes('?') ? '&' : '?';
        const url = `${safeBase}${separator}search=${encodeURIComponent(query)}&page=${encodeURIComponent(String(Math.max(1, page)))}`;
        const contextToken = runtime.contextToken.value;

        try {
            // Sends token exclusively via canonical X-Form-Context-Token header (never query string).
            const response = await formFetch<PreviewSubjectsResponse>(url, {
                method: 'GET',
                contextToken,
                signal: controller.signal,
                fetchImpl: options.fetchImpl,
            });

            if (disposed || seq !== searchSeq) {
                return [];
            }

            const items = Array.isArray(response?.data)
                ? response.data.filter(
                      (item): item is PreviewSubjectOption =>
                          isPlainObject(item) &&
                          typeof item.id === 'string' &&
                          typeof item.label === 'string',
                  )
                : [];
            subjects.value = items;
            return items;
        } catch (err) {
            if (disposed || seq !== searchSeq || isAbortError(err)) {
                return [];
            }
            const message =
                err instanceof Error && err.message.trim().length > 0
                    ? scrubToken(err.message, contextToken)
                    : 'Unable to search preview subjects.';
            error.value = message;
            errorCode.value = err instanceof FormHttpError ? err.code : null;
            subjects.value = [];
            return [];
        } finally {
            if (searchAbort === controller) {
                searchAbort = null;
            }
            if (!disposed && seq === searchSeq) {
                searching.value = false;
            }
        }
    }

    async function start(
        target: PreviewTarget,
        label?: string,
    ): Promise<PreviewAsResponse | null> {
        const hasPersona = typeof target.persona === 'string' && target.persona.trim().length > 0;
        const hasSubject = typeof target.subjectId === 'string' && target.subjectId.trim().length > 0;
        if (hasPersona === hasSubject) {
            error.value = 'Specify exactly one preview target (persona or subjectId).';
            errorCode.value = 'preview_invalid_target';
            return null;
        }

        const safeEndpoint = resolveSafeEndpoint(toValue(options.endpoint), 'preview-as');
        if (!safeEndpoint) {
            return null;
        }

        startAbort?.abort();
        const controller = new AbortController();
        startAbort = controller;
        const seq = ++startSeq;

        loading.value = true;
        error.value = null;
        errorCode.value = null;

        // Snapshot viewer state once before entering preview mode so chained preview switches restore cleanly.
        if (!active.value) {
            viewerSnapshot = snapshotValuesMap(runtime.values);
            viewerStep = runtime.activeStep.value;
        }

        const currentValues = snapshotValuesMap(viewerSnapshot ?? runtime.values);
        const contextToken = runtime.contextToken.value;
        const body = {
            contextToken,
            ...(hasPersona ? { persona: target.persona } : { subjectId: target.subjectId }),
            values: currentValues,
        };

        try {
            const response = await formFetch<PreviewAsResponse>(safeEndpoint, {
                method: 'POST',
                contextToken,
                body,
                signal: controller.signal,
                fetchImpl: options.fetchImpl,
            });

            if (disposed || seq !== startSeq) {
                return null;
            }

            if (
                !response ||
                !isPlainObject(response.schema) ||
                typeof response.previewToken !== 'string' ||
                !isPlainObject(response.diff)
            ) {
                throw new Error('Preview response was missing schema, previewToken, or diff.');
            }

            const id = targetIdentifier(target);
            const resolvedLabel =
                label?.trim() ||
                (hasPersona
                    ? personas.value.find((p) => p.id === target.persona)?.label ?? target.persona
                    : subjects.value.find((s) => s.id === target.subjectId)?.label ?? target.subjectId);

            active.value = true;
            targetKey.value = id;
            targetLabel.value = resolvedLabel ?? id;
            previewToken.value = response.previewToken;
            previewSchema.value = response.schema;
            diff.value = {
                hiddenForSubject: Array.isArray(response.diff.hiddenForSubject)
                    ? response.diff.hiddenForSubject
                    : [],
                visibleOnlyForSubject: Array.isArray(response.diff.visibleOnlyForSubject)
                    ? response.diff.visibleOnlyForSubject
                    : [],
                readonlyForSubject: Array.isArray(response.diff.readonlyForSubject)
                    ? response.diff.readonlyForSubject
                    : [],
                featureDifferences: isPlainObject(response.diff.featureDifferences)
                    ? response.diff.featureDifferences
                    : {},
                ...(Array.isArray(response.diff.notes) ? { notes: response.diff.notes } : {}),
            };

            options.onPreviewChange?.({ active: true, target: id });
            return response;
        } catch (err) {
            if (disposed || seq !== startSeq || isAbortError(err)) {
                return null;
            }
            if (!active.value) {
                viewerSnapshot = null;
                viewerStep = null;
            }
            const message =
                err instanceof Error && err.message.trim().length > 0
                    ? scrubToken(err.message, contextToken)
                    : 'Unable to start preview mode.';
            error.value = message;
            errorCode.value = err instanceof FormHttpError ? err.code : null;
            return null;
        } finally {
            if (startAbort === controller) {
                startAbort = null;
            }
            if (!disposed && seq === startSeq) {
                loading.value = false;
            }
        }
    }

    function exit(): void {
        startSeq += 1;
        startAbort?.abort();
        startAbort = null;

        const wasActive = active.value;
        const snapshot = viewerSnapshot;
        const previousStep = viewerStep;

        viewerSnapshot = null;
        viewerStep = null;
        active.value = false;
        loading.value = false;
        targetKey.value = null;
        targetLabel.value = null;
        previewToken.value = null;
        previewSchema.value = null;
        diff.value = null;
        error.value = null;
        errorCode.value = null;

        if (snapshot !== null) {
            restoreValuesMap(runtime, snapshot);
        }
        if (previousStep !== null && runtime.activeStep.value !== previousStep) {
            void runtime.goToStep(previousStep, { skipValidation: true });
        }

        if (wasActive) {
            options.onPreviewChange?.({ active: false, target: null });
        }
    }

    return {
        personas,
        allowRealUsers,
        subjects: computed(() => subjects.value),
        searching: computed(() => searching.value),
        loading: computed(() => loading.value),
        active: computed(() => active.value),
        isReadOnlyPreview,
        targetKey: computed(() => targetKey.value),
        targetLabel: computed(() => targetLabel.value),
        previewToken: computed(() => previewToken.value),
        previewSchema: computed(() => previewSchema.value),
        diff: computed(() => diff.value),
        error: computed(() => error.value),
        errorCode: computed(() => errorCode.value),
        searchSubjects,
        start,
        exit,
    };
}
