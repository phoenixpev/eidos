import { router, useForm, usePage } from '@inertiajs/vue3';
import {
    computed,
    effectScope,
    getCurrentInstance,
    getCurrentScope,
    onBeforeUnmount,
    onMounted,
    onScopeDispose,
    reactive,
    readonly,
    ref,
    shallowRef,
    toValue,
    watch,
    type DeepReadonly,
    type MaybeRefOrGetter,
    type Ref,
} from 'vue';
import { REPEATER_COMPONENTS } from '../registry/constants';
import {
    MAX_CASCADE_PASSES,
    applyClearHiddenToSnapshot,
    collectHiddenFieldsToClear,
} from '../engine/clearHidden';
import {
    evaluateCondition,
    isEmptyValue,
    normalizeToConditionAstV2,
    toEvaluationScope,
} from '../engine/evaluateCondition';
import { evaluateConditionV2 } from '../engine/conditions';
import {
    FormulaError,
    MAX_WILDCARD_ITEMS,
    evaluateFormula,
} from '../engine/evaluateFormula';
import { evaluateFormulaAst, parseFormula as parseFormulaV2 } from '../engine/formula';
import {
    BOT_CLEARANCE_HEADER,
    CONTEXT_TOKEN_HEADER,
    FORM_BUILDER_HEADER,
    PRECOGNITION_FEEDBACK_HEADER,
    SERVER_TIME_HEADER,
    decodePrecognitionFeedbackHeader,
    formFetch,
    FormHttpError,
    isAbortError,
    isSafeActionUrl,
    normalizePrecognitionFeedback,
    readResponseHeader,
} from '../engine/http';
import { ENGINE_VERSION } from '../engine/version';
import {
    DEFAULT_VALIDATION_DEBOUNCE_MS,
    createValidationCoalescer,
} from '../engine/validationCoalescer';
import { interpolate as interpolateEngine } from '../engine/interpolate';
import {
    cloneValue,
    collectFieldNodes,
    deepEqual,
    getBlockBuilderKeys,
    getBlockDefinitions,
    getByPath,
    getPathSegments,
    getWildcardByPath,
    isBlockBuilderNode,
    isDescendantPath,
    isPlainObject,
    isSafeKey,
    resolveFieldModelPath,
    setByPathMutable,
} from '../engine/path';
import { REDACTED_MASK } from '../engine/redact';
import {
    pruneStepHistory,
    resolveNextStepTransition,
    resolveStepStatus as resolveStepStatusEngine,
} from '../engine/stepNavigation';
import { sanitizeSameOriginUrl } from '../engine/urlSafety';
import type {
    ActionableErrorPayload,
    ActionSchema,
    ActionVariant,
    BotEndpoint,
    BotFormErrorCode,
    BotPayload,
    CapacityFieldSpec,
    CapacityHold,
    ContainerEffectiveState,
    ContainerSchema,
    ContextValue,
    CrossTabMessage,
    DeferredSubmissionStatus,
    DraftRecord,
    DraftSummary,
    EvaluationContext,
    FieldDefaultFromConfig,
    FieldEffectiveState,
    FieldSchema,
    FieldValueSource,
    FormAccessSchema,
    FormAvailabilityState,
    FormBuilderEventEmitter,
    FormBuilderEvents,
    FormBuilderRuntime,
    FormDebugLogEntry,
    FormFlashPayload,
    FormHistoryController,
    FormPayloadTransformer,
    FormReceiptPayload,
    FormResponseMeta,
    FormReviewsConfig,
    FormSchema,
    FormSpamState,
    FormState,
    FormSubmitInterceptor,
    FormSubmitMode,
    FormulaAst,
    FormulaAstV2,
    LookupTableSpec,
    OptionItem,
    PendingAutosaveRestore,
    PostSubmitBehavior,
    PrecognitionFeedbackPayload,
    QuizFormSpec,
    QuizResult,
    ReceiptActionItem,
    ReceiptSummaryItem,
    RepeaterRowScope,
    RevealPathRequest,
    ReviewCommentItem,
    ReviewCommentStatus,
    SchemaNode,
    SchemaVariables,
    SetValueOptions,
    StepEarlyEndState,
    StepRuntimeState,
    StepStatus,
    TimerFormSpec,
    TimerState,
} from '../types';
import { TIMER_EXPIRED_HEADER, TIMER_START_HEADER } from '../types/timer';
import { getCaptchaFieldName } from '../components/core/FormSpamField.vue';
import {
    clearSubmitActionReloaded,
    markSubmitActionReloaded,
} from './internal/formModalSync';
import { stripExcludedPaths } from './internal/stripExcludedPaths';
import { useAutosave } from './useAutosave';
import { useBotDetection, type BotDetectionSchema, isBotFormErrorCode } from './useBotDetection';
import { useCapacity, type UseCapacityReturn } from './useCapacity';
import { useConditions } from './useConditions';
import { useCrossTabSync } from './useCrossTabSync';
import { useDirtyGuard } from './useDirtyGuard';
import { useFormHistory } from './useFormHistory';
import { useFormPresence } from './useFormPresence';
import { useFormTelemetry } from './useFormTelemetry';
import { useFormTimer, type UseFormTimerReturn } from './useFormTimer';
import { RESUME_SESSION_SUPERSEDED_CODE, useGuestResume } from './useGuestResume';
import { usePartialCapture } from './usePartialCapture';
import { useQuiz, type UseQuizReturn } from './useQuiz';
import { useServerConditions } from './useServerConditions';
import { parseServerTimeHeader, useSessionRecovery } from './useSessionRecovery';

export interface UseFormBuilderOptions {
    onEvent?: <K extends keyof FormBuilderEvents>(
        event: K,
        ...args: FormBuilderEvents[K]
    ) => void;
    onCloseModal?: () => void;
    referenceUpdatedAt?: MaybeRefOrGetter<string | null>;
    submitMode?: MaybeRefOrGetter<FormSubmitMode>;
}

type RawFormErrors = Record<string, string | string[] | undefined>;

interface InertiaMethodPair {
    method: 'get' | 'post' | 'put' | 'patch' | 'delete';
}

interface PrecognitionValidateOptions {
    only?: string[];
    headers?: Record<string, string>;
    signal?: AbortSignal;
    onPrecognitionSuccess?: (response?: {
        status?: number;
        headers?: unknown;
        data?: unknown;
    }) => void;
    onValidationError?: (response: {
        status?: number;
        headers?: unknown;
        data?: unknown;
    }) => void;
    onForbidden?: (response: { status?: number; headers?: unknown; data?: unknown }) => void;
    onUnauthorized?: (response: { status?: number; headers?: unknown; data?: unknown }) => void;
    onFinish?: () => void;
}

type InertiaScalar = Blob | File | Date | string | number | boolean | null | undefined;
// Keep InertiaFormData non-recursive so Inertia's FormDataType<T> never hits TS2589.
type InertiaFormData = Record<string, InertiaScalar>;

interface InertiaSubmitCallbacks {
    errorBag?: string;
    preserveScroll?: boolean;
    preserveState?: boolean;
    headers?: Record<string, string>;
    onBefore?: (visit?: unknown) => boolean | void;
    onStart?: () => void;
    onCancel?: () => void;
    onFinish?: () => void;
    onSuccess?: (page: unknown) => void;
    onError?: (errors: Record<string, unknown>) => void;
}

function normalizeHttpMethod(method: string): InertiaMethodPair['method'] {
    const lower = method.toLowerCase();
    if (
        lower === 'get' ||
        lower === 'post' ||
        lower === 'put' ||
        lower === 'patch' ||
        lower === 'delete'
    ) {
        return lower;
    }
    return 'post';
}

function normalizeErrorValue(value: unknown): string[] {
    if (Array.isArray(value)) {
        return value.filter((item): item is string => typeof item === 'string');
    }
    if (typeof value === 'string' && value.length > 0) {
        return [value];
    }
    return [];
}

function normalizeErrorsMap(raw: Record<string, unknown>): Record<string, string[]> {
    const out: Record<string, string[]> = {};
    for (const [key, val] of Object.entries(raw)) {
        const list = normalizeErrorValue(val);
        if (list.length > 0) {
            out[key] = list;
        }
    }
    return out;
}

const VARIABLE_REF_RE = /^\$([A-Za-z_][A-Za-z0-9_]*)$/;
const WARNING_TOKEN_HASH_RE = /^[0-9a-f]{12}$/;

const HTTP_SCHEME_RE = /^https?:\/\//i;
const MAX_REVIEW_FIELD_PATH_LENGTH = 180;
const REVIEW_COMMENT_STATUSES = new Set<ReviewCommentStatus>([
    'comment',
    'changes_requested',
    'approved',
    'resolved',
]);
const REVIEW_DECISION_STATUSES = new Set<ReviewCommentStatus>([
    'approved',
    'changes_requested',
    'resolved',
]);

function isSafeReviewFieldPath(path: string): boolean {
    if (
        typeof path !== 'string' ||
        path.length === 0 ||
        path.length > MAX_REVIEW_FIELD_PATH_LENGTH ||
        path.trim() !== path
    ) {
        return false;
    }
    const segments = getPathSegments(path);
    return segments.length > 0 && segments.every(isSafeKey);
}

function parseReviewTimestampMs(value: string): number | null {
    if (typeof value !== 'string' || value.length === 0) {
        return null;
    }
    const parsed = Date.parse(value);
    return Number.isNaN(parsed) ? null : parsed;
}

function resolveLatestReviewDecisionStatus(
    comments: readonly ReviewCommentItem[],
): ReviewCommentStatus | null {
    let hasDecision = false;
    let latestStatus: ReviewCommentStatus | null = null;
    let latestTimestamp: number | null = null;

    for (const comment of comments) {
        if (!REVIEW_DECISION_STATUSES.has(comment.status)) {
            continue;
        }
        const timestamp = parseReviewTimestampMs(comment.createdAt);
        if (!hasDecision) {
            hasDecision = true;
            latestTimestamp = timestamp;
            latestStatus = comment.status;
            continue;
        }
        if (timestamp === null || latestTimestamp === null || timestamp >= latestTimestamp) {
            latestTimestamp = timestamp;
            latestStatus = comment.status;
        }
    }

    return latestStatus;
}

function resolveReviewLocks(
    groupedComments: Record<string, readonly ReviewCommentItem[]>,
    lockApprovedOnChangesRequested = true,
): { lockedFields: string[]; flaggedFields: string[] } {
    const flaggedSeen = new Set<string>();
    const flaggedFields: string[] = [];
    const approvedSeen = new Set<string>();
    const approvedFields: string[] = [];

    for (const [fieldPath, comments] of Object.entries(groupedComments)) {
        const normalizedPath = fieldPath.trim();
        if (normalizedPath.length === 0 || !isSafeReviewFieldPath(normalizedPath)) {
            continue;
        }
        const latestStatus = resolveLatestReviewDecisionStatus(comments);
        if (latestStatus === 'changes_requested' && !flaggedSeen.has(normalizedPath)) {
            flaggedSeen.add(normalizedPath);
            flaggedFields.push(normalizedPath);
        } else if (latestStatus === 'approved' && !approvedSeen.has(normalizedPath)) {
            approvedSeen.add(normalizedPath);
            approvedFields.push(normalizedPath);
        }
    }

    const compareAscii = (a: string, b: string): number => (a < b ? -1 : a > b ? 1 : 0);
    flaggedFields.sort(compareAscii);

    if (lockApprovedOnChangesRequested && flaggedFields.length > 0) {
        approvedFields.sort(compareAscii);
        return { lockedFields: approvedFields, flaggedFields };
    }
    return { lockedFields: [], flaggedFields };
}

function resolveSafeSameOriginEndpoint(rawEndpoint: string | null | undefined): string | null {
    if (typeof window === 'undefined' || typeof rawEndpoint !== 'string') {
        return null;
    }
    const trimmed = rawEndpoint.trim();
    if (trimmed.length === 0 || trimmed !== rawEndpoint || trimmed.startsWith('//')) {
        return null;
    }
    if (!trimmed.startsWith('/') && !HTTP_SCHEME_RE.test(trimmed)) {
        return null;
    }
    return sanitizeSameOriginUrl(trimmed);
}

function buildReviewItemUrl(safeBaseEndpoint: string, commentId: string): string | null {
    const origin =
        typeof window !== 'undefined' &&
        typeof window.location?.origin === 'string' &&
        window.location.origin.length > 0 &&
        window.location.origin !== 'null'
            ? window.location.origin
            : 'https://eidos-ssr.invalid';
    try {
        const parsed = new URL(safeBaseEndpoint, origin);
        parsed.pathname = `${parsed.pathname.replace(/\/+$/, '')}/${encodeURIComponent(commentId)}`;
        return sanitizeSameOriginUrl(`${parsed.pathname}${parsed.search}${parsed.hash}`);
    } catch {
        return null;
    }
}

function cloneReviewComments(
    raw: Record<string, ReviewCommentItem[]> | null | undefined,
): Record<string, ReviewCommentItem[]> {
    const out: Record<string, ReviewCommentItem[]> = {};
    if (!raw || !isPlainObject(raw)) {
        return out;
    }
    for (const [key, items] of Object.entries(raw)) {
        if (!isSafeReviewFieldPath(key) || !Array.isArray(items)) {
            continue;
        }
        out[key] = items.map((item) => ({ ...item }));
    }
    return out;
}

function normalizeReviewCommentItem(raw: unknown): ReviewCommentItem | null {
    if (!isPlainObject(raw)) {
        return null;
    }
    const candidate = isPlainObject(raw.comment)
        ? raw.comment
        : isPlainObject(raw.data)
          ? raw.data
          : raw;
    if (
        typeof candidate.id !== 'string' ||
        candidate.id.length === 0 ||
        typeof candidate.fieldPath !== 'string' ||
        !isSafeReviewFieldPath(candidate.fieldPath) ||
        typeof candidate.status !== 'string' ||
        !REVIEW_COMMENT_STATUSES.has(candidate.status as ReviewCommentStatus)
    ) {
        return null;
    }
    return {
        id: candidate.id,
        fieldPath: candidate.fieldPath,
        authorName: typeof candidate.authorName === 'string' ? candidate.authorName : null,
        status: candidate.status as ReviewCommentStatus,
        body: typeof candidate.body === 'string' ? candidate.body : '',
        createdAt: typeof candidate.createdAt === 'string' ? candidate.createdAt : '',
        resolvedAt: typeof candidate.resolvedAt === 'string' ? candidate.resolvedAt : null,
    };
}

function extractPathFromWarningToken(token: string): string | null {
    const separator = token.lastIndexOf(':');
    if (separator <= 0) {
        return null;
    }
    const hash = token.slice(separator + 1);
    if (!WARNING_TOKEN_HASH_RE.test(hash)) {
        return null;
    }
    return token.slice(0, separator);
}

function matchesEditedWarningPath(candidatePath: string, editedPath: string): boolean {
    if (candidatePath === '_form') {
        return true;
    }
    return isDescendantPath(candidatePath, editedPath) || isDescendantPath(editedPath, candidatePath);
}

function hasFeedbackBuckets(feedback: PrecognitionFeedbackPayload): boolean {
    return (
        Object.keys(feedback.warnings).length > 0 ||
        feedback.requiredWarnings.length > 0 ||
        Object.keys(feedback.positive).length > 0 ||
        Object.keys(feedback.info).length > 0 ||
        Object.keys(feedback.actionableErrors).length > 0 ||
        feedback.warningsRequireAcknowledgement
    );
}

function hasRawFeedbackFields(raw: Record<string, unknown> | FormFlashPayload | null): boolean {
    if (!raw) {
        return false;
    }
    return (
        raw.warnings !== undefined ||
        raw.requiredWarnings !== undefined ||
        raw.warningsRequireAcknowledgement !== undefined ||
        raw.positive !== undefined ||
        raw.info !== undefined ||
        raw.actionableErrors !== undefined
    );
}

function filterRecordOut<T>(
    source: Record<string, T>,
    shouldRemove: (key: string) => boolean,
): Record<string, T> {
    const next: Record<string, T> = {};
    for (const [key, value] of Object.entries(source)) {
        if (!shouldRemove(key)) {
            next[key] = value;
        }
    }
    return next;
}

const POST_SUBMIT_BEHAVIORS = new Set<PostSubmitBehavior>([
    'redirect',
    'stay_and_rehydrate',
    'reset_and_stay',
    'close_and_refresh_parent',
    'show_receipt',
    'show_quiz_result',
]);

const DEFERRED_SUBMISSION_STATUSES = new Set<DeferredSubmissionStatus>([
    'queued',
    'scheduled',
    'processing',
    'completed',
    'failed',
    'cancelled',
]);

const ACTION_VARIANTS = new Set<ActionVariant>([
    'primary',
    'secondary',
    'outline',
    'ghost',
    'destructive',
    'link',
]);

function parsePostSubmitBehavior(value: unknown): PostSubmitBehavior | undefined {
    return typeof value === 'string' && POST_SUBMIT_BEHAVIORS.has(value as PostSubmitBehavior)
        ? (value as PostSubmitBehavior)
        : undefined;
}

function normalizeReceiptPayload(raw: unknown): FormReceiptPayload | null {
    if (!isPlainObject(raw)) {
        return null;
    }
    const rawQuizResult = isPlainObject(raw.quizResult) ? (raw.quizResult as unknown as QuizResult) : null;
    const rawTitle = typeof raw.title === 'string' && raw.title.trim().length > 0 ? raw.title : null;
    const title = rawTitle ?? (rawQuizResult !== null ? 'Your result' : null);
    if (!title) {
        return null;
    }

    const status =
        typeof raw.status === 'string' &&
        DEFERRED_SUBMISSION_STATUSES.has(raw.status as DeferredSubmissionStatus)
            ? (raw.status as DeferredSubmissionStatus)
            : undefined;

    const sanitizedStatusEndpoint =
        typeof raw.statusEndpoint === 'string'
            ? sanitizeSameOriginUrl(raw.statusEndpoint)
            : null;
    const statusEndpoint =
        sanitizedStatusEndpoint !== null
            ? sanitizedStatusEndpoint
            : raw.statusEndpoint === null
              ? null
              : undefined;

    const summary: ReceiptSummaryItem[] | undefined = Array.isArray(raw.summary)
        ? raw.summary.filter(
              (item): item is ReceiptSummaryItem =>
                  isPlainObject(item) &&
                  typeof item.label === 'string' &&
                  typeof item.value === 'string',
          )
        : undefined;

    const actions: ReceiptActionItem[] | undefined = Array.isArray(raw.actions)
        ? raw.actions.flatMap((item): ReceiptActionItem[] => {
              if (
                  !isPlainObject(item) ||
                  typeof item.label !== 'string' ||
                  item.label.trim().length === 0 ||
                  typeof item.url !== 'string' ||
                  !isSafeActionUrl(item.url)
              ) {
                  return [];
              }
              const variant =
                  typeof item.variant === 'string' &&
                  ACTION_VARIANTS.has(item.variant as ActionVariant)
                      ? (item.variant as ActionVariant)
                      : undefined;
              return [
                  {
                      label: item.label,
                      url: item.url,
                      ...(variant !== undefined ? { variant } : {}),
                      ...(typeof item.external === 'boolean' ? { external: item.external } : {}),
                  },
              ];
          })
        : undefined;

    return {
        title,
        ...(typeof raw.message === 'string' || raw.message === null
            ? { message: raw.message }
            : {}),
        ...(typeof raw.reference === 'string' || raw.reference === null
            ? { reference: raw.reference }
            : {}),
        ...(typeof raw.submittedAt === 'string' || raw.submittedAt === null
            ? { submittedAt: raw.submittedAt }
            : {}),
        ...(status !== undefined ? { status } : {}),
        ...(typeof raw.submissionId === 'string' || raw.submissionId === null
            ? { submissionId: raw.submissionId }
            : {}),
        ...(statusEndpoint !== undefined ? { statusEndpoint } : {}),
        ...(typeof raw.scheduledFor === 'string' || raw.scheduledFor === null
            ? { scheduledFor: raw.scheduledFor }
            : {}),
        ...(summary !== undefined ? { summary } : {}),
        ...(actions !== undefined ? { actions } : {}),
        ...(typeof raw.allowNewSubmission === 'boolean'
            ? { allowNewSubmission: raw.allowNewSubmission }
            : {}),
        ...(typeof raw.printable === 'boolean' ? { printable: raw.printable } : {}),
        ...(rawQuizResult !== null ? { quizResult: rawQuizResult } : {}),
        ...(isPlainObject(raw.receiptEmail) && typeof raw.receiptEmail.reference === 'string'
            ? {
                  receiptEmail: {
                      reference: raw.receiptEmail.reference,
                      emailedTo:
                          typeof raw.receiptEmail.emailedTo === 'string'
                              ? raw.receiptEmail.emailedTo
                              : null,
                      pdfAvailable: raw.receiptEmail.pdfAvailable === true,
                  },
              }
            : raw.receiptEmail === null
              ? { receiptEmail: null }
              : {}),
    };
}

function createFallbackReceipt(message?: string | null): FormReceiptPayload {
    return {
        title:
            typeof message === 'string' && message.trim().length > 0
                ? message
                : 'Submission received',
        status: 'completed',
        submittedAt: new Date().toISOString(),
        allowNewSubmission: true,
        printable: true,
    };
}

function normalizeCreatedOption(raw: unknown): OptionItem | null {
    if (!isPlainObject(raw)) {
        return null;
    }
    const { value, label } = raw;
    if ((typeof value !== 'string' && typeof value !== 'number') || typeof label !== 'string') {
        return null;
    }
    return {
        value,
        label,
        ...(typeof raw.description === 'string' ? { description: raw.description } : {}),
        ...(typeof raw.group === 'string' ? { group: raw.group } : {}),
        ...(typeof raw.disabled === 'boolean' ? { disabled: raw.disabled } : {}),
        ...(isPlainObject(raw.meta) ? { meta: raw.meta } : {}),
    };
}

function formatUtcIsoDate(date: Date): string {
    const year = String(date.getUTCFullYear()).padStart(4, '0');
    const month = String(date.getUTCMonth() + 1).padStart(2, '0');
    const day = String(date.getUTCDate()).padStart(2, '0');
    return `${year}-${month}-${day}`;
}

function resolveTodayInTimezone(timezone: string | null | undefined): string {
    const now = new Date();
    const tz = timezone?.trim();
    if (!tz || tz.toUpperCase() === 'UTC') {
        return formatUtcIsoDate(now);
    }
    try {
        const parts = new Intl.DateTimeFormat('en-CA', {
            timeZone: tz,
            year: 'numeric',
            month: '2-digit',
            day: '2-digit',
        }).formatToParts(now);
        const year = parts.find((part) => part.type === 'year')?.value;
        const month = parts.find((part) => part.type === 'month')?.value;
        const day = parts.find((part) => part.type === 'day')?.value;
        if (year && month && day) {
            return `${year.padStart(4, '0')}-${month}-${day}`;
        }
    } catch {
        // Invalid IANA timezone string — fall back to UTC ISO date.
    }
    return formatUtcIsoDate(now);
}

function readVariableSafe(variables: Record<string, unknown>, name: string): unknown {
    if (!isSafeKey(name) || !Object.prototype.hasOwnProperty.call(variables, name)) {
        return null;
    }
    const value = variables[name];
    return value === undefined ? null : value;
}

function evaluateFormulaSafely(
    ast: FormulaAst,
    state: Record<string, unknown>,
    evalOptions: {
        rowScope: RepeaterRowScope | null;
        variables: Record<string, unknown>;
        today: string;
        context?: EvaluationContext;
    },
): unknown {
    try {
        if (evalOptions.context) {
            return evaluateFormula(ast, state, { context: evalOptions.context });
        }
        return evaluateFormula(ast, state, evalOptions);
    } catch (err) {
        if (err instanceof FormulaError) {
            return null;
        }
        throw err;
    }
}

const MAX_FORMULA_AST_CACHE = 256;
const parsedFormulaV2Cache = new Map<string, FormulaAstV2 | null>();

function buildLookupTablesSignature(
    lookupTables: Record<string, LookupTableSpec> | undefined,
): string {
    if (!lookupTables) {
        return '';
    }
    const keys = Object.keys(lookupTables);
    if (keys.length === 0) {
        return '';
    }
    keys.sort();
    return JSON.stringify(
        keys.map((key) => [key, lookupTables[key]]),
    );
}

function getCachedFormulaAstV2(
    expression: string,
    lookupTables: Record<string, LookupTableSpec> | undefined,
): FormulaAstV2 | null {
    const cacheKey = `${buildLookupTablesSignature(lookupTables)}\0${expression}`;
    if (parsedFormulaV2Cache.has(cacheKey)) {
        const hit = parsedFormulaV2Cache.get(cacheKey) ?? null;
        parsedFormulaV2Cache.delete(cacheKey);
        parsedFormulaV2Cache.set(cacheKey, hit);
        return hit;
    }

    let parsed: FormulaAstV2 | null = null;
    try {
        parsed = parseFormulaV2(expression, { lookupTables });
    } catch {
        parsed = null;
    }

    if (parsedFormulaV2Cache.size >= MAX_FORMULA_AST_CACHE) {
        const oldestKey = parsedFormulaV2Cache.keys().next().value;
        if (oldestKey !== undefined) {
            parsedFormulaV2Cache.delete(oldestKey);
        }
    }
    parsedFormulaV2Cache.set(cacheKey, parsed);
    return parsed;
}

function getCalculatedFormula(field: FieldSchema): string | null {
    return typeof field.formula === 'string' && field.formula.trim().length > 0
        ? field.formula
        : null;
}

interface IndexedVisibilityStep {
    kind: 'container' | 'repeater' | 'block_container' | 'block_def' | 'field';
    templatePath: string;
    containerTemplatePath?: string;
    typeKey?: string;
    dataKey?: string;
    blockType?: string;
    condition: SchemaNode['conditions']['visible'];
    anonKey?: string;
}

function buildVisibilityIndex(
    nodes: readonly SchemaNode[],
): Map<string, IndexedVisibilityStep[][]> {
    const index = new Map<string, IndexedVisibilityStep[][]>();
    let anonSeq = 0;

    const addChain = (templatePath: string, chain: IndexedVisibilityStep[]): void => {
        if (!templatePath) {
            return;
        }
        const existing = index.get(templatePath);
        if (existing) {
            existing.push(chain);
        } else {
            index.set(templatePath, [chain]);
        }
    };

    const resolveTemplateNodePath = (nodePath: string, scopePrefix: string): string => {
        if (!nodePath) {
            return '';
        }
        if (!scopePrefix) {
            return nodePath.startsWith('$.') ? nodePath.slice(2) : nodePath;
        }
        const pseudoScope: RepeaterRowScope = {
            path: scopePrefix,
            index: 0,
            row: {},
            parent: null,
        };
        return resolveFieldModelPath(nodePath, pseudoScope);
    };

    const walk = (
        list: readonly SchemaNode[],
        scopePrefix: string,
        ancestors: IndexedVisibilityStep[],
    ): void => {
        for (const node of list) {
            if (node.nodeType === 'display') {
                continue;
            }
            const templatePath = resolveTemplateNodePath(node.path, scopePrefix);
            if (node.nodeType === 'field') {
                const step: IndexedVisibilityStep = {
                    kind: 'field',
                    templatePath,
                    condition: node.conditions.visible,
                };
                addChain(templatePath, [...ancestors, step]);
                continue;
            }

            if (REPEATER_COMPONENTS.has(node.component)) {
                const step: IndexedVisibilityStep = {
                    kind: 'repeater',
                    templatePath,
                    condition: node.conditions.visible,
                };
                const nextChain = [...ancestors, step];
                addChain(templatePath, nextChain);
                if (templatePath) {
                    addChain(`${templatePath}.*`, nextChain);
                    walk(node.children, `${templatePath}.*`, nextChain);
                } else {
                    walk(node.children, scopePrefix, nextChain);
                }
                continue;
            }

            if (isBlockBuilderNode(node)) {
                const { typeKey, dataKey } = getBlockBuilderKeys(node);
                const containerStep: IndexedVisibilityStep = {
                    kind: 'block_container',
                    templatePath,
                    condition: node.conditions.visible,
                };
                const containerChain = [...ancestors, containerStep];
                addChain(templatePath, containerChain);
                if (templatePath) {
                    addChain(`${templatePath}.*`, containerChain);
                }
                for (const blockDef of getBlockDefinitions(node)) {
                    const blockStep: IndexedVisibilityStep = {
                        kind: 'block_def',
                        templatePath: templatePath ? `${templatePath}.*` : '',
                        containerTemplatePath: templatePath,
                        typeKey,
                        dataKey,
                        blockType: blockDef.type,
                        condition: blockDef.conditions.visible,
                    };
                    const blockChain = [...containerChain, blockStep];
                    if (templatePath) {
                        walk(blockDef.children, `${templatePath}.*.${dataKey}`, blockChain);
                    } else {
                        walk(blockDef.children, scopePrefix, blockChain);
                    }
                }
                continue;
            }

            const anonKey = !templatePath ? `__anon_${++anonSeq}` : undefined;
            const containerStep: IndexedVisibilityStep = {
                kind: 'container',
                templatePath,
                condition: node.conditions.visible,
                ...(anonKey !== undefined ? { anonKey } : {}),
            };
            const nextChain =
                templatePath || node.conditions.visible !== null
                    ? [...ancestors, containerStep]
                    : ancestors;
            if (templatePath) {
                addChain(templatePath, nextChain);
            }
            walk(node.children, scopePrefix, nextChain);
        }
    };

    walk(nodes, '', []);
    return index;
}

