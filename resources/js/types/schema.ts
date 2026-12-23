import type {
    FieldDuplicateCheckSchema,
    FieldModerationSchema,
    FieldVerificationSchema,
    FormAccessSchema,
    FormSessionSchema,
    WarningActionMap,
} from './access-and-safety';
import type { FieldAiSchema } from './ai';
import type { BotDetectionSchema } from './bot-detection';
import type {
    CapacityFieldSpec,
    ChoiceOptionValue,
    ChoiceOtherSpec,
    OptionCapacity,
    ReportingMeta,
} from './choice';
import type {
    DisplayFormat,
    EngineSchema,
    LookupTableSpec,
    NativeConstraints,
    RepeaterCountFrom,
    SchemaVariables,
    ServerConditionSpec,
} from './engine';
import type {
    AddressSearchConfig,
    CodeEditorConfig,
    LocationConfig,
    MorphToSelectConfig,
    PaymentConfig,
    RecurrenceConfig,
    TreeSelectConfig,
    UnitNumberConfig,
} from './fields-additional';
import type { MaskedFieldSchema } from './privacy';
import type { OfflineSchemaConfig } from './offline';
import type {
    QuizFormSpec,
    QuizQuestionSpec,
    QuizResult,
    QuizResultView,
} from './quiz';
import type { GuestResumeConfig, ReceiptEmailMeta } from './resume';
import type { TimerFormSpec, TimerOnExpire } from './timer';
import type {
    AnalyticsConfig,
    DownstreamWarningConfig,
    ExperimentExposure,
    FieldDownstreamWarningConfig,
    FilterPresetsConfig,
    FormBrandingSchema,
    FormConflictsConfig,
    FormPrintConfig,
    I18nSchema,
    TaskListSchema,
} from './ux';
import type {
    FileFieldScanSchema,
    TempUploadStatusResponse,
    TempUploadWireStatus,
    UploadItemState,
    UploadScanState,
    UploadScanStatusValue,
} from '../composables/useUploadStatus';

export * from './bot-detection';
export * from './access-and-safety';
export * from './privacy';

export type {
    FileFieldScanSchema,
    TempUploadStatusResponse,
    TempUploadWireStatus,
    UploadItemState,
    UploadScanState,
    UploadScanStatusValue,
};

export type FormMode =
    | 'single_page'
    | 'multi_step'
    | 'task_list'
    | 'modal'
    | 'slide_over'
    | 'view'
    | 'comparison'
    | 'freeform'
    | 'filter'
    | 'bulk_edit'
    | 'conversational';

export type FormLayoutType = 'standard' | 'split_preview';

export type SplitPreviewRatio = '40/60' | '50/50' | '60/40' | '65/35';

export type SplitPreviewPosition = 'left' | 'right';

export type CollapseBreakpoint = 'sm' | 'md' | 'lg' | 'xl';

export type ValidationMode =
    | 'on_submit'
    | 'per_step'
    | 'per_field'
    | 'on_blur'
    | 'blur_then_live';

export type SoftValidationMode = 'informational' | 'require_acknowledgement';

export type ActionableErrorMethod = 'get' | 'post';

export interface ActionableErrorAction {
    label: string;
    url?: string | null;
    method?: ActionableErrorMethod;
    event?: string | null;
    external?: boolean;
}

export interface ActionableErrorPayload {
    message: string;
    code?: string;
    action?: ActionableErrorAction | null;
}

export interface PrecognitionFeedbackPayload {
    warnings: Record<string, string[]>;
    requiredWarnings: string[];
    positive: Record<string, string>;
    info: Record<string, string>;
    actionableErrors: Record<string, ActionableErrorPayload[]>;
    warningsRequireAcknowledgement: boolean;
    truncated: boolean;
}

export type ClearWhenHidden = 'on_hidden' | 'on_hidden_container' | 'on_submit' | 'never';

export type DependencyBehavior = 'clear_and_refetch' | 'keep_valid_only' | 'refetch_only';

export type OptionTemplate =
    | 'simple'
    | 'with_description'
    | 'avatar_with_subtitle'
    | 'badge_row';

export type ConditionOperator =
    | 'equals'
    | 'not_equals'
    | 'in'
    | 'not_in'
    | 'gt'
    | 'gte'
    | 'lt'
    | 'lte'
    | 'filled'
    | 'empty'
    | 'is_true'
    | 'is_false'
    | 'contains'
    | 'not_contains'
    | 'starts_with'
    | 'ends_with'
    | 'regex';

