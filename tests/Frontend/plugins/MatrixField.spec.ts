import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import { defineComponent, h, nextTick, ref } from 'vue';
import FormRenderer from '@/components/core/FormRenderer.vue';
import {
    MatrixField,
    computeMatrixSummary,
    formatMatrixSummary,
    matrixPluginComponents,
    type MatrixColumnSchema,
    type MatrixRowDef,
} from '@/plugins/matrix';
import { createFormBuilder } from '@/plugin';
import type { FieldSchema, FormSchema } from '@/types';

function makeField(overrides: Partial<FieldSchema> = {}): FieldSchema {
    return {
        nodeType: 'field',
        component: 'matrix',
        name: 'ratings',
        path: 'ratings',
        label: 'Evaluation Matrix',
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
        default: [],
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

function makeFormSchema(field: FieldSchema, initialRows: Array<Record<string, unknown>>): FormSchema {
    return {
        id: 'matrix-test-form',
        version: 1,
        contextToken: 'tok-matrix-test',
        errorBag: 'default',
        mode: 'single_page',
        endpoint: {
            url: '/forms/matrix-test',
            method: 'post',
        },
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
            errorDisplay: { strategy: 'all', placement: 'inline' },
            modal: { size: 'lg', side: 'right', hideTitle: false },
        },
        validation: {
            mode: 'on_submit',
            usePrecognition: false,
            endpoint: '/forms/matrix-test/validate',
            debounceMs: 300,
        },
        autosave: {
            enabled: false,
            driver: 'null',
            debounceMs: 1000,
            endpoint: null,
            ttlHours: 24,
            pendingRestore: null,
        },
        drafts: {
            enabled: false,
            activeDraftId: null,
            endpoint: null,
            availableDrafts: [],
        },
        initialValues: {
            [field.name]: initialRows,
        },
        readOnlyValues: {},
        deprecatedFields: {},
        schema: [field],
        actions: {
            position: 'footer',
            align: 'end',
            items: [],
        },
    };
}

function mountMatrix(
    props: {
        columns?: MatrixColumnSchema[];
        rows?: MatrixRowDef[];
        allowAddRows?: boolean;
        minRows?: number;
        maxRows?: number | null;
        copyDefaultValueFromLastEntry?: boolean;
        expandableDetailSchema?: FieldSchema[];
        [key: string]: unknown;
    },
    modelValue: Array<Record<string, unknown>> | null = [],
    overrides: Partial<{
        disabled: boolean;
        readonly: boolean;
        required: boolean;
        errors: string[];
        id: string;
        field: Partial<FieldSchema>;
    }> = {},
) {
    const field = makeField({
        ...overrides.field,
        props: {
            ...overrides.field?.props,
            ...props,
        },
    });

    return mount(MatrixField, {
        props: {
            field,
            modelValue,
            id: overrides.id ?? 'fb-matrix-ratings',
            errors: overrides.errors ?? [],
            disabled: overrides.disabled ?? false,
            readonly: overrides.readonly ?? false,
            required: overrides.required ?? false,
            loading: false,
        },
    });
}

describe('matrix plugin subpath exports', () => {
    it('exports MatrixField, computeMatrixSummary, formatMatrixSummary, and matrixPluginComponents', () => {
        expect(matrixPluginComponents).toEqual({ matrix: MatrixField });
        expect(typeof computeMatrixSummary).toBe('function');
        expect(typeof formatMatrixSummary).toBe('function');
    });
});

describe('computeMatrixSummary & formatMatrixSummary', () => {
    it('computes sum, avg, min, max, and count across numeric and mixed values', () => {
        const rows: Array<Record<string, unknown>> = [
            { score: 10, note: 'good', active: true },
            { score: '20', note: '  ', active: false },
            { score: null, note: 'n/a', active: true },
            { score: 30, note: '', active: null },
            { score: 'invalid', note: null, active: undefined },
            { score: true, note: 'ok', active: true },
        ];

        expect(computeMatrixSummary(rows, 'score', 'sum')).toBe(60);
        expect(computeMatrixSummary(rows, 'score', 'avg')).toBe(20);
        expect(computeMatrixSummary(rows, 'score', 'min')).toBe(10);
        expect(computeMatrixSummary(rows, 'score', 'max')).toBe(30);
        expect(computeMatrixSummary(rows, 'note', 'count')).toBe(3);
        expect(computeMatrixSummary(rows, 'active', 'count')).toBe(3);
    });

    it('handles 0 rows and no-numeric-values edge cases with zero NaN', () => {
        const empty: Array<Record<string, unknown>> = [];
        expect(computeMatrixSummary(empty, 'amount', 'sum')).toBe(0);
        expect(computeMatrixSummary(empty, 'amount', 'count')).toBe(0);
        expect(computeMatrixSummary(empty, 'amount', 'avg')).toBeNull();
        expect(computeMatrixSummary(empty, 'amount', 'min')).toBeNull();
        expect(computeMatrixSummary(empty, 'amount', 'max')).toBeNull();

        expect(formatMatrixSummary(0, 'sum')).toBe('0');
        expect(formatMatrixSummary(0, 'count')).toBe('0');
        expect(formatMatrixSummary(null, 'avg')).toBe('—');
        expect(formatMatrixSummary(null, 'min')).toBe('—');
        expect(formatMatrixSummary(null, 'max')).toBe('—');
        expect(formatMatrixSummary(Number.NaN, 'sum')).toBe('—');
        expect(formatMatrixSummary(Number.POSITIVE_INFINITY, 'max')).toBe('—');
        expect(formatMatrixSummary(null, 'avg', '{value}%')).toBe('—');

        const nonNumeric = [{ amount: 'abc' }, { amount: null }];
        expect(computeMatrixSummary(nonNumeric, 'amount', 'sum')).toBe(0);
        expect(computeMatrixSummary(nonNumeric, 'amount', 'avg')).toBeNull();
        expect(computeMatrixSummary(nonNumeric, 'amount', 'min')).toBeNull();
        expect(computeMatrixSummary(nonNumeric, 'amount', 'max')).toBeNull();
        expect(computeMatrixSummary(nonNumeric, 'amount', 'count')).toBe(1);
    });

    it('rejects prototype-pollution column keys and null summary', () => {
        const rows = [{ a: 10 }];
        expect(computeMatrixSummary(rows, '__proto__', 'sum')).toBeNull();
        expect(computeMatrixSummary(rows, 'constructor', 'count')).toBeNull();
        expect(computeMatrixSummary(rows, 'prototype', 'avg')).toBeNull();
        expect(computeMatrixSummary(rows, 'a', null)).toBeNull();
    });

    it('normalizes negative zero and applies summaryFormat templates', () => {
        expect(Object.is(computeMatrixSummary([{ x: -0 }], 'x', 'sum'), 0)).toBe(true);
        expect(formatMatrixSummary(-0, 'sum')).toBe('0');
        expect(formatMatrixSummary(12.3456, 'avg')).toBe('12.35');
        expect(formatMatrixSummary(0.30000000000000004, 'sum')).toBe('0.3');
        expect(formatMatrixSummary(150, 'sum', 'currency')).toBe('$150.00');
        expect(formatMatrixSummary(75.5, 'avg', 'percent')).toBe('75.5%');
        expect(formatMatrixSummary(12.7, 'avg', 'integer')).toBe('13');
        expect(formatMatrixSummary(5, 'sum', 'decimal:2')).toBe('5.00');
        expect(formatMatrixSummary(42, 'sum', '{value} pts')).toBe('42 pts');
    });
});

describe('MatrixField component', () => {
    it('renders semantic table with scope="col", scope="row", horizontal scroll container, and 0-row footer without NaN', () => {
        const columns: MatrixColumnSchema[] = [
            { key: 'total', label: 'Total', type: 'number', summary: 'sum' },
            { key: 'average', label: 'Average', type: 'number', summary: 'avg' },
            { key: 'minimum', label: 'Minimum', type: 'number', summary: 'min' },
            { key: 'maximum', label: 'Maximum', type: 'number', summary: 'max' },
            { key: 'entries', label: 'Entries', type: 'text', summary: 'count' },
        ];

        const wrapper = mountMatrix(
            {
                columns,
                rows: [],
                allowAddRows: true,
            },
            [],
        );

        const scrollContainer = wrapper.find('[data-matrix-scroll]');
        expect(scrollContainer.exists()).toBe(true);
        expect(scrollContainer.classes()).toContain('relative');
        expect(scrollContainer.classes()).toContain('overflow-x-auto');
        expect(scrollContainer.attributes('tabindex')).toBe('0');
        expect(scrollContainer.attributes('role')).toBe('region');
        expect(scrollContainer.attributes('aria-label')).toBe('Evaluation Matrix table');
        expect(scrollContainer.classes()).toContain('focus-visible:ring-fb-ring');

        const table = wrapper.find('table');
        expect(table.exists()).toBe(true);
        expect(table.attributes('aria-required')).toBeUndefined();
        expect(table.attributes('aria-invalid')).toBeUndefined();

        const colHeaders = wrapper.findAll('thead th');
        expect(colHeaders.length).toBeGreaterThanOrEqual(6);
        for (const th of colHeaders) {
            expect(th.attributes('scope')).toBe('col');
        }
        const actionHeader = colHeaders.find((th) => th.text() === 'Row actions');
        expect(actionHeader?.exists()).toBe(true);
        expect(actionHeader?.classes()).toContain('relative');

        const footer = wrapper.find('tfoot');
        expect(footer.exists()).toBe(true);
        expect(footer.find('th').attributes('scope')).toBe('row');
        expect(footer.text()).not.toContain('NaN');
        expect(footer.find('[data-matrix-summary="total"] [data-matrix-summary-value]').text()).toBe('0');
        expect(footer.find('[data-matrix-summary="entries"] [data-matrix-summary-value]').text()).toBe('0');
        expect(footer.find('[data-matrix-summary="average"] [data-matrix-summary-value]').text()).toBe('—');
        expect(footer.find('[data-matrix-summary="minimum"] [data-matrix-summary-value]').text()).toBe('—');
        expect(footer.find('[data-matrix-summary="maximum"] [data-matrix-summary-value]').text()).toBe('—');

        expect(wrapper.find('[data-matrix-empty]').exists()).toBe(true);
        wrapper.unmount();
    });

    it('renders scope="row" on populated rows and updates footer summaries reactively', async () => {
        const columns: MatrixColumnSchema[] = [
            { key: 'qty', label: 'Qty', type: 'number', summary: 'sum', summaryFormat: '{value} units' },
            { key: 'score', label: 'Score', type: 'number', summary: 'avg' },
            { key: 'low', label: 'Low', type: 'number', summary: 'min' },
            { key: 'high', label: 'High', type: 'number', summary: 'max' },
            { key: 'note', label: 'Note', type: 'text', summary: 'count' },
        ];
        const rows: MatrixRowDef[] = [
            { key: 'alpha', label: 'Alpha' },
            { key: 'beta', label: 'Beta' },
        ];

        const wrapper = mountMatrix(
            { columns, rows, allowAddRows: false },
            [
                { qty: 2, score: 4, low: 10, high: 30, note: 'first' },
                { qty: 3, score: 6, low: 5, high: 50, note: '' },
            ],
        );

        const rowHeaders = wrapper.findAll('tbody th');
        expect(rowHeaders).toHaveLength(2);
        expect(rowHeaders[0]?.attributes('scope')).toBe('row');
        expect(rowHeaders[0]?.text()).toContain('Alpha');
        expect(rowHeaders[1]?.attributes('scope')).toBe('row');
        expect(rowHeaders[1]?.text()).toContain('Beta');

        expect(wrapper.find('[data-matrix-summary="qty"] [data-matrix-summary-value]').text()).toBe('5 units');
        expect(wrapper.find('[data-matrix-summary="score"] [data-matrix-summary-value]').text()).toBe('5');
        expect(wrapper.find('[data-matrix-summary="low"] [data-matrix-summary-value]').text()).toBe('5');
        expect(wrapper.find('[data-matrix-summary="high"] [data-matrix-summary-value]').text()).toBe('50');
        expect(wrapper.find('[data-matrix-summary="note"] [data-matrix-summary-value]').text()).toBe('1');

        await wrapper.setProps({
            modelValue: [
                { qty: 10, score: 8, low: 2, high: 40, note: 'updated' },
                { qty: 5, score: 10, low: 7, high: 80, note: 'second' },
            ],
        });

        expect(wrapper.find('[data-matrix-summary="qty"] [data-matrix-summary-value]').text()).toBe('15 units');
        expect(wrapper.find('[data-matrix-summary="score"] [data-matrix-summary-value]').text()).toBe('9');
        expect(wrapper.find('[data-matrix-summary="low"] [data-matrix-summary-value]').text()).toBe('2');
        expect(wrapper.find('[data-matrix-summary="high"] [data-matrix-summary-value]').text()).toBe('80');
        expect(wrapper.find('[data-matrix-summary="note"] [data-matrix-summary-value]').text()).toBe('2');

        wrapper.unmount();
    });

    it('supports radio, checkbox (single & multi), select, number, and text cell updates while preserving types', async () => {
        const columns: MatrixColumnSchema[] = [
            {
                key: 'priority',
                label: 'Priority',
                type: 'radio',
                options: [
                    { value: 1, label: 'Low' },
                    { value: 2, label: 'High' },
                ],
            },
            {
                key: 'approved',
                label: 'Approved',
                type: 'checkbox',
            },
            {
                key: 'tags',
                label: 'Tags',
                type: 'checkbox',
                options: [
                    { value: 'a', label: 'A' },
                    { value: 'b', label: 'B' },
                ],
            },
            {
                key: 'tier',
                label: 'Tier',
                type: 'select',
                options: [
                    { value: 10, label: 'Gold' },
                    { value: 20, label: 'Platinum' },
                ],
            },
            {
                key: 'amount',
                label: 'Amount',
                type: 'number',
                min: 0,
                max: 100,
                step: 0.5,
            },
            {
                key: 'comment',
                label: 'Comment',
                type: 'text',
            },
        ];

        const wrapper = mountMatrix(
            {
                columns,
                rows: [
                    { key: 'r0', label: 'Row A' },
                    { key: 'r1', label: 'Row B' },
                ],
                allowAddRows: false,
            },
            [
                { priority: 1, approved: false, tags: ['a'], tier: 10, amount: 5, comment: 'hi' },
                { priority: 2, approved: true, tags: [], tier: 20, amount: 15, comment: '' },
            ],
        );

        // Ensure radio groups across rows have distinct names
        const row0Radios = wrapper.findAll('[data-matrix-row="0"] input[type="radio"]');
        const row1Radios = wrapper.findAll('[data-matrix-row="1"] input[type="radio"]');
        expect(row0Radios[0]?.attributes('name')).not.toBe(row1Radios[0]?.attributes('name'));

        // Radio update preserves numeric value 2
        await row0Radios[1]!.setValue(true);
        const afterRadio = wrapper.emitted('update:modelValue')?.at(-1)?.[0] as Array<Record<string, unknown>>;
        expect(afterRadio[0]?.priority).toBe(2);

        // Single checkbox toggle
        const row0Checkbox = wrapper.find('[data-matrix-row="0"] [data-matrix-cell="0:approved"] input[type="checkbox"]');
        await row0Checkbox.setValue(true);
        const afterSingleCb = wrapper.emitted('update:modelValue')?.at(-1)?.[0] as Array<Record<string, unknown>>;
        expect(afterSingleCb[0]?.approved).toBe(true);

        // Multi checkbox add
        const row0TagB = wrapper.findAll('[data-matrix-row="0"] [data-matrix-cell="0:tags"] input[type="checkbox"]')[1]!;
        await row0TagB.setValue(true);
        const afterMultiCb = wrapper.emitted('update:modelValue')?.at(-1)?.[0] as Array<Record<string, unknown>>;
        expect(afterMultiCb[0]?.tags).toEqual(['a', 'b']);

        // Select preserves numeric option value 20 and clears to null
        const row0Select = wrapper.find('[data-matrix-row="0"] select');
        await row0Select.setValue('20');
        const afterSelect = wrapper.emitted('update:modelValue')?.at(-1)?.[0] as Array<Record<string, unknown>>;
        expect(afterSelect[0]?.tier).toBe(20);

        await row0Select.setValue('');
        const afterSelectClear = wrapper.emitted('update:modelValue')?.at(-1)?.[0] as Array<Record<string, unknown>>;
        expect(afterSelectClear[0]?.tier).toBeNull();

        // Number update & clear
        const row0Number = wrapper.find('[data-matrix-row="0"] input[type="number"]');
        expect(row0Number.attributes('min')).toBe('0');
        expect(row0Number.attributes('max')).toBe('100');
        expect(row0Number.attributes('step')).toBe('0.5');
        await row0Number.setValue('42.5');
        const afterNumber = wrapper.emitted('update:modelValue')?.at(-1)?.[0] as Array<Record<string, unknown>>;
        expect(afterNumber[0]?.amount).toBe(42.5);

        await row0Number.setValue('');
        const afterNumberClear = wrapper.emitted('update:modelValue')?.at(-1)?.[0] as Array<Record<string, unknown>>;
        expect(afterNumberClear[0]?.amount).toBeNull();

        // Text update
        const row0Text = wrapper.find('[data-matrix-row="0"] input[type="text"]');
        await row0Text.setValue('updated note');
        const afterText = wrapper.emitted('update:modelValue')?.at(-1)?.[0] as Array<Record<string, unknown>>;
        expect(afterText[0]?.comment).toBe('updated note');

        wrapper.unmount();
    });

    it('deep-clones previous row when copyDefaultValueFromLastEntry is true', async () => {
        const columns: MatrixColumnSchema[] = [
            { key: 'title', label: 'Title', type: 'text' },
            {
                key: 'flags',
                label: 'Flags',
                type: 'checkbox',
                options: [
                    { value: 'urgent', label: 'Urgent' },
                    { value: 'vip', label: 'VIP' },
                ],
            },
        ];

        const initialRow = {
            title: 'Baseline',
            flags: ['urgent'],
            meta: { nested: { count: 3 } },
        };

        const wrapper = mountMatrix(
            {
                columns,
                rows: [],
                allowAddRows: true,
                copyDefaultValueFromLastEntry: true,
            },
            [initialRow],
        );

        await wrapper.find('button[data-matrix-action="add"]').trigger('click');
        const emitted = wrapper.emitted('update:modelValue')?.at(-1)?.[0] as Array<Record<string, unknown>>;
        expect(emitted).toHaveLength(2);
        expect(emitted[1]).toEqual(emitted[0]);

        // Verify deep clone independence
        expect(emitted[1]?.flags).not.toBe(emitted[0]?.flags);
        expect(emitted[1]?.meta).not.toBe(emitted[0]?.meta);
        (emitted[1]?.flags as string[]).push('vip');
        ((emitted[1]?.meta as { nested: { count: number } }).nested).count = 99;
        expect(emitted[0]?.flags).toEqual(['urgent']);
        expect((emitted[0]?.meta as { nested: { count: number } }).nested.count).toBe(3);

        wrapper.unmount();
    });

    it('enforces minRows/maxRows bounds and respects disabled and readonly states', async () => {
        const columns: MatrixColumnSchema[] = [
            { key: 'label', label: 'Item', type: 'text' },
        ];

        const wrapper = mountMatrix(
            {
                columns,
                rows: [],
                allowAddRows: true,
                minRows: 1,
                maxRows: 2,
            },
            [{ label: 'Only' }],
        );

        const addBtn = wrapper.find('button[data-matrix-action="add"]');
        const removeBtnAtMin = wrapper.find('button[data-matrix-action="remove"]');
        expect(addBtn.attributes('disabled')).toBeUndefined();
        expect(removeBtnAtMin.attributes('disabled')).toBeDefined();

        // Add row -> reaches maxRows (2)
        await addBtn.trigger('click');
        const afterAdd = wrapper.emitted('update:modelValue')?.at(-1)?.[0] as Array<Record<string, unknown>>;
        expect(afterAdd).toHaveLength(2);

        await wrapper.setProps({ modelValue: afterAdd });
        expect(wrapper.find('button[data-matrix-action="add"]').attributes('disabled')).toBeDefined();
        expect(wrapper.find('button[data-matrix-action="remove"]').attributes('disabled')).toBeUndefined();

        // Remove row -> back to minRows (1)
        await wrapper.findAll('button[data-matrix-action="remove"]')[1]!.trigger('click');
        const afterRemove = wrapper.emitted('update:modelValue')?.at(-1)?.[0] as Array<Record<string, unknown>>;
        expect(afterRemove).toHaveLength(1);

        // Disabled state
        await wrapper.setProps({ disabled: true, modelValue: afterRemove });
        expect(wrapper.find('button[data-matrix-action="add"]').attributes('disabled')).toBeDefined();
        expect(wrapper.find('input[type="text"]').attributes('disabled')).toBeDefined();

        // Readonly state
        await wrapper.setProps({ disabled: false, readonly: true });
        expect(wrapper.find('button[data-matrix-action="add"]').attributes('disabled')).toBeDefined();
        expect(wrapper.find('input[type="text"]').attributes('readonly')).toBeDefined();

        wrapper.unmount();
    });

    it('toggles expandable per-row detail panel with aria-expanded, aria-controls, and fb-touch-target', async () => {
        const columns: MatrixColumnSchema[] = [
            { key: 'score', label: 'Score', type: 'number' },
        ];
        const detailSchema: FieldSchema[] = [
            makeField({
                component: 'textarea',
                name: 'notes',
                path: 'notes',
                label: 'Reviewer Notes',
            }),
        ];

        const wrapper = mountMatrix(
            {
                columns,
                rows: [{ key: 'r0', label: 'Security' }],
                allowAddRows: true,
                expandableDetailSchema: detailSchema,
            },
            [{ score: 8, notes: 'Looks solid' }],
        );

        const toggleBtn = wrapper.find('button[data-matrix-action="toggle-detail"]');
        expect(toggleBtn.exists()).toBe(true);
        expect(toggleBtn.classes()).toContain('fb-touch-target');
        expect(toggleBtn.attributes('aria-expanded')).toBe('false');

        const controlsId = toggleBtn.attributes('aria-controls');
        expect(controlsId).toBeTruthy();

        const panel = wrapper.find(`#${controlsId}`);
        expect(panel.exists()).toBe(true);
        expect(panel.attributes('role')).toBe('region');
        const detailRow = wrapper.find('[data-matrix-detail="0"]');
        expect(detailRow.exists()).toBe(true);
        expect((detailRow.element as HTMLElement).style.display).toBe('none');
        expect(detailRow.attributes('hidden')).toBeDefined();

        await toggleBtn.trigger('click');
        expect(toggleBtn.attributes('aria-expanded')).toBe('true');
        expect((detailRow.element as HTMLElement).style.display).toBe('');
        expect(detailRow.attributes('hidden')).toBeUndefined();

        const textarea = panel.find('textarea');
        expect(textarea.exists()).toBe(true);
        expect((textarea.element as HTMLTextAreaElement).value).toBe('Looks solid');
        await textarea.setValue('Updated review detail');
        const emitted = wrapper.emitted('update:modelValue')?.at(-1)?.[0] as Array<Record<string, unknown>>;
        expect(emitted[0]?.notes).toBe('Updated review detail');

        // Still inspectable when readonly while detail input stays readonly
        await wrapper.setProps({ readonly: true });
        expect(textarea.attributes('readonly')).toBeDefined();
        await toggleBtn.trigger('click');
        expect(toggleBtn.attributes('aria-expanded')).toBe('false');
        expect((detailRow.element as HTMLElement).style.display).toBe('none');
        expect(detailRow.attributes('hidden')).toBeDefined();

        wrapper.unmount();
    });

    it('clears expanded state when removing an expanded row', async () => {
        const wrapper = mountMatrix(
            {
                columns: [{ key: 'title', label: 'Title', type: 'text' }],
                rows: [],
                allowAddRows: true,
                expandableDetailSchema: [
                    makeField({ component: 'text', name: 'notes', path: 'notes', label: 'Notes' }),
                ],
            },
            [{ title: 'Row 1', notes: 'n1' }, { title: 'Row 2', notes: 'n2' }],
        );

        const firstToggle = wrapper.findAll('button[data-matrix-action="toggle-detail"]')[0]!;
        await firstToggle.trigger('click');
        expect(firstToggle.attributes('aria-expanded')).toBe('true');

        await wrapper.findAll('button[data-matrix-action="remove"]')[0]!.trigger('click');
        const afterRemove = wrapper.emitted('update:modelValue')?.at(-1)?.[0] as Array<Record<string, unknown>>;
        expect(afterRemove).toEqual([{ title: 'Row 2', notes: 'n2' }]);

        await wrapper.setProps({ modelValue: afterRemove });
        expect(wrapper.find('button[data-matrix-action="toggle-detail"]').attributes('aria-expanded')).toBe('false');

        wrapper.unmount();
    });

    it('renders expandableDetailSchema via FormNode scoped to rowScope when inside FormRenderer', async () => {
        const detailField = makeField({
            component: 'text',
            name: 'notes',
            path: 'notes',
            label: 'Justification',
        });

        const matrixField = makeField({
            component: 'matrix',
            name: 'items',
            path: 'items',
            label: 'Items Matrix',
            props: {
                columns: [{ key: 'qty', label: 'Qty', type: 'number', summary: 'sum' }],
                rows: [{ key: 'r0', label: 'Item One' }],
                allowAddRows: false,
                expandableDetailSchema: [detailField],
            },
        });

        const schema = makeFormSchema(matrixField, [{ qty: 3, notes: 'Initial justification' }]);
        const plugin = createFormBuilder({ fields: { ...matrixPluginComponents } });

        const Host = defineComponent({
            setup() {
                return () => h(FormRenderer, { schema });
            },
        });

        const wrapper = mount(Host, {
            global: {
                plugins: [plugin],
            },
        });

        await nextTick();

        const toggleBtn = wrapper.find('button[data-matrix-action="toggle-detail"]');
        expect(toggleBtn.exists()).toBe(true);
        await toggleBtn.trigger('click');
        await nextTick();

        const scopedInput = wrapper.find('[data-matrix-detail="0"] input[name="items.0.notes"]');
        expect(scopedInput.exists()).toBe(true);
        expect((scopedInput.element as HTMLInputElement).value).toBe('Initial justification');

        await scopedInput.setValue('Changed inside FormNode');
        await nextTick();
        expect((scopedInput.element as HTMLInputElement).value).toBe('Changed inside FormNode');

        // Confirm FormRenderer mounted cleanly without errors
        expect(wrapper.findComponent(FormRenderer).exists()).toBe(true);
        wrapper.unmount();
    });

    it('materializes predefined rowDefs when allowAddRows is false and modelValue starts empty', async () => {
        const wrapper = mountMatrix(
            {
                columns: [
                    {
                        key: 'rating',
                        label: 'Rating',
                        type: 'radio',
                        options: [
                            { value: 1, label: '1' },
                            { value: 2, label: '2' },
                        ],
                    },
                ],
                rows: [
                    { key: 'speed', label: 'Speed' },
                    { key: 'quality', label: 'Quality' },
                ],
                allowAddRows: false,
            },
            [],
        );

        const rowHeaders = wrapper.findAll('tbody th[scope="row"]');
        expect(rowHeaders).toHaveLength(2);
        expect(rowHeaders[0]?.text()).toContain('Speed');
        expect(rowHeaders[1]?.text()).toContain('Quality');

        await wrapper.findAll('[data-matrix-row="1"] input[type="radio"]')[1]!.setValue(true);
        const emitted = wrapper.emitted('update:modelValue')?.at(-1)?.[0] as Array<Record<string, unknown>>;
        expect(emitted).toHaveLength(2);
        expect(emitted[0]).toEqual({ rating: null });
        expect(emitted[1]).toEqual({ rating: 2 });

        wrapper.unmount();
    });

    it('preserves row DOM identity, input focus, and expanded detail panel when editing a cell', async () => {
        const rowsModel = ref<Array<Record<string, unknown>>>([
            { title: 'Alpha', notes: 'Detail note' },
        ]);
        const field = makeField({
            props: {
                columns: [{ key: 'title', label: 'Title', type: 'text' }],
                rows: [],
                allowAddRows: true,
                expandableDetailSchema: [
                    makeField({ component: 'text', name: 'notes', path: 'notes', label: 'Notes' }),
                ],
            },
        });

        const Host = defineComponent({
            setup() {
                return () =>
                    h(MatrixField, {
                        field,
                        modelValue: rowsModel.value,
                        id: 'fb-matrix-focus',
                        errors: [],
                        disabled: false,
                        readonly: false,
                        required: false,
                        loading: false,
                        'onUpdate:modelValue': (next: Array<Record<string, unknown>> | null) => {
                            rowsModel.value = next ?? [];
                        },
                    });
            },
        });

        const wrapper = mount(Host, { attachTo: document.body });
        await nextTick();

        const toggleBtn = wrapper.get('button[data-matrix-action="toggle-detail"]');
        await toggleBtn.trigger('click');
        expect(toggleBtn.attributes('aria-expanded')).toBe('true');

        const rowElBefore = wrapper.get('[data-matrix-row="0"]').element;
        const inputWrapper = wrapper.get('[data-matrix-row="0"] input[type="text"]');
        const inputElBefore = inputWrapper.element as HTMLInputElement;
        inputElBefore.focus();
        expect(document.activeElement).toBe(inputElBefore);

        await inputWrapper.setValue('Alpha edited');
        await nextTick();

        expect(rowsModel.value[0]?.title).toBe('Alpha edited');
        expect(wrapper.get('[data-matrix-row="0"]').element).toBe(rowElBefore);
        expect(wrapper.get('[data-matrix-row="0"] input[type="text"]').element).toBe(inputElBefore);
        expect(document.activeElement).toBe(inputElBefore);
        expect(wrapper.get('button[data-matrix-action="toggle-detail"]').attributes('aria-expanded')).toBe('true');
        expect(wrapper.get('[data-matrix-detail="0"]').attributes('hidden')).toBeUndefined();

        wrapper.unmount();
    });

    it('computes footer summaries from predefined fallback rows immediately', () => {
        const wrapper = mountMatrix(
            {
                columns: [
                    { key: 'score', label: 'Score', type: 'number', summary: 'sum' },
                    { key: 'weight', label: 'Weight', type: 'number', summary: 'avg' },
                ],
                rows: [
                    { key: 'r0', label: 'Row 1', default: { score: 10, weight: 2 } },
                    { key: 'r1', label: 'Row 2', default: { score: 25, weight: 4 } },
                ],
                allowAddRows: false,
            },
            [],
        );

        expect(wrapper.find('[data-matrix-summary="score"] [data-matrix-summary-value]').text()).toBe('35');
        expect(wrapper.find('[data-matrix-summary="weight"] [data-matrix-summary-value]').text()).toBe('3');
        wrapper.unmount();
    });

    it('strips key, _rowKey, and label when copying last entry and applies next rowDef key if present', async () => {
        const wrapper = mountMatrix(
            {
                columns: [{ key: 'title', label: 'Title', type: 'text' }],
                rows: [
                    { key: 'first', label: 'First' },
                    { key: 'second', label: 'Second' },
                ],
                allowAddRows: true,
                copyDefaultValueFromLastEntry: true,
            },
            [{ key: 'first', _rowKey: 'rk-1', label: 'Custom First', title: 'Copied' }],
        );

        await wrapper.find('button[data-matrix-action="add"]').trigger('click');
        const withDefKey = wrapper.emitted('update:modelValue')?.at(-1)?.[0] as Array<Record<string, unknown>>;
        expect(withDefKey).toHaveLength(2);
        expect(withDefKey[1]).toEqual({ key: 'second', title: 'Copied' });
        expect('_rowKey' in (withDefKey[1] ?? {})).toBe(false);
        expect('label' in (withDefKey[1] ?? {})).toBe(false);

        await wrapper.setProps({ modelValue: withDefKey });
        await wrapper.find('button[data-matrix-action="add"]').trigger('click');
        const withoutDefKey = wrapper.emitted('update:modelValue')?.at(-1)?.[0] as Array<Record<string, unknown>>;
        expect(withoutDefKey).toHaveLength(3);
        expect(withoutDefKey[2]).toEqual({ title: 'Copied' });
        expect('key' in (withoutDefKey[2] ?? {})).toBe(false);
        expect('_rowKey' in (withoutDefKey[2] ?? {})).toBe(false);
        expect('label' in (withoutDefKey[2] ?? {})).toBe(false);

        wrapper.unmount();
    });

    it('preserves declared label and key columns when copying last entry while still stripping _rowKey', async () => {
        const wrapper = mountMatrix(
            {
                columns: [
                    { key: 'key', label: 'Key', type: 'text' },
                    { key: 'label', label: 'Label', type: 'text' },
                    { key: 'title', label: 'Title', type: 'text' },
                ],
                rows: [
                    { key: 'first', label: 'First' },
                    { key: 'second', label: 'Second' },
                ],
                allowAddRows: true,
                copyDefaultValueFromLastEntry: true,
            },
            [{ key: 'K-1', _rowKey: 'rk-1', label: 'Custom Label', title: 'Copied' }],
        );

        await wrapper.find('button[data-matrix-action="add"]').trigger('click');
        const emitted = wrapper.emitted('update:modelValue')?.at(-1)?.[0] as Array<Record<string, unknown>>;
        expect(emitted).toHaveLength(2);
        expect(emitted[1]).toEqual({ key: 'K-1', label: 'Custom Label', title: 'Copied' });
        expect('_rowKey' in (emitted[1] ?? {})).toBe(false);

        wrapper.unmount();
    });

    it('materializes full dense array only on first detail edit (not on expand) for predefined fallback', async () => {
        const rowsModel = ref<Array<Record<string, unknown>>>([]);
        const emittedUpdates: Array<Array<Record<string, unknown>> | null> = [];
        const field = makeField({
            props: {
                columns: [{ key: 'score', label: 'Score', type: 'number', default: 5 }],
                rows: [
                    { key: 'speed', label: 'Speed' },
                    { key: 'quality', label: 'Quality' },
                ],
                allowAddRows: false,
                expandableDetailSchema: [
                    makeField({ component: 'text', name: 'notes', path: 'notes', label: 'Notes', default: null }),
                ],
            },
        });

        const Host = defineComponent({
            setup() {
                return () =>
                    h(MatrixField, {
                        field,
                        modelValue: rowsModel.value,
                        id: 'fb-matrix-fallback-expand',
                        errors: [],
                        disabled: false,
                        readonly: false,
                        required: false,
                        loading: false,
                        'onUpdate:modelValue': (next: Array<Record<string, unknown>> | null) => {
                            emittedUpdates.push(next);
                            rowsModel.value = next ?? [];
                        },
                    });
            },
        });

        const wrapper = mount(Host);
        await nextTick();

        const secondToggle = wrapper.findAll('button[data-matrix-action="toggle-detail"]')[1]!;
        await secondToggle.trigger('click');
        await nextTick();

        // Expanding alone must NOT emit or dirty an untouched form
        expect(emittedUpdates).toHaveLength(0);
        expect(rowsModel.value).toEqual([]);
        expect(wrapper.findAll('button[data-matrix-action="toggle-detail"]')[1]!.attributes('aria-expanded')).toBe('true');
        expect(wrapper.get('[data-matrix-detail="1"]').attributes('hidden')).toBeUndefined();

        // First actual detail edit materializes full dense array with the edit applied
        const detailInput = wrapper.get('[data-matrix-detail="1"] input[type="text"]');
        await detailInput.setValue('Needs tuning');
        await nextTick();

        expect(emittedUpdates).toHaveLength(1);
        expect(rowsModel.value).toHaveLength(2);
        expect(0 in rowsModel.value).toBe(true);
        expect(1 in rowsModel.value).toBe(true);
        expect(rowsModel.value[0]).toEqual({ score: 5, notes: null });
        expect(rowsModel.value[1]).toEqual({ score: 5, notes: 'Needs tuning' });
        expect(wrapper.findAll('button[data-matrix-action="toggle-detail"]')[1]!.attributes('aria-expanded')).toBe('true');
        expect(wrapper.get('[data-matrix-detail="1"]').attributes('hidden')).toBeUndefined();

        wrapper.unmount();
    });

    it('keeps FormRenderer clean on predefined fallback expand and materializes densely on first detail edit', async () => {
        const detailField = makeField({
            component: 'text',
            name: 'notes',
            path: 'notes',
            label: 'Justification',
            default: 'Default note',
        });

        const matrixField = makeField({
            component: 'matrix',
            name: 'items',
            path: 'items',
            label: 'Items Matrix',
            props: {
                columns: [{ key: 'score', label: 'Score', type: 'number', default: 5 }],
                rows: [
                    { key: 'speed', label: 'Speed' },
                    { key: 'quality', label: 'Quality', default: { notes: 'Quality preset' } },
                ],
                allowAddRows: false,
                expandableDetailSchema: [detailField],
            },
        });

        const schema = makeFormSchema(matrixField, []);
        const plugin = createFormBuilder({ fields: { ...matrixPluginComponents } });

        const wrapper = mount(FormRenderer, {
            props: { schema },
            global: {
                plugins: [plugin],
            },
        });

        await nextTick();

        const secondToggle = wrapper.findAll('button[data-matrix-action="toggle-detail"]')[1]!;
        await secondToggle.trigger('click');
        await nextTick();

        const matrixWrapper = wrapper.findComponent(MatrixField);
        expect(matrixWrapper.emitted('update:modelValue')).toBeUndefined();
        expect(secondToggle.attributes('aria-expanded')).toBe('true');
        expect(wrapper.get('[data-matrix-detail="1"]').attributes('hidden')).toBeUndefined();

        const scopedInput = wrapper.get('[data-matrix-detail="1"] input[name="items.1.notes"]');
        expect((scopedInput.element as HTMLInputElement).value).toBe('Quality preset');

        await scopedInput.setValue('Updated justification');
        await nextTick();

        const emitted = matrixWrapper.emitted('update:modelValue')?.at(-1)?.[0] as Array<Record<string, unknown>>;
        expect(emitted).toHaveLength(2);
        expect(0 in emitted).toBe(true);
        expect(1 in emitted).toBe(true);
        expect(emitted[0]).toEqual({ score: 5, notes: 'Default note' });
        expect(emitted[1]).toEqual({ score: 5, notes: 'Updated justification' });
        expect((scopedInput.element as HTMLInputElement).value).toBe('Updated justification');
        expect(wrapper.findAll('button[data-matrix-action="toggle-detail"]')[1]!.attributes('aria-expanded')).toBe('true');
        expect(wrapper.get('[data-matrix-detail="1"]').attributes('hidden')).toBeUndefined();

        // Subsequent edit writes cleanly through the real runtime without resetting row 0
        await scopedInput.setValue('Second edit');
        await nextTick();
        expect((scopedInput.element as HTMLInputElement).value).toBe('Second edit');

        wrapper.unmount();
    });

    it('applies invalid border on scrollable region, wraps fallback detail checkbox in fb-touch-target, and forwards feedback props', async () => {
        const wrapper = mount(MatrixField, {
            props: {
                field: makeField({
                    props: {
                        columns: [{ key: 'score', label: 'Score', type: 'number' }],
                        rows: [{ key: 'r0', label: 'Row 1' }],
                        allowAddRows: false,
                        expandableDetailSchema: [
                            makeField({
                                component: 'checkbox',
                                name: 'verified',
                                path: 'verified',
                                label: 'Verified',
                            }),
                        ],
                    },
                }),
                modelValue: [{ score: 1, verified: false }],
                id: 'fb-matrix-a11y',
                errors: ['Fix row score'],
                warnings: ['Check outlier'],
                positiveMessage: 'Looks good',
                infoMessage: 'Weighted scoring',
                disabled: false,
                readonly: false,
                required: false,
                loading: false,
            },
        });

        const scrollContainer = wrapper.get('[data-matrix-scroll]');
        expect(scrollContainer.classes()).toContain('relative');
        expect(scrollContainer.classes()).toContain('border-fb-danger');
        const detailsHeader = wrapper.findAll('thead th').find((th) => th.text() === 'Details');
        expect(detailsHeader?.exists()).toBe(true);
        expect(detailsHeader?.classes()).toContain('relative');
        expect(wrapper.text()).toContain('Fix row score');

        await wrapper.get('button[data-matrix-action="toggle-detail"]').trigger('click');
        const checkbox = wrapper.get('[data-matrix-detail="0"] input[type="checkbox"]');
        expect(checkbox.element.closest('.fb-touch-target')).not.toBeNull();

        await wrapper.setProps({ errors: [] });
        expect(wrapper.text()).toContain('Check outlier');
        expect(wrapper.text()).toContain('Weighted scoring');

        await wrapper.setProps({ warnings: [] });
        expect(wrapper.text()).toContain('Looks good');

        wrapper.unmount();
    });

    it('renders visible outline focus classes on inline table and expanded detail selects', async () => {
        const wrapper = mountMatrix(
            {
                columns: [
                    {
                        key: 'tier',
                        label: 'Tier',
                        type: 'select',
                        options: [
                            { value: 'gold', label: 'Gold' },
                            { value: 'platinum', label: 'Platinum' },
                        ],
                    },
                ],
                rows: [{ key: 'r0', label: 'Row 1' }],
                allowAddRows: false,
                expandableDetailSchema: [
                    makeField({
                        component: 'select',
                        name: 'region',
                        path: 'region',
                        label: 'Region',
                        options: [
                            { value: 'us', label: 'United States' },
                            { value: 'eu', label: 'Europe' },
                        ],
                    }),
                ],
            },
            [{ tier: 'gold', region: 'us' }],
        );

        const assertVisibleSelectOutlineClasses = (classes: string[]): void => {
            expect(classes).toContain('focus-visible:outline-solid');
            expect(classes).toContain('focus-visible:outline-2');
            expect(classes).toContain('focus-visible:outline-offset-2');
            expect(classes).toContain('focus-visible:outline-fb-ring');
            expect(classes).toContain('focus-visible:ring-0');
            expect(classes).not.toContain('focus-visible:outline-none');
            expect(classes).not.toContain('focus-visible:ring-2');
        };

        const inlineSelect = wrapper.get('[data-matrix-row="0"] select');
        assertVisibleSelectOutlineClasses(inlineSelect.classes());

        await wrapper.get('button[data-matrix-action="toggle-detail"]').trigger('click');
        expect(wrapper.get('[data-matrix-detail="0"]').attributes('hidden')).toBeUndefined();

        const detailSelect = wrapper.get('[data-matrix-detail="0"] select');
        assertVisibleSelectOutlineClasses(detailSelect.classes());

        wrapper.unmount();
    });
});
