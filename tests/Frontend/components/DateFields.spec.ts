import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import DatePickerField from '@/components/fields/DatePickerField.vue';
import DateRangePickerField from '@/components/fields/DateRangePickerField.vue';
import DateTimePickerField from '@/components/fields/DateTimePickerField.vue';
import TimePickerField from '@/components/fields/TimePickerField.vue';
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

    it('binds min/max HTML attributes from PHP minDate/maxDate, minDateTime/maxDateTime, and minTime/maxTime prop keys', () => {
        const dateWrapper = mount(DatePickerField, {
            props: {
                field: makeField({
                    component: 'date',
                    name: 'due_date',
                    path: 'due_date',
                    label: 'Due date',
                    props: { minDate: '2026-01-01', maxDate: '2026-12-31' },
                }),
                modelValue: '2026-06-15',
                id: 'fb-demo-due-date',
                errors: [],
                disabled: false,
                readonly: false,
                required: false,
                loading: false,
            },
        });
        const dateInput = dateWrapper.get('input[type="date"]');
        expect(dateInput.attributes('min')).toBe('2026-01-01');
        expect(dateInput.attributes('max')).toBe('2026-12-31');
        dateWrapper.unmount();

        const rangeWrapper = mount(DateRangePickerField, {
            props: {
                field: makeField({
                    component: 'date-range',
                    name: 'window',
                    path: 'window',
                    label: 'Window',
                    props: {
                        minDate: '2026-01-01T00:00:00Z',
                        maxDate: '2026-12-31T23:59:59Z',
                    },
                }),
                modelValue: { start: '2026-02-01', end: '2026-02-10' },
                id: 'fb-demo-window',
                errors: [],
                disabled: false,
                readonly: false,
                required: false,
                loading: false,
            },
        });
        const rangeInputs = rangeWrapper.findAll('input[type="date"]');
        expect(rangeInputs).toHaveLength(2);
        expect(rangeInputs[0]?.attributes('min')).toBe('2026-01-01');
        expect(rangeInputs[0]?.attributes('max')).toBe('2026-02-10');
        expect(rangeInputs[1]?.attributes('min')).toBe('2026-02-01');
        expect(rangeInputs[1]?.attributes('max')).toBe('2026-12-31');
        rangeWrapper.unmount();

        const emptyRangeWrapper = mount(DateRangePickerField, {
            props: {
                field: makeField({
                    component: 'date-range',
                    name: 'empty_window',
                    path: 'empty_window',
                    label: 'Empty Window',
                    props: {
                        minDate: '2026-01-01T00:00:00Z',
                        maxDate: '2026-12-31T23:59:59Z',
                    },
                }),
                modelValue: null,
                id: 'fb-demo-empty-window',
                errors: [],
                disabled: false,
                readonly: false,
                required: false,
                loading: false,
            },
        });
        const emptyRangeInputs = emptyRangeWrapper.findAll('input[type="date"]');
        expect(emptyRangeInputs).toHaveLength(2);
        for (const input of emptyRangeInputs) {
            expect(input.attributes('min')).toBe('2026-01-01');
            expect(input.attributes('max')).toBe('2026-12-31');
        }
        emptyRangeWrapper.unmount();

        const dateTimeWrapper = mount(DateTimePickerField, {
            props: {
                field: makeField({
                    component: 'datetime',
                    name: 'starts_at',
                    path: 'starts_at',
                    label: 'Starts at',
                    props: {
                        minDateTime: '2026-01-01T08:00:30Z',
                        maxDateTime: '2026-12-31T18:30:45Z',
                        step: 60,
                    },
                }),
                modelValue: '2026-12-01T14:30:45.000000Z',
                id: 'fb-demo-starts-at',
                errors: [],
                disabled: false,
                readonly: false,
                required: false,
                loading: false,
            },
        });
        const dateTimeInput = dateTimeWrapper.get('input[type="datetime-local"]');
        expect(dateTimeInput.attributes('min')).toBe('2026-01-01T08:00');
        expect(dateTimeInput.attributes('max')).toBe('2026-12-31T18:30');
        expect((dateTimeInput.element as HTMLInputElement).value).toBe('2026-12-01T14:30');
        dateTimeWrapper.unmount();

        const timeWrapper = mount(TimePickerField, {
            props: {
                field: makeField({
                    component: 'time',
                    name: 'open_at',
                    path: 'open_at',
                    label: 'Open at',
                    props: { minTime: '09:00', maxTime: '17:30' },
                }),
                modelValue: '10:00',
                id: 'fb-demo-open-at',
                errors: [],
                disabled: false,
                readonly: false,
                required: false,
                loading: false,
            },
        });
        const timeInput = timeWrapper.get('input[type="time"]');
        expect(timeInput.attributes('min')).toBe('09:00');
        expect(timeInput.attributes('max')).toBe('17:30');
        timeWrapper.unmount();
    });

    it('preserves seconds in DateTimePickerField when step is sub-minute (step=1)', () => {
        const wrapper = mount(DateTimePickerField, {
            props: {
                field: makeField({
                    component: 'datetime',
                    name: 'logged_at',
                    path: 'logged_at',
                    label: 'Logged at',
                    props: {
                        minDateTime: '2026-01-01T08:00:15Z',
                        maxDateTime: '2026-12-31T18:30:59Z',
                        step: 1,
                    },
                }),
                modelValue: '2026-12-01T14:30:45.000000Z',
                id: 'fb-demo-logged-at',
                errors: [],
                disabled: false,
                readonly: false,
                required: false,
                loading: false,
            },
        });

        const input = wrapper.get('input[type="datetime-local"]');
        expect((input.element as HTMLInputElement).value).toBe('2026-12-01T14:30:45');
        expect(input.attributes('min')).toBe('2026-01-01T08:00:15');
        expect(input.attributes('max')).toBe('2026-12-31T18:30:59');
        expect(input.attributes('step')).toBe('1');
        wrapper.unmount();
    });
});
