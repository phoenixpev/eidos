import { mount, type VueWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it } from 'vitest';
import { h, nextTick } from 'vue';
import FormProvider from '@/components/core/FormProvider.vue';
import CheckboxField from '@/components/fields/CheckboxField.vue';
import FieldWrapper from '@/components/fields/shared/FieldWrapper.vue';
import { DATA_SLOT } from '@/registry/constants';
import type { ActionableErrorPayload, FieldSchema, FormSchema } from '@/types';

function makeField(overrides: Partial<FieldSchema> = {}): FieldSchema {
    return {
        nodeType: 'field',
        component: 'checkbox',
        name: 'consent',
        path: 'consent',
        label: 'I agree',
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

function makeSchema(overrides: Partial<FormSchema> = {}): FormSchema {
    return {
        id: 'checkbox-field-test',
        version: 1,
        contextToken: 'ctx-checkbox-test',
        errorBag: 'checkbox-field-test',
        mode: 'single_page',
        endpoint: { url: '/forms/consent', method: 'POST' },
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
            wizardNavigation: 'free',
            errorDisplay: { strategy: 'all', placement: 'inline' },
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
        initialValues: {},
        readOnlyValues: {},
        deprecatedFields: {},
        schema: [],
        actions: {
            position: 'footer',
            align: 'end',
            items: [],
        },
        ...overrides,
    };
}

describe('CheckboxField', () => {
    const wrappers: VueWrapper[] = [];

    function track<T extends VueWrapper>(wrapper: T): T {
        wrappers.push(wrapper);
        return wrapper;
    }

    afterEach(() => {
        wrappers.splice(0).forEach((w) => w.unmount());
    });

    it('renders consentText visibly and links its id via aria-describedby', () => {
        const wrapper = track(
            mount(CheckboxField, {
                props: {
                    field: makeField({
                        props: {
                            description: 'Required to continue.',
                            consentText: 'You agree to our privacy policy.',
                        },
                    }),
                    modelValue: false,
                    id: 'fb-consent',
                    errors: [],
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
            }),
        );

        const consentEl = wrapper.get('[data-slot="checkbox-consent-text"]');
        expect(consentEl.text()).toBe('You agree to our privacy policy.');
        expect(consentEl.attributes('id')).toBe('fb-consent-consent-text');

        const checkbox = wrapper.get('[data-slot="field-input"]');
        expect(checkbox.attributes('aria-describedby')).toBe(
            'fb-consent-description fb-consent-consent-text',
        );
    });

    it('interpolates {{ ... }} placeholders in consentText reactively from form runtime values', async () => {
        const field = makeField({
            props: {
                consentText: 'I accept {{ terms_label }}',
            },
        });

        const wrapper = track(
            mount(FormProvider, {
                props: {
                    schema: makeSchema({
                        initialValues: { terms_label: 'Terms v2' },
                        schema: [
                            makeField({
                                component: 'text',
                                name: 'terms_label',
                                path: 'terms_label',
                                label: 'Terms label',
                            }),
                            field,
                        ],
                    }),
                },
                slots: {
                    default: () =>
                        h(CheckboxField, {
                            field,
                            modelValue: false,
                            id: 'fb-consent',
                            errors: [],
                            disabled: false,
                            readonly: false,
                            required: false,
                            loading: false,
                        }),
                },
            }),
        );

        await nextTick();
        expect(wrapper.get('[data-slot="checkbox-consent-text"]').text()).toBe(
            'I accept Terms v2',
        );
        expect(wrapper.get('[data-slot="field-input"]').attributes('aria-describedby')).toBe(
            'fb-consent-consent-text',
        );

        wrapper.vm.runtime.setValue('terms_label', 'Terms v3');
        await nextTick();
        expect(wrapper.get('[data-slot="checkbox-consent-text"]').text()).toBe(
            'I accept Terms v3',
        );
    });

    it('omits consentText element and dangling aria-describedby when empty or whitespace-only, including after interpolation', async () => {
        for (const consentText of ['', '   \t\n  ']) {
            const wrapper = track(
                mount(CheckboxField, {
                    props: {
                        field: makeField({ props: { consentText } }),
                        modelValue: false,
                        id: 'fb-consent-empty',
                        errors: [],
                        disabled: false,
                        readonly: false,
                        required: false,
                        loading: false,
                    },
                }),
            );

            expect(wrapper.find('[data-slot="checkbox-consent-text"]').exists()).toBe(false);
            expect(
                wrapper.get('[data-slot="field-input"]').attributes('aria-describedby'),
            ).toBeUndefined();
            wrapper.unmount();
        }

        const field = makeField({
            props: {
                consentText: '{{ dynamic_consent }}',
            },
        });

        const wrapper = track(
            mount(FormProvider, {
                props: {
                    schema: makeSchema({
                        initialValues: { dynamic_consent: 'Read carefully' },
                        schema: [
                            makeField({
                                component: 'text',
                                name: 'dynamic_consent',
                                path: 'dynamic_consent',
                                label: 'Dynamic consent',
                            }),
                            field,
                        ],
                    }),
                },
                slots: {
                    default: () =>
                        h(CheckboxField, {
                            field,
                            modelValue: false,
                            id: 'fb-consent-dyn',
                            errors: [],
                            disabled: false,
                            readonly: false,
                            required: false,
                            loading: false,
                        }),
                },
            }),
        );

        await nextTick();
        expect(wrapper.get('[data-slot="checkbox-consent-text"]').text()).toBe('Read carefully');
        expect(wrapper.get('[data-slot="field-input"]').attributes('aria-describedby')).toBe(
            'fb-consent-dyn-consent-text',
        );

        wrapper.vm.runtime.setValue('dynamic_consent', '   ');
        await nextTick();
        expect(wrapper.find('[data-slot="checkbox-consent-text"]').exists()).toBe(false);
        expect(
            wrapper.get('[data-slot="field-input"]').attributes('aria-describedby'),
        ).toBeUndefined();
    });

    it('forwards warnings, positive, info, and actionableErrors to FieldWrapper', async () => {
        const actionableErrors: ActionableErrorPayload[] = [
            {
                message: 'You must accept the terms.',
                action: { label: 'Read terms', url: '/terms', method: 'get' },
            },
        ];

        const wrapper = track(
            mount(CheckboxField, {
                props: {
                    field: makeField(),
                    modelValue: false,
                    id: 'fb-consent-feedback',
                    errors: [],
                    warnings: ['Double-check consent.'],
                    positiveMessage: 'Ready to submit.',
                    infoMessage: 'Policy v2 applies.',
                    actionableErrors,
                    disabled: false,
                    readonly: false,
                    required: false,
                    loading: false,
                },
            }),
        );

        const fieldWrapper = wrapper.findComponent(FieldWrapper);
        expect(fieldWrapper.props('warnings')).toEqual(['Double-check consent.']);
        expect(fieldWrapper.props('positive')).toBe('Ready to submit.');
        expect(fieldWrapper.props('info')).toBe('Policy v2 applies.');
        expect(fieldWrapper.props('actionableErrors')).toEqual(actionableErrors);

        expect(wrapper.attributes('data-state')).toBe('warning');
        expect(wrapper.get(`[data-slot="${DATA_SLOT.fieldWarning}"]`).text()).toContain(
            'Double-check consent.',
        );
        expect(wrapper.get(`[data-slot="${DATA_SLOT.fieldInfo}"]`).text()).toContain(
            'Policy v2 applies.',
        );
        expect(wrapper.find(`[data-slot="${DATA_SLOT.fieldPositive}"]`).exists()).toBe(false);

        await wrapper.setProps({ warnings: [] });
        expect(wrapper.attributes('data-state')).toBe('valid');
        expect(wrapper.get(`[data-slot="${DATA_SLOT.fieldPositive}"]`).text()).toBe(
            'Ready to submit.',
        );

        await wrapper.setProps({ errors: ['You must accept the terms.'] });
        expect(wrapper.attributes('data-state')).toBe('invalid');
        expect(wrapper.get('a[href="/terms"]').text()).toBe('Read terms');
        expect(wrapper.find(`[data-slot="${DATA_SLOT.fieldWarning}"]`).exists()).toBe(false);
        expect(wrapper.find(`[data-slot="${DATA_SLOT.fieldPositive}"]`).exists()).toBe(false);
        expect(wrapper.find(`[data-slot="${DATA_SLOT.fieldInfo}"]`).exists()).toBe(false);
    });
});
