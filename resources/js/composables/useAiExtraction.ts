import {
    computed,
    shallowRef,
    toValue,
    type ComputedRef,
    type MaybeRefOrGetter,
    type Ref,
} from 'vue';
import { cloneValue, isPlainObject, isSafeKey } from '../engine/path';
import { collectRedactedPaths, isPathRedacted } from '../engine/redact';
import type {
    AiErrorCode,
    AiExtractionMeta,
    AiExtractionReviewedPayload,
    AiFieldState,
    AiProposedFieldValue,
    AiRunSubmitMeta,
} from '../types/ai';
import type { FormBuilderRuntime, LookupResponsePayload } from '../types/runtime';
import type { FieldSchema, SchemaNode } from '../types/schema';
import { useFormRuntime } from './context';

export interface UseAiExtractionOptions {
    path: MaybeRefOrGetter<string>;
    consentRequired?: MaybeRefOrGetter<boolean>;
    consentGranted?: MaybeRefOrGetter<boolean>;
    runtime?: FormBuilderRuntime;
    onApply?: (path: string, value: unknown, proposal: AiProposedFieldValue) => void;
    onExtractionReviewed?: (payload: AiExtractionReviewedPayload) => void;
}

export interface UseAiExtractionReturn {
    /** AI extraction proposals always require explicit human confirmation before applying. */
    readonly requiresConfirmation: true;
    dialogOpen: Readonly<Ref<boolean>>;
    state: Readonly<Ref<AiFieldState>>;
    proposals: Readonly<Ref<readonly AiProposedFieldValue[]>>;
    selectedPaths: Readonly<Ref<ReadonlySet<string>>>;
    meta: Readonly<Ref<AiExtractionMeta | null>>;
    error: Readonly<Ref<string | null>>;
    errorCode: Readonly<Ref<AiErrorCode | null>>;
    consentRequired: ComputedRef<boolean>;
    consentAccepted: ComputedRef<boolean>;
    hasPendingProposals: ComputedRef<boolean>;
    lastRunMeta: Readonly<Ref<AiRunSubmitMeta | null>>;
    grantConsent: () => void;
    revokeConsent: () => void;
    proposeExtraction: (
        values: Record<string, unknown>,
        extractionMeta?: Partial<AiExtractionMeta>,
        fieldLabels?: Record<string, string>,
    ) => void;
    ingestLookupResponse: (
        response: LookupResponsePayload,
        fieldLabels?: Record<string, string>,
    ) => boolean;
    togglePath: (path: string) => void;
    setSelectedPaths: (paths: Iterable<string>) => void;
    selectAllApplicable: () => void;
    clearSelection: () => void;
    confirmSelected: (explicitPaths?: readonly string[]) => string[];
    cancelReview: () => void;
}

function collectFieldsByPath(nodes: readonly SchemaNode[]): Map<string, FieldSchema> {
    const map = new Map<string, FieldSchema>();
    const walk = (list: readonly SchemaNode[]): void => {
        for (const node of list) {
            if (node.nodeType === 'field') {
                map.set(node.path, node);
            } else if (node.nodeType === 'container') {
                walk(node.children ?? []);
            }
        }
    };
    walk(nodes);
    return map;
}

function readConfidenceMap(raw: unknown): Record<string, number> {
    const out: Record<string, number> = {};
    if (!isPlainObject(raw)) {
        return out;
    }
    for (const [key, value] of Object.entries(raw)) {
        if (isSafeKey(key) && typeof value === 'number' && Number.isFinite(value)) {
            out[key] = Math.max(0, Math.min(1, value));
        }
    }
    return out;
}

function readStringArray(raw: unknown): string[] {
    if (!Array.isArray(raw)) {
        return [];
    }
    return raw.filter((item): item is string => typeof item === 'string' && item.length > 0);
}