export type ThemePreset = 'default' | 'minimal' | 'bordered';

export type Density = 'compact' | 'comfortable' | 'spacious';

export type LabelPosition = 'top' | 'left' | 'hidden';

export type ErrorDisplayStrategy = 'first' | 'all';

export type ErrorPlacement = 'inline' | 'tooltip' | 'summary_only';

export type ActionPosition = 'header' | 'footer' | 'footer_sticky' | 'both' | 'custom';

export type ActionAlign = 'start' | 'center' | 'end' | 'between';

export type PostSubmitBehavior =
    | 'redirect'
    | 'stay_and_rehydrate'
    | 'reset_and_stay'
    | 'close_and_refresh_parent'
    | 'show_receipt'
    | 'show_quiz_result';

export type WizardNavigation = 'linear' | 'free';

export type ActionType =
    | 'submit'
    | 'save_draft'
    | 'discard_draft'
    | 'resume_later'
    | 'cancel'
    | 'reset'
    | 'next_step'
    | 'previous_step'
    | 'custom';

export type NativeConstraintMode = 'hints' | 'browser' | 'off';

export type ActionVariant =
    | 'primary'
    | 'secondary'
    | 'outline'
    | 'ghost'
    | 'destructive'
    | 'link';

export type ModalSize = 'sm' | 'md' | 'lg' | 'xl' | '2xl' | 'full';

export type SlideOverSide = 'left' | 'right';

export type BreakpointKey = 'default' | 'sm' | 'md' | 'lg' | 'xl';

export type ResponsiveSpan = Partial<Record<BreakpointKey, number>>;

export type HttpMethod =
    | 'GET'
    | 'POST'
    | 'PUT'
    | 'PATCH'
    | 'DELETE'
    | 'get'
    | 'post'
    | 'put'
    | 'patch'
    | 'delete';

export type AutosaveDriverType =
    | 'local_storage'
    | 'session_storage'
    | 'indexed_db'
    | 'database'
    | 'cache'
    | 'null';

export interface ConditionLeaf {
    op: ConditionOperator;
    field: string;
    value?: unknown;
}

export interface ConditionAnd {
    and: ConditionAst[];
}

export interface ConditionOr {
    or: ConditionAst[];
}

export interface ConditionNot {
    not: ConditionAst;
}

export type ConditionAst = ConditionLeaf | ConditionAnd | ConditionOr | ConditionNot;

export interface FieldOverrideAttributes {
    label?: string;
    placeholder?: string | null;
    hint?: string | null;
    tooltip?: string | null;
    prefix?: string | null;
    suffix?: string | null;
    icon?: string | null;
    required?: boolean;
    disabled?: boolean;
    readonly?: boolean;
    options?: OptionItem[];
    wrapperClass?: string | null;
    inputClass?: string | null;
}

export interface ConditionOverride {
    when: ConditionAst;
    attributes: FieldOverrideAttributes;
}

export interface FieldConditions {
    visible: ConditionAst | null;
    disabled: ConditionAst | null;
    readonly: ConditionAst | null;
    required: ConditionAst | null;
    fetch: ConditionAst | null;
}

export interface ContainerConditions {
    visible: ConditionAst | null;
    disabled: ConditionAst | null;
    readonly: ConditionAst | null;
}

export interface DisplayConditions {
    visible: ConditionAst | null;
}

export interface ActionConditions {
    visible: ConditionAst | null;
    disabled: ConditionAst | null;
}

export interface OptionItem {
    value: string | number;
    label: string;
    description?: string;
    group?: string;
    icon?: string | null;
    color?: string | null;
    disabled?: boolean;
    exclusive?: boolean;
    capacity?: OptionCapacity | null;
    isOther?: boolean;
    pinned?: boolean;
    meta?: Record<string, unknown>;
}

export interface AllowOtherConfig {
    sentinel?: string;
    label?: string;
    placeholder?: string;
}

export interface OtherOptionValue {
    value: string;
    other: string;
}

export interface RemoteOptionsMeta {
    current_page: number;
    per_page: number;
    has_more: boolean;
    total: number | null;
}

