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
import { getByPath, isPlainObject, resolveFieldPath } from '../engine/path';
import { collectRedactedPaths, isPathRedacted } from '../engine/redact';
import { sanitizeSameOriginUrl } from '../engine/urlSafety';
import type {
    AiClassifyResponse,
    AiErrorCode,
    AiFieldState,
    AiRunSubmitMeta,
    AiSuggestConfig,
    AiSuggestionAppliedPayload,
    AiSuggestionItem,
    AiSuggestionReceivedPayload,
} from '../types/ai';
import type { FormBuilderRuntime, RepeaterRowScope } from '../types/runtime';
import type { FieldSchema } from '../types/schema';
import { useFormRuntime } from './context';

export interface UseAiSuggestionsOptions {
    path: MaybeRefOrGetter<string>;
    config: MaybeRefOrGetter<AiSuggestConfig | null | undefined>;
    field?: MaybeRefOrGetter<FieldSchema | undefined>;
    rowScope?: MaybeRefOrGetter<RepeaterRowScope | null>;
    disabled?: MaybeRefOrGetter<boolean>;
    readonly?: MaybeRefOrGetter<boolean>;
    consentGranted?: MaybeRefOrGetter<boolean>;
    runtime?: FormBuilderRuntime;
    fetchImpl?: typeof fetch;
    onApply?: (value: string | number, item: AiSuggestionItem, runId: string) => void;
    onSuggestionReceived?: (payload: AiSuggestionReceivedPayload) => void;
    onSuggestionApplied?: (payload: AiSuggestionAppliedPayload) => void;
}

export interface UseAiSuggestionsReturn {
    /** AI suggestions always require explicit human confirmation before mutating form state. */
    readonly requiresConfirmation: true;
    state: Readonly<Ref<AiFieldState>>;
    loading: ComputedRef<boolean>;
    suggestions: Readonly<Ref<readonly AiSuggestionItem[]>>;
    runId: Readonly<Ref<string | null>>;
    truncated: Readonly<Ref<boolean>>;
    error: Readonly<Ref<string | null>>;
    errorCode: Readonly<Ref<AiErrorCode | null>>;
    consentAccepted: ComputedRef<boolean>;
    consentRequired: ComputedRef<boolean>;
    lastAppliedValue: Readonly<Ref<string | number | null>>;
    grantConsent: () => void;
    revokeConsent: () => void;
    suggest: () => Promise<AiSuggestionItem[]>;
    applySuggestion: (item: AiSuggestionItem) => boolean;
    dismiss: () => void;
    buildAiRunMeta: () => AiRunSubmitMeta | null;
}

function coerceSourceText(raw: unknown): string {
    if (typeof raw === 'string') {
        return raw.trim();
    }
    if (raw === null || raw === undefined) {
        return '';
    }
    if (typeof raw === 'number' || typeof raw === 'boolean') {
        return String(raw).trim();
    }
    return '';
}

function toAiErrorCode(code: string | null): AiErrorCode | null {
    switch (code) {
        case 'preview_token_read_only':
        case 'ai_not_permitted':
        case 'ai_not_configured':
        case 'ai_source_blocked':
        case 'ai_source_empty':
        case 'ai_capability_unsupported':
        case 'ai_unavailable':
        case 'ai_consent_required':
        case 'scan_pending':
        case 'scan_failed':
        case 'upload_invalid':
        case 'document_too_large':
        case 'unsupported_document_type':
        case 'rate_limited':
            return code;
        default:
            return null;
    }
}

