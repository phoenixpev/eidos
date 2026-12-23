import type { ComputedRef, DeepReadonly, Ref } from 'vue';
import type { UseBotDetection } from '../composables/useBotDetection';
import type { UseCapacityReturn } from '../composables/useCapacity';
import type { UseFormTimerReturn } from '../composables/useFormTimer';
import type { UseGuestResumeReturn } from '../composables/useGuestResume';
import type { UseQuizReturn } from '../composables/useQuiz';
import type { ServerConditionDebugEntry } from '../composables/useServerConditions';
import type { UseSessionRecoveryReturn } from '../composables/useSessionRecovery';
import type { BotEndpoint } from './bot-detection';
import type { ConditionAstV2, EvaluationContext, SchemaVariables } from './engine';
import type { FormBuilderEvents } from './events';
import type {
    ActionableErrorPayload,
    ActionSchema,
    ConditionAst,
    ContainerSchema,
    DraftRecord,
    DraftSummary,
    FieldSchema,
    FormAccessSchema,
    FormAvailabilityState,
    FormReceiptPayload,
    FormResponseMeta,
    FormReviewsConfig,
    FormSchema,
    OptionItem,
    PendingAutosaveRestore,
    RemoteOptionsMeta,
    ReviewCommentItem,
    ReviewCommentStatus,
} from './schema';

export type FormState = 'idle' | 'submitting' | 'invalid' | 'saving';

export type FormDebugLogKind =
    | 'precognition'
    | 'options'
    | 'lookup'
    | 'draft'
    | 'autosave'
    | 'submit'
    | 'autofill';

export interface FormDebugLogEntry {
    id: number;
    timestamp: string;
    kind: FormDebugLogKind;
    url: string;
    status: number | null;
    durationMs: number;
    paths: string[];
    ok: boolean;
    errorCount: number;
}

export type FieldValueSource = 'user' | 'formula' | 'default' | 'lookup' | 'system';

export type FormSubmitMode = 'inertia' | 'json';

export interface SetValueOptions {
    source?: FieldValueSource;
}

export interface LookupResponsePayload {
    found: boolean;
    values: Record<string, unknown>;
    message: string | null;
    meta: Record<string, unknown>;
}

export type AutosaveStatusState = 'idle' | 'saving' | 'saved' | 'offline' | 'error';

export type StepStatus = 'active' | 'complete' | 'incomplete' | 'has-errors' | 'skipped';

export interface StepEarlyEndState {
    fromStep: string;
    outcome: string | null;
    message: string | null;
    submitAction: string | null;
}

export type BulkFieldMode = 'unchanged' | 'set' | 'clear';

export interface ActiveFilterChip {
    id: string;
    path: string;
    label: string;
    displayValue: string;
    itemValue?: unknown;
}

export interface RevealPathRequest {
    path: string;
    seq: number;
}

export type FormPayloadTransformer = (
    snapshot: Record<string, unknown>,
) => Record<string, unknown>;

export type FormSubmitInterceptor = (ctx?: unknown) => Promise<void | 'abort'>;

export interface FormConditionsEvaluator {
    evaluate: (
        condition: ConditionAst | ConditionAstV2 | null | undefined,
        defaultWhenNull?: boolean,
        rowScope?: RepeaterRowScope | null,
    ) => boolean;
    clockVersion?: Readonly<Ref<number>>;
}

export interface StepRuntimeState {
    name: string;
    label: string;
    index: number;
    visible: boolean;
    status: StepStatus;
    errorCount: number;
    skippable: boolean;
    optional: boolean;
}

export interface RepeaterRowScope {
    path: string;
    index: number;
    row: Record<string, unknown>;
    parent: RepeaterRowScope | null;
}

export interface AutosaveStoredEntry {
    savedAt: string;
    version: number;
    lastActiveStep: string | null;
    clientTabId?: string;
    values: Record<string, unknown>;
    meta?: Record<string, unknown>;
}

export interface AutosaveSaveResult {
    savedAt: string;
    version: number;
}

export interface AutosaveDriverContext {
    formId: string;
    version: number;
    endpoint: string | null;
    contextToken: string;
    ttlHours: number;
    clientTabId: string;
    storageScope?: string | null;
    subjectKey?: string | null;
    botClearance?: string | null;
    signal?: AbortSignal;
}

export type CrossTabEventType = 'autosave_updated' | 'draft_saved' | 'form_submitted';

