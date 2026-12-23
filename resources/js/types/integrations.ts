export type DeliveryStatus =
    | 'pending'
    | 'in_flight'
    | 'retrying'
    | 'succeeded'
    | 'failed'
    | 'suppressed'
    | 'cancelled';

export type EndpointHealth = 'healthy' | 'degraded' | 'circuit_open' | 'disabled';

export type AttemptOutcome =
    | 'success'
    | 'retryable'
    | 'permanent'
    | 'rate_limited'
    | 'timeout'
    | 'network_error'
    | 'unknown';

export type DeliveryTrigger =
    | 'system'
    | 'replay'
    | 'test'
    | 'offline_replay'
    | 'privacy'
    | 'online'
    | 'offline'
    | 'notification';

export type EndpointSource = 'config' | 'database';

export type ConnectionStatus = 'active' | 'needs_reauth' | 'revoked';

export interface DeliverySummary {
    id: string;
    endpointKey: string;
    driver: string;
    event: string;
    formKey: string;
    submissionReference: string | null;
    status: DeliveryStatus;
    attemptCount: number;
    maxAttempts: number;
    nextAttemptAt: string | null;
    lastHttpStatus: number | null;
    lastLatencyMs: number | null;
    lastErrorCode: string | null;
    outcomeUncertain: boolean;
    replayOfId: string | null;
    createdAt: string;
}

export interface AttemptRecord {
    attemptNumber: number;
    startedAt: string;
    durationMs: number;
    outcome: AttemptOutcome;
    httpStatus: number | null;
    errorCode: string | null;
    errorMessage: string | null;
    retryAfterSeconds: number | null;
    responseHeaders: Record<string, string>;
    responseExcerpt: string | null;
}

export interface DeliveryDetail extends DeliverySummary {
    requestMethod: string;
    requestTarget: string;
    requestHeaders: Record<string, string>;
    requestBody: unknown | null;
    externalId: string | null;
    triggeredBy: DeliveryTrigger;
}

export interface EndpointSummary {
    id: string;
    key: string;
    driver: string;
    label: string | null;
    source: EndpointSource;
    urlHost: string | null;
    enabled: boolean;
    health: EndpointHealth;
    consecutiveFailures: number;
    lastSuccessAt: string | null;
    lastFailureAt: string | null;
    disabledReason: string | null;
    secretRotationPending: boolean;
}

export interface ConnectionMeta {
    serviceAccountEmail?: string;
    instanceUrl?: string;
    apiUsage?: { used: number; limit: number };
}

export interface ConnectionSummary {
    id: string;
    key: string;
    driver: 'google' | 'hubspot' | 'salesforce' | (string & {});
    authType: string;
    label: string | null;
    status: ConnectionStatus;
    meta: ConnectionMeta;
    tokenExpiresAt: string | null;
    endpointsCount: number;
}

export interface MappingPreview {
    mapped: Record<string, unknown>;
    warnings: string[];
}
