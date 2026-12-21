import { mount, type VueWrapper } from '@vue/test-utils';
import { defineComponent, h, nextTick, type PropType } from 'vue';
import { afterEach, describe, expect, it, vi } from 'vitest';
import FormProvider from '@/components/core/FormProvider.vue';
import FormRenderer from '@/components/core/FormRenderer.vue';
import AlertElement from '@/components/fields/display/AlertElement.vue';
import HeadingElement from '@/components/fields/display/HeadingElement.vue';
import ParagraphElement from '@/components/fields/display/ParagraphElement.vue';
import SummaryElement from '@/components/fields/display/SummaryElement.vue';
import FieldWrapper from '@/components/fields/shared/FieldWrapper.vue';
import FieldsetLayout from '@/components/layouts/FieldsetLayout.vue';
import GroupLayout from '@/components/layouts/GroupLayout.vue';
import SectionLayout from '@/components/layouts/SectionLayout.vue';
import StepLayout from '@/components/layouts/StepLayout.vue';
import TabsLayout from '@/components/layouts/TabsLayout.vue';
import { provideRepeaterRow } from '@/composables/context';
import type {
    ContainerSchema,
    DisplaySchema,
    FieldSchema,
    FormSchema,
    RepeaterRowScope,
    SchemaNode,
} from '@/types';

const XSS_SCRIPT = '<script>alert(1)</script>';
const XSS_IMG = '<img src=x onerror=alert(1)>';
const TEMPLATE_INJECTION = '{{ other_secret }}';
const OTHER_SECRET_VALUE = 'TOP_SECRET_LEAK_99';
const PASSWORD_VALUE = 's3cr3t-pw-42';
const SENSITIVE_VALUE = 'sk_live_secret_token';

const RepeaterRowProvider = defineComponent({
    name: 'RepeaterRowProvider',
    props: {
        scope: {
            type: Object as PropType<RepeaterRowScope>,
            required: true,
        },
    },
    setup(providerProps, { slots }) {
        provideRepeaterRow(() => providerProps.scope);
        return () => slots.default?.();
    },
});

