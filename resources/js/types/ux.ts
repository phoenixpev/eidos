import type { FormBuilderRuntime } from './runtime';
import type {
    ActionableErrorPayload,
    ConditionAst,
    FormSchema,
    OptionItem,
} from './schema';

// ---------------------------------------------------------------------------
// E11 §1 — Task-list mode
// ---------------------------------------------------------------------------

export type TaskStatus =
    | 'not_started'
    | 'in_progress'
    | 'completed'
    | 'cannot_start_yet'
    | 'not_applicable';

export type TaskCompletionMode = 'explicit' | 'auto';

export type TaskHiddenPolicy = 'omit' | 'not_applicable';

export interface TaskState {
    status: TaskStatus;
    markedComplete: boolean;
    validatedHash: string | null;
    completedAt: string | null;
}

export interface TaskGroupSchema {
    name: string;
    label: string;
    tasks: string[];
}

export interface TaskDefinitionSchema {
    label: string;
    hint?: string;
    optional: boolean;
    dependsOn: string[];
    availability?: ConditionAst;
    visibleWhen?: ConditionAst;
    pages: string[];
    fieldPaths: string[];
    prerequisiteMessage?: string;
}

export interface TaskListSchema {
    completion: TaskCompletionMode;
    hiddenTasks: TaskHiddenPolicy;
    checkAnswersPerTask: boolean;
    showProgressSummary?: boolean;
    urlSync?: boolean;
    groups: TaskGroupSchema[];
    tasks: Record<string, TaskDefinitionSchema>;
    initialStates: Record<string, TaskState>;
}

export interface ResolvedTaskItem {
    name: string;
    label: string;
    hint: string | null;
    optional: boolean;
    dependsOn: string[];
    unmetDependencies: string[];
    prerequisiteMessage: string;
    pages: string[];
    fieldPaths: string[];
    status: TaskStatus;
    markedComplete: boolean;
    validatedHash: string | null;
    completedAt: string | null;
}

export interface ResolvedTaskGroup {
    name: string;
    label: string;
    tasks: ResolvedTaskItem[];
}

// ---------------------------------------------------------------------------
// E11 §2 — Check your answers & return to review
// ---------------------------------------------------------------------------

export type ReviewReturnMode = 'via_new_questions' | 'direct';

export type ReviewGroupBy = 'step' | 'section' | 'none';

export interface SummaryChangeLinkConfig {
    changeLinks?: boolean;
    changeLabel?: string;
    returnLabel?: string;
    groupBy?: ReviewGroupBy;
    returnMode?: ReviewReturnMode;
    cancelRestoresSnapshot?: boolean;
}

export interface ReturnToReviewState {
    returnTo: 'review';
    origin: string;
    fieldPath: string;
    snapshotId: string;
}

export interface ReviewSummaryRow {
    path: string;
    label: string;
    displayValue: string;
    empty: boolean;
    required: boolean;
    redacted: boolean;
    canChange: boolean;
    stepName?: string | null;
    sectionName?: string | null;
    href: string;
}

export interface ReviewSummaryGroup {
    key: string;
    heading: string | null;
    rows: ReviewSummaryRow[];
}

// ---------------------------------------------------------------------------
// E11 §3 — Downstream clear warning
// ---------------------------------------------------------------------------

export type DownstreamScope = 'later_steps' | 'all';

export interface DownstreamWarningConfig {
    enabled: boolean;
    minAffected: number;
    scope: DownstreamScope;
    includeStrippedOnSubmit: boolean;
    maxListed: number;
}

export interface FieldDownstreamWarningConfig {
    enabled: boolean;
    message?: string;
}

export type DownstreamImpactReason =
    | 'hidden_cleared'
    | 'container_hidden_cleared'
    | 'dependency_cleared'
    | 'repeater_shrink'
    | 'stripped_on_submit';

export interface DownstreamImpactItem {
    path: string;
    label: string;
    step?: string;
    reason: DownstreamImpactReason;
}

export interface DownstreamImpact {
    items: DownstreamImpactItem[];
    serverDependent: boolean;
}

