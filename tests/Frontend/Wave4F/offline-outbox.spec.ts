import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { nextTick } from 'vue';
import FormOfflineBanner from '@/components/offline/FormOfflineBanner.vue';
import FormOutbox from '@/components/offline/FormOutbox.vue';
import { hasWebCrypto } from '@/offline/crypto';
import {
    clearOwnerOutbox,
    decryptItemFromStorage,
    encryptItemForStorage,
    getCryptoKeyRecord,
    getOutboxItem,
    openOutboxDb,
    prepareFileRecordForStorage,
    purgeSubmittedOlderThan,
    putOutboxItem,
    resolveStoredFileBytes,
} from '@/offline/database';
import {
    AUTOSAVE_STORE_NAME,
    KEYS_STORE_NAME,
    OUTBOX_DB_NAME,
    OUTBOX_DB_VERSION,
    OUTBOX_FILES_STORE_NAME,
    OUTBOX_STORE_NAME,
    generateClientItemId,
    isValidClientItemId,
    replaceOfflineFilePlaceholder,
} from '@/offline/schema';
import type { OfflineQueueItem } from '@/types/offline';

class FakeOutboxIndexedDb {
    readonly stores = new Map<string, Map<string, unknown>>();
    readonly keyPaths = new Map<string, string>();
    version: number;
    lastOpen: { name: string; version: number | undefined } | null = null;

    constructor(initialVersion = 1) {
        this.version = initialVersion;
        if (initialVersion >= 1) {
            this.stores.set(AUTOSAVE_STORE_NAME, new Map<string, unknown>());
            this.keyPaths.set(AUTOSAVE_STORE_NAME, 'key');
        }
    }

    seed(storeName: string, key: string, value: unknown): void {
        let store = this.stores.get(storeName);
        if (!store) {
            store = new Map<string, unknown>();
            this.stores.set(storeName, store);
        }
        store.set(key, value);
    }

