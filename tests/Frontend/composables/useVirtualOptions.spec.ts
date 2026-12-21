import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { computed, effectScope, nextTick, onScopeDispose, shallowRef } from 'vue';
import {
    DEFAULT_VIRTUAL_THRESHOLD,
    registerVirtualizer,
    resetVirtualizerCacheForTests,
    useVirtualOptions,
    type UseVirtualizerFn,
    type VirtualItemSlice,
} from '@/composables/useVirtualOptions';

async function flushMicrotasks(): Promise<void> {
    await Promise.resolve();
    await nextTick();
    await Promise.resolve();
    await nextTick();
}

function createFakeVirtualizer(onDispose?: () => void) {
    const scrollToIndex = vi.fn();
    const measure = vi.fn();
    let lastOptions: {
        count: number;
        getScrollElement: () => Element | null;
        estimateSize: (index: number) => number;
        overscan: number;
        enabled?: boolean;
    } | null = null;

    const fn: UseVirtualizerFn = (options) => {
        if (onDispose) {
            onScopeDispose(onDispose);
        }

        return computed(() => {
            lastOptions = options.value;
            const visibleCount = Math.min(options.value.count, 5);
            const items: VirtualItemSlice[] = [];
            for (let i = 0; i < visibleCount; i += 1) {
                const size = options.value.estimateSize(i);
                items.push({
                    key: i,
                    index: i,
                    start: i * size,
                    end: (i + 1) * size,
                    size,
                });
            }
            return {
                getVirtualItems: () => items,
                getTotalSize: () => options.value.count * options.value.estimateSize(0),
                scrollToIndex,
                measure,
            };
        });
    };

    return {
        fn,
        scrollToIndex,
        measure,
        getLastOptions: () => lastOptions,
    };
}

// Note: Wave 2D.5a adds a real `@tanstack/vue-virtual` integration test after `pnpm add -D`.
describe('useVirtualOptions', () => {
    beforeEach(() => {
        resetVirtualizerCacheForTests();
    });

    afterEach(() => {
        resetVirtualizerCacheForTests();
    });

    it('keeps 50 items non-virtualized and activates strictly at 51 items', async () => {
        const fake = createFakeVirtualizer();
        registerVirtualizer(fake.fn);

        const count = shallowRef<number>(DEFAULT_VIRTUAL_THRESHOLD);
        const scrollEl = shallowRef<HTMLElement | null>(null);
        const scope = effectScope();

        const api = scope.run(() =>
            useVirtualOptions({
                count,
                scrollElement: scrollEl,
                estimateSize: 40,
            }),
        );

        expect(api).toBeDefined();
        expect(DEFAULT_VIRTUAL_THRESHOLD).toBe(50);
        expect(api!.isVirtualized.value).toBe(false);
        expect(api!.virtualItems.value).toEqual([]);
        expect(api!.totalSize.value).toBe(0);

        count.value = 51;
        await flushMicrotasks();

        expect(api!.isModuleAvailable.value).toBe(true);
        expect(api!.isVirtualized.value).toBe(true);
        expect(api!.virtualItems.value).toHaveLength(5);
        expect(api!.totalSize.value).toBe(51 * 40);
        expect(fake.getLastOptions()?.overscan).toBe(5);

        api!.scrollToIndex(120, 'center');
        expect(fake.scrollToIndex).toHaveBeenCalledWith(50, { align: 'center' });

        api!.measure();
        expect(fake.measure).toHaveBeenCalledTimes(1);

        // Dropping back to 50 disables virtualization immediately.
        count.value = 50;
        await flushMicrotasks();

        expect(api!.isVirtualized.value).toBe(false);
        expect(api!.virtualItems.value).toEqual([]);
        expect(api!.totalSize.value).toBe(0);

        scope.stop();
    });

    it('respects enabled: false and custom thresholds', async () => {
        const fake = createFakeVirtualizer();
        registerVirtualizer(fake.fn);

        const enabled = shallowRef<boolean>(false);
        const count = shallowRef<number>(10);
        const scope = effectScope();

        const api = scope.run(() =>
            useVirtualOptions({
                count,
                scrollElement: null,
                enabled,
                threshold: 10,
            }),
        );

        expect(api!.isVirtualized.value).toBe(false);

        count.value = 11;
        await flushMicrotasks();
        expect(api!.isVirtualized.value).toBe(false);

        enabled.value = true;
        await flushMicrotasks();
        expect(api!.isVirtualized.value).toBe(true);

        scope.stop();
    });

    it('falls back silently when injected loader rejects', async () => {
        const rejectingLoader = vi.fn(() => Promise.reject(new Error('Module not found')));
        const count = shallowRef<number>(250);
        const scope = effectScope();

        const api = scope.run(() =>
            useVirtualOptions({
                count,
                scrollElement: null,
                loader: rejectingLoader,
            }),
        );

        await flushMicrotasks();

        expect(rejectingLoader).toHaveBeenCalledTimes(1);
        expect(api!.isModuleAvailable.value).toBe(false);
        expect(api!.isVirtualized.value).toBe(false);
        expect(api!.virtualItems.value).toEqual([]);
        expect(api!.totalSize.value).toBe(0);

        // Subsequent count updates do not retry the failing loader on this instance.
        count.value = 50;
        await flushMicrotasks();
        count.value = 500;
        await flushMicrotasks();
        expect(rejectingLoader).toHaveBeenCalledTimes(1);

        scope.stop();
    });

    it('falls back silently when injected loader resolves to null', async () => {
        const nullLoader = vi.fn(async () => null);
        const scope = effectScope();

        const api = scope.run(() =>
            useVirtualOptions({
                count: 100,
                scrollElement: null,
                loader: nullLoader,
            }),
        );

        await flushMicrotasks();

        expect(nullLoader).toHaveBeenCalledTimes(1);
        expect(api!.isModuleAvailable.value).toBe(false);
        expect(api!.isVirtualized.value).toBe(false);

        scope.stop();
    });

    it('loads asynchronously via injected loader and disposes virtualizer scope on unmount', async () => {
        const onDispose = vi.fn();
        const fake = createFakeVirtualizer(onDispose);
        const loader = vi.fn(async () => fake.fn);
        const scope = effectScope();

        const api = scope.run(() =>
            useVirtualOptions({
                count: 80,
                scrollElement: null,
                loader,
            }),
        );

        expect(api!.isVirtualized.value).toBe(false);
        await flushMicrotasks();

        expect(loader).toHaveBeenCalledTimes(1);
        expect(api!.isVirtualized.value).toBe(true);
        expect(api!.totalSize.value).toBe(80 * 36);

        scope.stop();
        expect(onDispose).toHaveBeenCalledTimes(1);
    });
});