export interface RemoteOptionsConfig {
    endpoint: string;
    dependsOn: string[];
    dependencyBehavior: DependencyBehavior;
    searchable: boolean;
    minChars: number;
    debounceMs: number;
    paginated: boolean;
    perPage: number;
    optionTemplate: OptionTemplate;
    waitingPlaceholder: string | null;
    hydratedSelected: OptionItem[];
}

export interface UploadedFilePayload {
    token: string;
    name: string;
    size: number;
    mime: string;
    width?: number | null;
    height?: number | null;
    previewUrl?: string | null;
    status?: TempUploadWireStatus;
    scan?: UploadScanState | null;
    meta?: {
        width?: number | null;
        height?: number | null;
        sha256?: string | null;
        duration_seconds?: number | null;
    } | null;
}

export interface FileUploadFieldProps {
    multiple?: boolean;
    accept?: string | string[];
    maxFiles?: number | null;
    maxSizeBytes?: number | null;
    maxFileSize?: number | null;
    maxSizeKb?: number | null;
    maxSize?: number | null;
    uploadEndpoint?: string | null;
    endpoint?: string | null;
    uploadFieldPath?: string | null;
    scanning?: FileFieldScanSchema;
    [key: string]: unknown;
}

export interface FormImageCropProps {
    aspectRatio?: number | null;
    aspectRatioLabel?: string | null;
    aspectRatioTolerance?: number;
    cropper?: boolean;
}

export interface ImageUploadFieldProps extends FileUploadFieldProps, FormImageCropProps {
    avatarMode?: boolean;
    minDimensions?: { width?: number | null; height?: number | null } | null;
}

export interface DateRangeValue {
    start: string;
    end: string;
}

export interface ErrorDisplayConfig {
    strategy: ErrorDisplayStrategy;
    placement: ErrorPlacement;
}

export type FormulaBinaryOp =
    | '+'
    | '-'
    | '*'
    | '/'
    | '%'
    | '=='
    | '!='
    | '<'
    | '<='
    | '>'
    | '>='
    | '&&'
    | '||';

export type FormulaUnaryOp = '-' | '+' | '!';

export type FormulaAst =
    | { type: 'literal'; value: number | string | boolean | null }
    | { type: 'ref'; path: string }
    | { type: 'var'; name: string }
    | { type: 'unary'; op: FormulaUnaryOp; arg: FormulaAst }
    | { type: 'binary'; op: FormulaBinaryOp; left: FormulaAst; right: FormulaAst }
    | { type: 'call'; fn: string; args: FormulaAst[] };

export interface FormulaDependencies {
    fields: string[];
    variables: string[];
}

export interface ComputedVariableSchema {
    name: string;
    expression: string;
    ast: FormulaAst;
    dependencies: FormulaDependencies;
}

export interface FieldFormulaConfig {
    expression: string;
    ast: FormulaAst;
    dependencies: FormulaDependencies;
}

export type FieldDefaultFromConfig =
    | {
          kind: 'field';
          source: string;
          map: Record<string, unknown> | null;
          fallback: unknown;
          showResetAction: boolean;
      }
    | {
          kind: 'formula';
          expression: string;
          ast: FormulaAst;
          dependencies: FormulaDependencies;
          showResetAction: boolean;
      };

export type LookupTrigger = 'action_button' | 'on_blur' | 'debounced_change';

export interface FieldLookupConfig {
    endpoint: string;
    trigger: LookupTrigger;
    buttonLabel: string;
    mapsTo: string[];
    dependsOn: string[];
    overwriteDirty: boolean;
    debounceMs: number;
    minChars: number;
}

export interface CreateOptionFormConfig {
    formId: string;
    endpoint: string;
    schemaToken: string;
    buttonLabel: string;
    modalTitle: string;
    prefillField: string | null;
    modalSize: ModalSize;
    modalMode: 'modal' | 'slide_over';
}

