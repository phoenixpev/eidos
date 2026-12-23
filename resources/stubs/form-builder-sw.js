/**
 * Eidos Form Builder — Zero-dependency Service Worker Offline Outbox Helper.
 *
 * Compatible with the `eidos_form_builder_autosave` IndexedDB database (v2):
 *   - v1 store preserved: `autosaves`
 *   - v2 stores added: `outbox` (keyPath: `clientItemId`),
 *                      `outbox_files` (keyPath: `localFileId`),
 *                      `keys` (keyPath: `ownerKey`)
 *
 * Security invariants:
 *   - Strictly enforces same-origin URLs (no cross-origin requests, no userinfo).
 *   - Never logs field values, tokens, cookies, or secrets.
 *   - Never uses eval() or dynamic code execution.
 */

export const OUTBOX_DB_NAME = 'eidos_form_builder_autosave';
export const OUTBOX_DB_VERSION = 2;
export const OUTBOX_SYNC_TAG = 'form-builder-outbox';

const AUTOSAVE_STORE = 'autosaves';
const OUTBOX_STORE = 'outbox';
const OUTBOX_FILES_STORE = 'outbox_files';
const KEYS_STORE = 'keys';

const OFFLINE_FILE_PREFIX = 'offline-file:';

/**
 * Validate and resolve a URL strictly against the allowed origin.
 *
 * @param {string} rawUrl
 * @param {string} allowedOrigin
 * @returns {string|null}
 */
function resolveSameOriginUrl(rawUrl, allowedOrigin) {
    if (typeof rawUrl !== 'string' || rawUrl.trim() === '' || typeof allowedOrigin !== 'string' || allowedOrigin === '') {
        return null;
    }

    try {
        const expected = new URL(allowedOrigin);
        if (expected.protocol !== 'https:' && expected.protocol !== 'http:') {
            return null;
        }

        const parsed = new URL(rawUrl, expected.origin);
        if (parsed.protocol !== 'https:' && parsed.protocol !== 'http:') {
            return null;
        }

        if (parsed.username !== '' || parsed.password !== '') {
            return null;
        }

        if (parsed.origin !== expected.origin) {
            return null;
        }

        return parsed.toString();
    } catch {
        return null;
    }
}

/**
 * Open the `eidos_form_builder_autosave` database at v2 while preserving v1 `autosaves`.
 *
 * @param {IDBFactory} idb
 * @param {string} dbName
 * @param {number} dbVersion
 * @returns {Promise<IDBDatabase>}
 */
function openOutboxDatabase(idb, dbName, dbVersion) {
    return new Promise((resolve, reject) => {
        const request = idb.open(dbName, dbVersion);

        request.onupgradeneeded = () => {
            const db = request.result;
            if (!db.objectStoreNames.contains(AUTOSAVE_STORE)) {
                db.createObjectStore(AUTOSAVE_STORE, { keyPath: 'key' });
            }
            if (!db.objectStoreNames.contains(OUTBOX_STORE)) {
                db.createObjectStore(OUTBOX_STORE, { keyPath: 'clientItemId' });
            }
            if (!db.objectStoreNames.contains(OUTBOX_FILES_STORE)) {
                db.createObjectStore(OUTBOX_FILES_STORE, { keyPath: 'localFileId' });
            }
            if (!db.objectStoreNames.contains(KEYS_STORE)) {
                db.createObjectStore(KEYS_STORE, { keyPath: 'ownerKey' });
            }
        };

        request.onsuccess = () => resolve(request.result);
        request.onerror = () => reject(request.error ?? new Error('Unable to open outbox database.'));
        request.onblocked = () => reject(new Error('Outbox database upgrade was blocked.'));
    });
}

/**
 * @param {IDBDatabase} db
 * @param {string} storeName
 * @returns {Promise<Array<Record<string, unknown>>>}
 */
