import { CONTEXT_TOKEN_HEADER, getCsrfHeaders } from '../engine/http';
import type {
    FieldConflict,
    OfflineQueueItem,
    OfflineQueueStatus,
    OfflineReplayEvent,
    OfflineReplayResult,
} from '../types/offline';
import { sha256Hex } from './crypto';
import {
    decryptItemFromStorage,
    encryptItemForStorage,
    getOutboxFile,
    listOutboxItems,
    openOutboxDb,
    purgeSubmittedOlderThan,
    putOutboxFile,
    putOutboxItem,
    resolveStoredFileBytes,
} from './database';
import { withOutboxReplayLock } from './lock';
import {
    buildOfflineFilePlaceholder,
    DEFAULT_REPLAY_BACKOFF_SECONDS,
    DEFAULT_SESSION_ENDPOINT,
    isPlainSafeOriginUrl,
    OFFLINE_REPLAY_HEADER,
    OUTBOX_DB_NAME,
    OUTBOX_DB_VERSION,
    OUTBOX_SYNC_TAG,
    replaceOfflineFilePlaceholder,
} from './schema';

export interface ReplayOutboxOptions {
    dbName?: string;
    dbVersion?: number;
    lockName?: string;
    sessionEndpoint?: string;
    allowedOrigin?: string;
    ownerKey?: string | null;
    backoffSeconds?: readonly number[];
    fetchImpl?: typeof fetch;
    indexedDb?: IDBFactory | null;
    readXsrfToken?: () => Promise<string | null>;
    onEvent?: (event: OfflineReplayEvent) => void;
    signal?: AbortSignal;
    force?: boolean;
}

function mapHttpResponseToStatus(status: number, code: string | null): OfflineQueueStatus {
    if (status >= 200 && status < 300) {
        return 'submitted';
    }
    if (status === 401 || status === 419) {
        return 'auth_required';
    }
    if (status === 422) {
        return code === 'multi_submit_limit' ? 'failed' : 'needs_attention';
    }
    if (status === 409) {
        if (code === 'optimistic_lock_conflict') {
            return 'conflict';
        }
        if (code === 'idempotency_in_progress') {
            return 'retry_wait';
        }
        return 'failed';
    }
    if (status === 429 || status >= 500) {
        return 'retry_wait';
    }
    return 'failed';
}

function computeNextAttemptIso(
    attempts: number,
    backoffSeconds: readonly number[],
): string {
    const table = backoffSeconds.length > 0 ? backoffSeconds : DEFAULT_REPLAY_BACKOFF_SECONDS;
    const index = Math.min(Math.max(0, attempts - 1), table.length - 1);
    const delaySec = table[index] ?? 60;
    return new Date(Date.now() + delaySec * 1000).toISOString();
}

function isDueForReplay(item: OfflineQueueItem, force: boolean): boolean {
    if (
        item.status === 'queued' ||
        item.status === 'uploading' ||
        item.status === 'submitting'
    ) {
        return true;
    }
    if (item.status !== 'retry_wait') {
        return false;
    }
    if (force || !item.nextAttemptAt) {
        return true;
    }
    const nextMs = Date.parse(item.nextAttemptAt);
    return Number.isNaN(nextMs) || Date.now() >= nextMs;
}

function extractFieldErrors(json: Record<string, unknown> | null): Record<string, string[]> | undefined {
    const rawErrors =
        json?.errors && typeof json.errors === 'object'
            ? (json.errors as Record<string, unknown>)
            : json?.details &&
                typeof json.details === 'object' &&
                (json.details as Record<string, unknown>).errors &&
                typeof (json.details as Record<string, unknown>).errors === 'object'
              ? ((json.details as Record<string, unknown>).errors as Record<string, unknown>)
              : null;

    if (!rawErrors) {
        return undefined;
    }

    const out: Record<string, string[]> = {};
    for (const [key, value] of Object.entries(rawErrors)) {
        if (Array.isArray(value)) {
            const list = value.filter((v): v is string => typeof v === 'string');
            if (list.length > 0) {
                out[key] = list;
            }
        } else if (typeof value === 'string') {
            out[key] = [value];
        }
    }
    return Object.keys(out).length > 0 ? out : undefined;
}

function extractConflicts(json: Record<string, unknown> | null): FieldConflict[] | undefined {
    const raw =
        Array.isArray(json?.conflicts)
            ? json.conflicts
            : json?.details &&
                typeof json.details === 'object' &&
                Array.isArray((json.details as Record<string, unknown>).conflicts)
              ? ((json.details as Record<string, unknown>).conflicts as unknown[])
              : null;
    if (!raw) {
        return undefined;
    }

    const conflicts: FieldConflict[] = [];
    for (const entry of raw) {
        if (entry && typeof entry === 'object') {
            const row = entry as Record<string, unknown>;
            if (typeof row.path === 'string') {
                conflicts.push({
                    path: row.path,
                    label: typeof row.label === 'string' ? row.label : row.path,
                    mine: row.mine,
                    theirs: row.theirs,
                    base: row.base,
                });
            }
        }
    }
    return conflicts.length > 0 ? conflicts : undefined;
}

