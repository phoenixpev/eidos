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
const DB_VERSION = 1;

function isRecord(value: unknown): value is Record<string, unknown> {
    return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function isValidProtocol(value: unknown): value is ResumableProtocol {
    return value === 'tus' || value === 's3_multipart';
}

function mergeExistingBlob(
    record: UploadIndexedDbRecord,
    existing: UploadIndexedDbRecord | null | undefined,
): UploadIndexedDbRecord {
    if (record.blob !== undefined || !existing || existing.blob === undefined) {
        return record;
    }
    return { ...record, blob: existing.blob };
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
 * Creates a session record store backed by IndexedDB (`fb-uploads`),
 * degrading gracefully to an isolated in-memory Map when IndexedDB is unavailable.
 */
export function createUploadIndexedDbStore(
    options: UploadIndexedDbStoreOptions = {},
): UploadIndexedDbStore {
    const dbName = options.dbName ?? UPLOAD_INDEXED_DB_NAME;
    const storeName = options.storeName ?? UPLOAD_INDEXED_DB_STORE;
    const memory = new Map<string, UploadIndexedDbRecord>();

    let factory = resolveIndexedDbFactory(options.indexedDb);
    let useFallback = factory === null;
    let dbPromise: Promise<IDBDatabase | null> | null = null;
    let openedDb: IDBDatabase | null = null;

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

            request.onupgradeneeded = () => {
                const db = request.result;
                if (!db.objectStoreNames.contains(storeName)) {
                    db.createObjectStore(storeName, { keyPath: 'key' });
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
            const entry = memory.get(key);
            return entry ? { ...entry } : null;
        }
        return await new Promise<UploadIndexedDbRecord | null>((resolve) => {
            try {
                const tx = db.transaction(storeName, 'readonly');
                const store = tx.objectStore(storeName);
                const req = store.get(key);
                req.onsuccess = () => {
                    const value: unknown = req.result;
                    resolve(isValidStoredRecord(value) ? value : null);
                };
                req.onerror = () => {
                    resolve(memory.get(key) ?? null);
                };
            } catch {
                switchToFallback();
                resolve(memory.get(key) ?? null);
            }
        });
    }

    async function put(record: UploadIndexedDbRecord): Promise<void> {
        const copy: UploadIndexedDbRecord = { ...record };
        const db = await openDb();
        if (db === null) {
            const next = mergeExistingBlob(copy, memory.get(copy.key));
            memory.set(next.key, next);
            return;
        }
        await new Promise<void>((resolve) => {
            const writeToStore = (
                store: IDBObjectStore,
                next: UploadIndexedDbRecord,
            ): void => {
                try {
                    const req = store.put(next);
                    req.onsuccess = () => {
                        memory.set(next.key, next);
                        resolve();
                    };
                    req.onerror = () => {
                        // Retry without blob on quota or serialization error.
                        if (next.blob !== undefined && next.blob !== null) {
                            const withoutBlob: UploadIndexedDbRecord = { ...next, blob: null };
                            try {
                                const retryTx = db.transaction(storeName, 'readwrite');
                                const retryReq = retryTx.objectStore(storeName).put(withoutBlob);
                                retryReq.onsuccess = () => {
                                    memory.set(withoutBlob.key, withoutBlob);
                                    resolve();
                                };
                                retryReq.onerror = () => {
                                    memory.set(withoutBlob.key, withoutBlob);
                                    resolve();
                                };
                                return;
                            } catch {
                                memory.set(withoutBlob.key, withoutBlob);
                                resolve();
                                return;
                            }
                        }
                        memory.set(next.key, next);
                        resolve();
                    };
                } catch {
                    switchToFallback();
                    memory.set(next.key, next);
                    resolve();
                }
            };

            try {
                const tx = db.transaction(storeName, 'readwrite');
                const store = tx.objectStore(storeName);
                if (copy.blob !== undefined) {
                    writeToStore(store, copy);
                    return;
                }
                const getReq = store.get(copy.key);
                getReq.onsuccess = () => {
                    const existing: unknown = getReq.result;
                    const next = isValidStoredRecord(existing)
                        ? mergeExistingBlob(copy, existing)
                        : copy;
                    writeToStore(store, next);
                };
                getReq.onerror = () => {
                    writeToStore(store, mergeExistingBlob(copy, memory.get(copy.key)));
                };
            } catch {
                switchToFallback();
                const next = mergeExistingBlob(copy, memory.get(copy.key));
                memory.set(next.key, next);
                resolve();
            }
        });
    }

    async function remove(key: string): Promise<void> {
        memory.delete(key);
        const db = await openDb();
        if (db === null) {
            return;
        }
        await new Promise<void>((resolve) => {
            try {
                const tx = db.transaction(storeName, 'readwrite');
                const req = tx.objectStore(storeName).delete(key);
                req.onsuccess = () => resolve();
                req.onerror = () => resolve();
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
            return Array.from(memory.values()).filter(
                (entry) => entry.formKey === formKey && entry.fieldPath === fieldPath,
            );
        }
        return await new Promise<UploadIndexedDbRecord[]>((resolve) => {
            try {
                const tx = db.transaction(storeName, 'readonly');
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
                    resolve(matches);
                };
                req.onerror = () => {
                    resolve(
                        Array.from(memory.values()).filter(
                            (entry) => entry.formKey === formKey && entry.fieldPath === fieldPath,
                        ),
                    );
                };
            } catch {
                switchToFallback();
                resolve(
                    Array.from(memory.values()).filter(
                        (entry) => entry.formKey === formKey && entry.fieldPath === fieldPath,
                    ),
                );
            }
        });
    }

    async function clear(): Promise<void> {
        memory.clear();
        const db = await openDb();
        if (db === null) {
            return;
        }
        await new Promise<void>((resolve) => {
            try {
                const tx = db.transaction(storeName, 'readwrite');
                const req = tx.objectStore(storeName).clear();
                req.onsuccess = () => resolve();
                req.onerror = () => resolve();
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