// ---------------------------------------------------------------------------
// E11 §4 — Blank printable version
// ---------------------------------------------------------------------------

export interface FormPrintConfig {
    blankUrl: string | null;
    label?: string;
}

// ---------------------------------------------------------------------------
// E11 §5 — Embeddable forms & postMessage protocol
// ---------------------------------------------------------------------------

export type EmbedMode = 'iframe' | 'custom_element';

export type EmbedMessageType =
    | 'ready'
    | 'resize'
    | 'step-change'
    | 'validation-failed'
    | 'submit-success'
    | 'submit-error'
    | 'redirect'
    | 'prefill'
    | 'set-locale'
    | 'request-resize';

export interface EmbedPayloads {
    ready: { title: string; locale: string };
    resize: { height: number };
    'step-change': { step: string; index: number };
    'validation-failed': { count: number };
    'submit-success': { reference?: string; receipt: boolean };
    'submit-error': { code: string };
    redirect: { url: string };
    prefill: { values: Record<string, unknown> };
    'set-locale': { locale: string };
    'request-resize': Record<string, never>;
}

export interface EmbedMessage<T extends EmbedMessageType = EmbedMessageType> {
    source: 'vendor-form-builder';
    version: 1;
    instance: string;
    formKey: string;
    type: T;
    payload: EmbedPayloads[T];
}

export interface EmbedConfig {
    formKey: string;
    parentOrigin: string;
    instance: string;
    minHeight?: number;
    debounceMs?: number;
    consent?: boolean;
}

export interface EmbedSessionResponse {
    schema: FormSchemaWithUx;
    embedSession: string;
}

export interface EmbedBridgeOptions {
    parentOrigin?: string | null;
    instance?: string | null;
    formKey?: string | null;
    minHeight?: number;
    onEvent?: (type: EmbedMessageType, payload: EmbedPayloads[EmbedMessageType]) => void;
}

// ---------------------------------------------------------------------------
// E11 §6 — Runtime branding
// ---------------------------------------------------------------------------

export interface BrandLogo {
    url: string;
    alt: string;
    height: number;
}

export interface BrandingContrastPair {
    fg: string;
    bg: string;
    ratio: number;
    required: number;
    pass: boolean;
}

export interface BrandingReport {
    pass: boolean;
    pairs: BrandingContrastPair[];
    adjustedTokens?: string[];
}

export interface FormBrandingSchema {
    logo?: BrandLogo | null;
    cssVars?: Record<string, string>;
    cssVarsDark?: Record<string, string>;
    fontFamily?: string | null;
    contrastReport?: BrandingReport | null;
}

// ---------------------------------------------------------------------------
// E11 §7 — Respondent locale switcher & overlays
// ---------------------------------------------------------------------------

export type TextDirection = 'ltr' | 'rtl';

export interface LocaleOption {
    code: string;
    endonym: string;
}

export interface I18nSchema {
    locale: string;
    dir: TextDirection;
    available: LocaleOption[];
    switcher: boolean;
    endpoint: string;
}

export interface LocaleDateFormat {
    dateStyle?: 'short' | 'medium' | 'long' | 'full';
    order?: string;
    separator?: string;
}

export interface LocaleOverlay {
    locale: string;
    dir: TextDirection;
    structureHash: string;
    strings: Record<string, Record<string, string>>;
    options: Record<string, OptionItem[]>;
    messages: Record<string, string>;
    dateFormat?: LocaleDateFormat;
}

// ---------------------------------------------------------------------------
// E11 §8 — Field-level conflict resolution
// ---------------------------------------------------------------------------

export type ConflictStrategy = 'reload' | 'field_merge';

export type ConflictFieldStatus = 'conflict' | 'same_change' | 'theirs_only' | 'mine_only';

export type ConflictChoice = 'mine' | 'theirs' | 'edit';

export type ConflictResolutionMap = Record<string, 'mine' | 'theirs'>;

export interface ConflictActor {
    id: string | number;
    name: string;
}

