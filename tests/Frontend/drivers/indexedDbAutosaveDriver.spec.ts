import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { reactive } from 'vue';
import {
    buildIndexedDbKey,
    createIndexedDbAutosaveDriver,
    type AutosaveDriverContextWithSubject,
} from '@/drivers/indexedDbAutosaveDriver';
import type { AutosaveStoredEntry } from '@/types';

interface FakeIdbOptions {
    openError?: DOMException | Error | null;
    throwOnOpen?: DOMException | Error | null;
    putError?: DOMException | Error | null;
    throwOnTransaction?: DOMException | Error | null;
    blockOpen?: boolean;
    onPut?: (storeName: string, value: unknown) => void;
    onDelete?: (storeName: string, key: unknown) => void;
    onGet?: (storeName: string, key: unknown) => void;
}

class FakeIdbDatabaseControl {
    readonly stores = new Map<string, Map<string, unknown>>();
    options: FakeIdbOptions;
    openCount = 0;

    constructor(options: FakeIdbOptions = {}) {
        this.options = options;
    }

    seed(storeName: string, key: string, value: unknown): void {
        let store = this.stores.get(storeName);
        if (!store) {
            store = new Map<string, unknown>();
            this.stores.set(storeName, store);
        }
        store.set(key, value);
    }

    read(storeName: string, key: string): unknown {
        return this.stores.get(storeName)?.get(key);
    }

