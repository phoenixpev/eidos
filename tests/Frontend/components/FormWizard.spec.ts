import { mount, type VueWrapper } from '@vue/test-utils';
import { defineComponent, h, nextTick } from 'vue';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import FormProvider from '@/components/core/FormProvider.vue';
import FormRenderer from '@/components/core/FormRenderer.vue';
import FormWizard from '@/components/core/FormWizard.vue';
import type { FormBuilderRuntime, FormSchema } from '@/types';

interface MockXhrResponse {
    status: number;
    statusText: string;
    headers: Record<string, string>;
    body: string;
}

const mockedState = vi.hoisted(() => ({
    precogHandler: null as (() => MockXhrResponse) | null,
}));

class FakeXMLHttpRequest {
    readyState = 0;
    status = 0;
    statusText = '';
    response: unknown = '';
    responseText = '';
    responseType = '';
    timeout = 0;
    withCredentials = false;
    responseURL = '';
    onreadystatechange: (() => void) | null = null;
    onload: (() => void) | null = null;
    onloadend: (() => void) | null = null;
    onerror: (() => void) | null = null;
    onabort: (() => void) | null = null;
    upload = { addEventListener: vi.fn(), removeEventListener: vi.fn() };
    private resHeaders: Record<string, string> = {};

    open(_method: string, url: string): void {
        this.responseURL = url;
        this.readyState = 1;
    }

    setRequestHeader(): void {}

    getAllResponseHeaders(): string {
        return Object.entries(this.resHeaders)
            .map(([k, v]) => `${k}: ${v}`)
            .join('\r\n');
    }

    getResponseHeader(name: string): string | null {
        return this.resHeaders[name.toLowerCase()] ?? null;
    }

    addEventListener(): void {}
    removeEventListener(): void {}
    abort(): void {
        this.readyState = 4;
        this.onabort?.();
    }

    send(): void {
        const res: MockXhrResponse = mockedState.precogHandler
            ? mockedState.precogHandler()
            : {
                  status: 204,
                  statusText: 'No Content',
                  headers: { precognition: 'true', 'precognition-success': 'true' },
                  body: '',
              };

        queueMicrotask(() => {
            this.resHeaders = Object.fromEntries(
                Object.entries(res.headers).map(([k, v]) => [k.toLowerCase(), v]),
            );
            this.status = res.status;
            this.statusText = res.statusText;
            this.responseText = res.body;
            this.response = res.body;
            this.readyState = 4;
            this.onreadystatechange?.();
            this.onload?.();
            this.onloadend?.();
        });
    }
}

