import { describe, expect, it } from 'vitest';
import {
    UPLOAD_INDEXED_DB_BLOB_STORE,
    UPLOAD_INDEXED_DB_NAME,
    UPLOAD_INDEXED_DB_STORE,
    buildUploadStoreKey,
    createUploadIndexedDbStore,
    type UploadIndexedDbRecord,
} from '@/plugins/resumable/uploadIndexedDb';

function clonePreservingBlobs<T>(value: T): T {
    if (value === null || typeof value !== 'object') {
        return value;
    }
    if (typeof Blob !== 'undefined' && value instanceof Blob) {
        return value;
    }
    if (Array.isArray(value)) {
        return value.map((item) => clonePreservingBlobs(item)) as T;
    }
    const copy: Record<string, unknown> = {};
    for (const [k, v] of Object.entries(value as Record<string, unknown>)) {
        copy[k] = clonePreservingBlobs(v);
    }
    return copy as T;
}

class FakeV1ToV2IndexedDb {
    readonly stores = new Map<string, Map<string, unknown>>();
    version: number;
    openedVersions: Array<{ name: string; version: number | undefined }> = [];

    constructor(initialVersion = 1) {
        this.version = initialVersion;
    }

    seed(storeName: string, key: string, value: unknown): void {
        let store = this.stores.get(storeName);
        if (!store) {
            store = new Map<string, unknown>();
            this.stores.set(storeName, store);
        }
        store.set(key, clonePreservingBlobs(value));
    }

    readRaw(storeName: string, key: string): Record<string, unknown> | undefined {
        return this.stores.get(storeName)?.get(key) as Record<string, unknown> | undefined;
    }