    createFactory(): IDBFactory {
        const control = this;

        const factory = {
            open(_name: string, _version?: number): IDBOpenDBRequest {
                control.openCount += 1;
                if (control.options.throwOnOpen) {
                    throw control.options.throwOnOpen;
                }

                const openRequest = {
                    result: null as IDBDatabase | null,
                    error: null as DOMException | null,
                    onupgradeneeded: null as ((ev: IDBVersionChangeEvent) => void) | null,
                    onsuccess: null as ((ev: Event) => void) | null,
                    onerror: null as ((ev: Event) => void) | null,
                    onblocked: null as ((ev: Event) => void) | null,
                };

                queueMicrotask(() => {
                    if (control.options.blockOpen) {
                        openRequest.onblocked?.(new Event('blocked'));
                        return;
                    }
                    if (control.options.openError) {
                        openRequest.error = control.options.openError as DOMException;
                        openRequest.onerror?.(new Event('error'));
                        return;
                    }

                    const db = {
                        objectStoreNames: {
                            contains: (name: string): boolean => control.stores.has(name),
                        },
                        onversionchange: null as ((ev: Event) => void) | null,
                        onclose: null as ((ev: Event) => void) | null,
                        close: vi.fn(() => {
                            db.onclose?.(new Event('close'));
                        }),
                        createObjectStore(name: string, _opts?: IDBObjectStoreParameters): IDBObjectStore {
                            if (!control.stores.has(name)) {
                                control.stores.set(name, new Map<string, unknown>());
                            }
                            return {} as IDBObjectStore;
                        },
                        transaction(storeNames: string | string[], _mode?: IDBTransactionMode): IDBTransaction {
                            if (control.options.throwOnTransaction) {
                                throw control.options.throwOnTransaction;
                            }
                            const targetStoreName = Array.isArray(storeNames)
                                ? (storeNames[0] ?? '')
                                : storeNames;

                            let aborted = false;
                            let completed = false;
                            let scheduled = false;

                            const tx = {
                                error: null as DOMException | null,
                                oncomplete: null as ((ev: Event) => void) | null,
                                onerror: null as ((ev: Event) => void) | null,
                                onabort: null as ((ev: Event) => void) | null,
                                abort(): void {
                                    if (completed || aborted) {
                                        return;
                                    }
                                    aborted = true;
                                    queueMicrotask(() => {
                                        tx.onabort?.(new Event('abort'));
                                    });
                                },
                                objectStore(name: string): IDBObjectStore {
                                    const backing = control.stores.get(name ?? targetStoreName);
                                    if (!backing) {
                                        throw new DOMException(
                                            `Object store "${name}" not found.`,
                                            'NotFoundError',
                                        );
                                    }

                                    const scheduleFinish = (fn?: () => void): void => {
                                        if (scheduled) {
                                            return;
                                        }
                                        scheduled = true;
                                        queueMicrotask(() => {
                                            if (aborted || completed) {
                                                return;
                                            }
                                            fn?.();
                                            if (aborted || completed) {
                                                return;
                                            }
                                            completed = true;
                                            tx.oncomplete?.(new Event('complete'));
                                        });
                                    };

                                    return {
                                        put(value: unknown): IDBRequest<IDBValidKey> {
                                            const req = {
                                                result: undefined as unknown as IDBValidKey,
                                                error: null as DOMException | null,
                                                onsuccess: null as ((ev: Event) => void) | null,
                                                onerror: null as ((ev: Event) => void) | null,
                                            };
                                            control.options.onPut?.(name, value);
                                            scheduleFinish(() => {
                                                if (control.options.putError) {
                                                    tx.error = control.options.putError as DOMException;
                                                    req.error = control.options.putError as DOMException;
                                                    aborted = true;
                                                    req.onerror?.(new Event('error'));
                                                    tx.onerror?.(new Event('error'));
                                                    return;
                                                }
                                                const key = (value as { key: string }).key;
                                                backing.set(key, structuredClone(value));
                                                req.result = key;
                                                req.onsuccess?.(new Event('success'));
                                            });
                                            return req as unknown as IDBRequest<IDBValidKey>;
                                        },
                                        get(key: IDBValidKey): IDBRequest<unknown> {
                                            const req = {
                                                result: undefined as unknown,
                                                error: null as DOMException | null,
                                                onsuccess: null as ((ev: Event) => void) | null,
                                                onerror: null as ((ev: Event) => void) | null,
                                            };
                                            control.options.onGet?.(name, key);
                                            scheduleFinish(() => {
                                                const found = backing.get(String(key));
                                                req.result =
                                                    found === undefined ? undefined : structuredClone(found);
                                                req.onsuccess?.(new Event('success'));
                                            });
                                            return req as unknown as IDBRequest<unknown>;
                                        },
                                        delete(key: IDBValidKey): IDBRequest<undefined> {
                                            const req = {
                                                result: undefined,
                                                error: null as DOMException | null,
                                                onsuccess: null as ((ev: Event) => void) | null,
                                                onerror: null as ((ev: Event) => void) | null,
                                            };
                                            control.options.onDelete?.(name, key);
                                            scheduleFinish(() => {
                                                backing.delete(String(key));
                                                req.onsuccess?.(new Event('success'));
                                            });
                                            return req as unknown as IDBRequest<undefined>;
                                        },
                                    } as unknown as IDBObjectStore;
                                },
                            };

                            return tx as unknown as IDBTransaction;
                        },
                    } as unknown as IDBDatabase;

                    openRequest.result = db;
                    openRequest.onupgradeneeded?.(new Event('upgradeneeded') as IDBVersionChangeEvent);
                    openRequest.onsuccess?.(new Event('success'));
                });

                return openRequest as unknown as IDBOpenDBRequest;
            },
        };

        return factory as unknown as IDBFactory;
    }
}

function makeContext(
    overrides: Partial<AutosaveDriverContextWithSubject> = {},
): AutosaveDriverContextWithSubject {
    return {
        formId: 'invoice-form',
        version: 1,
        endpoint: null,
        contextToken: 'tok_123',
        ttlHours: 24,
        clientTabId: 'tab-1',
        storageScope: null,
        subjectKey: null,
        ...overrides,
    };
}

function makeEntry(overrides: Partial<AutosaveStoredEntry> = {}): AutosaveStoredEntry {
    return {
        savedAt: '2026-12-21T12:00:00.000Z',
        version: 1,
        lastActiveStep: 'details',
        clientTabId: 'tab-1',
        values: { customer: 'Acme Corp', total: 120 },
        ...overrides,
    };
}

