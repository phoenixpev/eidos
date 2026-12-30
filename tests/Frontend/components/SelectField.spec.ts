import { mount, type VueWrapper } from '@vue/test-utils';
import { h, nextTick } from 'vue';
import { afterEach, describe, expect, it, vi } from 'vitest';
import FormField from '@/components/core/FormField.vue';
import { FORM_MODAL_DEPTH_KEY } from '@/components/core/FormModal.vue';
import FormProvider from '@/components/core/FormProvider.vue';
import ComboboxField from '@/components/fields/ComboboxField.vue';
import SelectField from '@/components/fields/SelectField.vue';
import { EMPTY_SELECT_SENTINEL } from '@/registry/constants';
import type { CreateOptionFormConfig, FieldSchema, FormSchema } from '@/types';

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

function makeCreateOptionConfig(
    overrides: Partial<CreateOptionFormConfig> = {},
): CreateOptionFormConfig {
    return {
        formId: 'create-client-form',
        endpoint: '/_form-builder/create-client-form/schema',
        schemaToken: 'tok_schema_client',
        buttonLabel: '+ Create new',
        modalTitle: 'Create new Client',
        prefillField: 'name',
        modalSize: 'lg',
        modalMode: 'modal',
        ...overrides,
    };
}

function makeChildClientSchema(overrides: Partial<FormSchema> = {}): FormSchema {
    return {
        id: 'create-client-form',
        version: 1,
        contextToken: 'tok_child_form',
        errorBag: 'create-client-form',
        mode: 'modal',
        endpoint: { url: '/clients', method: 'POST' },
        ui: {
            theme: 'default',
            density: 'comfortable',
            columns: 12,
            gap: 4,
            labelPosition: 'top',
            showProgress: false,
            dirtyGuard: true,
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
        autosave: {
            enabled: false,
            driver: 'null',
            debounceMs: 1500,
            endpoint: null,
            ttlHours: 72,
            pendingRestore: null,
        },
        drafts: {
            enabled: false,
            activeDraftId: null,
            endpoint: null,
            availableDrafts: [],
        },
        initialValues: { name: '', notes: 'Default note' },
        readOnlyValues: {},
        deprecatedFields: {},
        schema: [
            {
                nodeType: 'field',
                component: 'text',
                name: 'name',
                path: 'name',
                label: 'Client Name',
                placeholder: null,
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
                required: true,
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
            },
        ],
        actions: {
            position: 'footer',
            align: 'end',
            items: [
                {
                    type: 'submit',
                    name: 'submit',
                    label: 'Create Client',
                    loadingLabel: 'Creating...',
                    variant: 'primary',
                    icon: null,
                    disabled: false,
                    conditions: { visible: null, disabled: null },
                    confirm: null,
                    url: null,
                    postSubmit: 'close_and_refresh_parent',
                    preserveFields: [],
                    reloadOnly: [],
                },
            ],
        },
        ...overrides,
    };
}

function makeParentOrderSchema(clientField: FieldSchema): FormSchema {
    return {
        id: 'order-form',
        version: 1,
        contextToken: 'tok_parent_form',
        errorBag: 'order-form',
        mode: 'single_page',
        endpoint: { url: '/orders', method: 'POST' },
        ui: {
            theme: 'default',
            density: 'comfortable',
            columns: 12,
            gap: 4,
            labelPosition: 'top',
            showProgress: false,
            dirtyGuard: true,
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
        autosave: {
            enabled: false,
            driver: 'null',
            debounceMs: 1500,
            endpoint: null,
            ttlHours: 72,
            pendingRestore: null,
        },
        drafts: {
            enabled: false,
            activeDraftId: null,
            endpoint: null,
            availableDrafts: [],
        },
        initialValues: { title: 'Initial Order', client_id: null },
        readOnlyValues: {},
        deprecatedFields: {},
        schema: [
            {
                nodeType: 'field',
                component: 'text',
                name: 'title',
                path: 'title',
                label: 'Order Title',
                placeholder: null,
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
                options: [],
                remote: null,
            },
            clientField,
        ],
        actions: {
            position: 'footer',
            align: 'end',
            items: [],
        },
    };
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

    it('renders visible outline focus classes without bare outline-none in native mode', () => {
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
                    id: 'fb-demo-native-focus',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
            }),
        );

        const select = wrapper.get('select#fb-demo-native-focus');
        const classes = select.classes();
        expect(classes).toContain('focus-visible:outline-solid');
        expect(classes).toContain('focus-visible:outline-2');
        expect(classes).toContain('focus-visible:outline-offset-2');
        expect(classes).toContain('focus-visible:outline-fb-ring');
        expect(classes).toContain('focus-visible:ring-0');
        expect(classes).not.toContain('focus-visible:outline-none');
        expect(classes).not.toContain('focus-visible:ring-2');
    });

    it('renders danger outline focus classes for invalid native select', () => {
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
                    id: 'fb-demo-native-invalid-focus',
                    errors: ['Required'],
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
            }),
        );

        const select = wrapper.get('select#fb-demo-native-invalid-focus');
        const classes = select.classes();
        expect(classes).toContain('focus-visible:outline-fb-danger');
        expect(classes).toContain('focus-visible:outline-solid');
        expect(classes).toContain('focus-visible:outline-2');
        expect(classes).toContain('focus-visible:outline-offset-2');
        expect(classes).toContain('focus-visible:ring-0');
        expect(classes).not.toContain('focus-visible:outline-fb-ring');
        expect(classes).not.toContain('focus-visible:outline-fb-warning');
        expect(classes).not.toContain('focus-visible:outline-none');
        expect(classes).not.toContain('focus-visible:ring-2');
    });

    it('renders warning outline focus classes for soft-warning native select and lets errors take precedence', async () => {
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
                    id: 'fb-demo-native-warning-focus',
                    errors: [],
                    warnings: ['Soft check'],
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
            }),
        );

        const select = wrapper.get('select#fb-demo-native-warning-focus');
        const warningClasses = select.classes();
        expect(warningClasses).toContain('focus-visible:outline-fb-warning');
        expect(warningClasses).toContain('focus-visible:outline-solid');
        expect(warningClasses).toContain('focus-visible:outline-2');
        expect(warningClasses).toContain('focus-visible:outline-offset-2');
        expect(warningClasses).toContain('focus-visible:ring-0');
        expect(warningClasses).not.toContain('focus-visible:outline-fb-ring');
        expect(warningClasses).not.toContain('focus-visible:outline-fb-danger');
        expect(warningClasses).not.toContain('focus-visible:outline-none');
        expect(warningClasses).not.toContain('focus-visible:ring-2');

        await wrapper.setProps({ errors: ['Required'] });
        const errorClasses = select.classes();
        expect(errorClasses).toContain('focus-visible:outline-fb-danger');
        expect(errorClasses).not.toContain('focus-visible:outline-fb-warning');
        expect(errorClasses).not.toContain('focus-visible:outline-fb-ring');
    });

    it('retains focus-visible:outline-none and ring-0 on inner native select inside addon chrome', () => {
        const wrapper = track(
            mount(SelectField, {
                props: {
                    field: makeSelectField({
                        prefix: '$',
                        props: { native: true },
                        options: [
                            { value: 1, label: 'One' },
                            { value: 2, label: 'Two' },
                        ],
                    }),
                    modelValue: null,
                    id: 'fb-demo-native-chrome-focus',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
            }),
        );

        const select = wrapper.get('select#fb-demo-native-chrome-focus');
        const classes = select.classes();
        expect(classes).toContain('focus-visible:outline-none');
        expect(classes).toContain('focus-visible:ring-0');
        expect(classes).not.toContain('focus-visible:outline-solid');
        expect(classes).not.toContain('focus-visible:outline-2');
        expect(classes).not.toContain('focus-visible:outline-offset-2');
        expect(classes).not.toContain('focus-visible:outline-fb-ring');
    });

    it('lets consumer field.inputClass override default native select outline focus class last in cn', () => {
        const wrapper = track(
            mount(SelectField, {
                props: {
                    field: makeSelectField({
                        inputClass: 'focus-visible:outline-fb-primary',
                        props: { native: true },
                        options: [
                            { value: 1, label: 'One' },
                            { value: 2, label: 'Two' },
                        ],
                    }),
                    modelValue: null,
                    id: 'fb-demo-native-custom-focus',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
            }),
        );

        const select = wrapper.get('select#fb-demo-native-custom-focus');
        const classes = select.classes();
        expect(classes).toContain('focus-visible:outline-fb-primary');
        expect(classes.at(-1)).toBe('focus-visible:outline-fb-primary');
        expect(classes).toContain('focus-visible:outline-solid');
        expect(classes).toContain('focus-visible:outline-2');
        expect(classes).toContain('focus-visible:outline-offset-2');
        expect(classes).toContain('focus-visible:ring-0');
        expect(classes).not.toContain('focus-visible:outline-fb-ring');
        expect(classes).not.toContain('focus-visible:outline-none');
        expect(classes).not.toContain('focus-visible:ring-2');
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
                const liveRegions = Array.from(document.body.querySelectorAll('[aria-live="polite"]'));
                expect(liveRegions.some((el) => el.textContent?.includes('Loading options...'))).toBe(true);
            },
            { timeout: 3000 },
        );

        const listbox = document.body.querySelector('[role="listbox"]') as HTMLElement;
        expect(listbox.querySelector('[aria-live="polite"]')).toBeNull();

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

    it('renders + Create new button strictly outside role="listbox" on static non-searchable SelectField', async () => {
        const wrapper = track(
            mount(SelectField, {
                attachTo: document.body,
                props: {
                    field: makeSelectField({
                        name: 'client_id',
                        path: 'client_id',
                        label: 'Client',
                        options: [{ value: 1, label: 'Existing Client' }],
                        props: { searchable: false, clearable: true },
                        createOptionForm: makeCreateOptionConfig(),
                    }),
                    modelValue: null,
                    id: 'fb-order-client',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
            }),
        );

        expect(wrapper.findComponent({ name: 'PopoverRoot' }).exists()).toBe(true);
        expect(wrapper.findComponent({ name: 'SelectRoot' }).exists()).toBe(false);

        await wrapper.get('#fb-order-client').trigger('click');

        await vi.waitFor(() => {
            expect(document.body.querySelector('[role="listbox"]')).not.toBeNull();
        });

        const listbox = document.body.querySelector('[role="listbox"]') as HTMLElement;
        const createBtn = document.body.querySelector(
            '[data-slot="create-option-button"]',
        ) as HTMLButtonElement | null;
        expect(createBtn).not.toBeNull();
        expect(createBtn?.textContent?.trim()).toBe('+ Create new');
        expect(createBtn?.classList.contains('fb-touch-target')).toBe(true);
        expect(createBtn?.querySelector('svg')).toBeNull();
        expect(listbox.contains(createBtn)).toBe(false);
    });

    it('prefills nested JSON FormModal from search query, injects and selects createdOption, emits option-created, and restores focus', async () => {
        const fetchMock = vi.fn<typeof fetch>().mockImplementation(async (input, init) => {
            const url = typeof input === 'string' ? input : input.toString();
            if (url === '/_form-builder/create-client-form/schema') {
                return new Response(JSON.stringify(makeChildClientSchema()), {
                    status: 200,
                    headers: { 'content-type': 'application/json' },
                });
            }
            if (url === '/clients') {
                expect(init?.method).toBe('POST');
                return new Response(
                    JSON.stringify({
                        status: 'ok',
                        formId: 'create-client-form',
                        postSubmit: 'close_and_refresh_parent',
                        initialValues: {},
                        contextToken: 'tok_child_rotated',
                        message: 'Client created.',
                        reloadOnly: [],
                        createdOption: { value: 42, label: 'Acme Corp' },
                    }),
                    { status: 200, headers: { 'content-type': 'application/json' } },
                );
            }
            throw new Error(`Unexpected fetch URL: ${url}`);
        });
        vi.stubGlobal('fetch', fetchMock);

        const clientField = makeSelectField({
            name: 'client_id',
            path: 'client_id',
            label: 'Client',
            options: [{ value: 1, label: 'Globex' }],
            props: { searchable: true, clearable: true },
            createOptionForm: makeCreateOptionConfig(),
        });

        const providerWrapper = track(
            mount(FormProvider, {
                attachTo: document.body,
                props: {
                    schema: makeParentOrderSchema(clientField),
                },
                slots: {
                    default: () => [
                        h(FormField, { name: 'title' }),
                        h(FormField, { name: 'client_id' }),
                    ],
                },
            }),
        );

        const trigger = providerWrapper.get('#fb-order-form-client_id');
        await trigger.trigger('click');
        await vi.waitFor(() => {
            expect(document.body.querySelector('input[role="combobox"]')).not.toBeNull();
        });

        const searchInput = document.body.querySelector(
            'input[role="combobox"]',
        ) as HTMLInputElement;
        searchInput.value = 'Acme Corp';
        searchInput.dispatchEvent(new Event('input', { bubbles: true }));
        await flush();

        const createBtn = document.body.querySelector(
            '[data-slot="create-option-button"]',
        ) as HTMLButtonElement;
        createBtn.click();

        await vi.waitFor(
            () => {
                expect(document.body.querySelector('[role="dialog"]')).not.toBeNull();
                expect(document.body.querySelector('input[name="name"]')).not.toBeNull();
            },
            { timeout: 3000 },
        );

        const schemaHeaders = new Headers(fetchMock.mock.calls[0]?.[1]?.headers);
        expect(schemaHeaders.get('X-Form-Context-Token')).toBe('tok_schema_client');

        const childNameInput = document.body.querySelector('input[name="name"]') as HTMLInputElement;
        expect(childNameInput.value).toBe('Acme Corp');

        const childForm = document.body.querySelector(
            'form[data-form-id="create-client-form"]',
        ) as HTMLFormElement;
        childForm.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));

        await vi.waitFor(
            () => {
                expect(document.body.querySelector('[role="dialog"]')).toBeNull();
            },
            { timeout: 3000 },
        );
        await flush();

        const submitCall = fetchMock.mock.calls.find(([url]) => String(url) === '/clients');
        expect(submitCall).toBeDefined();
        const submitHeaders = new Headers(submitCall?.[1]?.headers);
        expect(submitHeaders.get('Accept')).toBe('application/json');
        expect(submitHeaders.get('X-Inertia')).toBeNull();
        expect(submitHeaders.get('X-Form-Context-Token')).toBe('tok_child_form');
        expect(JSON.parse(String(submitCall?.[1]?.body))).toMatchObject({
            name: 'Acme Corp',
            notes: 'Default note',
            contextToken: 'tok_child_form',
        });

        expect(providerWrapper.vm.runtime.getValue('client_id')).toBe(42);
        expect(providerWrapper.vm.runtime.getValue('title')).toBe('Initial Order');
        expect(trigger.text()).toContain('Acme Corp');
        expect(providerWrapper.emitted('option-created')?.[0]).toEqual([
            {
                path: 'client_id',
                option: { value: 42, label: 'Acme Corp' },
            },
        ]);

        await vi.waitFor(() => {
            expect(document.activeElement).toBe(trigger.element);
        });

        // Re-opening shows the newly created option inside the listbox
        await trigger.trigger('click');
        await vi.waitFor(() => {
            const listbox = document.body.querySelector('[role="listbox"]');
            expect(listbox?.textContent).toContain('Acme Corp');
        });
    });

    it('keeps 422 validation errors strictly inside nested modal without touching parent values, errors, or dirty state', async () => {
        const fetchMock = vi.fn<typeof fetch>().mockImplementation(async (input) => {
            const url = typeof input === 'string' ? input : input.toString();
            if (url === '/_form-builder/create-client-form/schema') {
                return new Response(JSON.stringify(makeChildClientSchema()), {
                    status: 200,
                    headers: { 'content-type': 'application/json' },
                });
            }
            if (url === '/clients') {
                return new Response(
                    JSON.stringify({
                        message: 'Validation failed',
                        errors: { name: ['The client name is required.'] },
                    }),
                    { status: 422, headers: { 'content-type': 'application/json' } },
                );
            }
            throw new Error(`Unexpected fetch URL: ${url}`);
        });
        vi.stubGlobal('fetch', fetchMock);

        const clientField = makeSelectField({
            name: 'client_id',
            path: 'client_id',
            label: 'Client',
            options: [{ value: 1, label: 'Globex' }],
            props: { searchable: false, clearable: true },
            createOptionForm: makeCreateOptionConfig(),
        });

        const providerWrapper = track(
            mount(FormProvider, {
                attachTo: document.body,
                props: {
                    schema: makeParentOrderSchema(clientField),
                },
                slots: {
                    default: () => [
                        h(FormField, { name: 'title' }),
                        h(FormField, { name: 'client_id' }),
                    ],
                },
            }),
        );

        // Dirty parent form first
        const titleInput = providerWrapper.get('input[name="title"]');
        await titleInput.setValue('Edited Parent Order');
        await flush();

        await providerWrapper.get('#fb-order-form-client_id').trigger('click');
        await vi.waitFor(() => {
            expect(document.body.querySelector('[data-slot="create-option-button"]')).not.toBeNull();
        });
        (
            document.body.querySelector('[data-slot="create-option-button"]') as HTMLButtonElement
        ).click();

        await vi.waitFor(
            () => {
                expect(
                    document.body.querySelector('form[data-form-id="create-client-form"]'),
                ).not.toBeNull();
            },
            { timeout: 3000 },
        );

        const childForm = document.body.querySelector(
            'form[data-form-id="create-client-form"]',
        ) as HTMLFormElement;
        childForm.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));

        await vi.waitFor(
            () => {
                const dialog = document.body.querySelector('[role="dialog"]');
                expect(dialog).not.toBeNull();
                expect(dialog?.textContent).toContain('The client name is required.');
            },
            { timeout: 3000 },
        );

        expect(providerWrapper.vm.runtime.getValue('title')).toBe('Edited Parent Order');
        expect(providerWrapper.vm.runtime.getValue('client_id')).toBeNull();
        expect(providerWrapper.vm.runtime.isDirty.value).toBe(true);
        expect(providerWrapper.vm.runtime.errors.value).toEqual({});
        expect(providerWrapper.emitted('option-created')).toBeUndefined();
    });

    it('hides + Create new when modal nesting depth reaches 3 and keeps it visible at depth 2', async () => {
        const deepWrapper = track(
            mount(SelectField, {
                attachTo: document.body,
                global: {
                    provide: {
                        [FORM_MODAL_DEPTH_KEY as symbol]: 3,
                    },
                },
                props: {
                    field: makeSelectField({
                        options: [{ value: 1, label: 'One' }],
                        props: { searchable: true },
                        createOptionForm: makeCreateOptionConfig(),
                    }),
                    modelValue: null,
                    id: 'fb-depth-3',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
            }),
        );

        await deepWrapper.get('#fb-depth-3').trigger('click');
        await vi.waitFor(() => {
            expect(document.body.querySelector('[role="listbox"]')).not.toBeNull();
        });
        expect(document.body.querySelector('[data-slot="create-option-button"]')).toBeNull();
        deepWrapper.unmount();

        const allowedWrapper = track(
            mount(SelectField, {
                attachTo: document.body,
                global: {
                    provide: {
                        [FORM_MODAL_DEPTH_KEY as symbol]: 2,
                    },
                },
                props: {
                    field: makeSelectField({
                        options: [{ value: 1, label: 'One' }],
                        props: { searchable: true },
                        createOptionForm: makeCreateOptionConfig(),
                    }),
                    modelValue: null,
                    id: 'fb-depth-2',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
            }),
        );

        await allowedWrapper.get('#fb-depth-2').trigger('click');
        await vi.waitFor(() => {
            expect(document.body.querySelector('[role="listbox"]')).not.toBeNull();
        });
        expect(document.body.querySelector('[data-slot="create-option-button"]')).not.toBeNull();
        expect(
            (document.body.querySelector('[role="dialog"]') as HTMLElement | null)?.style.zIndex,
        ).toBe('58');
        expect(
            (
                document.body.querySelector(
                    '[data-reka-popper-content-wrapper]',
                ) as HTMLElement | null
            )?.style.zIndex,
        ).toBe('58');
    });

    it('hides + Create new when createOptionForm is null, disabled, or readonly (canEdit false)', async () => {
        const nullConfigWrapper = track(
            mount(SelectField, {
                attachTo: document.body,
                props: {
                    field: makeSelectField({
                        options: [{ value: 1, label: 'One' }],
                        props: { searchable: true },
                        createOptionForm: null,
                    }),
                    modelValue: null,
                    id: 'fb-no-create',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
            }),
        );
        await nullConfigWrapper.get('#fb-no-create').trigger('click');
        await vi.waitFor(() => {
            expect(document.body.querySelector('[role="listbox"]')).not.toBeNull();
        });
        expect(document.body.querySelector('[data-slot="create-option-button"]')).toBeNull();
        nullConfigWrapper.unmount();

        const disabledWrapper = track(
            mount(SelectField, {
                attachTo: document.body,
                props: {
                    field: makeSelectField({
                        options: [{ value: 1, label: 'One' }],
                        props: { searchable: false },
                        createOptionForm: makeCreateOptionConfig(),
                    }),
                    modelValue: null,
                    id: 'fb-disabled-create',
                    errors: [],
                    disabled: true,
                    readonly: false,
                    required: false,
                    loading: false,
                },
            }),
        );
        expect(disabledWrapper.findComponent({ name: 'SelectRoot' }).exists()).toBe(true);
        expect(disabledWrapper.find('[data-slot="create-option-button"]').exists()).toBe(false);
        disabledWrapper.unmount();

        const readonlyWrapper = track(
            mount(SelectField, {
                attachTo: document.body,
                props: {
                    field: makeSelectField({
                        options: [{ value: 1, label: 'One' }],
                        props: { searchable: false },
                        createOptionForm: makeCreateOptionConfig(),
                    }),
                    modelValue: null,
                    id: 'fb-readonly-create',
                    errors: [],
                    disabled: false,
                    readonly: true,
                    required: false,
                    loading: false,
                },
            }),
        );
        expect(readonlyWrapper.findComponent({ name: 'SelectRoot' }).exists()).toBe(true);
        expect(readonlyWrapper.find('[data-slot="create-option-button"]').exists()).toBe(false);
    });

    it('focuses + Create new when non-searchable SelectField opens with zero options (static and remote empty)', async () => {
        const staticWrapper = track(
            mount(SelectField, {
                attachTo: document.body,
                props: {
                    field: makeSelectField({
                        name: 'client_id',
                        path: 'client_id',
                        label: 'Client',
                        options: [],
                        props: { searchable: false, clearable: true },
                        createOptionForm: makeCreateOptionConfig(),
                    }),
                    modelValue: null,
                    id: 'fb-static-empty-create',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
            }),
        );

        await staticWrapper.get('#fb-static-empty-create').trigger('click');

        await vi.waitFor(
            () => {
                const listbox = document.body.querySelector('[role="listbox"]') as HTMLElement | null;
                const createBtn = document.body.querySelector(
                    '[data-slot="create-option-button"]',
                ) as HTMLButtonElement | null;
                expect(listbox).not.toBeNull();
                expect(createBtn).not.toBeNull();
                expect(listbox?.contains(createBtn)).toBe(false);
                expect(document.activeElement).toBe(createBtn);
            },
            { timeout: 3000 },
        );
        staticWrapper.unmount();

        const fetchMock = vi.fn<typeof fetch>().mockResolvedValue(
            new Response(
                JSON.stringify({
                    data: [],
                    meta: { current_page: 1, per_page: 20, has_more: false, total: 0 },
                }),
                { status: 200, headers: { 'content-type': 'application/json' } },
            ),
        );
        vi.stubGlobal('fetch', fetchMock);

        const remoteWrapper = track(
            mount(SelectField, {
                attachTo: document.body,
                props: {
                    field: makeSelectField({
                        name: 'client_id',
                        path: 'client_id',
                        label: 'Client',
                        options: [],
                        remote: {
                            endpoint: '/_form-builder/demo/fields/client_id/options',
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
                        createOptionForm: makeCreateOptionConfig(),
                    }),
                    modelValue: null,
                    id: 'fb-remote-empty-create',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
            }),
        );

        await remoteWrapper.get('#fb-remote-empty-create').trigger('click');

        await vi.waitFor(
            () => {
                expect(fetchMock).toHaveBeenCalledTimes(1);
                const createBtn = document.body.querySelector(
                    '[data-slot="create-option-button"]',
                ) as HTMLButtonElement | null;
                expect(createBtn).not.toBeNull();
                expect(document.activeElement).toBe(createBtn);
            },
            { timeout: 3000 },
        );
    });

    it('renders ComboboxField + Create new outside role="listbox" as a normal sibling in single and multiple modes with persistent polite live region', async () => {
        for (const multiple of [false, true]) {
            const id = multiple ? 'fb-combo-create-multi' : 'fb-combo-create-single';
            const wrapper = track(
                mount(ComboboxField, {
                    attachTo: document.body,
                    props: {
                        field: makeSelectField({
                            component: 'combobox',
                            name: 'client_id',
                            path: 'client_id',
                            label: 'Client',
                            options: [{ value: 1, label: 'Existing Client' }],
                            props: { multiple, clearable: true },
                            remote: null,
                            createOptionForm: makeCreateOptionConfig(),
                        }),
                        modelValue: multiple ? [] : null,
                        id,
                        errors: [],
                        disabled: false,
                        readonly: false,
                        required: false,
                        loading: false,
                    },
                }),
            );

            // Button and persistent polite live region exist before the popup opens.
            const createBtn = wrapper.get('button[data-slot="create-option-button"]');
            expect(createBtn.attributes('type')).toBe('button');
            expect(createBtn.attributes('tabindex')).toBeUndefined();
            expect(createBtn.text()).toContain('+ Create new');
            expect(wrapper.find('span.sr-only[aria-live="polite"]').exists()).toBe(true);
            expect(wrapper.find('p[aria-live]').exists()).toBe(false);
            expect(wrapper.get('.space-y-2').element.contains(createBtn.element)).toBe(true);

            // Open the listbox popup and verify the create button stays strictly outside role="listbox".
            await wrapper.get('button[aria-label="Toggle options"]').trigger('click');
            await vi.waitFor(() => {
                expect(document.body.querySelector('[role="listbox"]')).not.toBeNull();
            });

            const listbox = document.body.querySelector('[role="listbox"]') as HTMLElement;
            expect(listbox.contains(createBtn.element)).toBe(false);
            wrapper.unmount();
        }
    });
});
