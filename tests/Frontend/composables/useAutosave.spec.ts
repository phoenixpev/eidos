import { mount } from '@vue/test-utils';
import { defineComponent, h, nextTick, ref } from 'vue';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import AutosaveStatus from '@/components/core/AutosaveStatus.vue';
import { provideFormBuilderPlugin } from '@/composables/context';
import { useAutosave, type UseAutosaveOptions } from '@/composables/useAutosave';
import { useFormBuilder } from '@/composables/useFormBuilder';
import { createStorageAutosaveDriver } from '@/drivers/storageAutosaveDriver';
import { FormHttpError } from '@/engine/http';
import { createRegistry } from '@/registry/createRegistry';
import type {
    AutosaveController,
    AutosaveDriver,
    AutosaveDriverContext,
    AutosaveStoredEntry,
    FieldSchema,
    FormAutosaveConfig,
    FormBuilderRuntime,
    FormSchema,
    PendingAutosaveRestore,
} from '@/types';

function makeAutosaveConfig(overrides: Partial<FormAutosaveConfig> = {}): FormAutosaveConfig {
    return {
        enabled: true,
        driver: 'local_storage',
        debounceMs: 300,
        endpoint: null,
        ttlHours: 24,
        pendingRestore: null,
        ...overrides,
    };
}

function mountAutosave(
    options: UseAutosaveOptions,
    indexedDbDriver?: AutosaveDriver,
): {
    autosave: AutosaveController;
    unmount: () => void;
} {
    let controller!: AutosaveController;
    const Consumer = defineComponent({
        setup() {
            controller = useAutosave(options);
            return () => h('div');
        },
    });
    const Host = defineComponent({
        setup() {
            if (indexedDbDriver) {
                provideFormBuilderPlugin({
                    registry: createRegistry({
                        autosaveDrivers: {
                            indexed_db: indexedDbDriver,
                        },
                    }),
                });
            }
            return () => h(Consumer);
        },
    });
    const wrapper = mount(Host);
    return {
        autosave: controller,
        unmount: () => wrapper.unmount(),
    };
}

function makeMemoryDriver(): AutosaveDriver & {
    entries: Map<string, AutosaveStoredEntry>;
    save: ReturnType<typeof vi.fn<AutosaveDriver['save']>>;
    load: ReturnType<typeof vi.fn<AutosaveDriver['load']>>;
    clear: ReturnType<typeof vi.fn<AutosaveDriver['clear']>>;
} {
    const entries = new Map<string, AutosaveStoredEntry>();
    const keyFor = (ctx: AutosaveDriverContext): string =>
        `${ctx.storageScope ?? 'default'}:${ctx.formId}:${ctx.subjectKey ?? 'new'}`;

    const driver = {
        entries,
        save: vi.fn<AutosaveDriver['save']>(async (entry, ctx) => {
            entries.set(keyFor(ctx), entry);
            return { savedAt: entry.savedAt, version: entry.version };
        }),
        load: vi.fn<AutosaveDriver['load']>(async (ctx) => {
            return entries.get(keyFor(ctx)) ?? null;
        }),
        clear: vi.fn<AutosaveDriver['clear']>(async (ctx) => {
            entries.delete(keyFor(ctx));
        }),
    };
    return driver;
}

async function flushAsync(): Promise<void> {
    await Promise.resolve();
    await Promise.resolve();
    await nextTick();
    await Promise.resolve();
}

