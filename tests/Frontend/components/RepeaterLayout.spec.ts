import { mount, type VueWrapper } from '@vue/test-utils';
import { nextTick } from 'vue';
import { afterEach, describe, expect, it } from 'vitest';
import FormRenderer from '@/components/core/FormRenderer.vue';
import type { FormSchema } from '@/types';

function makeRepeaterSchema(
    initialItems: Array<Record<string, unknown>>,
    propsOverrides: Record<string, unknown> = {},
): FormSchema {
    return {
        id: 'invoice-form',
        version: 1,
        contextToken: 'tok_rep',
        errorBag: 'invoice-form',
        mode: 'single_page',
        endpoint: { url: '/invoices', method: 'POST' },
        ui: {
            theme: 'default',
            density: 'comfortable',
            columns: 12,
            gap: 4,
            labelPosition: 'top',
            showProgress: true,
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
        initialValues: {
            currency: 'USD',
            items: initialItems,
        },
        readOnlyValues: {},
        deprecatedFields: {},
        schema: [
            {
                nodeType: 'container',
                component: 'repeater',
                name: 'items',
                path: 'items',
                label: 'Line Items',
                description: null,
                icon: null,
                columnSpan: { default: 12 },
                columnStart: null,
                disabled: false,
                readonly: false,
                conditions: { visible: null, disabled: null, readonly: null },
                props: {
                    minItems: 1,
                    maxItems: 3,
                    cloneable: true,
                    reorderable: true,
                    addLabel: 'Add line item',
                    emptyMessage: 'No line items yet.',
                    itemLabel: 'title',
                    ...propsOverrides,
                },
                children: [
                    {
                        nodeType: 'field',
                        component: 'text',
                        name: 'title',
                        path: '$.title',
                        label: 'Title',
                        placeholder: null,
                        hint: null,
                        tooltip: null,
                        prefix: null,
                        suffix: null,
                        icon: null,
                        copyable: false,
                        columnSpan: { default: 6 },
                        columnStart: null,
                        labelPosition: null,
                        wrapperClass: null,
                        inputClass: null,
                        default: 'New Row',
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
                    {
                        nodeType: 'field',
                        component: 'text',
                        name: 'usd_note',
                        path: '$.usd_note',
                        label: 'USD Note',
                        placeholder: null,
                        hint: null,
                        tooltip: null,
                        prefix: null,
                        suffix: null,
                        icon: null,
                        copyable: false,
                        columnSpan: { default: 6 },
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
                            visible: {
                                and: [
                                    { op: 'is_true', field: '$.has_note' },
                                    { op: 'equals', field: '../currency', value: 'USD' },
                                ],
                            },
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
            },
        ],
        actions: { position: 'footer', align: 'end', items: [] },
    };
}

async function flush(): Promise<void> {
    await Promise.resolve();
    await nextTick();
    await Promise.resolve();
}

describe('RepeaterLayout', () => {
    const wrappers: VueWrapper[] = [];

    function track<T extends VueWrapper>(wrapper: T): T {
        wrappers.push(wrapper);
        return wrapper;
    }

    afterEach(() => {
        wrappers.splice(0).forEach((w) => w.unmount());
        document.body.innerHTML = '';
    });

    it('renders empty state with primary add button when row list is empty and focuses new row input on add', async () => {
        const wrapper = track(
            mount(FormRenderer, {
                attachTo: document.body,
                props: { schema: makeRepeaterSchema([], { minItems: 0 }) },
            }),
        );
        await flush();

        expect(wrapper.text()).toContain('No line items yet.');
        const addBtn = wrapper.findAll('button').find((b) => b.text().includes('Add line item'));
        expect(addBtn).toBeDefined();

        await addBtn!.trigger('click');
        await flush();
        await nextTick();

        expect(wrapper.findAll('[data-slot="repeater-item"]')).toHaveLength(1);
        const firstInput = wrapper.get('[data-repeater-index="0"] input[name="items.0.title"]');
        expect(document.activeElement).toBe(firstInput.element);
    });

    it('supports add, clone, reorder, and remove while enforcing minItems and maxItems bounds', async () => {
        const wrapper = track(
            mount(FormRenderer, {
                props: {
                    schema: makeRepeaterSchema(
                        [
                            { title: 'Alpha', has_note: true, usd_note: 'First' },
                            { title: 'Beta', has_note: false, usd_note: '' },
                        ],
                        { minItems: 1, maxItems: 3 },
                    ),
                },
            }),
        );
        await flush();

        expect(wrapper.findAll('[data-slot="repeater-item"]')).toHaveLength(2);

        // Clone item 1 -> 3 items total (reaches maxItems)
        await wrapper.get('button[aria-label="Duplicate item 1"]').trigger('click');
        await flush();
        let items = wrapper.findAll('[data-slot="repeater-item"]');
        expect(items).toHaveLength(3);
        expect(items.map((i) => i.text())).toEqual(
            expect.arrayContaining([expect.stringContaining('Alpha'), expect.stringContaining('Beta')]),
        );

        // At maxItems, Add and Duplicate buttons are disabled
        const addBtn = wrapper.findAll('button').find((b) => b.text().includes('Add line item'));
        expect(addBtn?.attributes('disabled')).toBeDefined();
        expect(
            wrapper.get('button[aria-label="Duplicate item 1"]').attributes('disabled'),
        ).toBeDefined();

        // Reorder: move item 3 (Beta) up to index 1
        await wrapper.get('button[aria-label="Move item 3 up"]').trigger('click');
        await flush();
        const runtime = wrapper.vm.runtime;
        expect((runtime.getValue('items') as Array<{ title: string }>).map((r) => r.title)).toEqual([
            'Alpha',
            'Beta',
            'Alpha',
        ]);

        // Remove down to minItems (1) and verify remove becomes disabled
        await wrapper.get('button[aria-label="Remove item 3"]').trigger('click');
        await flush();
        await wrapper.get('button[aria-label="Remove item 2"]').trigger('click');
        await flush();

        expect(wrapper.findAll('[data-slot="repeater-item"]')).toHaveLength(1);
        expect(
            wrapper.get('button[aria-label="Remove item 1"]').attributes('disabled'),
        ).toBeDefined();
    });

    it('scopes relative $. and ../ conditions independently per row', async () => {
        const wrapper = track(
            mount(FormRenderer, {
                props: {
                    schema: makeRepeaterSchema([
                        { title: 'Row 0', has_note: true, usd_note: 'Keep USD' },
                        { title: 'Row 1', has_note: false, usd_note: 'Hidden' },
                    ]),
                },
            }),
        );
        await flush();

        // Row 0 has_note=true AND ../currency==='USD' -> visible
        expect(wrapper.find('[data-form-field="items.0.usd_note"]').exists()).toBe(true);
        // Row 1 has_note=false -> hidden
        expect(wrapper.find('[data-form-field="items.1.usd_note"]').exists()).toBe(false);

        // Changing parent currency away from USD hides Row 0's usd_note via ../currency
        wrapper.vm.runtime.setValue('currency', 'EUR');
        await flush();
        expect(wrapper.find('[data-form-field="items.0.usd_note"]').exists()).toBe(false);
    });

    it('displays composite container error strip when repeater path has errors', async () => {
        const wrapper = track(
            mount(FormRenderer, {
                props: {
                    schema: makeRepeaterSchema([{ title: 'Only item', has_note: false }]),
                },
            }),
        );
        await flush();

        wrapper.vm.runtime.setErrors({ items: ['At least two items are required.'] });
        await flush();

        const strip = wrapper.get('[data-slot="repeater"] [role="alert"]');
        expect(strip.text()).toContain('At least two items are required.');
        expect(wrapper.get('[data-slot="repeater"]').attributes('data-invalid')).toBe('true');
    });
});
