import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import DateRangePickerField from '@/components/fields/DateRangePickerField.vue';
import DateTimePickerField from '@/components/fields/DateTimePickerField.vue';
import type { FieldSchema } from '@/types';

function makeField(overrides: Partial<FieldSchema> = {}): FieldSchema {
    return {
        nodeType: 'field',
        component: 'date-range',
        name: 'period',
        path: 'period',
        label: 'Period',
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
        ...overrides,
    };
}

describe('DateFields', () => {
    it('normalizes ISO-8601 timestamps to YYYY-MM-DD in DateRangePickerField date inputs', () => {
        const wrapper = mount(DateRangePickerField, {
            props: {
                field: makeField({
                    component: 'date-range',
                    name: 'stay',
                    path: 'stay',
                    label: 'Stay dates',
                }),
                modelValue: {
                    start: '2026-12-01T00:00:00.000000Z',
                    end: '2027-03-31T00:00:00.000000Z',
                },
                id: 'fb-demo-stay',
                errors: [],
                disabled: false,
                readonly: false,
                required: false,
                loading: false,
            },
        });

        const inputs = wrapper.findAll('input[type="date"]');
        expect(inputs).toHaveLength(2);
        expect(inputs.map((input) => (input.element as HTMLInputElement).value)).toEqual([
            '2026-12-01',
            '2027-03-31',
        ]);
        wrapper.unmount();
    });

    it('normalizes ISO-8601 timestamp to YYYY-MM-DDTHH:mm in DateTimePickerField with step=60', () => {
        const wrapper = mount(DateTimePickerField, {
            props: {
                field: makeField({
                    component: 'datetime',
                    name: 'meeting_at',
                    path: 'meeting_at',
                    label: 'Meeting time',
                    props: { step: 60 },
                }),
                modelValue: '2026-12-01T14:30:00.000000Z',
                id: 'fb-demo-meeting-at',
                errors: [],
                disabled: false,
                readonly: false,
                required: false,
                loading: false,
            },
        });

        const input = wrapper.get('input[type="datetime-local"]');
        expect((input.element as HTMLInputElement).value).toBe('2026-12-01T14:30');
        expect(input.attributes('step')).toBe('60');
        wrapper.unmount();
    });
});
