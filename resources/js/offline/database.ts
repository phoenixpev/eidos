import type {
    OfflineCryptoKeyRecord,
    OfflineFileRecord,
    OfflineQueueItem,
} from '../types/offline';
import {
    AUTOSAVE_STORE_NAME,
    KEYS_STORE_NAME,
    OUTBOX_DB_NAME,
    OUTBOX_DB_VERSION,
    OUTBOX_FILES_STORE_NAME,
    OUTBOX_STORE_NAME,
    SUBMITTED_RETENTION_MS,
} from './schema';
import {
    decryptBytes,
    decryptJsonPayload,
    encryptBytes,
    encryptJsonPayload,
    generateNonExtractableKey,
    hasWebCrypto,
    toOwnedUint8Array,
} from './crypto';

export interface OpenOutboxDbOptions {
    dbName?: string;
    dbVersion?: number;
    indexedDb?: IDBFactory | null;
}

export interface DecryptedOfflinePayload {
    values: Record<string, unknown>;
    contextToken: string;
}

function resolveFactory(explicit?: IDBFactory | null): IDBFactory | null {
    if (explicit !== undefined) {
        return explicit;
    }
    if (typeof globalThis === 'undefined') {
        return null;
    }
    try {
        return globalThis.indexedDB ?? null;
    } catch {
        return null;
    }
}

/**
 * Opens the shared `eidos_form_builder_autosave` database at v2 while preserving
 * the v1 `autosaves` store and creating `outbox`, `outbox_files`, and `keys`.
 */
export function openOutboxDb(options: OpenOutboxDbOptions = {}): Promise<IDBDatabase> {
    const factory = resolveFactory(options.indexedDb);
    if (!factory) {
        return Promise.reject(new Error('IndexedDB is not available in this environment.'));
    }

    const dbName =
        typeof options.dbName === 'string' && options.dbName.trim().length > 0
            ? options.dbName.trim()
            : OUTBOX_DB_NAME;
    const dbVersion =
        typeof options.dbVersion === 'number' && options.dbVersion >= OUTBOX_DB_VERSION
            ? options.dbVersion
            : OUTBOX_DB_VERSION;

    return new Promise<IDBDatabase>((resolve, reject) => {
        let request: IDBOpenDBRequest;
        try {
            request = factory.open(dbName, dbVersion);
        } catch (error) {
            reject(
                error instanceof Error
                    ? error
                    : new Error('Unable to open offline outbox database.'),
            );
            return;
        }

        request.onupgradeneeded = () => {
            const db = request.result;
            if (!db.objectStoreNames.contains(AUTOSAVE_STORE_NAME)) {
                db.createObjectStore(AUTOSAVE_STORE_NAME, { keyPath: 'key' });
            }
            if (!db.objectStoreNames.contains(OUTBOX_STORE_NAME)) {
                db.createObjectStore(OUTBOX_STORE_NAME, { keyPath: 'clientItemId' });
            }
            if (!db.objectStoreNames.contains(OUTBOX_FILES_STORE_NAME)) {
                db.createObjectStore(OUTBOX_FILES_STORE_NAME, { keyPath: 'localFileId' });
            }
            if (!db.objectStoreNames.contains(KEYS_STORE_NAME)) {
                db.createObjectStore(KEYS_STORE_NAME, { keyPath: 'ownerKey' });
            }
        };

        request.onsuccess = () => {
            const db = request.result;
            db.onversionchange = () => {
                db.close();
            };
            resolve(db);
        };

        request.onerror = () => {
            reject(request.error ?? new Error('Unable to open offline outbox database.'));
        };

        request.onblocked = () => {
            reject(new Error('Offline outbox database upgrade was blocked by another tab.'));
        };
    });
}

function getAll<T>(db: IDBDatabase, storeName: string): Promise<T[]> {
    return new Promise<T[]>((resolve, reject) => {
        const tx = db.transaction(storeName, 'readonly');
        const req = tx.objectStore(storeName).getAll();
        req.onsuccess = () => {
            resolve(Array.isArray(req.result) ? (req.result as T[]) : []);
        };
        req.onerror = () => {
            reject(req.error ?? new Error(`Failed reading records from ${storeName}.`));
        };
    });
}

function getOne<T>(db: IDBDatabase, storeName: string, key: IDBValidKey): Promise<T | null> {
    return new Promise<T | null>((resolve, reject) => {
        const tx = db.transaction(storeName, 'readonly');
        const req = tx.objectStore(storeName).get(key);
        req.onsuccess = () => {
            resolve(req.result !== undefined && req.result !== null ? (req.result as T) : null);
        };
        req.onerror = () => {
            reject(req.error ?? new Error(`Failed reading record from ${storeName}.`));
        };
    });
}