function readAllRecords(db, storeName) {
    return new Promise((resolve, reject) => {
        const tx = db.transaction(storeName, 'readonly');
        const store = tx.objectStore(storeName);
        const request = store.getAll();

        request.onsuccess = () => resolve(Array.isArray(request.result) ? request.result : []);
        request.onerror = () => reject(request.error ?? new Error('Unable to read outbox records.'));
    });
}

/**
 * @param {IDBDatabase} db
 * @param {string} storeName
 * @param {IDBValidKey} key
 * @returns {Promise<Record<string, unknown>|null>}
 */
function readRecord(db, storeName, key) {
    return new Promise((resolve, reject) => {
        const tx = db.transaction(storeName, 'readonly');
        const store = tx.objectStore(storeName);
        const request = store.get(key);

        request.onsuccess = () => resolve(request.result && typeof request.result === 'object' ? request.result : null);
        request.onerror = () => reject(request.error ?? new Error('Unable to read outbox record.'));
    });
}

/**
 * @param {IDBDatabase} db
 * @param {string} storeName
 * @param {Record<string, unknown>} value
 * @returns {Promise<void>}
 */
function putRecord(db, storeName, value) {
    return new Promise((resolve, reject) => {
        const tx = db.transaction(storeName, 'readwrite');
        tx.objectStore(storeName).put(value);
        tx.oncomplete = () => resolve();
        tx.onerror = () => reject(tx.error ?? new Error('Unable to persist outbox record.'));
    });
}

/**
 * Compute lowercase hex SHA-256 digest when WebCrypto is available.
 *
 * @param {ArrayBuffer} buffer
 * @returns {Promise<string|null>}
 */
async function sha256Hex(buffer) {
    if (!globalThis.crypto?.subtle) {
        return null;
    }

    const digest = await globalThis.crypto.subtle.digest('SHA-256', buffer);
    const bytes = new Uint8Array(digest);
    let hex = '';
    for (let i = 0; i < bytes.length; i++) {
        hex += bytes[i].toString(16).padStart(2, '0');
    }

    return hex;
}

/**
 * Decrypt an AES-GCM encrypted payload stored inside IndexedDB using the non-extractable owner key.
 *
 * @param {IDBDatabase} db
 * @param {string} ownerKey
 * @param {{ iv: ArrayBuffer|Uint8Array, ciphertext: ArrayBuffer|Uint8Array }} encrypted
 * @returns {Promise<unknown|null>}
 */
async function decryptPayload(db, ownerKey, encrypted) {
    if (!globalThis.crypto?.subtle || !ownerKey) {
        return null;
    }

    const keyRecord = await readRecord(db, KEYS_STORE, ownerKey);
    const cryptoKey = keyRecord?.key;
    if (!cryptoKey) {
        return null;
    }

    const iv = encrypted.iv instanceof Uint8Array ? encrypted.iv : new Uint8Array(encrypted.iv);
    const ciphertext = encrypted.ciphertext instanceof Uint8Array ? encrypted.ciphertext : new Uint8Array(encrypted.ciphertext);
    const plaintext = await globalThis.crypto.subtle.decrypt({ name: 'AES-GCM', iv }, cryptoKey, ciphertext);

    return JSON.parse(new TextDecoder().decode(plaintext));
}

/**
 * Decrypt an AES-GCM encrypted file blob when encrypted at rest.
 *
 * @param {IDBDatabase} db
 * @param {string} ownerKey
 * @param {Record<string, unknown>} fileRecord
 * @returns {Promise<ArrayBuffer|null>}
 */
