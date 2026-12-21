import { mount } from '@vue/test-utils';
import { defineComponent, h, nextTick, ref } from 'vue';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { useAutosave, type UseAutosaveOptions } from '@/composables/useAutosave';
import { createStorageAutosaveDriver } from '@/drivers/storageAutosaveDriver';
import type { AutosaveController, FormAutosaveConfig, PendingAutosaveRestore } from '@/types';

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

function mountAutosave(options: UseAutosaveOptions): {
    autosave: AutosaveController;
    unmount: () => void;
} {
    let controller!: AutosaveController;
    const Host = defineComponent({
        setup() {
            controller = useAutosave(options);
            return () => h('div');
        },
    });
    const wrapper = mount(Host);
    return {
        autosave: controller,
        unmount: () => wrapper.unmount(),
    };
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
});