export interface FieldSchema {
    nodeType: 'field';
    component: string;
    name: string;
    path: string;
    label: string;
    placeholder: string | null;
    hint: string | null;
    tooltip: string | null;
    prefix: string | null;
    suffix: string | null;
    icon: string | null;
    copyable: boolean;
    columnSpan: ResponsiveSpan | null;
    columnStart: ResponsiveSpan | null;
    labelPosition: LabelPosition | null;
    wrapperClass: string | null;
    inputClass: string | null;
    default: unknown;
    required: boolean;
    disabled: boolean;
    readonly: boolean;
    clearWhenHidden: ClearWhenHidden | null;
    validateOn: ValidationMode | null;
    validationDebounceMs: number | null;
    softValidationMode?: SoftValidationMode | null;
    errorDisplay: ErrorDisplayConfig | null;
    inputMask: string | null;
    unmaskOnSubmit: boolean;
    deprecated: string | null;
    excludeFromAutosave?: boolean;
    excludeFromDrafts?: boolean;
    conditions: FieldConditions;
    overrides: ConditionOverride[];
    props: Record<string, unknown>;
    options: OptionItem[];
    remote: RemoteOptionsConfig | null;
    formula?: FieldFormulaConfig | string | null;
    defaultFrom?: FieldDefaultFromConfig | null;
    lookup?: FieldLookupConfig | null;
    createOptionForm?: CreateOptionFormConfig | null;
    verification?: FieldVerificationSchema | null;
    masked?: MaskedFieldSchema | null;
    moderation?: FieldModerationSchema | null;
    duplicateCheck?: FieldDuplicateCheckSchema | null;
    native?: NativeConstraints | null;
    format?: DisplayFormat;
    dependsOn?: string[];
    emptyDisplay?: string;
    announce?: 'polite' | 'off';
    serverOnly?: boolean;
    // E09 choice / capacity / reporting / quiz additions
    other?: ChoiceOtherSpec | null;
    exclusive?: ChoiceOptionValue[];
    capacity?:
        | (CapacityFieldSpec & {
              holdsEndpoint?: string | null;
              snapshots?: Record<string, OptionCapacity>;
          })
        | (Partial<CapacityFieldSpec> & {
              holdsEndpoint?: string | null;
              snapshots?: Record<string, OptionCapacity>;
          })
        | null;
    reporting?: ReportingMeta | null;
    quiz?: QuizQuestionSpec | null;
    // E08 media additions
    resumable?: Record<string, unknown> | null;
    annotation?: Record<string, unknown> | null;
    capture?: Record<string, unknown> | null;
    // E07 Tier 1 & Tier 2 field additions
    tree?: TreeSelectConfig | null;
    morph?: MorphToSelectConfig | null;
    address?: AddressSearchConfig | null;
    location?: LocationConfig | null;
    payment?: PaymentConfig | null;
    code?: CodeEditorConfig | null;
    recurrence?: RecurrenceConfig | null;
    unitNumber?: UnitNumberConfig | null;
    // Wave 4F UX & AI additions
    ai?: FieldAiSchema | null;
    downstreamWarning?: FieldDownstreamWarningConfig | null;
    withoutChangeLink?: boolean;
    withoutAnalytics?: boolean;
}

export interface ContainerSchema {
    nodeType: 'container';
    component: string;
    name: string;
    path: string;
    label: string | null;
    description: string | null;
    icon: string | null;
    columnSpan: ResponsiveSpan | null;
    columnStart: ResponsiveSpan | null;
    disabled: boolean;
    readonly: boolean;
    conditions: ContainerConditions;
    props: Record<string, unknown>;
    children: SchemaNode[];
    countFrom?: RepeaterCountFrom | null;
}

export interface RepeaterNode extends ContainerSchema {
    countFrom?: RepeaterCountFrom | null;
}

export interface DisplaySchema {
    nodeType: 'display';
    component: string;
    name: string;
    path: string;
    columnSpan: ResponsiveSpan | null;
    conditions: DisplayConditions;
    overrides: ConditionOverride[];
    props: Record<string, unknown>;
}

export type SchemaNode = FieldSchema | ContainerSchema | DisplaySchema;

export interface ConfirmDialogSchema {
    title: string;
    description: string;
    confirmLabel: string;
    cancelLabel: string;
    destructive: boolean;
}

export type ShortcutEscapeBehavior = 'auto' | 'cancel' | false;

export interface FormShortcutsConfig {
    enabled: boolean;
    submit: string | null;
    saveDraft: string | null;
    escape: ShortcutEscapeBehavior;
}

export interface ActionSchema {
    type: ActionType;
    name: string;
    label: string;
    loadingLabel: string;
    variant: ActionVariant;
    icon: string | null;
    disabled: boolean;
    shortcut?: string | null;
    conditions: ActionConditions;
    confirm: ConfirmDialogSchema | null;
    url: string | null;
    postSubmit: PostSubmitBehavior | null;
    preserveFields: string[];
    reloadOnly: string[];
}

