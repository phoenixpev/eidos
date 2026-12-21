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
});