describe('useAutosave', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        vi.setSystemTime(new Date('2026-12-20T12:00:00.000Z'));
        window.localStorage.clear();
        window.sessionStorage.clear();
    });

    afterEach(() => {
        vi.useRealTimers();
        window.localStorage.clear();
        window.sessionStorage.clear();
    });

    it('debounces rapid scheduleSave calls and persists to local_storage', async () => {
        const values = ref<Record<string, unknown>>({ title: 'First' });
        const statusEvents: Array<{ status: string; savedAt: string | null }> = [];
        const setItemSpy = vi.spyOn(Storage.prototype, 'setItem');

        const { autosave, unmount } = mountAutosave({
            formId: 'article-form',
            version: 2,
            config: makeAutosaveConfig({ driver: 'local_storage', debounceMs: 300 }),
            contextToken: 'tok_1',
            getValues: () => values.value,
            getActiveStep: () => 'details',
            onStatusChange: (payload) => statusEvents.push(payload),
        });

        autosave.scheduleSave();
        values.value = { title: 'Second' };
        await vi.advanceTimersByTimeAsync(150);
        autosave.scheduleSave();
        values.value = { title: 'Final' };
        await vi.advanceTimersByTimeAsync(299);
        expect(setItemSpy).not.toHaveBeenCalled();

        await vi.advanceTimersByTimeAsync(1);
        await flushAsync();

        expect(setItemSpy).toHaveBeenCalledTimes(1);
        const stored = JSON.parse(window.localStorage.getItem('fb:autosave:article-form') ?? 'null');
        expect(stored).toMatchObject({
            version: 2,
            lastActiveStep: 'details',
            savedAt: '2026-12-20T12:00:00.450Z',
            values: { title: 'Final' },
        });
        expect(autosave.status.value).toBe('saved');
        expect(statusEvents.map((e) => e.status)).toEqual(['saving', 'saved']);

        setItemSpy.mockRestore();
        unmount();
    });

    it('supports session_storage driver independently from local_storage', async () => {
        const { autosave, unmount } = mountAutosave({
            formId: 'wizard',
            version: 1,
            config: makeAutosaveConfig({ driver: 'session_storage' }),
            contextToken: 'tok_sess',
            getValues: () => ({ email: 'alice@example.com' }),
        });

        await autosave.saveNow();

        expect(window.localStorage.getItem('fb:autosave:wizard')).toBeNull();
        const stored = JSON.parse(window.sessionStorage.getItem('fb:autosave:wizard') ?? 'null');
        expect(stored.values).toEqual({ email: 'alice@example.com' });
        unmount();
    });

    it('strips excludePaths including wildcard items.*.secret without mutating source values', async () => {
        const source: Record<string, unknown> = {
            name: 'Project X',
            password: 'super-secret-password',
            items: [
                { label: 'Row 1', secret: 'tok_1' },
                { label: 'Row 2', secret: 'tok_2' },
            ],
        };

        const { autosave, unmount } = mountAutosave({
            formId: 'secure-form',
            version: 1,
            config: makeAutosaveConfig({ driver: 'local_storage' }),
            contextToken: 'tok_sec',
            getValues: () => source,
            excludePaths: ['password', 'items.*.secret'],
        });

        await autosave.saveNow();

        const stored = JSON.parse(window.localStorage.getItem('fb:autosave:secure-form') ?? 'null');
        expect(stored.values).toEqual({
            name: 'Project X',
            items: [{ label: 'Row 1' }, { label: 'Row 2' }],
        });
        // Original object stays untouched
        expect(source.password).toBe('super-secret-password');
        expect((source.items as Array<Record<string, unknown>>)[0]?.secret).toBe('tok_1');
        unmount();
    });

    it('recovers gracefully from corrupt JSON in storage, purges the entry, and surfaces an error status', async () => {
        window.localStorage.setItem('fb:autosave:broken-form', '{not-valid-json');

        const { autosave, unmount } = mountAutosave({
            formId: 'broken-form',
            version: 1,
            config: makeAutosaveConfig({ driver: 'local_storage' }),
            contextToken: 'tok_err',
            getValues: () => ({}),
        });

        await flushAsync();

        expect(autosave.status.value).toBe('error');
        expect(autosave.error.value).not.toBeNull();
        expect(autosave.pendingRestore.value).toBeNull();
        expect(window.localStorage.getItem('fb:autosave:broken-form')).toBeNull();
        unmount();
    });

    it('clears stale pendingRestore when saveNow() persists a new snapshot', async () => {
        window.localStorage.setItem(
            'fb:autosave:stale-restore-form',
            JSON.stringify({
                savedAt: '2026-12-20T11:30:00.000Z',
                version: 1,
                lastActiveStep: 'step-1',
                values: { title: 'Stale draft' },
            }),
        );

        const values = ref<Record<string, unknown>>({ title: 'Current draft' });
        const { autosave, unmount } = mountAutosave({
            formId: 'stale-restore-form',
            version: 1,
            config: makeAutosaveConfig({ driver: 'local_storage' }),
            contextToken: 'tok_stale',
            getValues: () => values.value,
        });

        await flushAsync();
        expect(autosave.pendingRestore.value).not.toBeNull();

        await autosave.saveNow();

        expect(autosave.pendingRestore.value).toBeNull();
        expect(autosave.status.value).toBe('saved');
        const stored = JSON.parse(
            window.localStorage.getItem('fb:autosave:stale-restore-form') ?? 'null',
        );
        expect(stored.values).toEqual({ title: 'Current draft' });
        unmount();
    });

    it('pauses local saves on QuotaExceededError without throwing uncaught', async () => {
        const driver = createStorageAutosaveDriver('local');
        const quotaError = new DOMException('Storage quota exceeded.', 'QuotaExceededError');
        const realLocalStorage = window.localStorage;
        const previousDescriptor = Object.getOwnPropertyDescriptor(window, 'localStorage');
        let shouldThrowQuota = true;
        const setItemSpy = vi.fn((key: string, value: string) => {
            if (shouldThrowQuota) {
                throw quotaError;
            }
            realLocalStorage.setItem(key, value);
        });
        const wrappedStorage: Storage = {
            get length() {
                return realLocalStorage.length;
            },
            clear: () => realLocalStorage.clear(),
            getItem: (key: string) => realLocalStorage.getItem(key),
            key: (index: number) => realLocalStorage.key(index),
            removeItem: (key: string) => realLocalStorage.removeItem(key),
            setItem: setItemSpy,
        };
        Object.defineProperty(window, 'localStorage', {
            configurable: true,
            value: wrappedStorage,
        });

        try {
            const { autosave, unmount } = mountAutosave({
                formId: 'quota-form',
                version: 1,
                config: makeAutosaveConfig({ driver: 'local_storage' }),
                contextToken: 'tok_quota',
                driver,
                getValues: () => ({ title: 'Too large' }),
            });

            await expect(autosave.saveNow()).resolves.toBeUndefined();
            expect(setItemSpy).toHaveBeenCalledTimes(1);
            expect(autosave.status.value).toBe('error');
            expect(autosave.error.value).not.toBeNull();

            // Subsequent saves remain paused until clear() resets the quota guard
            await expect(autosave.saveNow()).resolves.toBeUndefined();
            expect(setItemSpy).toHaveBeenCalledTimes(1);
            expect(autosave.status.value).toBe('error');
            expect(autosave.error.value).not.toBeNull();

            shouldThrowQuota = false;
            await autosave.clear();
            await autosave.saveNow();
            expect(setItemSpy).toHaveBeenCalledTimes(2);
            expect(autosave.status.value).toBe('saved');
            expect(autosave.error.value).toBeNull();
            const stored = JSON.parse(realLocalStorage.getItem('fb:autosave:quota-form') ?? 'null');
            expect(stored.values).toEqual({ title: 'Too large' });
            unmount();
        } finally {
            if (previousDescriptor) {
                Object.defineProperty(window, 'localStorage', previousDescriptor);
            }
        }
    });

    it('detects pendingRestore only when savedAt is newer than referenceUpdatedAt', async () => {
        window.localStorage.setItem(
            'fb:autosave:newer-form',
            JSON.stringify({
                savedAt: '2026-12-20T11:30:00.000Z',
                version: 1,
                lastActiveStep: 'step-2',
                values: { name: 'Recovered' },
            }),
        );

        const newer = mountAutosave({
            formId: 'newer-form',
            version: 1,
            config: makeAutosaveConfig({ driver: 'local_storage' }),
            contextToken: 'tok_new',
            getValues: () => ({ name: 'Original' }),
            referenceUpdatedAt: '2026-12-20T11:00:00.000Z',
        });
        await flushAsync();
        expect(newer.autosave.pendingRestore.value).toEqual({
            savedAt: '2026-12-20T11:30:00.000Z',
            version: 1,
            lastActiveStep: 'step-2',
            values: { name: 'Recovered' },
        });
        newer.unmount();

        // Older than model updated_at must NOT offer restore
        const older = mountAutosave({
            formId: 'newer-form',
            version: 1,
            config: makeAutosaveConfig({ driver: 'local_storage' }),
            contextToken: 'tok_old',
            getValues: () => ({ name: 'Fresh DB Value' }),
            referenceUpdatedAt: '2026-12-20T11:45:00.000Z',
        });
        await flushAsync();
        expect(older.autosave.pendingRestore.value).toBeNull();
        older.unmount();
    });

    it('supports restore() and discard() flows', async () => {
        const savedEntry: PendingAutosaveRestore = {
            savedAt: '2026-12-20T11:55:00.000Z',
            version: 1,
            lastActiveStep: 'billing',
            values: { company: 'Acme Ltd' },
        };
        window.localStorage.setItem(
            'fb:autosave:restore-form',
            JSON.stringify({ ...savedEntry, clientTabId: 'tab-1' }),
        );
        const onRestore = vi.fn();

        const first = mountAutosave({
            formId: 'restore-form',
            version: 1,
            config: makeAutosaveConfig({ driver: 'local_storage' }),
            contextToken: 'tok_r',
            getValues: () => ({ company: '' }),
            onRestore,
        });
        await flushAsync();
        expect(first.autosave.pendingRestore.value).toEqual(savedEntry);

        first.autosave.restore();
        expect(first.autosave.pendingRestore.value).toBeNull();
        expect(onRestore).toHaveBeenCalledWith(savedEntry);
        first.unmount();

        // Discard clears storage and resets status to idle
        const second = mountAutosave({
            formId: 'restore-form',
            version: 1,
            config: makeAutosaveConfig({ driver: 'local_storage' }),
            contextToken: 'tok_d',
            getValues: () => ({ company: '' }),
        });
        await flushAsync();
        expect(second.autosave.pendingRestore.value).not.toBeNull();

        await second.autosave.discard();
        expect(second.autosave.pendingRestore.value).toBeNull();
        expect(second.autosave.status.value).toBe('idle');
        expect(second.autosave.savedAt.value).toBeNull();
        expect(window.localStorage.getItem('fb:autosave:restore-form')).toBeNull();
        second.unmount();
    });

    const singleTenantCases: Array<{ label: string; config: Partial<FormAutosaveConfig> }> = [
        { label: 'omitted', config: {} },
        { label: 'null', config: { storageScope: null } },
        { label: 'empty string', config: { storageScope: '' } },
    ];

    it.each(singleTenantCases)(
        'keeps legacy fb:autosave:{formId} key when storageScope is $label',
        async ({ config }) => {
            const { autosave, unmount } = mountAutosave({
                formId: 'single-tenant-form',
                version: 1,
                config: makeAutosaveConfig({ driver: 'local_storage', ...config }),
                contextToken: 'tok_single',
                getValues: () => ({ title: 'Single tenant' }),
            });

            await autosave.saveNow();

            expect(window.localStorage.length).toBe(1);
            const stored = JSON.parse(
                window.localStorage.getItem('fb:autosave:single-tenant-form') ?? 'null',
            );
            expect(stored.values).toEqual({ title: 'Single tenant' });

            await autosave.discard();
            expect(window.localStorage.getItem('fb:autosave:single-tenant-form')).toBeNull();
            unmount();
        },
    );

    it.each(['local_storage', 'session_storage'] as const)(
        'isolates drafts across storageScope values in %s',
        async (driver) => {
            const storage =
                driver === 'local_storage' ? window.localStorage : window.sessionStorage;

            const tenantA = mountAutosave({
                formId: 'scoped-form',
                version: 1,
                config: makeAutosaveConfig({ driver, storageScope: 'scope-a' }),
                contextToken: 'tok_a',
                getValues: () => ({ title: 'Tenant A draft' }),
            });
            await tenantA.autosave.saveNow();
            tenantA.unmount();

            expect(storage.getItem('fb:autosave:scoped-form')).toBeNull();
            expect(storage.getItem('fb:autosave:scope-b:scoped-form')).toBeNull();
            expect(
                JSON.parse(storage.getItem('fb:autosave:scope-a:scoped-form') ?? 'null').values,
            ).toEqual({ title: 'Tenant A draft' });

            // Loading and discarding under scope-b must not read or delete scope-a's draft
            const tenantB = mountAutosave({
                formId: 'scoped-form',
                version: 1,
                config: makeAutosaveConfig({ driver, storageScope: 'scope-b' }),
                contextToken: 'tok_b',
                getValues: () => ({ title: 'Tenant B draft' }),
            });
            await flushAsync();
            expect(tenantB.autosave.pendingRestore.value).toBeNull();

            await tenantB.autosave.discard();
            expect(
                JSON.parse(storage.getItem('fb:autosave:scope-a:scoped-form') ?? 'null').values,
            ).toEqual({ title: 'Tenant A draft' });

            await tenantB.autosave.saveNow();
            expect(
                JSON.parse(storage.getItem('fb:autosave:scope-b:scoped-form') ?? 'null').values,
            ).toEqual({ title: 'Tenant B draft' });
            expect(
                JSON.parse(storage.getItem('fb:autosave:scope-a:scoped-form') ?? 'null').values,
            ).toEqual({ title: 'Tenant A draft' });

            await tenantB.autosave.discard();
            expect(storage.getItem('fb:autosave:scope-b:scoped-form')).toBeNull();
            tenantB.unmount();

            // Unscoped (single-tenant) load and discard must not touch scope-a's draft either
            const unscoped = mountAutosave({
                formId: 'scoped-form',
                version: 1,
                config: makeAutosaveConfig({ driver, storageScope: null }),
                contextToken: 'tok_unscoped',
                getValues: () => ({ title: '' }),
            });
            await flushAsync();
            expect(unscoped.autosave.pendingRestore.value).toBeNull();
            await unscoped.autosave.discard();
            unscoped.unmount();

            // Re-mounting scope-a still restores Tenant A's untouched draft
            const tenantAReloaded = mountAutosave({
                formId: 'scoped-form',
                version: 1,
                config: makeAutosaveConfig({ driver, storageScope: 'scope-a' }),
                contextToken: 'tok_a_reload',
                getValues: () => ({ title: '' }),
            });
            await flushAsync();
            expect(tenantAReloaded.autosave.pendingRestore.value?.values).toEqual({
                title: 'Tenant A draft',
            });
            tenantAReloaded.unmount();
        },
    );

    describe('offline queue fallback and reconnect flush', () => {
        const originalOnLineDescriptor = Object.getOwnPropertyDescriptor(
            window.navigator,
            'onLine',
        );

        function setNavigatorOnLine(online: boolean): void {
            Object.defineProperty(window.navigator, 'onLine', {
                configurable: true,
                get: () => online,
            });
        }

        afterEach(() => {
            if (originalOnLineDescriptor) {
                Object.defineProperty(window.navigator, 'onLine', originalOnLineDescriptor);
            } else {
                delete (window.navigator as { onLine?: boolean }).onLine;
            }
        });

        it('passes subjectKey, queues to indexed_db when navigator.onLine is false, and flushes on online event', async () => {
            setNavigatorOnLine(false);
            const queueDriver = makeMemoryDriver();
            const serverDriver: AutosaveDriver = {
                save: vi.fn<AutosaveDriver['save']>(async (entry) => ({
                    savedAt: entry.savedAt,
                    version: entry.version,
                })),
                load: vi.fn<AutosaveDriver['load']>(async () => null),
                clear: vi.fn<AutosaveDriver['clear']>(async () => undefined),
            };
            const onSaved = vi.fn();

            const { autosave, unmount } = mountAutosave(
                {
                    formId: 'order-form',
                    version: 3,
                    config: makeAutosaveConfig({
                        driver: 'database',
                        endpoint: '/_form-builder/order-form/autosave',
                        storageScope: 'scope-t1',
                        subjectKey: '42',
                        offlineQueue: true,
                    }),
                    contextToken: 'tok_off',
                    driver: serverDriver,
                    getValues: () => ({ customer: 'Offline Corp' }),
                    excludePaths: ['secret'],
                    onSaved,
                },
                queueDriver,
            );

            await autosave.saveNow();

            expect(serverDriver.save).not.toHaveBeenCalled();
            expect(queueDriver.save).toHaveBeenCalledTimes(1);
            expect(queueDriver.save.mock.calls[0]?.[1]).toMatchObject({
                storageScope: 'scope-t1',
                subjectKey: '42',
            });
            expect(autosave.status.value).toBe('offline');
            expect(onSaved).toHaveBeenCalledTimes(1);

            const statusWrapper = mount(AutosaveStatus, {
                props: { status: autosave.status.value, savedAt: autosave.savedAt.value },
            });
            expect(statusWrapper.attributes('data-state')).toBe('offline');
            expect(statusWrapper.text()).toContain('Offline — saved locally');
            expect(statusWrapper.attributes('role')).toBe('status');
            expect(statusWrapper.attributes('aria-live')).toBe('polite');
            expect(statusWrapper.classes()).toContain('text-fb-warning');
            statusWrapper.unmount();

            // Reconnect triggers automatic flush to server and clears offline queue
            setNavigatorOnLine(true);
            window.dispatchEvent(new Event('online'));
            await flushAsync();
            await flushAsync();

            expect(serverDriver.save).toHaveBeenCalledTimes(1);
            expect(serverDriver.save).toHaveBeenCalledWith(
                expect.objectContaining({
                    version: 3,
                    values: { customer: 'Offline Corp' },
                }),
                expect.objectContaining({
                    storageScope: 'scope-t1',
                    subjectKey: '42',
                }),
            );
            expect(queueDriver.clear).toHaveBeenCalledTimes(1);
            expect(autosave.status.value).toBe('saved');

            unmount();
        });

        it('queues on network TypeError but NOT on FormHttpError or AbortError', async () => {
            setNavigatorOnLine(true);
            const queueDriver = makeMemoryDriver();
            const serverSave = vi
                .fn<AutosaveDriver['save']>()
                .mockRejectedValueOnce(new TypeError('Failed to fetch'))
                .mockRejectedValueOnce(new FormHttpError('Unprocessable', 422, 'validation'))
                .mockRejectedValueOnce(new DOMException('Aborted', 'AbortError'));
            const serverDriver: AutosaveDriver = {
                save: serverSave,
                load: vi.fn(async () => null),
                clear: vi.fn(async () => undefined),
            };

            const { autosave, unmount } = mountAutosave(
                {
                    formId: 'invoice-form',
                    version: 1,
                    config: makeAutosaveConfig({
                        driver: 'database',
                        endpoint: '/_form-builder/invoice-form/autosave',
                        offlineQueue: true,
                    }),
                    contextToken: 'tok_net',
                    driver: serverDriver,
                    getValues: () => ({ title: 'Draft' }),
                },
                queueDriver,
            );

            // 1. Network TypeError -> queued offline
            await autosave.saveNow();
            expect(queueDriver.save).toHaveBeenCalledTimes(1);
            expect(autosave.status.value).toBe('offline');

            // 2. HTTP 422 FormHttpError -> NOT queued, error status
            await autosave.saveNow();
            expect(queueDriver.save).toHaveBeenCalledTimes(1);
            expect(autosave.status.value).toBe('error');

            // 3. AbortError -> NOT queued and never flips to offline
            await autosave.saveNow();
            expect(queueDriver.save).toHaveBeenCalledTimes(1);
            expect(autosave.status.value).not.toBe('offline');

            unmount();
        });

        it('surfaces restore conflict instead of overwriting when server referenceUpdatedAt is newer than queued entry', async () => {
            setNavigatorOnLine(false);
            const queueDriver = makeMemoryDriver();
            const serverDriver: AutosaveDriver = {
                save: vi.fn<AutosaveDriver['save']>(async (entry) => ({
                    savedAt: entry.savedAt,
                    version: entry.version,
                })),
                load: vi.fn(async () => null),
                clear: vi.fn(async () => undefined),
            };
            const referenceUpdatedAt = ref<string | null>('2026-12-20T11:00:00.000Z');

            const { autosave, unmount } = mountAutosave(
                {
                    formId: 'conflict-form',
                    version: 1,
                    config: makeAutosaveConfig({
                        driver: 'database',
                        endpoint: '/_form-builder/conflict-form/autosave',
                        offlineQueue: true,
                    }),
                    contextToken: 'tok_conf',
                    driver: serverDriver,
                    referenceUpdatedAt,
                    getValues: () => ({ title: 'Local offline edit' }),
                },
                queueDriver,
            );

            await autosave.saveNow();
            expect(autosave.status.value).toBe('offline');

            // Server record updated after offline edit
            referenceUpdatedAt.value = '2026-12-20T13:00:00.000Z';
            setNavigatorOnLine(true);
            window.dispatchEvent(new Event('online'));
            await flushAsync();
            await flushAsync();

            expect(serverDriver.save).not.toHaveBeenCalled();
            expect(autosave.pendingRestore.value?.values).toEqual({
                title: 'Local offline edit',
            });
            expect(autosave.status.value).toBe('idle');

            unmount();
        });

        it('removes window online/offline listeners on unmount', async () => {
            const removeSpy = vi.spyOn(window, 'removeEventListener');
            const { unmount } = mountAutosave(
                {
                    formId: 'cleanup-form',
                    version: 1,
                    config: makeAutosaveConfig({
                        driver: 'database',
                        endpoint: '/_form-builder/cleanup-form/autosave',
                        offlineQueue: true,
                    }),
                    contextToken: 'tok_clean',
                    getValues: () => ({}),
                },
                makeMemoryDriver(),
            );

            unmount();
            const removedEvents = removeSpy.mock.calls.map(([eventName]) => eventName);
            expect(removedEvents).toContain('online');
            expect(removedEvents).toContain('offline');
            removeSpy.mockRestore();
        });
    });

    describe('useFormBuilder cross-tab merge and sensitive field exclusion', () => {
        const originalBroadcastDescriptor = Object.getOwnPropertyDescriptor(
            window,
            'BroadcastChannel',
        );

        class TestBroadcastChannel {
            static instances = new Map<string, Set<TestBroadcastChannel>>();

            readonly name: string;
            onmessage: ((event: MessageEvent<unknown>) => void) | null = null;
            closed = false;

            constructor(name: string) {
                this.name = name;
                let bucket = TestBroadcastChannel.instances.get(name);
                if (!bucket) {
                    bucket = new Set<TestBroadcastChannel>();
                    TestBroadcastChannel.instances.set(name, bucket);
                }
                bucket.add(this);
            }

            postMessage(data: unknown): void {
                const payload = structuredClone(data);
                const peers = TestBroadcastChannel.instances.get(this.name);
                if (!peers) {
                    return;
                }
                for (const peer of peers) {
                    if (!peer.closed) {
                        peer.onmessage?.({ data: payload } as MessageEvent<unknown>);
                    }
                }
            }

            close(): void {
                this.closed = true;
                TestBroadcastChannel.instances.get(this.name)?.delete(this);
            }
        }

        function makeField(overrides: Partial<FieldSchema> & { name: string; path: string }): FieldSchema {
            return {
                nodeType: 'field',
                component: 'text',
                label: overrides.name,
                placeholder: null,
                hint: null,
                tooltip: null,
                prefix: null,
                suffix: null,
                icon: null,
                copyable: false,
                columnSpan: null,
                columnStart: null,
                labelPosition: null,
                wrapperClass: null,
                inputClass: null,
                default: null,
                required: false,
                disabled: false,
                readonly: false,
                clearWhenHidden: null,
                validateOn: null,
                validationDebounceMs: null,
                errorDisplay: null,
                inputMask: null,
                unmaskOnSubmit: true,
                deprecated: null,
                conditions: {
                    visible: null,
                    disabled: null,
                    readonly: null,
                    required: null,
                    fetch: null,
                },
                overrides: [],
                props: {},
                options: [],
                remote: null,
                ...overrides,
            };
        }

        function makeNestedGroupSchema(
            initialValues: Record<string, unknown>,
            autosaveOverrides: Partial<FormAutosaveConfig> = {},
        ): FormSchema {
            return {
                id: 'nested-sync-form',
                version: 1,
                contextToken: 'tok_sync',
                errorBag: 'nested-sync-form',
                mode: 'single_page',
                endpoint: { url: '/sync', method: 'POST' },
                ui: {
                    theme: 'default',
                    density: 'comfortable',
                    columns: 12,
                    gap: 4,
                    labelPosition: 'top',
                    showProgress: false,
                    dirtyGuard: false,
                    clearWhenHidden: 'on_submit',
                    timezone: 'UTC',
                    wizardNavigation: 'linear',
                    errorDisplay: { strategy: 'first', placement: 'inline' },
                    modal: { size: 'lg', side: 'right', hideTitle: false },
                },
                validation: {
                    mode: 'on_submit',
                    usePrecognition: false,
                    endpoint: '',
                    debounceMs: 350,
                },
                autosave: makeAutosaveConfig({
                    driver: 'local_storage',
                    crossTabSync: true,
                    debounceMs: 100,
                    ...autosaveOverrides,
                }),
                drafts: {
                    enabled: false,
                    activeDraftId: null,
                    endpoint: null,
                    availableDrafts: [],
                },
                initialValues,
                readOnlyValues: {},
                deprecatedFields: {},
                schema: [
                    {
                        nodeType: 'container',
                        component: 'group',
                        name: 'profile',
                        path: 'profile',
                        label: 'Profile',
                        description: null,
                        icon: null,
                        columnSpan: null,
                        columnStart: null,
                        disabled: false,
                        readonly: false,
                        conditions: { visible: null, disabled: null, readonly: null },
                        props: {},
                        children: [
                            makeField({
                                name: 'display_name',
                                path: 'profile.display_name',
                            }),
                            makeField({
                                name: 'api_key',
                                path: 'profile.api_key',
                                props: { sensitive: true },
                            }),
                            makeField({
                                name: 'local_note',
                                path: 'profile.local_note',
                                excludeFromAutosave: true,
                            }),
                        ],
                    },
                    makeField({
                        name: 'tags',
                        path: 'tags',
                    }),
                ],
                actions: { position: 'footer', align: 'end', items: [] },
            };
        }

        function mountFormBuilder(schema: FormSchema): {
            runtime: FormBuilderRuntime;
            unmount: () => void;
        } {
            let runtime!: FormBuilderRuntime;
            const Host = defineComponent({
                setup() {
                    runtime = useFormBuilder(schema);
                    return () => h('div');
                },
            });
            const wrapper = mount(Host);
            return {
                runtime,
                unmount: () => wrapper.unmount(),
            };
        }

        beforeEach(() => {
            TestBroadcastChannel.instances.clear();
            vi.stubGlobal('BroadcastChannel', TestBroadcastChannel);
        });

        afterEach(() => {
            TestBroadcastChannel.instances.clear();
            vi.unstubAllGlobals();
            if (originalBroadcastDescriptor) {
                Object.defineProperty(window, 'BroadcastChannel', originalBroadcastDescriptor);
            }
        });

        it('preserves excluded sibling fields inside a nested Group during applyRemoteTabUpdate and omits sensitive fields from broadcasts', async () => {
            const tabA = mountFormBuilder(
                makeNestedGroupSchema({
                    profile: {
                        display_name: 'Alice',
                        api_key: 'sk-live-secret',
                        local_note: 'Keep local',
                    },
                    tags: ['old'],
                }),
            );
            const tabB = mountFormBuilder(
                makeNestedGroupSchema({
                    profile: {
                        display_name: 'Alice',
                        api_key: 'tab-b-secret',
                        local_note: 'Tab B excluded note',
                    },
                    tags: ['keep-until-merge'],
                }),
            );

            tabA.runtime.setValue('profile.display_name', 'Alice Updated');
            tabA.runtime.setValue('tags', ['new-1', 'new-2']);
            await tabA.runtime.autosave.saveNow();
            await flushAsync();

            const remoteMessage = tabB.runtime.remoteTabUpdate.value;
            expect(remoteMessage?.type).toBe('autosave_updated');
            expect(remoteMessage?.values).toEqual({
                profile: {
                    display_name: 'Alice Updated',
                },
                tags: ['new-1', 'new-2'],
            });
            const syncedProfile = remoteMessage?.values?.profile as Record<string, unknown>;
            expect(syncedProfile.api_key).toBeUndefined();
            expect(syncedProfile.local_note).toBeUndefined();

            // Applying remote update deep-merges nested plain objects and replaces arrays atomically
            tabB.runtime.applyRemoteTabUpdate();
            await flushAsync();

            expect(tabB.runtime.values.profile).toEqual({
                display_name: 'Alice Updated',
                api_key: 'tab-b-secret',
                local_note: 'Tab B excluded note',
            });
            expect(tabB.runtime.values.tags).toEqual(['new-1', 'new-2']);

            // Prototype-pollution keys in incoming remote payload are ignored
            const tabBChannel = Array.from(
                TestBroadcastChannel.instances.get('fb:sync:default:nested-sync-form:new') ?? [],
            )[1];
            expect(tabBChannel).toBeDefined();
            tabBChannel?.onmessage?.({
                data: {
                    v: 1,
                    type: 'autosave_updated',
                    tabId: 'other-tab',
                    formId: 'nested-sync-form',
                    timestamp: '2026-12-20T12:05:00.000Z',
                    values: JSON.parse('{"__proto__":{"polluted":true},"profile":{"display_name":"Safe"}}'),
                },
            } as MessageEvent<unknown>);
            await flushAsync();

            tabB.runtime.applyRemoteTabUpdate();
            expect(Object.prototype.hasOwnProperty.call({}, 'polluted')).toBe(false);
            expect(tabB.runtime.values.profile).toEqual({
                display_name: 'Safe',
                api_key: 'tab-b-secret',
                local_note: 'Tab B excluded note',
            });

            tabA.unmount();
            tabB.unmount();
        });

        it('preserves excluded sibling fields inside a nested Group during autosave onRestore', async () => {
            window.localStorage.setItem(
                'fb:autosave:nested-sync-form',
                JSON.stringify({
                    savedAt: '2026-12-20T12:10:00.000Z',
                    version: 1,
                    lastActiveStep: null,
                    values: {
                        profile: {
                            display_name: 'Restored Alice',
                        },
                        tags: ['restored'],
                    },
                }),
            );

            const { runtime, unmount } = mountFormBuilder(
                makeNestedGroupSchema({
                    profile: {
                        display_name: 'Initial Alice',
                        api_key: 'initial-secret',
                        local_note: 'Initial note',
                    },
                    tags: ['initial'],
                }),
            );
            await flushAsync();

            expect(runtime.autosave.pendingRestore.value).not.toBeNull();
            runtime.autosave.restore();
            await flushAsync();

            expect(runtime.values.profile).toEqual({
                display_name: 'Restored Alice',
                api_key: 'initial-secret',
                local_note: 'Initial note',
            });
            expect(runtime.values.tags).toEqual(['restored']);

            unmount();
        });
    });
});