async function resolveFileBytes(db, ownerKey, fileRecord) {
    const rawBlob = fileRecord.blob;
    if (fileRecord.encrypted === true && fileRecord.iv && (rawBlob instanceof ArrayBuffer || ArrayBuffer.isView(rawBlob))) {
        if (!globalThis.crypto?.subtle || !ownerKey) {
            return null;
        }

        const keyRecord = await readRecord(db, KEYS_STORE, ownerKey);
        if (!keyRecord?.key) {
            return null;
        }

        const iv = fileRecord.iv instanceof Uint8Array ? fileRecord.iv : new Uint8Array(fileRecord.iv);
        return globalThis.crypto.subtle.decrypt({ name: 'AES-GCM', iv }, keyRecord.key, rawBlob);
    }

    if (rawBlob instanceof ArrayBuffer) {
        return rawBlob;
    }

    if (rawBlob && typeof rawBlob.arrayBuffer === 'function') {
        return rawBlob.arrayBuffer();
    }

    return null;
}

/**
 * Replace `offline-file:{localFileId}` placeholders recursively with uploaded `tmp_` tokens.
 *
 * @param {unknown} value
 * @param {string} placeholder
 * @param {string} token
 * @returns {unknown}
 */
function replaceFilePlaceholder(value, placeholder, token) {
    if (value === placeholder) {
        return token;
    }

    if (Array.isArray(value)) {
        return value.map((entry) => replaceFilePlaceholder(entry, placeholder, token));
    }

    if (value && typeof value === 'object') {
        const next = {};
        for (const [k, v] of Object.entries(value)) {
            next[k] = replaceFilePlaceholder(v, placeholder, token);
        }
        return next;
    }

    return value;
}

/**
 * Read XSRF-TOKEN cookie inside supporting Service Workers via CookieStore API.
 *
 * @param {ServiceWorkerGlobalScope} swScope
 * @returns {Promise<string|null>}
 */
async function readXsrfToken(swScope) {
    if (!swScope?.cookieStore || typeof swScope.cookieStore.get !== 'function') {
        return null;
    }

    try {
        const cookie = await swScope.cookieStore.get('XSRF-TOKEN');
        return cookie && typeof cookie.value === 'string' && cookie.value !== ''
            ? decodeURIComponent(cookie.value)
            : null;
    } catch {
        return null;
    }
}

/**
 * Broadcast sanitized progress events (never values, headers, or tokens) to same-origin window clients.
 *
 * @param {ServiceWorkerGlobalScope} swScope
 * @param {string} allowedOrigin
 * @param {Record<string, unknown>} message
 * @returns {Promise<void>}
 */
async function notifyClients(swScope, allowedOrigin, message) {
    if (!swScope?.clients || typeof swScope.clients.matchAll !== 'function') {
        return;
    }

    try {
        const clients = await swScope.clients.matchAll({ type: 'window', includeUncontrolled: false });
        for (const client of clients) {
            if (typeof client.url === 'string' && resolveSameOriginUrl(client.url, allowedOrigin) !== null) {
                client.postMessage(message);
            }
        }
    } catch {
        // Notification broadcast is best-effort.
    }
}

/**
 * Map an HTTP status + error code to an `OfflineQueueStatus`.
 *
 * @param {number} status
 * @param {string|null} code
 * @returns {string}
 */
