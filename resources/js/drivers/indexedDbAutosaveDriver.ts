import { isPlainObject } from '../engine/path';
import type {
    AutosaveDriver,
    AutosaveDriverContext,
    AutosaveSaveResult,
    AutosaveStoredEntry,
} from '../types';

export interface AutosaveDriverContextWithSubject extends AutosaveDriverContext {
    subjectKey?: string | null;
}

export interface IndexedDbAutosaveDriverOptions {
    dbName?: string;
    storeName?: string;
}

export interface IndexedDbAutosaveDriver extends AutosaveDriver {
    save(
        entry: AutosaveStoredEntry,
        ctx: AutosaveDriverContextWithSubject,
    ): Promise<AutosaveSaveResult | null>;
    load(ctx: AutosaveDriverContextWithSubject): Promise<AutosaveStoredEntry | null>;
    clear(ctx: AutosaveDriverContextWithSubject): Promise<void>;
}

interface StoredIndexedDbRecord extends AutosaveStoredEntry {
    key: string;
}

const DEFAULT_DB_NAME = 'eidos_form_builder_autosave';
const DEFAULT_STORE_NAME = 'autosaves';
const DB_VERSION = 1;

export function buildIndexedDbKey(
    formId: string,
    storageScope?: string | null,
    subjectKey?: string | null,
): string {
    const scope = storageScope && storageScope.length > 0 ? storageScope : 'default';
    const subject = subjectKey && subjectKey.length > 0 ? subjectKey : 'new';
    return `fb:idb:${scope}:${formId}:${subject}`;
}

function toError(error: unknown, fallbackMessage: string): Error {
    if (error instanceof Error) {
        return error;
    }
    if (typeof DOMException !== 'undefined' && error instanceof DOMException) {
        return error;
    }
    if (typeof error === 'object' && error !== null && 'message' in error) {
        const message = typeof error.message === 'string' && error.message ? error.message : fallbackMessage;
        return new Error(message);
    }
    return new Error(fallbackMessage);
}

function createAbortError(reason?: unknown): Error {
    if (
        (typeof DOMException !== 'undefined' &&
            reason instanceof DOMException &&
            reason.name === 'AbortError') ||
        (reason instanceof Error && reason.name === 'AbortError')
    ) {
        return reason;
    }
    const message = 'The IndexedDB autosave operation was aborted.';
    if (typeof DOMException !== 'undefined') {
        return new DOMException(message, 'AbortError');
    }
    const err = new Error(message);
    err.name = 'AbortError';
    return err;
}

function isQuotaExceededError(error: unknown): boolean {
    if (typeof error !== 'object' || error === null) {
        return false;
    }
    const name = 'name' in error && typeof error.name === 'string' ? error.name : '';
    return name === 'QuotaExceededError' || name === 'NS_ERROR_DOM_QUOTA_REACHED';
}

function isValidStoredRecord(value: unknown): value is StoredIndexedDbRecord {
    if (!isPlainObject(value)) {
        return false;
    }
    return (
        typeof value.key === 'string' &&
        typeof value.savedAt === 'string' &&
        typeof value.version === 'number' &&
        Number.isFinite(value.version) &&
        isPlainObject(value.values) &&
        (value.lastActiveStep === null ||
            value.lastActiveStep === undefined ||
            typeof value.lastActiveStep === 'string') &&
        (value.clientTabId === undefined || typeof value.clientTabId === 'string')
    );
}

function isExpired(savedAt: string, ttlHours: number): boolean {
    if (ttlHours <= 0) {
        return false;
    }
    const parsedTime = Date.parse(savedAt);
    if (Number.isNaN(parsedTime)) {
        return true;
    }
    return Date.now() - parsedTime > ttlHours * 3600_000;
}

function cloneValuesForStorage(values: Record<string, unknown>): Record<string, unknown> {
    const serialized = JSON.stringify(values);
    if (serialized === undefined) {
        throw new Error('Unable to serialize autosave values for IndexedDB.');
    }
    const parsed: unknown = JSON.parse(serialized);
    if (!isPlainObject(parsed)) {
        throw new Error('Autosave values must serialize to a plain object.');
    }
    return parsed;
}

function getIndexedDbFactory(): IDBFactory | null {
    if (typeof globalThis === 'undefined') {
        return null;
    }
    return globalThis.indexedDB ?? null;
}

