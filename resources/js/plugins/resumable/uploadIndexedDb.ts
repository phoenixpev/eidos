import type {
    TempUploadWireStatus,
    UploadScanState,
} from '../../composables/useUploadStatus';

export type ResumableProtocol = 'tus' | 's3_multipart';

export interface TempUploadMeta {
    width?: number;
    height?: number;
    sha256?: string;
    duration_seconds?: number;
}

export interface TempUploadResponse {
    token: string;
    name: string;
    size: number;
    mime: string;
    previewUrl: string | null;
    status: TempUploadWireStatus;
    scan: UploadScanState;
    meta?: TempUploadMeta;
}

export interface ResumableSessionRecord {
    protocol: ResumableProtocol;
    id: string;
    uploadUrl?: string;
    fieldPath: string;
    formKey: string;
    fingerprint: string;
    createdAt: string;
    filename?: string;
    size?: number;
    lastPercent?: number;
}

export interface UploadIndexedDbRecord extends ResumableSessionRecord {
    key: string;
    blob?: Blob | null;
}

export interface UploadIndexedDbStoreOptions {
    dbName?: string;
    storeName?: string;
    indexedDb?: IDBFactory | null;
}

export interface UploadIndexedDbStore {
    buildKey: (formKey: string, fieldPath: string, fingerprint: string) => string;
    get: (key: string) => Promise<UploadIndexedDbRecord | null>;
    /** Upserts a record; omits `blob` to preserve any previously stored blob (pass `blob: null` to clear). */
    put: (record: UploadIndexedDbRecord) => Promise<void>;
    remove: (key: string) => Promise<void>;
    findByField: (formKey: string, fieldPath: string) => Promise<UploadIndexedDbRecord[]>;
    clear: () => Promise<void>;
    isUsingFallback: () => boolean;
    dispose: () => void;
}

export const UPLOAD_INDEXED_DB_NAME = 'fb-uploads' as const;
export const UPLOAD_INDEXED_DB_STORE = 'fb-uploads' as const;
export const UPLOAD_INDEXED_DB_BLOB_STORE = 'fb-upload-blobs' as const;
const DB_VERSION = 2;

interface StoredUploadBlobRecord {
    key: string;
    blob: Blob | null;
}