function makeField(overrides: Partial<FieldSchema> = {}): FieldSchema {
    return {
        nodeType: 'field',
        component: 'text',
        name: 'company',
        path: 'company',
        label: 'Company',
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

function makeDisplay(
    component: string,
    props: Record<string, unknown>,
    overrides: Partial<DisplaySchema> = {},
): DisplaySchema {
    return {
        nodeType: 'display',
        component,
        name: `${component}_node`,
        path: `${component}_node`,
        columnSpan: { default: 12 },
        conditions: { visible: null },
        overrides: [],
        props,
        ...overrides,
    };
}

function makeContainer(
    component: string,
    overrides: Partial<ContainerSchema> = {},
): ContainerSchema {
    return {
        nodeType: 'container',
        component,
        name: `${component}_node`,
        path: `${component}_node`,
        label: null,
        description: null,
        icon: null,
        columnSpan: { default: 12 },
        columnStart: null,
        disabled: false,
        readonly: false,
        conditions: { visible: null, disabled: null, readonly: null },
        props: {},
        children: [],
        ...overrides,
    };
}

function makeSchema(overrides: Partial<FormSchema> = {}): FormSchema {
    const defaultNodes: SchemaNode[] = [
        makeField({ name: 'company', path: 'company', label: 'Company' }),
        makeField({ name: 'note', path: 'note', label: 'Note for {{ company }}' }),
        makeField({ name: 'other_secret', path: 'other_secret', label: 'Other Secret' }),
        makeField({
            name: 'password',
            path: 'password',
            component: 'password',
            label: 'Password',
        }),
        makeField({
            name: 'api_key',
            path: 'api_key',
            label: 'API Key',
            props: { sensitive: true },
        }),
        makeField({ name: 'qty', path: 'qty', component: 'number', label: 'Quantity' }),
        makeField({ name: 'price', path: 'price', component: 'number', label: 'Price' }),
    ];

    return {
        id: 'answer-piping-ui-test',
        version: 1,
        contextToken: 'tok_pipe',
        errorBag: 'answer-piping-ui-test',
        mode: 'single_page',
        endpoint: { url: '/submit', method: 'POST' },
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
            company: XSS_SCRIPT,
            note: `${XSS_IMG} ${TEMPLATE_INJECTION}`,
            other_secret: OTHER_SECRET_VALUE,
            password: PASSWORD_VALUE,
            api_key: SENSITIVE_VALUE,
            qty: 2,
            price: 15,
        },
        readOnlyValues: {},
        deprecatedFields: {},
        schema: defaultNodes,
        computedVariables: [
            {
                name: 'total',
                expression: 'qty * price',
                ast: {
                    type: 'binary',
                    op: '*',
                    left: { type: 'ref', path: 'qty' },
                    right: { type: 'ref', path: 'price' },
                },
                dependencies: { fields: ['qty', 'price'], variables: [] },
            },
        ],
        actions: {
            position: 'footer',
            align: 'end',
            items: [],
        },
        ...overrides,
    };
}

function expectNoInjectedHtml(wrapper: VueWrapper): void {
    expect(wrapper.findAll('script')).toHaveLength(0);
    expect(wrapper.findAll('img')).toHaveLength(0);
}

async function flush(): Promise<void> {
    await Promise.resolve();
    await nextTick();
    await Promise.resolve();
}

describe('Answer Piping UI components', () => {
    const wrappers: VueWrapper[] = [];

    function track<T extends VueWrapper>(wrapper: T): T {
        wrappers.push(wrapper);
        return wrapper;
    }

    afterEach(() => {
        wrappers.splice(0).forEach((w) => w.unmount());
        document.body.innerHTML = '';
        vi.unstubAllGlobals();
    });

    describe('standalone mounting without FormProvider', () => {
        it('renders raw template strings unchanged across all display elements', () => {
            const alertWrapper = track(
                mount(AlertElement, {
                    props: {
                        node: makeDisplay('alert', {
                            title: 'Alert for {{ company }}',
                            body: 'Total: {{ $total | currency:USD }}',
                        }),
                    },
                }),
            );
            expect(alertWrapper.text()).toContain('Alert for {{ company }}');
            expect(alertWrapper.text()).toContain('Total: {{ $total | currency:USD }}');
            expectNoInjectedHtml(alertWrapper);

            const headingWrapper = track(
                mount(HeadingElement, {
                    props: {
                        node: makeDisplay('heading', {
                            text: 'Heading for {{ company }}',
                            description: 'Secret: {{ password }}',
                        }),
                    },
                }),
            );
            expect(headingWrapper.get('h2').text()).toBe('Heading for {{ company }}');
            expect(headingWrapper.get('p').text()).toBe('Secret: {{ password }}');
            expectNoInjectedHtml(headingWrapper);

            const paragraphWrapper = track(
                mount(ParagraphElement, {
                    props: {
                        node: makeDisplay('paragraph', {
                            text: 'Hello {{ company | upper }}!',
                        }),
                    },
                }),
            );
            expect(paragraphWrapper.get('p').text()).toBe('Hello {{ company | upper }}!');
            expectNoInjectedHtml(paragraphWrapper);

            const summaryWrapper = track(
                mount(SummaryElement, {
                    props: {
                        node: makeDisplay('summary', {
                            title: 'Summary for {{ company }}',
                            emptyMessage: 'Nothing yet for {{ company }}',
                        }),
                    },
                }),
            );
            expect(summaryWrapper.get('h3').text()).toBe('Summary for {{ company }}');
            expect(summaryWrapper.get('p').text()).toBe('Nothing yet for {{ company }}');
            expectNoInjectedHtml(summaryWrapper);
        });
    });

    describe('display elements inside FormProvider', () => {
        it('renders AlertElement with plain-text escaping, single-pass non-recursion, redaction, and reactivity', async () => {
            const node = makeDisplay('alert', {
                variant: 'info',
                title: 'Company: {{ company }} | PW: {{ password | fallback:"HIDDEN" }}',
                body: 'Note: {{ note }} | Key: {{ api_key }} | RawPW: {{ password }} | Total: {{ $total | currency:USD }}',
            });

            const wrapper = track(
                mount(FormProvider, {
                    attachTo: document.body,
                    props: { schema: makeSchema() },
                    slots: { default: () => h(AlertElement, { node }) },
                }),
            );
            await flush();

            expectNoInjectedHtml(wrapper);
            const text = wrapper.text();
            expect(text).toContain(`Company: ${XSS_SCRIPT} | PW: HIDDEN`);
            expect(text).toContain(
                `Note: ${XSS_IMG} ${TEMPLATE_INJECTION} | Key:  | RawPW:  | Total: $30.00`,
            );
            expect(text).not.toContain(OTHER_SECRET_VALUE);
            expect(text).not.toContain(PASSWORD_VALUE);
            expect(text).not.toContain(SENSITIVE_VALUE);

            wrapper.vm.runtime.setValue('company', 'Acme Corp');
            wrapper.vm.runtime.setValue('qty', 4);
            await flush();

            expect(wrapper.text()).toContain('Company: Acme Corp | PW: HIDDEN');
            expect(wrapper.text()).toContain('Total: $60.00');
            expectNoInjectedHtml(wrapper);
        });

        it('omits AlertElement title/body elements when interpolated template resolves empty', async () => {
            const node = makeDisplay('alert', {
                title: '{{ missing_title }}',
                body: '{{ password }}',
            });

            const wrapper = track(
                mount(FormProvider, {
                    attachTo: document.body,
                    props: { schema: makeSchema() },
                    slots: { default: () => h(AlertElement, { node }) },
                }),
            );
            await flush();

            expect(wrapper.findAll('p')).toHaveLength(0);
        });

        it('renders HeadingElement and ParagraphElement safely, non-recursively, and reactively', async () => {
            const headingNode = makeDisplay('heading', {
                level: 3,
                text: 'Order: {{ company }}',
                description: 'Details: {{ note }} | Secret: {{ password | fallback:"MASKED" }}',
            });
            const paragraphNode = makeDisplay('paragraph', {
                text: 'Echo: {{ company }} / {{ note }} / {{ $total | currency:USD }} / {{ password }}',
            });

            const wrapper = track(
                mount(FormProvider, {
                    attachTo: document.body,
                    props: { schema: makeSchema() },
                    slots: {
                        default: () => [
                            h(HeadingElement, { node: headingNode }),
                            h(ParagraphElement, { node: paragraphNode }),
                        ],
                    },
                }),
            );
            await flush();

            expectNoInjectedHtml(wrapper);
            const heading = wrapper.get('h3');
            const headingDesc = wrapper.get('[data-form-field="heading_node"] p');
            const paragraph = wrapper.get('p[data-form-field="paragraph_node"]');

            expect(heading.text()).toBe(`Order: ${XSS_SCRIPT}`);
            expect(headingDesc.text()).toBe(
                `Details: ${XSS_IMG} ${TEMPLATE_INJECTION} | Secret: MASKED`,
            );
            expect(paragraph.element.textContent).toBe(
                `Echo: ${XSS_SCRIPT} / ${XSS_IMG} ${TEMPLATE_INJECTION} / $30.00 / `,
            );
            expect(wrapper.text()).not.toContain(OTHER_SECRET_VALUE);
            expect(wrapper.text()).not.toContain(PASSWORD_VALUE);

            wrapper.vm.runtime.setValue('company', 'Globex');
            wrapper.vm.runtime.setValue('note', 'Updated note');
            wrapper.vm.runtime.setValue('price', 25);
            await flush();

            expect(heading.text()).toBe('Order: Globex');
            expect(headingDesc.text()).toBe('Details: Updated note | Secret: MASKED');
            expect(paragraph.element.textContent).toBe('Echo: Globex / Updated note / $50.00 / ');
            expectNoInjectedHtml(wrapper);
        });

        it('renders SummaryElement title, field/repeater labels, and raw values without double interpolation', async () => {
            const repeaterNode = makeContainer('repeater', {
                name: 'items',
                path: 'items',
                label: 'Items for {{ company }}',
                children: [makeField({ name: 'title', path: 'title', label: 'Title' })],
            });
            const summaryNode = makeDisplay('summary', {
                title: 'Summary for {{ company }} | PW: {{ password | fallback:"HIDDEN" }}',
                emptyMessage: 'Empty for {{ company }}',
            });

            const schema = makeSchema({
                schema: [
                    makeField({ name: 'company', path: 'company', label: 'Company' }),
                    makeField({ name: 'note', path: 'note', label: 'Note ({{ company }})' }),
                    makeField({ name: 'other_secret', path: 'other_secret', label: 'Other Secret' }),
                    makeField({
                        name: 'password',
                        path: 'password',
                        component: 'password',
                        label: 'Password',
                    }),
                    repeaterNode,
                ],
                initialValues: {
                    company: XSS_SCRIPT,
                    note: `${XSS_IMG} ${TEMPLATE_INJECTION}`,
                    other_secret: OTHER_SECRET_VALUE,
                    password: PASSWORD_VALUE,
                    items: [{ title: 'Widget' }],
                },
            });

            const wrapper = track(
                mount(FormProvider, {
                    attachTo: document.body,
                    props: { schema },
                    slots: { default: () => h(SummaryElement, { node: summaryNode }) },
                }),
            );
            await flush();

            expectNoInjectedHtml(wrapper);
            expect(wrapper.get('h3').text()).toBe(`Summary for ${XSS_SCRIPT} | PW: HIDDEN`);
            const labels = wrapper.findAll('dt').map((dt) => dt.text());
            expect(labels).toContain(`Note (${XSS_SCRIPT})`);
            expect(labels).toContain(`Items for ${XSS_SCRIPT}`);
            expect(labels).not.toContain('Password');

            // User-entered value for `note` stays literal and is never re-interpolated.
            const values = wrapper.findAll('dd').map((dd) => dd.text());
            expect(values).toContain(`${XSS_IMG} ${TEMPLATE_INJECTION}`);
            expect(wrapper.text()).not.toContain(PASSWORD_VALUE);

            wrapper.vm.runtime.setValue('company', 'Initech');
            await flush();

            expect(wrapper.get('h3').text()).toBe('Summary for Initech | PW: HIDDEN');
            const updatedLabels = wrapper.findAll('dt').map((dt) => dt.text());
            expect(updatedLabels).toContain('Note (Initech)');
            expect(updatedLabels).toContain('Items for Initech');

            // Verify reactive emptyMessage interpolation when no summary entries remain.
            const emptySummaryWrapper = track(
                mount(FormProvider, {
                    attachTo: document.body,
                    props: {
                        schema: makeSchema({
                            schema: [
                                makeField({
                                    name: 'password',
                                    path: 'password',
                                    component: 'password',
                                    label: 'Password',
                                }),
                            ],
                            initialValues: {
                                company: XSS_SCRIPT,
                                password: PASSWORD_VALUE,
                            },
                        }),
                    },
                    slots: { default: () => h(SummaryElement, { node: summaryNode }) },
                }),
            );
            await flush();

            expect(emptySummaryWrapper.get('p').text()).toBe(`Empty for ${XSS_SCRIPT}`);
            expectNoInjectedHtml(emptySummaryWrapper);
            emptySummaryWrapper.vm.runtime.setValue('company', 'Umbrella');
            await flush();
            expect(emptySummaryWrapper.get('p').text()).toBe('Empty for Umbrella');
        });
    });

    describe('layout headers and descriptions inside FormProvider', () => {
        it('interpolates SectionLayout (non-collapsible and collapsible) safely and reactively', async () => {
            const staticSection = makeContainer('section', {
                name: 'static_section',
                path: 'static_section',
                label: 'Billing for {{ company }}',
                description: 'Note: {{ note }} | PW: {{ password | fallback:"REDACTED" }}',
            });
            const collapsibleSection = makeContainer('section', {
                name: 'collapsible_section',
                path: 'collapsible_section',
                label: 'Advanced: {{ company }}',
                description: 'Total: {{ $total | currency:USD }} | {{ note }}',
                props: { collapsible: true },
            });

            const wrapper = track(
                mount(FormProvider, {
                    attachTo: document.body,
                    props: { schema: makeSchema() },
                    slots: {
                        default: () => [
                            h(SectionLayout, { node: staticSection }),
                            h(SectionLayout, { node: collapsibleSection }),
                        ],
                    },
                }),
            );
            await flush();

            expectNoInjectedHtml(wrapper);
            const text = wrapper.text();
            expect(text).toContain(`Billing for ${XSS_SCRIPT}`);
            expect(text).toContain(`Note: ${XSS_IMG} ${TEMPLATE_INJECTION} | PW: REDACTED`);
            expect(text).toContain(`Advanced: ${XSS_SCRIPT}`);
            expect(text).toContain(`Total: $30.00 | ${XSS_IMG} ${TEMPLATE_INJECTION}`);
            expect(text).not.toContain(OTHER_SECRET_VALUE);
            expect(text).not.toContain(PASSWORD_VALUE);

            wrapper.vm.runtime.setValue('company', 'Soylent');
            wrapper.vm.runtime.setValue('qty', 3);
            await flush();

            expect(wrapper.text()).toContain('Billing for Soylent');
            expect(wrapper.text()).toContain('Advanced: Soylent');
            expect(wrapper.text()).toContain('Total: $45.00');
            expectNoInjectedHtml(wrapper);

            // Empty interpolated label/description omits header cleanly in non-collapsible mode.
            const emptySection = makeContainer('section', {
                name: 'empty_section',
                path: 'empty_section',
                label: '{{ missing_label }}',
                description: '{{ password }}',
            });
            const emptyWrapper = track(
                mount(FormProvider, {
                    attachTo: document.body,
                    props: { schema: makeSchema() },
                    slots: { default: () => h(SectionLayout, { node: emptySection }) },
                }),
            );
            await flush();

            expect(emptyWrapper.find('[data-slot="section-header"]').exists()).toBe(false);
        });

        it('interpolates FieldsetLayout legend and description safely and omits empty legend', async () => {
            const fieldsetNode = makeContainer('fieldset', {
                name: 'owner_fs',
                path: 'owner_fs',
                label: 'Owner: {{ company }}',
                description: 'Info: {{ note }} | PW: {{ password | fallback:"NONE" }}',
            });

            const wrapper = track(
                mount(FormProvider, {
                    attachTo: document.body,
                    props: { schema: makeSchema() },
                    slots: { default: () => h(FieldsetLayout, { node: fieldsetNode }) },
                }),
            );
            await flush();

            expectNoInjectedHtml(wrapper);
            expect(wrapper.get('legend').text()).toBe(`Owner: ${XSS_SCRIPT}`);
            expect(wrapper.get('fieldset > p').text()).toBe(
                `Info: ${XSS_IMG} ${TEMPLATE_INJECTION} | PW: NONE`,
            );
            expect(wrapper.text()).not.toContain(OTHER_SECRET_VALUE);
            expect(wrapper.text()).not.toContain(PASSWORD_VALUE);

            wrapper.vm.runtime.setValue('company', 'Stark');
            await flush();
            expect(wrapper.get('legend').text()).toBe('Owner: Stark');

            const emptyFieldset = makeContainer('fieldset', {
                name: 'empty_fs',
                path: 'empty_fs',
                label: '{{ missing }}',
            });
            const emptyWrapper = track(
                mount(FormProvider, {
                    attachTo: document.body,
                    props: { schema: makeSchema() },
                    slots: { default: () => h(FieldsetLayout, { node: emptyFieldset }) },
                }),
            );
            await flush();
            expect(emptyWrapper.find('legend').exists()).toBe(false);
        });

        it('interpolates StepLayout heading/description and removes dangling aria-labelledby when empty', async () => {
            const stepNode = makeContainer('step', {
                name: 'account_step',
                path: 'account_step',
                label: 'Step: {{ company }}',
                description: 'Review {{ note }} | {{ password | fallback:"MASKED" }}',
            });

            const wrapper = track(
                mount(FormProvider, {
                    attachTo: document.body,
                    props: { schema: makeSchema() },
                    slots: { default: () => h(StepLayout, { node: stepNode }) },
                }),
            );
            await flush();

            expectNoInjectedHtml(wrapper);
            const region = wrapper.get('[data-form-step="account_step"]');
            const titleId = region.attributes('aria-labelledby');
            expect(titleId).toBeDefined();
            expect(wrapper.get(`#${titleId ?? ''}`).text()).toBe(`Step: ${XSS_SCRIPT}`);
            expect(wrapper.get('p').text()).toBe(
                `Review ${XSS_IMG} ${TEMPLATE_INJECTION} | MASKED`,
            );
            expect(wrapper.text()).not.toContain(OTHER_SECRET_VALUE);
            expect(wrapper.text()).not.toContain(PASSWORD_VALUE);

            wrapper.vm.runtime.setValue('company', 'Wayne');
            await flush();
            expect(wrapper.get(`#${titleId ?? ''}`).text()).toBe('Step: Wayne');

            const emptyStep = makeContainer('step', {
                name: 'empty_step',
                path: 'empty_step',
                label: '{{ missing }}',
            });
            const emptyWrapper = track(
                mount(FormProvider, {
                    attachTo: document.body,
                    props: { schema: makeSchema() },
                    slots: { default: () => h(StepLayout, { node: emptyStep }) },
                }),
            );
            await flush();
            expect(emptyWrapper.get('[data-form-step="empty_step"]').attributes('aria-labelledby')).toBeUndefined();
        });

        it('interpolates TabsLayout aria-label, tab triggers, descriptions, and view-mode headings with fallbacks', async () => {
            const tabsNode = makeContainer('tabs', {
                name: 'profile_tabs',
                path: 'profile_tabs',
                label: 'Tabs for {{ company }}',
                children: [
                    makeContainer('tab', {
                        name: 'overview',
                        path: 'profile_tabs.overview',
                        label: 'Overview: {{ company }}',
                        description: 'Note: {{ note }} | {{ password | fallback:"HIDDEN" }}',
                    }),
                    makeContainer('tab', {
                        name: 'fallback_tab',
                        path: 'profile_tabs.fallback_tab',
                        label: '{{ missing_tab_label }}',
                        description: '{{ api_key }}',
                    }),
                ],
            });

            const wrapper = track(
                mount(FormProvider, {
                    attachTo: document.body,
                    props: { schema: makeSchema() },
                    slots: { default: () => h(TabsLayout, { node: tabsNode }) },
                }),
            );
            await flush();

            expectNoInjectedHtml(wrapper);
            const tablist = wrapper.get('[role="tablist"]');
            expect(tablist.attributes('aria-label')).toBe(`Tabs for ${XSS_SCRIPT}`);

            const triggers = wrapper.findAll('[role="tab"]');
            expect(triggers).toHaveLength(2);
            expect(triggers[0]?.text()).toBe(`Overview: ${XSS_SCRIPT}`);
            expect(triggers[1]?.text()).toBe('fallback_tab');

            const text = wrapper.text();
            expect(text).toContain(`Note: ${XSS_IMG} ${TEMPLATE_INJECTION} | HIDDEN`);
            expect(text).not.toContain(OTHER_SECRET_VALUE);
            expect(text).not.toContain(PASSWORD_VALUE);
            expect(text).not.toContain(SENSITIVE_VALUE);

            wrapper.vm.runtime.setValue('company', 'Cyberdyne');
            await flush();
            expect(tablist.attributes('aria-label')).toBe('Tabs for Cyberdyne');
            expect(triggers[0]?.text()).toBe('Overview: Cyberdyne');

            // Empty tablist label falls back to 'Form sections'.
            const emptyLabelTabs = makeContainer('tabs', {
                name: 'empty_tabs',
                path: 'empty_tabs',
                label: '{{ missing }}',
                children: [
                    makeContainer('tab', {
                        name: 'first',
                        path: 'empty_tabs.first',
                        label: 'First',
                    }),
                ],
            });
            const emptyLabelWrapper = track(
                mount(FormProvider, {
                    attachTo: document.body,
                    props: { schema: makeSchema() },
                    slots: { default: () => h(TabsLayout, { node: emptyLabelTabs }) },
                }),
            );
            await flush();
            expect(emptyLabelWrapper.get('[role="tablist"]').attributes('aria-label')).toBe(
                'Form sections',
            );

            // View mode renders interpolated headings and descriptions across all tabs.
            const viewWrapper = track(
                mount(FormProvider, {
                    attachTo: document.body,
                    props: { schema: makeSchema({ mode: 'view' }) },
                    slots: { default: () => h(TabsLayout, { node: tabsNode }) },
                }),
            );
            await flush();
            expectNoInjectedHtml(viewWrapper);
            expect(viewWrapper.text()).toContain(`Overview: ${XSS_SCRIPT}`);
            expect(viewWrapper.text()).toContain(`Note: ${XSS_IMG} ${TEMPLATE_INJECTION} | HIDDEN`);
            expect(viewWrapper.text()).toContain('fallback_tab');
        });

        it('interpolates GroupLayout heading and description safely and reactively', async () => {
            const groupNode = makeContainer('group', {
                name: 'contact_group',
                path: 'contact_group',
                label: 'Contact for {{ company }}',
                description: 'Memo: {{ note }} | {{ password | fallback:"SECRET" }}',
            });

            const wrapper = track(
                mount(FormProvider, {
                    attachTo: document.body,
                    props: { schema: makeSchema() },
                    slots: { default: () => h(GroupLayout, { node: groupNode }) },
                }),
            );
            await flush();

            expectNoInjectedHtml(wrapper);
            expect(wrapper.get('h3').text()).toBe(`Contact for ${XSS_SCRIPT}`);
            expect(wrapper.get('p').text()).toBe(
                `Memo: ${XSS_IMG} ${TEMPLATE_INJECTION} | SECRET`,
            );
            expect(wrapper.text()).not.toContain(OTHER_SECRET_VALUE);
            expect(wrapper.text()).not.toContain(PASSWORD_VALUE);

            wrapper.vm.runtime.setValue('company', 'Oscorp');
            await flush();
            expect(wrapper.get('h3').text()).toBe('Contact for Oscorp');
        });
    });

    describe('repeater row scope resolution ($. and ../)', () => {
        it('resolves relative row paths via injected useRepeaterRow in display and layout components', async () => {
            const scope: RepeaterRowScope = {
                path: 'items.0',
                index: 0,
                row: { item_name: XSS_IMG },
                parent: null,
            };

            const headingNode = makeDisplay('heading', {
                text: 'Row: {{ $.item_name }} for {{ ../company }}',
            });
            const alertNode = makeDisplay('alert', {
                title: 'Alert: {{ $.item_name }}',
                body: 'Parent: {{ ../company }}',
            });
            const paragraphNode = makeDisplay('paragraph', {
                text: 'Paragraph: {{ $.item_name }} | {{ ../password | fallback:"MASKED" }}',
            });
            const groupNode = makeContainer('group', {
                name: 'row_group',
                path: 'row_group',
                label: 'Group: {{ $.item_name }}',
                description: 'From {{ ../company }}',
            });

            const schema = makeSchema({
                initialValues: {
                    company: 'Acme',
                    password: PASSWORD_VALUE,
                    items: [{ item_name: XSS_IMG }],
                },
            });

            const wrapper = track(
                mount(FormProvider, {
                    attachTo: document.body,
                    props: { schema },
                    slots: {
                        default: () =>
                            h(
                                RepeaterRowProvider,
                                { scope },
                                {
                                    default: () => [
                                        h(HeadingElement, { node: headingNode }),
                                        h(AlertElement, { node: alertNode }),
                                        h(ParagraphElement, { node: paragraphNode }),
                                        h(GroupLayout, { node: groupNode }),
                                    ],
                                },
                            ),
                    },
                }),
            );
            await flush();

            expectNoInjectedHtml(wrapper);
            expect(wrapper.get('[data-form-field="heading_node"] h2').text()).toBe(
                `Row: ${XSS_IMG} for Acme`,
            );
            expect(wrapper.get('[data-form-field="alert_node"]').text()).toContain(
                `Alert: ${XSS_IMG}`,
            );
            expect(wrapper.get('[data-form-field="alert_node"]').text()).toContain('Parent: Acme');
            expect(wrapper.get('p[data-form-field="paragraph_node"]').text()).toBe(
                `Paragraph: ${XSS_IMG} | MASKED`,
            );
            expect(wrapper.text()).toContain(`Group: ${XSS_IMG}`);
            expect(wrapper.text()).toContain('From Acme');
            expect(wrapper.text()).not.toContain(PASSWORD_VALUE);
        });

        it('propagates row scope end-to-end inside FormRenderer RepeaterLayout', async () => {
            const schema = makeSchema({
                schema: [
                    makeField({ name: 'company', path: 'company', label: 'Company' }),
                    makeField({ name: 'other_secret', path: 'other_secret', label: 'Other Secret' }),
                    makeField({
                        name: 'password',
                        path: 'password',
                        component: 'password',
                        label: 'Password',
                    }),
                    makeContainer('repeater', {
                        name: 'items',
                        path: 'items',
                        label: 'Line Items',
                        props: { addLabel: 'Add line' },
                        children: [
                            makeDisplay('heading', {
                                text: '{{ $.item_name }} ({{ ../company }})',
                            }),
                            makeDisplay('alert', {
                                body: 'Secret: {{ ../password | fallback:"HIDDEN" }}',
                            }),
                            makeContainer('section', {
                                name: 'row_section',
                                path: 'row_section',
                                label: 'Details for {{ $.item_name }}',
                                children: [
                                    makeField({
                                        name: 'item_name',
                                        path: 'item_name',
                                        label: 'Item Name',
                                    }),
                                ],
                            }),
                        ],
                    }),
                ],
                initialValues: {
                    company: 'Acme',
                    other_secret: OTHER_SECRET_VALUE,
                    password: PASSWORD_VALUE,
                    items: [{ item_name: XSS_SCRIPT }, { item_name: TEMPLATE_INJECTION }],
                },
            });

            const wrapper = track(
                mount(FormRenderer, {
                    attachTo: document.body,
                    props: { schema },
                }),
            );
            await flush();

            expectNoInjectedHtml(wrapper);
            const text = wrapper.text();
            expect(text).toContain(`${XSS_SCRIPT} (Acme)`);
            expect(text).toContain(`${TEMPLATE_INJECTION} (Acme)`);
            expect(text).toContain(`Details for ${XSS_SCRIPT}`);
            expect(text).toContain(`Details for ${TEMPLATE_INJECTION}`);
            expect(text).toContain('Secret: HIDDEN');
            expect(text).not.toContain(PASSWORD_VALUE);
            expect(text).not.toContain(OTHER_SECRET_VALUE);

            wrapper.vm.runtime.setValue('company', 'Beta LLC');
            await flush();
            expect(wrapper.text()).toContain(`${XSS_SCRIPT} (Beta LLC)`);
            expect(wrapper.text()).toContain(`${TEMPLATE_INJECTION} (Beta LLC)`);
        });
    });

    describe('Gate 2D.1 WCAG 2.2 AA and sensitivity guards', () => {
        it('omits props.sensitive === true fields alongside hidden and password in SummaryElement', async () => {
            const summaryNode = makeDisplay('summary', { title: 'Review' });
            const schema = makeSchema({
                schema: [
                    makeField({ name: 'company', path: 'company', label: 'Company' }),
                    makeField({
                        name: 'hidden_token',
                        path: 'hidden_token',
                        component: 'hidden',
                        label: 'Hidden Token',
                    }),
                    makeField({
                        name: 'password',
                        path: 'password',
                        component: 'password',
                        label: 'Password',
                    }),
                    makeField({
                        name: 'api_key',
                        path: 'api_key',
                        label: 'API Key',
                        props: { sensitive: true },
                    }),
                ],
                initialValues: {
                    company: 'Acme',
                    hidden_token: 'hidden_secret_123',
                    password: PASSWORD_VALUE,
                    api_key: SENSITIVE_VALUE,
                },
            });

            const wrapper = track(
                mount(FormProvider, {
                    attachTo: document.body,
                    props: { schema },
                    slots: { default: () => h(SummaryElement, { node: summaryNode }) },
                }),
            );
            await flush();

            const labels = wrapper.findAll('dt').map((dt) => dt.text());
            expect(labels).toEqual(['Company']);
            expect(wrapper.text()).toContain('Acme');
            expect(wrapper.text()).not.toContain('hidden_secret_123');
            expect(wrapper.text()).not.toContain(PASSWORD_VALUE);
            expect(wrapper.text()).not.toContain(SENSITIVE_VALUE);
        });

        it('omits HeadingElement heading tag and AlertElement live region when interpolated content is empty or whitespace', async () => {
            const headingNode = makeDisplay('heading', {
                text: '{{ first }} {{ last }}',
                description: '   ',
            });
            const alertNode = makeDisplay('alert', {
                variant: 'info',
                title: '{{ first }} {{ last }}',
                body: '{{ password }}',
            });

            const schema = makeSchema({
                schema: [
                    makeField({ name: 'first', path: 'first', label: 'First' }),
                    makeField({ name: 'last', path: 'last', label: 'Last' }),
                    makeField({
                        name: 'password',
                        path: 'password',
                        component: 'password',
                        label: 'Password',
                    }),
                ],
                initialValues: {
                    first: '',
                    last: '',
                    password: PASSWORD_VALUE,
                },
            });

            const wrapper = track(
                mount(FormProvider, {
                    attachTo: document.body,
                    props: { schema },
                    slots: {
                        default: () => [
                            h(HeadingElement, { node: headingNode }),
                            h(AlertElement, { node: alertNode }),
                        ],
                    },
                }),
            );
            await flush();

            expect(wrapper.findAll('h2, h3, h4, h5, h6')).toHaveLength(0);
            expect(wrapper.findAll('p')).toHaveLength(0);
            expect(wrapper.find('[role="status"]').exists()).toBe(false);
            expect(wrapper.find('[role="alert"]').exists()).toBe(false);
        });

        it('provides accessible name fallback for collapsible SectionLayout and omits whitespace-only layout labels', async () => {
            const namedFallbackSection = makeContainer('section', {
                name: 'extra_details',
                path: 'extra_details',
                label: '{{ first }} {{ last }}',
                description: '{{ password }}',
                props: { collapsible: true },
            });
            const unnamedFallbackSection = makeContainer('section', {
                name: '',
                path: 'unnamed_section',
                label: '   ',
                description: '   ',
                props: { collapsible: true },
            });
            const whitespaceFieldset = makeContainer('fieldset', {
                name: 'ws_fs',
                path: 'ws_fs',
                label: '{{ first }} {{ last }}',
            });
            const whitespaceGroup = makeContainer('group', {
                name: 'ws_group',
                path: 'ws_group',
                label: '{{ first }} {{ last }}',
            });
            const whitespaceStep = makeContainer('step', {
                name: 'ws_step',
                path: 'ws_step',
                label: '{{ first }} {{ last }}',
            });
            const whitespaceTabs = makeContainer('tabs', {
                name: 'ws_tabs',
                path: 'ws_tabs',
                label: '{{ first }} {{ last }}',
                children: [
                    makeContainer('tab', {
                        name: 'fallback_tab_name',
                        path: 'ws_tabs.fallback_tab_name',
                        label: '{{ first }} {{ last }}',
                    }),
                ],
            });

            const schema = makeSchema({
                schema: [
                    makeField({ name: 'first', path: 'first', label: 'First' }),
                    makeField({ name: 'last', path: 'last', label: 'Last' }),
                    makeField({
                        name: 'password',
                        path: 'password',
                        component: 'password',
                        label: 'Password',
                    }),
                ],
                initialValues: {
                    first: '',
                    last: '',
                    password: PASSWORD_VALUE,
                },
            });

            const namedWrapper = track(
                mount(FormProvider, {
                    attachTo: document.body,
                    props: { schema },
                    slots: { default: () => h(SectionLayout, { node: namedFallbackSection }) },
                }),
            );
            await flush();
            expect(namedWrapper.get('button').text().trim()).toBe('extra_details');

            const unnamedWrapper = track(
                mount(FormProvider, {
                    attachTo: document.body,
                    props: { schema },
                    slots: { default: () => h(SectionLayout, { node: unnamedFallbackSection }) },
                }),
            );
            await flush();
            expect(unnamedWrapper.get('button').text().trim()).toBe('Section');

            const layoutsWrapper = track(
                mount(FormProvider, {
                    attachTo: document.body,
                    props: { schema },
                    slots: {
                        default: () => [
                            h(FieldsetLayout, { node: whitespaceFieldset }),
                            h(GroupLayout, { node: whitespaceGroup }),
                            h(StepLayout, { node: whitespaceStep }),
                            h(TabsLayout, { node: whitespaceTabs }),
                        ],
                    },
                }),
            );
            await flush();
            expect(layoutsWrapper.find('legend').exists()).toBe(false);
            const layoutHeadings = layoutsWrapper.findAll('h2, h3, h4, h5, h6');
            expect(layoutHeadings).toHaveLength(1);
            expect(layoutHeadings[0]?.text()).toBe('fallback_tab_name');
            expect(layoutHeadings[0]?.element.closest('[role="tabpanel"]')).not.toBeNull();
            expect(layoutHeadings[0]?.element.parentElement?.classList.contains('hidden')).toBe(
                true,
            );
            expect(
                layoutHeadings[0]?.element.parentElement?.classList.contains('print:flex'),
            ).toBe(true);
            expect(
                layoutsWrapper.get('[data-form-step="ws_step"]').attributes('aria-labelledby'),
            ).toBeUndefined();
            expect(layoutsWrapper.get('[role="tablist"]').attributes('aria-label')).toBe(
                'Form sections',
            );
            expect(layoutsWrapper.get('[role="tab"]').text()).toBe('fallback_tab_name');
        });

        it('keeps FieldWrapper lookup button focusable with aria-disabled while loading and announces results in persistent polite live region', async () => {
            let resolveFirst!: (response: Response) => void;
            let callIndex = 0;
            const fetchMock = vi.fn<typeof fetch>().mockImplementation(() => {
                callIndex += 1;
                if (callIndex === 1) {
                    return new Promise<Response>((resolve) => {
                        resolveFirst = resolve;
                    });
                }
                if (callIndex === 2) {
                    return Promise.resolve(
                        new Response(
                            JSON.stringify({
                                found: false,
                                values: {},
                                message: null,
                                meta: {},
                            }),
                            { status: 200, headers: { 'content-type': 'application/json' } },
                        ),
                    );
                }
                return Promise.resolve(
                    new Response(
                        JSON.stringify({ message: 'Lookup failed.' }),
                        { status: 500, headers: { 'content-type': 'application/json' } },
                    ),
                );
            });
            vi.stubGlobal('fetch', fetchMock);

            const postcodeField = makeField({
                name: 'postcode',
                path: 'postcode',
                label: 'Postcode',
                lookup: {
                    endpoint: '/_form-builder/demo/fields/postcode/lookup',
                    trigger: 'action_button',
                    buttonLabel: '',
                    mapsTo: ['city'],
                    dependsOn: [],
                    overwriteDirty: false,
                    debounceMs: 0,
                    minChars: 0,
                },
            });

            const schema = makeSchema({
                schema: [
                    postcodeField,
                    makeField({ name: 'city', path: 'city', label: 'City' }),
                ],
                initialValues: { postcode: 'SW1A 1AA', city: '' },
            });

            const wrapper = track(
                mount(FormProvider, {
                    attachTo: document.body,
                    props: { schema },
                    slots: {
                        default: () =>
                            h(
                                FieldWrapper,
                                { field: postcodeField, id: 'fb-lookup-postcode' },
                                {
                                    default: (slotProps: { id: string }) =>
                                        h('input', {
                                            id: slotProps.id,
                                            type: 'text',
                                            'data-slot': 'field-input',
                                        }),
                                },
                            ),
                    },
                }),
            );
            await flush();

            const liveRegion = wrapper.get('span.sr-only[aria-live="polite"]');
            expect(liveRegion.text()).toBe('');

            const lookupBtn = wrapper.get('button[aria-label="Lookup for Postcode"]');
            expect(lookupBtn.text().trim()).toBe('Lookup');

            (lookupBtn.element as HTMLButtonElement).focus();
            await lookupBtn.trigger('click');
            await flush();

            expect(lookupBtn.attributes('disabled')).toBeUndefined();
            expect(lookupBtn.attributes('aria-disabled')).toBe('true');
            expect(lookupBtn.attributes('aria-busy')).toBe('true');
            expect(document.activeElement).toBe(lookupBtn.element);

            // Second click while loading exits early without firing another fetch.
            await lookupBtn.trigger('click');
            expect(fetchMock).toHaveBeenCalledTimes(1);

            resolveFirst(
                new Response(
                    JSON.stringify({
                        found: true,
                        values: { city: 'London' },
                        message: null,
                        meta: {},
                    }),
                    { status: 200, headers: { 'content-type': 'application/json' } },
                ),
            );

            await vi.waitFor(() => {
                expect(lookupBtn.attributes('aria-disabled')).toBeUndefined();
                expect(liveRegion.text()).toBe('Record found and fields updated.');
            });
            expect(wrapper.vm.runtime.getValue('city')).toBe('London');
            expect(wrapper.find('p[aria-live]').exists()).toBe(false);

            // Not found without message announces fallback in persistent live region and renders plain visible <p>.
            await lookupBtn.trigger('click');
            await vi.waitFor(() => {
                expect(liveRegion.text()).toBe('No matching record found.');
            });
            const notFoundParagraph = wrapper.findAll('p').find((p) =>
                p.text().includes('No matching record found.'),
            );
            expect(notFoundParagraph).toBeDefined();
            expect(notFoundParagraph?.attributes('aria-live')).toBeUndefined();
            expect(notFoundParagraph?.attributes('role')).toBeUndefined();

            // Error announces in persistent live region and renders plain visible <p>.
            await lookupBtn.trigger('click');
            await vi.waitFor(() => {
                expect(liveRegion.text()).toBe('Lookup failed.');
            });
            const errorParagraph = wrapper.findAll('p').find((p) =>
                p.text().includes('Lookup failed.'),
            );
            expect(errorParagraph).toBeDefined();
            expect(errorParagraph?.attributes('aria-live')).toBeUndefined();
            expect(errorParagraph?.attributes('role')).toBeUndefined();
        });

        it('restores focus and announces reset via persistent polite live region for FieldWrapper Reset to default', async () => {
            const cityField = makeField({
                name: 'city',
                path: 'city',
                label: 'City',
                default: 'Paris',
                defaultFrom: {
                    kind: 'field',
                    source: 'company',
                    map: null,
                    fallback: 'Paris',
                    showResetAction: true,
                },
            });
            const uploadField = makeField({
                name: 'avatar',
                path: 'avatar',
                label: 'Avatar',
                defaultFrom: {
                    kind: 'field',
                    source: 'company',
                    map: null,
                    fallback: null,
                    showResetAction: true,
                },
            });

            const schema = makeSchema({
                schema: [
                    makeField({ name: 'company', path: 'company', label: 'Company' }),
                    cityField,
                    uploadField,
                ],
                initialValues: { company: 'Paris', city: 'Paris', avatar: null },
            });

            const wrapper = track(
                mount(FormProvider, {
                    attachTo: document.body,
                    props: { schema },
                    slots: {
                        default: () => [
                            h(
                                FieldWrapper,
                                { field: cityField, id: 'fb-reset-city' },
                                {
                                    default: (slotProps: { id: string }) =>
                                        h('input', {
                                            id: slotProps.id,
                                            type: 'text',
                                            'data-slot': 'field-input',
                                        }),
                                },
                            ),
                            h(
                                FieldWrapper,
                                { field: uploadField, id: 'fb-reset-avatar' },
                                {
                                    default: (slotProps: { id: string }) => [
                                        h('input', {
                                            id: slotProps.id,
                                            type: 'file',
                                            tabindex: '-1',
                                            class: 'sr-only',
                                        }),
                                        h(
                                            'button',
                                            {
                                                type: 'button',
                                                'data-slot': 'field-input',
                                            },
                                            'Browse',
                                        ),
                                    ],
                                },
                            ),
                        ],
                    },
                }),
            );
            await flush();

            wrapper.vm.runtime.setValue('city', 'Berlin', cityField, { source: 'user' });
            wrapper.vm.runtime.setValue('avatar', 'custom.png', uploadField, { source: 'user' });
            await flush();

            const cityResetBtn = wrapper.get('button[aria-label="Reset to default for City"]');
            expect(cityResetBtn.text().trim()).toBe('Reset to default');
            await cityResetBtn.trigger('click');
            await flush();

            expect(document.activeElement).toBe(wrapper.get('#fb-reset-city').element);
            const liveTexts = wrapper
                .findAll('span.sr-only[aria-live="polite"]')
                .map((el) => el.text());
            expect(liveTexts).toContain('City reset to default.');

            // When id belongs to a tabindex="-1" sr-only input, focus falls back to [data-slot="field-input"].
            const avatarResetBtn = wrapper.get('button[aria-label="Reset to default for Avatar"]');
            await avatarResetBtn.trigger('click');
            await flush();

            const browseBtn = wrapper
                .findAll('button[data-slot="field-input"]')
                .find((btn) => btn.text() === 'Browse');
            expect(browseBtn).toBeDefined();
            expect(document.activeElement).toBe(browseBtn?.element);
            const updatedLiveTexts = wrapper
                .findAll('span.sr-only[aria-live="polite"]')
                .map((el) => el.text());
            expect(updatedLiveTexts).toContain('Avatar reset to default.');
        });
    });
});
