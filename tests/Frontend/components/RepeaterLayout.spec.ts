import { mount, type VueWrapper } from '@vue/test-utils';
import { nextTick } from 'vue';
import { afterEach, describe, expect, it, vi } from 'vitest';
import FormRenderer from '@/components/core/FormRenderer.vue';
import type { FormSchema } from '@/types';

function makeRepeaterSchema(
    initialItems: Array<Record<string, unknown>>,
    propsOverrides: Record<string, unknown> = {},
    component: 'repeater' | 'table_repeater' = 'repeater',
    historyEnabled = false,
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
            history: { enabled: historyEnabled, maxEntries: 50, debounceMs: 300 },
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
                component,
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

    it.each(['repeater', 'table_repeater'] as const)(
        'imports CSV file rows in %s, caps at maxItems, announces status politely, and records one undoable history step',
        async (component) => {
            const wrapper = track(
                mount(FormRenderer, {
                    props: {
                        schema: makeRepeaterSchema(
                            [{ title: 'Existing Row', usd_note: '' }],
                            { csvImportable: true, maxItems: 3 },
                            component,
                            true,
                        ),
                    },
                }),
            );
            await flush();

            const importBtn = wrapper.find('[data-repeater-action="import-csv"]');
            expect(importBtn.exists()).toBe(true);

            const csvText = 'title,usd_note\nRow A,=SUM(1+1)\nRow B,Note B\nRow C,Skipped\n';
            const csvFile = {
                name: 'rows.csv',
                size: csvText.length,
                type: 'text/csv',
                text: vi.fn(async () => csvText),
            };

            const fileInput = wrapper.get<HTMLInputElement>('[data-repeater-csv-input]');
            Object.defineProperty(fileInput.element, 'files', {
                configurable: true,
                value: [csvFile],
            });
            await fileInput.trigger('change');
            await flush();
            await flush();

            const runtime = wrapper.vm.runtime;
            const rows = runtime.getValue('items') as Array<Record<string, unknown>>;
            expect(rows).toHaveLength(3);
            expect(rows[1]).toMatchObject({ title: 'Row A', usd_note: 'SUM(1+1)' });
            expect(rows[2]).toMatchObject({ title: 'Row B', usd_note: 'Note B' });

            const status = wrapper.get('[data-repeater-csv-status]');
            expect(status.attributes('role')).toBe('status');
            expect(status.attributes('aria-live')).toBe('polite');
            expect(status.text()).toContain('Imported 2 rows.');
            expect(status.text()).toContain('1 row was skipped due to the row limit.');
            expect(status.text()).toContain('Sanitized 1 potential formula cell.');

            // Entire CSV import reverts in one atomic undo step
            expect(runtime.history.undo()).toBe(true);
            await flush();
            expect(runtime.getValue('items')).toEqual([{ title: 'Existing Row', usd_note: '' }]);
        },
    );

    it.each(['repeater', 'table_repeater'] as const)(
        'handles multi-cell TSV paste while ignoring single-cell paste in %s',
        async (component) => {
            const wrapper = track(
                mount(FormRenderer, {
                    props: {
                        schema: makeRepeaterSchema(
                            [{ title: 'Row 0', usd_note: '' }],
                            { csvImportable: true, maxItems: 5, csvMaxRows: 2 },
                            component,
                        ),
                    },
                }),
            );
            await flush();

            const input = wrapper.get('[data-repeater-index="0"] input[name="items.0.title"]');

            // Single-cell plain paste (no \t or \n) must NOT be intercepted
            const singleEvent = new Event('paste', { bubbles: true, cancelable: true });
            Object.defineProperty(singleEvent, 'clipboardData', {
                value: { getData: () => 'Acme Corp, Inc.' },
            });
            input.element.dispatchEvent(singleEvent);
            await flush();
            expect(singleEvent.defaultPrevented).toBe(false);
            expect(wrapper.vm.runtime.getValue('items')).toHaveLength(1);

            // Multi-cell TSV paste IS intercepted and appended (capped by csvMaxRows: 2)
            const multiEvent = new Event('paste', { bubbles: true, cancelable: true });
            Object.defineProperty(multiEvent, 'clipboardData', {
                value: { getData: () => 'Alpha\tNote 1\nBeta\tNote 2\nGamma\tSkipped' },
            });
            input.element.dispatchEvent(multiEvent);
            await flush();
            expect(multiEvent.defaultPrevented).toBe(true);

            const rows = wrapper.vm.runtime.getValue('items') as Array<Record<string, unknown>>;
            expect(rows).toHaveLength(3);
            expect(rows[1]).toMatchObject({ title: 'Alpha', usd_note: 'Note 1' });
            expect(rows[2]).toMatchObject({ title: 'Beta', usd_note: 'Note 2' });
            expect(wrapper.get('[data-repeater-csv-status]').text()).toContain('Imported 2 rows.');
        },
    );

    it.each(['repeater', 'table_repeater'] as const)(
        'ignores multi-line paste inside textarea and contenteditable elements in %s',
        async (component) => {
            const wrapper = track(
                mount(FormRenderer, {
                    props: {
                        schema: makeRepeaterSchema(
                            [{ title: 'Row 0', usd_note: '' }],
                            { csvImportable: true, maxItems: 5 },
                            component,
                        ),
                    },
                }),
            );
            await flush();

            const repeaterRoot = wrapper.get('[data-slot="repeater"]').element;

            const textarea = document.createElement('textarea');
            repeaterRoot.appendChild(textarea);

            const textareaPaste = new Event('paste', { bubbles: true, cancelable: true });
            Object.defineProperty(textareaPaste, 'clipboardData', {
                value: { getData: () => 'Line 1\nLine 2\nColA\tColB' },
            });
            textarea.dispatchEvent(textareaPaste);
            await flush();
            expect(textareaPaste.defaultPrevented).toBe(false);
            expect(wrapper.vm.runtime.getValue('items')).toHaveLength(1);

            const editable = document.createElement('div');
            editable.setAttribute('contenteditable', 'true');
            repeaterRoot.appendChild(editable);

            const editablePaste = new Event('paste', { bubbles: true, cancelable: true });
            Object.defineProperty(editablePaste, 'clipboardData', {
                value: { getData: () => 'Alpha\tNote 1\nBeta\tNote 2' },
            });
            editable.dispatchEvent(editablePaste);
            await flush();
            expect(editablePaste.defaultPrevented).toBe(false);
            expect(wrapper.vm.runtime.getValue('items')).toHaveLength(1);
        },
    );
});
