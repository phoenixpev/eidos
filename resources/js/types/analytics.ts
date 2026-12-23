export interface FieldMetricTopRule {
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
    topRules: FieldMetricTopRule[];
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

export interface AnalyticsSummary {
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
    summary: AnalyticsSummary;
    fields: FieldMetric[];
    funnel: FunnelStep[];
    variants?: string[];
    allVersions?: boolean;
}

export interface AnalyticsQueryParams {
    version?: number | null;
    from?: string;
    to?: string;
    variant?: string | null;
}

export interface AnalyticsPageProps {
    report: FormAnalyticsReport;
    availableVersions?: number[];
    exportUrl?: string | null;
    experimentLinks?: Array<{ key: string; label: string; url: string }>;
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

export type ExperimentComparisonMetric = 'completion' | 'median_time';

export interface ExperimentComparison {
    metric: ExperimentComparisonMetric;
    control: string;
    treatment: string;
    diff: number | null;
    ci95: [number, number] | null;
    pValue: number | null;
    significant: boolean;
    warnings: string[];
    label: string;
    adjustedAlpha?: number;
}

export interface ExperimentFieldErrorDelta {
    path: string;
    label: string;
    controlErrorRate: number | null;
    treatmentErrorRate: number | null;
    delta: number | null;
    suppressed?: boolean;
}

export interface ExperimentSrmStatus {
    chiSquare: number;
    df: number;
    pValue: number;
    mismatch: boolean;
}

export interface ExperimentReport {
    key: string;
    formKey: string;
    variants: ExperimentVariantMetrics[];
    comparisons: ExperimentComparison[];
    funnelByVariant: Record<string, FunnelStep[]>;
    srm: ExperimentSrmStatus;
    warnings: string[];
    fieldErrorDeltas?: ExperimentFieldErrorDelta[];
}

export interface ExperimentPageProps {
    report: ExperimentReport;
    from?: string;
    to?: string;
    version?: number | null;
    backUrl?: string | null;
}