    createFactory(): IDBFactory {
        const control = this;

        const factory = {
            open(name: string, requestedVersion?: number): IDBOpenDBRequest {
                control.openedVersions.push({ name, version: requestedVersion });
                const targetVersion = requestedVersion ?? control.version;

                const openReq = {
                    result: null as IDBDatabase | null,
                    transaction: null as IDBTransaction | null,
                    error: null as DOMException | null,
                    onupgradeneeded: null as ((ev: IDBVersionChangeEvent) => void) | null,
                    onsuccess: null as ((ev: Event) => void) | null,
                    onerror: null as ((ev: Event) => void) | null,
                    onblocked: null as ((ev: Event) => void) | null,
                };

                const makeTx = (
                    storeNames: string | string[],
                    onDrain?: () => void,
                ): IDBTransaction => {
                    const allowed = Array.isArray(storeNames) ? storeNames : [storeNames];
                    let pendingOps = 0;
                    let drainScheduled = false;

                    const scheduleDrain = (): void => {
                        if (drainScheduled) {
                            return;
                        }
                        drainScheduled = true;
                        queueMicrotask(() => {
                            drainScheduled = false;
                            if (pendingOps === 0) {
                                onDrain?.();
                                tx.oncomplete?.(new Event('complete'));
                            }
                        });
                    };

                    const track = (work: () => void): void => {
                        pendingOps += 1;
                        queueMicrotask(() => {
                            try {
                                work();
                            } finally {
                                pendingOps -= 1;
                                if (pendingOps === 0) {
                                    scheduleDrain();
                                }
                            }
                        });
                    };

                    const tx = {
                        error: null as DOMException | null,
                        oncomplete: null as ((ev: Event) => void) | null,
                        onerror: null as ((ev: Event) => void) | null,
                        onabort: null as ((ev: Event) => void) | null,
                        abort(): void {
                            tx.onabort?.(new Event('abort'));
                        },
                        objectStore(storeName: string): IDBObjectStore {
                            if (allowed.length > 0 && !allowed.includes(storeName)) {
                                throw new Error(`Store ${storeName} not in transaction scope`);
                            }
                            const backing = control.stores.get(storeName);
                            if (!backing) {
                                throw new Error(`Store ${storeName} does not exist`);
                            }

                            const store = {
                                get(key: IDBValidKey): IDBRequest<unknown> {
                                    const req = {
                                        result: undefined as unknown,
                                        error: null as DOMException | null,
                                        onsuccess: null as ((ev: Event) => void) | null,
                                        onerror: null as ((ev: Event) => void) | null,
                                    };
                                    track(() => {
                                        const found = backing.get(String(key));
                                        req.result =
                                            found === undefined
                                                ? undefined
                                                : clonePreservingBlobs(found);
                                        req.onsuccess?.(new Event('success'));
                                    });
                                    return req as unknown as IDBRequest<unknown>;
                                },
                                getAll(): IDBRequest<unknown[]> {
                                    const req = {
                                        result: [] as unknown[],
                                        error: null as DOMException | null,
                                        onsuccess: null as ((ev: Event) => void) | null,
                                        onerror: null as ((ev: Event) => void) | null,
                                    };
                                    track(() => {
                                        req.result = Array.from(backing.values()).map((entry) =>
                                            clonePreservingBlobs(entry),
                                        );
                                        req.onsuccess?.(new Event('success'));
                                    });
                                    return req as unknown as IDBRequest<unknown[]>;
                                },
                                put(value: unknown): IDBRequest<IDBValidKey> {
                                    const req = {
                                        result: undefined as unknown as IDBValidKey,
                                        error: null as DOMException | null,
                                        onsuccess: null as ((ev: Event) => void) | null,
                                        onerror: null as ((ev: Event) => void) | null,
                                    };
                                    track(() => {
                                        const record = value as { key: string };
                                        backing.set(record.key, clonePreservingBlobs(value));
                                        req.result = record.key;
                                        req.onsuccess?.(new Event('success'));
                                    });
                                    return req as unknown as IDBRequest<IDBValidKey>;
                                },
                                delete(key: IDBValidKey): IDBRequest<undefined> {
                                    const req = {
                                        result: undefined,
                                        error: null as DOMException | null,
                                        onsuccess: null as ((ev: Event) => void) | null,
                                        onerror: null as ((ev: Event) => void) | null,
                                    };
                                    track(() => {
                                        backing.delete(String(key));
                                        req.onsuccess?.(new Event('success'));
                                    });
                                    return req as unknown as IDBRequest<undefined>;
                                },
                                clear(): IDBRequest<undefined> {
                                    const req = {
                                        result: undefined,
                                        error: null as DOMException | null,
                                        onsuccess: null as ((ev: Event) => void) | null,
                                        onerror: null as ((ev: Event) => void) | null,
                                    };
                                    track(() => {
                                        backing.clear();
                                        req.onsuccess?.(new Event('success'));
                                    });
                                    return req as unknown as IDBRequest<undefined>;
                                },
                                openCursor(): IDBRequest<IDBCursorWithValue | null> {
                                    const snapshot = Array.from(backing.entries());
                                    let idx = 0;
                                    const req = {
                                        result: null as IDBCursorWithValue | null,
                                        error: null as DOMException | null,
                                        onsuccess: null as ((ev: Event) => void) | null,
                                        onerror: null as ((ev: Event) => void) | null,
                                    };

                                    const step = (): void => {
                                        track(() => {
                                            if (idx >= snapshot.length) {
                                                req.result = null;
                                                req.onsuccess?.(new Event('success'));
                                                return;
                                            }
                                            const entry = snapshot[idx];
                                            idx += 1;
                                            if (!entry) {
                                                req.result = null;
                                                req.onsuccess?.(new Event('success'));
                                                return;
                                            }
                                            const cursor = {
                                                key: entry[0],
                                                value: clonePreservingBlobs(entry[1]),
                                                continue(): void {
                                                    step();
                                                },
                                            };
                                            req.result = cursor as unknown as IDBCursorWithValue;
                                            req.onsuccess?.(new Event('success'));
                                        });
                                    };

                                    step();
                                    return req as unknown as IDBRequest<IDBCursorWithValue | null>;
                                },
                            };

                            return store as unknown as IDBObjectStore;
                        },
                    };

                    return tx as unknown as IDBTransaction;
                };

                queueMicrotask(() => {
                    const db = {
                        objectStoreNames: {
                            contains: (storeName: string): boolean => control.stores.has(storeName),
                        },
                        onversionchange: null as ((ev: Event) => void) | null,
                        close(): void {},
                        createObjectStore(storeName: string): IDBObjectStore {
                            if (!control.stores.has(storeName)) {
                                control.stores.set(storeName, new Map<string, unknown>());
                            }
                            return {} as IDBObjectStore;
                        },
                        transaction(storeNames: string | string[]): IDBTransaction {
                            return makeTx(storeNames);
                        },
                    } as unknown as IDBDatabase;

                    openReq.result = db;

                    if (targetVersion > control.version) {
                        const oldVersion = control.version;
                        control.version = targetVersion;
                        const upgradeTx = makeTx([], () => {
                            openReq.transaction = null;
                            openReq.onsuccess?.(new Event('success'));
                        });
                        openReq.transaction = upgradeTx;
                        const versionEvent = {
                            oldVersion,
                            newVersion: targetVersion,
                        } as unknown as IDBVersionChangeEvent;
                        openReq.onupgradeneeded?.(versionEvent);
                        return;
                    }

                    openReq.onsuccess?.(new Event('success'));
                });

                return openReq as unknown as IDBOpenDBRequest;
            },
        };

        return factory as unknown as IDBFactory;
    }
}

