import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import { defineComponent, h, nextTick } from 'vue';
import FieldPlayground, {
    type PlaygroundFieldEntry,
    type PlaygroundPayload,
} from '@/components/dev/FieldPlayground.vue';
import { createFormBuilder } from '@/plugin';
import type { FieldSchema } from '@/types';

function makeFieldSchema(overrides: Partial<FieldSchema> = {}): FieldSchema {
    return {
        nodeType: 'field',
        component: 'text',
        name: 'playground_text',
        path: 'playground_text',
        label: 'Sample Field',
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

function makePayload(fields?: PlaygroundFieldEntry[]): PlaygroundPayload {
    return {
        environment: 'testing',
        themes: ['default', 'minimal', 'bordered'],
        densities: ['compact', 'comfortable', 'spacious'],
        states: ['default', 'filled', 'disabled', 'readonly', 'loading', 'warning', 'error'],
        fields: fields ?? [
            {
                key: 'text',
                label: 'TextInput',
                className: 'Eidos\\Forms\\Fields\\TextInput',
                category: 'built_in',
                isSensitive: false,
                schema: makeFieldSchema({ component: 'text', name: 'pg_text', path: 'pg_text', label: 'Text' }),
                sampleValue: 'Hello world',
                states: ['default', 'filled', 'disabled', 'readonly', 'loading', 'warning', 'error'],
            },
            {
                key: 'password',
                label: 'PasswordInput',
                className: 'Eidos\\Forms\\Fields\\PasswordInput',
                category: 'built_in',
                isSensitive: true,
                schema: makeFieldSchema({ component: 'password', name: 'pg_pw', path: 'pg_pw', label: 'Password' }),
                sampleValue: 'TopSecret#123',
                states: ['default', 'filled', 'error'],
            },
            {
                key: 'custom_registered',
                label: 'CustomBadgeField',
                className: 'App\\Forms\\Fields\\CustomBadgeField',
                category: 'custom',
                isSensitive: false,
                schema: makeFieldSchema({ component: 'custom-badge', name: 'pg_custom', path: 'pg_custom', label: 'Badge' }),
                sampleValue: { __fb_enc: 'hidden-cipher' },
                states: ['default', 'filled'],
            },
            {
                key: 'custom_missing',
                label: 'UnregisteredField',
                className: 'App\\Forms\\Fields\\UnregisteredField',
                category: 'custom',
                isSensitive: false,
                schema: makeFieldSchema({ component: 'not-registered', name: 'pg_missing', path: 'pg_missing', label: 'Missing' }),
                sampleValue: 'x',
                states: ['default'],
            },
        ],
        registeredForms: [
            {
                key: 'contact-form',
                id: 'contact-form',
                version: 1,
                fieldCount: 5,
                deprecatedCount: 1,
            },
        ],
    };
}

const FakeCustomBadgeField = defineComponent({
    name: 'FakeCustomBadgeField',
    props: {
        modelValue: { type: [String, Object], default: null },
        id: { type: String, required: true },
    },
    setup(props) {
        return () => h('div', { 'data-slot': 'custom-badge-rendered', id: props.id }, 'Custom OK');
    },
});

describe('FieldPlayground', () => {
    it('renders built-in and custom fields, shows fallback badge for unregistered fields, and masks sensitive sample JSON', () => {
        const plugin = createFormBuilder({
            fields: {
                'custom-badge': FakeCustomBadgeField,
            },
        });

        const wrapper = mount(FieldPlayground, {
            props: { payload: makePayload() },
            global: { plugins: [plugin] },
        });

        expect(wrapper.find('[data-slot="playground-field-text"]').exists()).toBe(true);
        expect(wrapper.find('[data-slot="playground-field-password"]').exists()).toBe(true);
        expect(wrapper.find('[data-slot="custom-badge-rendered"]').exists()).toBe(true);

        const missingCard = wrapper.find('[data-slot="playground-field-custom_missing"]');
        expect(missingCard.find('[data-slot="playground-unregistered-badge"]').exists()).toBe(true);

        // Non-sensitive plaintext visible in sample JSON
        const textJson = wrapper
            .find('[data-slot="playground-field-text"] [data-slot="playground-sample-json"]')
            .text();
        expect(textJson).toContain('Hello world');

        // Sensitive field & encrypted envelope masked as [REDACTED]
        const pwJson = wrapper
            .find('[data-slot="playground-field-password"] [data-slot="playground-sample-json"]')
            .text();
        expect(pwJson).toBe('[REDACTED]');
        expect(wrapper.text()).not.toContain('TopSecret#123');

        const customJson = wrapper
            .find('[data-slot="playground-field-custom_registered"] [data-slot="playground-sample-json"]')
            .text();
        expect(customJson).toContain('[REDACTED]');
        expect(customJson).not.toContain('hidden-cipher');

        // Registered forms summary rendered
        expect(wrapper.text()).toContain('contact-form');
    });

    it('filters by search, category, and state, and supports empty-state reset', async () => {
        const wrapper = mount(FieldPlayground, {
            attachTo: document.body,
            props: { payload: makePayload() },
            global: { plugins: [createFormBuilder()] },
        });

        try {
            await wrapper.find('[data-slot="playground-category"]').setValue('custom');
            expect(wrapper.findAll('[data-playground-field]')).toHaveLength(2);

            await wrapper.find('[data-slot="playground-search"]').setValue('no-such-field-xyz');
            expect(wrapper.findAll('[data-playground-field]')).toHaveLength(0);
            expect(wrapper.text()).toContain('No fields match your current filters.');

            // Click explicit Reset filters button inside empty state and verify focus returns to search input
            const resetBtn = wrapper.findAll('button').find((b) => b.text() === 'Reset filters');
            expect(resetBtn).toBeDefined();
            await resetBtn!.trigger('click');
            await nextTick();
            expect(wrapper.findAll('[data-playground-field]')).toHaveLength(4);
            expect(document.activeElement).toBe(
                wrapper.find('[data-slot="playground-search"]').element,
            );

            await wrapper.find('[data-slot="playground-state-filter"]').setValue('error');
            const textStates = wrapper
                .find('[data-slot="playground-field-text"]')
                .findAll('[data-playground-state]');
            expect(textStates).toHaveLength(1);
            expect(textStates[0]?.attributes('data-playground-state')).toBe('error');

            // Verify every <th> in Registered Forms table has scope="col"
            const headers = wrapper.findAll('section[aria-label="Registered forms"] th');
            expect(headers.length).toBe(5);
            for (const th of headers) {
                expect(th.attributes('scope')).toBe('col');
            }
        } finally {
            wrapper.unmount();
        }
    });

    it('switches theme, density, and scoped dark preview without mutating documentElement', async () => {
        document.documentElement.classList.remove('dark');

        const wrapper = mount(FieldPlayground, {
            props: { payload: makePayload() },
            global: { plugins: [createFormBuilder()] },
        });

        const surface = wrapper.find('[data-slot="playground-preview-surface"]');
        expect(surface.attributes('data-theme-preset')).toBe('default');
        expect(surface.attributes('data-density')).toBe('comfortable');
        expect(surface.classes()).not.toContain('dark');

        const borderedBtn = wrapper.findAll('button').find((b) => b.text().toLowerCase() === 'bordered');
        const compactBtn = wrapper.findAll('button').find((b) => b.text().toLowerCase() === 'compact');
        expect(borderedBtn).toBeDefined();
        expect(compactBtn).toBeDefined();

        await borderedBtn!.trigger('click');
        await compactBtn!.trigger('click');
        await wrapper.find('[data-slot="playground-dark-toggle"]').trigger('click');

        expect(surface.attributes('data-theme-preset')).toBe('bordered');
        expect(surface.attributes('data-density')).toBe('compact');
        expect(surface.classes()).toContain('dark');
        expect(document.documentElement.classList.contains('dark')).toBe(false);
    });

    it('uses visible outline focus classes without bare outline-none on standalone select filters', () => {
        const wrapper = mount(FieldPlayground, {
            props: { payload: makePayload() },
            global: { plugins: [createFormBuilder()] },
        });

        for (const selector of [
            '[data-slot="playground-category"]',
            '[data-slot="playground-state-filter"]',
        ]) {
            const select = wrapper.get(selector);
            expect(select.classes()).toContain('focus-visible:outline-2');
            expect(select.classes()).toContain('focus-visible:outline-offset-2');
            expect(select.classes()).not.toContain('focus-visible:outline-none');
        }
    });
});