function instantiateTemplatePath(
    templatePath: string,
    concreteSegments: readonly string[],
): string {
    if (!templatePath) {
        return '';
    }
    const templateSegs = templatePath.split('.');
    const out: string[] = [];
    for (let i = 0; i < templateSegs.length; i += 1) {
        const seg = templateSegs[i];
        out.push(seg === '*' ? (concreteSegments[i] ?? '*') : (seg ?? ''));
    }
    return out.join('.');
}

function buildInitialServerFlags(schema: FormSchema): Record<string, boolean> {
    const out: Record<string, boolean> = {};
    const specs = schema.serverConditions;
    if (!specs) {
        return out;
    }
    for (const [key, spec] of Object.entries(specs)) {
        if (!isSafeKey(key)) {
            continue;
        }
        if (spec.scope) {
            if (spec.values && isPlainObject(spec.values)) {
                for (const [scopePath, val] of Object.entries(spec.values)) {
                    if (typeof val === 'boolean') {
                        out[`${key}@${scopePath}`] = val;
                    }
                }
            }
        } else if (typeof spec.value === 'boolean') {
            out[key] = spec.value;
        }
    }
    return out;
}

function findStepContainerByNameForLayout(
    nodes: readonly SchemaNode[],
    stepName: string,
): ContainerSchema | null {
    for (const node of nodes) {
        if (node.nodeType !== 'container') {
            continue;
        }
        if (node.component === 'step' && node.name === stepName) {
            return node;
        }
        const nested = findStepContainerByNameForLayout(node.children, stepName);
        if (nested) {
            return nested;
        }
    }
    return null;
}

function buildDefaultSchemaVariables(
    raw: SchemaVariables | null | undefined,
): SchemaVariables {
    return {
        context: raw && isPlainObject(raw.context) ? { ...raw.context } : {},
        user: {
            ...(raw && isPlainObject(raw.user) ? raw.user : {}),
            authenticated: raw?.user?.authenticated === true,
        },
    };
}

function deriveServerConditionsEndpoint(schema: FormSchema): string | null {
    if (
        typeof schema.serverConditionsEndpoint === 'string' &&
        schema.serverConditionsEndpoint.trim().length > 0
    ) {
        return schema.serverConditionsEndpoint.trim();
    }
    const validationEndpoint = schema.validation?.endpoint;
    if (typeof validationEndpoint === 'string' && /\/validate\/?$/.test(validationEndpoint)) {
        return validationEndpoint.replace(/\/validate\/?$/, '/conditions/evaluate');
    }
    return null;
}

function inspectReactiveFeatures(nodes: SchemaNode[]): {
    hasFormulas: boolean;
    hasDefaults: boolean;
    hasCalculated: boolean;
} {
    let hasFormulas = false;
    let hasDefaults = false;
    let hasCalculated = false;

    const walk = (list: SchemaNode[]): void => {
        for (const node of list) {
            if (node.nodeType === 'field') {
                if (
                    node.component === 'calculated' &&
                    !node.serverOnly &&
                    getCalculatedFormula(node) !== null
                ) {
                    hasCalculated = true;
                }
                if (node.formula && typeof node.formula === 'object' && node.formula.ast) {
                    hasFormulas = true;
                }
                if (node.defaultFrom) {
                    hasDefaults = true;
                }
            } else if (node.nodeType === 'container') {
                if (isBlockBuilderNode(node)) {
                    for (const block of getBlockDefinitions(node)) {
                        walk(block.children);
                    }
                } else {
                    walk(node.children);
                }
            }
            if (hasFormulas && hasDefaults && hasCalculated) {
                return;
            }
        }
    };

    walk(nodes);
    return { hasFormulas, hasDefaults, hasCalculated };
}

function readDefaultFromSourceValue(
    source: string,
    state: Record<string, unknown>,
    rowScope: RepeaterRowScope | null,
    variables: Record<string, unknown>,
): unknown {
    const varMatch = VARIABLE_REF_RE.exec(source);
    if (varMatch && varMatch[1] !== undefined) {
        return readVariableSafe(variables, varMatch[1]);
    }
    return getByPath(state, source, rowScope);
}

function getDefaultFromDeps(
    config: FieldDefaultFromConfig,
    state: Record<string, unknown>,
    rowScope: RepeaterRowScope | null,
    variables: Record<string, unknown>,
): unknown[] {
    if (config.kind === 'field') {
        return [cloneValue(readDefaultFromSourceValue(config.source, state, rowScope, variables))];
    }

    const deps: unknown[] = [];
    for (const fieldPath of config.dependencies.fields) {
        const val = fieldPath.includes('*')
            ? getWildcardByPath(state, fieldPath, rowScope, MAX_WILDCARD_ITEMS)
            : getByPath(state, fieldPath, rowScope);
        deps.push(cloneValue(val));
    }
    for (const varName of config.dependencies.variables) {
        deps.push(cloneValue(readVariableSafe(variables, varName)));
    }
    return deps;
}

function computeDefaultFromValue(
    config: FieldDefaultFromConfig,
    state: Record<string, unknown>,
    rowScope: RepeaterRowScope | null,
    variables: Record<string, unknown>,
    today: string,
    context?: EvaluationContext,
): unknown {
    if (config.kind === 'formula') {
        return cloneValue(
            evaluateFormulaSafely(config.ast, state, {
                rowScope,
                variables,
                today,
                ...(context ? { context } : {}),
            }),
        );
    }

    const rawSource = readDefaultFromSourceValue(config.source, state, rowScope, variables);
    const fallbackValue = config.fallback !== undefined ? cloneValue(config.fallback) : null;

    if (config.map !== null) {
        if (rawSource === null || rawSource === undefined || typeof rawSource === 'object') {
            return fallbackValue;
        }
        const key = String(rawSource);
        if (!isSafeKey(key) || !Object.prototype.hasOwnProperty.call(config.map, key)) {
            return fallbackValue;
        }
        const mapped = config.map[key];
        return mapped !== undefined ? cloneValue(mapped) : fallbackValue;
    }

    return isEmptyValue(rawSource) ? fallbackValue : cloneValue(rawSource);
}

function findFieldAndScopeByPath(
    nodes: SchemaNode[],
    targetPath: string,
    state: Record<string, unknown>,
    rowScope: RepeaterRowScope | null = null,
): { field: FieldSchema; rowScope: RepeaterRowScope | null } | null {
    for (const node of nodes) {
        if (node.nodeType === 'display') {
            continue;
        }
        if (node.nodeType === 'field') {
            if (resolveFieldModelPath(node.path, rowScope) === targetPath) {
                return { field: node, rowScope };
            }
            continue;
        }
        if (REPEATER_COMPONENTS.has(node.component)) {
            const containerPath = rowScope
                ? resolveFieldModelPath(node.path, rowScope)
                : node.path;
            const prefix = `${containerPath}.`;
            if (!targetPath.startsWith(prefix)) {
                continue;
            }
            const indexMatch = targetPath.slice(prefix.length).match(/^(\d+)(?:\.|$)/);
            if (!indexMatch || indexMatch[1] === undefined) {
                continue;
            }
            const idx = Number(indexMatch[1]);
            const rows = getByPath(state, containerPath, null);
            const rawRow = Array.isArray(rows) ? rows[idx] : null;
            if (!isPlainObject(rawRow)) {
                continue;
            }
            const nextScope: RepeaterRowScope = {
                path: `${containerPath}.${idx}`,
                index: idx,
                row: rawRow,
                parent: rowScope,
            };
            const found = findFieldAndScopeByPath(node.children, targetPath, state, nextScope);
            if (found) {
                return found;
            }
            continue;
        }
        if (isBlockBuilderNode(node)) {
            const containerPath = rowScope
                ? resolveFieldModelPath(node.path, rowScope)
                : node.path;
            const { typeKey, dataKey } = getBlockBuilderKeys(node);
            const prefix = `${containerPath}.`;
            if (!targetPath.startsWith(prefix)) {
                continue;
            }
            const match = targetPath
                .slice(prefix.length)
                .match(/^(\d+)\.([^.]+)(?:\.|$)/);
            if (!match || match[1] === undefined || match[2] !== dataKey) {
                continue;
            }
            const idx = Number(match[1]);
            const rows = getByPath(state, containerPath, null);
            const rawItem = Array.isArray(rows) ? rows[idx] : null;
            if (!isPlainObject(rawItem)) {
                continue;
            }
            const blockType = rawItem[typeKey];
            const rawData = rawItem[dataKey];
            if (typeof blockType !== 'string' || !isPlainObject(rawData)) {
                continue;
            }
            const blockDef = getBlockDefinitions(node).find((def) => def.type === blockType);
            if (!blockDef) {
                continue;
            }
            const nextScope: RepeaterRowScope = {
                path: `${containerPath}.${idx}.${dataKey}`,
                index: idx,
                row: rawData,
                parent: rowScope,
            };
            const found = findFieldAndScopeByPath(blockDef.children, targetPath, state, nextScope);
            if (found) {
                return found;
            }
            continue;
        }
        const found = findFieldAndScopeByPath(node.children, targetPath, state, rowScope);
        if (found) {
            return found;
        }
    }

    return null;
}

function readFlashPayload(pageInput: unknown, formId: string): FormFlashPayload | null {
    const extractFromPage = (candidate: unknown): FormFlashPayload | null => {
        if (!isPlainObject(candidate)) {
            return null;
        }
        const props = isPlainObject(candidate.props) ? candidate.props : null;
        const propsFlash = props && isPlainObject(props.flash) ? props.flash : null;
        const topFlash = isPlainObject(candidate.flash) ? candidate.flash : null;
        const raw = (propsFlash?.formBuilder ?? topFlash?.formBuilder) as unknown;

        if (!isPlainObject(raw) || raw.formId !== formId) {
            return null;
        }

        const createdOption = normalizeCreatedOption(raw.createdOption);
        const receipt = normalizeReceiptPayload(raw.receipt);
        const includeFeedback = hasRawFeedbackFields(raw);
        const feedback = includeFeedback ? normalizePrecognitionFeedback(raw) : null;

        return {
            formId: raw.formId,
            postSubmit: parsePostSubmitBehavior(raw.postSubmit),
            initialValues: isPlainObject(raw.initialValues) ? raw.initialValues : undefined,
            contextToken: typeof raw.contextToken === 'string' ? raw.contextToken : undefined,
            message: typeof raw.message === 'string' ? raw.message : undefined,
            reloadOnly: Array.isArray(raw.reloadOnly)
                ? raw.reloadOnly.filter((item): item is string => typeof item === 'string')
                : undefined,
            ...(receipt !== null ? { receipt } : {}),
            ...(createdOption !== null ? { createdOption } : {}),
            ...(isPlainObject(raw.meta) ? { meta: raw.meta as FormResponseMeta } : {}),
            ...(feedback !== null
                ? {
                      ...(raw.warnings !== undefined ? { warnings: feedback.warnings } : {}),
                      ...(raw.requiredWarnings !== undefined
                          ? { requiredWarnings: feedback.requiredWarnings }
                          : {}),
                      ...(raw.warningsRequireAcknowledgement !== undefined
                          ? {
                                warningsRequireAcknowledgement:
                                    feedback.warningsRequireAcknowledgement,
                            }
                          : {}),
                      ...(raw.positive !== undefined ? { positive: feedback.positive } : {}),
                      ...(raw.info !== undefined ? { info: feedback.info } : {}),
                      ...(raw.actionableErrors !== undefined
                          ? { actionableErrors: feedback.actionableErrors }
                          : {}),
                  }
                : {}),
        };
    };

    const fromArg = extractFromPage(pageInput);
    if (fromArg) {
        return fromArg;
    }

    try {
        return extractFromPage(usePage());
    } catch {
        return null;
    }
}

function collectStepContainers(nodes: SchemaNode[]): ContainerSchema[] {
    const steps: ContainerSchema[] = [];

    const walk = (list: SchemaNode[]): void => {
        for (const node of list) {
            if (node.nodeType === 'container') {
                if (node.component === 'step') {
                    steps.push(node);
                } else {
                    walk(node.children);
                }
            }
        }
    };

    walk(nodes);
    return steps;
}

function collectContainerFieldPaths(container: ContainerSchema): string[] {
    const paths: string[] = [];

    const walk = (nodes: SchemaNode[]): void => {
        for (const node of nodes) {
            if (node.nodeType === 'field') {
                paths.push(node.path);
            } else if (node.nodeType === 'container') {
                paths.push(node.path);
                walk(node.children);
            }
        }
    };

    paths.push(container.path);
    walk(container.children);
    return paths;
}

function collectVisibleFieldPaths(
    nodes: SchemaNode[],
    state: Record<string, unknown>,
    evaluateCond: (condition: ContainerSchema['conditions']['visible'], def: boolean) => boolean,
): string[] {
    const paths: string[] = [];

    const walk = (list: SchemaNode[], parentVisible: boolean): void => {
        for (const node of list) {
            if (node.nodeType === 'display') {
                continue;
            }
            if (node.nodeType === 'container') {
                const visible = parentVisible && evaluateCond(node.conditions.visible, true);
                if (!visible) {
                    continue;
                }
                if (
                    node.component === 'repeater' ||
                    node.component === 'table_repeater' ||
                    node.component === 'block_builder'
                ) {
                    paths.push(node.path);
                    continue;
                }
                walk(node.children, visible);
                continue;
            }
            if (parentVisible && evaluateCond(node.conditions.visible, true)) {
                paths.push(node.path);
            }
        }
    };

    walk(nodes, true);
    return paths;
}

function collectExcludedPaths(
    nodes: SchemaNode[],
    predicate: (field: FieldSchema) => boolean,
    prefix = '',
): string[] {
    const excluded: string[] = [];

    const walk = (list: SchemaNode[], currentPrefix: string): void => {
        for (const node of list) {
            if (node.nodeType === 'field') {
                if (predicate(node)) {
                    if (currentPrefix) {
                        const rel = node.path.startsWith('$.')
                            ? node.path.slice(2)
                            : node.path || node.name;
                        excluded.push(`${currentPrefix}.${rel}`);
                    } else {
                        excluded.push(node.path);
                    }
                }
            } else if (node.nodeType === 'container') {
                if (REPEATER_COMPONENTS.has(node.component)) {
                    const rel = node.path.startsWith('$.')
                        ? node.path.slice(2)
                        : node.path || node.name;
                    const containerPath = currentPrefix ? `${currentPrefix}.${rel}` : node.path;
                    walk(node.children, `${containerPath}.*`);
                } else if (isBlockBuilderNode(node)) {
                    const rel = node.path.startsWith('$.')
                        ? node.path.slice(2)
                        : node.path || node.name;
                    const containerPath = currentPrefix ? `${currentPrefix}.${rel}` : node.path;
                    const { dataKey } = getBlockBuilderKeys(node);
                    for (const block of getBlockDefinitions(node)) {
                        walk(block.children, `${containerPath}.*.${dataKey}`);
                    }
                } else {
                    walk(node.children, currentPrefix);
                }
            }
        }
    };

    walk(nodes, prefix);
    return excluded;
}

function seedInitialValues(schema: FormSchema): Record<string, unknown> {
    const seeded = isPlainObject(schema.initialValues) ? cloneValue(schema.initialValues) : {};
    const topLevelFields = collectFieldNodes(schema.schema, { includeRepeaters: false });

    for (const field of topLevelFields) {
        if (field.path.startsWith('$.') || field.path.includes('.*.')) {
            continue;
        }
        // Only seed missing non-repeater fields so initialValues stays authoritative
        if (getByPath(seeded, field.path) === null) {
            const parts = field.path.split('.');
            let cursor: Record<string, unknown> | undefined = seeded;
            let exists = true;
            for (const part of parts) {
                if (!cursor || !Object.prototype.hasOwnProperty.call(cursor, part)) {
                    exists = false;
                    break;
                }
                const next: unknown = cursor[part];
                cursor = isPlainObject(next) ? next : undefined;
            }
            if (!exists) {
                setByPathMutable(
                    seeded,
                    field.path,
                    field.default !== undefined ? cloneValue(field.default) : null,
                );
            }
        }
    }

    return seeded;
}

function deepMergePlainObjects(
    base: Record<string, unknown>,
    overlay: Record<string, unknown>,
): Record<string, unknown> {
    const result = cloneValue(base);
    for (const [key, value] of Object.entries(overlay)) {
        if (!isSafeKey(key)) {
            continue;
        }
        const existing = result[key];
        if (isPlainObject(existing) && isPlainObject(value)) {
            result[key] = deepMergePlainObjects(existing, value);
        } else {
            result[key] = cloneValue(value);
        }
    }
    return result;
}

function replaceReactiveObject(
    target: Record<string, unknown>,
    source: Record<string, unknown>,
): void {
    const cloned = isPlainObject(source) ? cloneValue(source) : {};
    for (const key of Object.keys(target)) {
        if (!Object.prototype.hasOwnProperty.call(cloned, key)) {
            delete target[key];
        }
    }
    for (const [key, val] of Object.entries(cloned)) {
        target[key] = val;
    }
}

function preserveMaskedPaths(
    current: Record<string, unknown>,
    snapshot: Record<string, unknown>,
    maskedPaths: readonly string[],
): Record<string, unknown> {
    const result = cloneValue(snapshot);
    const copyPattern = (
        curNode: unknown,
        resNode: unknown,
        segments: readonly string[],
        idx: number,
    ): void => {
        const seg = segments[idx];
        if (seg === undefined) {
            return;
        }
        if (seg === '*') {
            if (Array.isArray(curNode) && Array.isArray(resNode)) {
                const len = Math.min(curNode.length, resNode.length);
                for (let i = 0; i < len; i += 1) {
                    copyPattern(curNode[i], resNode[i], segments, idx + 1);
                }
            }
            return;
        }
        if (!isSafeKey(seg) || !isPlainObject(curNode) || !isPlainObject(resNode)) {
            return;
        }
        if (idx === segments.length - 1) {
            if (Object.prototype.hasOwnProperty.call(curNode, seg)) {
                resNode[seg] = cloneValue(curNode[seg]);
            }
            return;
        }
        copyPattern(curNode[seg], resNode[seg], segments, idx + 1);
    };

    for (const pattern of maskedPaths) {
        const segments = getPathSegments(pattern);
        if (segments.length > 0) {
            copyPattern(current, result, segments, 0);
        }
    }
    return result;
}

const DEFAULT_AUTOSAVE_CONFIG: FormSchema['autosave'] = {
    enabled: false,
    driver: 'null',
    debounceMs: 1500,
    endpoint: null,
    ttlHours: 72,
    pendingRestore: null,
};

