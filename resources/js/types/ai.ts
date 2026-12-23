export type AiErrorCode =
    | 'preview_token_read_only'
    | 'ai_not_permitted'
    | 'ai_not_configured'
    | 'ai_source_blocked'
    | 'ai_source_empty'
    | 'ai_capability_unsupported'
    | 'ai_unavailable'
    | 'ai_consent_required'
    | 'scan_pending'
    | 'scan_failed'
    | 'upload_invalid'
    | 'document_too_large'
    | 'unsupported_document_type'
    | 'rate_limited';

export const AI_ERROR_CODES: readonly AiErrorCode[] = [
    'preview_token_read_only',
    'ai_not_permitted',
    'ai_not_configured',
    'ai_source_blocked',
    'ai_source_empty',
    'ai_capability_unsupported',
    'ai_unavailable',
    'ai_consent_required',
    'scan_pending',
    'scan_failed',
    'upload_invalid',
    'document_too_large',
    'unsupported_document_type',
    'rate_limited',
];

export type AiTrigger = 'action_button' | 'on_blur';

export type AiCapability = 'classify' | 'extract' | 'scaffold';

export type AiFieldState =
    | 'idle'
    | 'loading'
    | 'ready'
    | 'applied'
    | 'error'
    | 'consent_required';

export interface AiSuggestionItem {
    value: string | number;
    label: string;
    confidence: number;
    description?: string;
}

export interface AiSuggestConfig {
    endpoint: string;
    source: string | string[];
    trigger: AiTrigger;
    minConfidence?: number;
    maxSuggestions?: number;
    buttonLabel?: string;
    consentRequired?: boolean;
    disclosureText?: string | null;
    noticeUrl?: string | null;
    providerName?: string | null;
}

export interface AiClassifyRequest {
    contextToken: string;
    values: Record<string, string>;
    dependencies?: Record<string, unknown>;
}

export interface AiClassifyResponse {
    runId: string;
    suggestions: AiSuggestionItem[];
    truncated: boolean;
}

export interface AiExtractConfig {
    endpoint?: string | null;
    consentRequired?: boolean;
    disclosureText?: string | null;
    noticeUrl?: string | null;
    providerName?: string | null;
    maxBytes?: number;
    mimes?: string[];
}

export interface FieldAiSchema {
    suggest?: AiSuggestConfig | null;
    extract?: AiExtractConfig | null;
    consentRequired?: boolean;
    disclosureText?: string | null;
    noticeUrl?: string | null;
    providerName?: string | null;
}

export interface AiProposedFieldValue {
    path: string;
    label?: string;
    currentValue: unknown;
    proposedValue: unknown;
    confidence: number;
    overwritesDirty?: boolean;
    blocked?: boolean;
    blockedReason?: string | null;
}

export interface AiExtractionMeta {
    requiresConfirmation: true;
    runId?: string | null;
    model?: string | null;
    driver?: string | null;
    confidences?: Record<string, number>;
    truncated?: boolean;
    blockedPaths?: string[];
}

export interface AiRunSubmitMeta {
    runId: string;
    capability: AiCapability;
    fieldPath?: string | null;
    appliedPaths: string[];
}

export interface AiSuggestionReceivedPayload {
    path: string;
    runId: string;
    suggestions: AiSuggestionItem[];
    truncated: boolean;
}

export interface AiSuggestionAppliedPayload {
    path: string;
    runId: string;
    value: string | number;
    confidence: number;
}

export interface AiExtractionReviewedPayload {
    path: string;
    runId: string | null;
    confirmed: boolean;
    appliedPaths: string[];
    rejectedPaths: string[];
}

export interface AiEventMap {
    'ai-suggestion-received': [payload: AiSuggestionReceivedPayload];
    'ai-suggestion-applied': [payload: AiSuggestionAppliedPayload];
    'ai-extraction-reviewed': [payload: AiExtractionReviewedPayload];
}