export interface ActionAreaSchema {
    position: ActionPosition;
    align: ActionAlign;
    items: ActionSchema[];
}

export interface PendingAutosaveRestore {
    savedAt: string;
    lastActiveStep: string | null;
    version: number;
    values: Record<string, unknown>;
}

export interface DraftSummary {
    id: string;
    label: string | null;
    version: number;
    lastActiveStep: string | null;
    updatedAt: string;
}

export interface DraftRecord extends DraftSummary {
    values: Record<string, unknown>;
    expiresAt?: string | null;
    createdAt?: string;
}

export interface FormModalUiConfig {
    size: ModalSize;
    side: SlideOverSide;
    hideTitle: boolean;
}

export interface FormSplitPreviewConfig {
    ratio: SplitPreviewRatio;
    previewPosition: SplitPreviewPosition;
    sticky: boolean;
}

export interface FormOutlineSidebarConfig {
    enabled: boolean;
    position: 'left' | 'right';
}

export interface FormFilterConfig {
    debounceMs: number;
    syncQuery: boolean;
    only: string[];
    preserveScroll: boolean;
    autoSubmit: boolean;
}

export interface FormBulkEditConfig {
    recordIdsKey: string;
    modesKey: string;
}

export interface FormConversationalConfig {
    showQuestionNumbers: boolean;
    allowKeyboardEnter: boolean;
    groupByStep: boolean;
}

export type StepJumpRule =
    | {
          type: 'jump';
          target: string;
          when: ConditionAst;
      }
    | {
          type: 'end_early';
          outcome: string | null;
          message: string | null;
          submitAction: string | null;
          when: ConditionAst;
      };

export interface BlockDefinitionSchema {
    type: string;
    label: string;
    description: string | null;
    icon: string | null;
    maxInstances: number | null;
    conditions: {
        visible: ConditionAst | null;
    };
    children: SchemaNode[];
}

export interface BlockItemPayload {
    [key: string]: unknown;
}

export interface FormHistoryUiConfig {
    enabled: boolean;
    maxEntries: number;
    debounceMs: number;
}

export interface FormUiConfig {
    theme: ThemePreset;
    density: Density;
    columns: number;
    gap: number;
    labelPosition: LabelPosition;
    showProgress: boolean;
    dirtyGuard: boolean;
    clearWhenHidden: ClearWhenHidden;
    timezone: string;
    wizardNavigation: WizardNavigation;
    errorDisplay: ErrorDisplayConfig;
    modal: FormModalUiConfig;
    shortcuts?: FormShortcutsConfig;
    layout?: FormLayoutType;
    splitPreview?: FormSplitPreviewConfig;
    outlineSidebar?: FormOutlineSidebarConfig | boolean;
    filter?: FormFilterConfig;
    bulkEdit?: FormBulkEditConfig;
    conversational?: FormConversationalConfig;
    history?: FormHistoryUiConfig;
    branding?: FormBrandingSchema | null;
    downstreamWarning?: DownstreamWarningConfig | null;
}

export interface FormValidationConfig {
    mode: ValidationMode;
    usePrecognition: boolean;
    endpoint: string;
    debounceMs: number;
    softMode?: SoftValidationMode;
    validationMode?: NativeConstraintMode;
}

export interface FormAutosaveConfig {
    enabled: boolean;
    driver: AutosaveDriverType;
    debounceMs: number;
    endpoint: string | null;
    ttlHours: number;
    storageScope?: string | null;
    subjectKey?: string | null;
    offlineQueue?: boolean;
    crossTabSync?: boolean;
    pendingRestore: PendingAutosaveRestore | null;
}

export interface FormTemplatesConfig {
    enabled: boolean;
    allowShared: boolean;
    endpoint: string | null;
}

export interface FormRevisionsConfig {
    enabled: boolean;
    endpoint: string | null;
}

export interface FormDraftsConfig {
    enabled: boolean;
    activeDraftId: string | null;
    endpoint: string | null;
    availableDrafts: DraftSummary[];
}

export interface FormSpamConfig {
    drivers: Array<'honeypot' | 'turnstile' | 'hcaptcha' | 'recaptcha' | string>;
    honeypot?: {
        fieldName: string;
        tokenField: string;
        token: string;
    } | null;
    captcha?: {
        provider: 'turnstile' | 'hcaptcha' | 'recaptcha' | (string & {});
        siteKey: string;
        version?: 'v2' | 'v3';
        action?: string;
    } | null;
}