export interface CrossTabMessage {
    v: 1;
    type: CrossTabEventType;
    tabId: string;
    formId: string;
    timestamp: string;
    lastActiveStep?: string | null;
    draftId?: string | null;
    values?: Record<string, unknown> | null;
}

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
    runBatched?: (mutation: () => void) => void;
}

export interface ServerConditionsRuntime {
    flags: Readonly<Record<string, boolean>>;
    pendingKeys: ComputedRef<string[]>;
    cacheSize: ComputedRef<number>;
    debugEntries: ComputedRef<ServerConditionDebugEntry[]>;
    getValue: (key: string, scope?: string | null) => boolean;
    isPending: (key: string, scope?: string | null) => boolean;
    flush: () => Promise<void>;
    applyServerFlags: (nextFlags: Record<string, boolean>) => void;
    clearCache: () => void;
    dispose: () => void;
}

export interface AutosaveDriver {
    save(entry: AutosaveStoredEntry, ctx: AutosaveDriverContext): Promise<AutosaveSaveResult | null>;
    load(ctx: AutosaveDriverContext): Promise<AutosaveStoredEntry | null>;
    clear(ctx: AutosaveDriverContext): Promise<void>;
}

export interface RemoteOptionsResponse {
    data: OptionItem[];
    selected?: OptionItem[];
    meta: RemoteOptionsMeta;
}

export interface FieldEffectiveState {
    visible: boolean;
    disabled: boolean;
    readonly: boolean;
    required: boolean;
    fetchAllowed: boolean;
    label: string;
    placeholder: string | null;
    hint: string | null;
    tooltip: string | null;
    prefix: string | null;
    suffix: string | null;
    icon: string | null;
    options: OptionItem[];
    wrapperClass: string | null;
    inputClass: string | null;
}

export interface ContainerEffectiveState {
    visible: boolean;
    disabled: boolean;
    readonly: boolean;
    errorCount: number;
    compositeErrors: string[];
    isDirty: boolean;
}

export type FormBuilderEventEmitter = <K extends keyof FormBuilderEvents>(
    event: K,
    ...args: FormBuilderEvents[K]
) => void;

export interface AutosaveController {
    status: Readonly<Ref<AutosaveStatusState>>;
    savedAt: Readonly<Ref<string | null>>;
    error: Readonly<Ref<string | null>>;
    pendingRestore: Readonly<Ref<PendingAutosaveRestore | null>>;
    scheduleSave: () => void;
    saveNow: () => Promise<void>;
    restore: () => void;
    discard: () => Promise<void>;
    clear: () => Promise<void>;
    cancelPending: () => void;
}

export interface FormSpamState {
    honeypotValue: string;
    captchaToken: string;
}

export type TelemetryEventType =
    | 'form_viewed'
    | 'step_completed'
    | 'step_dropped'
    | 'validation_failed'
    | 'form_submitted';

export interface TelemetryEventPayload {
    event_type: TelemetryEventType;
    step_name?: string;
    field_path?: string;
    rule_name?: string;
    duration_ms?: number;
}

export interface FormTelemetryController {
    trackFormViewed: () => void;
    trackStepCompleted: (stepName: string, durationMs?: number) => void;
    trackStepDropped: (stepName: string) => void;
    trackValidationFailed: (fieldPath: string, ruleName?: string) => void;
    trackFormSubmitted: (durationMs?: number) => void;
    flush?: (options?: { keepalive?: boolean }) => void;
}

export interface PresencePeer {
    id: string | number;
    name: string;
    avatar?: string | null;
}

export interface PresenceEditor {
    userId: string;
    userName: string;
    fieldPath: string;
    expiresAt: number;
}

export interface FormPresenceController {
    peers: Readonly<Ref<readonly PresencePeer[]>>;
    connected: Readonly<Ref<boolean>>;
    activeEditorsByField: ComputedRef<Record<string, PresenceEditor>>;
    isFieldSoftLocked: (fieldPath: string) => boolean;
    announceEditing: (fieldPath: string | null) => void;
    leave: () => void;
}