function putOne<T>(db: IDBDatabase, storeName: string, value: T): Promise<void> {
    return new Promise<void>((resolve, reject) => {
        const tx = db.transaction(storeName, 'readwrite');
        tx.objectStore(storeName).put(value);
        tx.oncomplete = () => resolve();
        tx.onerror = () => reject(tx.error ?? new Error(`Failed persisting record to ${storeName}.`));
        tx.onabort = () => reject(tx.error ?? new Error(`Transaction aborted writing to ${storeName}.`));
    });
}

function deleteOne(db: IDBDatabase, storeName: string, key: IDBValidKey): Promise<void> {
    return new Promise<void>((resolve, reject) => {
        const tx = db.transaction(storeName, 'readwrite');
        tx.objectStore(storeName).delete(key);
        tx.oncomplete = () => resolve();
        tx.onerror = () => reject(tx.error ?? new Error(`Failed deleting record from ${storeName}.`));
        tx.onabort = () => reject(tx.error ?? new Error(`Transaction aborted deleting from ${storeName}.`));
    });
}

export async function listOutboxItems(
    db: IDBDatabase,
    ownerKey?: string | null,
): Promise<OfflineQueueItem[]> {
    const items = await getAll<OfflineQueueItem>(db, OUTBOX_STORE_NAME);
    const filtered =
        typeof ownerKey === 'string' && ownerKey.length > 0
            ? items.filter((item) => item && item.ownerKey === ownerKey)
            : items.filter((item): item is OfflineQueueItem => Boolean(item));
    return filtered.sort((a, b) => a.capturedAt.localeCompare(b.capturedAt));
}

export function getOutboxItem(
    db: IDBDatabase,
    clientItemId: string,
): Promise<OfflineQueueItem | null> {
    return getOne<OfflineQueueItem>(db, OUTBOX_STORE_NAME, clientItemId);
}

export function putOutboxItem(db: IDBDatabase, item: OfflineQueueItem): Promise<void> {
    return putOne(db, OUTBOX_STORE_NAME, item);
}

export function deleteOutboxItem(db: IDBDatabase, clientItemId: string): Promise<void> {
    return deleteOne(db, OUTBOX_STORE_NAME, clientItemId);
}

export function getOutboxFile(
    db: IDBDatabase,
    localFileId: string,
): Promise<OfflineFileRecord | null> {
    return getOne<OfflineFileRecord>(db, OUTBOX_FILES_STORE_NAME, localFileId);
}

export function putOutboxFile(db: IDBDatabase, file: OfflineFileRecord): Promise<void> {
    return putOne(db, OUTBOX_FILES_STORE_NAME, file);
}

export function deleteOutboxFile(db: IDBDatabase, localFileId: string): Promise<void> {
    return deleteOne(db, OUTBOX_FILES_STORE_NAME, localFileId);
}

export async function deleteOutboxFilesForItem(
    db: IDBDatabase,
    item: Pick<OfflineQueueItem, 'clientItemId' | 'fileIds'>,
): Promise<void> {
    for (const fileId of item.fileIds) {
        await deleteOutboxFile(db, fileId);
    }
}

export function getCryptoKeyRecord(
    db: IDBDatabase,
    ownerKey: string,
): Promise<OfflineCryptoKeyRecord | null> {
    return getOne<OfflineCryptoKeyRecord>(db, KEYS_STORE_NAME, ownerKey);
}

export async function getOrCreateOwnerCryptoKey(
    db: IDBDatabase,
    ownerKey: string,
): Promise<CryptoKey | null> {
    if (!hasWebCrypto() || ownerKey.trim().length === 0) {
        return null;
    }

    const existing = await getCryptoKeyRecord(db, ownerKey);
    if (existing?.key) {
        return existing.key;
    }

    const key = await generateNonExtractableKey();
    await putOne<OfflineCryptoKeyRecord>(db, KEYS_STORE_NAME, {
        ownerKey,
        key,
        createdAt: new Date().toISOString(),
    });
    return key;
}

export async function encryptItemForStorage(
    db: IDBDatabase,
    item: OfflineQueueItem,
    encryptAtRest: boolean,
): Promise<OfflineQueueItem> {
    if (!encryptAtRest) {
        return { ...item, encrypted: false, encryptedPayload: null };
    }

    const key = await getOrCreateOwnerCryptoKey(db, item.ownerKey);
    if (!key) {
        return { ...item, encrypted: false, encryptedPayload: null };
    }

    const encryptedPayload = await encryptJsonPayload(key, {
        values: item.values,
        contextToken: item.contextToken,
    });

    return {
        ...item,
        values: {},
        contextToken: '',
        encrypted: true,
        encryptedPayload,
    };
}