function isRecord(value: unknown): value is Record<string, unknown> {
    return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function isValidProtocol(value: unknown): value is ResumableProtocol {
    return value === 'tus' || value === 's3_multipart';
}

function isBlobLike(value: unknown): value is Blob {
    if (typeof Blob !== 'undefined' && value instanceof Blob) {
        return true;
    }
    return (
        isRecord(value) &&
        typeof value.size === 'number' &&
        typeof value.type === 'string' &&
        typeof value.slice === 'function'
    );
}

function isValidStoredBlobRecord(value: unknown): value is StoredUploadBlobRecord {
    if (!isRecord(value) || typeof value.key !== 'string' || !('blob' in value)) {
        return false;
    }
    return value.blob === null || isBlobLike(value.blob);
}

function stripBlob(record: UploadIndexedDbRecord): UploadIndexedDbRecord {
    const metadata: UploadIndexedDbRecord = { ...record };
    delete metadata.blob;
    return metadata;
}

function attachBlob(
    record: UploadIndexedDbRecord,
    blobRecord: unknown,
): UploadIndexedDbRecord {
    if (isValidStoredBlobRecord(blobRecord)) {
        return { ...record, blob: blobRecord.blob };
    }
    return record;
}

function isValidStoredRecord(value: unknown): value is UploadIndexedDbRecord {
    if (!isRecord(value)) {
        return false;
    }
    return (
        typeof value.key === 'string' &&
        isValidProtocol(value.protocol) &&
        typeof value.id === 'string' &&
        typeof value.fieldPath === 'string' &&
        typeof value.formKey === 'string' &&
        typeof value.fingerprint === 'string' &&
        typeof value.createdAt === 'string'
    );
}

function toHex(bytes: Uint8Array): string {
    let out = '';
    for (let i = 0; i < bytes.length; i += 1) {
        const byte = bytes[i] ?? 0;
        out += byte.toString(16).padStart(2, '0');
    }
    return out;
}

function fallbackDeterministicHash(input: string): string {
    let h1 = 0xdeadbeef ^ input.length;
    let h2 = 0x41c6ce57 ^ input.length;
    for (let i = 0; i < input.length; i += 1) {
        const ch = input.charCodeAt(i);
        h1 = Math.imul(h1 ^ ch, 2654435761);
        h2 = Math.imul(h2 ^ ch, 1597334677);
    }
    h1 = Math.imul(h1 ^ (h1 >>> 16), 2246822507) ^ Math.imul(h2 ^ (h2 >>> 13), 3266489909);
    h2 = Math.imul(h2 ^ (h2 >>> 16), 2246822507) ^ Math.imul(h1 ^ (h1 >>> 13), 3266489909);
    return (
        (h2 >>> 0).toString(16).padStart(8, '0') +
        (h1 >>> 0).toString(16).padStart(8, '0')
    );
}

/**
 * Computes `sha256(name|size|lastModified|type)` via WebCrypto when available,
 * falling back to a deterministic local digest if `crypto.subtle` is absent.
 */
export async function computeFileFingerprint(
    file: Pick<File, 'name' | 'size' | 'lastModified' | 'type'>,
): Promise<string> {
    const raw = `${file.name}|${file.size}|${file.lastModified}|${file.type}`;
    const subtle = typeof globalThis !== 'undefined' ? globalThis.crypto?.subtle : undefined;
    if (subtle && typeof subtle.digest === 'function' && typeof TextEncoder !== 'undefined') {
        const encoded = new TextEncoder().encode(raw);
        const digest = await subtle.digest('SHA-256', encoded);
        return toHex(new Uint8Array(digest));
    }
    return `fallback-${file.size}-${fallbackDeterministicHash(raw)}`;
}

export function buildUploadStoreKey(
    formKey: string,
    fieldPath: string,
    fingerprint: string,
): string {
    return `${formKey}::${fieldPath}::${fingerprint}`;
}

function resolveIndexedDbFactory(explicit?: IDBFactory | null): IDBFactory | null {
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
 * Creates a session record store backed by IndexedDB (`fb-uploads` for metadata,
 * `fb-upload-blobs` for blob payloads), degrading gracefully to isolated in-memory
 * Maps when IndexedDB is unavailable.
 */
export function createUploadIndexedDbStore(
    options: UploadIndexedDbStoreOptions = {},
): UploadIndexedDbStore {
    const dbName = options.dbName ?? UPLOAD_INDEXED_DB_NAME;
    const storeName = options.storeName ?? UPLOAD_INDEXED_DB_STORE;
    const blobStoreName = UPLOAD_INDEXED_DB_BLOB_STORE;
    const memory = new Map<string, UploadIndexedDbRecord>();
    const memoryBlobs = new Map<string, Blob | null>();

    let factory = resolveIndexedDbFactory(options.indexedDb);
    let useFallback = factory === null;
    let dbPromise: Promise<IDBDatabase | null> | null = null;
    let openedDb: IDBDatabase | null = null;

    function readMemoryRecord(key: string): UploadIndexedDbRecord | null {
        const entry = memory.get(key);
        if (!entry) {
            return null;
        }
        return memoryBlobs.has(key)
            ? { ...entry, blob: memoryBlobs.get(key) ?? null }
            : { ...entry };
    }

    function readMemoryByField(formKey: string, fieldPath: string): UploadIndexedDbRecord[] {
        const results: UploadIndexedDbRecord[] = [];
        for (const entry of memory.values()) {
            if (entry.formKey === formKey && entry.fieldPath === fieldPath) {
                results.push(
                    memoryBlobs.has(entry.key)
                        ? { ...entry, blob: memoryBlobs.get(entry.key) ?? null }
                        : { ...entry },
                );
            }
        }
        return results;
    }

    function switchToFallback(): null {
        useFallback = true;
        factory = null;
        if (openedDb) {
            try {
                openedDb.close();
            } catch {
                // Ignore close errors while degrading.
            }
            openedDb = null;
        }
        dbPromise = null;
        return null;
    }

    function openDb(): Promise<IDBDatabase | null> {
        if (useFallback || factory === null) {
            return Promise.resolve(null);
        }
        if (dbPromise !== null) {
            return dbPromise;
        }
        const activeFactory = factory;
        dbPromise = new Promise<IDBDatabase | null>((resolve) => {
            let request: IDBOpenDBRequest;
            try {
                request = activeFactory.open(dbName, DB_VERSION);
            } catch {
                resolve(switchToFallback());
                return;
            }

            request.onupgradeneeded = (event) => {
                const db = request.result;
                if (!db.objectStoreNames.contains(storeName)) {
                    db.createObjectStore(storeName, { keyPath: 'key' });
                }
                if (!db.objectStoreNames.contains(blobStoreName)) {
                    db.createObjectStore(blobStoreName, { keyPath: 'key' });
                }
                if (event.oldVersion > 0 && event.oldVersion < 2) {
                    const tx = request.transaction;
                    if (!tx) {
                        return;
                    }
                    const metaStore = tx.objectStore(storeName);
                    const blobStore = tx.objectStore(blobStoreName);
                    const cursorRequest = metaStore.openCursor();
                    cursorRequest.onsuccess = () => {
                        const cursor = cursorRequest.result;
                        if (!cursor) {
                            return;
                        }
                        const raw: unknown = cursor.value;
                        if (isRecord(raw) && 'blob' in raw && typeof raw.key === 'string') {
                            const key = raw.key;
                            const rawBlob = raw.blob;
                            const migratedBlob = isBlobLike(rawBlob) ? rawBlob : null;
                            if (rawBlob === null || migratedBlob !== null) {
                                const putReq = blobStore.put({ key, blob: migratedBlob });
                                putReq.onsuccess = () => {
                                    const cleaned: Record<string, unknown> = { ...raw };
                                    delete cleaned.blob;
                                    const metaPutReq = metaStore.put(cleaned);
                                    metaPutReq.onerror = (metaErrEvent) => {
                                        metaErrEvent.preventDefault();
                                    };
                                };
                                putReq.onerror = (putErrEvent) => {
                                    putErrEvent.preventDefault();
                                };
                            } else if (rawBlob === undefined) {
                                const cleaned: Record<string, unknown> = { ...raw };
                                delete cleaned.blob;
                                const metaPutReq = metaStore.put(cleaned);
                                metaPutReq.onerror = (metaErrEvent) => {
                                    metaErrEvent.preventDefault();
                                };
                            }
                        }
                        cursor.continue();
                    };
                    cursorRequest.onerror = (cursorErrEvent) => {
                        cursorErrEvent.preventDefault();
                    };
                }
            };

            request.onsuccess = () => {
                openedDb = request.result;
                openedDb.onversionchange = () => {
                    openedDb?.close();
                    openedDb = null;
                    dbPromise = null;
                };
                resolve(openedDb);
            };

            request.onerror = () => {
                resolve(switchToFallback());
            };

            request.onblocked = () => {
                resolve(switchToFallback());
            };
        });
        return dbPromise;
    }

    async function get(key: string): Promise<UploadIndexedDbRecord | null> {
        const db = await openDb();
        if (db === null) {
            return readMemoryRecord(key);
        }
        return await new Promise<UploadIndexedDbRecord | null>((resolve) => {
            try {
                const tx = db.transaction([storeName, blobStoreName], 'readonly');
                const metaReq = tx.objectStore(storeName).get(key);
                metaReq.onsuccess = () => {
                    const value: unknown = metaReq.result;
                    if (!isValidStoredRecord(value)) {
                        resolve(null);
                        return;
                    }
                    try {
                        const blobReq = tx.objectStore(blobStoreName).get(key);
                        blobReq.onsuccess = () => {
                            resolve(attachBlob(value, blobReq.result));
                        };
                        blobReq.onerror = () => {
                            resolve(value);
                        };
                    } catch {
                        resolve(value);
                    }
                };
                metaReq.onerror = () => {
                    resolve(readMemoryRecord(key));
                };
            } catch {
                switchToFallback();
                resolve(readMemoryRecord(key));
            }
        });
    }

    async function put(record: UploadIndexedDbRecord): Promise<void> {
        const metadata = stripBlob(record);
        const hasBlobUpdate = record.blob !== undefined;
        const nextBlob = record.blob ?? null;

        const db = await openDb();
        if (db === null) {
            memory.set(metadata.key, metadata);
            if (hasBlobUpdate) {
                memoryBlobs.set(metadata.key, nextBlob);
            }
            return;
        }
        await new Promise<void>((resolve) => {
            if (!hasBlobUpdate) {
                try {
                    const tx = db.transaction(storeName, 'readwrite');
                    const req = tx.objectStore(storeName).put(metadata);
                    req.onsuccess = () => {
                        memory.set(metadata.key, metadata);
                        resolve();
                    };
                    req.onerror = () => {
                        memory.set(metadata.key, metadata);
                        resolve();
                    };
                } catch {
                    switchToFallback();
                    memory.set(metadata.key, metadata);
                    resolve();
                }
                return;
            }

            const retryWithoutBlob = (): void => {
                memory.set(metadata.key, metadata);
                memoryBlobs.set(metadata.key, null);
                try {
                    const retryTx = db.transaction([storeName, blobStoreName], 'readwrite');
                    const metaReq = retryTx.objectStore(storeName).put(metadata);
                    const blobReq = retryTx
                        .objectStore(blobStoreName)
                        .put({ key: metadata.key, blob: null });
                    let pending = 2;
                    const done = (): void => {
                        pending -= 1;
                        if (pending === 0) {
                            resolve();
                        }
                    };
                    metaReq.onsuccess = done;
                    metaReq.onerror = done;
                    blobReq.onsuccess = done;
                    blobReq.onerror = done;
                } catch {
                    resolve();
                }
            };

            try {
                const tx = db.transaction([storeName, blobStoreName], 'readwrite');
                const metaReq = tx.objectStore(storeName).put(metadata);
                const blobReq = tx
                    .objectStore(blobStoreName)
                    .put({ key: metadata.key, blob: nextBlob });
                let metaDone = false;
                let blobDone = false;
                let failed = false;

                const finish = (): void => {
                    if (failed || !metaDone || !blobDone) {
                        return;
                    }
                    memory.set(metadata.key, metadata);
                    memoryBlobs.set(metadata.key, nextBlob);
                    resolve();
                };

                metaReq.onsuccess = () => {
                    metaDone = true;
                    finish();
                };
                blobReq.onsuccess = () => {
                    blobDone = true;
                    finish();
                };
                metaReq.onerror = () => {
                    if (failed) {
                        return;
                    }
                    failed = true;
                    memory.set(metadata.key, metadata);
                    memoryBlobs.set(metadata.key, nextBlob);
                    resolve();
                };
                blobReq.onerror = () => {
                    if (failed) {
                        return;
                    }
                    failed = true;
                    if (nextBlob !== null) {
                        retryWithoutBlob();
                        return;
                    }
                    memory.set(metadata.key, metadata);
                    memoryBlobs.set(metadata.key, null);
                    resolve();
                };
            } catch {
                switchToFallback();
                memory.set(metadata.key, metadata);
                memoryBlobs.set(metadata.key, nextBlob);
                resolve();
            }
        });
    }

    async function remove(key: string): Promise<void> {
        memory.delete(key);
        memoryBlobs.delete(key);
        const db = await openDb();
        if (db === null) {
            return;
        }
        await new Promise<void>((resolve) => {
            try {
                const tx = db.transaction([storeName, blobStoreName], 'readwrite');
                const metaReq = tx.objectStore(storeName).delete(key);
                const blobReq = tx.objectStore(blobStoreName).delete(key);
                let pending = 2;
                const done = (): void => {
                    pending -= 1;
                    if (pending === 0) {
                        resolve();
                    }
                };
                metaReq.onsuccess = done;
                metaReq.onerror = done;
                blobReq.onsuccess = done;
                blobReq.onerror = done;
            } catch {
                switchToFallback();
                resolve();
            }
        });
    }

    async function findByField(
        formKey: string,
        fieldPath: string,
    ): Promise<UploadIndexedDbRecord[]> {
        const db = await openDb();
        if (db === null) {
            return readMemoryByField(formKey, fieldPath);
        }
        return await new Promise<UploadIndexedDbRecord[]>((resolve) => {
            try {
                const tx = db.transaction([storeName, blobStoreName], 'readonly');
                const req = tx.objectStore(storeName).getAll();
                req.onsuccess = () => {
                    const raw: unknown = req.result;
                    if (!Array.isArray(raw)) {
                        resolve([]);
                        return;
                    }
                    const matches = raw
                        .filter(isValidStoredRecord)
                        .filter(
                            (entry) => entry.formKey === formKey && entry.fieldPath === fieldPath,
                        );
                    if (matches.length === 0) {
                        resolve([]);
                        return;
                    }
                    const blobStore = tx.objectStore(blobStoreName);
                    const results: UploadIndexedDbRecord[] = [...matches];
                    let pending = matches.length;
                    const completeOne = (index: number, record: UploadIndexedDbRecord): void => {
                        results[index] = record;
                        pending -= 1;
                        if (pending === 0) {
                            resolve(results);
                        }
                    };
                    matches.forEach((match, index) => {
                        try {
                            const blobReq = blobStore.get(match.key);
                            blobReq.onsuccess = () => {
                                completeOne(index, attachBlob(match, blobReq.result));
                            };
                            blobReq.onerror = () => {
                                completeOne(index, match);
                            };
                        } catch {
                            completeOne(index, match);
                        }
                    });
                };
                req.onerror = () => {
                    resolve(readMemoryByField(formKey, fieldPath));
                };
            } catch {
                switchToFallback();
                resolve(readMemoryByField(formKey, fieldPath));
            }
        });
    }

    async function clear(): Promise<void> {
        memory.clear();
        memoryBlobs.clear();
        const db = await openDb();
        if (db === null) {
            return;
        }
        await new Promise<void>((resolve) => {
            try {
                const tx = db.transaction([storeName, blobStoreName], 'readwrite');
                const metaReq = tx.objectStore(storeName).clear();
                const blobReq = tx.objectStore(blobStoreName).clear();
                let pending = 2;
                const done = (): void => {
                    pending -= 1;
                    if (pending === 0) {
                        resolve();
                    }
                };
                metaReq.onsuccess = done;
                metaReq.onerror = done;
                blobReq.onsuccess = done;
                blobReq.onerror = done;
            } catch {
                switchToFallback();
                resolve();
            }
        });
    }

    function dispose(): void {
        if (openedDb !== null) {
            try {
                openedDb.close();
            } catch {
                // Ignore close errors during disposal.
            }
            openedDb = null;
        }
        dbPromise = null;
    }

    return {
        buildKey: buildUploadStoreKey,
        get,
        put,
        remove,
        findByField,
        clear,
        isUsingFallback: () => useFallback,
        dispose,
    };
}