function mapResponseStatus(status, code) {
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

/**
 * Register Background Sync and message-triggered offline outbox replay on a Service Worker scope.
 *
 * @param {ServiceWorkerGlobalScope} swScope
 * @param {{
 *   dbName?: string,
 *   dbVersion?: number,
 *   syncTag?: string,
 *   sessionEndpoint?: string,
 *   allowedOrigin?: string,
 *   lockName?: string,
 *   notify?: boolean,
 * }} [options]
 * @returns {{ replayNow: () => Promise<void> }}
 */
export function registerFormBuilderOutbox(swScope, options = {}) {
    if (!swScope || typeof swScope.addEventListener !== 'function') {
        throw new TypeError('registerFormBuilderOutbox requires a valid ServiceWorkerGlobalScope.');
    }

    const dbName = typeof options.dbName === 'string' && options.dbName.trim() !== ''
        ? options.dbName.trim()
        : OUTBOX_DB_NAME;
    const dbVersion = typeof options.dbVersion === 'number' && options.dbVersion >= OUTBOX_DB_VERSION
        ? options.dbVersion
        : OUTBOX_DB_VERSION;
    const syncTag = typeof options.syncTag === 'string' && options.syncTag.trim() !== ''
        ? options.syncTag.trim()
        : OUTBOX_SYNC_TAG;
    const allowedOrigin = typeof options.allowedOrigin === 'string' && options.allowedOrigin.trim() !== ''
        ? options.allowedOrigin.trim()
        : (swScope.location?.origin ?? '');
    const sessionEndpoint = typeof options.sessionEndpoint === 'string' && options.sessionEndpoint.trim() !== ''
        ? options.sessionEndpoint.trim()
        : '/_form-builder/session';
    const lockName = typeof options.lockName === 'string' && options.lockName.trim() !== ''
        ? options.lockName.trim()
        : OUTBOX_SYNC_TAG;
    const notifyEnabled = options.notify === true;

    async function executeReplay() {
        const idb = swScope.indexedDB ?? globalThis.indexedDB;
        if (!idb) {
            return;
        }

        const safeSessionUrl = resolveSameOriginUrl(sessionEndpoint, allowedOrigin);
        if (safeSessionUrl === null) {
            return;
        }

        let db;
        try {
            db = await openOutboxDatabase(idb, dbName, dbVersion);
        } catch {
            return;
        }

        try {
            const allItems = await readAllRecords(db, OUTBOX_STORE);
            const pending = allItems
                .filter((item) => item && (item.status === 'queued' || item.status === 'retry_wait'))
                .sort((a, b) => String(a.capturedAt ?? '').localeCompare(String(b.capturedAt ?? '')));

            if (pending.length === 0) {
                return;
            }

            let sessionResponse;
            try {
                sessionResponse = await fetch(safeSessionUrl, {
                    method: 'GET',
                    credentials: 'same-origin',
                    headers: { Accept: 'application/json' },
                });
            } catch {
                return;
            }

            if (sessionResponse.status === 401 || sessionResponse.status === 419) {
                const nowIso = new Date().toISOString();
                for (const item of pending) {
                    await putRecord(db, OUTBOX_STORE, {
                        ...item,
                        status: 'auth_required',
                        updatedAt: nowIso,
                    });
                }
                await notifyClients(swScope, allowedOrigin, {
                    type: 'form-builder:outbox-auth-required',
                    count: pending.length,
                });
                return;
            }

            const xsrfToken = await readXsrfToken(swScope);

            for (const rawItem of pending) {
                const clientItemId = typeof rawItem.clientItemId === 'string' ? rawItem.clientItemId : '';
                if (!clientItemId) {
                    continue;
                }

                let item = rawItem;
                let values = item.values && typeof item.values === 'object' ? item.values : {};
                let contextToken = typeof item.contextToken === 'string' ? item.contextToken : '';
                const ownerKey = typeof item.ownerKey === 'string' ? item.ownerKey : '';

                if (item.encrypted === true && item.encryptedPayload && typeof item.encryptedPayload === 'object') {
                    const decrypted = await decryptPayload(db, ownerKey, item.encryptedPayload);
                    if (!decrypted || typeof decrypted !== 'object') {
                        await notifyClients(swScope, allowedOrigin, {
                            type: 'form-builder:outbox-needs-client',
                            clientItemId,
                        });
                        continue;
                    }
                    values = decrypted.values && typeof decrypted.values === 'object' ? decrypted.values : values;
                    contextToken = typeof decrypted.contextToken === 'string' ? decrypted.contextToken : contextToken;
                }

                const targetEndpoint = typeof item.endpoint === 'string' && item.endpoint !== ''
                    ? item.endpoint
                    : `/_form-builder/${encodeURIComponent(String(item.formKey ?? ''))}/offline-submissions`;
                const safeSubmitUrl = resolveSameOriginUrl(targetEndpoint, allowedOrigin);
                if (safeSubmitUrl === null || contextToken === '') {
                    continue;
                }

                // Upload deferred files incrementally, persisting placeholder swaps after each upload.
                const fileIds = Array.isArray(item.fileIds) ? item.fileIds : [];
                let uploadFailed = false;
                for (const localFileId of fileIds) {
                    if (typeof localFileId !== 'string' || localFileId === '') {
                        continue;
                    }

                    const fileRecord = await readRecord(db, OUTBOX_FILES_STORE, localFileId);
                    if (!fileRecord) {
                        continue;
                    }

                    // Resume safely: always swap previously uploaded tokens into decrypted/in-memory values.
                    if (typeof fileRecord.uploadedToken === 'string' && fileRecord.uploadedToken !== '') {
                        values = replaceFilePlaceholder(values, `${OFFLINE_FILE_PREFIX}${localFileId}`, fileRecord.uploadedToken);
                        continue;
                    }

                    const uploadEndpoint = typeof fileRecord.uploadEndpoint === 'string' && fileRecord.uploadEndpoint !== ''
                        ? fileRecord.uploadEndpoint
                        : `/_form-builder/${encodeURIComponent(String(item.formKey ?? ''))}/uploads/temp`;
                    const safeUploadUrl = resolveSameOriginUrl(uploadEndpoint, allowedOrigin);
                    if (safeUploadUrl === null) {
                        uploadFailed = true;
                        break;
                    }

                    const bytes = await resolveFileBytes(db, ownerKey, fileRecord);
                    if (!bytes) {
                        uploadFailed = true;
                        break;
                    }

                    const expectedSha = typeof fileRecord.sha256 === 'string' ? fileRecord.sha256.toLowerCase() : '';
                    const actualSha = await sha256Hex(bytes);
                    if (expectedSha && actualSha && actualSha !== expectedSha) {
                        await putRecord(db, OUTBOX_STORE, {
                            ...item,
                            status: 'needs_attention',
                            lastError: { code: 'checksum_mismatch', message: 'Stored file checksum mismatch.' },
                            updatedAt: new Date().toISOString(),
                        });
                        uploadFailed = true;
                        break;
                    }

                    const formData = new FormData();
                    formData.append('file', new Blob([bytes], { type: String(fileRecord.type ?? 'application/octet-stream') }), String(fileRecord.name ?? 'upload.bin'));
                    formData.append('field', String(fileRecord.field ?? ''));
                    formData.append('client_item_id', clientItemId);
                    if (actualSha || expectedSha) {
                        formData.append('sha256', actualSha ?? expectedSha);
                    }

                    const uploadHeaders = {
                        Accept: 'application/json',
                        'X-Form-Context-Token': contextToken,
                        'X-Form-Builder-Offline-Replay': '1',
                    };
                    if (xsrfToken !== null) {
                        uploadHeaders['X-XSRF-TOKEN'] = xsrfToken;
                    }

                    let uploadRes;
                    try {
                        uploadRes = await fetch(safeUploadUrl, {
                            method: 'POST',
                            credentials: 'same-origin',
                            headers: uploadHeaders,
                            body: formData,
                        });
                    } catch {
                        uploadFailed = true;
                        break;
                    }

                    if (!uploadRes.ok) {
                        const errJson = await uploadRes.json().catch(() => null);
                        const errCode = errJson && typeof errJson.code === 'string' ? errJson.code : null;
                        await putRecord(db, OUTBOX_STORE, {
                            ...item,
                            status: mapResponseStatus(uploadRes.status, errCode),
                            lastError: { code: errCode ?? `http_${uploadRes.status}`, message: 'Deferred file upload failed.' },
                            updatedAt: new Date().toISOString(),
                        });
                        uploadFailed = true;
                        break;
                    }

                    const uploaded = await uploadRes.json().catch(() => null);
                    const tempToken = uploaded && typeof uploaded.token === 'string' ? uploaded.token : '';
                    if (tempToken === '') {
                        uploadFailed = true;
                        break;
                    }

                    await putRecord(db, OUTBOX_FILES_STORE, { ...fileRecord, uploadedToken: tempToken });
                    values = replaceFilePlaceholder(values, `${OFFLINE_FILE_PREFIX}${localFileId}`, tempToken);
                    if (item.encrypted !== true) {
                        item = { ...item, values, updatedAt: new Date().toISOString() };
                        await putRecord(db, OUTBOX_STORE, item);
                    }
                }

                if (uploadFailed) {
                    continue;
                }

                const submitHeaders = {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-Form-Context-Token': contextToken,
                    'X-Form-Builder-Offline-Replay': '1',
                };
                if (xsrfToken !== null) {
                    submitHeaders['X-XSRF-TOKEN'] = xsrfToken;
                }

                let response;
                try {
                    response = await fetch(safeSubmitUrl, {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: submitHeaders,
                        body: JSON.stringify({
                            contextToken,
                            idempotencyKey: item.idempotencyKey,
                            clientItemId,
                            clientCapturedAt: item.capturedAt ?? null,
                            schemaHash: item.schemaHash ?? null,
                            values,
                        }),
                    });
                } catch {
                    await putRecord(db, OUTBOX_STORE, {
                        ...item,
                        status: 'retry_wait',
                        attempts: (typeof item.attempts === 'number' ? item.attempts : 0) + 1,
                        updatedAt: new Date().toISOString(),
                    });
                    continue;
                }

                const json = await response.json().catch(() => null);
                const code = json && typeof json.code === 'string' ? json.code : null;
                const nextStatus = mapResponseStatus(response.status, code);
                const serverReference = json && typeof json.reference === 'string' ? json.reference : null;
                const replayed = Boolean(json && json.replayed === true);

                await putRecord(db, OUTBOX_STORE, {
                    ...item,
                    status: nextStatus,
                    attempts: (typeof item.attempts === 'number' ? item.attempts : 0) + 1,
                    serverReference: serverReference ?? item.serverReference ?? null,
                    lastError: nextStatus === 'submitted'
                        ? null
                        : {
                            code: code ?? `http_${response.status}`,
                            message: json && typeof json.message === 'string' ? json.message : 'Offline replay failed.',
                        },
                    updatedAt: new Date().toISOString(),
                });

                await notifyClients(swScope, allowedOrigin, {
                    type: nextStatus === 'submitted' ? 'form-builder:offline-replayed' : 'form-builder:offline-replay-failed',
                    clientItemId,
                    status: nextStatus,
                    serverReference,
                    replayed,
                    code,
                });

                if (nextStatus === 'auth_required') {
                    return;
                }

                if (
                    nextStatus === 'submitted'
                    && notifyEnabled
                    && swScope.Notification?.permission === 'granted'
                    && swScope.registration
                    && typeof swScope.registration.showNotification === 'function'
                ) {
                    await swScope.registration.showNotification('Submission sent', {
                        body: serverReference ? `Reference: ${serverReference}` : 'Your queued form submission was sent.',
                        tag: `form-builder-outbox-${clientItemId}`,
                    });
                }
            }
        } finally {
            db.close();
        }
    }

    async function replayNow() {
        const locks = globalThis.navigator?.locks;
        if (locks && typeof locks.request === 'function') {
            await locks.request(lockName, { ifAvailable: true }, async (lock) => {
                if (!lock) {
                    return;
                }
                await executeReplay();
            });
            return;
        }

        await executeReplay();
    }

    swScope.addEventListener('sync', (event) => {
        if (event && event.tag === syncTag && typeof event.waitUntil === 'function') {
            event.waitUntil(replayNow());
        }
    });

    swScope.addEventListener('message', (event) => {
        if (!event || !event.data || typeof event.data !== 'object') {
            return;
        }

        if (allowedOrigin === '' || event.origin !== allowedOrigin) {
            return;
        }

        if (event.data.type === 'form-builder:outbox-replay' && typeof event.waitUntil === 'function') {
            event.waitUntil(replayNow());
        }
    });

    return { replayNow };
}