export interface FormTelemetryConfig {
    enabled: boolean;
    endpoint: string | null;
}

export interface FormPdfConfig {
    enabled: boolean;
    endpoint: string | null;
}

export interface FormAvailabilityState {
    open: boolean;
    status: 'open' | 'not_yet_open' | 'closed' | 'quota_reached';
    opensAt: string | null;
    closesAt: string | null;
    remaining: number | null;
    closedView: { title: string; message: string } | null;
}

export type ReviewCommentStatus = 'comment' | 'changes_requested' | 'approved' | 'resolved';

export interface ReviewCommentItem {
    id: string;
    fieldPath: string;
    authorName: string | null;
    status: ReviewCommentStatus;
    body: string;
    createdAt: string;
    resolvedAt: string | null;
}

export interface FormReviewsConfig {
    enabled: boolean;
    canReview: boolean;
    endpoint: string | null;
    lockApprovedOnChangesRequested: boolean;
    lockedFields: string[];
    flaggedFields: string[];
    targetType?: 'draft' | 'record' | null;
    targetId?: string | null;
}

export interface FormPresenceConfig {
    enabled: boolean;
    channel: string;
    softLock: boolean;
    currentUserId: string | number | null;
}

export interface FormPartialCaptureConfig {
    enabled: boolean;
    endpoint: string | null;
    fields: string[];
    onStepChange: boolean;
    onBlur: boolean;
}

export interface FormHandoffConfig {
    enabled: boolean;
    stage: string | null;
    endpoint: string | null;
}

export interface FormDevConfig {
    inspectorEnabled: boolean;
    redactedPaths: string[];
    fakeDataEndpoint: string | null;
    showPii?: boolean;
}

export type PlaygroundVisualState =
    | 'default'
    | 'filled'
    | 'disabled'
    | 'readonly'
    | 'loading'
    | 'warning'
    | 'error';

export interface PlaygroundFieldEntry {
    key: string;
    label: string;
    className: string;
    category: 'built_in' | 'custom';
    isSensitive: boolean;
    schema: FieldSchema;
    sampleValue: unknown;
    states: PlaygroundVisualState[];
}

export interface PlaygroundRegisteredFormSummary {
    key: string;
    id: string;
    version: number;
    fieldCount: number;
    deprecatedCount: number;
}

export interface PlaygroundPayload {
    environment: string;
    themes: ThemePreset[];
    densities: Density[];
    states: PlaygroundVisualState[];
    fields: PlaygroundFieldEntry[];
    registeredForms: PlaygroundRegisteredFormSummary[];
}

export interface FormEndpointConfig {
    url: string;
    method: HttpMethod;
}

export interface FormResponseMeta {
    variables?: Partial<SchemaVariables>;
    serverConditions?: Record<string, boolean>;
    calculated?: Record<string, unknown>;
    receiptEmail?: ReceiptEmailMeta | null;
}

