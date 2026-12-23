export type OfflineQueueStatus =
    | 'queued'
    | 'uploading'
    | 'submitting'
    | 'submitted'
    | 'retry_wait'
    | 'auth_required'
    | 'needs_attention'
    | 'conflict'
    | 'failed';

export interface FieldConflict {
    path: string;
    label: string;
    mine: unknown;
    theirs: unknown;
    base: unknown;
}

export type ConflictResolutionChoice = 'mine' | 'theirs' | 'base';

export interface OfflineItemError {
    code: string;
    message: string;
    fieldErrors?: Record<string, string[]>;
    conflicts?: FieldConflict[];
}

export interface OfflineEncryptedPayload {
    iv: Uint8Array;
    ciphertext: ArrayBuffer;
}

export interface OfflineQueueItem {
    clientItemId: string;
    formKey: string;
    formLabel: string;
    ownerKey: string;
    idempotencyKey: string;
    contextToken: string;
    offlineUntil: string;
    formVersion: number;
    schemaHash: string;
    values: Record<string, unknown>;
    fileIds: string[];
    status: OfflineQueueStatus;
    attempts: number;
    nextAttemptAt: string | null;
    lastError: OfflineItemError | null;
    localReference: string;
    serverReference: string | null;
    capturedAt: string;
    updatedAt: string;
    endpoint?: string;
    sessionEndpoint?: string;
    encrypted?: boolean;
    encryptedPayload?: OfflineEncryptedPayload | null;
}

export interface OfflineFileRecord {
    localFileId: string;
    clientItemId: string;
    formKey: string;
    field: string;
    name: string;
    type: string;
    size: number;
    sha256: string | null;
    uploadEndpoint: string;
    blob: Blob | ArrayBuffer | Uint8Array | null;
    encrypted?: boolean;
    iv?: Uint8Array | null;
    uploadedToken?: string | null;
}

export interface OfflineCryptoKeyRecord {
    ownerKey: string;
    key: CryptoKey;
    createdAt: string;
}

export interface OfflineSchemaConfig {
    enabled: boolean;
    endpoint: string;
    sessionEndpoint: string;
    offlineUntil: string | null;
    multiSubmit: { max: number } | null;
    maxQueued: number;
    maxUploadBytes: number;
    encryptAtRest: boolean;
    backgroundSyncTag: string;
}

export interface OfflineReplayResult {
    replayed: number;
    failed: number;
    authRequired: boolean;
    skippedLocked: boolean;
}

export interface OfflineReplayEvent {
    type:
        | 'form-builder:offline-replayed'
        | 'form-builder:offline-replay-failed'
        | 'form-builder:outbox-auth-required'
        | 'form-builder:outbox-needs-client';
    clientItemId?: string;
    status?: OfflineQueueStatus;
    serverReference?: string | null;
    replayed?: boolean;
    code?: string | null;
    count?: number;
}

export interface OfflineEnqueueInput {
    formKey: string;
    formLabel: string;
    ownerKey: string;
    idempotencyKey?: string;
    contextToken: string;
    offlineUntil: string;
    formVersion: number;
    schemaHash: string;
    values: Record<string, unknown>;
    files?: Array<{
        localFileId?: string;
        field: string;
        file: Blob & { name?: string };
        uploadEndpoint: string;
    }>;
    endpoint?: string;
    sessionEndpoint?: string;
    encryptAtRest?: boolean;
    maxQueued?: number;
    maxUploadBytes?: number;
}

export interface OfflinePluginConfig {
    serviceWorker?: string | null;
    sessionEndpoint?: string;
    syncTag?: string;
    notify?: boolean;
}
