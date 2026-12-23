import { mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, effectScope, h, nextTick, ref, toRaw } from 'vue';
import FormProvider from '@/components/core/FormProvider.vue';
import CalculatedField, {
    type CalculatedFieldProps,
} from '@/components/fields/CalculatedField.vue';
import { provideRepeaterRow } from '@/composables/context';
import { useFormHistory } from '@/composables/useFormHistory';
import {
    useRepeaterCount,
    type RepeaterCountFrom,
    type UseRepeaterCountOptions,
} from '@/composables/useRepeaterCount';
import type { FieldSchema, FormSchema } from '@/types';

function makeCalculatedFieldSchema(overrides: Partial<FieldSchema> = {}): FieldSchema {
    return {
        nodeType: 'field',
        component: 'calculated',
        name: 'grand_total',
        path: 'grand_total',
        label: 'Total due',
        placeholder: null,
        hint: 'Includes applicable tax',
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
        readonly: true,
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

function mountCalculated(overrides: Partial<CalculatedFieldProps> = {}) {
    return mount(CalculatedField, {
        props: {
            field: makeCalculatedFieldSchema(),
            modelValue: 120.5,
            id: 'fb-order-grand_total',
            errors: [],
            disabled: false,
            readonly: true,
            required: false,
            loading: false,
            formId: 'order',
            dependsOn: ['qty', 'price', 'items.*.amount'],
            format: { kind: 'number', decimals: 2, prefix: '£', suffix: null },
            emptyDisplay: '—',
            announce: 'polite',
            ...overrides,
        },
    });
}

function createRepeaterCountHarness(options: UseRepeaterCountOptions) {
    const scope = effectScope();
    const ctrl = scope.run(() => useRepeaterCount(options));
    if (!ctrl) {
        throw new Error('Failed to create effectScope for useRepeaterCount');
    }
    return {
        ctrl,
        dispose: () => scope.stop(),
    };
}

describe('CalculatedField', () => {
    beforeEach(() => {
        vi.useFakeTimers();
    });

    afterEach(() => {
        vi.useRealTimers();
    });

    it('renders semantic <output> with id, for, data-slot, data-state, tabular-nums, and zero writable inputs', () => {
        const wrapper = mountCalculated({
            modelValue: 1234.005,
            format: { kind: 'number', decimals: 2, prefix: '£', suffix: null },
        });

        const output = wrapper.find('output');
        expect(output.exists()).toBe(true);
        expect(output.attributes('id')).toBe('fb-order-grand_total');
        // Wildcard items.*.amount is excluded from HTML `for` attribute.
        expect(output.attributes('for')).toBe('fb-order-qty fb-order-price');
        expect(output.attributes('data-slot')).toBe('calculated-value');
        expect(output.attributes('data-state')).toBe('idle');
        expect(output.classes()).toContain('tabular-nums');
        // Half-away-from-zero decimal rounding: 1234.005 -> 1,234.01.
        expect(output.text()).toBe('£1,234.01');
        expect(output.attributes('aria-live')).toBe('off');
        expect(output.attributes('aria-labelledby')).toBe('fb-order-grand_total-label');
        expect(wrapper.find('#fb-order-grand_total-label').text()).toBe('Total due');
        expect(wrapper.find('input, textarea, select, [contenteditable]').exists()).toBe(false);

        wrapper.unmount();
    });

    it('distinguishes empty state from zero and reflects pending state with aria-busy', async () => {
        const wrapper = mountCalculated({ modelValue: null });
        const output = wrapper.find('output');
        expect(output.attributes('data-state')).toBe('empty');
        expect(output.text()).toBe('—');

        await wrapper.setProps({ modelValue: 0 });
        expect(output.attributes('data-state')).toBe('idle');
        expect(output.text()).toBe('£0.00');

        await wrapper.setProps({ pending: true });
        expect(output.attributes('data-state')).toBe('pending');
        expect(output.attributes('aria-busy')).toBe('true');
        expect(output.attributes('aria-live')).toBe('off');

        wrapper.unmount();
    });

    it('debounces persistent sr-only role="status" announcer by 750ms while keeping <output aria-live="off">', async () => {
        const wrapper = mountCalculated({ modelValue: 10 });
        const output = wrapper.find('output');
        const announcer = wrapper.find('[data-slot="calculated-announcer"]');

        expect(output.attributes('aria-live')).toBe('off');
        expect(announcer.exists()).toBe(true);
        expect(announcer.attributes('role')).toBe('status');
        expect(announcer.attributes('aria-live')).toBe('polite');
        expect(announcer.attributes('aria-atomic')).toBe('true');
        expect(announcer.classes()).toContain('sr-only');
        expect(announcer.text()).toBe('');

        await wrapper.setProps({ modelValue: 20 });
        expect(output.text()).toBe('£20.00');
        expect(output.attributes('aria-live')).toBe('off');
        expect(announcer.text()).toBe('');

        await vi.advanceTimersByTimeAsync(400);
        await wrapper.setProps({ modelValue: 30 });
        expect(output.text()).toBe('£30.00');
        expect(output.attributes('aria-live')).toBe('off');
        expect(announcer.text()).toBe('');

        await vi.advanceTimersByTimeAsync(749);
        expect(announcer.text()).toBe('');

        await vi.advanceTimersByTimeAsync(1);
        await nextTick();
        expect(output.attributes('aria-live')).toBe('off');
        expect(announcer.text()).toBe('Total due: £30.00');

        // Entering pending prevents announcing intermediate changes.
        await wrapper.setProps({ pending: true, modelValue: 40 });
        await vi.advanceTimersByTimeAsync(1000);
        expect(announcer.text()).toBe('Total due: £30.00');

        // Explicit announce="off" unmounts announcer and keeps <output> at "off".
        await wrapper.setProps({ pending: false, announce: 'off', modelValue: 50 });
        await vi.advanceTimersByTimeAsync(2000);
        expect(output.attributes('aria-live')).toBe('off');
        expect(wrapper.find('[data-slot="calculated-announcer"]').exists()).toBe(false);

        wrapper.unmount();
    });

    it('handles missing field.props, formats with Engine v2 locale-data.json, and resolves repeater deps for `for`', () => {
        const schema: FormSchema = {
            id: 'order',
            version: 1,
            contextToken: 'ctx-1',
            errorBag: 'order',
            mode: 'single_page',
            endpoint: { url: '/submit', method: 'POST' },
            engine: {
                version: 2,
                timezone: 'UTC',
                locale: 'de-DE',
                serverNow: '2026-06-15T12:00:00.000Z',
                normalizeStrings: true,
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
                errorDisplay: { strategy: 'first', placement: 'inline' },
                modal: { size: 'lg', side: 'right', hideTitle: false },
            },
            validation: { mode: 'on_submit', usePrecognition: false, endpoint: '', debounceMs: 300 },
            autosave: { enabled: false, driver: 'null', debounceMs: 50, endpoint: null, ttlHours: 72, pendingRestore: null },
            drafts: { enabled: false, activeDraftId: null, endpoint: null, availableDrafts: [] },
            initialValues: {},
            readOnlyValues: {},
            deprecatedFields: {},
            schema: [],
            actions: { position: 'footer', align: 'end', items: [] },
        };

        const fieldWithoutProps = makeCalculatedFieldSchema({
            path: '$.line_total',
            prefix: '€',
        });
        delete (fieldWithoutProps as { props?: Record<string, unknown> }).props;

        const RepeaterCalcProbe = defineComponent({
            setup() {
                provideRepeaterRow({
                    path: 'items.1',
                    index: 1,
                    row: { qty: 2 },
                    parent: null,
                });
                return () =>
                    h(CalculatedField, {
                        field: fieldWithoutProps,
                        modelValue: 1234.5,
                        id: 'fb-order-items-1-line_total',
                        errors: [],
                        disabled: false,
                        readonly: true,
                        required: false,
                        loading: false,
                        dependsOn: ['$.qty', '../discount', '$context.tax', 'items.*.x'],
                        format: { kind: 'number', decimals: 2 },
                    });
            },
        });

        const wrapper = mount(FormProvider, {
            props: { schema },
            slots: {
                default: () => h(RepeaterCalcProbe),
            },
        });

        const output = wrapper.find('output');
        expect(output.text()).toBe('€1.234,50');
        expect(output.attributes('for')).toBe('fb-order-items-1-qty fb-order-discount');

        wrapper.unmount();
    });
});

describe('useRepeaterCount', () => {
    beforeEach(() => {
        vi.useFakeTimers();
    });

    afterEach(() => {
        vi.useRealTimers();
    });

    const baseConfig: RepeaterCountFrom = {
        field: 'number_of_children',
        shrink: 'confirm_if_filled',
        debounceMs: 600,
    };

    it('debounces source changes by 600ms, evaluates immediately on blur, and grows silently', async () => {
        const source = ref<unknown>(1);
        const rows = ref<Array<Record<string, unknown>>>([{ name: 'Ada' }]);
        const onChanged = vi.fn();

        const { ctrl, dispose } = createRepeaterCountHarness({
            path: 'children',
            config: baseConfig,
            sourceValue: source,
            setSource: (v) => {
                source.value = v;
            },
            rows,
            setRows: (next) => {
                rows.value = next;
            },
            minItems: 0,
            maxItems: 10,
            createDefaultRow: () => ({ name: '' }),
            onChanged,
        });

        // Typing "1" then "3" within 600ms grows once directly to 3.
        source.value = 2;
        await nextTick();
        await vi.advanceTimersByTimeAsync(200);
        expect(rows.value).toHaveLength(1);

        source.value = 3;
        await nextTick();
        await vi.advanceTimersByTimeAsync(599);
        expect(rows.value).toHaveLength(1);

        await vi.advanceTimersByTimeAsync(1);
        expect(rows.value).toHaveLength(3);
        expect(rows.value[1]).toEqual({ name: '' });
        expect(rows.value[2]).toEqual({ name: '' });
        expect(onChanged).toHaveBeenCalledWith({
            path: 'children',
            from: 1,
            to: 3,
            confirmed: false,
        });

        // Blur flushes immediately without waiting 600ms.
        source.value = 5;
        await nextTick();
        expect(rows.value).toHaveLength(3);
        ctrl.onSourceBlur();
        expect(rows.value).toHaveLength(5);

        dispose();
    });

    it('shrinks pristine rows silently and requires confirmation for filled rows without re-triggering on Keep', async () => {
        const source = ref<unknown>(3);
        const rows = ref<Array<Record<string, unknown>>>([
            { name: 'Ada' },
            { name: 'Bob' },
            { name: '   ' },
        ]);

        const { ctrl, dispose } = createRepeaterCountHarness({
            path: 'children',
            config: baseConfig,
            sourceValue: source,
            setSource: (v) => {
                source.value = v;
            },
            rows,
            setRows: (next) => {
                rows.value = next;
            },
            createDefaultRow: () => ({ name: '' }),
            getItemLabel: (_row, index) => `Child ${index + 1}`,
        });

        // Trailing whitespace-only row is pristine/blank -> shrinks silently.
        source.value = 2;
        await nextTick();
        await vi.advanceTimersByTimeAsync(600);
        expect(ctrl.pendingShrink.value).toBeNull();
        expect(rows.value).toHaveLength(2);

        // Filled row "Child 2" requires confirmation.
        source.value = 1;
        await nextTick();
        await vi.advanceTimersByTimeAsync(600);
        expect(ctrl.pendingShrink.value).not.toBeNull();
        expect(ctrl.pendingShrink.value?.title).toBe('Remove 1 entry?');
        expect(ctrl.pendingShrink.value?.labels).toEqual(['Child 2']);
        expect(rows.value).toHaveLength(2);

        // Keep (cancelShrink) reverts source to 2 WITHOUT re-triggering shrink.
        expect(ctrl.cancelShrink()).toBe(true);
        expect(ctrl.pendingShrink.value).toBeNull();
        expect(source.value).toBe(2);
        await nextTick();
        await vi.advanceTimersByTimeAsync(1000);
        expect(ctrl.pendingShrink.value).toBeNull();
        expect(rows.value).toHaveLength(2);

        // Typing 1 again re-opens the dialog, and confirming removes from the end.
        source.value = 1;
        await nextTick();
        await vi.advanceTimersByTimeAsync(600);
        expect(ctrl.pendingShrink.value).not.toBeNull();

        expect(ctrl.confirmShrink()).toBe(true);
        expect(ctrl.pendingShrink.value).toBeNull();
        expect(rows.value).toEqual([{ name: 'Ada' }]);

        dispose();
    });

    it('bundles source change and grow/shrink into a single useFormHistory entry', async () => {
        const state = ref<Record<string, unknown>>({
            number_of_children: 1,
            children: [{ name: 'Ada' }],
        });

        const historyScope = effectScope();
        const history = historyScope.run(() =>
            useFormHistory({
                getSnapshot: () => state.value,
                applySnapshot: (snapshot) => {
                    state.value = snapshot;
                },
                debounceMs: 1000,
            }),
        );
        if (!history) {
            throw new Error('Failed to create history');
        }

        const { ctrl, dispose } = createRepeaterCountHarness({
            path: 'children',
            config: baseConfig,
            sourceValue: () => state.value.number_of_children,
            setSource: (v) => {
                state.value = { ...state.value, number_of_children: v };
            },
            rows: () => (state.value.children as Array<Record<string, unknown>>) ?? [],
            setRows: (next) => {
                state.value = { ...state.value, children: next };
            },
            createDefaultRow: () => ({ name: '' }),
            history: { recordImmediate: history.recordImmediate },
        });

        state.value = { ...state.value, number_of_children: 3 };
        history.record();
        await nextTick();
        await vi.advanceTimersByTimeAsync(600);

        expect(history.undoCount.value).toBe(1);
        expect(state.value.children).toHaveLength(3);

        // Single undo restores both source count and rows.
        expect(history.undo()).toBe(true);
        expect(state.value.number_of_children).toBe(1);
        expect(state.value.children).toEqual([{ name: 'Ada' }]);

        // Confirming shrink also commits one entry.
        state.value = {
            number_of_children: 2,
            children: [{ name: 'Ada' }, { name: 'Bob' }],
        };
        history.clear(state.value);
        state.value = { ...state.value, number_of_children: 1 };
        await nextTick();
        ctrl.flush();
        expect(ctrl.pendingShrink.value).not.toBeNull();
        ctrl.confirmShrink();
        expect(history.undoCount.value).toBe(1);
        expect(history.undo()).toBe(true);
        expect(state.value.number_of_children).toBe(2);
        expect(state.value.children).toHaveLength(2);

        dispose();
        historyScope.stop();
    });

    it('detects hydration excess without auto-shrinking and uses confirmation flow on resolveHydrationExcess()', () => {
        const source = ref<unknown>(1);
        const rows = ref<Array<Record<string, unknown>>>([
            { name: 'Ada' },
            { name: 'Bob' },
            { name: 'Cara' },
        ]);

        const { ctrl, dispose } = createRepeaterCountHarness({
            path: 'children',
            config: baseConfig,
            sourceValue: source,
            setSource: (v) => {
                source.value = v;
            },
            rows,
            setRows: (next) => {
                rows.value = next;
            },
            sourceLabel: 'Number of children',
            getItemLabel: (_row, index) => `Child ${index + 1}`,
        });

        expect(rows.value).toHaveLength(3);
        expect(ctrl.hydrationExcess.value).toEqual({
            path: 'children',
            currentCount: 3,
            targetCount: 1,
            excessCount: 2,
            sourceLabel: 'Number of children',
            message: "This section has 2 more entries than 'Number of children'.",
        });

        ctrl.resolveHydrationExcess();
        expect(ctrl.pendingShrink.value).not.toBeNull();
        expect(ctrl.pendingShrink.value?.labels).toEqual(['Child 2', 'Child 3']);

        ctrl.confirmShrink();
        expect(rows.value).toEqual([{ name: 'Ada' }]);
        expect(ctrl.hydrationExcess.value).toBeNull();

        dispose();
    });

    it('uses source="system" on mount hydration, preserves surviving row references, and ignores idle blur', async () => {
        const firstRow = { name: 'Ada' };
        const source = ref<unknown>(2);
        const rows = ref<Array<Record<string, unknown>>>([firstRow]);
        const setRowsCalls: Array<{ len: number; meta?: { source?: 'user' | 'system' } }> = [];
        const recordImmediate = vi.fn();

        const { ctrl, dispose } = createRepeaterCountHarness({
            path: 'children',
            config: baseConfig,
            sourceValue: source,
            setSource: (v) => {
                source.value = v;
            },
            rows,
            setRows: (next, meta) => {
                setRowsCalls.push({ len: next.length, meta });
                rows.value = next;
            },
            createDefaultRow: () => ({ name: '' }),
            history: { recordImmediate },
        });

        expect(setRowsCalls).toEqual([{ len: 2, meta: { source: 'system' } }]);
        expect(recordImmediate).not.toHaveBeenCalled();
        expect(toRaw(rows.value[0])).toBe(firstRow);

        // Idle blur with no pending debounce timer does not call setRows.
        ctrl.onSourceBlur();
        expect(setRowsCalls).toHaveLength(1);

        dispose();
    });
});