export function useAiExtraction(options: UseAiExtractionOptions): UseAiExtractionReturn {
    const runtime = options.runtime ?? useFormRuntime();

    const dialogOpen = shallowRef(false);
    const state = shallowRef<AiFieldState>('idle');
    const proposals = shallowRef<readonly AiProposedFieldValue[]>([]);
    const selectedPaths = shallowRef<ReadonlySet<string>>(new Set());
    const meta = shallowRef<AiExtractionMeta | null>(null);
    const error = shallowRef<string | null>(null);
    const errorCode = shallowRef<AiErrorCode | null>(null);
    const localConsent = shallowRef(false);
    const lastRunMeta = shallowRef<AiRunSubmitMeta | null>(null);

    const consentRequired = computed<boolean>(() => toValue(options.consentRequired) ?? true);
    const consentAccepted = computed<boolean>(() =>
        Boolean(toValue(options.consentGranted) ?? localConsent.value),
    );
    const hasPendingProposals = computed<boolean>(() => proposals.value.length > 0);

    function grantConsent(): void {
        localConsent.value = true;
        if (state.value === 'consent_required') {
            state.value = proposals.value.length > 0 ? 'ready' : 'idle';
            error.value = null;
            errorCode.value = null;
        }
    }

    function revokeConsent(): void {
        localConsent.value = false;
    }

    /**
     * Stages extracted values for human review. Never mutates form values.
     */
    function proposeExtraction(
        values: Record<string, unknown>,
        extractionMeta: Partial<AiExtractionMeta> = {},
        fieldLabels: Record<string, string> = {},
    ): void {
        const schema = runtime.schema.value;
        const fieldsByPath = collectFieldsByPath(schema.schema);
        const redactedPatterns = collectRedactedPaths(schema);
        const serverBlocked = new Set<string>(extractionMeta.blockedPaths ?? []);
        const confidences = extractionMeta.confidences ?? {};

        const nextProposals: AiProposedFieldValue[] = [];
        const defaultSelected = new Set<string>();

        for (const [path, proposedValue] of Object.entries(values)) {
            const segments = path.split('.');
            if (segments.length === 0 || !segments.every(isSafeKey)) {
                continue;
            }
            const fieldSchema = fieldsByPath.get(path);
            const blocked =
                serverBlocked.has(path) || isPathRedacted(path, redactedPatterns);
            const overwritesDirty = runtime.isFieldDirty(path);
            const rawConfidence = confidences[path];
            const confidence =
                typeof rawConfidence === 'number' && Number.isFinite(rawConfidence)
                    ? Math.max(0, Math.min(1, rawConfidence))
                    : 0;

            nextProposals.push({
                path,
                label: fieldLabels[path] ?? fieldSchema?.label ?? path,
                currentValue: cloneValue(runtime.getValue(path)),
                proposedValue: cloneValue(proposedValue),
                confidence,
                overwritesDirty,
                blocked,
                blockedReason: blocked
                    ? 'Sensitive or protected fields cannot be autofilled by AI.'
                    : null,
            });

            if (!blocked && !overwritesDirty) {
                defaultSelected.add(path);
            }
        }

        // Invariant: requiresConfirmation is always forced true regardless of caller input.
        meta.value = {
            requiresConfirmation: true,
            runId: extractionMeta.runId ?? null,
            model: extractionMeta.model ?? null,
            driver: extractionMeta.driver ?? null,
            confidences,
            truncated: extractionMeta.truncated === true,
            blockedPaths: Array.from(serverBlocked),
        };
        proposals.value = nextProposals;
        selectedPaths.value = defaultSelected;
        error.value = null;
        errorCode.value = null;
        dialogOpen.value = true;
        state.value = consentRequired.value && !consentAccepted.value ? 'consent_required' : 'ready';
    }

    /**
     * Routes `LookupResponsePayload` values into the human review dialog whenever
     * `meta.requiresConfirmation === true`. Returns `false` for ordinary deterministic lookups.
     */
    function ingestLookupResponse(
        response: LookupResponsePayload,
        fieldLabels: Record<string, string> = {},
    ): boolean {
        if (!isPlainObject(response.meta) || response.meta.requiresConfirmation !== true) {
            return false;
        }

        const rawMeta = response.meta;
        proposeExtraction(
            isPlainObject(response.values) ? response.values : {},
            {
                requiresConfirmation: true,
                runId: typeof rawMeta.runId === 'string' ? rawMeta.runId : null,
                model: typeof rawMeta.model === 'string' ? rawMeta.model : null,
                driver: typeof rawMeta.driver === 'string' ? rawMeta.driver : null,
                confidences: readConfidenceMap(rawMeta.confidences),
                truncated: rawMeta.truncated === true,
                blockedPaths: readStringArray(rawMeta.blockedPaths),
            },
            fieldLabels,
        );
        return true;
    }

    function togglePath(path: string): void {
        const proposal = proposals.value.find((item) => item.path === path);
        if (!proposal || proposal.blocked) {
            return;
        }
        const next = new Set(selectedPaths.value);
        if (next.has(path)) {
            next.delete(path);
        } else {
            next.add(path);
        }
        selectedPaths.value = next;
    }

    function setSelectedPaths(paths: Iterable<string>): void {
        const allowed = new Set(
            proposals.value.filter((item) => !item.blocked).map((item) => item.path),
        );
        const next = new Set<string>();
        for (const path of paths) {
            if (allowed.has(path)) {
                next.add(path);
            }
        }
        selectedPaths.value = next;
    }

    function selectAllApplicable(): void {
        selectedPaths.value = new Set(
            proposals.value.filter((item) => !item.blocked).map((item) => item.path),
        );
    }

    function clearSelection(): void {
        selectedPaths.value = new Set();
    }

    /**
     * Explicit human confirmation step. Applies ONLY non-blocked chosen paths.
     */
    function confirmSelected(explicitPaths?: readonly string[]): string[] {
        if (!dialogOpen.value) {
            return [];
        }

        if (consentRequired.value && !consentAccepted.value) {
            state.value = 'consent_required';
            error.value = 'Accept the AI processing notice before applying extracted values.';
            errorCode.value = 'ai_consent_required';
            return [];
        }

        const chosenSet = new Set(explicitPaths ?? Array.from(selectedPaths.value));
        const fieldsByPath = collectFieldsByPath(runtime.schema.value.schema);
        const appliedPaths: string[] = [];
        const rejectedPaths: string[] = [];

        for (const proposal of proposals.value) {
            if (proposal.blocked || !chosenSet.has(proposal.path)) {
                rejectedPaths.push(proposal.path);
                continue;
            }
            const valueCopy = cloneValue(proposal.proposedValue);
            if (options.onApply) {
                options.onApply(proposal.path, valueCopy, proposal);
            } else {
                runtime.setValue(proposal.path, valueCopy, fieldsByPath.get(proposal.path), {
                    source: 'lookup',
                });
            }
            appliedPaths.push(proposal.path);
        }

        const currentRunId = meta.value?.runId ?? null;
        if (currentRunId) {
            lastRunMeta.value = {
                runId: currentRunId,
                capability: 'extract',
                fieldPath: toValue(options.path),
                appliedPaths: [...appliedPaths],
            };
        }

        options.onExtractionReviewed?.({
            path: toValue(options.path),
            runId: currentRunId,
            confirmed: true,
            appliedPaths,
            rejectedPaths,
        });

        dialogOpen.value = false;
        proposals.value = [];
        selectedPaths.value = new Set();
        error.value = null;
        errorCode.value = null;
        state.value = appliedPaths.length > 0 ? 'applied' : 'idle';

        return appliedPaths;
    }

    function cancelReview(): void {
        const currentRunId = meta.value?.runId ?? null;
        const rejectedPaths = proposals.value.map((item) => item.path);

        dialogOpen.value = false;
        proposals.value = [];
        selectedPaths.value = new Set();
        error.value = null;
        errorCode.value = null;
        state.value = 'idle';

        options.onExtractionReviewed?.({
            path: toValue(options.path),
            runId: currentRunId,
            confirmed: false,
            appliedPaths: [],
            rejectedPaths,
        });
    }

    return {
        requiresConfirmation: true,
        dialogOpen: computed(() => dialogOpen.value),
        state: computed(() => state.value),
        proposals: computed(() => proposals.value),
        selectedPaths: computed(() => selectedPaths.value),
        meta: computed(() => meta.value),
        error: computed(() => error.value),
        errorCode: computed(() => errorCode.value),
        consentRequired,
        consentAccepted,
        hasPendingProposals,
        lastRunMeta: computed(() => lastRunMeta.value),
        grantConsent,
        revokeConsent,
        proposeExtraction,
        ingestLookupResponse,
        togglePath,
        setSelectedPaths,
        selectAllApplicable,
        clearSelection,
        confirmSelected,
        cancelReview,
    };
}