export interface ConflictField {
    path: string;
    label: string;
    status: ConflictFieldStatus;
    base: unknown | null;
    mine: unknown | null;
    theirs: unknown | null;
    masked: boolean;
    editable: boolean;
    suggested: 'mine' | 'theirs' | null;
}

export interface ConflictPayload {
    theirs: {
        updatedAt: string;
        updatedBy: ConflictActor | null;
    };
    baseSource: 'revision' | 'client';
    fields: ConflictField[];
    resolutionToken: string;
}

export interface FormConflictsConfig {
    strategy: ConflictStrategy;
    endpoint?: string | null;
    autoMerge?: boolean;
    supportsCreateFromConflict?: boolean;
}

// ---------------------------------------------------------------------------
// E11 §9 — Saved filter presets
// ---------------------------------------------------------------------------

export type FilterPresetSource = 'system' | 'own' | 'shared';

export type FilterPresetVisibility = 'private' | 'shared';

export interface FilterPresetSummary {
    ref: string;
    name: string;
    source: FilterPresetSource;
    visibility: FilterPresetVisibility;
    values: Record<string, unknown>;
    stale: boolean;
    owner?: { name: string } | null;
    editable: boolean;
}

export interface FilterPresetsListResponse {
    data: FilterPresetSummary[];
    defaultRef: string | null;
}

export interface FilterPresetsConfig {
    enabled: boolean;
    allowShared: boolean;
    endpoint: string | null;
    maxPerUser?: number;
}

// ---------------------------------------------------------------------------
// E11 §10 — Prefetch & lazy nodes
// ---------------------------------------------------------------------------

export type LazyNodeTrigger = 'visible' | 'expand';

export interface LazyNodeSummary {
    fieldPaths: string[];
    requiredPaths: string[];
    errorCountHint: number;
}

export interface LazyNodeConfig {
    prop: string | null;
    endpoint: string;
    trigger: LazyNodeTrigger;
    buffer: number;
}

export interface LazyNodeSchema {
    nodeType: 'lazy';
    component: string;
    name: string;
    path?: string;
    label?: string;
    lazy: LazyNodeConfig;
    summary: LazyNodeSummary;
}

export type ModalPrefetchStrategy = 'hover' | 'mount' | 'click';

export interface ModalPrefetchOptions {
    on: ModalPrefetchStrategy[];
    cacheFor: string | number | [string | number, string | number];
}

// ---------------------------------------------------------------------------
// E12 §6 & §7 — Analytics collector, dashboard & experiments
// ---------------------------------------------------------------------------

export type AnalyticsEventType =
    | 'form_viewed'
    | 'form_started'
    | 'field_focus'
    | 'field_blur'
    | 'field_changed'
    | 'field_error_shown'
    | 'field_corrected'
    | 'step_viewed'
    | 'step_completed'
    | 'step_dropped'
    | 'validation_failed'
    | 'submit_attempted'
    | 'form_abandoned'
    | 'experiment_exposed';

export interface AnalyticsEventItem {
    event_type: AnalyticsEventType;
    step_name?: string;
    field_path?: string;
    rule_name?: string;
    duration_ms?: number;
}

export interface AnalyticsConfig {
    enabled: boolean;
    consent: boolean;
    endpoint?: string | null;
    excludeFields?: string[];
    flushMs?: number;
    maxEvents?: number;
}

export interface ExperimentExposure {
    key: string;
    variant: string;
}

export interface FieldMetricRuleCount {
    rule: string;
    count: number;
}

export interface FieldMetric {
    path: string;
    label: string;
    sessions: number | null;
    medianDwellMs: number | null;
    p90DwellMs: number | null;
    errorRate: number | null;
    correctionRate: number | null;
    changeRate: number | null;
    blankOnSubmitRate: number | null;
    abandonedHere: number | null;
    topRules: FieldMetricRuleCount[];
    suppressed: boolean;
}

export interface FunnelStep {
    step: string;
    label: string;
    entered: number | null;
    completed: number | null;
    dropped: number | null;
    dropRate: number | null;
    medianMs: number | null;
    suppressed: boolean;
}

