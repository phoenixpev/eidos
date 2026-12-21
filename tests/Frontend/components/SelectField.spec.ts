import { mount, type VueWrapper } from '@vue/test-utils';
import { nextTick } from 'vue';
import { afterEach, describe, expect, it, vi } from 'vitest';
import SelectField from '@/components/fields/SelectField.vue';
import { EMPTY_SELECT_SENTINEL } from '@/registry/constants';
import type { FieldSchema } from '@/types';

function makeSelectField(overrides: Partial<FieldSchema> = {}): FieldSchema {
    return {
        nodeType: 'field',
        component: 'select',
        name: 'country',
        path: 'country',
        label: 'Country',
        placeholder: 'Choose a country',
        hint: 'Used for tax calculation',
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
        props: { clearable: true },
        options: [
            { value: '', label: 'None' },
            { value: 'US', label: 'United States' },
            { value: 'GB', label: 'United Kingdom' },
        ],
        remote: null,
        ...overrides,
    };
}

async function flush(): Promise<void> {
    await Promise.resolve();
    await nextTick();
    await Promise.resolve();
    await nextTick();
}

describe('SelectField', () => {
    const wrappers: VueWrapper[] = [];

    function track<T extends VueWrapper>(wrapper: T): T {
        wrappers.push(wrapper);
        return wrapper;
    }

    afterEach(() => {
        wrappers.splice(0).forEach((w) => w.unmount());
        document.body.innerHTML = '';
        vi.unstubAllGlobals();
    });

    it('never leaks EMPTY_SELECT_SENTINEL when selecting explicit empty option or clearing', async () => {
        const wrapper = track(
            mount(SelectField, {
                attachTo: document.body,
                props: {
                    field: makeSelectField(),
                    modelValue: 'US',
                    id: 'fb-demo-country',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
            }),
        );

        // Clearing via clear button emits null (never sentinel)
        const clearBtn = wrapper.get('button[aria-label="Clear selection"]');
        await clearBtn.trigger('click');
        await flush();

        expect(wrapper.emitted('update:modelValue')?.[0]).toEqual([null]);

        // Selecting an option whose value is '' maps internal sentinel back to '' (never __eidos_empty__)
        const selectRoot = wrapper.findComponent({ name: 'SelectRoot' });
        expect(selectRoot.exists()).toBe(true);
        selectRoot.vm.$emit('update:modelValue', EMPTY_SELECT_SENTINEL);
        await flush();

        const emitted = wrapper.emitted('update:modelValue') ?? [];
        expect(emitted[1]).toEqual(['']);
        expect(JSON.stringify(emitted)).not.toContain(EMPTY_SELECT_SENTINEL);
    });

    it('maps EMPTY_SELECT_SENTINEL to null when no explicit empty option exists', async () => {
        const wrapper = track(
            mount(SelectField, {
                attachTo: document.body,
                props: {
                    field: makeSelectField({
                        options: [
                            { value: 'US', label: 'United States' },
                            { value: 'CA', label: 'Canada' },
                        ],
                    }),
                    modelValue: 'US',
                    id: 'fb-demo-country',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
            }),
        );

        const selectRoot = wrapper.findComponent({ name: 'SelectRoot' });
        selectRoot.vm.$emit('update:modelValue', EMPTY_SELECT_SENTINEL);
        await flush();

        expect(wrapper.emitted('update:modelValue')?.[0]).toEqual([null]);
        expect(JSON.stringify(wrapper.emitted('update:modelValue'))).not.toContain(
            EMPTY_SELECT_SENTINEL,
        );
    });

    it('renders accessible aria-invalid, aria-describedby, and aria-required attributes', () => {
        const wrapper = track(
            mount(SelectField, {
                attachTo: document.body,
                props: {
                    field: makeSelectField({ hint: 'Select billing country' }),
                    modelValue: null,
                    id: 'fb-order-country',
                    errors: ['Country is required.'],
                    disabled: false,
                    readonly: false,
                    required: true,
                    loading: false,
                },
            }),
        );

        const trigger = wrapper.get('#fb-order-country');
        expect(trigger.attributes('aria-invalid')).toBe('true');
        expect(trigger.attributes('aria-required')).toBe('true');
        expect(trigger.attributes('aria-describedby')).toBe(
            'fb-order-country-hint fb-order-country-error',
        );
        expect(wrapper.get('#fb-order-country-error').text()).toContain('Country is required.');
        expect(wrapper.get('#fb-order-country-hint').text()).toContain('Select billing country');
    });

    it('loads static options in native mode and emits typed values without sentinel', async () => {
        const wrapper = track(
            mount(SelectField, {
                props: {
                    field: makeSelectField({
                        props: { native: true },
                        options: [
                            { value: 1, label: 'One' },
                            { value: 2, label: 'Two' },
                        ],
                    }),
                    modelValue: null,
                    id: 'fb-demo-native',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: true,
                    loading: false,
                },
            }),
        );

        const select = wrapper.get('select#fb-demo-native');
        expect(select.attributes('aria-required')).toBe('true');
        await select.setValue('2');
        expect(wrapper.emitted('update:modelValue')?.[0]).toEqual([2]);
    });

    it('fetches remote options on open and keeps sentinel out of emitted values and DOM values', async () => {
        const fetchMock = vi.fn<typeof fetch>().mockResolvedValue(
            new Response(
                JSON.stringify({
                    data: [
                        { value: 'de', label: 'Germany' },
                        { value: 'fr', label: 'France' },
                    ],
                    meta: { current_page: 1, per_page: 20, has_more: false, total: 2 },
                }),
                { status: 200, headers: { 'content-type': 'application/json' } },
            ),
        );
        vi.stubGlobal('fetch', fetchMock);

        const wrapper = track(
            mount(SelectField, {
                attachTo: document.body,
                props: {
                    field: makeSelectField({
                        options: [],
                        remote: {
                            endpoint: '/_form-builder/demo/fields/country/options',
                            dependsOn: [],
                            dependencyBehavior: 'clear_and_refetch',
                            searchable: true,
                            minChars: 0,
                            debounceMs: 0,
                            paginated: false,
                            perPage: 20,
                            optionTemplate: 'simple',
                            waitingPlaceholder: null,
                            hydratedSelected: [{ value: 'gb', label: 'United Kingdom' }],
                        },
                    }),
                    modelValue: 'gb',
                    id: 'fb-demo-remote-country',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
            }),
        );

        // Open searchable PopoverRoot via trigger button click
        const trigger = wrapper.get('#fb-demo-remote-country');
        expect(trigger.attributes('role')).toBeUndefined();
        await trigger.trigger('click');

        await vi.waitFor(
            () => {
                expect(document.body.querySelector('[role="listbox"]')).not.toBeNull();
                expect(document.body.textContent).toContain('Germany');
            },
            { timeout: 3000 },
        );

        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(document.body.textContent).toContain('Germany');
        expect(document.body.textContent).toContain('France');
        expect(document.body.textContent).toContain('United Kingdom');

        const listbox = document.body.querySelector('[role="listbox"]');
        expect(listbox).not.toBeNull();
        const searchInput = document.body.querySelector('input[role="combobox"]');
        expect(searchInput).not.toBeNull();
        expect(listbox?.contains(searchInput)).toBe(false);

        const options = Array.from(
            document.body.querySelectorAll<HTMLButtonElement>('[role="option"]'),
        );
        expect(options.every((opt) => opt.getAttribute('tabindex') === '-1')).toBe(true);

        const germanyOption = options.find((btn) => btn.textContent?.includes('Germany'));
        expect(germanyOption).toBeDefined();
        germanyOption!.click();
        await flush();
        expect(wrapper.emitted('update:modelValue')?.[0]).toEqual(['de']);
    });

    it('mounts SelectRoot with zero RemoteOptionsFooter inside SelectContent for static non-searchable selects', async () => {
        const wrapper = track(
            mount(SelectField, {
                attachTo: document.body,
                props: {
                    field: makeSelectField({
                        options: [
                            { value: 'US', label: 'United States' },
                            { value: 'GB', label: 'United Kingdom' },
                        ],
                        remote: null,
                    }),
                    modelValue: 'US',
                    id: 'fb-static-select',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
            }),
        );

        expect(wrapper.findComponent({ name: 'SelectRoot' }).exists()).toBe(true);
        expect(wrapper.findComponent({ name: 'PopoverRoot' }).exists()).toBe(false);
        expect(wrapper.findComponent({ name: 'RemoteOptionsFooter' }).exists()).toBe(false);

        const clearBtn = wrapper.get('button[aria-label="Clear selection"]');
        expect(clearBtn.classes()).toContain('fb-touch-target');
        expect(clearBtn.classes()).not.toContain('size-6');
    });

    it('routes non-searchable remote SelectField through PopoverRoot with roving tabindex, external footer, and Tab-reachable Load more', async () => {
        let callCount = 0;
        const fetchMock = vi.fn<typeof fetch>().mockImplementation(async () => {
            callCount += 1;
            if (callCount === 1) {
                return new Response(
                    JSON.stringify({
                        data: [
                            { value: 'us', label: 'United States' },
                            { value: 'xx', label: 'Disabled Option', disabled: true },
                            { value: 'ca', label: 'Canada' },
                        ],
                        meta: { current_page: 1, per_page: 2, has_more: true, total: 5 },
                    }),
                    { status: 200, headers: { 'content-type': 'application/json' } },
                );
            }
            return new Response(
                JSON.stringify({
                    data: [
                        { value: 'de', label: 'Germany' },
                        { value: 'fr', label: 'France' },
                    ],
                    meta: { current_page: 2, per_page: 2, has_more: false, total: 5 },
                }),
                { status: 200, headers: { 'content-type': 'application/json' } },
            );
        });
        vi.stubGlobal('fetch', fetchMock);

        const wrapper = track(
            mount(SelectField, {
                attachTo: document.body,
                props: {
                    field: makeSelectField({
                        options: [],
                        required: true,
                        remote: {
                            endpoint: '/_form-builder/demo/fields/country/options',
                            dependsOn: [],
                            dependencyBehavior: 'clear_and_refetch',
                            searchable: false,
                            minChars: 0,
                            debounceMs: 0,
                            paginated: true,
                            perPage: 2,
                            optionTemplate: 'simple',
                            waitingPlaceholder: null,
                            hydratedSelected: [],
                        },
                    }),
                    modelValue: null,
                    id: 'fb-remote-non-searchable',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: true,
                    loading: false,
                },
            }),
        );

        expect(wrapper.findComponent({ name: 'PopoverRoot' }).exists()).toBe(true);
        expect(wrapper.findComponent({ name: 'SelectRoot' }).exists()).toBe(false);

        const trigger = wrapper.get('button#fb-remote-non-searchable');
        expect(trigger.attributes('role')).toBe('combobox');
        expect(trigger.attributes('aria-haspopup')).toBe('listbox');
        expect(trigger.attributes('aria-required')).toBe('true');

        await trigger.trigger('click');

        await vi.waitFor(
            () => {
                expect(document.body.querySelector('[role="listbox"]')).not.toBeNull();
                expect(document.body.querySelectorAll('[role="option"]')).toHaveLength(3);
            },
            { timeout: 3000 },
        );

        expect(document.body.querySelectorAll('[role="combobox"]')).toHaveLength(1);
        expect(trigger.attributes('aria-expanded')).toBe('true');
        const listbox = document.body.querySelector('[role="listbox"]') as HTMLElement;
        expect(trigger.attributes('aria-controls')).toBe(listbox.id);

        const loadMoreBtn = Array.from(document.body.querySelectorAll('button')).find((btn) =>
            btn.textContent?.includes('Load more'),
        );
        expect(loadMoreBtn).toBeDefined();
        expect(listbox.contains(loadMoreBtn!)).toBe(false);
        const liveRegion = document.body.querySelector('[aria-live="polite"]');
        expect(liveRegion).not.toBeNull();
        expect(listbox.contains(liveRegion!)).toBe(false);

        // Initial roving tabindex puts 0 on first enabled option and -1 on siblings
        const options = Array.from(listbox.querySelectorAll<HTMLButtonElement>('[role="option"]'));
        await vi.waitFor(() => {
            expect(document.activeElement).toBe(options[0]);
        });
        expect(options.map((o) => o.getAttribute('tabindex'))).toEqual(['0', '-1', '-1']);

        // ArrowDown skips disabled option and moves roving focus to Canada
        options[0]!.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowDown', bubbles: true, cancelable: true }));
        await flush();
        expect(document.activeElement).toBe(options[2]);
        expect(options.map((o) => o.getAttribute('tabindex'))).toEqual(['-1', '-1', '0']);

        // Home moves back to first enabled option; End moves to last enabled option
        options[2]!.dispatchEvent(new KeyboardEvent('keydown', { key: 'Home', bubbles: true, cancelable: true }));
        await flush();
        expect(document.activeElement).toBe(options[0]);
        options[0]!.dispatchEvent(new KeyboardEvent('keydown', { key: 'End', bubbles: true, cancelable: true }));
        await flush();
        expect(document.activeElement).toBe(options[2]);

        // ArrowUp wraps back across disabled option to United States
        options[2]!.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowUp', bubbles: true, cancelable: true }));
        await flush();
        expect(document.activeElement).toBe(options[0]);

        // Tab is NOT prevented inside listbox (exits straight to Load more)
        const tabEvent = new KeyboardEvent('keydown', { key: 'Tab', bubbles: true, cancelable: true });
        options[0]!.dispatchEvent(tabEvent);
        expect(tabEvent.defaultPrevented).toBe(false);

        // Focus Load more and click on last page (hasMore: true -> false)
        loadMoreBtn!.focus();
        loadMoreBtn!.click();

        await vi.waitFor(
            () => {
                expect(listbox.querySelectorAll('[role="option"]')).toHaveLength(5);
                const stillHasLoadMore = Array.from(document.body.querySelectorAll('button')).some(
                    (btn) => btn.textContent?.includes('Load more'),
                );
                expect(stillHasLoadMore).toBe(false);
            },
            { timeout: 3000 },
        );

        const updatedOptions = Array.from(
            listbox.querySelectorAll<HTMLButtonElement>('[role="option"]'),
        );
        // Focus restores to first newly appended option (Germany), not document.body
        await vi.waitFor(() => {
            expect(document.activeElement).toBe(updatedOptions[3]);
        });
        expect(updatedOptions[3]?.textContent).toContain('Germany');

        // Enter selects active option, emits value, closes popover, and restores trigger focus
        updatedOptions[3]!.dispatchEvent(
            new KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true }),
        );
        await wrapper.setProps({ modelValue: 'de' });
        await flush();
        expect(wrapper.emitted('update:modelValue')?.[0]).toEqual(['de']);
        expect(trigger.attributes('aria-expanded')).toBe('false');
        expect(document.activeElement).toBe(trigger.element);

        // Re-open and test Space selection + Escape close
        await trigger.trigger('click');
        await vi.waitFor(() => {
            expect(document.body.querySelector('[role="listbox"]')).not.toBeNull();
        });
        const reopenedListbox = document.body.querySelector('[role="listbox"]') as HTMLElement;
        const reopenedOptions = Array.from(
            reopenedListbox.querySelectorAll<HTMLButtonElement>('[role="option"]'),
        );
        // Pinned selected option (Germany) moves to index 0 and receives initial focus
        await vi.waitFor(() => {
            expect(document.activeElement).toBe(reopenedOptions[0]);
        });
        expect(reopenedOptions[0]?.textContent).toContain('Germany');
        expect(reopenedOptions[0]?.getAttribute('aria-selected')).toBe('true');

        reopenedOptions[0]!.dispatchEvent(
            new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }),
        );
        await vi.waitFor(() => {
            expect(trigger.attributes('aria-expanded')).toBe('false');
        });
        expect(document.activeElement).toBe(trigger.element);

        // Re-open and select Canada via ArrowDown (skipping disabled option) + Space
        await trigger.trigger('click');
        await vi.waitFor(() => {
            expect(document.body.querySelector('[role="listbox"]')).not.toBeNull();
        });
        const spaceListbox = document.body.querySelector('[role="listbox"]') as HTMLElement;
        const spaceOptions = Array.from(
            spaceListbox.querySelectorAll<HTMLButtonElement>('[role="option"]'),
        );
        await vi.waitFor(() => {
            expect(document.activeElement).toBe(spaceOptions[0]);
        });
        spaceOptions[0]!.dispatchEvent(
            new KeyboardEvent('keydown', { key: 'ArrowDown', bubbles: true, cancelable: true }),
        );
        await flush();
        expect(document.activeElement).toBe(spaceOptions[1]);
        spaceOptions[1]!.dispatchEvent(
            new KeyboardEvent('keydown', { key: 'ArrowDown', bubbles: true, cancelable: true }),
        );
        await flush();
        expect(document.activeElement).toBe(spaceOptions[3]);
        expect(spaceOptions[3]?.textContent).toContain('Canada');
        spaceOptions[3]!.dispatchEvent(
            new KeyboardEvent('keydown', { key: ' ', bubbles: true, cancelable: true }),
        );
        await flush();
        expect(wrapper.emitted('update:modelValue')?.[1]).toEqual(['ca']);
        expect(trigger.attributes('aria-expanded')).toBe('false');
    });

    it('focuses Retry button outside listbox when non-searchable remote SelectField fails with 0 options', async () => {
        let shouldFail = true;
        const fetchMock = vi.fn<typeof fetch>().mockImplementation(async () => {
            if (shouldFail) {
                shouldFail = false;
                return new Response(
                    JSON.stringify({ message: 'Network unavailable.' }),
                    { status: 500, headers: { 'content-type': 'application/json' } },
                );
            }
            return new Response(
                JSON.stringify({
                    data: [{ value: 'jp', label: 'Japan' }],
                    meta: { current_page: 1, per_page: 20, has_more: false, total: 1 },
                }),
                { status: 200, headers: { 'content-type': 'application/json' } },
            );
        });
        vi.stubGlobal('fetch', fetchMock);

        const wrapper = track(
            mount(SelectField, {
                attachTo: document.body,
                props: {
                    field: makeSelectField({
                        options: [],
                        remote: {
                            endpoint: '/_form-builder/demo/fields/country/options',
                            dependsOn: [],
                            dependencyBehavior: 'clear_and_refetch',
                            searchable: false,
                            minChars: 0,
                            debounceMs: 0,
                            paginated: false,
                            perPage: 20,
                            optionTemplate: 'simple',
                            waitingPlaceholder: null,
                            hydratedSelected: [],
                        },
                    }),
                    modelValue: null,
                    id: 'fb-remote-error',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
            }),
        );

        const trigger = wrapper.get('button#fb-remote-error');
        await trigger.trigger('click');

        await vi.waitFor(
            () => {
                expect(document.body.querySelector('[role="alert"]')).not.toBeNull();
            },
            { timeout: 3000 },
        );

        const listbox = document.body.querySelector('[role="listbox"]') as HTMLElement;
        expect(listbox.querySelectorAll('[role="option"]')).toHaveLength(0);
        const alertEl = document.body.querySelector('[role="alert"]') as HTMLElement;
        expect(listbox.contains(alertEl)).toBe(false);
        const retryBtn = alertEl.querySelector('button') as HTMLButtonElement;
        expect(retryBtn).not.toBeNull();
        expect(listbox.contains(retryBtn)).toBe(false);
        await vi.waitFor(() => {
            expect(document.activeElement).toBe(retryBtn);
        });

        // Clicking Retry recovers and focuses the loaded option
        retryBtn.click();
        await vi.waitFor(
            () => {
                expect(listbox.querySelectorAll('[role="option"]')).toHaveLength(1);
            },
            { timeout: 3000 },
        );
        const loadedOption = listbox.querySelector<HTMLButtonElement>('[role="option"]');
        await vi.waitFor(() => {
            expect(document.activeElement).toBe(loadedOption);
        });
    });

    it('announces loading state politely and moves focus to first loaded option for non-searchable remote SelectField', async () => {
        let resolveFetch!: (response: Response) => void;
        const fetchMock = vi.fn<typeof fetch>().mockImplementation(
            () =>
                new Promise<Response>((resolve) => {
                    resolveFetch = resolve;
                }),
        );
        vi.stubGlobal('fetch', fetchMock);

        const wrapper = track(
            mount(SelectField, {
                attachTo: document.body,
                props: {
                    field: makeSelectField({
                        options: [],
                        remote: {
                            endpoint: '/_form-builder/demo/fields/country/options',
                            dependsOn: [],
                            dependencyBehavior: 'clear_and_refetch',
                            searchable: false,
                            minChars: 0,
                            debounceMs: 0,
                            paginated: false,
                            perPage: 20,
                            optionTemplate: 'simple',
                            waitingPlaceholder: null,
                            hydratedSelected: [],
                        },
                    }),
                    modelValue: null,
                    id: 'fb-remote-loading',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
            }),
        );

        const trigger = wrapper.get('button#fb-remote-loading');
        await trigger.trigger('click');

        await vi.waitFor(
            () => {
                const live = document.body.querySelector('[aria-live="polite"]');
                expect(live?.textContent).toContain('Loading options...');
            },
            { timeout: 3000 },
        );

        const listbox = document.body.querySelector('[role="listbox"]') as HTMLElement;
        expect(listbox.contains(document.body.querySelector('[aria-live="polite"]'))).toBe(false);

        resolveFetch(
            new Response(
                JSON.stringify({
                    data: [{ value: 'nl', label: 'Netherlands' }],
                    meta: { current_page: 1, per_page: 20, has_more: false, total: 1 },
                }),
                { status: 200, headers: { 'content-type': 'application/json' } },
            ),
        );

        await vi.waitFor(
            () => {
                expect(listbox.querySelectorAll('[role="option"]')).toHaveLength(1);
                expect(document.activeElement).toBe(listbox.querySelector('[role="option"]'));
            },
            { timeout: 3000 },
        );
    });
});
