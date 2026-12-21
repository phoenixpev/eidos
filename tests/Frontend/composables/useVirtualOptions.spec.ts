import { useVirtualizer } from '@tanstack/vue-virtual';
import { mount, type VueWrapper } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { computed, effectScope, nextTick, onScopeDispose, shallowRef } from 'vue';
import MultiSelectField from '@/components/fields/MultiSelectField.vue';
import SelectField from '@/components/fields/SelectField.vue';
import {
    FORM_MODAL_DEPTH_KEY as MODAL_DEPTH_KEY_FROM_SFC,
    MAX_MODAL_NESTING_DEPTH as MAX_DEPTH_FROM_SFC,
} from '@/components/core/FormModal.vue';
import {
    FORM_MODAL_DEPTH_KEY,
    MAX_MODAL_NESTING_DEPTH,
    SelectField as SelectFieldFromIndex,
    MultiSelectField as MultiSelectFieldFromIndex,
    ComboboxField as ComboboxFieldFromIndex,
    BlockBuilderLayout as BlockBuilderLayoutFromIndex,
} from '@/index';
import {
    DEFAULT_VIRTUAL_THRESHOLD,
    registerVirtualizer,
    resetVirtualizerCacheForTests,
    useVirtualOptions,
    type UseVirtualizerFn,
    type VirtualItemSlice,
} from '@/composables/useVirtualOptions';
import type { FieldSchema, OptionItem } from '@/types';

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

const realVirtualizerAdapter: UseVirtualizerFn = (options) => useVirtualizer(options);

function makeOptions(count: number, groupCount = 0): OptionItem[] {
    return Array.from({ length: count }, (_, idx) => ({
        value: `opt-${idx}`,
        label: `Option ${idx + 1}`,
        ...(groupCount > 0 ? { group: `Group ${(idx % groupCount) + 1}` } : {}),
    }));
}

function makeField(component: 'select' | 'multi-select', options: OptionItem[], overrides: Partial<FieldSchema> = {}): FieldSchema {
    return {
        nodeType: 'field',
        component,
        name: 'items',
        path: 'items',
        label: 'Items',
        placeholder: 'Select items',
        hint: null,
        tooltip: null,
        prefix: null,
        suffix: null,
        icon: null,
        copyable: false,
        columnSpan: { default: 12 },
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
        options,
        remote: null,
        ...overrides,
    };
}

function mockScrollableContainer(el: HTMLElement, height = 240, scrollHeight = height): void {
    Object.defineProperty(el, 'clientWidth', { value: 320, configurable: true });
    Object.defineProperty(el, 'clientHeight', { value: height, configurable: true });
    Object.defineProperty(el, 'offsetHeight', { value: height, configurable: true });
    Object.defineProperty(el, 'scrollHeight', { value: scrollHeight, configurable: true });
    Object.defineProperty(el, 'getBoundingClientRect', {
        configurable: true,
        value: () => ({
            width: 320,
            height,
            top: 0,
            left: 0,
            right: 320,
            bottom: height,
            x: 0,
            y: 0,
            toJSON: () => ({}),
        }),
    });
    Object.defineProperty(el, 'scrollTo', {
        configurable: true,
        value: (arg: ScrollToOptions | number) => {
            const top = typeof arg === 'number' ? arg : (arg.top ?? 0);
            el.scrollTop = top;
            el.dispatchEvent(new Event('scroll'));
        },
    });
}