export interface FormSchema {
    id: string;
    version: number;
    schemaFormat?: number;
    schemaHash?: string;
    structureHash?: string;
    contextToken: string;
    contextRefreshEndpoint?: string | null;
    serverConditionsEndpoint?: string | null;
    errorBag: string;
    mode: FormMode;
    endpoint: FormEndpointConfig;
    ui: FormUiConfig;
    validation: FormValidationConfig;
    autosave: FormAutosaveConfig;
    drafts: FormDraftsConfig;
    initialValues: Record<string, unknown>;
    readOnlyValues: Record<string, unknown>;
    deprecatedFields: Record<string, string>;
    schema: SchemaNode[];
    actions: ActionAreaSchema;
    computedVariables?: ComputedVariableSchema[];
    engine?: EngineSchema | null;
    variables?: SchemaVariables | null;
    lookupTables?: Record<string, LookupTableSpec>;
    serverConditions?: Record<string, ServerConditionSpec>;
    evaluationOrder?: string[];
    guestResume?: GuestResumeConfig | null;
    meta?: FormResponseMeta | null;
    templates?: FormTemplatesConfig;
    revisions?: FormRevisionsConfig;
    dev?: FormDevConfig | null;
    spam?: FormSpamConfig | null;
    telemetry?: FormTelemetryConfig | null;
    pdf?: FormPdfConfig | null;
    availability?: FormAvailabilityState | null;
    originalValues?: Record<string, unknown> | null;
    proposedValues?: Record<string, unknown> | null;
    reviewComments?: Record<string, ReviewCommentItem[]>;
    reviews?: FormReviewsConfig | null;
    presence?: FormPresenceConfig | null;
    partialCapture?: FormPartialCaptureConfig | null;
    handoff?: FormHandoffConfig | null;
    botDetection?: BotDetectionSchema | null;
    access?: FormAccessSchema | null;
    session?: FormSessionSchema | null;
    quiz?: (Partial<QuizFormSpec> & {
        resultView?: QuizResultView;
        startAttemptEndpoint?: string | null;
    }) | null;
    timers?: (Partial<TimerFormSpec> & {
        durationSeconds?: number;
        onExpire?: TimerOnExpire;
        warnAt?: readonly number[];
        essential?: boolean;
        graceSeconds?: number;
        extendable?: { times: number; addMinutes: number; promptSeconds: number } | null;
        pausable?: { allowed: boolean; maxPauses: number; maxTotalSeconds: number } | null;
        endpoint?: string | null;
    }) | null;
    randomization?: Record<string, unknown> | null;
    // Wave 4F UX, Offline & Analytics additions
    taskList?: TaskListSchema | null;
    i18n?: I18nSchema | null;
    print?: FormPrintConfig | null;
    conflicts?: FormConflictsConfig | null;
    filterPresets?: FilterPresetsConfig | null;
    analytics?: AnalyticsConfig | null;
    experiments?: ExperimentExposure[];
    offline?: OfflineSchemaConfig | null;
}

export type DeferredSubmissionStatus =
    | 'queued'
    | 'scheduled'
    | 'processing'
    | 'completed'
    | 'failed'
    | 'cancelled';

export interface ReceiptSummaryItem {
    label: string;
    value: string;
}

export interface ReceiptActionItem {
    label: string;
    url: string;
    variant?: ActionVariant;
    external?: boolean;
}

export interface FormReceiptPayload {
    title: string;
    message?: string | null;
    reference?: string | null;
    submittedAt?: string | null;
    status?: DeferredSubmissionStatus;
    submissionId?: string | null;
    statusEndpoint?: string | null;
    scheduledFor?: string | null;
    summary?: ReceiptSummaryItem[];
    actions?: ReceiptActionItem[];
    allowNewSubmission?: boolean;
    printable?: boolean;
    receiptEmail?: ReceiptEmailMeta | null;
    quizResult?: QuizResult | null;
}

export interface FormFlashPayload {
    formId: string;
    postSubmit?: PostSubmitBehavior;
    initialValues?: Record<string, unknown>;
    contextToken?: string;
    message?: string;
    reloadOnly?: string[];
    receipt?: FormReceiptPayload | null;
    createdOption?: OptionItem | null;
    warnings?: Record<string, string[]>;
    requiredWarnings?: string[];
    warningsRequireAcknowledgement?: boolean;
    positive?: Record<string, string>;
    info?: Record<string, string>;
    actionableErrors?: Record<string, ActionableErrorPayload[]>;
    warningActions?: WarningActionMap;
    meta?: FormResponseMeta;
}

export interface FieldNativeAttrs {
    required?: boolean;
    maxlength?: number;
    minlength?: number;
    min?: number | string;
    max?: number | string;
    step?: number | 'any';
    pattern?: string;
    type?: NativeConstraints['type'];
    inputmode?: NativeConstraints['inputmode'];
    autocomplete?: string;
    enterkeyhint?: NonNullable<NativeConstraints['enterkeyhint']>;
    spellcheck?: boolean;
    accept?: string;
}

export interface FieldComponentProps<TValue = unknown> {
    field: FieldSchema;
    modelValue: TValue;
    id: string;
    errors: string[];
    warnings?: string[];
    positiveMessage?: string | null;
    infoMessage?: string | null;
    actionableErrors?: ActionableErrorPayload[];
    disabled: boolean;
    readonly: boolean;
    required: boolean;
    loading: boolean;
    nativeAttrs?: FieldNativeAttrs;
}

export interface ApiErrorPayload {
    error: string;
    code?: string;
    message: string;
    currentUpdatedAt?: string;
}