function makeWizardSchema(overrides: Partial<FormSchema> = {}): FormSchema {
    return {
        id: 'onboarding-wizard',
        version: 1,
        contextToken: 'tok_wiz',
        errorBag: 'onboarding-wizard',
        mode: 'multi_step',
        endpoint: { url: '/onboarding', method: 'POST' },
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
            mode: 'per_step',
            usePrecognition: true,
            endpoint: '/_form-builder/onboarding-wizard/validate',
            debounceMs: 0,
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
            account_type: 'personal',
            email: '',
            company_name: '',
            plan: 'starter',
        },
        readOnlyValues: {},
        deprecatedFields: {},
        schema: [
            {
                nodeType: 'container',
                component: 'step',
                name: 'account',
                path: 'account',
                label: 'Account',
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
                        nodeType: 'field',
                        component: 'text',
                        name: 'email',
                        path: 'email',
                        label: 'Email Address',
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
                ],
            },
            {
                nodeType: 'container',
                component: 'step',
                name: 'company',
                path: 'company',
                label: 'Company',
                description: null,
                icon: null,
                columnSpan: { default: 12 },
                columnStart: null,
                disabled: false,
                readonly: false,
                conditions: {
                    visible: { op: 'equals', field: 'account_type', value: 'business' },
                    disabled: null,
                    readonly: null,
                },
                props: {},
                children: [
                    {
                        nodeType: 'field',
                        component: 'text',
                        name: 'company_name',
                        path: 'company_name',
                        label: 'Company Name',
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
                ],
            },
            {
                nodeType: 'container',
                component: 'step',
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
                        nodeType: 'field',
                        component: 'text',
                        name: 'plan',
                        path: 'plan',
                        label: 'Plan',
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
                    },
                ],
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

async function flush(): Promise<void> {
    await Promise.resolve();
    await Promise.resolve();
    await nextTick();
    await Promise.resolve();
    await nextTick();
}

describe('FormWizard', () => {
    const wrappers: VueWrapper[] = [];

    function track<T extends VueWrapper>(wrapper: T): T {
        wrappers.push(wrapper);
        return wrapper;
    }

    beforeEach(() => {
        vi.useFakeTimers();
        mockedState.precogHandler = null;
        vi.stubGlobal('XMLHttpRequest', FakeXMLHttpRequest);
    });

    afterEach(() => {
        wrappers.splice(0).forEach((w) => w.unmount());
        vi.useRealTimers();
        vi.unstubAllGlobals();
    });

    it('blocks Next on per_step validation error, shows error count badge and has-errors state, then advances when valid', async () => {
        mockedState.precogHandler = () => ({
            status: 422,
            statusText: 'Unprocessable Content',
            headers: { precognition: 'true', 'content-type': 'application/json' },
            body: JSON.stringify({
                message: 'Validation failed.',
                errors: { email: ['Email is required.'] },
            }),
        });

        const wrapper = track(
            mount(FormRenderer, {
                props: { schema: makeWizardSchema() },
            }),
        );
        await flush();

        // Conditional "company" step is skipped because account_type === 'personal'
        expect(wrapper.find('[data-form-step="account"]').attributes('data-state')).toBe('active');
        expect(wrapper.find('[data-form-step="company"]').exists()).toBe(false);
        expect(wrapper.find('[data-form-step="billing"]').attributes('data-state')).toBe('incomplete');

        // Clicking Next fails Precognition validation and blocks advancement
        await wrapper.get('button[data-form-action="next_step"]').trigger('click');
        await flush();
        await flush();

        const accountStepBtn = wrapper.get('[data-form-step="account"]');
        expect(accountStepBtn.attributes('data-state')).toBe('has-errors');
        expect(accountStepBtn.text()).toContain('1');
        expect(accountStepBtn.text()).toContain('error');
        expect(wrapper.get('[data-form-step="billing"]').attributes('data-state')).toBe('incomplete');

        // Editing email marks step dirty (dirty dot badge)
        await wrapper.get('input[name="email"]').setValue('alice@acme.com');
        await flush();
        expect(accountStepBtn.text()).toContain('Unsaved changes');

        // Now validation succeeds -> advances directly to billing (skipping hidden company step)
        mockedState.precogHandler = () => ({
            status: 204,
            statusText: 'No Content',
            headers: { precognition: 'true', 'precognition-success': 'true' },
            body: '',
        });

        await wrapper.get('button[data-form-action="next_step"]').trigger('click');
        await vi.advanceTimersByTimeAsync(10);
        await flush();
        await flush();

        expect(wrapper.get('[data-form-step="account"]').attributes('data-state')).toBe('complete');
        expect(wrapper.get('[data-form-step="billing"]').attributes('data-state')).toBe('active');
    });

    it('enforces linear vs free step navigation when conditional steps are visible', async () => {
        const linearWrapper = track(
            mount(FormRenderer, {
                props: {
                    schema: makeWizardSchema({
                        initialValues: {
                            account_type: 'business',
                            email: 'a@b.com',
                            company_name: '',
                            plan: 'pro',
                        },
                    }),
                },
            }),
        );
        await flush();

        // All 3 steps visible in business mode
        expect(linearWrapper.find('[data-form-step="account"]').exists()).toBe(true);
        expect(linearWrapper.find('[data-form-step="company"]').exists()).toBe(true);
        expect(linearWrapper.find('[data-form-step="billing"]').exists()).toBe(true);

        // In linear mode, step index 2 (billing) is disabled while on step 0 (account)
        expect(linearWrapper.get('[data-form-step="billing"]').attributes('disabled')).toBeDefined();

        // In free mode, all steps are enabled immediately
        const freeWrapper = track(
            mount(FormRenderer, {
                props: {
                    schema: makeWizardSchema({
                        initialValues: {
                            account_type: 'business',
                            email: 'a@b.com',
                            company_name: '',
                            plan: 'pro',
                        },
                        ui: {
                            ...makeWizardSchema().ui,
                            wizardNavigation: 'free',
                        },
                    }),
                },
            }),
        );
        await flush();

        expect(freeWrapper.get('[data-form-step="billing"]').attributes('disabled')).toBeUndefined();
    });

    it('retains aria-current="step" on the active step button when it has validation errors', async () => {
        mockedState.precogHandler = () => ({
            status: 422,
            statusText: 'Unprocessable Content',
            headers: { precognition: 'true', 'content-type': 'application/json' },
            body: JSON.stringify({
                message: 'Validation failed.',
                errors: { email: ['Email is required.'] },
            }),
        });

        const wrapper = track(
            mount(FormRenderer, {
                props: { schema: makeWizardSchema() },
            }),
        );
        await flush();

        expect(wrapper.get('[data-form-step="account"]').attributes('aria-current')).toBe('step');
        expect(wrapper.get('[data-form-step="billing"]').attributes('aria-current')).toBeUndefined();

        await wrapper.get('button[data-form-action="next_step"]').trigger('click');
        await flush();
        await flush();

        const accountStepBtn = wrapper.get('[data-form-step="account"]');
        expect(accountStepBtn.attributes('data-state')).toBe('has-errors');
        expect(accountStepBtn.attributes('aria-current')).toBe('step');
        expect(wrapper.get('[data-form-step="billing"]').attributes('aria-current')).toBeUndefined();
    });

    it('passes skipValidation when navigation="free" overrides a linear schema for step clicks and Next', async () => {
        mockedState.precogHandler = () => ({
            status: 422,
            statusText: 'Unprocessable Content',
            headers: { precognition: 'true', 'content-type': 'application/json' },
            body: JSON.stringify({
                message: 'Validation failed.',
                errors: { email: ['Email is required.'] },
            }),
        });

        const schema = makeWizardSchema({
            initialValues: {
                account_type: 'business',
                email: '',
                company_name: '',
                plan: 'pro',
            },
        });

        const freeOverrideWrapper = track(
            mount(
                defineComponent({
                    setup() {
                        return () =>
                            h(
                                FormProvider,
                                { schema },
                                {
                                    default: () => h(FormWizard, { navigation: 'free' }),
                                },
                            );
                    },
                }),
            ),
        );
        await flush();

        const freeProvider = freeOverrideWrapper.findComponent(FormProvider);
        const freeRuntime = (freeProvider.vm as { runtime: FormBuilderRuntime }).runtime;
        const freeGoToStepSpy = vi.spyOn(freeRuntime, 'goToStep');
        const freeNextStepSpy = vi.spyOn(freeRuntime, 'nextStep');

        // Step click skips validation even though schema.ui.wizardNavigation is 'linear'
        await freeOverrideWrapper.get('[data-form-step="billing"]').trigger('click');
        await flush();
        expect(freeGoToStepSpy).toHaveBeenCalledWith('billing', { skipValidation: true });
        expect(freeOverrideWrapper.get('[data-form-step="billing"]').attributes('data-state')).toBe(
            'active',
        );

        await freeOverrideWrapper.get('[data-form-step="account"]').trigger('click');
        await flush();
        expect(freeGoToStepSpy).toHaveBeenLastCalledWith('account', { skipValidation: true });

        // Next button also skips validation when navigation="free" overrides a linear schema
        await freeOverrideWrapper.get('button[data-form-action="next_step"]').trigger('click');
        await flush();
        expect(freeNextStepSpy).not.toHaveBeenCalled();
        expect(freeGoToStepSpy).toHaveBeenLastCalledWith('company', { skipValidation: true });
        expect(freeOverrideWrapper.get('[data-form-step="company"]').attributes('data-state')).toBe(
            'active',
        );

        // Linear navigation omits skipValidation on step click
        const linearWrapper = track(
            mount(
                defineComponent({
                    setup() {
                        return () =>
                            h(
                                FormProvider,
                                { schema },
                                {
                                    default: () => h(FormWizard, { navigation: 'linear' }),
                                },
                            );
                    },
                }),
            ),
        );
        await flush();

        const linearProvider = linearWrapper.findComponent(FormProvider);
        const linearRuntime = (linearProvider.vm as { runtime: FormBuilderRuntime }).runtime;
        const linearGoToStepSpy = vi.spyOn(linearRuntime, 'goToStep');

        await linearWrapper.get('[data-form-step="company"]').trigger('click');
        await flush();
        expect(linearGoToStepSpy).toHaveBeenCalledWith('company');
        expect(linearGoToStepSpy.mock.calls[0]).toHaveLength(1);
    });
});