describe('useVirtualOptions', () => {
    const wrappers: VueWrapper[] = [];
    let originalGetBoundingClientRect: typeof HTMLElement.prototype.getBoundingClientRect | null =
        null;
    let originalClientWidth: PropertyDescriptor | undefined;
    let originalClientHeight: PropertyDescriptor | undefined;
    let patchedLayoutGetters = false;

    function mockElementLayout(width = 320, height = 240): void {
        originalGetBoundingClientRect = HTMLElement.prototype.getBoundingClientRect;
        originalClientWidth = Object.getOwnPropertyDescriptor(HTMLElement.prototype, 'clientWidth');
        originalClientHeight = Object.getOwnPropertyDescriptor(
            HTMLElement.prototype,
            'clientHeight',
        );
        patchedLayoutGetters = true;

        HTMLElement.prototype.getBoundingClientRect = () => ({
            width,
            height,
            top: 0,
            left: 0,
            right: width,
            bottom: height,
            x: 0,
            y: 0,
            toJSON: () => ({}),
        });
        Object.defineProperty(HTMLElement.prototype, 'clientWidth', {
            configurable: true,
            get: () => width,
        });
        Object.defineProperty(HTMLElement.prototype, 'clientHeight', {
            configurable: true,
            get: () => height,
        });
    }

    function track<T extends VueWrapper>(wrapper: T): T {
        wrappers.push(wrapper);
        return wrapper;
    }

    beforeEach(() => {
        resetVirtualizerCacheForTests();
    });

    afterEach(() => {
        wrappers.splice(0).forEach((w) => w.unmount());
        document.body.innerHTML = '';
        if (originalGetBoundingClientRect) {
            HTMLElement.prototype.getBoundingClientRect = originalGetBoundingClientRect;
            originalGetBoundingClientRect = null;
        }
        if (patchedLayoutGetters) {
            if (originalClientWidth) {
                Object.defineProperty(HTMLElement.prototype, 'clientWidth', originalClientWidth);
            } else {
                Reflect.deleteProperty(HTMLElement.prototype, 'clientWidth');
            }
            if (originalClientHeight) {
                Object.defineProperty(HTMLElement.prototype, 'clientHeight', originalClientHeight);
            } else {
                Reflect.deleteProperty(HTMLElement.prototype, 'clientHeight');
            }
            originalClientWidth = undefined;
            originalClientHeight = undefined;
            patchedLayoutGetters = false;
        }
        vi.unstubAllGlobals();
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

    it('integrates with real @tanstack/vue-virtual for 50 vs 51+ items and scrollToIndex', async () => {
        const scrollEl = document.createElement('div');
        mockScrollableContainer(scrollEl, 240, 200 * 36);
        document.body.appendChild(scrollEl);

        const count = shallowRef<number>(50);
        const scope = effectScope();

        const api = scope.run(() =>
            useVirtualOptions({
                count,
                scrollElement: scrollEl,
                estimateSize: 36,
            }),
        );

        expect(api!.isVirtualized.value).toBe(false);
        expect(api!.virtualItems.value).toEqual([]);

        count.value = 200;
        await vi.waitFor(
            () => {
                expect(api!.isVirtualized.value).toBe(true);
                expect(api!.virtualItems.value.length).toBeGreaterThan(0);
            },
            { timeout: 3000 },
        );

        expect(api!.isModuleAvailable.value).toBe(true);
        expect(api!.isVirtualized.value).toBe(true);
        expect(api!.totalSize.value).toBe(200 * 36);
        expect(api!.virtualItems.value.length).toBeGreaterThan(0);
        expect(api!.virtualItems.value.length).toBeLessThan(200);

        const scrollToSpy = vi.spyOn(scrollEl, 'scrollTo');
        api!.scrollToIndex(150, 'start');
        await flushMicrotasks();

        expect(scrollToSpy).toHaveBeenCalled();
        expect(scrollEl.scrollTop).toBeGreaterThan(0);
        const indices = api!.virtualItems.value.map((item) => item.index);
        expect(indices.some((idx) => idx >= 145)).toBe(true);

        // Dropping back to 50 disables virtualization immediately.
        count.value = 50;
        await flushMicrotasks();
        expect(api!.isVirtualized.value).toBe(false);
        expect(api!.virtualItems.value).toEqual([]);

        scope.stop();
        scrollEl.remove();
    });

    it('routes SelectField > 50 options through virtualized Popover with ARIA setsize/posinset while keeping <= 50 on SelectRoot', async () => {
        registerVirtualizer(realVirtualizerAdapter);

        const static50 = track(
            mount(SelectField, {
                attachTo: document.body,
                props: {
                    field: makeField('select', makeOptions(50)),
                    modelValue: null,
                    id: 'sel-50',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
            }),
        );
        expect(static50.findComponent({ name: 'SelectRoot' }).exists()).toBe(true);
        expect(static50.findComponent({ name: 'PopoverRoot' }).exists()).toBe(false);

        mockElementLayout(320, 240);

        const grouped200 = track(
            mount(SelectField, {
                attachTo: document.body,
                props: {
                    field: makeField('select', makeOptions(200, 4)),
                    modelValue: null,
                    id: 'sel-200',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
            }),
        );
        expect(grouped200.findComponent({ name: 'PopoverRoot' }).exists()).toBe(true);
        expect(grouped200.findComponent({ name: 'SelectRoot' }).exists()).toBe(false);

        await grouped200.get('button#sel-200').trigger('click');
        await vi.waitFor(
            () => {
                const listbox = document.body.querySelector('[role="listbox"]');
                expect(listbox).not.toBeNull();
                expect(listbox!.querySelectorAll('[role="option"]').length).toBeGreaterThan(0);
            },
            { timeout: 3000 },
        );
        await flushMicrotasks();

        const listbox = document.body.querySelector('[role="listbox"]') as HTMLElement;
        const options = Array.from(listbox.querySelectorAll<HTMLButtonElement>('[role="option"]'));
        expect(options.length).toBeGreaterThan(0);
        expect(options.length).toBeLessThan(200);
        for (const opt of options) {
            expect(opt.getAttribute('aria-setsize')).toBe('200');
            const pos = Number(opt.getAttribute('aria-posinset'));
            expect(pos).toBeGreaterThanOrEqual(1);
            expect(pos).toBeLessThanOrEqual(200);
        }
    });

    it('virtualizes MultiSelectField > 50 remote options with ARIA setsize/posinset and keeps RemoteOptionsFooter outside listbox', async () => {
        registerVirtualizer(realVirtualizerAdapter);

        mockElementLayout(320, 240);

        const fetchMock = vi.fn<typeof fetch>().mockResolvedValue(
            new Response(
                JSON.stringify({
                    data: makeOptions(120),
                    meta: { current_page: 1, per_page: 120, has_more: true, total: 240 },
                }),
                { status: 200, headers: { 'content-type': 'application/json' } },
            ),
        );
        vi.stubGlobal('fetch', fetchMock);

        const wrapper = track(
            mount(MultiSelectField, {
                attachTo: document.body,
                props: {
                    field: makeField('multi-select', [], {
                        remote: {
                            endpoint: '/_form-builder/demo/fields/items/options',
                            dependsOn: [],
                            dependencyBehavior: 'clear_and_refetch',
                            searchable: true,
                            minChars: 0,
                            debounceMs: 0,
                            paginated: true,
                            perPage: 120,
                            optionTemplate: 'simple',
                            waitingPlaceholder: null,
                            hydratedSelected: [],
                        },
                    }),
                    modelValue: [],
                    id: 'multi-120',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
            }),
        );

        await wrapper.get('button#multi-120').trigger('click');
        await vi.waitFor(
            () => {
                const listbox = document.body.querySelector('[role="listbox"]');
                expect(listbox).not.toBeNull();
                expect(listbox!.querySelectorAll('[role="option"]').length).toBeGreaterThan(0);
            },
            { timeout: 3000 },
        );
        await flushMicrotasks();

        const listbox = document.body.querySelector('[role="listbox"]') as HTMLElement;
        const options = Array.from(listbox.querySelectorAll<HTMLButtonElement>('[role="option"]'));
        expect(options.length).toBeGreaterThan(0);
        expect(options.length).toBeLessThan(120);
        for (const opt of options) {
            expect(opt.getAttribute('aria-setsize')).toBe('120');
            const pos = Number(opt.getAttribute('aria-posinset'));
            expect(pos).toBeGreaterThanOrEqual(1);
            expect(pos).toBeLessThanOrEqual(120);
        }

        const loadMoreBtn = Array.from(document.body.querySelectorAll('button')).find((btn) =>
            btn.textContent?.includes('Load more'),
        );
        expect(loadMoreBtn).toBeDefined();
        expect(listbox.contains(loadMoreBtn!)).toBe(false);
    });

    it('re-exports FORM_MODAL_DEPTH_KEY and MAX_MODAL_NESTING_DEPTH from package index', () => {
        expect(FORM_MODAL_DEPTH_KEY).toBe(MODAL_DEPTH_KEY_FROM_SFC);
        expect(MAX_MODAL_NESTING_DEPTH).toBe(MAX_DEPTH_FROM_SFC);
        expect(SelectFieldFromIndex).toBe(SelectField);
        expect(MultiSelectFieldFromIndex).toBe(MultiSelectField);
        expect(ComboboxFieldFromIndex).toBeDefined();
        expect(BlockBuilderLayoutFromIndex).toBeDefined();
    });

    it('recovers virtualized focus via requestAnimationFrame when option mounts late and cancels pending RAF on unmount', async () => {
        const queuedRafs = new Map<number, FrameRequestCallback>();
        let rafSeq = 1;
        vi.stubGlobal(
            'requestAnimationFrame',
            vi.fn((cb: FrameRequestCallback) => {
                const id = rafSeq++;
                queuedRafs.set(id, cb);
                return id;
            }),
        );
        const cancelSpy = vi.fn((id: number) => {
            queuedRafs.delete(id);
        });
        vi.stubGlobal('cancelAnimationFrame', cancelSpy);

        // Return a virtualizer that initially omits index 0, then renders it on demand.
        let renderOptionRow = false;
        const dynamicVirt: UseVirtualizerFn = (options) =>
            computed(() => ({
                getVirtualItems: () =>
                    renderOptionRow
                        ? [
                              {
                                  key: 0,
                                  index: 0,
                                  start: 0,
                                  end: 36,
                                  size: 36,
                              },
                          ]
                        : [],
                getTotalSize: () => options.value.count * 36,
                scrollToIndex: vi.fn(),
                measure: vi.fn(),
            }));

        registerVirtualizer(dynamicVirt);
        mockElementLayout(320, 240);

        const wrapper = track(
            mount(SelectField, {
                attachTo: document.body,
                props: {
                    field: makeField('select', makeOptions(80), {
                        props: { searchable: false },
                    }),
                    modelValue: null,
                    id: 'sel-virt-focus',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
            }),
        );

        await wrapper.get('button#sel-virt-focus').trigger('click');
        await flushMicrotasks();

        // Drain initial open RAFs while option 0 is not rendered yet; focusActiveOption should schedule a retry RAF.
        const initialIds = Array.from(queuedRafs.keys());
        for (const id of initialIds) {
            const cb = queuedRafs.get(id);
            queuedRafs.delete(id);
            cb?.(performance.now());
        }
        await flushMicrotasks();

        expect(queuedRafs.size).toBeGreaterThan(0);

        // Option 0 mounts before retry RAF fires; running the retry focuses it.
        renderOptionRow = true;
        wrapper.vm.$forceUpdate();
        const retryIds = Array.from(queuedRafs.keys());
        expect(retryIds.length).toBeGreaterThan(0);
        // Trigger a re-measure by updating active options via ArrowDown or mounting directly.
        const optEl = document.createElement('button');
        optEl.id = 'sel-virt-focus-listbox-opt-0';
        const listbox = document.body.querySelector('[role="listbox"]') as HTMLElement;
        listbox.appendChild(optEl);

        for (const id of retryIds) {
            const cb = queuedRafs.get(id);
            queuedRafs.delete(id);
            cb?.(performance.now());
        }
        expect(document.activeElement).toBe(optEl);

        // Trigger another missing-element retry on ArrowDown and verify unmount cancels pending RAF.
        optEl.remove();
        renderOptionRow = false;
        const listboxEvt = new KeyboardEvent('keydown', { key: 'ArrowDown', bubbles: true });
        listbox.dispatchEvent(listboxEvt);
        await flushMicrotasks();

        const pendingBeforeUnmount = queuedRafs.size;
        expect(pendingBeforeUnmount).toBeGreaterThan(0);
        wrapper.unmount();
        expect(cancelSpy).toHaveBeenCalled();
        expect(queuedRafs.size).toBe(0);
    });

    it('recovers MultiSelectField focus when virtualization activates while open and non-searchable', async () => {
        const queuedRafs = new Map<number, FrameRequestCallback>();
        let rafSeq = 1;
        vi.stubGlobal(
            'requestAnimationFrame',
            vi.fn((cb: FrameRequestCallback) => {
                const id = rafSeq++;
                queuedRafs.set(id, cb);
                return id;
            }),
        );
        const cancelSpy = vi.fn((id: number) => {
            queuedRafs.delete(id);
        });
        vi.stubGlobal('cancelAnimationFrame', cancelSpy);

        const fakeVirt = createFakeVirtualizer();
        registerVirtualizer(fakeVirt.fn);
        mockElementLayout(320, 240);

        const wrapper = track(
            mount(MultiSelectField, {
                attachTo: document.body,
                props: {
                    // Start at 50 options (non-virtualized)
                    field: makeField('multi-select', makeOptions(50), {
                        props: { searchable: false },
                    }),
                    modelValue: [],
                    id: 'multi-virt-focus',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
            }),
        );

        await wrapper.get('button#multi-virt-focus').trigger('click');
        await flushMicrotasks();

        // Drain initial open RAFs
        for (const id of Array.from(queuedRafs.keys())) {
            const cb = queuedRafs.get(id);
            queuedRafs.delete(id);
            cb?.(performance.now());
        }
        await flushMicrotasks();

        // Drop focus to body and cross the threshold (50 -> 80) so virtual.isVirtualized flips true
        (document.activeElement as HTMLElement | null)?.blur?.();
        expect(document.activeElement).toBe(document.body);

        await wrapper.setProps({
            field: makeField('multi-select', makeOptions(80), {
                props: { searchable: false },
            }),
        });
        await flushMicrotasks();

        // Drain any retry RAFs scheduled after virtualization activated
        for (const id of Array.from(queuedRafs.keys())) {
            const cb = queuedRafs.get(id);
            queuedRafs.delete(id);
            cb?.(performance.now());
        }
        await flushMicrotasks();

        const firstVirtualOpt = document.getElementById('multi-virt-focus-listbox-opt-0');
        expect(firstVirtualOpt).not.toBeNull();
        expect(document.activeElement).toBe(firstVirtualOpt);

        wrapper.unmount();
        expect(queuedRafs.size).toBe(0);
    });
});