async function resolveDefaultXsrfHeaders(
    readXsrfToken?: () => Promise<string | null>,
): Promise<Record<string, string>> {
    if (readXsrfToken) {
        const token = await readXsrfToken();
        return token ? { 'X-XSRF-TOKEN': token } : {};
    }
    return getCsrfHeaders();
}

/**
 * Replays queued offline submissions FIFO under an exclusive cross-tab/SW lock.
 * Strictly enforces same-origin URLs and never logs field values, cookies, or tokens.
 */
export async function replayOutbox(
    options: ReplayOutboxOptions = {},
): Promise<OfflineReplayResult> {
    const result: OfflineReplayResult = {
        replayed: 0,
        failed: 0,
        authRequired: false,
        skippedLocked: false,
    };

    const acquired = await withOutboxReplayLock(options.lockName ?? OUTBOX_SYNC_TAG, async () => {
        const doFetch = options.fetchImpl ?? fetch;
        const backoff = options.backoffSeconds ?? DEFAULT_REPLAY_BACKOFF_SECONDS;
        const db = await openOutboxDb({
            dbName: options.dbName ?? OUTBOX_DB_NAME,
            dbVersion: options.dbVersion ?? OUTBOX_DB_VERSION,
            indexedDb: options.indexedDb,
        });

        try {
            await purgeSubmittedOlderThan(db);

            const allItems = await listOutboxItems(db, options.ownerKey);
            const pending = allItems.filter((item) =>
                isDueForReplay(item, options.force === true),
            );

            if (pending.length === 0) {
                return;
            }

            const sessionTarget =
                options.sessionEndpoint ?? pending[0]?.sessionEndpoint ?? DEFAULT_SESSION_ENDPOINT;
            const safeSessionUrl = isPlainSafeOriginUrl(sessionTarget, options.allowedOrigin);
            if (!safeSessionUrl) {
                return;
            }

            let sessionResponse: Response;
            try {
                sessionResponse = await doFetch(safeSessionUrl, {
                    method: 'GET',
                    credentials: 'same-origin',
                    headers: { Accept: 'application/json' },
                    signal: options.signal,
                });
            } catch {
                return;
            }

            if (sessionResponse.status === 401 || sessionResponse.status === 419) {
                const nowIso = new Date().toISOString();
                for (const item of pending) {
                    await putOutboxItem(db, {
                        ...item,
                        status: 'auth_required',
                        updatedAt: nowIso,
                    });
                }
                result.authRequired = true;
                options.onEvent?.({
                    type: 'form-builder:outbox-auth-required',
                    count: pending.length,
                });
                return;
            }

            const csrfHeaders = await resolveDefaultXsrfHeaders(options.readXsrfToken);

            for (const originalItem of pending) {
                if (options.signal?.aborted) {
                    return;
                }

                let item = originalItem;
                const decrypted = await decryptItemFromStorage(db, item);
                if (!decrypted || decrypted.contextToken.length === 0) {
                    options.onEvent?.({
                        type: 'form-builder:outbox-needs-client',
                        clientItemId: item.clientItemId,
                    });
                    continue;
                }

                let values = decrypted.values;
                const contextToken = decrypted.contextToken;
                const targetEndpoint =
                    item.endpoint && item.endpoint.length > 0
                        ? item.endpoint
                        : `/_form-builder/${encodeURIComponent(item.formKey)}/offline-submissions`;
                const safeSubmitUrl = isPlainSafeOriginUrl(targetEndpoint, options.allowedOrigin);
                if (!safeSubmitUrl) {
                    result.failed += 1;
                    continue;
                }

                // Upload deferred files incrementally, persisting placeholder replacements after each file.
                let uploadFailed = false;
                if (item.fileIds.length > 0) {
                    item = { ...item, status: 'uploading', updatedAt: new Date().toISOString() };
                    await putOutboxItem(db, item);
                }

                for (const localFileId of item.fileIds) {
                    const fileRecord = await getOutboxFile(db, localFileId);
                    if (!fileRecord) {
                        continue;
                    }

                    const placeholder = buildOfflineFilePlaceholder(localFileId);
                    if (typeof fileRecord.uploadedToken === 'string' && fileRecord.uploadedToken.length > 0) {
                        values = replaceOfflineFilePlaceholder(
                            values,
                            placeholder,
                            fileRecord.uploadedToken,
                        ) as Record<string, unknown>;
                        continue;
                    }

                    const safeUploadUrl = isPlainSafeOriginUrl(
                        fileRecord.uploadEndpoint ||
                            `/_form-builder/${encodeURIComponent(item.formKey)}/uploads/temp`,
                        options.allowedOrigin,
                    );
                    if (!safeUploadUrl) {
                        const nextItem: OfflineQueueItem = {
                            ...item,
                            status: 'needs_attention',
                            nextAttemptAt: null,
                            lastError: {
                                code: 'invalid_upload_url',
                                message: 'Deferred file upload endpoint is invalid.',
                            },
                            updatedAt: new Date().toISOString(),
                        };
                        await putOutboxItem(db, nextItem);
                        result.failed += 1;
                        options.onEvent?.({
                            type: 'form-builder:offline-replay-failed',
                            clientItemId: item.clientItemId,
                            status: 'needs_attention',
                            code: 'invalid_upload_url',
                        });
                        uploadFailed = true;
                        break;
                    }

                    const bytes = await resolveStoredFileBytes(db, item.ownerKey, fileRecord);
                    if (!bytes) {
                        const nextItem: OfflineQueueItem = {
                            ...item,
                            status: 'needs_attention',
                            nextAttemptAt: null,
                            lastError: {
                                code: 'missing_file_data',
                                message: 'Stored attachment data could not be read.',
                            },
                            updatedAt: new Date().toISOString(),
                        };
                        await putOutboxItem(db, nextItem);
                        result.failed += 1;
                        options.onEvent?.({
                            type: 'form-builder:offline-replay-failed',
                            clientItemId: item.clientItemId,
                            status: 'needs_attention',
                            code: 'missing_file_data',
                        });
                        uploadFailed = true;
                        break;
                    }

                    const actualSha = await sha256Hex(bytes);
                    const expectedSha = fileRecord.sha256 ? fileRecord.sha256.toLowerCase() : null;
                    if (expectedSha && actualSha && actualSha !== expectedSha) {
                        const nextItem: OfflineQueueItem = {
                            ...item,
                            status: 'needs_attention',
                            lastError: {
                                code: 'checksum_mismatch',
                                message: 'Stored file checksum did not match.',
                            },
                            updatedAt: new Date().toISOString(),
                        };
                        await putOutboxItem(db, nextItem);
                        result.failed += 1;
                        options.onEvent?.({
                            type: 'form-builder:offline-replay-failed',
                            clientItemId: item.clientItemId,
                            status: 'needs_attention',
                            code: 'checksum_mismatch',
                        });
                        uploadFailed = true;
                        break;
                    }

                    const formData = new FormData();
                    formData.append(
                        'file',
                        new Blob([bytes], { type: fileRecord.type || 'application/octet-stream' }),
                        fileRecord.name || 'upload.bin',
                    );
                    formData.append('field', fileRecord.field);
                    formData.append('client_item_id', item.clientItemId);
                    if (actualSha || expectedSha) {
                        formData.append('sha256', actualSha ?? expectedSha ?? '');
                    }

                    let uploadRes: Response;
                    try {
                        uploadRes = await doFetch(safeUploadUrl, {
                            method: 'POST',
                            credentials: 'same-origin',
                            headers: {
                                Accept: 'application/json',
                                [CONTEXT_TOKEN_HEADER]: contextToken,
                                [OFFLINE_REPLAY_HEADER]: '1',
                                ...csrfHeaders,
                            },
                            body: formData,
                            signal: options.signal,
                        });
                    } catch {
                        const attempts = item.attempts + 1;
                        await putOutboxItem(db, {
                            ...item,
                            status: 'retry_wait',
                            attempts,
                            nextAttemptAt: computeNextAttemptIso(attempts, backoff),
                            updatedAt: new Date().toISOString(),
                        });
                        result.failed += 1;
                        uploadFailed = true;
                        break;
                    }

                    if (!uploadRes.ok) {
                        const errJson = (await uploadRes.json().catch(() => null)) as Record<string, unknown> | null;
                        const errCode = typeof errJson?.code === 'string' ? errJson.code : null;
                        const mappedStatus = mapHttpResponseToStatus(uploadRes.status, errCode);
                        const attempts = item.attempts + 1;
                        await putOutboxItem(db, {
                            ...item,
                            status: mappedStatus,
                            attempts,
                            nextAttemptAt:
                                mappedStatus === 'retry_wait'
                                    ? computeNextAttemptIso(attempts, backoff)
                                    : null,
                            lastError: {
                                code: errCode ?? `http_${uploadRes.status}`,
                                message:
                                    typeof errJson?.message === 'string'
                                        ? errJson.message
                                        : 'Deferred file upload failed.',
                            },
                            updatedAt: new Date().toISOString(),
                        });
                        result.failed += 1;
                        options.onEvent?.({
                            type: 'form-builder:offline-replay-failed',
                            clientItemId: item.clientItemId,
                            status: mappedStatus,
                            code: errCode ?? `http_${uploadRes.status}`,
                        });
                        if (mappedStatus === 'auth_required') {
                            result.authRequired = true;
                            return;
                        }
                        uploadFailed = true;
                        break;
                    }

                    const uploadJson = (await uploadRes.json().catch(() => null)) as Record<string, unknown> | null;
                    const tempToken = typeof uploadJson?.token === 'string' ? uploadJson.token : '';
                    if (!tempToken) {
                        const attempts = item.attempts + 1;
                        await putOutboxItem(db, {
                            ...item,
                            status: 'retry_wait',
                            attempts,
                            nextAttemptAt: computeNextAttemptIso(attempts, backoff),
                            lastError: {
                                code: 'missing_upload_token',
                                message: 'Deferred file upload did not return a valid token.',
                            },
                            updatedAt: new Date().toISOString(),
                        });
                        result.failed += 1;
                        options.onEvent?.({
                            type: 'form-builder:offline-replay-failed',
                            clientItemId: item.clientItemId,
                            status: 'retry_wait',
                            code: 'missing_upload_token',
                        });
                        uploadFailed = true;
                        break;
                    }

                    await putOutboxFile(db, { ...fileRecord, uploadedToken: tempToken });
                    values = replaceOfflineFilePlaceholder(
                        values,
                        placeholder,
                        tempToken,
                    ) as Record<string, unknown>;

                    const persistedItem = await encryptItemForStorage(
                        db,
                        {
                            ...item,
                            values,
                            contextToken,
                            updatedAt: new Date().toISOString(),
                        },
                        item.encrypted === true,
                    );
                    item = persistedItem;
                    await putOutboxItem(db, item);
                }

                if (uploadFailed) {
                    continue;
                }

                item = { ...item, status: 'submitting', updatedAt: new Date().toISOString() };
                await putOutboxItem(db, item);

                let response: Response;
                try {
                    response = await doFetch(safeSubmitUrl, {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: {
                            Accept: 'application/json',
                            'Content-Type': 'application/json',
                            [CONTEXT_TOKEN_HEADER]: contextToken,
                            [OFFLINE_REPLAY_HEADER]: '1',
                            ...csrfHeaders,
                        },
                        body: JSON.stringify({
                            contextToken,
                            idempotencyKey: item.idempotencyKey,
                            clientItemId: item.clientItemId,
                            clientCapturedAt: item.capturedAt,
                            schemaHash: item.schemaHash,
                            values,
                        }),
                        signal: options.signal,
                    });
                } catch {
                    const attempts = item.attempts + 1;
                    await putOutboxItem(db, {
                        ...item,
                        status: 'retry_wait',
                        attempts,
                        nextAttemptAt: computeNextAttemptIso(attempts, backoff),
                        updatedAt: new Date().toISOString(),
                    });
                    result.failed += 1;
                    continue;
                }

                const json = (await response.json().catch(() => null)) as Record<string, unknown> | null;
                const code = typeof json?.code === 'string' ? json.code : null;
                const nextStatus = mapHttpResponseToStatus(response.status, code);
                const serverReference =
                    typeof json?.reference === 'string' ? json.reference : item.serverReference;
                const replayed = json?.replayed === true;
                const attempts = item.attempts + 1;

                await putOutboxItem(db, {
                    ...item,
                    status: nextStatus,
                    attempts,
                    nextAttemptAt:
                        nextStatus === 'retry_wait'
                            ? computeNextAttemptIso(attempts, backoff)
                            : null,
                    serverReference: serverReference ?? null,
                    lastError:
                        nextStatus === 'submitted'
                            ? null
                            : {
                                  code: code ?? `http_${response.status}`,
                                  message:
                                      typeof json?.message === 'string'
                                          ? json.message
                                          : 'Offline replay failed.',
                                  fieldErrors: extractFieldErrors(json),
                                  conflicts: extractConflicts(json),
                              },
                    updatedAt: new Date().toISOString(),
                });

                if (nextStatus === 'submitted') {
                    result.replayed += 1;
                    options.onEvent?.({
                        type: 'form-builder:offline-replayed',
                        clientItemId: item.clientItemId,
                        status: nextStatus,
                        serverReference: serverReference ?? null,
                        replayed,
                    });
                } else {
                    result.failed += 1;
                    options.onEvent?.({
                        type: 'form-builder:offline-replay-failed',
                        clientItemId: item.clientItemId,
                        status: nextStatus,
                        code,
                    });
                    if (nextStatus === 'auth_required') {
                        result.authRequired = true;
                        return;
                    }
                }
            }
        } finally {
            db.close();
        }
    });

    if (!acquired) {
        result.skippedLocked = true;
    }

    return result;
}
