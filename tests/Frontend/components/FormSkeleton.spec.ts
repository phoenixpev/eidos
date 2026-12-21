import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import FormSkeleton, { type SkeletonNodeHint } from '@/components/core/FormSkeleton.vue';
import type { ContainerSchema, FieldSchema, FormSchema } from '@/types';

function makeField(overrides: Partial<FieldSchema> = {}): FieldSchema {
    return {
        nodeType: 'field',
        component: 'text',
        name: 'field',
        path: 'field',
        label: 'Field',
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

function makeContainer(overrides: Partial<ContainerSchema> = {}): ContainerSchema {
    return {
        nodeType: 'container',
        component: 'section',
        name: 'section',
        path: 'section',
        label: 'Details',
        description: null,
        icon: null,
        columnSpan: null,
        columnStart: null,
        disabled: false,
        readonly: false,
        conditions: {
            visible: null,
            disabled: null,
            readonly: null,
        },
        props: {},
        children: [],
        ...overrides,
    };
}

function makeSchema(overrides: Partial<FormSchema> = {}): FormSchema {
    return {
        id: 'skeleton-form',
        version: 1,
        contextToken: 'tok',
        errorBag: 'default',
        mode: 'single_page',
        endpoint: { url: '/submit', method: 'POST' },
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
        validation: {
            mode: 'on_submit',
            usePrecognition: false,
            endpoint: '/precog',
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
        initialValues: {},
        readOnlyValues: {},
        deprecatedFields: {},
        schema: [],
        actions: { position: 'footer', align: 'end', items: [] },
        ...overrides,
    };
}

describe('FormSkeleton', () => {
    it('renders accessible default skeleton rows with reduced-motion pulse class', () => {
        const wrapper = mount(FormSkeleton, {
            props: { rows: 5, label: 'Loading account form' },
        });

        expect(wrapper.attributes('role')).toBe('status');
        expect(wrapper.attributes('aria-busy')).toBe('true');
        expect(wrapper.attributes('aria-label')).toBe('Loading account form');
        expect(wrapper.attributes('data-slot')).toBe('form-skeleton');
        expect(wrapper.classes()).toContain('motion-safe:animate-pulse');
        expect(wrapper.find('.sr-only').text()).toBe('Loading account form');
        expect(wrapper.findAll('[data-slot="form-skeleton-field"]')).toHaveLength(5);
        expect(wrapper.find('[data-slot="form-skeleton-actions"]').exists()).toBe(true);
    });

    it('hides actions in view mode and shows step pills in multi_step mode', () => {
        const viewWrapper = mount(FormSkeleton, {
            props: { mode: 'view' },
        });
        expect(viewWrapper.find('[data-slot="form-skeleton-actions"]').exists()).toBe(false);

        const wizardWrapper = mount(FormSkeleton, {
            props: { mode: 'multi_step', showSteps: true },
        });
        expect(wizardWrapper.find('[data-slot="form-skeleton-steps"]').exists()).toBe(true);
    });

    it('renders explicit layout hints for sections, tabs, repeaters, and field variants', () => {
        const layout: SkeletonNodeHint[] = [
            {
                kind: 'section',
                title: true,
                children: [
                    { kind: 'field', span: 6 },
                    { kind: 'field', span: 6, compact: true },
                    { kind: 'field', span: 12, tall: true },
                ],
            },
            {
                kind: 'tabs',
                tabCount: 3,
                children: [{ kind: 'field', span: 12 }],
            },
            {
                kind: 'repeater',
                rows: 2,
                columns: 3,
            },
        ];

        const wrapper = mount(FormSkeleton, {
            props: { layout, density: 'compact', gap: 2 },
        });

        expect(wrapper.attributes('data-density')).toBe('compact');
        expect(wrapper.findAll('[data-slot="form-skeleton-section"]')).toHaveLength(1);
        expect(wrapper.findAll('[data-slot="form-skeleton-tabs"]')).toHaveLength(1);
        expect(wrapper.findAll('[data-slot="form-skeleton-repeater"]')).toHaveLength(1);
        expect(wrapper.findAll('[data-slot="form-skeleton-repeater-row"]')).toHaveLength(2);
        expect(wrapper.findAll('[data-skeleton-kind="compact"]')).toHaveLength(1);
        expect(wrapper.findAll('[data-skeleton-kind="tall"]')).toHaveLength(1);
    });

    it('derives grid columns, steps, sections, tall/compact fields, and omits hidden fields from schema', () => {
        const schema = makeSchema({
            mode: 'multi_step',
            ui: {
                ...makeSchema().ui,
                density: 'spacious',
                columns: 12,
                gap: 6,
            },
            schema: [
                makeContainer({
                    component: 'step',
                    name: 'step_1',
                    path: 'step_1',
                    children: [
                        makeField({
                            name: 'secret_id',
                            path: 'secret_id',
                            component: 'hidden',
                        }),
                        makeField({
                            name: 'name',
                            path: 'name',
                            component: 'text',
                            columnSpan: { default: 12, md: 6 },
                        }),
                        makeField({
                            name: 'agree',
                            path: 'agree',
                            component: 'checkbox',
                            columnSpan: { default: 12, md: 6 },
                        }),
                        makeField({
                            name: 'bio',
                            path: 'bio',
                            component: 'textarea',
                            columnSpan: { default: 12 },
                        }),
                    ],
                }),
                makeContainer({
                    component: 'step',
                    name: 'step_2',
                    path: 'step_2',
                    children: [
                        makeField({ name: 'extra', path: 'extra', component: 'text' }),
                    ],
                }),
            ],
        });

        const wrapper = mount(FormSkeleton, { props: { schema } });

        expect(wrapper.attributes('data-density')).toBe('spacious');
        expect(wrapper.find('[data-slot="form-skeleton-steps"]').exists()).toBe(true);

        // Hidden field omitted; only step 1's 3 visible fields mirrored.
        const fields = wrapper.findAll('[data-slot="form-skeleton-field"]');
        expect(fields).toHaveLength(3);
        expect(fields[0]?.classes()).toContain('md:col-span-6');
        expect(fields[1]?.attributes('data-skeleton-kind')).toBe('compact');
        expect(fields[2]?.attributes('data-skeleton-kind')).toBe('tall');
    });
});