function assertNotAborted(signal?: AbortSignal): void {
    if (signal?.aborted) {
        throw createAbortError(signal.reason);
    }
}

export function createIndexedDbAutosaveDriver(
    options: IndexedDbAutosaveDriverOptions = {},
): IndexedDbAutosaveDriver {
    const dbName = options.dbName && options.dbName.length > 0 ? options.dbName : DEFAULT_DB_NAME;
    const storeName =
        options.storeName && options.storeName.length > 0 ? options.storeName : DEFAULT_STORE_NAME;

    let dbPromise: Promise<IDBDatabase> | null = null;
    let quotaPaused = false;
    let quotaErrorMessage: string | null = null;

    function recordQuotaIfNeeded(error: unknown): void {
        if (isQuotaExceededError(error)) {
            quotaPaused = true;
            quotaErrorMessage =
                error instanceof Error && error.message
                    ? error.message
                    : 'Autosave storage quota exceeded.';
        }
    }

    function openDb(factory: IDBFactory): Promise<IDBDatabase> {
        if (dbPromise) {
            return dbPromise;
        }

        dbPromise = new Promise<IDBDatabase>((resolve, reject) => {
            let request: IDBOpenDBRequest;
            try {
                request = factory.open(dbName, DB_VERSION);
            } catch (error) {
                dbPromise = null;
                reject(toError(error, 'Unable to open IndexedDB autosave database.'));
                return;
            }

            request.onupgradeneeded = () => {
                try {
                    const db = request.result;
                    if (!db.objectStoreNames.contains(storeName)) {
                        db.createObjectStore(storeName, { keyPath: 'key' });
                    }
                } catch (error) {
                    dbPromise = null;
                    reject(toError(error, 'Unable to initialize IndexedDB autosave store.'));
                }
            };

            request.onsuccess = () => {
                const db = request.result;
                if (!db.objectStoreNames.contains(storeName)) {
                    db.close();
                    dbPromise = null;
                    reject(new Error(`IndexedDB object store "${storeName}" does not exist.`));
                    return;
                }
                db.onversionchange = () => {
                    db.close();
                    dbPromise = null;
                };
                db.onclose = () => {
                    dbPromise = null;
                };
                resolve(db);
            };

            request.onerror = () => {
                dbPromise = null;
                reject(toError(request.error, 'Unable to open IndexedDB autosave database.'));
            };

            request.onblocked = () => {
                dbPromise = null;
                reject(new Error('IndexedDB autosave database open request was blocked.'));
            };
        });

        return dbPromise;
    }

    function runTransaction<T>(
        db: IDBDatabase,
        mode: IDBTransactionMode,
        signal: AbortSignal | undefined,
        execute: (store: IDBObjectStore, setResult: (value: T) => void) => void,
    ): Promise<T> {
        return new Promise<T>((resolve, reject) => {
            let settled = false;
            let result!: T;
            let tx: IDBTransaction;

            const cleanup = (): void => {
                if (signal && onAbort) {
                    signal.removeEventListener('abort', onAbort);
                    onAbort = null;
                }
            };

            const finishResolve = (): void => {
                if (settled) {
                    return;
                }
                settled = true;
                cleanup();
                resolve(result);
            };

            const finishReject = (error: unknown, fallback: string): void => {
                if (settled) {
                    return;
                }
                settled = true;
                cleanup();
                recordQuotaIfNeeded(error);
                reject(toError(error, fallback));
            };

            let onAbort: (() => void) | null = null;

            try {
                assertNotAborted(signal);
                tx = db.transaction(storeName, mode);
            } catch (error) {
                if (
                    !(
                        (typeof DOMException !== 'undefined' &&
                            error instanceof DOMException &&
                            error.name === 'AbortError') ||
                        (error instanceof Error && error.name === 'AbortError')
                    )
                ) {
                    dbPromise = null;
                }
                finishReject(error, 'Unable to start IndexedDB autosave transaction.');
                return;
            }

            if (signal) {
                onAbort = () => {
                    try {
                        tx.abort();
                    } catch {
                        // Transaction may already be finishing
                    }
                    finishReject(createAbortError(signal.reason), 'The IndexedDB autosave operation was aborted.');
                };
                signal.addEventListener('abort', onAbort, { once: true });
            }

            tx.oncomplete = () => {
                finishResolve();
            };

            tx.onerror = () => {
                finishReject(tx.error, 'IndexedDB autosave transaction failed.');
            };

            tx.onabort = () => {
                if (signal?.aborted) {
                    finishReject(createAbortError(signal.reason), 'The IndexedDB autosave operation was aborted.');
                    return;
                }
                finishReject(tx.error, 'IndexedDB autosave transaction was aborted.');
            };

            try {
                const store = tx.objectStore(storeName);
                execute(store, (value) => {
                    result = value;
                });
            } catch (error) {
                try {
                    tx.abort();
                } catch {
                    // Ignore abort error during cleanup
                }
                finishReject(error, 'IndexedDB autosave request failed.');
            }
        });
    }

    async function deleteKey(db: IDBDatabase, key: string, signal?: AbortSignal): Promise<void> {
        await runTransaction<void>(db, 'readwrite', signal, (store, setResult) => {
            store.delete(key);
            setResult(undefined);
        });
    }

    async function safeDeleteKey(db: IDBDatabase, key: string): Promise<void> {
        try {
            await deleteKey(db, key);
        } catch {
            // Ignore cleanup failures during eviction of expired or corrupt entries
        }
    }

    return {
        async save(entry, ctx): Promise<AutosaveSaveResult | null> {
            assertNotAborted(ctx.signal);

            if (quotaPaused) {
                throw new Error(quotaErrorMessage ?? 'Autosave storage quota exceeded.');
            }

            let factory: IDBFactory | null;
            try {
                factory = getIndexedDbFactory();
            } catch (error) {
                throw toError(error, 'IndexedDB is not accessible.');
            }
            if (!factory) {
                return null;
            }

            const key = buildIndexedDbKey(ctx.formId, ctx.storageScope, ctx.subjectKey);
            const record: StoredIndexedDbRecord = {
                key,
                savedAt: entry.savedAt,
                version: entry.version,
                lastActiveStep: entry.lastActiveStep ?? null,
                clientTabId: entry.clientTabId ?? ctx.clientTabId,
                values: cloneValuesForStorage(entry.values),
            };

            const db = await openDb(factory);
            assertNotAborted(ctx.signal);

            await runTransaction<void>(db, 'readwrite', ctx.signal, (store, setResult) => {
                store.put(record);
                setResult(undefined);
            });

            return {
                savedAt: record.savedAt,
                version: record.version,
            };
        },

        async load(ctx): Promise<AutosaveStoredEntry | null> {
            assertNotAborted(ctx.signal);

            let factory: IDBFactory | null;
            try {
                factory = getIndexedDbFactory();
            } catch (error) {
                throw toError(error, 'IndexedDB is not accessible.');
            }
            if (!factory) {
                return null;
            }

            const db = await openDb(factory);
            assertNotAborted(ctx.signal);

            const key = buildIndexedDbKey(ctx.formId, ctx.storageScope, ctx.subjectKey);
            const raw = await runTransaction<unknown>(db, 'readonly', ctx.signal, (store, setResult) => {
                const request = store.get(key);
                request.onsuccess = () => {
                    setResult(request.result);
                };
            });

            if (raw === undefined || raw === null) {
                return null;
            }

            if (!isValidStoredRecord(raw)) {
                await safeDeleteKey(db, key);
                throw new Error('Stored autosave draft had an invalid format and has been cleared.');
            }

            if (isExpired(raw.savedAt, ctx.ttlHours)) {
                await safeDeleteKey(db, key);
                return null;
            }

            return {
                savedAt: raw.savedAt,
                version: raw.version,
                lastActiveStep: raw.lastActiveStep ?? null,
                clientTabId: raw.clientTabId,
                values: raw.values,
            };
        },

        async clear(ctx): Promise<void> {
            quotaPaused = false;
            quotaErrorMessage = null;

            assertNotAborted(ctx.signal);

            let factory: IDBFactory | null;
            try {
                factory = getIndexedDbFactory();
            } catch (error) {
                throw toError(error, 'IndexedDB is not accessible.');
            }
            if (!factory) {
                return;
            }

            const db = await openDb(factory);
            assertNotAborted(ctx.signal);

            const key = buildIndexedDbKey(ctx.formId, ctx.storageScope, ctx.subjectKey);
            await deleteKey(db, key, ctx.signal);
        },
    };
}

export const indexedDbAutosaveDriver: AutosaveDriver = createIndexedDbAutosaveDriver();