export async function decryptItemFromStorage(
    db: IDBDatabase,
    item: OfflineQueueItem,
): Promise<DecryptedOfflinePayload | null> {
    if (item.encrypted !== true || !item.encryptedPayload) {
        return {
            values: item.values,
            contextToken: item.contextToken,
        };
    }

    const keyRecord = await getCryptoKeyRecord(db, item.ownerKey);
    if (!keyRecord?.key) {
        return null;
    }

    const decrypted = await decryptJsonPayload<Partial<DecryptedOfflinePayload>>(
        keyRecord.key,
        item.encryptedPayload,
    );

    return {
        values:
            decrypted.values !== null && typeof decrypted.values === 'object'
                ? decrypted.values
                : {},
        contextToken:
            typeof decrypted.contextToken === 'string' ? decrypted.contextToken : '',
    };
}

export async function prepareFileRecordForStorage(
    db: IDBDatabase,
    ownerKey: string,
    record: Omit<OfflineFileRecord, 'blob' | 'encrypted' | 'iv'> & { bytes: ArrayBuffer },
    encryptAtRest: boolean,
): Promise<OfflineFileRecord> {
    if (encryptAtRest) {
        const key = await getOrCreateOwnerCryptoKey(db, ownerKey);
        if (key) {
            const encrypted = await encryptBytes(key, record.bytes);
            return {
                localFileId: record.localFileId,
                clientItemId: record.clientItemId,
                formKey: record.formKey,
                field: record.field,
                name: record.name,
                type: record.type,
                size: record.size,
                sha256: record.sha256,
                uploadEndpoint: record.uploadEndpoint,
                blob: encrypted.ciphertext,
                encrypted: true,
                iv: encrypted.iv,
                uploadedToken: record.uploadedToken ?? null,
            };
        }
    }

    return {
        localFileId: record.localFileId,
        clientItemId: record.clientItemId,
        formKey: record.formKey,
        field: record.field,
        name: record.name,
        type: record.type,
        size: record.size,
        sha256: record.sha256,
        uploadEndpoint: record.uploadEndpoint,
        blob: new Blob([record.bytes], { type: record.type || 'application/octet-stream' }),
        encrypted: false,
        iv: null,
        uploadedToken: record.uploadedToken ?? null,
    };
}

export async function resolveStoredFileBytes(
    db: IDBDatabase,
    ownerKey: string,
    fileRecord: OfflineFileRecord,
): Promise<ArrayBuffer | null> {
    const raw = fileRecord.blob;
    if (raw === null) {
        return null;
    }

    if (fileRecord.encrypted === true && fileRecord.iv) {
        const keyRecord = await getCryptoKeyRecord(db, ownerKey);
        if (!keyRecord?.key) {
            return null;
        }
        const rawBytes =
            raw instanceof ArrayBuffer || ArrayBuffer.isView(raw)
                ? raw
                : typeof raw.arrayBuffer === 'function'
                  ? await raw.arrayBuffer()
                  : null;
        if (!rawBytes) {
            return null;
        }
        return decryptBytes(keyRecord.key, fileRecord.iv, rawBytes);
    }

    if (raw instanceof ArrayBuffer) {
        return raw;
    }

    if (ArrayBuffer.isView(raw)) {
        return toOwnedUint8Array(raw).buffer;
    }

    if (typeof raw.arrayBuffer === 'function') {
        return raw.arrayBuffer();
    }

    return null;
}

/**
 * Removes all queued outbox items, file blobs, and encryption key for the given owner
 * (used on logout or explicit wipe).
 */
export async function clearOwnerOutbox(db: IDBDatabase, ownerKey: string): Promise<number> {
    const items = await listOutboxItems(db, ownerKey);
    for (const item of items) {
        await deleteOutboxFilesForItem(db, item);
        await deleteOutboxItem(db, item.clientItemId);
    }
    if (ownerKey.trim().length > 0) {
        await deleteOne(db, KEYS_STORE_NAME, ownerKey);
    }
    return items.length;
}

/**
 * Automatically purges `submitted` items older than `retentionMs` (default 7 days).
 */
export async function purgeSubmittedOlderThan(
    db: IDBDatabase,
    retentionMs: number = SUBMITTED_RETENTION_MS,
    nowMs: number = Date.now(),
): Promise<number> {
    const items = await listOutboxItems(db);
    let removed = 0;
    for (const item of items) {
        if (item.status !== 'submitted') {
            continue;
        }
        const updatedMs = Date.parse(item.updatedAt || item.capturedAt);
        if (!Number.isNaN(updatedMs) && nowMs - updatedMs >= retentionMs) {
            await deleteOutboxFilesForItem(db, item);
            await deleteOutboxItem(db, item.clientItemId);
            removed += 1;
        }
    }
    return removed;
}