export function useFormBuilder(
    schemaSource: MaybeRefOrGetter<FormSchema>,
    options: UseFormBuilderOptions = {},
): FormBuilderRuntime {
    const schemaOverride = shallowRef<FormSchema | null>(null);
    const schema = computed(() => schemaOverride.value ?? toValue(schemaSource));
    watch(
        () => toValue(schemaSource),
        () => {
            schemaOverride.value = null;
        },
    );
    const initialSnapshot = shallowRef<Record<string, unknown>>(seedInitialValues(schema.value));
    const values = reactive<Record<string, unknown>>(cloneValue(initialSnapshot.value));
    const contextToken = shallowRef(schema.value.contextToken);
    const verificationTokens = shallowRef<Record<string, string>>({});

    function setVerificationToken(fieldPath: string, token: string | null): void {
        const trimmedPath = fieldPath.trim();
        const segments = getPathSegments(trimmedPath);
        if (segments.length === 0 || !segments.every(isSafeKey)) {
            return;
        }
        const next = { ...verificationTokens.value };
        if (token && token.length > 0) {
            next[trimmedPath] = token;
        } else {
            delete next[trimmedPath];
        }
        verificationTokens.value = next;
    }

    function wipePath(target: Record<string, unknown>, path: string): void {
        const segments = getPathSegments(path);
        if (segments.length === 0) {
            return;
        }
        const walk = (cursor: unknown, idx: number): void => {
            const seg = segments[idx];
            if (seg === undefined) {
                return;
            }
            if (seg === '*') {
                if (Array.isArray(cursor)) {
                    for (const item of cursor) {
                        walk(item, idx + 1);
                    }
                }
                return;
            }
            if (!isSafeKey(seg) || !isPlainObject(cursor)) {
                return;
            }
            if (idx === segments.length - 1) {
                if (Object.prototype.hasOwnProperty.call(cursor, seg)) {
                    cursor[seg] = null;
                }
                return;
            }
            walk(cursor[seg], idx + 1);
        };
        walk(target, 0);
    }

    const botDetectionOverride = shallowRef<BotDetectionSchema | null | undefined>(undefined);

    function handleAuthMismatch(): void {
        const paths = new Set<string>([
            ...redactedPaths.value,
            ...maskedFieldPaths.value,
            ...(schema.value.session?.sensitivePaths ?? []),
        ]);
        for (const path of paths) {
            wipePath(values, path);
        }
        verificationTokens.value = {};
        botDetection.clearClearance();
        history.clear();
        void autosave.clear();
        emitEvent('session-expired', {
            formId: schema.value.id,
            reason: 'mismatch',
        });
    }

    const sessionRecovery = useSessionRecovery({
        contextRefreshEndpoint: () => schema.value.contextRefreshEndpoint ?? null,
        contextToken,
        formId: () => schema.value.id,
        session: () => schema.value.session ?? null,
        onRecovered: (_token, payload) => {
            if (payload && payload.botDetection !== undefined) {
                botDetectionOverride.value = payload.botDetection;
            }
        },
        onAuthMismatch: handleAuthMismatch,
        onIdleExpired: () => {
            emitEvent('session-expired', {
                formId: schema.value.id,
                reason: 'idle',
            });
        },
    });

    const botDetection = useBotDetection(() => schema.value, {
        contextToken,
        botDetection: botDetectionOverride,
        onAutoResubmit: () => {
            void submit();
        },
        onStatusChange: (payload) => {
            emitEvent('bot-status', payload);
        },
        onChallenge: (payload) => {
            emitEvent('bot-challenge', payload);
        },
        onBlocked: (payload) => {
            emitEvent('bot-blocked', payload);
        },
    });

    const touchedSet = shallowRef<Set<string>>(new Set());
    const touchedByUserSet = shallowRef<Set<string>>(new Set());
    const computedVariablesRef = shallowRef<Record<string, unknown>>({});
    const computedVariables = computed<Record<string, unknown>>(() => computedVariablesRef.value);
    const variablesOverride = shallowRef<SchemaVariables | null>(null);
    const variables = computed<SchemaVariables>(
        () => variablesOverride.value ?? buildDefaultSchemaVariables(schema.value.variables),
    );
    const calculatedValuesRef = shallowRef<Record<string, unknown>>({});
    const isV2EngineActive = computed<boolean>(() => schema.value.engine?.version === ENGINE_VERSION);
    const engineMismatch = computed<boolean>(
        () =>
            schema.value.engine !== null &&
            schema.value.engine !== undefined &&
            schema.value.engine.version !== ENGINE_VERSION,
    );
    const engineClockSkewMs = shallowRef(0);
    let lastClockHeaderSynced = false;

    function syncInitialServerNow(): void {
        const raw = schema.value.engine?.serverNow;
        if (!raw) {
            engineClockSkewMs.value = 0;
            lastClockHeaderSynced = false;
            return;
        }
        const parsed = parseServerTimeHeader(raw);
        engineClockSkewMs.value = parsed !== null ? Math.round(parsed - Date.now()) : 0;
        lastClockHeaderSynced = false;
    }
    syncInitialServerNow();

    function applyServerTime(rawHeader: string | null | undefined, rttMs?: number): void {
        if (rttMs !== undefined && (!Number.isFinite(rttMs) || rttMs < 0 || rttMs > 2000)) {
            return;
        }
        const parsed = parseServerTimeHeader(rawHeader);
        if (parsed === null) {
            return;
        }
        const midpoint = rttMs !== undefined ? rttMs / 2 : 0;
        engineClockSkewMs.value = Math.round(parsed + midpoint - Date.now());
        lastClockHeaderSynced = true;
    }

    const serverClockSkewMs = computed<number>(() =>
        lastClockHeaderSynced || schema.value.engine?.serverNow
            ? engineClockSkewMs.value
            : sessionRecovery.serverClockSkewMs.value,
    );

    function getEngineNowMs(): number {
        return Date.now() + serverClockSkewMs.value;
    }

    const lastDefaultDeps = new Map<string, unknown[]>();
    const visitedSteps = ref<Set<string>>(new Set());
    const blurValidatedFields = new Set<string>();
    const fieldIndexMap = computed(() => {
        const map = new Map<string, FieldSchema>();
        for (const field of collectFieldNodes(schema.value.schema, { includeRepeaters: false })) {
            map.set(field.path, field);
        }
        return map;
    });
    const reactiveFeatures = computed(() => inspectReactiveFeatures(schema.value.schema));
    const hasComputedVariables = computed(
        () => (schema.value.computedVariables?.length ?? 0) > 0,
    );
    const hasReactiveDerivations = computed(
        () =>
            reactiveFeatures.value.hasFormulas ||
            reactiveFeatures.value.hasDefaults ||
            reactiveFeatures.value.hasCalculated ||
            hasComputedVariables.value,
    );
    const maskedFieldPaths = computed<string[]>(() => {
        return collectExcludedPaths(schema.value.schema, (field) => Boolean(field.masked));
    });
    const visibilityIndex = computed(() => buildVisibilityIndex(schema.value.schema));
    const redactedPaths = computed<ReadonlySet<string>>(() => {
        return new Set(
            collectExcludedPaths(
                schema.value.schema,
                (field) =>
                    Boolean(field.masked) ||
                    field.component === 'password' ||
                    field.props?.sensitive === true,
            ),
        );
    });

    const submitting = shallowRef(false);
    const savingDraft = shallowRef(false);
    const activeDraftId = shallowRef<string | null>(schema.value.drafts?.activeDraftId ?? null);
    const availableDrafts = shallowRef<readonly DraftSummary[]>(
        Array.isArray(schema.value.drafts?.availableDrafts)
            ? [...schema.value.drafts.availableDrafts]
            : [],
    );
    const receiptState = shallowRef<FormReceiptPayload | null>(null);
    const remoteTabUpdate = shallowRef<CrossTabMessage | null>(null);
    const localErrors = ref<Record<string, string[]>>({});
    const warningsState = shallowRef<Record<string, string[]>>({});
    const requiredWarningsState = shallowRef<readonly string[]>([]);
    const positiveFeedbackState = shallowRef<Record<string, string>>({});
    const infoFeedbackState = shallowRef<Record<string, string>>({});
    const actionableErrorsState = shallowRef<Record<string, ActionableErrorPayload[]>>({});
    const acknowledgedWarningsSet = shallowRef<Set<string>>(new Set());
    const warningsRequireAcknowledgementState = shallowRef(false);
    const warningFocusSeq = ref(0);
    const activeActionName = shallowRef<string | null>(null);
    const activeStep = shallowRef<string | null>(null);
    const stepHistory = shallowRef<string[]>([]);
    const earlyEnd = shallowRef<StepEarlyEndState | null>(null);
    const revealRequest = shallowRef<RevealPathRequest | null>(null);
    let revealSeq = 0;
    let payloadTransformer: FormPayloadTransformer | null = null;
    let submitGuard: (() => boolean) | null = null;
    const submitInterceptors = new Map<string, FormSubmitInterceptor>();
    const capacityHoldHashes = shallowRef<Record<string, string>>({});
    const capacityHoldHashSeq = new Map<string, number>();
    let pendingTimerStartScope: string | null = null;
    let pendingTimerExpiredId: string | null = null;
    const pendingConfirmAction = shallowRef<ActionSchema | null>(null);
    let pendingConfirmCallback: (() => void) | null = null;
    let confirmingPending = false;

    const pendingValidateResolvers = new Set<() => void>();
    const pendingSubmitSettles = new Set<() => void>();
    const pendingDraftAborts = new Set<AbortController>();
    const pendingSubmitAborts = new Set<AbortController>();
    const pendingReviewAborts = new Set<AbortController>();
    let loadDraftSeq = 0;
    let isCascading = false;
    let disposed = false;

    const MAX_DEBUG_LOG_ENTRIES = 50;
    const debugLogEntries = shallowRef<readonly FormDebugLogEntry[]>([]);
    let nextDebugLogId = 1;

    function isDebugInspectorEnabled(): boolean {
        return schema.value.dev?.inspectorEnabled === true;
    }

    function getNowMs(): number {
        return typeof performance !== 'undefined' ? performance.now() : Date.now();
    }

    function scrubDebugUrl(rawUrl: string): string {
        let scrubbed = rawUrl;
        const token = contextToken.value;
        if (token && token.length >= 4) {
            const encodedToken = encodeURIComponent(token);
            if (encodedToken !== token) {
                scrubbed = scrubbed.split(encodedToken).join(REDACTED_MASK);
            }
            scrubbed = scrubbed.split(token).join(REDACTED_MASK);
        }
        return scrubbed.replace(
            /([?&](?:token|contextToken)=)[^&#]+/gi,
            `$1${REDACTED_MASK}`,
        );
    }

    function recordDebugLog(entry: Omit<FormDebugLogEntry, 'id' | 'timestamp'>): void {
        if (disposed || !isDebugInspectorEnabled()) {
            return;
        }
        const nextEntry: FormDebugLogEntry = {
            id: nextDebugLogId++,
            timestamp: new Date().toISOString(),
            kind: entry.kind,
            url: scrubDebugUrl(entry.url),
            status: entry.status,
            durationMs: Math.max(0, Math.round(entry.durationMs)),
            paths: entry.paths.slice(0, 50),
            ok: entry.ok,
            errorCount: entry.errorCount,
        };
        debugLogEntries.value = [nextEntry, ...debugLogEntries.value].slice(
            0,
            MAX_DEBUG_LOG_ENTRIES,
        );
    }

    function clearDebugLog(): void {
        debugLogEntries.value = [];
    }

    const spamState = reactive<FormSpamState>({
        honeypotValue: '',
        captchaToken: '',
    });

    function setHoneypotValue(value: string): void {
        spamState.honeypotValue = value;
    }

    function setCaptchaToken(token: string): void {
        spamState.captchaToken = token;
    }

    function getSpamPayload(): Record<string, string> {
        const spamConfig = schema.value.spam;
        if (!spamConfig) {
            return {};
        }
        const payload: Record<string, string> = {};
        const hp = spamConfig.honeypot;
        if (hp) {
            const fieldName = typeof hp.fieldName === 'string' ? hp.fieldName.trim() : '';
            const tokenField = typeof hp.tokenField === 'string' ? hp.tokenField.trim() : '';
            if (
                fieldName &&
                tokenField &&
                isSafeKey(fieldName) &&
                isSafeKey(tokenField) &&
                fieldName !== tokenField
            ) {
                payload[fieldName] = spamState.honeypotValue;
                payload[tokenField] = hp.token;
            }
        }
        const captchaField = getCaptchaFieldName(spamConfig.captcha?.provider);
        if (captchaField) {
            payload[captchaField] = spamState.captchaToken;
        }
        return payload;
    }

    const availability = computed<FormAvailabilityState | null>(
        () => schema.value.availability ?? null,
    );
    const isReadOnlyOrClosedMode = computed<boolean>(
        () =>
            schema.value.mode === 'view' ||
            schema.value.mode === 'comparison' ||
            availability.value?.open === false,
    );

    const reviewsConfig = computed<FormReviewsConfig | null>(() => schema.value.reviews ?? null);
    const reviewCommentsState = shallowRef<Record<string, ReviewCommentItem[]>>(
        cloneReviewComments(schema.value.reviewComments),
    );
    const serverLockedFieldsOverride = shallowRef<readonly string[] | null>(null);
    const serverFlaggedFieldsOverride = shallowRef<readonly string[] | null>(null);

    const lockedFields = computed<readonly string[]>(() => {
        if (!reviewsConfig.value?.enabled) {
            return [];
        }
        return serverLockedFieldsOverride.value ?? reviewsConfig.value.lockedFields ?? [];
    });
    const lockedFieldSet = computed<ReadonlySet<string>>(() => new Set(lockedFields.value));

    const flaggedFields = computed<readonly string[]>(() => {
        if (!reviewsConfig.value?.enabled) {
            return [];
        }
        return serverFlaggedFieldsOverride.value ?? reviewsConfig.value.flaggedFields ?? [];
    });
    const flaggedFieldSet = computed<ReadonlySet<string>>(() => new Set(flaggedFields.value));

    const presence = useFormPresence(() =>
        availability.value?.open === false ? null : schema.value.presence,
    );
    const softLockedFields = computed<readonly string[]>(() =>
        Object.keys(presence.activeEditorsByField.value),
    );

    let partialCaptureScope = effectScope(true);
    function createPartialCapture(): ReturnType<typeof usePartialCapture> {
        return (
            partialCaptureScope.run(() =>
                usePartialCapture({
                    config: () =>
                        isReadOnlyOrClosedMode.value ? null : schema.value.partialCapture,
                    getContextToken: () => contextToken.value,
                }),
            ) ?? usePartialCapture({ config: () => null })
        );
    }
    let partialCapture = createPartialCapture();

    function resetPartialCapture(): void {
        partialCapture.stop();
        partialCaptureScope.stop();
        partialCaptureScope = effectScope(true);
        partialCapture = createPartialCapture();
    }

    const telemetry = useFormTelemetry({
        config: () => schema.value.telemetry,
        formId: () => schema.value.id,
        getContextToken: () => contextToken.value,
        enabled: () => schema.value.telemetry?.enabled === true && !isReadOnlyOrClosedMode.value,
    });

    const NON_FIELD_ERROR_KEYS = new Set<string>(['_form', '_spam', '_warnings']);
    let formMountedAtMs = getNowMs();
    let stepEnteredAtMs = formMountedAtMs;
    let hasSubmittedForm = false;
    let stepDropTracked = false;

    function getElapsedMs(sinceMs: number): number {
        return Math.max(0, Math.round(getNowMs() - sinceMs));
    }

    function trackValidationErrors(errorMap: Record<string, string[]>): void {
        for (const [fieldPath, list] of Object.entries(errorMap)) {
            if (NON_FIELD_ERROR_KEYS.has(fieldPath) || list.length === 0) {
                continue;
            }
            telemetry.trackValidationFailed(fieldPath, 'validation');
        }
    }

    const emitEvent: FormBuilderEventEmitter = (event, ...args) => {
        if (isDebugInspectorEnabled()) {
            if (event === 'remote-loaded') {
                const payload = args[0] as FormBuilderEvents['remote-loaded'][0];
                const remoteEndpoint =
                    fieldIndexMap.value.get(payload.path)?.remote?.endpoint ??
                    `options:${payload.path}`;
                recordDebugLog({
                    kind: 'options',
                    url: `${remoteEndpoint}?page=${payload.page}`,
                    status: 200,
                    durationMs: 0,
                    paths: [payload.path],
                    ok: true,
                    errorCount: 0,
                });
            } else if (event === 'lookup-completed') {
                const payload = args[0] as FormBuilderEvents['lookup-completed'][0];
                const lookupEndpoint =
                    fieldIndexMap.value.get(payload.path)?.lookup?.endpoint ??
                    `lookup:${payload.path}`;
                recordDebugLog({
                    kind: 'lookup',
                    url: lookupEndpoint,
                    status: 200,
                    durationMs: 0,
                    paths: [payload.path, ...payload.appliedFields],
                    ok: payload.found,
                    errorCount: payload.found ? 0 : 1,
                });
            }
        }
        options.onEvent?.(event, ...args);
    };

    let serverConditionsRef: ReturnType<typeof useServerConditions> | null = null;
    const initialServerFlags = computed<Record<string, boolean>>(() =>
        buildInitialServerFlags(schema.value),
    );

    function buildEvaluationContext(
        rowScope: RepeaterRowScope | null = null,
        visiting: Set<string> = new Set(),
        memo: Map<string, boolean> = new Map(),
        computedOverride?: Record<string, unknown>,
        stateOverride?: Record<string, unknown>,
        cycleFlag?: { hit: boolean },
    ): EvaluationContext {
        const activeState = stateOverride ?? values;
        return {
            state: activeState,
            scope: toEvaluationScope(rowScope),
            computed: computedOverride ?? computedVariablesRef.value,
            variables: variables.value,
            lookupTables: schema.value.lookupTables ?? {},
            serverFlags: serverConditionsRef
                ? serverConditionsRef.flags
                : initialServerFlags.value,
            isHidden: (concretePath: string) =>
                isConcretePathHidden(
                    concretePath,
                    visiting,
                    memo,
                    activeState,
                    computedOverride,
                    cycleFlag,
                ),
            engine: {
                timezone: schema.value.engine?.timezone ?? schema.value.ui.timezone ?? 'UTC',
                locale: schema.value.engine?.locale ?? 'en',
                now: getEngineNowMs,
            },
        };
    }

    function evaluateVisibilityChain(
        chain: readonly IndexedVisibilityStep[],
        concreteSegments: readonly string[],
        targetPath: string,
        activeState: Record<string, unknown>,
        visiting: Set<string>,
        memo: Map<string, boolean>,
        computedOverride: Record<string, unknown> | undefined,
        localCycle: { hit: boolean },
    ): boolean | null {
        let currentScope: RepeaterRowScope | null = null;

        for (let stepIdx = 0; stepIdx < chain.length; stepIdx += 1) {
            const step = chain[stepIdx];
            if (!step) {
                continue;
            }
            if (step.kind === 'block_def') {
                const containerPath = instantiateTemplatePath(
                    step.containerTemplatePath ?? '',
                    concreteSegments,
                );
                const containerLen = step.containerTemplatePath
                    ? step.containerTemplatePath.split('.').length
                    : 0;
                const idxStr = concreteSegments[containerLen];
                if (idxStr === undefined || !/^\d+$/.test(idxStr)) {
                    return null;
                }
                const idx = Number(idxStr);
                const rawItem = getByPath(activeState, `${containerPath}.${idx}`, null);
                if (
                    !isPlainObject(rawItem) ||
                    !step.typeKey ||
                    !step.dataKey ||
                    rawItem[step.typeKey] !== step.blockType
                ) {
                    return null;
                }
                const blockData = rawItem[step.dataKey];
                if (!isPlainObject(blockData)) {
                    return null;
                }
                if (step.condition) {
                    const stepKey = `${containerPath}.${idx}:block:${step.blockType ?? ''}`;
                    if (visiting.has(stepKey)) {
                        localCycle.hit = true;
                    } else {
                        visiting.add(stepKey);
                        try {
                            const visible = evaluateConditionV2(
                                normalizeToConditionAstV2(step.condition),
                                buildEvaluationContext(
                                    currentScope,
                                    visiting,
                                    memo,
                                    computedOverride,
                                    activeState,
                                    localCycle,
                                ),
                            );
                            if (!visible) {
                                return false;
                            }
                        } finally {
                            visiting.delete(stepKey);
                        }
                    }
                }
                currentScope = {
                    path: `${containerPath}.${idx}.${step.dataKey}`,
                    index: idx,
                    row: blockData,
                    parent: currentScope,
                };
                continue;
            }

            const stepConcretePath = step.templatePath
                ? instantiateTemplatePath(step.templatePath, concreteSegments)
                : (step.anonKey ?? '');
            const isTargetSelf =
                stepIdx === chain.length - 1 && stepConcretePath === targetPath;

            if (step.condition) {
                const alreadyVisiting =
                    !isTargetSelf && stepConcretePath !== '' && visiting.has(stepConcretePath);
                if (alreadyVisiting) {
                    localCycle.hit = true;
                } else {
                    const addedStep =
                        !isTargetSelf && stepConcretePath !== '' && !visiting.has(stepConcretePath);
                    if (addedStep) {
                        visiting.add(stepConcretePath);
                    }
                    try {
                        const visible = evaluateConditionV2(
                            normalizeToConditionAstV2(step.condition),
                            buildEvaluationContext(
                                currentScope,
                                visiting,
                                memo,
                                computedOverride,
                                activeState,
                                localCycle,
                            ),
                        );
                        if (!visible) {
                            return false;
                        }
                    } finally {
                        if (addedStep) {
                            visiting.delete(stepConcretePath);
                        }
                    }
                }
            }

            if (step.kind === 'repeater' && step.templatePath) {
                const containerLen = step.templatePath.split('.').length;
                const idxStr = concreteSegments[containerLen];
                if (idxStr !== undefined && /^\d+$/.test(idxStr)) {
                    const idx = Number(idxStr);
                    const framePath = `${stepConcretePath}.${idx}`;
                    const rawRow = getByPath(activeState, framePath, null);
                    if (!isPlainObject(rawRow)) {
                        return true;
                    }
                    currentScope = {
                        path: framePath,
                        index: idx,
                        row: rawRow,
                        parent: currentScope,
                    };
                }
            }
        }

        return true;
    }

    function isConcretePathHidden(
        concretePath: string,
        visiting: Set<string> = new Set(),
        memo: Map<string, boolean> = new Map(),
        stateOverride?: Record<string, unknown>,
        computedOverride?: Record<string, unknown>,
        cycleFlag?: { hit: boolean },
    ): boolean {
        if (!isV2EngineActive.value || concretePath === '') {
            return false;
        }
        if (visiting.has(concretePath)) {
            if (cycleFlag) {
                cycleFlag.hit = true;
            }
            return false;
        }
        const cached = memo.get(concretePath);
        if (cached !== undefined) {
            return cached;
        }

        const index = visibilityIndex.value;
        const concreteSegments = concretePath.split('.');
        let chains = index.get(concretePath);
        if (!chains) {
            const wildcardKey = concreteSegments
                .map((seg) => (/^\d+$/.test(seg) ? '*' : seg))
                .join('.');
            chains = index.get(wildcardKey);
        }
        if (!chains || chains.length === 0) {
            memo.set(concretePath, false);
            return false;
        }

        const activeState = stateOverride ?? values;
        const localCycle = { hit: false };
        visiting.add(concretePath);
        let hidden = false;
        try {
            for (const chain of chains) {
                const visible = evaluateVisibilityChain(
                    chain,
                    concreteSegments,
                    concretePath,
                    activeState,
                    visiting,
                    memo,
                    computedOverride,
                    localCycle,
                );
                if (visible === null) {
                    continue;
                }
                hidden = !visible;
                break;
            }
        } finally {
            visiting.delete(concretePath);
        }

        if (localCycle.hit) {
            if (cycleFlag) {
                cycleFlag.hit = true;
            }
        } else {
            memo.set(concretePath, hidden);
        }
        return hidden;
    }

    function applyMeta(meta: FormResponseMeta | null | undefined): void {
        if (!meta || !isPlainObject(meta)) {
            return;
        }
        if (meta.variables && isPlainObject(meta.variables)) {
            const rawVars = meta.variables as Record<string, unknown>;
            const current = variables.value;
            const nextContext: Record<string, ContextValue> = { ...current.context };
            const nextUser: Record<string, ContextValue> & { authenticated: boolean } = {
                ...current.user,
                authenticated: current.user.authenticated,
            };
            const hasStructured = isPlainObject(rawVars.context) || isPlainObject(rawVars.user);
            if (isPlainObject(rawVars.context)) {
                for (const [key, val] of Object.entries(rawVars.context)) {
                    if (isSafeKey(key)) {
                        nextContext[key] = cloneValue(val) as ContextValue;
                    }
                }
            }
            if (isPlainObject(rawVars.user)) {
                for (const [key, val] of Object.entries(rawVars.user)) {
                    if (!isSafeKey(key)) {
                        continue;
                    }
                    if (key === 'authenticated') {
                        nextUser.authenticated = Boolean(val);
                    } else {
                        nextUser[key] = cloneValue(val) as ContextValue;
                    }
                }
            }
            if (!hasStructured) {
                for (const [key, val] of Object.entries(rawVars)) {
                    if (isSafeKey(key)) {
                        nextContext[key] = cloneValue(val) as ContextValue;
                    }
                }
            }
            variablesOverride.value = { context: nextContext, user: nextUser };
        }
        if (meta.serverConditions && isPlainObject(meta.serverConditions)) {
            const cleanFlags: Record<string, boolean> = {};
            for (const [key, val] of Object.entries(meta.serverConditions)) {
                if (isSafeKey(key) && typeof val === 'boolean') {
                    cleanFlags[key] = val;
                }
            }
            if (Object.keys(cleanFlags).length > 0 && serverConditionsRef) {
                serverConditionsRef.applyServerFlags(cleanFlags);
            }
        }
        if (meta.calculated && isPlainObject(meta.calculated)) {
            const nextCalculated = { ...calculatedValuesRef.value };
            for (const [calcPath, val] of Object.entries(meta.calculated)) {
                const segs = getPathSegments(calcPath);
                if (segs.length === 0 || !segs.every(isSafeKey)) {
                    continue;
                }
                nextCalculated[calcPath] = cloneValue(val);
                setByPathMutable(values, calcPath, cloneValue(val));
            }
            calculatedValuesRef.value = nextCalculated;
        }
    }

    const serverConditions = useServerConditions({
        specs: () => schema.value.serverConditions ?? {},
        state: () => values,
        variables: () => variables.value,
        endpoint: () => deriveServerConditionsEndpoint(schema.value),
        contextToken: () => contextToken.value,
        isHidden: (concretePath) => isConcretePathHidden(concretePath),
        enabled: () =>
            Boolean(deriveServerConditionsEndpoint(schema.value)) &&
            Object.keys(schema.value.serverConditions ?? {}).length > 0 &&
            !isReadOnlyOrClosedMode.value,
        onServerTime: (iso, rttMs) => {
            applyServerTime(iso, rttMs);
        },
        onVariables: (vars) => {
            applyMeta({ variables: vars as Partial<SchemaVariables> });
        },
    });
    serverConditionsRef = serverConditions;

    if (schema.value.meta) {
        applyMeta(schema.value.meta);
    }

    const conditions = useConditions(
        () => values,
        undefined,
        () => computedVariablesRef.value,
        {
            engineVersion: () => (isV2EngineActive.value ? ENGINE_VERSION : 1),
            evaluationContext: (rowScope) => buildEvaluationContext(rowScope ?? null),
            onClockRollover: () => {
                if (!disposed) {
                    runStabilization();
                }
            },
        },
    );

    // Initialize Inertia form (+ native Precognition when enabled)
    const usePrecognition =
        schema.value.validation?.usePrecognition === true &&
        Boolean(schema.value.validation?.endpoint);

    const rawInertiaForm = useForm<InertiaFormData>(
        cloneValue(initialSnapshot.value) as InertiaFormData,
    );

    const precogForm = usePrecognition
        ? rawInertiaForm
              .withPrecognition('post', () => schema.value.validation?.endpoint ?? '')
              .withAllErrors()
              .setValidationTimeout(
                  schema.value.validation?.debounceMs ?? DEFAULT_VALIDATION_DEBOUNCE_MS,
              )
        : null;

    const activeForm = precogForm ?? rawInertiaForm;

    function buildSubmitSnapshot(
        includeSpam = false,
        botPayload: BotPayload | null = null,
    ): Record<string, unknown> {
        const baseSnapshot = applyClearHiddenToSnapshot(
            schema.value.schema,
            values,
            schema.value.ui.clearWhenHidden,
            computedVariablesRef.value,
            isV2EngineActive.value
                ? {
                      evaluationContext: (rowScope, snapshotState) =>
                          buildEvaluationContext(
                              rowScope,
                              new Set(),
                              new Map(),
                              computedVariablesRef.value,
                              snapshotState,
                          ),
                  }
                : undefined,
        );
        const snapshot = payloadTransformer
            ? cloneValue(payloadTransformer(baseSnapshot))
            : baseSnapshot;
        snapshot.contextToken = contextToken.value;
        if (activeActionName.value) {
            snapshot._action = activeActionName.value;
        }
        if (acknowledgedWarningsSet.value.size > 0) {
            snapshot.acknowledged_warnings = Array.from(acknowledgedWarningsSet.value);
        }
        if (Object.keys(verificationTokens.value).length > 0) {
            snapshot._fb_verifications = { ...verificationTokens.value };
        }
        if (includeSpam) {
            const spamPayload = getSpamPayload();
            for (const [key, val] of Object.entries(spamPayload)) {
                if (isSafeKey(key)) {
                    snapshot[key] = val;
                }
            }
        }
        if (botPayload !== null) {
            snapshot._fb_bot = botPayload;
        }
        return snapshot;
    }

    // Register a single permanent transformer; spam/bot fields are gated by one-shot flags
    // that reset immediately on read so Precognition payloads never carry honeypot/captcha/bot fields.
    let includeSpamInNextTransform = false;
    let pendingBotPayload: BotPayload | null = null;
    activeForm.transform(() => {
        const includeSpam = includeSpamInNextTransform;
        const botPayload = pendingBotPayload;
        includeSpamInNextTransform = false;
        pendingBotPayload = null;
        return buildSubmitSnapshot(includeSpam, botPayload) as InertiaFormData;
    });

    const validating = computed(() => Boolean(precogForm?.validating));

    // Synchronize normalized errors from Inertia / Precognition form errors
    const errors = computed<Record<string, string[]>>(() => {
        const fromForm = normalizeErrorsMap(
            (activeForm.errors ?? {}) as Record<string, unknown>,
        );
        const fromLocal = localErrors.value;
        const merged: Record<string, string[]> = { ...fromForm };
        for (const [key, list] of Object.entries(fromLocal)) {
            if (list.length > 0 && !merged[key]) {
                merged[key] = list;
            }
        }
        return merged;
    });

    const hasErrors = computed(() => Object.keys(errors.value).length > 0);
    const hasWarnings = computed(() => Object.keys(warningsState.value).length > 0);
    const hasUnacknowledgedRequiredWarnings = computed(() =>
        requiredWarningsState.value.some((token) => !acknowledgedWarningsSet.value.has(token)),
    );

    const dirtyFields = computed<string[]>(() => {
        const keys = new Set<string>([
            ...Object.keys(initialSnapshot.value),
            ...Object.keys(values),
        ]);
        const dirty: string[] = [];
        for (const key of keys) {
            if (!deepEqual(values[key], initialSnapshot.value[key])) {
                dirty.push(key);
            }
        }
        return dirty;
    });

    const isDirty = computed(() => dirtyFields.value.length > 0);

    const allSteps = computed(() => collectStepContainers(schema.value.schema));

    const visibleStepContainers = computed<ContainerSchema[]>(() =>
        allSteps.value.filter((step) => conditions.evaluateContainer(step).visible),
    );

    const visibleSteps = computed<StepRuntimeState[]>(() => {
        return allSteps.value
            .map((step, index) => {
                const visible = conditions.evaluateContainer(step).visible;
                const errorCount = getErrorCountForContainer(step);
                const status = resolveStepStatus(step.name, visible, errorCount);
                return {
                    name: step.name,
                    label: step.label ?? step.name,
                    index,
                    visible,
                    status,
                    errorCount,
                    skippable: step.props.skippable === true,
                    optional: step.props.optional === true,
                };
            })
            .filter((step) => step.visible);
    });

    const stepStates = computed<StepRuntimeState[]>(() => {
        return allSteps.value.map((step, index) => {
            const visible = conditions.evaluateContainer(step).visible;
            const errorCount = getErrorCountForContainer(step);
            const status = resolveStepStatus(step.name, visible, errorCount);
            return {
                name: step.name,
                label: step.label ?? step.name,
                index,
                visible,
                status,
                errorCount,
                skippable: step.props.skippable === true,
                optional: step.props.optional === true,
            };
        });
    });

    const lastEditableFieldPath = computed<string | null>(() => {
        const schemaNodes = schema.value.schema;
        if (!Array.isArray(schemaNodes)) {
            return null;
        }
        const isWizard = visibleSteps.value.length > 0;
        const scopeNodes =
            isWizard && activeStep.value
                ? (findStepContainerByNameForLayout(schemaNodes, activeStep.value)?.children ??
                  schemaNodes)
                : schemaNodes;

        let lastPath: string | null = null;
        const walk = (nodes: readonly SchemaNode[], parentVisible: boolean): void => {
            for (const node of nodes) {
                if (node.nodeType === 'display') {
                    continue;
                }
                if (node.nodeType === 'container') {
                    if (REPEATER_COMPONENTS.has(node.component)) {
                        continue;
                    }
                    const visible = conditions.evaluateContainer(node, { parentVisible }).visible;
                    if (!visible) {
                        continue;
                    }
                    walk(node.children, visible);
                    continue;
                }
                if (node.component === 'hidden' || node.component === 'calculated') {
                    continue;
                }
                const visible = conditions.evaluateField(node, { parentVisible }).visible;
                if (!visible) {
                    continue;
                }
                lastPath = node.path;
            }
        };

        walk(scopeNodes, true);
        return lastPath;
    });

    const currentStepIndex = computed(() => {
        if (!activeStep.value) {
            return visibleSteps.value.length > 0 ? 0 : -1;
        }
        return visibleSteps.value.findIndex((step) => step.name === activeStep.value);
    });

    const excludeFromAutosavePaths = computed<string[]>(() => {
        return collectExcludedPaths(
            schema.value.schema,
            (field) => field.excludeFromAutosave === true || Boolean(field.masked),
        );
    });

    const crossTabExcludedPaths = computed<string[]>(() => {
        const sensitivePaths = collectExcludedPaths(
            schema.value.schema,
            (field) =>
                Boolean(field.masked) ||
                field.component === 'password' ||
                field.props?.sensitive === true,
        );
        return Array.from(new Set([...excludeFromAutosavePaths.value, ...sensitivePaths]));
    });

    const excludeFromDraftPaths = computed<string[]>(() => {
        return collectExcludedPaths(
            schema.value.schema,
            (field) =>
                field.excludeFromDrafts === true ||
                field.component === 'password' ||
                Boolean(field.masked),
        );
    });

    const guestResume = useGuestResume({
        config: () => schema.value.guestResume ?? null,
        formKey: () => schema.value.id,
        contextToken: () => contextToken.value,
        getValues: () => values,
        getActiveStep: () => activeStep.value,
        excludePaths: excludeFromDraftPaths,
        schemaNodes: () => schema.value.schema,
        getBotMode: () =>
            botDetection.enabled.value ? botDetection.endpointMode('guest_resume') : 'off',
        getBotPayload: () => botDetection.getPayload('guest_resume'),
        getBotClearance: () => botDetection.getClearance(),
        onSessionExpires: sessionRecovery.recordSessionExpires,
        onSent: (response) => {
            emitEvent('resume-link-sent', {
                formId: schema.value.id,
                maskedEmail: response.maskedEmail,
                expiresAt: response.expiresAt,
            });
        },
        onSuperseded: () => {
            emitEvent('resume-superseded', {
                formId: schema.value.id,
            });
        },
    });

    const crossTabSync = useCrossTabSync({
        formId: () => schema.value.id,
        enabled: () => schema.value.autosave?.crossTabSync === true,
        storageScope: () => schema.value.autosave?.storageScope ?? null,
        subjectKey: () => schema.value.autosave?.subjectKey ?? null,
        onMessage: (message) => {
            if (disposed) {
                return;
            }
            remoteTabUpdate.value = message;
            emitEvent('cross-tab-update', { message });
        },
    });

    async function getBotClearance(endpoint: BotEndpoint): Promise<string | null> {
        if (!botDetection.enabled.value || botDetection.endpointMode(endpoint) !== 'clearance') {
            return null;
        }
        const token = await botDetection.getClearance();
        return typeof token === 'string' && token.length > 0 ? token : null;
    }

    async function sha256Hex(raw: string): Promise<string | null> {
        if (typeof globalThis.crypto?.subtle?.digest !== 'function') {
            return null;
        }
        try {
            const bytes = new TextEncoder().encode(raw);
            const digest = await globalThis.crypto.subtle.digest('SHA-256', bytes);
            return Array.from(new Uint8Array(digest))
                .map((b) => b.toString(16).padStart(2, '0'))
                .join('');
        } catch {
            return null;
        }
    }

    function updateCapacityHoldHash(path: string, hold: CapacityHold | null): void {
        const nextSeq = (capacityHoldHashSeq.get(path) ?? 0) + 1;
        capacityHoldHashSeq.set(path, nextSeq);
        if (!hold) {
            if (Object.hasOwn(capacityHoldHashes.value, path)) {
                const next = { ...capacityHoldHashes.value };
                delete next[path];
                capacityHoldHashes.value = next;
            }
            return;
        }
        // Store SHA-256 digest only — never persist raw holdToken in draft/autosave metadata.
        void sha256Hex(hold.holdToken).then((hash) => {
            if (disposed || capacityHoldHashSeq.get(path) !== nextSeq || !hash) {
                return;
            }
            capacityHoldHashes.value = {
                ...capacityHoldHashes.value,
                [path]: hash,
            };
        });
    }

    function buildDraftMeta(): Record<string, unknown> | undefined {
        const meta: Record<string, unknown> = {};
        if (Object.keys(capacityHoldHashes.value).length > 0) {
            meta.capacity_holds = { ...capacityHoldHashes.value };
        }
        const primaryTimer = timerController?.primaryTimer.value;
        if (primaryTimer) {
            meta.timer_run_key = primaryTimer.id;
        }
        return Object.keys(meta).length > 0 ? meta : undefined;
    }

    function normalizeCapacitySpec(
        raw: NonNullable<FieldSchema['capacity']>,
    ): CapacityFieldSpec {
        const opts = isPlainObject(raw.options)
            ? raw.options
            : isPlainObject(raw.snapshots)
              ? raw.snapshots
              : {};
        return {
            poll: raw.poll === true,
            pollSeconds:
                typeof raw.pollSeconds === 'number' && Number.isFinite(raw.pollSeconds)
                    ? raw.pollSeconds
                    : 30,
            broadcastChannel:
                typeof raw.broadcastChannel === 'string' ? raw.broadcastChannel : null,
            holdOnSelect: raw.holdOnSelect ?? null,
            whenFull: raw.whenFull ?? 'disable',
            options: opts,
            endpoint: typeof raw.endpoint === 'string' ? raw.endpoint : null,
        };
    }

    function normalizeQuizSpec(raw: NonNullable<FormSchema['quiz']>): QuizFormSpec {
        return {
            attemptId: typeof raw.attemptId === 'string' ? raw.attemptId : '',
            attemptNumber: typeof raw.attemptNumber === 'number' ? raw.attemptNumber : 0,
            attemptsAllowed: raw.attemptsAllowed ?? null,
            feedback: raw.feedback ?? 'none',
            passMark: raw.passMark ?? null,
            showPoints: raw.showPoints ?? false,
            locked: isPlainObject(raw.locked) ? raw.locked : {},
            startEndpoint:
                typeof raw.startEndpoint === 'string'
                    ? raw.startEndpoint
                    : typeof raw.startAttemptEndpoint === 'string'
                      ? raw.startAttemptEndpoint
                      : null,
            checkEndpoint: typeof raw.checkEndpoint === 'string' ? raw.checkEndpoint : null,
            resultEndpoint: typeof raw.resultEndpoint === 'string' ? raw.resultEndpoint : null,
        };
    }

    function normalizeTimerSpec(raw: NonNullable<FormSchema['timers']>): TimerFormSpec {
        const baseEndpoint =
            typeof raw.baseEndpoint === 'string'
                ? raw.baseEndpoint
                : typeof raw.endpoint === 'string'
                  ? raw.endpoint
                  : null;
        if (Array.isArray(raw.timers)) {
            return {
                startOn: raw.startOn ?? 'render',
                adjustable: raw.adjustable ?? null,
                timers: raw.timers,
                baseEndpoint,
            };
        }
        const initialTimer: TimerState = {
            id: `${schema.value.id}:form`,
            scope: 'form',
            status: 'pending',
            startedAt: null,
            deadlineAt: null,
            durationSeconds: typeof raw.durationSeconds === 'number' ? raw.durationSeconds : 0,
            multiplier: 1,
            onExpire: raw.onExpire ?? 'warn_only',
            warnAt: Array.isArray(raw.warnAt) ? raw.warnAt : [],
            graceSeconds: typeof raw.graceSeconds === 'number' ? raw.graceSeconds : 0,
            extension: raw.extendable
                ? {
                      seconds: Math.max(0, Math.round(raw.extendable.addMinutes * 60)),
                      remaining: Math.max(0, raw.extendable.times),
                      promptSeconds: raw.extendable.promptSeconds,
                  }
                : null,
            pause:
                raw.pausable && raw.pausable.allowed
                    ? {
                          remainingPauses: Math.max(0, raw.pausable.maxPauses),
                          remainingSeconds: Math.max(0, raw.pausable.maxTotalSeconds),
                      }
                    : null,
            essential: raw.essential === true,
        };
        return {
            startOn: raw.startOn ?? 'render',
            adjustable: raw.adjustable ?? null,
            timers: [initialTimer],
            baseEndpoint,
        };
    }

    const wave4eScope = effectScope();
    const capacityControllers: Record<string, UseCapacityReturn> = {};
    let quizController: UseQuizReturn | null = null;
    let timerController: UseFormTimerReturn | null = null;

    function syncCapacityControllers(): void {
        const capacityFields = collectFieldNodes(schema.value.schema, {
            includeRepeaters: false,
        }).filter((node) => node.capacity !== null && node.capacity !== undefined);

        const activePaths = new Set<string>();
        for (const node of capacityFields) {
            const path = node.path || node.name;
            activePaths.add(path);
            if (!capacityControllers[path]) {
                const rawCap = node.capacity!;
                wave4eScope.run(() => {
                    capacityControllers[path] = useCapacity(path, {
                        spec: () => {
                            const found = fieldIndexMap.value.get(path)?.capacity ?? rawCap;
                            return normalizeCapacitySpec(found);
                        },
                        holdsEndpoint: () =>
                            fieldIndexMap.value.get(path)?.capacity?.holdsEndpoint ??
                            rawCap.holdsEndpoint ??
                            null,
                        contextToken: () => contextToken.value,
                        locale: () => schema.value.engine?.locale ?? null,
                        selectedValues: () =>
                            getByPath(values, path) as
                                | string
                                | number
                                | readonly (string | number)[]
                                | null,
                        getBotPayload: async () => {
                            if (
                                !botDetection.enabled.value ||
                                botDetection.endpointMode('capacity_hold') !== 'token'
                            ) {
                                return null;
                            }
                            return botDetection.getPayload('capacity_hold');
                        },
                        getBotClearance: () => getBotClearance('capacity_hold'),
                        onUpdated: (payload) => emitEvent('capacity-updated', payload),
                        onHoldChanged: (payload) => {
                            updateCapacityHoldHash(payload.path, payload.hold);
                            emitEvent('capacity-hold-changed', payload);
                        },
                        onServerTime: (rawHeader, rttMs) => applyServerTime(rawHeader, rttMs),
                    });
                });
            }
        }

        for (const existingPath of Object.keys(capacityControllers)) {
            if (!activePaths.has(existingPath)) {
                capacityControllers[existingPath]?.dispose();
                delete capacityControllers[existingPath];
                updateCapacityHoldHash(existingPath, null);
            }
        }
    }

    syncCapacityControllers();

    if (schema.value.quiz) {
        wave4eScope.run(() => {
            quizController = useQuiz({
                spec: () => (schema.value.quiz ? normalizeQuizSpec(schema.value.quiz) : null),
                contextToken: () => contextToken.value,
                locale: () => schema.value.engine?.locale ?? null,
                getAnswer: (question) => getByPath(values, question),
                getBotPayload: async (endpoint) => {
                    if (
                        !botDetection.enabled.value ||
                        botDetection.endpointMode(endpoint) !== 'token'
                    ) {
                        return null;
                    }
                    return botDetection.getPayload(endpoint);
                },
                getBotClearance: () => getBotClearance('quiz_attempt'),
                onContextTokenUpdate: (nextToken, nextSchema) => {
                    if (nextSchema) {
                        schemaOverride.value = nextToken
                            ? { ...nextSchema, contextToken: nextToken }
                            : nextSchema;
                    }
                    if (nextToken) {
                        contextToken.value = nextToken;
                    }
                    if (nextSchema) {
                        syncCapacityControllers();
                    }
                },
                onAnswerChecked: (result) => emitEvent('quiz-answer-checked', result),
                onGraded: (payload) => emitEvent('quiz-graded', payload),
                onServerTime: (rawHeader, rttMs) => applyServerTime(rawHeader, rttMs),
            });
        });
    }

    if (schema.value.timers) {
        wave4eScope.run(() => {
            timerController = useFormTimer({
                spec: () => (schema.value.timers ? normalizeTimerSpec(schema.value.timers) : null),
                contextToken: () => contextToken.value,
                locale: () => schema.value.engine?.locale ?? null,
                engineNow: () => Date.now() + engineClockSkewMs.value,
                serverClockSkewMs: engineClockSkewMs,
                onServerTime: (rawHeader, rttMs) => applyServerTime(rawHeader, rttMs),
                onStarted: (payload) => emitEvent('timer-started', payload),
                onWarning: (payload) => emitEvent('timer-warning', payload),
                onExtended: (payload) => emitEvent('timer-extended', payload),
                onPaused: (payload) => emitEvent('timer-paused', payload),
                onResumed: (payload) => emitEvent('timer-resumed', payload),
                onExpired: (payload) => {
                    emitEvent('timer-expired', payload);
                    if (payload.onExpire === 'auto_submit' && !hasSubmittedForm && !disposed) {
                        pendingTimerExpiredId =
                            timerController?.getTimer(payload.scope)?.id ?? 'expired';
                        void submit();
                    }
                },
            });
        });
    }

    function buildTimerHeaders(): Record<string, string> {
        const headers: Record<string, string> = {};
        if (pendingTimerStartScope) {
            headers[TIMER_START_HEADER] = pendingTimerStartScope;
        }
        const expiredId =
            pendingTimerExpiredId ??
            (timerController?.primaryTimer.value &&
            timerController.isExpired(timerController.primaryTimer.value.scope)
                ? timerController.primaryTimer.value.id
                : null);
        if (expiredId) {
            headers[TIMER_EXPIRED_HEADER] = expiredId;
        }
        return headers;
    }

    function getFieldCapacity(path: string): UseCapacityReturn | null {
        return capacityControllers[path] ?? null;
    }

    const autosave = useAutosave({
        formId: () => schema.value.id,
        version: () => schema.value.version,
        config: () => schema.value.autosave ?? DEFAULT_AUTOSAVE_CONFIG,
        contextToken: () => contextToken.value,
        getValues: () => values,
        getActiveStep: () => activeStep.value,
        getMeta: buildDraftMeta,
        getBotClearance: () => getBotClearance('autosave'),
        excludePaths: excludeFromAutosavePaths,
        referenceUpdatedAt: options.referenceUpdatedAt,
        onRestore: (entry: PendingAutosaveRestore) => {
            replaceReactiveObject(
                values,
                isPlainObject(entry.values)
                    ? deepMergePlainObjects(initialSnapshot.value, entry.values)
                    : cloneValue(initialSnapshot.value),
            );
            lastDefaultDeps.clear();
            if (hasReactiveDerivations.value) {
                runStabilization({ isMount: true, skipClearHidden: true });
            }
            if (entry.lastActiveStep) {
                activeStep.value = entry.lastActiveStep;
                stepHistory.value = [entry.lastActiveStep];
                visitedSteps.value = new Set([entry.lastActiveStep]);
                earlyEnd.value = null;
            }
            history.clear();
        },
        onSaved: (entry) => {
            if (!disposed && schema.value.autosave?.crossTabSync === true) {
                crossTabSync.broadcast('autosave_updated', {
                    lastActiveStep: entry.lastActiveStep,
                    values: stripExcludedPaths(entry.values, crossTabExcludedPaths.value),
                });
            }
        },
        onError: (err) => {
            if (
                !disposed &&
                err instanceof FormHttpError &&
                err.status === 409 &&
                err.code === RESUME_SESSION_SUPERSEDED_CODE
            ) {
                guestResume.markSuperseded(err.message);
            }
        },
        onStatusChange: (payload) => {
            if (
                payload.status === 'saved' ||
                payload.status === 'error' ||
                payload.status === 'offline'
            ) {
                recordDebugLog({
                    kind: 'autosave',
                    url:
                        schema.value.autosave?.endpoint ??
                        `autosave:${schema.value.autosave?.driver ?? 'null'}`,
                    status: payload.status === 'saved' ? 200 : null,
                    durationMs: 0,
                    paths: [],
                    ok: payload.status === 'saved',
                    errorCount: payload.status === 'saved' ? 0 : 1,
                });
            }
            emitEvent('autosave-status', payload);
        },
    });

    const formState = computed<FormState>(() => {
        if (submitting.value) {
            return 'submitting';
        }
        if (savingDraft.value || autosave.status.value === 'saving') {
            return 'saving';
        }
        if (hasErrors.value) {
            return 'invalid';
        }
        return 'idle';
    });

    const dirtyGuard = useDirtyGuard({
        enabled: () =>
            toValue(options.submitMode) !== 'json' &&
            schema.value.ui.dirtyGuard &&
            schema.value.mode !== 'filter',
        isDirty,
        shouldBypass: () => submitting.value,
    });

    // Initialize active step for multi_step / conversational forms
    if (allSteps.value.length > 0) {
        const firstVisible = visibleSteps.value[0];
        if (firstVisible) {
            activeStep.value = firstVisible.name;
            stepHistory.value = [firstVisible.name];
            visitedSteps.value.add(firstVisible.name);
        }
    }

    function resolveStepStatus(stepName: string, visible: boolean, errorCount: number): StepStatus {
        if (!visible) {
            return 'incomplete';
        }
        return resolveStepStatusEngine(
            stepName,
            visibleStepContainers.value,
            activeStep.value,
            stepHistory.value,
            errorCount,
            earlyEnd.value,
        );
    }

    function clearEarlyEnd(): void {
        earlyEnd.value = null;
    }

    function requestRevealPath(path: string): void {
        if (typeof path !== 'string') {
            return;
        }
        const trimmed = path.trim();
        if (trimmed.length === 0) {
            return;
        }
        revealSeq += 1;
        revealRequest.value = { path: trimmed, seq: revealSeq };
    }

    function setPayloadTransform(transformer: FormPayloadTransformer | null): void {
        payloadTransformer = transformer;
    }

    function setSubmitGuard(guard: (() => boolean) | null): void {
        submitGuard = guard;
    }

    function registerSubmitInterceptor(key: string, fn: FormSubmitInterceptor): () => void {
        submitInterceptors.set(key, fn);
        return () => {
            if (submitInterceptors.get(key) === fn) {
                submitInterceptors.delete(key);
            }
        };
    }

    const PENDING_UPLOAD_ITEM_SELECTOR =
        '[data-slot="upload-item"][data-state="uploading"], [data-slot="upload-item"][data-state="processing"], [data-slot="upload-item"][data-state="scanning"]';

    function blockIfPendingUploadScans(): boolean {
        if (typeof document === 'undefined') {
            return false;
        }
        const formId = schema.value.id;
        const pendingForms = document.querySelectorAll<HTMLFormElement>(
            'form[data-pending-scans="true"]',
        );
        for (const form of pendingForms) {
            if (form.getAttribute('data-form-id') !== formId) {
                continue;
            }
            const firstPending = form.querySelector<HTMLElement>(PENDING_UPLOAD_ITEM_SELECTOR);
            if (firstPending) {
                if (!firstPending.hasAttribute('tabindex')) {
                    firstPending.setAttribute('tabindex', '-1');
                }
                firstPending.focus();
            }
            return true;
        }
        return false;
    }

    function getErrorCountForContainer(container: ContainerSchema): number {
        const paths = new Set(collectContainerFieldPaths(container));
        let count = 0;
        for (const [key, list] of Object.entries(errors.value)) {
            if (list.length === 0) {
                continue;
            }
            let matched = paths.has(key);
            if (!matched) {
                for (const path of paths) {
                    if (isDescendantPath(key, path)) {
                        matched = true;
                        break;
                    }
                }
            }
            if (matched) {
                count += 1;
            }
        }
        return count;
    }

    function getValue(path: string): unknown {
        return getByPath(values, path);
    }

    function getErrors(path: string): string[] {
        return errors.value[path] ?? [];
    }

    function getCompositeErrors(path: string): string[] {
        return errors.value[path] ?? [];
    }

    function getErrorCountForPath(path: string): number {
        let count = 0;
        for (const [key, list] of Object.entries(errors.value)) {
            if (list.length > 0 && isDescendantPath(key, path)) {
                count += 1;
            }
        }
        return count;
    }

    function setErrors(nextErrors: Record<string, string | string[]>): void {
        const normalized = normalizeErrorsMap(nextErrors);
        localErrors.value = normalized;
        if (precogForm) {
            precogForm.setErrors(normalized);
        } else {
            rawInertiaForm.clearErrors();
            rawInertiaForm.setError(
                Object.fromEntries(
                    Object.entries(normalized).map(([key, list]) => [key, list[0] ?? '']),
                ) as Record<string, string>,
            );
        }
    }

    function setSingleError(path: string, message: string | string[]): void {
        // GATE-0 GOTCHA #2: Never call form.setError(field, msg) on a Precognitive form
        // because it wipes sibling errors via validatorRef.setErrors({ [field]: msg }).
        const normalizedList = normalizeErrorValue(message);
        const merged: Record<string, string[]> = { ...errors.value };
        if (normalizedList.length > 0) {
            merged[path] = normalizedList;
        } else {
            delete merged[path];
        }
        setErrors(merged);
    }

    function clearErrors(...paths: string[]): void {
        if (paths.length === 0) {
            localErrors.value = {};
            actionableErrorsState.value = {};
            activeForm.clearErrors();
            return;
        }
        const nextLocal = { ...localErrors.value };
        const nextActionable = { ...actionableErrorsState.value };
        for (const path of paths) {
            delete nextLocal[path];
            delete nextActionable[path];
        }
        localErrors.value = nextLocal;
        actionableErrorsState.value = nextActionable;
        activeForm.clearErrors(...paths);
    }

    function getWarnings(path: string): string[] {
        return warningsState.value[path] ?? [];
    }

    function getPositiveFeedback(path: string): string | null {
        return positiveFeedbackState.value[path] ?? null;
    }

    function getInfoFeedback(path: string): string | null {
        return infoFeedbackState.value[path] ?? null;
    }

    function getActionableErrors(path: string): ActionableErrorPayload[] {
        return actionableErrorsState.value[path] ?? [];
    }

    function clearFeedback(...paths: string[]): void {
        if (paths.length === 0) {
            warningsState.value = {};
            requiredWarningsState.value = [];
            positiveFeedbackState.value = {};
            infoFeedbackState.value = {};
            actionableErrorsState.value = {};
            acknowledgedWarningsSet.value = new Set();
            warningsRequireAcknowledgementState.value = false;
            return;
        }

        const matchesTarget = (key: string): boolean =>
            paths.some((target) => isDescendantPath(key, target));

        warningsState.value = filterRecordOut(warningsState.value, matchesTarget);
        positiveFeedbackState.value = filterRecordOut(positiveFeedbackState.value, matchesTarget);
        infoFeedbackState.value = filterRecordOut(infoFeedbackState.value, matchesTarget);
        actionableErrorsState.value = filterRecordOut(actionableErrorsState.value, matchesTarget);

        const nextRequired = requiredWarningsState.value.filter((token) => {
            const tokenPath = extractPathFromWarningToken(token);
            return tokenPath === null || !matchesTarget(tokenPath);
        });
        requiredWarningsState.value = nextRequired;

        const nextAck = new Set<string>();
        for (const token of acknowledgedWarningsSet.value) {
            const tokenPath = extractPathFromWarningToken(token);
            if (tokenPath === null || !matchesTarget(tokenPath)) {
                nextAck.add(token);
            }
        }
        acknowledgedWarningsSet.value = nextAck;

        if (!nextRequired.some((token) => !nextAck.has(token))) {
            warningsRequireAcknowledgementState.value = false;
        }
    }

    function acknowledgeWarnings(tokens?: string[]): void {
        const toAdd = tokens ?? requiredWarningsState.value;
        const nextAck = new Set(acknowledgedWarningsSet.value);
        for (const token of toAdd) {
            if (typeof token === 'string' && token.length > 0) {
                nextAck.add(token);
            }
        }
        acknowledgedWarningsSet.value = nextAck;

        if (!requiredWarningsState.value.some((token) => !nextAck.has(token))) {
            warningsRequireAcknowledgementState.value = false;
            if (errors.value._warnings) {
                clearErrors('_warnings');
            }
        }
    }

    function clearWarningAcknowledgements(paths?: string[]): void {
        if (!paths || paths.length === 0) {
            acknowledgedWarningsSet.value = new Set();
            return;
        }
        const nextAck = new Set<string>();
        for (const token of acknowledgedWarningsSet.value) {
            const tokenPath = extractPathFromWarningToken(token);
            const matches =
                tokenPath !== null &&
                paths.some(
                    (target) =>
                        isDescendantPath(tokenPath, target) || isDescendantPath(target, tokenPath),
                );
            if (!matches) {
                nextAck.add(token);
            }
        }
        acknowledgedWarningsSet.value = nextAck;
    }

    function applyScopedFeedback(
        targetPaths: string[],
        feedback: PrecognitionFeedbackPayload,
        responseErrors: Record<string, string[]>,
        source: 'precognition' | 'submit',
    ): void {
        const matchesTarget = (key: string): boolean =>
            targetPaths.some((target) => isDescendantPath(key, target));
        const hasHardError = (key: string): boolean => {
            if (key === '_warnings') {
                return false;
            }
            const list = responseErrors[key];
            return Array.isArray(list) && list.length > 0;
        };

        const nextWarnings = filterRecordOut(warningsState.value, matchesTarget);
        const nextPositive = filterRecordOut(positiveFeedbackState.value, matchesTarget);
        const nextInfo = filterRecordOut(infoFeedbackState.value, matchesTarget);
        const nextActionable = filterRecordOut(actionableErrorsState.value, matchesTarget);

        for (const [key, list] of Object.entries(feedback.warnings)) {
            if (!hasHardError(key) && list.length > 0) {
                nextWarnings[key] = list;
            }
        }

        const retainedRequired = requiredWarningsState.value.filter((token) => {
            const tokenPath = extractPathFromWarningToken(token);
            return tokenPath !== null && !matchesTarget(tokenPath) && !hasHardError(tokenPath);
        });
        const nextRequiredSet = new Set(retainedRequired);
        const nextRequired = [...retainedRequired];
        for (const token of feedback.requiredWarnings) {
            const tokenPath = extractPathFromWarningToken(token);
            const blockedByError = tokenPath !== null && hasHardError(tokenPath);
            if (!blockedByError && !nextRequiredSet.has(token)) {
                nextRequiredSet.add(token);
                nextRequired.push(token);
            }
        }

        for (const [key, message] of Object.entries(feedback.positive)) {
            if (!hasHardError(key) && !nextWarnings[key]) {
                nextPositive[key] = message;
            }
        }

        for (const [key, message] of Object.entries(feedback.info)) {
            if (!hasHardError(key)) {
                nextInfo[key] = message;
            }
        }

        for (const [key, items] of Object.entries(feedback.actionableErrors)) {
            if (items.length > 0) {
                nextActionable[key] = items;
            }
        }

        const nextAck = new Set<string>();
        for (const token of acknowledgedWarningsSet.value) {
            if (nextRequiredSet.has(token)) {
                nextAck.add(token);
            }
        }

        warningsState.value = nextWarnings;
        requiredWarningsState.value = nextRequired;
        positiveFeedbackState.value = nextPositive;
        infoFeedbackState.value = nextInfo;
        actionableErrorsState.value = nextActionable;
        acknowledgedWarningsSet.value = nextAck;

        if (!nextRequired.some((token) => !nextAck.has(token))) {
            warningsRequireAcknowledgementState.value = false;
        }

        const eventWarnings = filterRecordOut(feedback.warnings, hasHardError);
        if (Object.keys(eventWarnings).length > 0) {
            const eventRequired = feedback.requiredWarnings.filter((token) => {
                const tokenPath = extractPathFromWarningToken(token);
                return tokenPath === null || !hasHardError(tokenPath);
            });
            emitEvent('warnings-received', {
                warnings: eventWarnings,
                requiredWarnings: eventRequired,
                requiresAcknowledgement:
                    feedback.warningsRequireAcknowledgement ||
                    eventRequired.some((token) => !nextAck.has(token)),
                source,
            });
        }
    }

    function applyFullFeedback(
        feedback: PrecognitionFeedbackPayload,
        responseErrors: Record<string, string[]>,
        source: 'precognition' | 'submit',
    ): void {
        const hasHardError = (key: string): boolean => {
            if (key === '_warnings') {
                return false;
            }
            const list = responseErrors[key];
            return Array.isArray(list) && list.length > 0;
        };

        const nextWarnings: Record<string, string[]> = {};
        for (const [key, list] of Object.entries(feedback.warnings)) {
            if (!hasHardError(key) && list.length > 0) {
                nextWarnings[key] = list;
            }
        }

        const nextRequired: string[] = [];
        const nextRequiredSet = new Set<string>();
        for (const token of feedback.requiredWarnings) {
            const tokenPath = extractPathFromWarningToken(token);
            if ((tokenPath === null || !hasHardError(tokenPath)) && !nextRequiredSet.has(token)) {
                nextRequiredSet.add(token);
                nextRequired.push(token);
            }
        }

        const nextPositive: Record<string, string> = {};
        for (const [key, message] of Object.entries(feedback.positive)) {
            if (!hasHardError(key) && !nextWarnings[key]) {
                nextPositive[key] = message;
            }
        }

        const nextInfo: Record<string, string> = {};
        for (const [key, message] of Object.entries(feedback.info)) {
            if (!hasHardError(key)) {
                nextInfo[key] = message;
            }
        }

        const nextActionable: Record<string, ActionableErrorPayload[]> = {};
        for (const [key, items] of Object.entries(feedback.actionableErrors)) {
            if (items.length > 0) {
                nextActionable[key] = items;
            }
        }

        const nextAck = new Set<string>();
        if (!feedback.warningsRequireAcknowledgement) {
            for (const token of acknowledgedWarningsSet.value) {
                if (nextRequiredSet.has(token)) {
                    nextAck.add(token);
                }
            }
        }

        warningsState.value = nextWarnings;
        requiredWarningsState.value = nextRequired;
        positiveFeedbackState.value = nextPositive;
        infoFeedbackState.value = nextInfo;
        actionableErrorsState.value = nextActionable;
        acknowledgedWarningsSet.value = nextAck;
        const requiresAck = feedback.warningsRequireAcknowledgement && nextRequired.length > 0;
        warningsRequireAcknowledgementState.value = requiresAck;
        if (requiresAck) {
            warningFocusSeq.value += 1;
        }

        if (
            Object.keys(nextWarnings).length > 0 ||
            feedback.warningsRequireAcknowledgement
        ) {
            emitEvent('warnings-received', {
                warnings: nextWarnings,
                requiredWarnings: nextRequired,
                requiresAcknowledgement:
                    feedback.warningsRequireAcknowledgement ||
                    nextRequired.some((token) => !nextAck.has(token)),
                source,
            });
        }
    }

    function applySuccessFeedback(
        rawFeedback: unknown,
        source: 'precognition' | 'submit',
    ): void {
        const feedback = normalizePrecognitionFeedback(rawFeedback);
        warningsState.value = feedback.warnings;
        requiredWarningsState.value = [];
        positiveFeedbackState.value = Object.fromEntries(
            Object.entries(feedback.positive).filter(([key]) => !feedback.warnings[key]),
        );
        infoFeedbackState.value = feedback.info;
        actionableErrorsState.value = {};
        acknowledgedWarningsSet.value = new Set();
        warningsRequireAcknowledgementState.value = false;

        if (Object.keys(feedback.warnings).length > 0) {
            emitEvent('warnings-received', {
                warnings: feedback.warnings,
                requiredWarnings: [],
                requiresAcknowledgement: false,
                source,
            });
        }
    }

    function clearFeedbackOnUserEdit(path: string): void {
        if (
            Object.keys(positiveFeedbackState.value).length === 0 &&
            Object.keys(infoFeedbackState.value).length === 0 &&
            Object.keys(warningsState.value).length === 0 &&
            requiredWarningsState.value.length === 0 &&
            acknowledgedWarningsSet.value.size === 0
        ) {
            return;
        }

        const matchesPositiveInfo = (key: string): boolean => isDescendantPath(key, path);
        const matchesWarning = (key: string): boolean => matchesEditedWarningPath(key, path);

        const nextPositive = filterRecordOut(positiveFeedbackState.value, matchesPositiveInfo);
        if (Object.keys(nextPositive).length !== Object.keys(positiveFeedbackState.value).length) {
            positiveFeedbackState.value = nextPositive;
        }
        const nextInfo = filterRecordOut(infoFeedbackState.value, matchesPositiveInfo);
        if (Object.keys(nextInfo).length !== Object.keys(infoFeedbackState.value).length) {
            infoFeedbackState.value = nextInfo;
        }
        const nextWarnings = filterRecordOut(warningsState.value, matchesWarning);
        if (Object.keys(nextWarnings).length !== Object.keys(warningsState.value).length) {
            warningsState.value = nextWarnings;
        }
        const nextRequired = requiredWarningsState.value.filter((token) => {
            const tokenPath = extractPathFromWarningToken(token);
            return tokenPath !== null && !matchesWarning(tokenPath);
        });
        if (nextRequired.length !== requiredWarningsState.value.length) {
            requiredWarningsState.value = nextRequired;
        }
        const nextAck = new Set<string>();
        for (const token of acknowledgedWarningsSet.value) {
            const tokenPath = extractPathFromWarningToken(token);
            if (tokenPath !== null && !matchesWarning(tokenPath)) {
                nextAck.add(token);
            }
        }
        if (nextAck.size !== acknowledgedWarningsSet.value.size) {
            acknowledgedWarningsSet.value = nextAck;
        }

        if (!nextRequired.some((token) => !nextAck.has(token))) {
            warningsRequireAcknowledgementState.value = false;
            if (errors.value._warnings) {
                clearErrors('_warnings');
            }
        }
    }

    function markTouched(path: string): void {
        if (touchedSet.value.has(path)) {
            return;
        }
        const next = new Set(touchedSet.value);
        next.add(path);
        touchedSet.value = next;
    }

    function isTouched(path: string): boolean {
        return touchedSet.value.has(path);
    }

    function markTouchedByUser(path: string): void {
        if (touchedByUserSet.value.has(path)) {
            return;
        }
        const next = new Set(touchedByUserSet.value);
        next.add(path);
        touchedByUserSet.value = next;
    }

    function clearTouchedByUser(path: string): void {
        if (!touchedByUserSet.value.has(path)) {
            return;
        }
        const next = new Set(touchedByUserSet.value);
        next.delete(path);
        touchedByUserSet.value = next;
    }

    function isTouchedByUser(path: string): boolean {
        return touchedByUserSet.value.has(path);
    }

    function interpolate(
        template: string | null | undefined,
        rowScope: RepeaterRowScope | null = null,
    ): string {
        return interpolateEngine(template, values, {
            rowScope,
            variables: computedVariablesRef.value,
            schemaVariables: variables.value,
            redactedPaths: redactedPaths.value,
        });
    }

    function isFieldDirty(path: string): boolean {
        return !deepEqual(getByPath(values, path), getByPath(initialSnapshot.value, path));
    }

    function isContainerDirty(container: ContainerSchema): boolean {
        const paths = collectContainerFieldPaths(container);
        return paths.some((path) => isFieldDirty(path));
    }

    function getFieldReviews(fieldPath: string): ReviewCommentItem[] {
        if (!reviewsConfig.value?.enabled || !isSafeReviewFieldPath(fieldPath)) {
            return [];
        }
        return Object.prototype.hasOwnProperty.call(reviewCommentsState.value, fieldPath)
            ? (reviewCommentsState.value[fieldPath] ?? [])
            : [];
    }

    function isFieldLocked(fieldPath: string): boolean {
        return reviewsConfig.value?.enabled === true && lockedFieldSet.value.has(fieldPath);
    }

    function isFieldFlagged(fieldPath: string): boolean {
        return reviewsConfig.value?.enabled === true && flaggedFieldSet.value.has(fieldPath);
    }

    function applyReviewLocksFromResponse(raw: unknown): void {
        const locksSource = isPlainObject(raw)
            ? isPlainObject(raw.reviews)
                ? raw.reviews
                : raw
            : null;
        const hasServerLocked = Boolean(locksSource && Array.isArray(locksSource.lockedFields));
        const hasServerFlagged = Boolean(locksSource && Array.isArray(locksSource.flaggedFields));
        const recomputed =
            !hasServerLocked || !hasServerFlagged
                ? resolveReviewLocks(
                      reviewCommentsState.value,
                      reviewsConfig.value?.lockApprovedOnChangesRequested ?? true,
                  )
                : null;

        serverLockedFieldsOverride.value = hasServerLocked
            ? (locksSource!.lockedFields as unknown[]).filter(
                  (item): item is string => typeof item === 'string' && isSafeReviewFieldPath(item),
              )
            : recomputed!.lockedFields;
        serverFlaggedFieldsOverride.value = hasServerFlagged
            ? (locksSource!.flaggedFields as unknown[]).filter(
                  (item): item is string => typeof item === 'string' && isSafeReviewFieldPath(item),
              )
            : recomputed!.flaggedFields;
    }

    function upsertReviewCommentItem(item: ReviewCommentItem): void {
        const next: Record<string, ReviewCommentItem[]> = {};
        let replaced = false;
        for (const [key, list] of Object.entries(reviewCommentsState.value)) {
            const updatedList = list.map((existing) => {
                if (existing.id === item.id) {
                    replaced = true;
                    return item;
                }
                return existing;
            });
            next[key] = updatedList;
        }
        if (!replaced) {
            const existingForField = Object.prototype.hasOwnProperty.call(next, item.fieldPath)
                ? (next[item.fieldPath] ?? [])
                : [];
            next[item.fieldPath] = [...existingForField, item];
        }
        reviewCommentsState.value = next;
    }

    async function withReviewAbort<T>(fn: (signal: AbortSignal) => Promise<T>): Promise<T> {
        const controller = new AbortController();
        pendingReviewAborts.add(controller);
        try {
            return await fn(controller.signal);
        } finally {
            pendingReviewAborts.delete(controller);
        }
    }

    async function submitReviewComment(
        fieldPath: string,
        body: string,
        status: ReviewCommentStatus = 'comment',
    ): Promise<ReviewCommentItem | null> {
        const cfg = reviewsConfig.value;
        if (
            disposed ||
            !cfg?.enabled ||
            !cfg.canReview ||
            !isSafeReviewFieldPath(fieldPath) ||
            !REVIEW_COMMENT_STATUSES.has(status) ||
            isFieldLocked(fieldPath)
        ) {
            return null;
        }
        const trimmedBody = typeof body === 'string' ? body.trim() : '';
        if (status === 'comment' && trimmedBody.length === 0) {
            return null;
        }
        const safeEndpoint = resolveSafeSameOriginEndpoint(cfg.endpoint);
        if (!safeEndpoint) {
            return null;
        }
        const fallbackDraftId = schema.value.drafts?.activeDraftId ?? activeDraftId.value ?? null;
        const rawTargetType = cfg.targetType ?? 'draft';
        const rawTargetId = cfg.targetId ?? (rawTargetType === 'draft' ? fallbackDraftId : null);
        const targetType =
            rawTargetType === 'draft' || rawTargetType === 'record' ? rawTargetType : null;
        const targetId =
            typeof rawTargetId === 'string' && rawTargetId.trim().length > 0
                ? rawTargetId.trim()
                : null;
        if (!targetType || !targetId) {
            return null;
        }
        try {
            const response = await withReviewAbort((signal) =>
                sessionRecovery.withRecovery((activeToken) =>
                    formFetch<unknown>(safeEndpoint, {
                        method: 'POST',
                        contextToken: activeToken,
                        signal,
                        body: {
                            targetType,
                            targetId,
                            fieldPath,
                            body: trimmedBody,
                            status,
                        },
                    }),
                ),
            );
            if (disposed) {
                return null;
            }
            const item = normalizeReviewCommentItem(response);
            if (!item) {
                return null;
            }
            upsertReviewCommentItem(item);
            applyReviewLocksFromResponse(response);
            emitEvent('review-comment', { fieldPath: item.fieldPath, comment: item });
            return item;
        } catch (err) {
            if (!disposed && err instanceof FormHttpError) {
                emitEvent('submit-error', {
                    formId: schema.value.id,
                    errors: errors.value,
                    status: err.status,
                });
            }
            return null;
        }
    }

    async function updateReviewStatus(
        commentId: string,
        status: ReviewCommentStatus,
    ): Promise<ReviewCommentItem | null> {
        const cfg = reviewsConfig.value;
        const normalizedId = typeof commentId === 'string' ? commentId.trim() : '';
        if (
            disposed ||
            !cfg?.enabled ||
            !cfg.canReview ||
            normalizedId.length === 0 ||
            !REVIEW_COMMENT_STATUSES.has(status)
        ) {
            return null;
        }
        const safeEndpoint = resolveSafeSameOriginEndpoint(cfg.endpoint);
        if (!safeEndpoint) {
            return null;
        }
        const targetUrl = buildReviewItemUrl(safeEndpoint, normalizedId);
        if (!targetUrl) {
            return null;
        }
        try {
            const response = await withReviewAbort((signal) =>
                sessionRecovery.withRecovery((activeToken) =>
                    formFetch<unknown>(targetUrl, {
                        method: 'PATCH',
                        contextToken: activeToken,
                        signal,
                        body: { status },
                    }),
                ),
            );
            if (disposed) {
                return null;
            }
            const item = normalizeReviewCommentItem(response);
            if (!item) {
                return null;
            }
            upsertReviewCommentItem(item);
            applyReviewLocksFromResponse(response);
            emitEvent('review-status', {
                fieldPath: item.fieldPath,
                commentId: item.id,
                status: item.status,
                comment: item,
            });
            return item;
        } catch (err) {
            if (!disposed && err instanceof FormHttpError) {
                emitEvent('submit-error', {
                    formId: schema.value.id,
                    errors: errors.value,
                    status: err.status,
                });
            }
            return null;
        }
    }

    function getFieldState(
        field: FieldSchema,
        rowScope: RepeaterRowScope | null = null,
        parentVisible = true,
        parentDisabled = false,
        parentReadonly = false,
    ): FieldEffectiveState {
        const concretePath = resolveFieldModelPath(field.path, rowScope);
        const locked = isFieldLocked(concretePath) || isFieldLocked(field.path);
        return conditions.evaluateField(field, {
            rowScope,
            parentVisible,
            parentDisabled,
            parentReadonly: parentReadonly || locked,
        });
    }

    function getContainerState(
        container: ContainerSchema,
        rowScope: RepeaterRowScope | null = null,
        parentVisible = true,
        parentDisabled = false,
        parentReadonly = false,
    ): ContainerEffectiveState {
        const cond = conditions.evaluateContainer(container, {
            rowScope,
            parentVisible,
            parentDisabled,
            parentReadonly,
        });
        return {
            ...cond,
            errorCount: getErrorCountForContainer(container),
            compositeErrors: getCompositeErrors(container.path),
            isDirty: isContainerDirty(container),
        };
    }

    function evaluateFormulaNodes(
        nodes: SchemaNode[],
        inRepeaterTarget: boolean,
        rowScope: RepeaterRowScope | null,
        parentVisible: boolean,
        variablesMap: Record<string, unknown>,
        today: string,
        nextCalculated: Record<string, unknown>,
        memo: Map<string, boolean>,
    ): boolean {
        let changed = false;
        const v2Active = isV2EngineActive.value;

        for (const node of nodes) {
            if (node.nodeType === 'display') {
                continue;
            }

            if (node.nodeType === 'container') {
                const effectiveVisible =
                    parentVisible &&
                    (v2Active && node.conditions.visible
                        ? evaluateConditionV2(
                              normalizeToConditionAstV2(node.conditions.visible),
                              buildEvaluationContext(rowScope, new Set(), memo, variablesMap),
                          )
                        : conditions.evaluate(node.conditions.visible, true, rowScope));
                if (!effectiveVisible) {
                    continue;
                }

                if (REPEATER_COMPONENTS.has(node.component)) {
                    if (!inRepeaterTarget) {
                        continue;
                    }
                    const containerPath = rowScope
                        ? resolveFieldModelPath(node.path, rowScope)
                        : node.path;
                    const rows = getByPath(values, containerPath, null);
                    if (Array.isArray(rows)) {
                        for (let idx = 0; idx < rows.length; idx += 1) {
                            const rawRow = rows[idx];
                            if (!isPlainObject(rawRow)) {
                                continue;
                            }
                            const nextScope: RepeaterRowScope = {
                                path: `${containerPath}.${idx}`,
                                index: idx,
                                row: rawRow,
                                parent: rowScope,
                            };
                            if (
                                evaluateFormulaNodes(
                                    node.children,
                                    true,
                                    nextScope,
                                    effectiveVisible,
                                    variablesMap,
                                    today,
                                    nextCalculated,
                                    memo,
                                )
                            ) {
                                changed = true;
                            }
                        }
                    }
                    continue;
                }

                if (isBlockBuilderNode(node)) {
                    if (!inRepeaterTarget) {
                        continue;
                    }
                    const containerPath = rowScope
                        ? resolveFieldModelPath(node.path, rowScope)
                        : node.path;
                    const rows = getByPath(values, containerPath, null);
                    if (Array.isArray(rows)) {
                        const { typeKey, dataKey } = getBlockBuilderKeys(node);
                        const blockMap = new Map(
                            getBlockDefinitions(node).map((def) => [def.type, def]),
                        );
                        for (let idx = 0; idx < rows.length; idx += 1) {
                            const rawItem = rows[idx];
                            if (!isPlainObject(rawItem)) {
                                continue;
                            }
                            const blockType = rawItem[typeKey];
                            const rawData = rawItem[dataKey];
                            if (typeof blockType !== 'string' || !isPlainObject(rawData)) {
                                continue;
                            }
                            const blockDef = blockMap.get(blockType);
                            if (!blockDef) {
                                continue;
                            }
                            const blockVisible =
                                v2Active && blockDef.conditions.visible
                                    ? evaluateConditionV2(
                                          normalizeToConditionAstV2(blockDef.conditions.visible),
                                          buildEvaluationContext(
                                              rowScope,
                                              new Set(),
                                              memo,
                                              variablesMap,
                                          ),
                                      )
                                    : conditions.evaluate(
                                          blockDef.conditions.visible,
                                          true,
                                          rowScope,
                                      );
                            if (!blockVisible) {
                                continue;
                            }
                            const nextScope: RepeaterRowScope = {
                                path: `${containerPath}.${idx}.${dataKey}`,
                                index: idx,
                                row: rawData,
                                parent: rowScope,
                            };
                            if (
                                evaluateFormulaNodes(
                                    blockDef.children,
                                    true,
                                    nextScope,
                                    effectiveVisible,
                                    variablesMap,
                                    today,
                                    nextCalculated,
                                    memo,
                                )
                            ) {
                                changed = true;
                            }
                        }
                    }
                    continue;
                }

                if (
                    evaluateFormulaNodes(
                        node.children,
                        inRepeaterTarget,
                        rowScope,
                        effectiveVisible,
                        variablesMap,
                        today,
                        nextCalculated,
                        memo,
                    )
                ) {
                    changed = true;
                }
                continue;
            }

            const isInRepeater = rowScope !== null;
            if (isInRepeater !== inRepeaterTarget) {
                continue;
            }

            const isCalculatedField = node.component === 'calculated';
            const calcExpr = isCalculatedField ? getCalculatedFormula(node) : null;
            const formulaObj =
                node.formula && typeof node.formula === 'object' && node.formula.ast
                    ? node.formula
                    : null;
            if (isCalculatedField && node.serverOnly) {
                continue;
            }
            if (!calcExpr && !formulaObj) {
                continue;
            }

            const evalCtx =
                calcExpr !== null || v2Active
                    ? buildEvaluationContext(rowScope, new Set(), memo, variablesMap)
                    : undefined;

            const fieldVisible =
                parentVisible &&
                (v2Active && evalCtx && node.conditions.visible
                    ? evaluateConditionV2(
                          normalizeToConditionAstV2(node.conditions.visible),
                          evalCtx,
                      )
                    : conditions.evaluate(node.conditions.visible, true, rowScope));
            if (!fieldVisible) {
                continue;
            }

            const concretePath = resolveFieldModelPath(node.path, rowScope);
            let nextVal: unknown;
            if (calcExpr !== null && evalCtx) {
                const cachedAst = getCachedFormulaAstV2(calcExpr, schema.value.lookupTables);
                nextVal = cachedAst !== null ? evaluateFormulaAst(cachedAst, evalCtx) : null;
            } else if (formulaObj) {
                nextVal = evaluateFormulaSafely(formulaObj.ast, values, {
                    rowScope,
                    variables: variablesMap,
                    today,
                    ...(v2Active && evalCtx ? { context: evalCtx } : {}),
                });
            } else {
                nextVal = null;
            }
            if (isCalculatedField) {
                nextCalculated[concretePath] = cloneValue(nextVal);
            }
            const currentVal = getByPath(values, concretePath, null);
            if (!deepEqual(currentVal, nextVal)) {
                setByPathMutable(values, concretePath, cloneValue(nextVal));
                memo.clear();
                changed = true;
            }
        }

        return changed;
    }

    function runFormulaCascade(today: string): boolean {
        if (
            !reactiveFeatures.value.hasFormulas &&
            !reactiveFeatures.value.hasCalculated &&
            !hasComputedVariables.value
        ) {
            if (Object.keys(computedVariablesRef.value).length > 0) {
                computedVariablesRef.value = {};
            }
            return false;
        }

        let anyChanged = false;
        const v2Active = isV2EngineActive.value;
        const nextVars: Record<string, unknown> = { ...computedVariablesRef.value };
        const nextCalculated: Record<string, unknown> = { ...calculatedValuesRef.value };
        const varsList = schema.value.computedVariables ?? [];
        const hasNodeDerivations =
            reactiveFeatures.value.hasFormulas || reactiveFeatures.value.hasCalculated;

        // Deterministic pass order locked with PHP FormValidator / AbstractForm (Addendum §3.1.7):
        // 1. Repeater row field formulas -> 2. Top-level computedVariables (topological order)
        // -> 3. Non-repeater field formulas -> early exit when unchanged.
        for (let pass = 0; pass < MAX_CASCADE_PASSES; pass += 1) {
            let passChanged = false;
            const passMemo = new Map<string, boolean>();

            if (
                hasNodeDerivations &&
                evaluateFormulaNodes(
                    schema.value.schema,
                    true,
                    null,
                    true,
                    nextVars,
                    today,
                    nextCalculated,
                    passMemo,
                )
            ) {
                passChanged = true;
            }

            const computedNow: Record<string, unknown> = {};
            for (const variable of varsList) {
                if (!isSafeKey(variable.name)) {
                    continue;
                }
                const varCtx = v2Active
                    ? buildEvaluationContext(null, new Set(), passMemo, computedNow)
                    : undefined;
                computedNow[variable.name] = evaluateFormulaSafely(variable.ast, values, {
                    rowScope: null,
                    variables: computedNow,
                    today,
                    ...(varCtx ? { context: varCtx } : {}),
                });
            }
            if (!deepEqual(nextVars, computedNow)) {
                for (const key of Object.keys(nextVars)) {
                    delete nextVars[key];
                }
                Object.assign(nextVars, computedNow);
                passChanged = true;
            }

            if (
                hasNodeDerivations &&
                evaluateFormulaNodes(
                    schema.value.schema,
                    false,
                    null,
                    true,
                    nextVars,
                    today,
                    nextCalculated,
                    passMemo,
                )
            ) {
                passChanged = true;
            }

            if (!passChanged) {
                break;
            }
            anyChanged = true;
        }

        if (!deepEqual(computedVariablesRef.value, nextVars)) {
            computedVariablesRef.value = nextVars;
        }
        if (!deepEqual(calculatedValuesRef.value, nextCalculated)) {
            calculatedValuesRef.value = nextCalculated;
        }

        return anyChanged;
    }

    function evaluateDefaultFromNodes(
        nodes: SchemaNode[],
        rowScope: RepeaterRowScope | null,
        parentVisible: boolean,
        variablesMap: Record<string, unknown>,
        today: string,
        isMount: boolean,
        seenPaths: Set<string>,
        memo: Map<string, boolean>,
    ): boolean {
        let changed = false;
        const v2Active = isV2EngineActive.value;

        const evalCond = (
            cond: SchemaNode['conditions']['visible'],
            scope: RepeaterRowScope | null,
        ): boolean => {
            if (!cond) {
                return true;
            }
            if (v2Active) {
                return evaluateConditionV2(
                    normalizeToConditionAstV2(cond),
                    buildEvaluationContext(scope, new Set(), memo, variablesMap),
                );
            }
            return evaluateCondition(cond, values, scope, true, variablesMap);
        };

        for (const node of nodes) {
            if (node.nodeType === 'display') {
                continue;
            }

            if (node.nodeType === 'container') {
                const effectiveVisible = parentVisible && evalCond(node.conditions.visible, rowScope);
                const containerPath = rowScope
                    ? resolveFieldModelPath(node.path, rowScope)
                    : node.path;

                if (REPEATER_COMPONENTS.has(node.component)) {
                    const rows = getByPath(values, containerPath, null);
                    if (Array.isArray(rows)) {
                        for (let idx = 0; idx < rows.length; idx += 1) {
                            const rawRow = rows[idx];
                            if (!isPlainObject(rawRow)) {
                                continue;
                            }
                            const nextScope: RepeaterRowScope = {
                                path: `${containerPath}.${idx}`,
                                index: idx,
                                row: rawRow,
                                parent: rowScope,
                            };
                            if (
                                evaluateDefaultFromNodes(
                                    node.children,
                                    nextScope,
                                    effectiveVisible,
                                    variablesMap,
                                    today,
                                    isMount,
                                    seenPaths,
                                    memo,
                                )
                            ) {
                                changed = true;
                            }
                        }
                    }
                    continue;
                }

                if (isBlockBuilderNode(node)) {
                    const rows = getByPath(values, containerPath, null);
                    if (Array.isArray(rows)) {
                        const { typeKey, dataKey } = getBlockBuilderKeys(node);
                        const blockMap = new Map(
                            getBlockDefinitions(node).map((def) => [def.type, def]),
                        );
                        for (let idx = 0; idx < rows.length; idx += 1) {
                            const rawItem = rows[idx];
                            if (!isPlainObject(rawItem)) {
                                continue;
                            }
                            const blockType = rawItem[typeKey];
                            const rawData = rawItem[dataKey];
                            if (typeof blockType !== 'string' || !isPlainObject(rawData)) {
                                continue;
                            }
                            const blockDef = blockMap.get(blockType);
                            if (!blockDef) {
                                continue;
                            }
                            const blockVisible = evalCond(blockDef.conditions.visible, rowScope);
                            const nextScope: RepeaterRowScope = {
                                path: `${containerPath}.${idx}.${dataKey}`,
                                index: idx,
                                row: rawData,
                                parent: rowScope,
                            };
                            if (
                                evaluateDefaultFromNodes(
                                    blockDef.children,
                                    nextScope,
                                    effectiveVisible && blockVisible,
                                    variablesMap,
                                    today,
                                    isMount,
                                    seenPaths,
                                    memo,
                                )
                            ) {
                                changed = true;
                            }
                        }
                    }
                    continue;
                }

                if (
                    evaluateDefaultFromNodes(
                        node.children,
                        rowScope,
                        effectiveVisible,
                        variablesMap,
                        today,
                        isMount,
                        seenPaths,
                        memo,
                    )
                ) {
                    changed = true;
                }
                continue;
            }

            if (!node.defaultFrom) {
                continue;
            }

            const concretePath = resolveFieldModelPath(node.path, rowScope);
            seenPaths.add(concretePath);

            const fieldVisible = parentVisible && evalCond(node.conditions.visible, rowScope);
            if (!fieldVisible) {
                if (isMount && !lastDefaultDeps.has(concretePath)) {
                    lastDefaultDeps.set(
                        concretePath,
                        getDefaultFromDeps(node.defaultFrom, values, rowScope, variablesMap),
                    );
                }
                continue;
            }

            const currentDeps = getDefaultFromDeps(
                node.defaultFrom,
                values,
                rowScope,
                variablesMap,
            );
            const hasPrev = lastDefaultDeps.has(concretePath);
            const prevDeps = lastDefaultDeps.get(concretePath);

            if (isMount || !hasPrev) {
                lastDefaultDeps.set(concretePath, currentDeps);
                const currentVal = getByPath(values, concretePath, null);
                if (isEmptyValue(currentVal) && !isTouchedByUser(concretePath)) {
                    const defaultCtx = v2Active
                        ? buildEvaluationContext(rowScope, new Set(), memo, variablesMap)
                        : undefined;
                    const nextDefault = computeDefaultFromValue(
                        node.defaultFrom,
                        values,
                        rowScope,
                        variablesMap,
                        today,
                        defaultCtx,
                    );
                    if (!deepEqual(currentVal, nextDefault)) {
                        setByPathMutable(values, concretePath, nextDefault);
                        memo.clear();
                        changed = true;
                    }
                }
                continue;
            }

            if (!deepEqual(prevDeps, currentDeps)) {
                lastDefaultDeps.set(concretePath, currentDeps);
                if (!isTouchedByUser(concretePath)) {
                    const currentVal = getByPath(values, concretePath, null);
                    const defaultCtx = v2Active
                        ? buildEvaluationContext(rowScope, new Set(), memo, variablesMap)
                        : undefined;
                    const nextDefault = computeDefaultFromValue(
                        node.defaultFrom,
                        values,
                        rowScope,
                        variablesMap,
                        today,
                        defaultCtx,
                    );
                    if (!deepEqual(currentVal, nextDefault)) {
                        setByPathMutable(values, concretePath, nextDefault);
                        memo.clear();
                        changed = true;
                    }
                }
            }
        }

        return changed;
    }

    function runLiveClearHidden(): boolean {
        let anyChanged = false;
        const v2Active = isV2EngineActive.value;
        for (let pass = 0; pass < MAX_CASCADE_PASSES; pass += 1) {
            const passMemo = new Map<string, boolean>();
            const toClear = collectHiddenFieldsToClear(schema.value.schema, values, {
                formDefault: schema.value.ui.clearWhenHidden,
                phase: 'live',
                variables: computedVariablesRef.value,
                ...(v2Active
                    ? {
                          evaluationContext: (rowScope, stateOverride) =>
                              buildEvaluationContext(
                                  rowScope,
                                  new Set(),
                                  passMemo,
                                  computedVariablesRef.value,
                                  stateOverride,
                              ),
                      }
                    : {}),
            });

            let changed = false;
            for (const entry of toClear) {
                const current = getByPath(values, entry.path);
                if (!deepEqual(current, entry.clearedValue)) {
                    setByPathMutable(values, entry.path, cloneValue(entry.clearedValue));
                    changed = true;
                }
            }

            if (!changed) {
                break;
            }
            anyChanged = true;
        }
        return anyChanged;
    }

    function runStabilization(
        stabilizeOptions: { isMount?: boolean; skipClearHidden?: boolean } = {},
    ): boolean {
        if (isCascading || disposed) {
            return false;
        }
        const hasDerivations = hasReactiveDerivations.value;
        if (!hasDerivations && stabilizeOptions.skipClearHidden) {
            return false;
        }

        isCascading = true;
        let anyChanged = false;
        try {
            const today = resolveTodayInTimezone(schema.value.ui.timezone);
            const maxPasses = hasDerivations ? MAX_CASCADE_PASSES : 1;

            for (let pass = 0; pass < maxPasses; pass += 1) {
                let passChanged = false;

                if (hasDerivations) {
                    if (runFormulaCascade(today)) {
                        passChanged = true;
                    }
                    if (reactiveFeatures.value.hasDefaults) {
                        const seenPaths = new Set<string>();
                        if (
                            evaluateDefaultFromNodes(
                                schema.value.schema,
                                null,
                                true,
                                computedVariablesRef.value,
                                today,
                                Boolean(stabilizeOptions.isMount && pass === 0),
                                seenPaths,
                                new Map(),
                            )
                        ) {
                            passChanged = true;
                        }
                        for (const trackedPath of Array.from(lastDefaultDeps.keys())) {
                            if (!seenPaths.has(trackedPath)) {
                                lastDefaultDeps.delete(trackedPath);
                            }
                        }
                    }
                }

                if (!stabilizeOptions.skipClearHidden && runLiveClearHidden()) {
                    passChanged = true;
                }

                if (!passChanged) {
                    break;
                }
                anyChanged = true;
            }
        } finally {
            isCascading = false;
        }

        return anyChanged;
    }

    // Run initial mount-time formula/variable/empty-default stabilization and keep
    // freshly hydrated forms pristine (isDirty === false).
    const hadInitialCalculated = Boolean(schema.value.meta?.calculated);
    if (hasReactiveDerivations.value) {
        const mountChanged = runStabilization({ isMount: true, skipClearHidden: true });
        if (mountChanged || hadInitialCalculated) {
            initialSnapshot.value = cloneValue(values);
        }
    } else if (hadInitialCalculated) {
        initialSnapshot.value = cloneValue(values);
    }

    const rawHistory = useFormHistory({
        getSnapshot: () =>
            maskedFieldPaths.value.length > 0
                ? stripExcludedPaths(values, maskedFieldPaths.value)
                : values,
        applySnapshot: (snapshot) => {
            const nextSnapshot =
                maskedFieldPaths.value.length > 0
                    ? preserveMaskedPaths(values, snapshot, maskedFieldPaths.value)
                    : snapshot;
            replaceReactiveObject(values, nextSnapshot);
            lastDefaultDeps.clear();
            if (hasReactiveDerivations.value) {
                runStabilization({ skipClearHidden: true });
            }
            if (schema.value.autosave?.enabled) {
                autosave.scheduleSave();
            }
        },
        enabled: () => schema.value.ui.history?.enabled === true,
        maxEntries: () => schema.value.ui.history?.maxEntries ?? 50,
        debounceMs: () => schema.value.ui.history?.debounceMs ?? 300,
    });

    let historyBatchDepth = 0;
    const history: FormHistoryController = {
        canUndo: rawHistory.canUndo,
        canRedo: rawHistory.canRedo,
        undoCount: rawHistory.undoCount,
        redoCount: rawHistory.redoCount,
        undo: rawHistory.undo,
        redo: rawHistory.redo,
        record: () => {
            if (historyBatchDepth > 0) {
                return;
            }
            rawHistory.record();
        },
        recordImmediate: () => {
            if (historyBatchDepth > 0) {
                return;
            }
            rawHistory.recordImmediate();
        },
        clear: rawHistory.clear,
        runBatched: (mutation: () => void) => {
            historyBatchDepth += 1;
            try {
                mutation();
            } finally {
                historyBatchDepth -= 1;
                if (historyBatchDepth === 0) {
                    rawHistory.recordImmediate();
                }
            }
        },
    };

    function clearReceipt(): void {
        receiptState.value = null;
    }

    function dismissRemoteTabUpdate(): void {
        remoteTabUpdate.value = null;
        crossTabSync.clearLastMessage();
    }

    function applyRemoteTabUpdate(): void {
        const message = remoteTabUpdate.value;
        if (!message) {
            return;
        }
        dismissRemoteTabUpdate();

        if (message.type === 'draft_saved' && message.draftId) {
            void loadDraft(message.draftId);
            return;
        }

        if (
            message.type === 'autosave_updated' &&
            message.values &&
            isPlainObject(message.values)
        ) {
            history.recordImmediate();
            replaceReactiveObject(values, deepMergePlainObjects(values, message.values));
            lastDefaultDeps.clear();
            if (hasReactiveDerivations.value) {
                runStabilization({ isMount: true, skipClearHidden: true });
            }
            if (message.lastActiveStep) {
                activeStep.value = message.lastActiveStep;
                stepHistory.value = [message.lastActiveStep];
                visitedSteps.value = new Set([message.lastActiveStep]);
                earlyEnd.value = null;
            }
            history.recordImmediate();
        }
    }

    let precogTimeoutMs = schema.value.validation?.debounceMs ?? DEFAULT_VALIDATION_DEBOUNCE_MS;

    function syncPrecogTimeout(nextMs: number, force = false): void {
        if (!precogForm) {
            return;
        }
        if (force || precogTimeoutMs !== nextMs) {
            precogTimeoutMs = nextMs;
            precogForm.setValidationTimeout(nextMs);
        }
    }

    const validationCoalescer = createValidationCoalescer({
        debounceMs: schema.value.validation?.debounceMs ?? DEFAULT_VALIDATION_DEBOUNCE_MS,
        execute: (paths, signal) => {
            if (disposed || signal.aborted) {
                return;
            }
            return validateFields(paths, signal);
        },
    });

    function clearLiveValidationTimers(): void {
        validationCoalescer.cancel();
    }

    function cancelPendingValidations(): void {
        const prior = Array.from(pendingValidateResolvers);
        pendingValidateResolvers.clear();
        for (const cancelPrior of prior) {
            cancelPrior();
        }
    }

    function scheduleLiveValidation(path: string, field?: FieldSchema): void {
        if (disposed) {
            return;
        }
        const rawDelay =
            field?.validationDebounceMs ??
            schema.value.validation?.debounceMs ??
            DEFAULT_VALIDATION_DEBOUNCE_MS;
        const delay = Number.isFinite(rawDelay)
            ? Math.max(0, rawDelay)
            : DEFAULT_VALIDATION_DEBOUNCE_MS;
        validationCoalescer.schedule(path, delay);
    }

    function resolveEffectiveValidationMode(field?: FieldSchema) {
        return field?.validateOn ?? schema.value.validation?.mode ?? 'on_submit';
    }

    function setValue(
        path: string,
        nextValue: unknown,
        field?: FieldSchema,
        setOptions?: SetValueOptions,
    ): void {
        const source: FieldValueSource = setOptions?.source ?? 'user';
        const resolvedTargetField = field ?? fieldIndexMap.value.get(path);
        if (
            source === 'user' &&
            (isFieldLocked(path) || resolvedTargetField?.component === 'calculated')
        ) {
            return;
        }
        const previousValue = cloneValue(getByPath(values, path));
        setByPathMutable(values, path, nextValue);
        if (source === 'user') {
            markTouched(path);
            markTouchedByUser(path);
            clearFeedbackOnUserEdit(path);
            if (
                schema.value.timers?.startOn === 'first_interaction' &&
                timerController?.primaryTimer.value?.status === 'pending' &&
                !pendingTimerStartScope
            ) {
                const scope = timerController.primaryTimer.value.scope;
                pendingTimerStartScope = scope;
                void timerController.start(scope);
            }
            if (botDetection.enabled.value && schema.value.botDetection?.load === 'interaction') {
                void botDetection.load();
            }
        }

        emitEvent('field-change', { path, value: nextValue, previousValue });

        runStabilization();

        const targetField = field ?? fieldIndexMap.value.get(path);
        const mode = resolveEffectiveValidationMode(targetField);

        if (source === 'user' || source === 'lookup') {
            if (mode === 'per_field') {
                scheduleLiveValidation(path, targetField);
            } else if (
                mode === 'blur_then_live' &&
                blurValidatedFields.has(path) &&
                getErrors(path).length > 0
            ) {
                scheduleLiveValidation(path, targetField);
            }
        }

        if (schema.value.autosave?.enabled && source !== 'formula') {
            autosave.scheduleSave();
        }

        if (source === 'user' || source === 'lookup') {
            history.record();
        }
    }

    function resetFieldToDefault(
        path: string,
        field?: FieldSchema,
        rowScope: RepeaterRowScope | null = null,
    ): void {
        const resolvedPath = rowScope ? resolveFieldModelPath(path, rowScope) : path;
        clearTouchedByUser(resolvedPath);

        const matched =
            field && (rowScope !== null || !/\.\d+(?:\.|$)/.test(resolvedPath))
                ? { field, rowScope }
                : (findFieldAndScopeByPath(schema.value.schema, resolvedPath, values) ?? {
                      field,
                      rowScope,
                  });

        const targetField = field ?? matched.field;
        const effectiveScope = rowScope ?? matched.rowScope;

        if (
            targetField?.component === 'calculated' ||
            (targetField?.formula &&
                typeof targetField.formula === 'object' &&
                targetField.formula.ast)
        ) {
            runStabilization();
            return;
        }

        let nextValue: unknown = null;
        if (targetField?.defaultFrom) {
            const today = resolveTodayInTimezone(schema.value.ui.timezone);
            lastDefaultDeps.set(
                resolvedPath,
                getDefaultFromDeps(
                    targetField.defaultFrom,
                    values,
                    effectiveScope,
                    computedVariablesRef.value,
                ),
            );
            nextValue = computeDefaultFromValue(
                targetField.defaultFrom,
                values,
                effectiveScope,
                computedVariablesRef.value,
                today,
                isV2EngineActive.value ? buildEvaluationContext(effectiveScope) : undefined,
            );
        } else if (targetField && targetField.default !== undefined) {
            nextValue = cloneValue(targetField.default);
        }

        setValue(resolvedPath, nextValue, targetField, { source: 'default' });
    }

    function handleFieldBlur(path: string, field?: FieldSchema): void {
        markTouched(path);
        partialCapture.onFieldBlur(values, path, activeStep.value);
        if (botDetection.enabled.value && schema.value.botDetection?.load === 'interaction') {
            void botDetection.load();
        }
        const targetField = field ?? fieldIndexMap.value.get(path);
        const mode = resolveEffectiveValidationMode(targetField);

        if (mode === 'on_blur' || mode === 'per_field') {
            void validateFields([path]);
        } else if (mode === 'blur_then_live') {
            blurValidatedFields.add(path);
            void validateFields([path]);
        } else if (
            targetField?.moderation?.live === true ||
            targetField?.duplicateCheck?.live === true
        ) {
            void validateFields([path]);
        }
    }

    function buildPrecognitionHeaders(): Record<string, string> {
        return {
            [FORM_BUILDER_HEADER]: '1',
            [CONTEXT_TOKEN_HEADER]: contextToken.value,
            'X-Inertia-Error-Bag': schema.value.errorBag,
        };
    }

    function validateFields(paths?: string[], signal?: AbortSignal): Promise<boolean> {
        if (!precogForm) {
            return Promise.resolve(!signal?.aborted);
        }
        if (signal?.aborted) {
            return Promise.resolve(false);
        }

        const targetPaths =
            paths && paths.length > 0
                ? paths
                : collectVisibleFieldPaths(schema.value.schema, values, (cond, def) =>
                      conditions.evaluate(cond, def),
                  );

        if (targetPaths.length === 0) {
            return Promise.resolve(true);
        }

        // Precognition cancels superseded requests without invoking onFinish on them;
        // settle prior pending resolvers so Promises never hang indefinitely.
        cancelPendingValidations();

        return new Promise<boolean>((resolve) => {
            const attemptController = new AbortController();
            let settled = false;
            let requestFinished = false;

            const isInactive = (): boolean =>
                settled ||
                disposed ||
                signal?.aborted === true ||
                !pendingValidateResolvers.has(cancel);

            const finish = (ok: boolean): void => {
                if (settled) {
                    return;
                }
                settled = true;
                signal?.removeEventListener('abort', onAbort);
                pendingValidateResolvers.delete(cancel);
                resolve(ok);
            };

            const cancel = (): void => {
                if (settled) {
                    return;
                }
                if (!requestFinished) {
                    attemptController.abort();
                }
                finish(false);
            };

            const onAbort = (): void => {
                cancel();
            };

            pendingValidateResolvers.add(cancel);
            if (signal) {
                signal.addEventListener('abort', onAbort, { once: true });
            }

            const runAttempt = (hasRetried: boolean): void => {
                if (isInactive()) {
                    finish(false);
                    return;
                }

                let passed = true;
                let recoveringRetry = false;
                const headers = buildPrecognitionHeaders();
                const reqStartedAt = getNowMs();
                const startedAt = isDebugInspectorEnabled() ? reqStartedAt : 0;

                const handleAuthError = (
                    fallbackStatus: 401 | 403,
                    response?: { status?: number; headers?: unknown; data?: unknown },
                ): void => {
                    if (isInactive()) {
                        return;
                    }
                    const status = response?.status ?? fallbackStatus;
                    const recordFailure = (): void => {
                        if (isInactive()) {
                            return;
                        }
                        recordDebugLog({
                            kind: 'precognition',
                            url: schema.value.validation?.endpoint ?? '',
                            status,
                            durationMs: getNowMs() - startedAt,
                            paths: targetPaths,
                            ok: false,
                            errorCount: 1,
                        });
                        emitEvent('submit-error', {
                            formId: schema.value.id,
                            errors: errors.value,
                            status,
                        });
                    };

                    const canAttemptRecovery =
                        !hasRetried &&
                        !isInactive() &&
                        Boolean(sanitizeSameOriginUrl(schema.value.contextRefreshEndpoint)) &&
                        sessionRecovery.isRecoverableError({
                            status,
                            payload: response?.data,
                        });

                    if (!canAttemptRecovery) {
                        passed = false;
                        recordFailure();
                        return;
                    }

                    passed = false;
                    recoveringRetry = true;
                    void sessionRecovery.recover().then((recovered) => {
                        if (isInactive()) {
                            finish(false);
                            return;
                        }
                        if (!recovered) {
                            recordFailure();
                            finish(false);
                            return;
                        }
                        runAttempt(true);
                    });
                };

                const config: PrecognitionValidateOptions = {
                    only: targetPaths,
                    headers,
                    signal: attemptController.signal,
                    onPrecognitionSuccess: (response) => {
                        if (isInactive()) {
                            return;
                        }
                        const durationMs = Math.max(0, getNowMs() - reqStartedAt);
                        applyServerTime(
                            readResponseHeader(response?.headers, SERVER_TIME_HEADER),
                            durationMs,
                        );
                        if (isPlainObject(response?.data) && isPlainObject(response.data.meta)) {
                            applyMeta(response.data.meta as FormResponseMeta);
                        }
                        if (
                            isPlainObject(response?.data) &&
                            isPlainObject(response.data.normalized)
                        ) {
                            let appliedNormalized = false;
                            for (const [normPath, normValue] of Object.entries(
                                response.data.normalized,
                            )) {
                                const segs = getPathSegments(normPath);
                                if (segs.length === 0 || !segs.every(isSafeKey)) {
                                    continue;
                                }
                                if (!deepEqual(getByPath(values, normPath), normValue)) {
                                    setByPathMutable(values, normPath, cloneValue(normValue));
                                    appliedNormalized = true;
                                }
                            }
                            if (appliedNormalized && hasReactiveDerivations.value) {
                                runStabilization({ skipClearHidden: true });
                            }
                        }
                        recordDebugLog({
                            kind: 'precognition',
                            url: schema.value.validation?.endpoint ?? '',
                            status: response?.status ?? 200,
                            durationMs,
                            paths: targetPaths,
                            ok: true,
                            errorCount: 0,
                        });
                        // Clear stale local errors for validated fields and descendants on success
                        const nextLocal = { ...localErrors.value };
                        for (const key of Object.keys(nextLocal)) {
                            if (targetPaths.some((path) => isDescendantPath(key, path))) {
                                delete nextLocal[key];
                            }
                        }
                        localErrors.value = nextLocal;
                        const rawHeader = readResponseHeader(
                            response?.headers,
                            PRECOGNITION_FEEDBACK_HEADER,
                        );
                        const decoded = decodePrecognitionFeedbackHeader(rawHeader);
                        applyScopedFeedback(
                            targetPaths,
                            decoded ?? normalizePrecognitionFeedback(null),
                            {},
                            'precognition',
                        );
                        passed = true;
                    },
                    onValidationError: (response) => {
                        if (isInactive()) {
                            return;
                        }
                        passed = false;
                        const durationMs = Math.max(0, getNowMs() - reqStartedAt);
                        applyServerTime(
                            readResponseHeader(response?.headers, SERVER_TIME_HEADER),
                            durationMs,
                        );
                        const rawData = isPlainObject(response?.data) ? response.data : null;
                        if (rawData && isPlainObject(rawData.meta)) {
                            applyMeta(rawData.meta as FormResponseMeta);
                        }
                        const rawErrors =
                            rawData && isPlainObject(rawData.errors) ? rawData.errors : {};
                        const responseErrors = normalizeErrorsMap(rawErrors);
                        recordDebugLog({
                            kind: 'precognition',
                            url: schema.value.validation?.endpoint ?? '',
                            status: response?.status ?? 422,
                            durationMs,
                            paths: targetPaths,
                            ok: false,
                            errorCount: Object.values(responseErrors).reduce(
                                (sum, list) => sum + list.length,
                                0,
                            ),
                        });
                        const nextLocal = { ...localErrors.value };
                        for (const key of Object.keys(nextLocal)) {
                            if (targetPaths.some((path) => isDescendantPath(key, path))) {
                                delete nextLocal[key];
                            }
                        }
                        localErrors.value = { ...nextLocal, ...responseErrors };
                        const bodyFeedback = normalizePrecognitionFeedback(rawData);
                        const feedback = hasFeedbackBuckets(bodyFeedback)
                            ? bodyFeedback
                            : (decodePrecognitionFeedbackHeader(
                                  readResponseHeader(
                                      response?.headers,
                                      PRECOGNITION_FEEDBACK_HEADER,
                                  ),
                              ) ?? bodyFeedback);
                        applyScopedFeedback(targetPaths, feedback, responseErrors, 'precognition');
                        emitEvent('validation-failed', {
                            errors: errors.value,
                            source: 'precognition',
                        });
                        trackValidationErrors(responseErrors);
                    },
                    onForbidden: (response) => {
                        handleAuthError(403, response);
                    },
                    onUnauthorized: (response) => {
                        handleAuthError(401, response);
                    },
                    onFinish: () => {
                        if (isInactive()) {
                            finish(false);
                            return;
                        }
                        if (!recoveringRetry) {
                            requestFinished = true;
                            finish(passed);
                        }
                    },
                };

                // GATE-0 GOTCHA #1 & #3: Always use validate({ only, headers }) so
                // X-Form-Context-Token + X-Inertia-Error-Bag are sent AND unchanged fields still validate.
                try {
                    if (signal !== undefined) {
                        // Coalescer-driven calls are already debounced; avoid double-stacking Precognition's timer.
                        syncPrecogTimeout(0, true);
                    } else {
                        // Reset leading+trailing window on retry, or restore schema debounceMs after a coalesced call.
                        syncPrecogTimeout(
                            schema.value.validation?.debounceMs ?? DEFAULT_VALIDATION_DEBOUNCE_MS,
                            hasRetried,
                        );
                    }
                    precogForm.validate(config);
                } catch {
                    if (isInactive()) {
                        finish(false);
                        return;
                    }
                    recordDebugLog({
                        kind: 'precognition',
                        url: schema.value.validation?.endpoint ?? '',
                        status: null,
                        durationMs: getNowMs() - startedAt,
                        paths: targetPaths,
                        ok: false,
                        errorCount: 1,
                    });
                    requestFinished = true;
                    finish(false);
                }
            };

            runAttempt(false);
        });
    }

    function reset(preserveFields: string[] = []): void {
        clearLiveValidationTimers();
        const preserved = new Map<string, unknown>();
        for (const path of preserveFields) {
            preserved.set(path, cloneValue(getByPath(values, path)));
        }

        const fresh = cloneValue(initialSnapshot.value);
        for (const [path, val] of preserved.entries()) {
            setByPathMutable(fresh, path, val);
        }

        replaceReactiveObject(values, fresh);
        spamState.honeypotValue = '';
        spamState.captchaToken = '';
        verificationTokens.value = {};
        pendingTimerStartScope = null;
        pendingTimerExpiredId = null;
        botDetection.reset();
        formMountedAtMs = getNowMs();
        stepEnteredAtMs = formMountedAtMs;
        touchedSet.value = new Set();
        touchedByUserSet.value = new Set();
        lastDefaultDeps.clear();
        blurValidatedFields.clear();
        if (hasReactiveDerivations.value) {
            runStabilization({ isMount: true, skipClearHidden: true });
        }
        clearErrors();
        clearFeedback();
        if (allSteps.value.length > 0) {
            earlyEnd.value = null;
            const firstVisible = visibleSteps.value[0];
            if (firstVisible) {
                activeStep.value = firstVisible.name;
                stepHistory.value = [firstVisible.name];
                visitedSteps.value = new Set([firstVisible.name]);
            } else {
                activeStep.value = null;
                stepHistory.value = [];
                visitedSteps.value = new Set();
            }
        }
        dirtyGuard.resetBypass();
        if (!confirmingPending) {
            pendingConfirmAction.value = null;
            pendingConfirmCallback = null;
        }
        history.clear();
    }

    function applyPostSubmit(behavior: PostSubmitBehavior, action: ActionSchema | null | undefined, pageArg: unknown): void {
        clearLiveValidationTimers();
        const flash = readFlashPayload(pageArg, schema.value.id);
        if (flash?.contextToken) {
            contextToken.value = flash.contextToken;
        }
        if (flash?.meta) {
            applyMeta(flash.meta);
        }

        void autosave.clear();
        dismissRemoteTabUpdate();
        clearErrors();
        if (behavior !== 'reset_and_stay') {
            if (flash && hasRawFeedbackFields(flash)) {
                applySuccessFeedback(flash, 'submit');
            } else {
                clearFeedback();
            }
        }
        dirtyGuard.bypass();

        let didReload = false;

        if (behavior === 'stay_and_rehydrate') {
            if (flash?.initialValues) {
                initialSnapshot.value = cloneValue(flash.initialValues);
                replaceReactiveObject(values, flash.initialValues);
            } else {
                initialSnapshot.value = cloneValue(values);
            }
            spamState.captchaToken = '';
            verificationTokens.value = {};
            botDetectionOverride.value = undefined;
            botDetection.reset();
            touchedSet.value = new Set();
            touchedByUserSet.value = new Set();
            lastDefaultDeps.clear();
            blurValidatedFields.clear();
            if (hasReactiveDerivations.value) {
                const mountChanged = runStabilization({ isMount: true, skipClearHidden: true });
                if (mountChanged) {
                    initialSnapshot.value = cloneValue(values);
                }
            }
            history.clear();
            dirtyGuard.resetBypass();
        } else if (behavior === 'reset_and_stay') {
            if (flash?.initialValues) {
                initialSnapshot.value = cloneValue(flash.initialValues);
            }
            reset(action?.preserveFields ?? []);
        } else if (behavior === 'close_and_refresh_parent') {
            options.onCloseModal?.();
            const actionReloadOnly = action?.reloadOnly ?? [];
            const reloadOnly =
                actionReloadOnly.length > 0 ? actionReloadOnly : (flash?.reloadOnly ?? []);
            if (reloadOnly.length > 0 && typeof router?.reload === 'function') {
                router.reload({ only: reloadOnly });
                didReload = true;
            }
        }

        const flashReceipt = flash?.receipt ?? null;
        if (behavior === 'show_receipt' || behavior === 'show_quiz_result' || flashReceipt !== null) {
            const resolvedReceipt = flashReceipt ?? createFallbackReceipt(flash?.message);
            receiptState.value = resolvedReceipt;
            emitEvent('receipt-shown', {
                formId: schema.value.id,
                receipt: resolvedReceipt,
            });
            if (resolvedReceipt.quizResult) {
                emitEvent('quiz-graded', {
                    attemptId: resolvedReceipt.quizResult.attemptId,
                    scorePercent: resolvedReceipt.quizResult.scorePercent,
                    passed: resolvedReceipt.quizResult.passed,
                });
            }
        }
        pendingTimerStartScope = null;
        pendingTimerExpiredId = null;

        hasSubmittedForm = true;
        partialCapture.stop();
        crossTabSync.broadcast('form_submitted');
        formMountedAtMs = getNowMs();
        stepEnteredAtMs = formMountedAtMs;

        if (didReload) {
            markSubmitActionReloaded(schema.value.id);
        }
        try {
            const createdOption = flash?.createdOption ?? null;
            emitEvent('submit-success', {
                formId: schema.value.id,
                postSubmit: behavior,
                ...(createdOption !== null ? { createdOption } : {}),
            });
        } finally {
            if (didReload) {
                clearSubmitActionReloaded(schema.value.id);
            }
        }
    }

    async function submitJson(
        action: ActionSchema | null,
        targetUrl: string,
        method: InertiaMethodPair['method'],
        defaultPostSubmit: PostSubmitBehavior,
        retriedBot = false,
    ): Promise<void> {
        const controller = new AbortController();
        pendingSubmitAborts.add(controller);
        submitting.value = true;
        const startedAt = isDebugInspectorEnabled() ? getNowMs() : 0;
        const reqStartedAt = getNowMs();

        try {
            const upperMethod = method.toUpperCase() as
                | 'GET'
                | 'POST'
                | 'PUT'
                | 'PATCH'
                | 'DELETE';
            const submitBotMode = botDetection.enabled.value
                ? botDetection.endpointMode('submit')
                : 'off';
            const botPayload =
                upperMethod !== 'GET' && submitBotMode === 'token'
                    ? await botDetection.getPayload('submit')
                    : null;
            if (disposed || controller.signal.aborted) {
                return;
            }
            const response = await sessionRecovery.withRecovery((activeToken) => {
                const body =
                    upperMethod === 'GET' ? undefined : buildSubmitSnapshot(true, botPayload);
                if (body) {
                    body.contextToken = activeToken;
                }
                const fetchOpts = {
                    method: upperMethod,
                    contextToken: activeToken,
                    headers: buildTimerHeaders(),
                    signal: controller.signal,
                    body,
                    onResponse: (res: Response) => {
                        if (!disposed && !controller.signal.aborted) {
                            applyServerTime(
                                readResponseHeader(res.headers, SERVER_TIME_HEADER),
                                Math.max(0, getNowMs() - reqStartedAt),
                            );
                        }
                    },
                    onSessionExpires: sessionRecovery.recordSessionExpires,
                };
                return submitBotMode === 'clearance'
                    ? botDetection.fetchWithClearance<Record<string, unknown>>(
                          targetUrl,
                          'submit',
                          fetchOpts,
                      )
                    : formFetch<Record<string, unknown>>(targetUrl, fetchOpts);
            });

            if (disposed) {
                return;
            }

            recordDebugLog({
                kind: 'submit',
                url: targetUrl,
                status: 200,
                durationMs: getNowMs() - startedAt,
                paths: Object.keys(values),
                ok: true,
                errorCount: 0,
            });

            const payload = isPlainObject(response) ? response : {};
            if (payload.formId !== undefined && payload.formId !== schema.value.id) {
                return;
            }
            if (typeof payload.contextToken === 'string' && payload.contextToken.length > 0) {
                contextToken.value = payload.contextToken;
            }
            if (isPlainObject(payload.meta)) {
                applyMeta(payload.meta as FormResponseMeta);
            }

            void autosave.clear();
            dismissRemoteTabUpdate();
            clearErrors();

            const behavior: PostSubmitBehavior =
                parsePostSubmitBehavior(payload.postSubmit) ?? defaultPostSubmit;

            if (behavior !== 'reset_and_stay') {
                if (hasRawFeedbackFields(payload)) {
                    applySuccessFeedback(payload, 'submit');
                } else {
                    clearFeedback();
                }
            }

            if (behavior === 'stay_and_rehydrate') {
                if (isPlainObject(payload.initialValues)) {
                    initialSnapshot.value = cloneValue(payload.initialValues);
                    replaceReactiveObject(values, payload.initialValues);
                } else {
                    initialSnapshot.value = cloneValue(values);
                }
                spamState.captchaToken = '';
                verificationTokens.value = {};
                botDetection.reset();
                touchedSet.value = new Set();
                touchedByUserSet.value = new Set();
                lastDefaultDeps.clear();
                blurValidatedFields.clear();
                if (hasReactiveDerivations.value) {
                    const mountChanged = runStabilization({
                        isMount: true,
                        skipClearHidden: true,
                    });
                    if (mountChanged) {
                        initialSnapshot.value = cloneValue(values);
                    }
                }
                history.clear();
            } else if (behavior === 'reset_and_stay') {
                if (isPlainObject(payload.initialValues)) {
                    initialSnapshot.value = cloneValue(payload.initialValues);
                }
                reset(action?.preserveFields ?? []);
            } else if (behavior === 'close_and_refresh_parent') {
                // Intentionally skip router.reload() and dirtyGuard.bypass() in JSON mode
                // so nested createOptionForm modals never reload or unlock the parent form.
                options.onCloseModal?.();
            }

            const payloadReceipt = normalizeReceiptPayload(payload.receipt);
            if (
                behavior === 'show_receipt' ||
                behavior === 'show_quiz_result' ||
                payloadReceipt !== null
            ) {
                const resolvedReceipt =
                    payloadReceipt ??
                    createFallbackReceipt(
                        typeof payload.message === 'string' ? payload.message : null,
                    );
                receiptState.value = resolvedReceipt;
                emitEvent('receipt-shown', {
                    formId: schema.value.id,
                    receipt: resolvedReceipt,
                });
                if (resolvedReceipt.quizResult) {
                    emitEvent('quiz-graded', {
                        attemptId: resolvedReceipt.quizResult.attemptId,
                        scorePercent: resolvedReceipt.quizResult.scorePercent,
                        passed: resolvedReceipt.quizResult.passed,
                    });
                }
            }
            pendingTimerStartScope = null;
            pendingTimerExpiredId = null;

            hasSubmittedForm = true;
            partialCapture.stop();
            crossTabSync.broadcast('form_submitted');
            formMountedAtMs = getNowMs();
            stepEnteredAtMs = formMountedAtMs;

            const createdOption = normalizeCreatedOption(payload.createdOption);
            emitEvent('submit-success', {
                formId: schema.value.id,
                postSubmit: behavior,
                ...(createdOption !== null ? { createdOption } : {}),
            });
        } catch (err) {
            if (disposed || isAbortError(err)) {
                return;
            }
            if (err instanceof FormHttpError) {
                if (err.status === 409 && err.code === RESUME_SESSION_SUPERSEDED_CODE) {
                    guestResume.markSuperseded(err.message);
                    recordDebugLog({
                        kind: 'submit',
                        url: targetUrl,
                        status: 409,
                        durationMs: getNowMs() - startedAt,
                        paths: [],
                        ok: false,
                        errorCount: 1,
                    });
                    emitEvent('submit-error', {
                        formId: schema.value.id,
                        errors: errors.value,
                        status: 409,
                    });
                    return;
                }
                if (isBotFormErrorCode(err.code)) {
                    const details =
                        isPlainObject(err.payload) && isPlainObject(err.payload.details)
                            ? {
                                  reason:
                                      typeof err.payload.details.reason === 'string'
                                          ? err.payload.details.reason
                                          : undefined,
                                  message:
                                      typeof err.payload.message === 'string'
                                          ? err.payload.message
                                          : undefined,
                              }
                            : {
                                  message:
                                      typeof err.message === 'string' ? err.message : undefined,
                              };
                    const outcome = await botDetection.handleError(err.code, details);
                    if (outcome === 'retry' && !retriedBot && !disposed) {
                        pendingSubmitAborts.delete(controller);
                        await submitJson(action, targetUrl, method, defaultPostSubmit, true);
                        return;
                    }
                    recordDebugLog({
                        kind: 'submit',
                        url: targetUrl,
                        status: err.status,
                        durationMs: getNowMs() - startedAt,
                        paths: [],
                        ok: false,
                        errorCount: 1,
                    });
                    emitEvent('submit-error', {
                        formId: schema.value.id,
                        errors: errors.value,
                        status: err.status,
                    });
                    return;
                }
                if (err.status === 422) {
                    const rawErrors =
                        isPlainObject(err.payload) && isPlainObject(err.payload.errors)
                            ? err.payload.errors
                            : null;
                    const normalized = rawErrors ? normalizeErrorsMap(rawErrors) : {};
                    const feedback = normalizePrecognitionFeedback(err.payload);
                    const suppressWarningsError =
                        feedback.warningsRequireAcknowledgement &&
                        feedback.requiredWarnings.length > 0;
                    if (suppressWarningsError) {
                        delete normalized._warnings;
                    }
                    recordDebugLog({
                        kind: 'submit',
                        url: targetUrl,
                        status: 422,
                        durationMs: getNowMs() - startedAt,
                        paths: Object.keys(normalized),
                        ok: false,
                        errorCount:
                            Object.values(normalized).reduce(
                                (sum, list) => sum + list.length,
                                0,
                            ) || 1,
                    });
                    if (Object.keys(normalized).length > 0 || suppressWarningsError) {
                        setErrors(normalized);
                    }
                    if (hasRawFeedbackFields(isPlainObject(err.payload) ? err.payload : null)) {
                        applyFullFeedback(feedback, normalized, 'submit');
                    }
                    if (Object.keys(normalized).length > 0) {
                        emitEvent('validation-failed', {
                            errors: normalized,
                            source: 'submit',
                        });
                        trackValidationErrors(normalized);
                        emitEvent('submit-error', {
                            formId: schema.value.id,
                            errors: normalized,
                            status: 422,
                        });
                    }
                    return;
                }
                recordDebugLog({
                    kind: 'submit',
                    url: targetUrl,
                    status: err.status,
                    durationMs: getNowMs() - startedAt,
                    paths: [],
                    ok: false,
                    errorCount: 1,
                });
                emitEvent('submit-error', {
                    formId: schema.value.id,
                    errors: errors.value,
                    status: err.status,
                });
                return;
            }
            recordDebugLog({
                kind: 'submit',
                url: targetUrl,
                status: null,
                durationMs: getNowMs() - startedAt,
                paths: [],
                ok: false,
                errorCount: 1,
            });
            emitEvent('submit-error', {
                formId: schema.value.id,
                errors: errors.value,
            });
        } finally {
            pendingSubmitAborts.delete(controller);
            submitting.value = false;
            activeActionName.value = null;
        }
    }

    function submitInertia(
        action: ActionSchema | null,
        targetUrl: string,
        method: InertiaMethodPair['method'],
        defaultPostSubmit: PostSubmitBehavior,
        retriedBot = false,
        retriedSession = false,
    ): Promise<void> {
        return new Promise<void>((resolve) => {
            let settled = false;
            let handlingInvalid = false;
            let currentVisit: unknown = null;
            let beforeCalled = false;
            let started = false;
            let visitCanceled = false;

            const submitBotMode = botDetection.enabled.value
                ? botDetection.endpointMode('submit')
                : 'off';

            const cleanupListeners = (): void => {
                if (typeof document !== 'undefined') {
                    document.removeEventListener('inertia:before', onInertiaBefore);
                    document.removeEventListener('inertia:invalid', onInertiaInvalid);
                }
            };

            const finishSubmit = (clearState = true): void => {
                if (settled) {
                    return;
                }
                settled = true;
                cleanupListeners();
                pendingSubmitSettles.delete(finishSubmit);
                if (clearState) {
                    submitting.value = false;
                    activeActionName.value = null;
                }
                resolve();
            };

            const onInertiaBefore = (event: Event): void => {
                if (!event.defaultPrevented) {
                    return;
                }
                const detailVisit = (event as CustomEvent<{ visit?: unknown }>).detail?.visit;
                if (currentVisit === null || detailVisit === currentVisit) {
                    visitCanceled = true;
                }
            };

            const onInertiaInvalid = (event: Event): void => {
                if (settled || disposed || !started) {
                    return;
                }
                const response = (
                    event as CustomEvent<{
                        response?: { status?: number; data?: unknown };
                    }>
                ).detail?.response;
                const status = response?.status;
                const rawData = response?.data;
                let parsed: unknown = rawData;
                if (typeof rawData === 'string') {
                    try {
                        parsed = JSON.parse(rawData);
                    } catch {
                        parsed = null;
                    }
                }
                const record = isPlainObject(parsed) ? parsed : null;
                const rawCode =
                    typeof record?.code === 'string'
                        ? record.code
                        : typeof record?.error === 'string'
                          ? record.error
                          : null;

                if (!isBotFormErrorCode(rawCode)) {
                    if (status === 409 && rawCode === RESUME_SESSION_SUPERSEDED_CODE) {
                        event.preventDefault();
                        handlingInvalid = true;
                        guestResume.markSuperseded(
                            typeof record?.message === 'string' ? record.message : undefined,
                        );
                        recordDebugLog({
                            kind: 'submit',
                            url: targetUrl,
                            status: 409,
                            durationMs: getNowMs() - startedAt,
                            paths: [],
                            ok: false,
                            errorCount: 1,
                        });
                        emitEvent('submit-error', {
                            formId: schema.value.id,
                            errors: errors.value,
                            status: 409,
                        });
                        finishSubmit();
                        return;
                    }

                    if (status === 409 && rawCode === 'context_user_mismatch') {
                        event.preventDefault();
                        handlingInvalid = true;
                        sessionRecovery.triggerAuthMismatch();
                        recordDebugLog({
                            kind: 'submit',
                            url: targetUrl,
                            status: 409,
                            durationMs: getNowMs() - startedAt,
                            paths: [],
                            ok: false,
                            errorCount: 1,
                        });
                        emitEvent('submit-error', {
                            formId: schema.value.id,
                            errors: errors.value,
                            status: 409,
                        });
                        finishSubmit();
                        return;
                    }

                    if (status === 401) {
                        event.preventDefault();
                        handlingInvalid = true;
                        const reauthMode = schema.value.session?.reauthMode ?? 'none';
                        if (reauthMode !== 'none' && !retriedSession) {
                            void sessionRecovery.startReauth().then((reauthed) => {
                                if (disposed) {
                                    finishSubmit();
                                    return;
                                }
                                if (
                                    reauthed &&
                                    !sessionRecovery.resubmitConfirm.value &&
                                    !sessionRecovery.authMismatch.value
                                ) {
                                    cleanupListeners();
                                    pendingSubmitSettles.delete(finishSubmit);
                                    settled = true;
                                    void submitInertia(
                                        action,
                                        targetUrl,
                                        method,
                                        defaultPostSubmit,
                                        retriedBot,
                                        true,
                                    ).then(resolve);
                                    return;
                                }
                                recordDebugLog({
                                    kind: 'submit',
                                    url: targetUrl,
                                    status: 401,
                                    durationMs: getNowMs() - startedAt,
                                    paths: [],
                                    ok: false,
                                    errorCount: 1,
                                });
                                emitEvent('submit-error', {
                                    formId: schema.value.id,
                                    errors: errors.value,
                                    status: 401,
                                });
                                finishSubmit();
                            });
                            return;
                        }
                        if (reauthMode === 'none') {
                            void sessionRecovery.startReauth();
                        }
                        recordDebugLog({
                            kind: 'submit',
                            url: targetUrl,
                            status: 401,
                            durationMs: getNowMs() - startedAt,
                            paths: [],
                            ok: false,
                            errorCount: 1,
                        });
                        emitEvent('submit-error', {
                            formId: schema.value.id,
                            errors: errors.value,
                            status: 401,
                        });
                        finishSubmit();
                        return;
                    }

                    if (
                        sessionRecovery.isRecoverableError({
                            status,
                            code: rawCode,
                            payload: parsed,
                        })
                    ) {
                        event.preventDefault();
                        handlingInvalid = true;
                        if (retriedSession) {
                            recordDebugLog({
                                kind: 'submit',
                                url: targetUrl,
                                status: status ?? null,
                                durationMs: getNowMs() - startedAt,
                                paths: [],
                                ok: false,
                                errorCount: 1,
                            });
                            emitEvent('submit-error', {
                                formId: schema.value.id,
                                errors: errors.value,
                                ...(status !== undefined ? { status } : {}),
                            });
                            finishSubmit();
                            return;
                        }

                        const isCsrfMismatch =
                            status === 419 && rawCode === 'csrf_token_mismatch';
                        const runRecover = async (): Promise<boolean> => {
                            if (isCsrfMismatch && schema.value.session?.csrfEndpoint) {
                                const refreshed = await sessionRecovery.refreshCsrf();
                                return (
                                    Boolean(refreshed) &&
                                    !disposed &&
                                    !sessionRecovery.authMismatch.value
                                );
                            }
                            let refreshed: string | null = null;
                            if (status === 419 && schema.value.session?.csrfEndpoint) {
                                refreshed = await sessionRecovery.refreshCsrf();
                                if (disposed || sessionRecovery.authMismatch.value) {
                                    return false;
                                }
                            }
                            if (schema.value.contextRefreshEndpoint) {
                                return await sessionRecovery.recover();
                            }
                            return Boolean(refreshed);
                        };

                        void runRecover().then((recovered) => {
                            if (disposed) {
                                finishSubmit();
                                return;
                            }
                            if (recovered && !sessionRecovery.authMismatch.value) {
                                cleanupListeners();
                                pendingSubmitSettles.delete(finishSubmit);
                                settled = true;
                                void submitInertia(
                                    action,
                                    targetUrl,
                                    method,
                                    defaultPostSubmit,
                                    retriedBot,
                                    true,
                                ).then(resolve);
                                return;
                            }
                            recordDebugLog({
                                kind: 'submit',
                                url: targetUrl,
                                status: status ?? null,
                                durationMs: getNowMs() - startedAt,
                                paths: [],
                                ok: false,
                                errorCount: 1,
                            });
                            emitEvent('submit-error', {
                                formId: schema.value.id,
                                errors: errors.value,
                                ...(status !== undefined ? { status } : {}),
                            });
                            finishSubmit();
                        });
                        return;
                    }

                    return;
                }

                event.preventDefault();
                handlingInvalid = true;

                if (
                    (rawCode === 'bot_clearance_required' || status === 428) &&
                    submitBotMode === 'clearance' &&
                    !retriedBot &&
                    !disposed
                ) {
                    botDetection.clearClearance();
                    cleanupListeners();
                    pendingSubmitSettles.delete(finishSubmit);
                    settled = true;
                    void submitInertia(
                        action,
                        targetUrl,
                        method,
                        defaultPostSubmit,
                        true,
                        retriedSession,
                    ).then(resolve);
                    return;
                }

                const details =
                    record && isPlainObject(record.details)
                        ? {
                              reason:
                                  typeof record.details.reason === 'string'
                                      ? record.details.reason
                                      : undefined,
                              message:
                                  typeof record.message === 'string'
                                      ? record.message
                                      : undefined,
                          }
                        : {
                              message:
                                  typeof record?.message === 'string'
                                      ? record.message
                                      : undefined,
                          };

                void botDetection.handleError(rawCode, details).then((outcome) => {
                    if (disposed) {
                        finishSubmit();
                        return;
                    }
                    if (outcome === 'retry' && !retriedBot) {
                        cleanupListeners();
                        pendingSubmitSettles.delete(finishSubmit);
                        settled = true;
                        void submitInertia(
                            action,
                            targetUrl,
                            method,
                            defaultPostSubmit,
                            true,
                            retriedSession,
                        ).then(resolve);
                        return;
                    }
                    recordDebugLog({
                        kind: 'submit',
                        url: targetUrl,
                        status: status ?? null,
                        durationMs: getNowMs() - startedAt,
                        paths: [],
                        ok: false,
                        errorCount: 1,
                    });
                    emitEvent('submit-error', {
                        formId: schema.value.id,
                        errors: errors.value,
                        ...(status !== undefined ? { status } : {}),
                    });
                    finishSubmit();
                });
            };

            pendingSubmitSettles.add(finishSubmit);
            submitting.value = true;
            const startedAt = isDebugInspectorEnabled() ? getNowMs() : 0;

            const buildCallbacks = (clearanceToken?: string): InertiaSubmitCallbacks => ({
                errorBag: schema.value.errorBag,
                preserveScroll: true,
                preserveState: true,
                headers: {
                    [FORM_BUILDER_HEADER]: '1',
                    [CONTEXT_TOKEN_HEADER]: contextToken.value,
                    ...buildTimerHeaders(),
                    ...(clearanceToken ? { [BOT_CLEARANCE_HEADER]: clearanceToken } : {}),
                },
                onBefore: (visit) => {
                    beforeCalled = true;
                    currentVisit = visit;
                    if (disposed) {
                        finishSubmit();
                        return false;
                    }
                },
                onStart: () => {
                    started = true;
                },
                onSuccess: (page) => {
                    recordDebugLog({
                        kind: 'submit',
                        url: targetUrl,
                        status: 200,
                        durationMs: getNowMs() - startedAt,
                        paths: Object.keys(values),
                        ok: true,
                        errorCount: 0,
                    });
                    const flash = readFlashPayload(page, schema.value.id);
                    const behavior = flash?.postSubmit ?? defaultPostSubmit;
                    applyPostSubmit(behavior, action, page);
                },
                onError: (rawErrors) => {
                    // GATE-0 GOTCHA #5: Cross-bag onError({}) quirk in @inertiajs/core.
                    // When another form's errorBag has errors while ours is empty, Inertia invokes
                    // onError({}) instead of onSuccess(). Treat empty error map as non-error.
                    if (Object.keys(rawErrors).length === 0) {
                        recordDebugLog({
                            kind: 'submit',
                            url: targetUrl,
                            status: 200,
                            durationMs: getNowMs() - startedAt,
                            paths: [],
                            ok: true,
                            errorCount: 0,
                        });
                        localErrors.value = {};
                        const flash = readFlashPayload(undefined, schema.value.id);
                        if (flash) {
                            applyPostSubmit(flash.postSubmit ?? defaultPostSubmit, action, undefined);
                        }
                        return;
                    }

                    const normalized = normalizeErrorsMap(rawErrors);
                    recordDebugLog({
                        kind: 'submit',
                        url: targetUrl,
                        status: 422,
                        durationMs: getNowMs() - startedAt,
                        paths: Object.keys(normalized),
                        ok: false,
                        errorCount: Object.values(normalized).reduce(
                            (sum, list) => sum + list.length,
                            0,
                        ),
                    });
                    const flash = readFlashPayload(undefined, schema.value.id);
                    if (flash && hasRawFeedbackFields(flash)) {
                        const feedback = normalizePrecognitionFeedback(flash);
                        const suppressWarningsError =
                            feedback.warningsRequireAcknowledgement &&
                            feedback.requiredWarnings.length > 0;
                        if (suppressWarningsError) {
                            delete normalized._warnings;
                            activeForm.clearErrors('_warnings');
                        }
                        localErrors.value = normalized;
                        applyFullFeedback(feedback, normalized, 'submit');
                        if (Object.keys(normalized).length > 0) {
                            emitEvent('validation-failed', {
                                errors: normalized,
                                source: 'submit',
                            });
                            trackValidationErrors(normalized);
                            emitEvent('submit-error', {
                                formId: schema.value.id,
                                errors: normalized,
                                status: 422,
                            });
                        }
                        return;
                    }

                    localErrors.value = normalized;
                    emitEvent('validation-failed', {
                        errors: normalized,
                        source: 'submit',
                    });
                    trackValidationErrors(normalized);
                    emitEvent('submit-error', {
                        formId: schema.value.id,
                        errors: normalized,
                        status: 422,
                    });
                },
                onCancel: () => {
                    if (!handlingInvalid) {
                        finishSubmit();
                    }
                },
                onFinish: () => {
                    if (!handlingInvalid) {
                        finishSubmit();
                    }
                },
            });

            if (typeof document !== 'undefined') {
                document.addEventListener('inertia:before', onInertiaBefore);
                document.addEventListener('inertia:invalid', onInertiaInvalid);
            }

            const dispatchInertiaSubmit = (
                botPayload: BotPayload | null,
                clearanceToken?: string,
            ): void => {
                includeSpamInNextTransform = true;
                pendingBotPayload = botPayload;
                try {
                    activeForm.submit(method, targetUrl, buildCallbacks(clearanceToken));
                } catch {
                    finishSubmit();
                } finally {
                    includeSpamInNextTransform = false;
                    pendingBotPayload = null;
                    if (typeof document !== 'undefined') {
                        document.removeEventListener('inertia:before', onInertiaBefore);
                    }
                }

                if (visitCanceled || (beforeCalled && !started && method !== 'get')) {
                    finishSubmit();
                }
            };

            if (submitBotMode === 'token') {
                void botDetection
                    .getPayload('submit')
                    .then((botPayload) => {
                        if (disposed) {
                            finishSubmit();
                            return;
                        }
                        dispatchInertiaSubmit(botPayload);
                    })
                    .catch(() => {
                        finishSubmit();
                    });
                return;
            }

            if (submitBotMode === 'clearance') {
                void botDetection
                    .getClearance()
                    .then((clearance) => {
                        if (disposed) {
                            finishSubmit();
                            return;
                        }
                        dispatchInertiaSubmit(null, clearance);
                    })
                    .catch((err: unknown) => {
                        if (!disposed) {
                            emitEvent('submit-error', {
                                formId: schema.value.id,
                                errors: errors.value,
                                ...(err instanceof FormHttpError ? { status: err.status } : {}),
                            });
                        }
                        finishSubmit();
                    });
                return;
            }

            dispatchInertiaSubmit(null);
        });
    }

    function submit(action: ActionSchema | null = null): Promise<void> {
        if (isReadOnlyOrClosedMode.value || submitting.value) {
            return Promise.resolve();
        }
        if (submitGuard && !submitGuard()) {
            return Promise.resolve();
        }
        if (blockIfPendingUploadScans()) {
            return Promise.resolve();
        }
        partialCapture.cancelPending();
        clearLiveValidationTimers();
        if (hasUnacknowledgedRequiredWarnings.value) {
            warningsRequireAcknowledgementState.value = true;
            warningFocusSeq.value += 1;
            emitEvent('warnings-received', {
                warnings: warningsState.value,
                requiredWarnings: [...requiredWarningsState.value],
                requiresAcknowledgement: true,
                source: 'submit',
            });
            return Promise.resolve();
        }
        const targetUrl = action?.url ?? schema.value.endpoint.url;
        const method = normalizeHttpMethod(schema.value.endpoint.method);
        const defaultPostSubmit: PostSubmitBehavior = action?.postSubmit ?? 'redirect';
        activeActionName.value = action?.name ?? null;

        const dispatchSubmit = (): Promise<void> => {
            if (toValue(options.submitMode) === 'json') {
                return submitJson(action, targetUrl, method, defaultPostSubmit);
            }
            return submitInertia(action, targetUrl, method, defaultPostSubmit, false);
        };

        if (submitInterceptors.size > 0) {
            submitting.value = true;
            return (async () => {
                try {
                    for (const fn of Array.from(submitInterceptors.values())) {
                        const outcome = await fn({
                            action,
                            values,
                            contextToken: contextToken.value,
                        });
                        if (disposed || outcome === 'abort') {
                            return;
                        }
                    }
                    await dispatchSubmit();
                } finally {
                    submitting.value = false;
                    activeActionName.value = null;
                }
            })();
        }

        return dispatchSubmit();
    }

    async function validateCurrentStepFields(currentStepDef: ContainerSchema): Promise<boolean> {
        const stepFields = collectVisibleFieldPaths(
            currentStepDef.children,
            values,
            (cond, def) => conditions.evaluate(cond, def),
        );
        return validateFields(stepFields);
    }

    function getTruncatedHistoryAt(stepName: string): string[] {
        const history = [...stepHistory.value];
        const idx = history.indexOf(stepName);
        if (idx !== -1) {
            return history.slice(0, idx + 1);
        }
        return [...history, stepName];
    }

    async function goToStep(
        stepName: string,
        goToOptions?: { skipValidation?: boolean },
    ): Promise<boolean> {
        const targetIdx = visibleSteps.value.findIndex((step) => step.name === stepName);
        if (targetIdx === -1) {
            return false;
        }

        const currentIdx = currentStepIndex.value;
        const movingForward = currentIdx !== -1 && targetIdx > currentIdx;

        if (
            !goToOptions?.skipValidation &&
            movingForward &&
            schema.value.ui.wizardNavigation === 'linear' &&
            (schema.value.validation?.mode ?? 'on_submit') === 'per_step'
        ) {
            const currentStepDef = visibleStepContainers.value.find(
                (step) => step.name === activeStep.value,
            );
            if (currentStepDef) {
                const valid = await validateCurrentStepFields(currentStepDef);
                if (!valid) {
                    return false;
                }
            }
        }

        const from = activeStep.value;
        const existingIdx = stepHistory.value.indexOf(stepName);
        let nextHistory: string[];
        if (existingIdx !== -1) {
            nextHistory = stepHistory.value.slice(0, existingIdx + 1);
        } else {
            const base =
                from && !stepHistory.value.includes(from)
                    ? [...stepHistory.value, from]
                    : [...stepHistory.value];
            nextHistory = [...base, stepName];
        }

        earlyEnd.value = null;
        activeStep.value = stepName;
        stepHistory.value = nextHistory;
        visitedSteps.value = new Set(nextHistory);

        if (from !== stepName) {
            const stepDurationMs = getElapsedMs(stepEnteredAtMs);
            stepEnteredAtMs = getNowMs();
            if (movingForward && from) {
                telemetry.trackStepCompleted(from, stepDurationMs);
            }
            partialCapture.onStepChange(values, stepName);
        }

        emitEvent('step-change', { from, to: stepName, index: targetIdx });
        return true;
    }

    async function nextStep(): Promise<boolean> {
        if (earlyEnd.value !== null) {
            return false;
        }

        const currentName = activeStep.value ?? visibleStepContainers.value[0]?.name ?? null;
        const currentStepDef = currentName
            ? visibleStepContainers.value.find((step) => step.name === currentName)
            : undefined;
        if (!currentStepDef) {
            return false;
        }

        if (
            schema.value.ui.wizardNavigation === 'linear' &&
            (schema.value.validation?.mode ?? 'on_submit') === 'per_step'
        ) {
            const valid = await validateCurrentStepFields(currentStepDef);
            if (!valid) {
                return false;
            }
        }

        const truncatedHistory = getTruncatedHistoryAt(currentStepDef.name);
        const transition = resolveNextStepTransition(
            currentStepDef,
            visibleStepContainers.value,
            truncatedHistory,
            values,
            computedVariablesRef.value,
            isV2EngineActive.value
                ? {
                      evaluationContext: (scope) => buildEvaluationContext(scope ?? null),
                  }
                : undefined,
        );

        if (transition.kind === 'end_early') {
            stepHistory.value = truncatedHistory;
            visitedSteps.value = new Set(truncatedHistory);
            earlyEnd.value = {
                fromStep: transition.fromStep,
                outcome: transition.outcome,
                message: transition.message,
                submitAction: transition.submitAction,
            };
            const stepDurationMs = getElapsedMs(stepEnteredAtMs);
            stepEnteredAtMs = getNowMs();
            telemetry.trackStepCompleted(transition.fromStep, stepDurationMs);
            partialCapture.onStepChange(values, transition.fromStep);
            emitEvent('step-early-end', {
                from: transition.fromStep,
                outcome: transition.outcome,
                message: transition.message,
            });
            return true;
        }

        if (transition.kind === 'complete') {
            return false;
        }

        const from = activeStep.value;
        const nextHistory = [...truncatedHistory, transition.target];
        stepHistory.value = nextHistory;
        visitedSteps.value = new Set(nextHistory);
        activeStep.value = transition.target;
        earlyEnd.value = null;

        const stepDurationMs = getElapsedMs(stepEnteredAtMs);
        stepEnteredAtMs = getNowMs();
        if (from) {
            telemetry.trackStepCompleted(from, stepDurationMs);
        }
        partialCapture.onStepChange(values, transition.target);

        const targetIdx = visibleSteps.value.findIndex((step) => step.name === transition.target);
        emitEvent('step-change', {
            from,
            to: transition.target,
            index: Math.max(0, targetIdx),
        });
        return true;
    }

    function previousStep(): void {
        if (earlyEnd.value !== null) {
            earlyEnd.value = null;
            stepEnteredAtMs = getNowMs();
            return;
        }

        const history = [...stepHistory.value];
        if (history.length > 1) {
            const from = activeStep.value;
            history.pop();
            const prevName = history[history.length - 1];
            if (prevName) {
                stepHistory.value = history;
                visitedSteps.value = new Set(history);
                activeStep.value = prevName;
                stepEnteredAtMs = getNowMs();
                partialCapture.onStepChange(values, prevName);
                const targetIdx = visibleSteps.value.findIndex((step) => step.name === prevName);
                emitEvent('step-change', {
                    from,
                    to: prevName,
                    index: Math.max(0, targetIdx),
                });
                return;
            }
        }

        const prev = visibleSteps.value[currentStepIndex.value - 1];
        if (!prev) {
            return;
        }
        const from = activeStep.value;
        activeStep.value = prev.name;
        stepHistory.value = [prev.name];
        visitedSteps.value = new Set([prev.name]);
        stepEnteredAtMs = getNowMs();
        partialCapture.onStepChange(values, prev.name);
        emitEvent('step-change', {
            from,
            to: prev.name,
            index: Math.max(0, currentStepIndex.value),
        });
    }

    async function withDraftAbort<T>(fn: (signal: AbortSignal) => Promise<T>): Promise<T> {
        const controller = new AbortController();
        pendingDraftAborts.add(controller);
        try {
            return await fn(controller.signal);
        } finally {
            pendingDraftAborts.delete(controller);
        }
    }

    async function refreshDrafts(): Promise<readonly DraftSummary[]> {
        const drafts = schema.value.drafts;
        const endpoint = drafts?.endpoint;
        if (!drafts?.enabled || !endpoint) {
            return availableDrafts.value;
        }

        const startedAt = isDebugInspectorEnabled() ? getNowMs() : 0;
        try {
            const response = await withDraftAbort((signal) =>
                sessionRecovery.withRecovery((activeToken) =>
                    formFetch<{ data: DraftSummary[] }>(endpoint, {
                        method: 'GET',
                        contextToken: activeToken,
                        signal,
                    }),
                ),
            );
            recordDebugLog({
                kind: 'draft',
                url: endpoint,
                status: 200,
                durationMs: getNowMs() - startedAt,
                paths: [],
                ok: true,
                errorCount: 0,
            });
            availableDrafts.value = Array.isArray(response?.data) ? response.data : [];
            return availableDrafts.value;
        } catch (err) {
            if (!isAbortError(err)) {
                recordDebugLog({
                    kind: 'draft',
                    url: endpoint,
                    status: err instanceof FormHttpError ? err.status : null,
                    durationMs: getNowMs() - startedAt,
                    paths: [],
                    ok: false,
                    errorCount: 1,
                });
            }
            return availableDrafts.value;
        }
    }

    async function saveDraft(label?: string): Promise<DraftRecord | null> {
        const drafts = schema.value.drafts;
        const endpoint = drafts?.endpoint;
        if (!drafts?.enabled || !endpoint) {
            return null;
        }

        savingDraft.value = true;
        const startedAt = isDebugInspectorEnabled() ? getNowMs() : 0;
        const reqStartedAt = getNowMs();
        try {
            const response = await withDraftAbort((signal) =>
                sessionRecovery.withRecovery((activeToken) => {
                    const fetchOpts = {
                        method: 'POST' as const,
                        contextToken: activeToken,
                        signal,
                        onResponse: (res: Response) => {
                            if (!disposed && !signal.aborted) {
                                applyServerTime(
                                    readResponseHeader(res.headers, SERVER_TIME_HEADER),
                                    Math.max(0, getNowMs() - reqStartedAt),
                                );
                            }
                        },
                        onSessionExpires: sessionRecovery.recordSessionExpires,
                        body: {
                            contextToken: activeToken,
                            ...(activeDraftId.value ? { draftId: activeDraftId.value } : {}),
                            ...(label !== undefined ? { label } : {}),
                            lastActiveStep: activeStep.value,
                            values: stripExcludedPaths(values, excludeFromDraftPaths.value),
                            ...(buildDraftMeta() ? { meta: buildDraftMeta() } : {}),
                        },
                    };
                    return botDetection.enabled.value &&
                        botDetection.endpointMode('drafts') === 'clearance'
                        ? botDetection.fetchWithClearance<{
                              draft: DraftRecord;
                              meta?: FormResponseMeta;
                          }>(endpoint, 'drafts', fetchOpts)
                        : formFetch<{ draft: DraftRecord; meta?: FormResponseMeta }>(
                              endpoint,
                              fetchOpts,
                          );
                }),
            );
            recordDebugLog({
                kind: 'draft',
                url: endpoint,
                status: 200,
                durationMs: getNowMs() - startedAt,
                paths: [],
                ok: true,
                errorCount: 0,
            });

            if (isPlainObject(response?.meta)) {
                applyMeta(response.meta);
            }
            const draft = response?.draft ?? null;
            if (draft) {
                activeDraftId.value = draft.id;
                const summary: DraftSummary = {
                    id: draft.id,
                    label: draft.label,
                    version: draft.version,
                    lastActiveStep: draft.lastActiveStep,
                    updatedAt: draft.updatedAt,
                };
                const existingIdx = availableDrafts.value.findIndex((item) => item.id === draft.id);
                if (existingIdx >= 0) {
                    const updated = [...availableDrafts.value];
                    updated[existingIdx] = summary;
                    availableDrafts.value = updated;
                } else {
                    availableDrafts.value = [summary, ...availableDrafts.value];
                }
                emitEvent('draft-saved', { draft });
                crossTabSync.broadcast('draft_saved', {
                    draftId: draft.id,
                    lastActiveStep: draft.lastActiveStep,
                });
            }
            return draft;
        } catch (err) {
            if (!isAbortError(err)) {
                recordDebugLog({
                    kind: 'draft',
                    url: endpoint,
                    status: err instanceof FormHttpError ? err.status : null,
                    durationMs: getNowMs() - startedAt,
                    paths: [],
                    ok: false,
                    errorCount: 1,
                });
            }
            if (err instanceof FormHttpError) {
                if (err.status === 409 && err.code === RESUME_SESSION_SUPERSEDED_CODE) {
                    guestResume.markSuperseded(err.message);
                }
                emitEvent('submit-error', {
                    formId: schema.value.id,
                    errors: errors.value,
                    status: err.status,
                });
            }
            return null;
        } finally {
            savingDraft.value = false;
        }
    }

    async function loadDraft(draftId: string): Promise<DraftRecord | null> {
        const drafts = schema.value.drafts;
        const endpoint = drafts?.endpoint;
        if (!drafts?.enabled || !endpoint) {
            return null;
        }

        const seq = ++loadDraftSeq;
        const draftUrl = `${endpoint}/${encodeURIComponent(draftId)}`;
        const startedAt = isDebugInspectorEnabled() ? getNowMs() : 0;
        const reqStartedAt = getNowMs();
        savingDraft.value = true;
        try {
            const response = await withDraftAbort((signal) =>
                sessionRecovery.withRecovery((activeToken) => {
                    const fetchOpts = {
                        method: 'GET' as const,
                        contextToken: activeToken,
                        signal,
                        onResponse: (res: Response) => {
                            if (!disposed && !signal.aborted) {
                                applyServerTime(
                                    readResponseHeader(res.headers, SERVER_TIME_HEADER),
                                    Math.max(0, getNowMs() - reqStartedAt),
                                );
                            }
                        },
                        onSessionExpires: sessionRecovery.recordSessionExpires,
                    };
                    return botDetection.enabled.value &&
                        botDetection.endpointMode('drafts') === 'clearance'
                        ? botDetection.fetchWithClearance<{
                              draft: DraftRecord;
                              meta?: FormResponseMeta;
                          }>(draftUrl, 'drafts', fetchOpts)
                        : formFetch<{ draft: DraftRecord; meta?: FormResponseMeta }>(
                              draftUrl,
                              fetchOpts,
                          );
                }),
            );
            if (disposed || seq !== loadDraftSeq) {
                return null;
            }
            recordDebugLog({
                kind: 'draft',
                url: draftUrl,
                status: 200,
                durationMs: getNowMs() - startedAt,
                paths: [],
                ok: true,
                errorCount: 0,
            });
            if (isPlainObject(response?.meta)) {
                applyMeta(response.meta);
            }
            const draft = response?.draft ?? null;
            if (draft) {
                activeDraftId.value = draft.id;
                replaceReactiveObject(values, {
                    ...cloneValue(initialSnapshot.value),
                    ...cloneValue(draft.values),
                });
                lastDefaultDeps.clear();
                if (hasReactiveDerivations.value) {
                    runStabilization({ isMount: true, skipClearHidden: true });
                }
                if (draft.lastActiveStep) {
                    activeStep.value = draft.lastActiveStep;
                    stepHistory.value = [draft.lastActiveStep];
                    visitedSteps.value = new Set([draft.lastActiveStep]);
                    earlyEnd.value = null;
                }
                history.clear();
            }
            return draft;
        } catch (err) {
            if (!disposed && seq === loadDraftSeq && !isAbortError(err)) {
                if (
                    err instanceof FormHttpError &&
                    err.status === 409 &&
                    err.code === RESUME_SESSION_SUPERSEDED_CODE
                ) {
                    guestResume.markSuperseded(err.message);
                }
                recordDebugLog({
                    kind: 'draft',
                    url: draftUrl,
                    status: err instanceof FormHttpError ? err.status : null,
                    durationMs: getNowMs() - startedAt,
                    paths: [],
                    ok: false,
                    errorCount: 1,
                });
            }
            return null;
        } finally {
            if (!disposed && seq === loadDraftSeq) {
                savingDraft.value = false;
            }
        }
    }

    async function deleteDraft(draftId: string): Promise<boolean> {
        const drafts = schema.value.drafts;
        const endpoint = drafts?.endpoint;
        if (!drafts?.enabled || !endpoint) {
            return false;
        }

        const draftUrl = `${endpoint}/${encodeURIComponent(draftId)}`;
        const startedAt = isDebugInspectorEnabled() ? getNowMs() : 0;
        try {
            await withDraftAbort((signal) =>
                sessionRecovery.withRecovery((activeToken) =>
                    formFetch<void>(draftUrl, {
                        method: 'DELETE',
                        contextToken: activeToken,
                        signal,
                        body: {
                            contextToken: activeToken,
                        },
                    }),
                ),
            );
            recordDebugLog({
                kind: 'draft',
                url: draftUrl,
                status: 200,
                durationMs: getNowMs() - startedAt,
                paths: [],
                ok: true,
                errorCount: 0,
            });
            availableDrafts.value = availableDrafts.value.filter((item) => item.id !== draftId);
            if (activeDraftId.value === draftId) {
                activeDraftId.value = null;
            }
            return true;
        } catch (err) {
            if (
                err instanceof FormHttpError &&
                err.status === 409 &&
                err.code === RESUME_SESSION_SUPERSEDED_CODE
            ) {
                guestResume.markSuperseded(err.message);
            }
            if (!isAbortError(err)) {
                recordDebugLog({
                    kind: 'draft',
                    url: draftUrl,
                    status: err instanceof FormHttpError ? err.status : null,
                    durationMs: getNowMs() - startedAt,
                    paths: [],
                    ok: false,
                    errorCount: 1,
                });
            }
            return false;
        }
    }

    async function discardDraft(): Promise<void> {
        if (activeDraftId.value) {
            const deleted = await deleteDraft(activeDraftId.value);
            if (!deleted) {
                return;
            }
        }
        await autosave.clear();
        reset();
    }

    async function requestAction(
        action: ActionSchema,
        requestOptions?: { onConfirmed?: () => void },
    ): Promise<void> {
        if (isReadOnlyOrClosedMode.value) {
            return;
        }
        if (
            action.type === 'submit' ||
            (action.type === 'custom' && Boolean(action.url))
        ) {
            if (submitGuard && !submitGuard()) {
                return;
            }
            if (blockIfPendingUploadScans()) {
                return;
            }
        }
        if (action.confirm) {
            if (pendingConfirmAction.value !== null) {
                return;
            }
            pendingConfirmAction.value = action;
            pendingConfirmCallback = requestOptions?.onConfirmed ?? null;
            return;
        }
        requestOptions?.onConfirmed?.();
        await executeAction(action);
    }

    async function confirmPendingAction(): Promise<void> {
        const action = pendingConfirmAction.value;
        if (!action || confirmingPending) {
            return;
        }
        const onConfirmed = pendingConfirmCallback;
        pendingConfirmCallback = null;
        confirmingPending = true;
        try {
            onConfirmed?.();
            await executeAction(action);
        } finally {
            confirmingPending = false;
            if (pendingConfirmAction.value === action) {
                pendingConfirmAction.value = null;
            }
        }
    }

    function cancelPendingAction(): void {
        if (confirmingPending) {
            return;
        }
        pendingConfirmAction.value = null;
        pendingConfirmCallback = null;
    }

    async function executeAction(action: ActionSchema): Promise<void> {
        switch (action.type) {
            case 'submit':
                await submit(action);
                break;
            case 'save_draft':
                await saveDraft();
                break;
            case 'discard_draft':
                await discardDraft();
                break;
            case 'resume_later':
                guestResume.openDialog();
                break;
            case 'reset':
                reset(action.preserveFields);
                break;
            case 'next_step':
                await nextStep();
                break;
            case 'previous_step':
                previousStep();
                break;
            case 'cancel':
                options.onCloseModal?.();
                break;
            case 'custom':
                if (action.url) {
                    await submit(action);
                }
                break;
        }
    }

    // Keep active step & history pointing to visible steps when conditional steps flip visibility
    watch(visibleSteps, (steps) => {
        if (steps.length === 0) {
            activeStep.value = null;
            stepHistory.value = [];
            visitedSteps.value = new Set();
            earlyEnd.value = null;
            return;
        }

        const visibleNames = new Set(steps.map((step) => step.name));
        const pruned = pruneStepHistory(stepHistory.value, visibleNames);
        if (earlyEnd.value !== null && !visibleNames.has(earlyEnd.value.fromStep)) {
            earlyEnd.value = null;
        }

        if (!activeStep.value || !visibleNames.has(activeStep.value)) {
            const fallbackName = pruned[pruned.length - 1] ?? steps[0]?.name ?? null;
            activeStep.value = fallbackName;
            if (fallbackName && !pruned.includes(fallbackName)) {
                pruned.push(fallbackName);
            }
        } else if (pruned.length === 0) {
            pruned.push(activeStep.value);
        }

        if (
            pruned.length !== stepHistory.value.length ||
            pruned.some((name, idx) => stepHistory.value[idx] !== name)
        ) {
            stepHistory.value = pruned;
        }
        visitedSteps.value = new Set(pruned);
    });

    // React to external schema prop replacement (e.g., Inertia re-render with updated token/values)
    watch(
        () => schema.value.contextToken,
        (nextToken) => {
            if (nextToken && nextToken !== contextToken.value) {
                contextToken.value = nextToken;
            }
        },
    );

    watch(
        () => schema.value.reviewComments,
        (next) => {
            reviewCommentsState.value = cloneReviewComments(next);
        },
    );

    watch(
        () => schema.value.reviews,
        () => {
            serverLockedFieldsOverride.value = null;
            serverFlaggedFieldsOverride.value = null;
        },
    );

    watch(
        () => schema.value.id,
        () => {
            sessionRecovery.cancel();
            clearLiveValidationTimers();
            cancelPendingValidations();
            receiptState.value = null;
            spamState.honeypotValue = '';
            spamState.captchaToken = '';
            verificationTokens.value = {};
            botDetectionOverride.value = undefined;
            botDetection.reset();
            reviewCommentsState.value = cloneReviewComments(schema.value.reviewComments);
            serverLockedFieldsOverride.value = null;
            serverFlaggedFieldsOverride.value = null;
            variablesOverride.value = null;
            calculatedValuesRef.value = {};
            syncInitialServerNow();
            guestResume.reset();
            hasSubmittedForm = false;
            stepDropTracked = false;
            resetPartialCapture();
            formMountedAtMs = getNowMs();
            stepEnteredAtMs = formMountedAtMs;
            dismissRemoteTabUpdate();
            if (schema.value.contextToken) {
                contextToken.value = schema.value.contextToken;
            }
            if (!disposed && typeof window !== 'undefined' && !isReadOnlyOrClosedMode.value) {
                telemetry.trackFormViewed();
            }
        },
    );

    watch(
        () => schema.value.validation?.debounceMs ?? DEFAULT_VALIDATION_DEBOUNCE_MS,
        (nextDebounce) => {
            syncPrecogTimeout(nextDebounce, true);
        },
    );

    watch(
        values,
        () => {
            if (!isCascading && !disposed && hasReactiveDerivations.value) {
                runStabilization();
            }
        },
        { deep: true },
    );

    watch(
        () => schema.value.variables,
        () => {
            variablesOverride.value = null;
        },
    );

    watch(
        () => schema.value.engine?.serverNow,
        () => {
            syncInitialServerNow();
        },
    );

    watch(
        () => serverConditions.flags,
        () => {
            if (!disposed) {
                runStabilization();
            }
        },
        { deep: true },
    );

    let lastReportedMismatchKey: string | null = null;
    watch(
        () =>
            schema.value.engine
                ? `${schema.value.id}:${schema.value.engine.version}`
                : null,
        (key) => {
            if (disposed || !key || !engineMismatch.value || !schema.value.engine) {
                return;
            }
            if (lastReportedMismatchKey === key) {
                return;
            }
            lastReportedMismatchKey = key;
            emitEvent('engine-mismatch', {
                formId: schema.value.id,
                expectedVersion: ENGINE_VERSION,
                schemaVersion: schema.value.engine.version,
            });
        },
        { immediate: true },
    );

    watch(
        () => [schema.value.computedVariables, reactiveFeatures.value] as const,
        () => {
            if (disposed) {
                return;
            }
            if (!hasReactiveDerivations.value) {
                if (Object.keys(computedVariablesRef.value).length > 0) {
                    computedVariablesRef.value = {};
                }
                lastDefaultDeps.clear();
                return;
            }
            runStabilization({ isMount: true, skipClearHidden: true });
        },
    );

    function reportStepAbandonment(): void {
        if (
            isReadOnlyOrClosedMode.value ||
            hasSubmittedForm ||
            stepDropTracked ||
            allSteps.value.length === 0 ||
            !activeStep.value
        ) {
            return;
        }
        stepDropTracked = true;
        telemetry.trackStepDropped(activeStep.value);
        telemetry.flush({ keepalive: true });
    }

    const onAbandonmentPageHide = (): void => {
        reportStepAbandonment();
    };

    if (getCurrentInstance()) {
        onMounted(() => {
            if (disposed || typeof window === 'undefined') {
                return;
            }
            formMountedAtMs = getNowMs();
            stepEnteredAtMs = formMountedAtMs;
            if (!isReadOnlyOrClosedMode.value) {
                telemetry.trackFormViewed();
                if (botDetection.enabled.value && schema.value.botDetection?.load === 'eager') {
                    void botDetection.load();
                }
                if (timerController && (schema.value.timers?.startOn ?? 'render') === 'render') {
                    const hasTimerEndpoint = Boolean(
                        schema.value.timers?.baseEndpoint ?? schema.value.timers?.endpoint,
                    );
                    if (hasTimerEndpoint) {
                        const primary = timerController.primaryTimer.value;
                        if (primary?.status === 'pending') {
                            void timerController.start(primary.scope);
                        } else {
                            void timerController.sync();
                        }
                    }
                }
            }
            window.addEventListener('pagehide', onAbandonmentPageHide);
        });
        onBeforeUnmount(() => {
            if (typeof window !== 'undefined') {
                window.removeEventListener('pagehide', onAbandonmentPageHide);
            }
            reportStepAbandonment();
        });
    }

    if (getCurrentScope()) {
        onScopeDispose(() => {
            if (typeof window !== 'undefined') {
                window.removeEventListener('pagehide', onAbandonmentPageHide);
            }
            reportStepAbandonment();
            disposed = true;
            submitInterceptors.clear();
            for (const ctrl of Object.values(capacityControllers)) {
                ctrl.dispose();
            }
            quizController?.dispose();
            timerController?.dispose();
            wave4eScope.stop();
            botDetection.dispose();
            sessionRecovery.dispose();
            partialCapture.stop();
            partialCaptureScope.stop();
            validationCoalescer.dispose();
            cancelPendingValidations();
            for (const settleSubmit of pendingSubmitSettles) {
                settleSubmit();
            }
            pendingSubmitSettles.clear();
            for (const controller of pendingDraftAborts) {
                controller.abort();
            }
            pendingDraftAborts.clear();
            for (const controller of pendingSubmitAborts) {
                controller.abort();
            }
            pendingSubmitAborts.clear();
            for (const controller of pendingReviewAborts) {
                controller.abort();
            }
            pendingReviewAborts.clear();
            pendingConfirmAction.value = null;
            pendingConfirmCallback = null;
        });
    }

    return {
        schema,
        contextToken: readonly(contextToken),
        values,
        initialValues: readonly(initialSnapshot),
        isDirty,
        dirtyFields,
        errors,
        hasErrors,
        warnings: computed<Record<string, string[]>>(() => warningsState.value),
        requiredWarnings: computed<readonly string[]>(() => requiredWarningsState.value),
        positiveFeedback: computed<Record<string, string>>(() => positiveFeedbackState.value),
        infoFeedback: computed<Record<string, string>>(() => infoFeedbackState.value),
        actionableErrors: computed<Record<string, ActionableErrorPayload[]>>(
            () => actionableErrorsState.value,
        ),
        acknowledgedWarnings: readonly(acknowledgedWarningsSet),
        hasWarnings,
        hasUnacknowledgedRequiredWarnings,
        warningsRequireAcknowledgement: readonly(warningsRequireAcknowledgementState),
        warningFocusSeq: readonly(warningFocusSeq),
        computedVariables,
        touched: readonly(touchedSet),
        touchedByUser: readonly(touchedByUserSet),
        submitting: readonly(submitting),
        validating,
        savingDraft: readonly(savingDraft),
        formState,
        activeStep: readonly(activeStep),
        stepHistory: readonly(stepHistory) as Readonly<Ref<readonly string[]>>,
        earlyEnd: readonly(earlyEnd),
        clearEarlyEnd,
        revealRequest: readonly(revealRequest),
        requestRevealPath,
        setPayloadTransform,
        setSubmitGuard,
        registerSubmitInterceptor,
        getBotClearance,
        conditions: {
            evaluate: conditions.evaluate,
            clockVersion: conditions.clockVersion,
        },
        capacity: capacityControllers,
        getFieldCapacity,
        quiz: quizController,
        timer: timerController,
        visibleSteps,
        stepStates,
        currentStepIndex,
        availableDrafts: readonly(availableDrafts),
        activeDraftId: readonly(activeDraftId),
        pendingConfirmAction: computed(() => pendingConfirmAction.value),
        autosave,
        receipt: computed<FormReceiptPayload | null>(() => receiptState.value),
        clearReceipt,
        history,
        remoteTabUpdate: computed<CrossTabMessage | null>(() => remoteTabUpdate.value),
        applyRemoteTabUpdate,
        dismissRemoteTabUpdate,
        emitEvent,
        getValue,
        setValue,
        getErrors,
        getCompositeErrors,
        getErrorCountForPath,
        setErrors,
        setSingleError,
        clearErrors,
        getWarnings,
        getPositiveFeedback,
        getInfoFeedback,
        getActionableErrors,
        acknowledgeWarnings,
        clearWarningAcknowledgements,
        clearFeedback,
        markTouched,
        isTouched,
        isTouchedByUser,
        markTouchedByUser,
        clearTouchedByUser,
        resetFieldToDefault,
        interpolate,
        isFieldDirty,
        isContainerDirty,
        getFieldState,
        getContainerState,
        handleFieldBlur,
        validateFields,
        submit,
        reset,
        goToStep,
        nextStep,
        previousStep,
        saveDraft,
        loadDraft,
        deleteDraft,
        discardDraft,
        refreshDrafts,
        requestAction,
        confirmPendingAction,
        cancelPendingAction,
        executeAction,
        bypassDirtyGuard: dirtyGuard.bypass,
        snapshotValues: () => cloneValue(values) as DeepReadonly<Record<string, unknown>>,
        debugLog: computed<readonly FormDebugLogEntry[]>(() => debugLogEntries.value),
        clearDebugLog,
        spamState: readonly(spamState),
        setHoneypotValue,
        setCaptchaToken,
        getSpamPayload,
        telemetry,
        availability,
        reviews: reviewsConfig,
        reviewComments: readonly(reviewCommentsState) as Readonly<
            Ref<Record<string, ReviewCommentItem[]>>
        >,
        lockedFields,
        flaggedFields,
        softLockedFields,
        presence,
        getFieldReviews,
        isFieldLocked,
        isFieldFlagged,
        submitReviewComment,
        updateReviewStatus,
        announceEditing: presence.announceEditing,
        botDetection,
        sessionRecovery,
        verificationTokens: readonly(verificationTokens),
        setVerificationToken,
        access: computed<FormAccessSchema | null>(() => schema.value.access ?? null),
        isFieldMasked: (fieldPath: string) => Boolean(fieldIndexMap.value.get(fieldPath)?.masked),
        engineVersion: ENGINE_VERSION,
        engineMismatch,
        serverClockSkewMs,
        variables,
        serverConditions,
        calculatedValues: readonly(calculatedValuesRef) as Readonly<
            Ref<Record<string, unknown>>
        >,
        guestResume,
        applyMeta,
        applyServerTime,
        evaluationContext: (rowScope = null) => buildEvaluationContext(rowScope),
        lastEditableFieldPath,
    };
}
