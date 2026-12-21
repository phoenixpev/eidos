import { mount, type VueWrapper } from '@vue/test-utils';
import { defineComponent, h, nextTick } from 'vue';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import FormNode from '@/components/core/FormNode.vue';
import FormProvider from '@/components/core/FormProvider.vue';
import FormWizard from '@/components/core/FormWizard.vue';
import { useFormRuntime } from '@/composables/context';
import {
    escapeCssAttrValue,
    useFieldSpotlight,
    type UseFieldSpotlightReturn,
} from '@/composables/useFieldSpotlight';
import type { ContainerSchema, FieldSchema, FormSchema } from '@/types';

function makeField(name: string, label: string, path = name): FieldSchema {
    return {
        nodeType: 'field',
        component: 'text',
        name,
        path,
        label,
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
    };
}

function makeNestedSchema(): FormSchema {
    const step1: ContainerSchema = {
        nodeType: 'container',
        component: 'step',
        name: 'profile',
        path: 'profile',
        label: 'Profile',
        description: null,
        icon: null,
        columnSpan: { default: 12 },
        columnStart: null,
        disabled: false,
        readonly: false,
        conditions: { visible: null, disabled: null, readonly: null },
        props: {},
        children: [makeField('full_name', 'Full Name')],
    };

    const step2: ContainerSchema = {
        nodeType: 'container',
        component: 'step',
        name: 'settings',
        path: 'settings',
        label: 'Settings',
        description: null,
        icon: null,
        columnSpan: { default: 12 },
        columnStart: null,
        disabled: false,
        readonly: false,
        conditions: { visible: null, disabled: null, readonly: null },
        props: {},
        children: [
            {
                nodeType: 'container',
                component: 'tabs',
                name: 'settings_tabs',
                path: 'settings_tabs',
                label: 'Settings Tabs',
                description: null,
                icon: null,
                columnSpan: { default: 12 },
                columnStart: null,
                disabled: false,
                readonly: false,
                conditions: { visible: null, disabled: null, readonly: null },
                props: { activeTab: 'general' },
                children: [
                    {
                        nodeType: 'container',
                        component: 'tab',
                        name: 'general',
                        path: 'general',
                        label: 'General',
                        description: null,
                        icon: null,
                        columnSpan: { default: 12 },
                        columnStart: null,
                        disabled: false,
                        readonly: false,
                        conditions: { visible: null, disabled: null, readonly: null },
                        props: {},
                        children: [makeField('locale', 'Locale')],
                    },
                    {
                        nodeType: 'container',
                        component: 'tab',
                        name: 'billing',
                        path: 'billing',
                        label: 'Billing',
                        description: null,
                        icon: null,
                        columnSpan: { default: 12 },
                        columnStart: null,
                        disabled: false,
                        readonly: false,
                        conditions: { visible: null, disabled: null, readonly: null },
                        props: {},
                        children: [
                            {
                                nodeType: 'container',
                                component: 'section',
                                name: 'tax_section',
                                path: 'tax_section',
                                label: 'Tax Details',
                                description: null,
                                icon: null,
                                columnSpan: { default: 12 },
                                columnStart: null,
                                disabled: false,
                                readonly: false,
                                conditions: { visible: null, disabled: null, readonly: null },
                                props: { collapsible: true, collapsed: true },
                                children: [makeField('tax_id', 'Tax ID', 'billing.tax_id')],
                            },
                        ],
                    },
                ],
            },
        ],
    };

    return {
        id: 'spotlight-form',
        version: 1,
        contextToken: 'tok_spot',
        errorBag: 'spotlight-form',
        mode: 'multi_step',
        endpoint: { url: '/save', method: 'POST' },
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
            wizardNavigation: 'free',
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
            full_name: '',
            locale: 'en',
            billing: { tax_id: '' },
        },
        readOnlyValues: {},
        deprecatedFields: {},
        schema: [step1, step2],
        actions: { position: 'footer', align: 'end', items: [] },
    };
}