export interface FormBuilderRuntime {
    schema: Readonly<Ref<FormSchema>>;
    contextToken: Readonly<Ref<string>>;
    values: Record<string, unknown>;
    initialValues: Readonly<Ref<Record<string, unknown>>>;
    isDirty: ComputedRef<boolean>;
    dirtyFields: ComputedRef<string[]>;
    errors: ComputedRef<Record<string, string[]>>;
    hasErrors: ComputedRef<boolean>;
    warnings: Readonly<Ref<Record<string, string[]>>>;
    requiredWarnings: Readonly<Ref<readonly string[]>>;
    positiveFeedback: Readonly<Ref<Record<string, string>>>;
    infoFeedback: Readonly<Ref<Record<string, string>>>;
    actionableErrors: Readonly<Ref<Record<string, ActionableErrorPayload[]>>>;
    acknowledgedWarnings: Readonly<Ref<ReadonlySet<string>>>;
    hasWarnings: ComputedRef<boolean>;
    hasUnacknowledgedRequiredWarnings: ComputedRef<boolean>;
    warningsRequireAcknowledgement: Readonly<Ref<boolean>>;
    warningFocusSeq: Readonly<Ref<number>>;
    computedVariables: ComputedRef<Record<string, unknown>>;
    touched: Readonly<Ref<ReadonlySet<string>>>;
    touchedByUser: Readonly<Ref<ReadonlySet<string>>>;
    submitting: Readonly<Ref<boolean>>;
    validating: Readonly<Ref<boolean>>;
    savingDraft: Readonly<Ref<boolean>>;
    formState: ComputedRef<FormState>;
    activeStep: Readonly<Ref<string | null>>;
    stepHistory: Readonly<Ref<readonly string[]>>;
    earlyEnd: Readonly<Ref<StepEarlyEndState | null>>;
    clearEarlyEnd: () => void;
    revealRequest: Readonly<Ref<RevealPathRequest | null>>;
    requestRevealPath: (path: string) => void;
    setPayloadTransform: (transformer: FormPayloadTransformer | null) => void;
    setSubmitGuard: (guard: (() => boolean) | null) => void;
    registerSubmitInterceptor?: (key: string, fn: FormSubmitInterceptor) => () => void;
    getBotClearance?: (endpoint: BotEndpoint) => Promise<string | null>;
    conditions?: FormConditionsEvaluator;
    capacity?: Record<string, UseCapacityReturn>;
    getFieldCapacity?: (path: string) => UseCapacityReturn | null;
    quiz?: UseQuizReturn | null;
    timer?: UseFormTimerReturn | null;
    visibleSteps: ComputedRef<StepRuntimeState[]>;
    stepStates: ComputedRef<StepRuntimeState[]>;
    currentStepIndex: ComputedRef<number>;
    availableDrafts: Readonly<Ref<readonly DraftSummary[]>>;
    activeDraftId: Readonly<Ref<string | null>>;
    pendingConfirmAction: Readonly<Ref<ActionSchema | null>>;
    autosave: AutosaveController;
    receipt: Readonly<Ref<FormReceiptPayload | null>>;
    clearReceipt: () => void;
    history: FormHistoryController;
    remoteTabUpdate: Readonly<Ref<CrossTabMessage | null>>;
    applyRemoteTabUpdate: () => void;
    dismissRemoteTabUpdate: () => void;
    emitEvent: FormBuilderEventEmitter;
    getValue: (path: string) => unknown;
    setValue: (
        path: string,
        value: unknown,
        field?: FieldSchema,
        options?: SetValueOptions,
    ) => void;
    getErrors: (path: string) => string[];
    getCompositeErrors: (path: string) => string[];
    getErrorCountForPath: (path: string) => number;
    setErrors: (errors: Record<string, string | string[]>) => void;
    setSingleError: (path: string, message: string | string[]) => void;
    clearErrors: (...paths: string[]) => void;
    getWarnings: (path: string) => string[];
    getPositiveFeedback: (path: string) => string | null;
    getInfoFeedback: (path: string) => string | null;
    getActionableErrors: (path: string) => ActionableErrorPayload[];
    acknowledgeWarnings: (tokens?: string[]) => void;
    clearWarningAcknowledgements: (paths?: string[]) => void;
    clearFeedback: (...paths: string[]) => void;
    markTouched: (path: string) => void;
    isTouched: (path: string) => boolean;
    isTouchedByUser: (path: string) => boolean;
    markTouchedByUser: (path: string) => void;
    clearTouchedByUser: (path: string) => void;
    resetFieldToDefault: (
        path: string,
        field?: FieldSchema,
        rowScope?: RepeaterRowScope | null,
    ) => void;
    interpolate: (
        template: string | null | undefined,
        rowScope?: RepeaterRowScope | null,
    ) => string;
    isFieldDirty: (path: string) => boolean;
    isContainerDirty: (container: ContainerSchema) => boolean;
    getFieldState: (
        field: FieldSchema,
        rowScope?: RepeaterRowScope | null,
        parentVisible?: boolean,
        parentDisabled?: boolean,
        parentReadonly?: boolean,
    ) => FieldEffectiveState;
    getContainerState: (
        container: ContainerSchema,
        rowScope?: RepeaterRowScope | null,
        parentVisible?: boolean,
        parentDisabled?: boolean,
        parentReadonly?: boolean,
    ) => ContainerEffectiveState;
    handleFieldBlur: (path: string, field?: FieldSchema) => void;
    validateFields: (paths?: string[]) => Promise<boolean>;
    submit: (action?: ActionSchema | null) => Promise<void>;
    reset: (preserveFields?: string[]) => void;
    goToStep: (stepName: string, options?: { skipValidation?: boolean }) => Promise<boolean>;
    nextStep: () => Promise<boolean>;
    previousStep: () => void;
    saveDraft: (label?: string) => Promise<DraftRecord | null>;
    loadDraft: (draftId: string) => Promise<DraftRecord | null>;
    deleteDraft: (draftId: string) => Promise<boolean>;
    discardDraft: () => Promise<void>;
    refreshDrafts: () => Promise<readonly DraftSummary[]>;
    requestAction: (action: ActionSchema, options?: { onConfirmed?: () => void }) => Promise<void>;
    confirmPendingAction: () => Promise<void>;
    cancelPendingAction: () => void;
    executeAction: (action: ActionSchema) => Promise<void>;
    bypassDirtyGuard: () => void;
    snapshotValues: () => DeepReadonly<Record<string, unknown>>;
    debugLog?: Readonly<Ref<readonly FormDebugLogEntry[]>>;
    clearDebugLog?: () => void;
    spamState?: Readonly<FormSpamState>;
    setHoneypotValue?: (value: string) => void;
    setCaptchaToken?: (token: string) => void;
    getSpamPayload?: () => Record<string, string>;
    telemetry?: FormTelemetryController;
    availability?: ComputedRef<FormAvailabilityState | null>;
    reviews?: ComputedRef<FormReviewsConfig | null>;
    reviewComments?: Readonly<Ref<Record<string, ReviewCommentItem[]>>>;
    lockedFields?: ComputedRef<readonly string[]>;
    flaggedFields?: ComputedRef<readonly string[]>;
    softLockedFields?: ComputedRef<readonly string[]>;
    presence?: FormPresenceController;
    getFieldReviews?: (fieldPath: string) => ReviewCommentItem[];
    isFieldLocked?: (fieldPath: string) => boolean;
    isFieldFlagged?: (fieldPath: string) => boolean;
    submitReviewComment?: (
        fieldPath: string,
        body: string,
        status?: ReviewCommentStatus,
    ) => Promise<ReviewCommentItem | null>;
    updateReviewStatus?: (
        commentId: string,
        status: ReviewCommentStatus,
    ) => Promise<ReviewCommentItem | null>;
    announceEditing?: (fieldPath: string | null) => void;
    botDetection?: UseBotDetection;
    sessionRecovery?: UseSessionRecoveryReturn;
    verificationTokens?: Readonly<Ref<Record<string, string>>>;
    setVerificationToken?: (fieldPath: string, token: string | null) => void;
    access?: ComputedRef<FormAccessSchema | null>;
    isFieldMasked?: (fieldPath: string) => boolean;
    engineVersion?: number;
    engineMismatch?: Readonly<Ref<boolean>>;
    serverClockSkewMs?: Readonly<Ref<number>>;
    variables?: ComputedRef<SchemaVariables>;
    serverConditions?: ServerConditionsRuntime;
    calculatedValues?: Readonly<Ref<Record<string, unknown>>>;
    guestResume?: UseGuestResumeReturn;
    applyMeta?: (meta: FormResponseMeta | null | undefined) => void;
    applyServerTime?: (rawHeader: string | null | undefined, rttMs?: number) => void;
    evaluationContext?: (rowScope?: RepeaterRowScope | null) => EvaluationContext;
    lastEditableFieldPath?: ComputedRef<string | null>;
}