describe('indexedDbAutosaveDriver', () => {
    const originalDescriptor = Object.getOwnPropertyDescriptor(globalThis, 'indexedDB');

    function setIndexedDb(value: IDBFactory | undefined): void {
        Object.defineProperty(globalThis, 'indexedDB', {
            configurable: true,
            writable: true,
            value,
        });
    }

    beforeEach(() => {
        vi.useFakeTimers();
        vi.setSystemTime(new Date('2026-12-21T12:05:00.000Z'));
    });

    afterEach(() => {
        vi.useRealTimers();
        if (originalDescriptor) {
            Object.defineProperty(globalThis, 'indexedDB', originalDescriptor);
        } else {
            delete (globalThis as { indexedDB?: IDBFactory }).indexedDB;
        }
    });

    it('builds scoped keys matching fb:idb:{scope}:{formId}:{subject}', () => {
        expect(buildIndexedDbKey('order')).toBe('fb:idb:default:order:new');
        expect(buildIndexedDbKey('order', null, null)).toBe('fb:idb:default:order:new');
        expect(buildIndexedDbKey('order', '', '')).toBe('fb:idb:default:order:new');
        expect(buildIndexedDbKey('order', 'tenant-a')).toBe('fb:idb:tenant-a:order:new');
        expect(buildIndexedDbKey('order', 'tenant-a', '42')).toBe('fb:idb:tenant-a:order:42');
        expect(buildIndexedDbKey('order', null, '42')).toBe('fb:idb:default:order:42');
    });

    it('performs save, load, and clear round-trip', async () => {
        const fake = new FakeIdbDatabaseControl();
        setIndexedDb(fake.createFactory());
        const driver = createIndexedDbAutosaveDriver({ dbName: 'test_db', storeName: 'drafts' });
        const ctx = makeContext();
        const entry = makeEntry();

        const saveResult = await driver.save(entry, ctx);
        expect(saveResult).toEqual({
            savedAt: entry.savedAt,
            version: entry.version,
        });

        const loaded = await driver.load(ctx);
        expect(loaded).toEqual(entry);

        await driver.clear(ctx);
        expect(await driver.load(ctx)).toBeNull();
    });

    it('isolates entries by storageScope and subjectKey', async () => {
        const fake = new FakeIdbDatabaseControl();
        setIndexedDb(fake.createFactory());
        const driver = createIndexedDbAutosaveDriver();

        const tenantANew = makeContext({ storageScope: 'scope-a', subjectKey: null });
        const tenantARecord = makeContext({ storageScope: 'scope-a', subjectKey: '99' });
        const tenantBNew = makeContext({ storageScope: 'scope-b', subjectKey: null });

        await driver.save(makeEntry({ values: { owner: 'A-new' } }), tenantANew);
        await driver.save(makeEntry({ values: { owner: 'A-99' } }), tenantARecord);
        await driver.save(makeEntry({ values: { owner: 'B-new' } }), tenantBNew);

        expect((await driver.load(tenantANew))?.values).toEqual({ owner: 'A-new' });
        expect((await driver.load(tenantARecord))?.values).toEqual({ owner: 'A-99' });
        expect((await driver.load(tenantBNew))?.values).toEqual({ owner: 'B-new' });

        await driver.clear(tenantARecord);
        expect(await driver.load(tenantARecord)).toBeNull();
        expect((await driver.load(tenantANew))?.values).toEqual({ owner: 'A-new' });
        expect((await driver.load(tenantBNew))?.values).toEqual({ owner: 'B-new' });
    });

    it('strips Vue reactive proxies via JSON clone before putting into IndexedDB', async () => {
        let capturedRecord: unknown = null;
        const fake = new FakeIdbDatabaseControl({
            onPut: (_store, value) => {
                capturedRecord = value;
            },
        });
        setIndexedDb(fake.createFactory());
        const driver = createIndexedDbAutosaveDriver();

        const reactiveValues = reactive({
            title: 'Reactive Form',
            items: [{ qty: 2, note: 'Widget' }],
        });

        await driver.save(makeEntry({ values: reactiveValues }), makeContext());
        expect(capturedRecord).not.toBeNull();
        expect(
            (capturedRecord as { values: Record<string, unknown> }).values,
        ).toEqual({
            title: 'Reactive Form',
            items: [{ qty: 2, note: 'Widget' }],
        });

        // Mutating original reactive state must not mutate persisted record
        reactiveValues.title = 'Mutated';
        expect((await driver.load(makeContext()))?.values).toEqual({
            title: 'Reactive Form',
            items: [{ qty: 2, note: 'Widget' }],
        });
    });

    it('evicts expired entries on load() and returns null', async () => {
        const fake = new FakeIdbDatabaseControl();
        setIndexedDb(fake.createFactory());
        const driver = createIndexedDbAutosaveDriver();
        const ctx = makeContext({ ttlHours: 2 });

        await driver.save(
            makeEntry({ savedAt: '2026-12-21T09:00:00.000Z', values: { stale: true } }),
            ctx,
        );

        const loaded = await driver.load(ctx);
        expect(loaded).toBeNull();
        expect(fake.read('autosaves', 'fb:idb:default:invoice-form:new')).toBeUndefined();
    });

    it('degrades gracefully when indexedDB is missing (SSR)', async () => {
        setIndexedDb(undefined);
        const driver = createIndexedDbAutosaveDriver();
        const ctx = makeContext();

        expect(await driver.save(makeEntry(), ctx)).toBeNull();
        expect(await driver.load(ctx)).toBeNull();
        await expect(driver.clear(ctx)).resolves.toBeUndefined();
    });

    it('rejects cleanly on SecurityError and InvalidStateError without caching broken handles', async () => {
        const fake = new FakeIdbDatabaseControl({
            openError: new DOMException('Permission denied.', 'SecurityError'),
        });
        setIndexedDb(fake.createFactory());
        const driver = createIndexedDbAutosaveDriver();
        const ctx = makeContext();

        await expect(driver.save(makeEntry(), ctx)).rejects.toMatchObject({
            name: 'SecurityError',
        });

        fake.options.openError = null;
        fake.options.throwOnTransaction = new DOMException('Connection closing.', 'InvalidStateError');

        await expect(driver.load(ctx)).rejects.toMatchObject({
            name: 'InvalidStateError',
        });

        // Once recovered, driver opens a fresh DB handle and succeeds
        fake.options.throwOnTransaction = null;
        await expect(driver.save(makeEntry(), ctx)).resolves.toEqual({
            savedAt: '2026-12-21T12:00:00.000Z',
            version: 1,
        });
    });

    it('pauses writes on QuotaExceededError until clear() is called', async () => {
        const onPut = vi.fn();
        const fake = new FakeIdbDatabaseControl({
            putError: new DOMException('Quota exceeded.', 'QuotaExceededError'),
            onPut,
        });
        setIndexedDb(fake.createFactory());
        const driver = createIndexedDbAutosaveDriver();
        const ctx = makeContext();

        await expect(driver.save(makeEntry(), ctx)).rejects.toMatchObject({
            name: 'QuotaExceededError',
        });
        expect(onPut).toHaveBeenCalledTimes(1);

        // Subsequent save must fail fast without attempting another put
        await expect(driver.save(makeEntry(), ctx)).rejects.toThrow(/quota/i);
        expect(onPut).toHaveBeenCalledTimes(1);

        fake.options.putError = null;
        await driver.clear(ctx);

        await expect(driver.save(makeEntry(), ctx)).resolves.toEqual({
            savedAt: '2026-12-21T12:00:00.000Z',
            version: 1,
        });
        expect(onPut).toHaveBeenCalledTimes(2);
    });

    it('rejects with AbortError when signal is already aborted or aborted mid-flight', async () => {
        const fake = new FakeIdbDatabaseControl();
        setIndexedDb(fake.createFactory());
        const driver = createIndexedDbAutosaveDriver();

        const preAborted = new AbortController();
        preAborted.abort();
        await expect(
            driver.save(makeEntry(), makeContext({ signal: preAborted.signal })),
        ).rejects.toMatchObject({ name: 'AbortError' });

        const midFlight = new AbortController();
        const loadPromise = driver.load(makeContext({ signal: midFlight.signal }));
        midFlight.abort();
        await expect(loadPromise).rejects.toMatchObject({ name: 'AbortError' });
    });

    it('clears invalid stored records and throws a descriptive error on load()', async () => {
        const fake = new FakeIdbDatabaseControl();
        fake.seed('autosaves', 'fb:idb:default:invoice-form:new', {
            key: 'fb:idb:default:invoice-form:new',
            corrupt: true,
        });
        setIndexedDb(fake.createFactory());
        const driver = createIndexedDbAutosaveDriver();

        await expect(driver.load(makeContext())).rejects.toThrow(/invalid format/i);
        expect(fake.read('autosaves', 'fb:idb:default:invoice-form:new')).toBeUndefined();
    });
});
