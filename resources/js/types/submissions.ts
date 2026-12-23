import type { GeneratedDocumentSummary } from './notifications';
import type { FormSchema } from './schema';
import type { EnvelopeSummary } from './signing';

export type ProcessingStatus =
    | 'pending'
    | 'queued'
    | 'processing'
    | 'completed'
    | 'failed'
    | 'cancelled';

export interface InboxFormSummary {
    key: string;
    label: string;
    count: number;
}

export interface InboxColumn {
    path: string;
    label: string;
    sortable: boolean;
    component: string;
}

export interface InboxStatusOption {
    value: string;
    label: string;
    count: number;
}

export interface SubmissionSubmitter {
    label: string;
    type: 'user' | 'guest' | 'system';
}

export interface SubmissionStage {
    name: string;
    label: string;
    dueAt: string | null;
    overdue: boolean;
}

export interface SubmissionSummary {
    id: string;
    reference: string;
    status: string;
    statusLabel: string;
    processingStatus: ProcessingStatus;
    submittedAt: string;
    submitter: SubmissionSubmitter | null;
    stage: SubmissionStage | null;
    columns: Record<string, unknown>;
}

export interface InboxPaginationMeta {
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
}

export interface InboxPermissions {
    export: boolean;
    exportSensitive: boolean;
    delete: boolean;
}

export interface InboxPageProps {
    form: { key: string; label: string };
    columns: InboxColumn[];
    statuses: InboxStatusOption[];
    filters: Record<string, unknown>;
    filterSchema?: FormSchema;
    submissions: {
        data: SubmissionSummary[];
        meta: InboxPaginationMeta;
    };
    can: InboxPermissions;
}

export interface SubmissionDetail extends SubmissionSummary {
    formVersion: number;
    schemaHash: string;
    isHistoricalSchema: boolean;
    editableUntil: string | null;
    lockVersion: number;
    decryptionFailed?: boolean;
    formDefinitionMissing?: boolean;
}

export type ExportFormat = 'csv' | 'xlsx';

export type ExportStatusState = 'queued' | 'running' | 'completed' | 'failed' | 'expired';

export type ExportRepeaterStrategy = 'json' | 'columns' | 'rows';

export interface ExportRequestOptions {
    format: ExportFormat;
    repeaterStrategy?: ExportRepeaterStrategy;
    columns?: string[];
    filters?: Record<string, unknown>;
    includeRedacted?: boolean;
    includeEncrypted?: boolean;
    includeFileUrls?: boolean;
}

export interface ExportStatus {
    id: string;
    status: ExportStatusState;
    format: ExportFormat;
    rowCount: number | null;
    downloadUrl: string | null;
    error: string | null;
}

export type TransitionVariant = 'primary' | 'secondary' | 'danger' | 'outline';

export type TransitionFieldFlag = 'comment' | 'changes_requested';

export interface TransitionFieldComment {
    path: string;
    body: string;
    flag: TransitionFieldFlag;
}

export interface TransitionRequest {
    transition: string;
    comment?: string;
    lockVersion: number;
    fieldComments?: TransitionFieldComment[];
}

export interface TransitionConfirmSpec {
    title: string;
    description?: string;
    confirmLabel: string;
}

export interface TransitionOption {
    name: string;
    label: string;
    variant: TransitionVariant;
    requiresComment: boolean;
    allowsFieldComments: boolean;
    confirm?: TransitionConfirmSpec;
}

export interface SubmissionTimelineEntry {
    id: string;
    transition: string;
    label: string;
    fromStatus: string | null;
    toStatus: string | null;
    stage: string | null;
    round: number;
    actor: string | null;
    comment: string | null;
    createdAt: string;
}

export interface SubmissionFormContext {
    id: string;
    reference: string;
    mode: 'edit' | 'view';
    editableUntil: string | null;
    lockVersion: number;
    status: string;
    reviewRound: number;
}

export type SubmissionHistoricalFallbackReason =
    | 'missing_archive'
    | 'unsupported_format'
    | null;

export interface HistoricalSchemaMeta {
    schemaHash: string;
    isHistoricalSchema: boolean;
    formVersion: number;
    currentFormVersion: number;
    removedFields: string[];
    fallbackReason: SubmissionHistoricalFallbackReason;
}

export interface SubmissionFormViewData {
    nodes: Record<string, unknown>[];
    values: Record<string, unknown>;
    historical: HistoricalSchemaMeta;
    conditionAsts?: Record<string, unknown>;
    formulaAsts?: Record<string, unknown>;
}

export interface QueuedSubmissionState {
    id: string;
    reference: string;
    processingStatus: ProcessingStatus;
    releaseAt: string | null;
    serverNow: string;
    statusUrl: string;
    cancelUrl: string | null;
}

export interface InboxFormsPageProps {
    forms: InboxFormSummary[];
}

export interface InboxShowPageProps {
    submission: SubmissionDetail;
    form: SubmissionFormViewData;
    transitions: TransitionOption[];
    timeline: SubmissionTimelineEntry[];
    formKey?: string;
    documents?: GeneratedDocumentSummary[];
    envelopes?: EnvelopeSummary[];
    canManageDocuments?: boolean;
    canManageEditLinks?: boolean;
    canDelete?: boolean;
    endpoints?: {
        transitions?: string;
        editLink?: string;
        destroy?: string;
        envelopes?: string;
        documentsBase?: string;
        back?: string;
    };
}

export interface SubmissionEditPageProps {
    submission: SubmissionFormContext;
    contextToken: string;
    values: Record<string, unknown>;
    schema?: FormSchema;
    formKey?: string;
    updateUrl?: string;
    viewUrl?: string;
    reviewComments?: Array<{ path: string; body: string; createdAt?: string }>;
}

export interface SubmissionViewPageProps {
    submission: SubmissionFormContext;
    form: SubmissionFormViewData;
    formKey?: string;
    schema?: FormSchema;
    editUrl?: string | null;
    withdrawUrl?: string | null;
    contextToken?: string | null;
    documents?: GeneratedDocumentSummary[];
}

export interface SubmissionLookupPageProps {
    formKey: string;
    contextToken: string;
    endpoint?: string;
    schema?: FormSchema;
}

export type FormToastTone = 'info' | 'success' | 'warning' | 'danger';

export interface FormToastItem {
    id: string;
    tone?: FormToastTone;
    title: string;
    description?: string | null;
    actionLabel?: string | null;
    onAction?: (() => void) | null;
    dismissible?: boolean;
}