    createFactory(): IDBFactory {
        const control = this;

        const factory = {
            open(name: string, requestedVersion?: number): IDBOpenDBRequest {
                control.lastOpen = { name, version: requestedVersion };
                const targetVersion = requestedVersion ?? control.version;

                const openReq = {
                    result: null as IDBDatabase | null,
                    error: null as DOMException | null,
                    onupgradeneeded: null as ((ev: IDBVersionChangeEvent) => void) | null,
                    onsuccess: null as ((ev: Event) => void) | null,
                    onerror: null as ((ev: Event) => void) | null,
                    onblocked: null as ((ev: Event) => void) | null,
                };

                queueMicrotask(() => {
                    const db = {
                        objectStoreNames: {
                            contains: (storeName: string): boolean => control.stores.has(storeName),
                        },
                        onversionchange: null as ((ev: Event) => void) | null,
                        close(): void {},
                        createObjectStore(
                            storeName: string,
                            options?: IDBObjectStoreParameters,
                        ): IDBObjectStore {
                            if (!control.stores.has(storeName)) {
                                control.stores.set(storeName, new Map<string, unknown>());
                            }
                            if (typeof options?.keyPath === 'string') {
                                control.keyPaths.set(storeName, options.keyPath);
                            }
                            return {} as IDBObjectStore;
                        },
                        transaction(storeNames: string | string[]): IDBTransaction {
                            const names = Array.isArray(storeNames) ? storeNames : [storeNames];
                            let pending = 0;
                            const tx = {
                                error: null as DOMException | null,
                                oncomplete: null as ((ev: Event) => void) | null,
                                onerror: null as ((ev: Event) => void) | null,
                                onabort: null as ((ev: Event) => void) | null,
                                abort(): void {
                                    tx.onabort?.(new Event('abort'));
                                },
                                objectStore(storeName: string): IDBObjectStore {
                                    if (!names.includes(storeName)) {
                                        throw new Error(`Store ${storeName} not in tx`);
                                    }
                                    const backing = control.stores.get(storeName);
                                    if (!backing) {
                                        throw new Error(`Missing store ${storeName}`);
                                    }
                                    const keyPath = control.keyPaths.get(storeName) ?? 'key';

                                    const enqueue = (work: () => void): void => {
                                        pending += 1;
                                        queueMicrotask(() => {
                                            work();
                                            pending -= 1;
                                            if (pending === 0) {
                                                tx.oncomplete?.(new Event('complete'));
                                            }
                                        });
                                    };

                                    return {
                                        get(key: IDBValidKey): IDBRequest<unknown> {
                                            const req = {
                                                result: undefined as unknown,
                                                error: null as DOMException | null,
                                                onsuccess: null as ((ev: Event) => void) | null,
                                                onerror: null as ((ev: Event) => void) | null,
                                            };
                                            enqueue(() => {
                                                req.result = backing.get(String(key));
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
                                            enqueue(() => {
                                                req.result = Array.from(backing.values());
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
                                            enqueue(() => {
                                                const key = String(
                                                    (value as Record<string, unknown>)[keyPath],
                                                );
                                                backing.set(key, value);
                                                req.result = key;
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
                                            enqueue(() => {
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

                    openReq.result = db;
                    if (targetVersion > control.version) {
                        const oldVersion = control.version;
                        control.version = targetVersion;
                        openReq.onupgradeneeded?.({
                            oldVersion,
                            newVersion: targetVersion,
                        } as unknown as IDBVersionChangeEvent);
                    }
                    openReq.onsuccess?.(new Event('success'));
                });

                return openReq as unknown as IDBOpenDBRequest;
            },
        };

        return factory as unknown as IDBFactory;
    }
}

function makeItem(overrides: Partial<OfflineQueueItem> = {}): OfflineQueueItem {
    return {
        clientItemId: generateClientItemId(Date.parse('2026-12-23T10:00:00.000Z')),
        formKey: 'site-inspection',
        formLabel: 'Site Inspection',
        ownerKey: 'user:7',
        idempotencyKey: 'idem-1',
        contextToken: 'tok_secret_ctx',
        offlineUntil: '2026-12-30T10:00:00.000Z',
        formVersion: 2,
        schemaHash: 'hash-1',
        values: { inspector: 'Grace', note: 'Clear weather' },
        fileIds: [],
        status: 'queued',
        attempts: 0,
        nextAttemptAt: null,
        lastError: null,
        localReference: 'LOCAL-7F3K',
        serverReference: null,
        capturedAt: '2026-12-23T10:00:00.000Z',
        updatedAt: '2026-12-23T10:00:00.000Z',
        ...overrides,
    };
}

describe('offline outbox v2 schema, crypto, banner, and outbox UI', () => {
    afterEach(() => {
        vi.unstubAllGlobals();
        document.body.innerHTML = '';
    });

    it('upgrades eidos_form_builder_autosave to v2 while preserving v1 autosaves and creating all outbox stores', async () => {
        expect(OUTBOX_DB_NAME).toBe('eidos_form_builder_autosave');
        expect(OUTBOX_DB_VERSION).toBe(2);

        const fake = new FakeOutboxIndexedDb(1);
        fake.seed(AUTOSAVE_STORE_NAME, 'fb:draft:1', { key: 'fb:draft:1', values: { draft: true } });

        const db = await openOutboxDb({ indexedDb: fake.createFactory() });

        expect(fake.lastOpen).toEqual({
            name: 'eidos_form_builder_autosave',
            version: 2,
        });
        expect(db.objectStoreNames.contains(AUTOSAVE_STORE_NAME)).toBe(true);
        expect(db.objectStoreNames.contains(OUTBOX_STORE_NAME)).toBe(true);
        expect(db.objectStoreNames.contains(OUTBOX_FILES_STORE_NAME)).toBe(true);
        expect(db.objectStoreNames.contains(KEYS_STORE_NAME)).toBe(true);
        expect(fake.stores.get(AUTOSAVE_STORE_NAME)?.get('fb:draft:1')).toEqual({
            key: 'fb:draft:1',
            values: { draft: true },
        });
    });

    it('encrypts and decrypts payloads with WebCrypto when available and falls back safely when absent', async () => {
        const fake = new FakeOutboxIndexedDb(1);
        const db = await openOutboxDb({ indexedDb: fake.createFactory() });
        const item = makeItem();

        expect(hasWebCrypto()).toBe(true);

        const encryptedItem = await encryptItemForStorage(db, item, true);
        expect(encryptedItem.encrypted).toBe(true);
        expect(encryptedItem.values).toEqual({});
        expect(encryptedItem.contextToken).toBe('');
        expect(encryptedItem.encryptedPayload).not.toBeNull();

        const keyRecord = await getCryptoKeyRecord(db, item.ownerKey);
        expect(keyRecord?.key.extractable).toBe(false);

        const decrypted = await decryptItemFromStorage(db, encryptedItem);
        expect(decrypted).toEqual({
            values: item.values,
            contextToken: item.contextToken,
        });

        const encodedPhoto = new TextEncoder().encode('photo-bytes');
        const fileBytes = new ArrayBuffer(encodedPhoto.byteLength);
        new Uint8Array(fileBytes).set(encodedPhoto);
        const encryptedFile = await prepareFileRecordForStorage(
            db,
            item.ownerKey,
            {
                localFileId: 'file-1',
                clientItemId: item.clientItemId,
                formKey: item.formKey,
                field: 'photo',
                name: 'photo.png',
                type: 'image/png',
                size: fileBytes.byteLength,
                sha256: null,
                uploadEndpoint: '/uploads',
                bytes: fileBytes,
            },
            true,
        );
        expect(encryptedFile.encrypted).toBe(true);
        const resolved = await resolveStoredFileBytes(db, item.ownerKey, encryptedFile);
        expect(new TextDecoder().decode(resolved ?? new ArrayBuffer(0))).toBe('photo-bytes');

        // Fallback when WebCrypto is unavailable
        vi.stubGlobal('crypto', undefined);
        expect(hasWebCrypto()).toBe(false);

        const fallbackItem = await encryptItemForStorage(db, item, true);
        expect(fallbackItem.encrypted).toBe(false);
        expect(fallbackItem.encryptedPayload).toBeNull();
        expect(fallbackItem.values).toEqual(item.values);
        expect(await decryptItemFromStorage(db, fallbackItem)).toEqual({
            values: item.values,
            contextToken: item.contextToken,
        });
    });

    it('supports ULID ids, placeholder replacement, owner clear, and submitted retention purge', async () => {
        const id = generateClientItemId(Date.parse('2026-12-23T10:00:00.000Z'));
        expect(isValidClientItemId(id)).toBe(true);
        expect(isValidClientItemId('client:invalid')).toBe(false);

        const replaced = replaceOfflineFilePlaceholder(
            {
                attachment: 'offline-file:f1',
                nested: ['offline-file:f1', 'keep'],
            },
            'offline-file:f1',
            'tmp_abc123',
        );
        expect(replaced).toEqual({
            attachment: 'tmp_abc123',
            nested: ['tmp_abc123', 'keep'],
        });

        const fake = new FakeOutboxIndexedDb(1);
        const db = await openOutboxDb({ indexedDb: fake.createFactory() });
        const staleSubmitted = makeItem({
            status: 'submitted',
            updatedAt: '2026-12-01T00:00:00.000Z',
        });
        const freshQueued = makeItem({
            ownerKey: 'user:9',
            status: 'queued',
            updatedAt: '2026-12-23T10:00:00.000Z',
        });

        await putOutboxItem(db, staleSubmitted);
        await putOutboxItem(db, freshQueued);

        expect(
            await purgeSubmittedOlderThan(db, 7 * 24 * 60 * 60 * 1000, Date.parse('2026-12-23T12:00:00.000Z')),
        ).toBe(1);
        expect(await getOutboxItem(db, staleSubmitted.clientItemId)).toBeNull();
        expect(await clearOwnerOutbox(db, 'user:9')).toBe(1);
        expect(await getOutboxItem(db, freshQueued.clientItemId)).toBeNull();
    });

    it('renders a persistent polite status region and shows FormOfflineBanner only when offline and enabled', async () => {
        const onlineWrapper = mount(FormOfflineBanner, {
            props: { online: true, offlineEnabled: true },
        });
        const persistentStatus = onlineWrapper.find('[role="status"]');
        expect(persistentStatus.exists()).toBe(true);
        expect(persistentStatus.attributes('aria-live')).toBe('polite');
        expect(persistentStatus.attributes('aria-atomic')).toBe('true');
        expect(onlineWrapper.find('[data-slot="offline-banner"]').exists()).toBe(false);

        const initialStatusEl = persistentStatus.element;
        await onlineWrapper.setProps({ online: false });
        expect(onlineWrapper.find('[role="status"]').element).toBe(initialStatusEl);
        const transitionedBanner = onlineWrapper.find('[data-slot="offline-banner"]');
        expect(transitionedBanner.exists()).toBe(true);
        expect(transitionedBanner.text()).toContain("You're offline");
        onlineWrapper.unmount();

        const disabledWrapper = mount(FormOfflineBanner, {
            props: { online: false, offlineEnabled: false },
        });
        expect(disabledWrapper.find('[role="status"]').attributes('aria-live')).toBe('polite');
        expect(disabledWrapper.find('[data-slot="offline-banner"]').exists()).toBe(false);
        disabledWrapper.unmount();

        const offlineWrapper = mount(FormOfflineBanner, {
            props: { online: false, offlineEnabled: true },
        });
        const statusRegion = offlineWrapper.find('[role="status"]');
        expect(statusRegion.exists()).toBe(true);
        expect(statusRegion.attributes('aria-live')).toBe('polite');
        expect(statusRegion.attributes('aria-atomic')).toBe('true');
        const banner = statusRegion.find('[data-slot="offline-banner"]');
        expect(banner.exists()).toBe(true);
        expect(banner.attributes('role')).toBeUndefined();
        expect(banner.text()).toContain("You're offline");
        offlineWrapper.unmount();
    });

    it('renders FormOutbox items, emits replay/open/export, and confirms discard via dialog', async () => {
        const emptyWrapper = mount(FormOutbox, { props: { items: [] } });
        expect(emptyWrapper.text()).toContain('Your offline outbox is empty.');
        emptyWrapper.unmount();

        const conflictItem = makeItem({
            status: 'conflict',
            lastError: { code: 'conflict', message: 'Record changed on server' },
        });
        const wrapper = mount(FormOutbox, {
            attachTo: document.body,
            props: { items: [conflictItem] },
        });

        expect(wrapper.text()).toContain('Outbox (1)');
        expect(wrapper.text()).toContain('Conflict');
        expect(wrapper.text()).toContain('LOCAL-7F3K');
        expect(wrapper.text()).toContain('Record changed on server');

        const buttonByText = (label: string) =>
            wrapper.findAll('button').find((btn) => btn.text().trim() === label);

        await buttonByText('Retry all')?.trigger('click');
        await buttonByText('Open')?.trigger('click');
        await buttonByText('Export')?.trigger('click');

        expect(wrapper.emitted('replay')).toHaveLength(1);
        expect(wrapper.emitted('open')).toEqual([[conflictItem.clientItemId]]);
        expect(wrapper.emitted('export')).toEqual([[conflictItem.clientItemId]]);

        await buttonByText('Discard')?.trigger('click');
        await nextTick();
        const confirmBtn = Array.from(document.body.querySelectorAll('button')).find(
            (btn) => btn.textContent?.trim() === 'Discard' && btn.closest('[role="dialog"]'),
        );
        expect(confirmBtn).toBeDefined();
        confirmBtn?.click();
        await nextTick();

        expect(wrapper.emitted('discard')).toEqual([[conflictItem.clientItemId]]);
        wrapper.unmount();
    });
});