describe('uploadIndexedDb v1 -> v2 blob migration', () => {
    it('moves inline v1 blobs into fb-upload-blobs, strips them from fb-uploads, and preserves them across metadata-only puts', async () => {
        const fakeDb = new FakeV1ToV2IndexedDb(1);
        const keyWithBlob = buildUploadStoreKey('application', 'resume', 'fp-1');
        const keyWithNull = buildUploadStoreKey('application', 'resume', 'fp-2');
        const keyWithUndef = buildUploadStoreKey('application', 'resume', 'fp-3');
        const keyWithoutBlobProp = buildUploadStoreKey('application', 'cover', 'fp-4');
        const resumeBlob = new Blob(['resume-binary-bytes'], { type: 'application/pdf' });

        fakeDb.seed(UPLOAD_INDEXED_DB_STORE, keyWithBlob, {
            key: keyWithBlob,
            protocol: 'tus',
            id: 'up-1',
            fieldPath: 'resume',
            formKey: 'application',
            fingerprint: 'fp-1',
            createdAt: '2026-12-20T09:00:00.000Z',
            filename: 'resume.pdf',
            size: resumeBlob.size,
            lastPercent: 40,
            blob: resumeBlob,
        });
        fakeDb.seed(UPLOAD_INDEXED_DB_STORE, keyWithNull, {
            key: keyWithNull,
            protocol: 's3_multipart',
            id: 'up-2',
            fieldPath: 'resume',
            formKey: 'application',
            fingerprint: 'fp-2',
            createdAt: '2026-12-20T09:01:00.000Z',
            blob: null,
        });
        fakeDb.seed(UPLOAD_INDEXED_DB_STORE, keyWithUndef, {
            key: keyWithUndef,
            protocol: 'tus',
            id: 'up-3',
            fieldPath: 'resume',
            formKey: 'application',
            fingerprint: 'fp-3',
            createdAt: '2026-12-20T09:02:00.000Z',
            blob: undefined,
        });
        fakeDb.seed(UPLOAD_INDEXED_DB_STORE, keyWithoutBlobProp, {
            key: keyWithoutBlobProp,
            protocol: 'tus',
            id: 'up-4',
            fieldPath: 'cover',
            formKey: 'application',
            fingerprint: 'fp-4',
            createdAt: '2026-12-20T09:03:00.000Z',
        });

        const store = createUploadIndexedDbStore({
            indexedDb: fakeDb.createFactory(),
        });

        const migrated = await store.get(keyWithBlob);
        expect(fakeDb.openedVersions[0]).toEqual({
            name: UPLOAD_INDEXED_DB_NAME,
            version: 2,
        });
        expect(migrated).not.toBeNull();
        expect(migrated?.blob).toBe(resumeBlob);
        expect(await migrated?.blob?.text()).toBe('resume-binary-bytes');

        // Metadata store MUST NOT retain inline `blob` key after migration.
        const rawMeta1 = fakeDb.readRaw(UPLOAD_INDEXED_DB_STORE, keyWithBlob);
        expect(rawMeta1).toBeDefined();
        expect('blob' in (rawMeta1 ?? {})).toBe(false);
        expect(fakeDb.readRaw(UPLOAD_INDEXED_DB_BLOB_STORE, keyWithBlob)).toEqual({
            key: keyWithBlob,
            blob: resumeBlob,
        });

        // Explicit null blob migrated cleanly and stripped from metadata.
        const rawMeta2 = fakeDb.readRaw(UPLOAD_INDEXED_DB_STORE, keyWithNull);
        expect('blob' in (rawMeta2 ?? {})).toBe(false);
        expect(fakeDb.readRaw(UPLOAD_INDEXED_DB_BLOB_STORE, keyWithNull)).toEqual({
            key: keyWithNull,
            blob: null,
        });

        // Explicit undefined blob stripped without creating a corrupt blob record.
        const rawMeta3 = fakeDb.readRaw(UPLOAD_INDEXED_DB_STORE, keyWithUndef);
        expect('blob' in (rawMeta3 ?? {})).toBe(false);
        expect(fakeDb.readRaw(UPLOAD_INDEXED_DB_BLOB_STORE, keyWithUndef)).toBeUndefined();

        // Record without blob key stays readable.
        const untouched = await store.get(keyWithoutBlobProp);
        expect(untouched?.id).toBe('up-4');
        expect(untouched?.blob).toBeUndefined();

        // Metadata-only update with explicit `blob: undefined` MUST preserve the migrated blob.
        const metadataUpdate: UploadIndexedDbRecord = {
            key: keyWithBlob,
            protocol: 'tus',
            id: 'up-1',
            fieldPath: 'resume',
            formKey: 'application',
            fingerprint: 'fp-1',
            createdAt: '2026-12-20T09:00:00.000Z',
            filename: 'resume.pdf',
            size: resumeBlob.size,
            lastPercent: 85,
            blob: undefined,
        };
        await store.put(metadataUpdate);

        const afterPut = await store.get(keyWithBlob);
        expect(afterPut?.lastPercent).toBe(85);
        expect(afterPut?.blob).toBe(resumeBlob);
        expect(await afterPut?.blob?.text()).toBe('resume-binary-bytes');
        expect('blob' in (fakeDb.readRaw(UPLOAD_INDEXED_DB_STORE, keyWithBlob) ?? {})).toBe(false);

        const byField = await store.findByField('application', 'resume');
        const found = byField.find((entry) => entry.key === keyWithBlob);
        expect(found?.blob).toBe(resumeBlob);

        // Passing `blob: null` explicitly clears the stored blob.
        await store.put({ ...metadataUpdate, blob: null });
        const cleared = await store.get(keyWithBlob);
        expect(cleared?.blob).toBeNull();
        expect(fakeDb.readRaw(UPLOAD_INDEXED_DB_BLOB_STORE, keyWithBlob)).toEqual({
            key: keyWithBlob,
            blob: null,
        });

        store.dispose();
    });
});