export function useAiSuggestions(options: UseAiSuggestionsOptions): UseAiSuggestionsReturn {
    const runtime = options.runtime ?? useFormRuntime();

    const state = shallowRef<AiFieldState>('idle');
    const suggestions = shallowRef<readonly AiSuggestionItem[]>([]);
    const runId = shallowRef<string | null>(null);
    const truncated = shallowRef(false);
    const error = shallowRef<string | null>(null);
    const errorCode = shallowRef<AiErrorCode | null>(null);
    const localConsent = shallowRef(false);
    const lastAppliedValue = shallowRef<string | number | null>(null);

    let activeAbort: AbortController | null = null;
    let requestSeq = 0;
    let disposed = false;

    const consentRequired = computed<boolean>(() => {
        const config = toValue(options.config);
        return config?.consentRequired !== false;
    });

    const consentAccepted = computed<boolean>(() =>
        Boolean(toValue(options.consentGranted) ?? localConsent.value),
    );

    const loading = computed<boolean>(() => state.value === 'loading');

    function dispose(): void {
        disposed = true;
        requestSeq += 1;
        activeAbort?.abort();
        activeAbort = null;
    }

    if (getCurrentScope()) {
        onScopeDispose(dispose);
    }

    function grantConsent(): void {
        localConsent.value = true;
        if (state.value === 'consent_required') {
            state.value = 'idle';
            error.value = null;
            errorCode.value = null;
        }
    }

    function revokeConsent(): void {
        localConsent.value = false;
    }

    async function suggest(): Promise<AiSuggestionItem[]> {
        const config = toValue(options.config);
        if (!config || toValue(options.disabled) || toValue(options.readonly)) {
            return [];
        }

        if (consentRequired.value && !consentAccepted.value) {
            state.value = 'consent_required';
            error.value = 'Please review and accept the AI processing notice before requesting suggestions.';
            errorCode.value = 'ai_consent_required';
            return [];
        }

        const safeEndpoint = sanitizeSameOriginUrl(config.endpoint);
        if (!safeEndpoint) {
            state.value = 'error';
            error.value = 'AI suggestion endpoint is missing or invalid.';
            errorCode.value = 'ai_not_configured';
            return [];
        }

        const sources = Array.isArray(config.source) ? config.source : [config.source];
        const rowScope = options.rowScope ? toValue(options.rowScope) : null;
        const redactedPatterns = collectRedactedPaths(runtime.schema.value);

        const sourceValues: Record<string, string> = {};
        let hasNonEmptySource = false;

        for (const sourcePath of sources) {
            const resolvedPath = resolveFieldPath(sourcePath, rowScope);
            if (isPathRedacted(resolvedPath, redactedPatterns) || isPathRedacted(sourcePath, redactedPatterns)) {
                state.value = 'error';
                error.value = `Source field "${sourcePath}" contains sensitive data and cannot be sent to AI.`;
                errorCode.value = 'ai_source_blocked';
                return [];
            }
            const text = coerceSourceText(getByPath(runtime.values, sourcePath, rowScope));
            sourceValues[sourcePath] = text;
            if (text.length > 0) {
                hasNonEmptySource = true;
            }
        }

        if (!hasNonEmptySource) {
            state.value = 'error';
            error.value = 'Enter text in the source field before requesting AI suggestions.';
            errorCode.value = 'ai_source_empty';
            return [];
        }

        activeAbort?.abort();
        const controller = new AbortController();
        activeAbort = controller;
        const seq = ++requestSeq;

        state.value = 'loading';
        error.value = null;
        errorCode.value = null;
        suggestions.value = [];
        truncated.value = false;

        const contextToken = runtime.contextToken.value;
        const fieldPath = toValue(options.path);

        try {
            const response = await formFetch<AiClassifyResponse>(safeEndpoint, {
                method: 'POST',
                contextToken,
                signal: controller.signal,
                fetchImpl: options.fetchImpl,
                body: {
                    contextToken,
                    values: sourceValues,
                },
            });

            if (disposed || seq !== requestSeq) {
                return [];
            }

            const validSuggestions = Array.isArray(response?.suggestions)
                ? response.suggestions.filter(
                      (item): item is AiSuggestionItem =>
                          isPlainObject(item) &&
                          (typeof item.value === 'string' || typeof item.value === 'number') &&
                          typeof item.label === 'string' &&
                          typeof item.confidence === 'number' &&
                          Number.isFinite(item.confidence),
                  )
                : [];

            const minConfidence =
                typeof config.minConfidence === 'number' ? config.minConfidence : 0;
            const maxSuggestions =
                typeof config.maxSuggestions === 'number' && config.maxSuggestions > 0
                    ? Math.floor(config.maxSuggestions)
                    : validSuggestions.length;

            const filtered = validSuggestions
                .filter((item) => item.confidence >= minConfidence)
                .slice(0, maxSuggestions);

            const nextRunId = typeof response?.runId === 'string' ? response.runId : '';
            runId.value = nextRunId || null;
            suggestions.value = filtered;
            truncated.value = response?.truncated === true;
            state.value = 'ready';

            options.onSuggestionReceived?.({
                path: fieldPath,
                runId: nextRunId,
                suggestions: filtered,
                truncated: truncated.value,
            });

            return filtered;
        } catch (err) {
            if (disposed || seq !== requestSeq || isAbortError(err)) {
                return [];
            }
            state.value = 'error';
            errorCode.value = err instanceof FormHttpError ? toAiErrorCode(err.code) : 'ai_unavailable';
            error.value =
                err instanceof Error && err.message.trim().length > 0
                    ? err.message
                    : 'AI suggestions are currently unavailable.';
            return [];
        } finally {
            if (activeAbort === controller) {
                activeAbort = null;
            }
        }
    }

    /**
     * Explicitly applies a single human-chosen suggestion.
     * Never invoked automatically after `suggest()`.
     */
    function applySuggestion(item: AiSuggestionItem): boolean {
        if (toValue(options.disabled) || toValue(options.readonly)) {
            return false;
        }
        if (state.value !== 'ready' && state.value !== 'applied') {
            return false;
        }
        const matched = suggestions.value.some((candidate) => candidate.value === item.value);
        if (!matched) {
            return false;
        }

        const fieldPath = toValue(options.path);
        const fieldSchema = options.field ? toValue(options.field) : undefined;
        const currentRunId = runId.value ?? '';

        if (options.onApply) {
            options.onApply(item.value, item, currentRunId);
        } else {
            runtime.setValue(fieldPath, item.value, fieldSchema, { source: 'user' });
        }

        lastAppliedValue.value = item.value;
        state.value = 'applied';

        options.onSuggestionApplied?.({
            path: fieldPath,
            runId: currentRunId,
            value: item.value,
            confidence: item.confidence,
        });

        return true;
    }

    function dismiss(): void {
        requestSeq += 1;
        activeAbort?.abort();
        activeAbort = null;
        suggestions.value = [];
        truncated.value = false;
        error.value = null;
        errorCode.value = null;
        state.value = 'idle';
    }

    function buildAiRunMeta(): AiRunSubmitMeta | null {
        if (!runId.value || lastAppliedValue.value === null) {
            return null;
        }
        return {
            runId: runId.value,
            capability: 'classify',
            fieldPath: toValue(options.path),
            appliedPaths: [toValue(options.path)],
        };
    }

    return {
        requiresConfirmation: true,
        state: computed(() => state.value),
        loading,
        suggestions: computed(() => suggestions.value),
        runId: computed(() => runId.value),
        truncated: computed(() => truncated.value),
        error: computed(() => error.value),
        errorCode: computed(() => errorCode.value),
        consentAccepted,
        consentRequired,
        lastAppliedValue: computed(() => lastAppliedValue.value),
        grantConsent,
        revokeConsent,
        suggest,
        applySuggestion,
        dismiss,
        buildAiRunMeta,
    };
}