export interface FormAnalyticsSummary {
    views: number;
    starts: number;
    submissions: number;
    completionRate: number | null;
    medianCompletionMs: number | null;
}

export interface FormAnalyticsReport {
    formKey: string;
    version: number;
    from: string;
    to: string;
    summary: FormAnalyticsSummary;
    fields: FieldMetric[];
    funnel: FunnelStep[];
    variants?: string[];
    exportCsvUrl?: string | null;
    mergedVersions?: boolean;
}

export interface ExperimentVariantMetrics {
    variant: string;
    views: number;
    starts: number;
    submissions: number;
    completionRate: number | null;
    ci95: [number, number] | null;
    medianCompletionMs: number | null;
}

export interface ExperimentComparison {
    metric: 'completion' | 'median_time';
    control: string;
    treatment: string;
    diff: number | null;
    ci95: [number, number] | null;
    pValue: number | null;
    significant: boolean;
    warnings: string[];
}

export interface ExperimentReport {
    key: string;
    formKey: string;
    variants: ExperimentVariantMetrics[];
    comparisons: ExperimentComparison[];
    funnelByVariant: Record<string, FunnelStep[]>;
    srm: {
        pValue: number;
        mismatch: boolean;
    };
    fieldErrorDeltas?: Array<{
        path: string;
        label: string;
        controlRate: number | null;
        treatmentRate: number | null;
        delta: number | null;
    }>;
}

// ---------------------------------------------------------------------------
// Extended schema / event integration contracts for 4F-W3B wiring
// ---------------------------------------------------------------------------

export interface UxUiExtensions {
    branding?: FormBrandingSchema | null;
    downstreamWarning?: DownstreamWarningConfig | null;
}

export interface UxSchemaExtensions {
    structureHash?: string;
    taskList?: TaskListSchema | null;
    i18n?: I18nSchema | null;
    print?: FormPrintConfig | null;
    conflicts?: FormConflictsConfig | null;
    filterPresets?: FilterPresetsConfig | null;
    analytics?: AnalyticsConfig | null;
    experiments?: ExperimentExposure[];
    ui: FormSchema['ui'] & UxUiExtensions;
}

export type FormSchemaWithUx = Omit<FormSchema, 'ui'> & UxSchemaExtensions;

export interface UxFieldExtensions {
    downstreamWarning?: FieldDownstreamWarningConfig | null;
    withoutChangeLink?: boolean;
    withoutAnalytics?: boolean;
    serverOnly?: boolean;
}

export interface UxEventMap {
    'task-open': [payload: { task: string }];
    'task-status-change': [payload: { task: string; from: TaskStatus; to: TaskStatus }];
    'task-list-submit-blocked': [payload: { tasks: string[] }];
    'review-change-start': [payload: { field: string }];
    'review-change-complete': [payload: { field: string; viaSteps: string[] }];
    'review-change-cancel': [payload: { field: string }];
    'downstream-clear-prompted': [payload: { field: string; impact: DownstreamImpact }];
    'downstream-clear-confirmed': [payload: { field: string; cleared: string[] }];
    'downstream-clear-cancelled': [payload: { field: string }];
    'embed-ready': [payload: { title: string; locale: string }];
    'embed-message': [payload: { type: EmbedMessageType; payload: EmbedPayloads[EmbedMessageType] }];
    'locale-change': [payload: { from: string; to: string }];
    'conflict-detected': [payload: { fields: number }];
    'conflict-resolved': [payload: { mine: number; theirs: number; edited: number }];
    'filter-preset-applied': [payload: { ref: string }];
    'lazy-node-loaded': [payload: { node: string; transport: 'inertia' | 'http'; ms: number }];
    'modal-prefetched': [payload: { formKey: string; cacheHit: boolean }];
    'experiment-exposed': [payload: { key: string; variant: string }];
}

export type UxEmitEvent = <K extends keyof UxEventMap>(
    event: K,
    ...args: UxEventMap[K]
) => void;

export type FormRuntimeWithUx = FormBuilderRuntime & {
    actionableErrors?: Readonly<{ value: Readonly<Record<string, ActionableErrorPayload[]>> }>;
};