async function flush(): Promise<void> {
    await Promise.resolve();
    await nextTick();
    await Promise.resolve();
    await nextTick();
    await Promise.resolve();
    await nextTick();
}

describe('useFieldSpotlight', () => {
    const wrappers: VueWrapper[] = [];
    const scrollIntoViewMock = vi.fn();

    function track<T extends VueWrapper>(wrapper: T): T {
        wrappers.push(wrapper);
        return wrapper;
    }

    beforeEach(() => {
        vi.useFakeTimers();
        scrollIntoViewMock.mockClear();
        HTMLElement.prototype.scrollIntoView = scrollIntoViewMock;
        window.history.replaceState({}, '', '/settings');
    });

    afterEach(() => {
        wrappers.splice(0).forEach((w) => w.unmount());
        vi.useRealTimers();
        window.history.replaceState({}, '', '/');
        document.body.innerHTML = '';
    });

    it('escapes selector payloads safely even without CSS.escape', () => {
        const originalCss = globalThis.CSS;
        vi.stubGlobal('CSS', undefined);
        try {
            const escaped = escapeCssAttrValue('a"]);alert(1);//');
            expect(escaped).not.toContain('"]');
            expect(escaped).toContain('\\"\\]\\)');
        } finally {
            vi.stubGlobal('CSS', originalCss);
        }
    });

    it('auto-switches Step, activates Tab, expands collapsed Section, scrolls, focuses, and highlights from ?focus=', async () => {
        window.history.replaceState({}, '', '/settings?focus=billing.tax_id');
        let spotlightCtrl!: UseFieldSpotlightReturn;

        const SpotlightHost = defineComponent({
            setup() {
                const runtime = useFormRuntime();
                spotlightCtrl = useFieldSpotlight({
                    runtime,
                    highlightDurationMs: 2000,
                });
                return () => h(FormWizard);
            },
        });

        const mounted = track(
            mount(
                {
                    components: { FormProvider, SpotlightHost },
                    props: { schema: { type: Object, required: true } },
                    template: `
                        <FormProvider :schema="schema">
                            <SpotlightHost />
                        </FormProvider>
                    `,
                },
                {
                    props: { schema: makeNestedSchema() },
                    attachTo: document.body,
                },
            ),
        );

        await flush();

        const taxInput = mounted.get<HTMLInputElement>('input[name="billing.tax_id"]');
        const fieldWrapper = taxInput.element.closest<HTMLElement>('[data-slot="field-wrapper"]');
        const sectionEl = mounted.get<HTMLElement>('[data-slot="section"]');

        expect(mounted.findComponent(FormProvider).vm.runtime.activeStep.value).toBe('settings');
        expect(sectionEl.attributes('data-state')).toBe('open');
        expect(fieldWrapper?.getAttribute('data-spotlight')).toBe('true');
        expect(spotlightCtrl.activeSpotlightPath.value).toBe('billing.tax_id');
        expect(scrollIntoViewMock).toHaveBeenCalled();
        expect(document.activeElement).toBe(taxInput.element);
        expect(fieldWrapper?.style.scrollMarginTop).not.toBe('');
        expect(fieldWrapper?.style.scrollMarginBottom).not.toBe('');

        // Highlight clears after duration
        await vi.advanceTimersByTimeAsync(2000);
        await flush();
        expect(fieldWrapper?.getAttribute('data-spotlight')).toBeNull();
        expect(spotlightCtrl.activeSpotlightPath.value).toBeNull();
    });

    it('rejects malicious, prototype-pollution, and unknown paths before querying DOM', async () => {
        let spotlightCtrl!: UseFieldSpotlightReturn;

        const SpotlightHost = defineComponent({
            setup() {
                const runtime = useFormRuntime();
                spotlightCtrl = useFieldSpotlight({ runtime, queryParam: null });
                return () => h(FormNode, { node: runtime.schema.value.schema[0]! });
            },
        });

        track(
            mount(
                {
                    components: { FormProvider, SpotlightHost },
                    props: { schema: { type: Object, required: true } },
                    template: `
                        <FormProvider :schema="schema">
                            <SpotlightHost />
                        </FormProvider>
                    `,
                },
                {
                    props: { schema: makeNestedSchema() },
                    attachTo: document.body,
                },
            ),
        );
        await flush();

        const querySpy = vi.spyOn(document, 'querySelector');

        expect(await spotlightCtrl.spotlight('"]);alert(1);//')).toBe(false);
        expect(await spotlightCtrl.spotlight('__proto__.polluted')).toBe(false);
        expect(await spotlightCtrl.spotlight('constructor.prototype')).toBe(false);
        expect(await spotlightCtrl.spotlight('unknown_field')).toBe(false);
        expect(await spotlightCtrl.spotlight('a'.repeat(300))).toBe(false);
        expect(querySpy).not.toHaveBeenCalled();
    });

    it('jumps to step 2 in a linear per_step wizard even when step 1 has an empty required field', async () => {
        const linearSchema = makeNestedSchema();
        linearSchema.ui.wizardNavigation = 'linear';
        linearSchema.validation.mode = 'per_step';
        const step1 = linearSchema.schema[0];
        if (step1 && step1.nodeType === 'container' && step1.children[0]?.nodeType === 'field') {
            step1.children[0].required = true;
        }
        window.history.replaceState({}, '', '/settings?focus=billing.tax_id');

        const SpotlightHost = defineComponent({
            setup() {
                const runtime = useFormRuntime();
                useFieldSpotlight({ runtime, highlightDurationMs: 2000 });
                return () => h(FormWizard);
            },
        });

        const mounted = track(
            mount(
                {
                    components: { FormProvider, SpotlightHost },
                    props: { schema: { type: Object, required: true } },
                    template: `
                        <FormProvider :schema="schema">
                            <SpotlightHost />
                        </FormProvider>
                    `,
                },
                {
                    props: { schema: linearSchema },
                    attachTo: document.body,
                },
            ),
        );
        await flush();

        expect(mounted.findComponent(FormProvider).vm.runtime.activeStep.value).toBe('settings');
        expect(document.activeElement).toBe(mounted.get('input[name="billing.tax_id"]').element);
    });

    it('attaches and cleans up tabindex="-1" on fallback scrollTarget for disabled non-section fields and ignores sr-only inputs', async () => {
        const schema = makeNestedSchema();
        const step1 = schema.schema[0];
        if (step1 && step1.nodeType === 'container' && step1.children[0]?.nodeType === 'field') {
            step1.children[0].disabled = true;
        }
        let spotlightCtrl!: UseFieldSpotlightReturn;

        const SpotlightHost = defineComponent({
            setup() {
                const runtime = useFormRuntime();
                spotlightCtrl = useFieldSpotlight({ runtime, queryParam: null });
                return () => h(FormNode, { node: runtime.schema.value.schema[0]! });
            },
        });

        const mounted = track(
            mount(
                {
                    components: { FormProvider, SpotlightHost },
                    props: { schema: { type: Object, required: true } },
                    template: `
                        <FormProvider :schema="schema">
                            <SpotlightHost />
                        </FormProvider>
                    `,
                },
                {
                    props: { schema },
                    attachTo: document.body,
                },
            ),
        );
        await flush();

        const wrapperEl = mounted.get('[data-slot="field-wrapper"]').element as HTMLElement;
        const srOnlyProbe = document.createElement('input');
        srOnlyProbe.className = 'sr-only';
        wrapperEl.appendChild(srOnlyProbe);

        expect(await spotlightCtrl.spotlight('full_name')).toBe(true);
        expect(document.activeElement).not.toBe(srOnlyProbe);
        expect(document.activeElement).toBe(wrapperEl);
        expect(wrapperEl.getAttribute('tabindex')).toBe('-1');

        spotlightCtrl.clearSpotlight();
        expect(wrapperEl.getAttribute('tabindex')).toBeNull();
    });
});
