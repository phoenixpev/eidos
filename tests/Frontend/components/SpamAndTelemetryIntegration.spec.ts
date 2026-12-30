import { router } from '@inertiajs/vue3';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, nextTick, ref } from 'vue';
import FormErrorSummary from '@/components/core/FormErrorSummary.vue';
import FormModal from '@/components/core/FormModal.vue';
import FormProvider from '@/components/core/FormProvider.vue';
import FormRenderer from '@/components/core/FormRenderer.vue';
import { useFormBuilder } from '@/composables/useFormBuilder';
import { DATA_SLOT } from '@/registry/constants';
import type { ActionSchema, FieldSchema, FormBuilderRuntime, FormSchema } from '@/types';

interface CapturedXhrRequest {
    url: string;
    method: string;
    headers: Record<string, string>;
    data: unknown;
}

type InertiaPostOptions = NonNullable<Parameters<typeof router.post>[2]>;
type InertiaPage = Parameters<NonNullable<InertiaPostOptions['onSuccess']>>[0];
type InertiaActiveVisit = Parameters<NonNullable<InertiaPostOptions['onFinish']>>[0];

const mockedState = vi.hoisted(() => ({
    capturedXhr: [] as CapturedXhrRequest[],
    currentPage: { props: {}, flash: undefined } as Record<string, unknown>,
    precogStatus: 204,
    precogBody: '',
}));

vi.mock('@inertiajs/vue3', async (importOriginal) => {
    const actual = await importOriginal<typeof import('@inertiajs/vue3')>();
    return {
        ...actual,
        usePage: () => mockedState.currentPage,
    };
});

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
    upload = {
        addEventListener: vi.fn(),
        removeEventListener: vi.fn(),
    };

    private reqMethod = 'GET';
    private reqUrl = '';
    private reqHeaders: Record<string, string> = {};
    private resHeaders: Record<string, string> = {};
    private listeners = new Map<string, Set<() => void>>();

    open(method: string, url: string): void {
        this.reqMethod = method.toLowerCase();
        this.reqUrl = url;
        this.responseURL = url;
        this.readyState = 1;
    }

    setRequestHeader(name: string, value: string): void {
        this.reqHeaders[name.toLowerCase()] = value;
    }

    getAllResponseHeaders(): string {
        return Object.entries(this.resHeaders)
            .map(([k, v]) => `${k}: ${v}`)
            .join('\r\n');
    }

    getResponseHeader(name: string): string | null {
        return this.resHeaders[name.toLowerCase()] ?? null;
    }

    addEventListener(type: string, listener: () => void): void {
        let bucket = this.listeners.get(type);
        if (!bucket) {
            bucket = new Set();
            this.listeners.set(type, bucket);
        }
        bucket.add(listener);
    }

    removeEventListener(type: string, listener: () => void): void {
        this.listeners.get(type)?.delete(listener);
    }

    abort(): void {}

    send(rawBody: Document | XMLHttpRequestBodyInit | null = null): void {
        let parsed: unknown = rawBody;
        if (typeof rawBody === 'string') {
            try {
                parsed = JSON.parse(rawBody);
            } catch {
                parsed = rawBody;
            }
        }
        mockedState.capturedXhr.push({
            url: this.reqUrl,
            method: this.reqMethod,
            headers: { ...this.reqHeaders },
            data: parsed,
        });

        this.resHeaders =
            mockedState.precogStatus === 204
                ? {
                      precognition: 'true',
                      'precognition-success': 'true',
                  }
                : {
                      'content-type': 'application/json',
                      precognition: 'true',
                  };
        this.status = mockedState.precogStatus;
        this.statusText =
            mockedState.precogStatus === 204
                ? 'No Content'
                : mockedState.precogStatus === 200
                  ? 'OK'
                  : 'Unprocessable Entity';
        this.responseText = mockedState.precogBody;
        this.response = mockedState.precogBody;
        this.readyState = 4;

        this.onreadystatechange?.();
        this.onload?.();
        for (const fn of this.listeners.get('load') ?? []) {
            fn();
        }
        this.onloadend?.();
        for (const fn of this.listeners.get('loadend') ?? []) {
            fn();
        }
    }
}

function makeField(name: string, overrides: Partial<FieldSchema> = {}): FieldSchema {
    return {
        nodeType: 'field',
        component: 'text',
        name,
        path: name,
        label: name,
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
        ...overrides,
    };
}

function makeSubmitAction(overrides: Partial<ActionSchema> = {}): ActionSchema {
    return {
        type: 'submit',
        name: 'submit',
        label: 'Submit',
        loadingLabel: 'Submitting...',
        variant: 'primary',
        icon: null,
        disabled: false,
        conditions: { visible: null, disabled: null },
        confirm: null,
        url: null,
        postSubmit: 'stay_and_rehydrate',
        preserveFields: [],
        reloadOnly: [],
        ...overrides,
    };
}

function makeSchema(overrides: Partial<FormSchema> = {}): FormSchema {
    return {
        id: 'spam-telemetry-form',
        version: 1,
        contextToken: 'tok-initial',
        errorBag: 'spam-telemetry-form',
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
        initialValues: { email: 'user@example.com' },
        readOnlyValues: {},
        deprecatedFields: {},
        schema: [makeField('email')],
        actions: {
            position: 'footer',
            align: 'end',
            items: [makeSubmitAction()],
        },
        spam: {
            drivers: ['honeypot', 'turnstile'],
            honeypot: {
                fieldName: '_fb_hp_website',
                tokenField: '_fb_hp_token',
                token: 'signed-hp-tok',
            },
            captcha: {
                provider: 'turnstile',
                siteKey: 'ts-site-key',
            },
        },
        telemetry: {
            enabled: true,
            endpoint: '/_form-builder/contact/telemetry',
        },
        ...overrides,
    };
}

function parseBatchCall(mock: ReturnType<typeof vi.fn<typeof fetch>>, index = 0): {
    url: string;
    headers: Headers;
    keepalive: boolean | undefined;
    events: Array<Record<string, unknown>>;
} {
    const call = mock.mock.calls[index];
    expect(call).toBeDefined();
    const [rawUrl, init] = call ?? ['', undefined];
    const parsed = JSON.parse(String(init?.body ?? '{}')) as Record<string, unknown>;
    return {
        url: String(rawUrl),
        headers: new Headers(init?.headers),
        keepalive: init?.keepalive,
        events: Array.isArray(parsed.events)
            ? (parsed.events as Array<Record<string, unknown>>)
            : [],
    };
}

describe('Spam and Telemetry Integration', () => {
    const wrappers: VueWrapper[] = [];

    beforeEach(() => {
        mockedState.capturedXhr = [];
        mockedState.currentPage = { props: {}, flash: undefined };
        mockedState.precogStatus = 204;
        mockedState.precogBody = '';
        vi.stubGlobal('XMLHttpRequest', FakeXMLHttpRequest);
    });

    afterEach(() => {
        while (wrappers.length > 0) {
            wrappers.pop()?.unmount();
        }
        document.body.innerHTML = '';
        vi.unstubAllGlobals();
        vi.restoreAllMocks();
    });

    it('syncs contextToken before firing form_viewed when schema.id changes', async () => {
        const fetchMock = vi
            .fn<typeof fetch>()
            .mockImplementation(async () => new Response(null, { status: 204 }));
        vi.stubGlobal('fetch', fetchMock);

        const schemaRef = ref(
            makeSchema({
                id: 'form-alpha',
                contextToken: 'tok-alpha',
                telemetry: { enabled: true, endpoint: '/_form-builder/alpha/telemetry' },
            }),
        );

        const Host = defineComponent({
            setup() {
                useFormBuilder(() => schemaRef.value);
                return () => h('div');
            },
        });
        const wrapper = mount(Host);
        wrappers.push(wrapper);
        await flushPromises();

        expect(fetchMock).toHaveBeenCalledTimes(1);
        const first = parseBatchCall(fetchMock, 0);
        expect(first.headers.get('X-Form-Context-Token')).toBe('tok-alpha');
        expect(first.events).toEqual([{ event_type: 'form_viewed' }]);

        schemaRef.value = makeSchema({
            id: 'form-beta',
            contextToken: 'tok-beta',
            telemetry: { enabled: true, endpoint: '/_form-builder/beta/telemetry' },
        });
        await nextTick();
        await flushPromises();

        expect(fetchMock).toHaveBeenCalledTimes(2);
        const second = parseBatchCall(fetchMock, 1);
        expect(second.url).toBe('/_form-builder/beta/telemetry');
        expect(second.headers.get('X-Form-Context-Token')).toBe('tok-beta');
        expect(second.events).toEqual([{ event_type: 'form_viewed' }]);
    });

    it.each([
        'single_page',
        'split_preview',
        'outline_sidebar',
        'multi_step',
    ] as const)('renders FormSpamField before Submit ActionArea in %s layout without breaking out', (layoutKind) => {
        vi.stubGlobal(
            'fetch',
            vi.fn<typeof fetch>().mockImplementation(async () => new Response(null, { status: 204 })),
        );

        let schema: FormSchema;
        if (layoutKind === 'split_preview') {
            schema = makeSchema({
                id: 'spam-split-preview',
                ui: {
                    ...makeSchema().ui,
                    layout: 'split_preview',
                    splitPreview: { ratio: '50/50', previewPosition: 'right', sticky: true },
                },
            });
        } else if (layoutKind === 'outline_sidebar') {
            schema = makeSchema({
                id: 'spam-outline',
                ui: {
                    ...makeSchema().ui,
                    outlineSidebar: { enabled: true, position: 'left' },
                },
                schema: [
                    {
                        nodeType: 'container',
                        component: 'section',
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
                        children: [makeField('email')],
                    },
                ],
            });
        } else if (layoutKind === 'multi_step') {
            schema = makeSchema({
                id: 'spam-wizard',
                mode: 'multi_step',
                schema: [
                    {
                        nodeType: 'container',
                        component: 'step',
                        name: 'step_1',
                        path: 'step_1',
                        label: 'Step 1',
                        description: null,
                        icon: null,
                        columnSpan: { default: 12 },
                        columnStart: null,
                        disabled: false,
                        readonly: false,
                        conditions: { visible: null, disabled: null, readonly: null },
                        props: {},
                        children: [makeField('email')],
                    },
                ],
            });
        } else {
            schema = makeSchema({ id: 'spam-single-page' });
        }

        const wrapper = mount(FormRenderer, {
            props: { schema },
            slots:
                layoutKind === 'split_preview'
                    ? { preview: () => h('aside', { 'data-test': 'preview-pane' }, 'Preview') }
                    : undefined,
        });
        wrappers.push(wrapper);

        const captchaEl = wrapper.find(`[data-slot="${DATA_SLOT.SPAM_CAPTCHA}"]`).element;
        const actionAreaEl = wrapper.find(`[data-slot="${DATA_SLOT.actionArea}"]`).element;

        expect(captchaEl).toBeTruthy();
        expect(actionAreaEl).toBeTruthy();
        expect(
            Boolean(captchaEl.compareDocumentPosition(actionAreaEl) & Node.DOCUMENT_POSITION_FOLLOWING),
        ).toBe(true);
        // Same parent container proves FormSpamField did not break out of split_preview or outlineSidebar column
        expect(captchaEl.parentElement).toBe(actionAreaEl.parentElement);
    });

    it('keeps trailing FormSpamField placement for freeform mode', () => {
        vi.stubGlobal(
            'fetch',
            vi.fn<typeof fetch>().mockImplementation(async () => new Response(null, { status: 204 })),
        );

        const wrapper = mount(FormRenderer, {
            props: {
                schema: makeSchema({ mode: 'freeform', id: 'spam-freeform' }),
            },
            slots: {
                default: () => h('button', { type: 'submit', 'data-test': 'freeform-submit' }, 'Send'),
            },
        });
        wrappers.push(wrapper);

        const submitBtn = wrapper.find('[data-test="freeform-submit"]').element;
        const captchaEl = wrapper.find(`[data-slot="${DATA_SLOT.SPAM_CAPTCHA}"]`).element;
        expect(
            Boolean(submitBtn.compareDocumentPosition(captchaEl) & Node.DOCUMENT_POSITION_FOLLOWING),
        ).toBe(true);
    });

    it('forwards #captcha slot inside standalone FormModal and updates hidden token input', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn<typeof fetch>().mockImplementation(async () => new Response(null, { status: 204 })),
        );

        const wrapper = mount(FormModal, {
            attachTo: document.body,
            props: {
                open: true,
                schema: makeSchema({ mode: 'modal', id: 'modal-captcha-form' }),
            },
            slots: {
                captcha: (scope: Record<string, unknown>) =>
                    h(
                        'button',
                        {
                            type: 'button',
                            'data-test': 'modal-captcha-btn',
                            onClick: () => {
                                if (typeof scope.setToken === 'function') {
                                    scope.setToken('modal-verified-tok');
                                }
                            },
                        },
                        `Solve ${String(scope.provider ?? '')}`,
                    ),
            },
        });
        wrappers.push(wrapper);
        await flushPromises();

        const btn = document.body.querySelector('[data-test="modal-captcha-btn"]') as HTMLButtonElement | null;
        expect(btn).not.toBeNull();
        expect(btn?.textContent).toBe('Solve turnstile');

        btn?.click();
        await nextTick();

        const hidden = document.body.querySelector(
            'input[name="cf-turnstile-response"]',
        ) as HTMLInputElement | null;
        expect(hidden?.value).toBe('modal-verified-tok');
    });

    it('renders dynamic v-if #captcha slots reactively in FormRenderer and FormProvider', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn<typeof fetch>().mockImplementation(async () => new Response(null, { status: 204 })),
        );

        const showCaptcha = ref(false);
        const schema = makeSchema({ id: 'dynamic-slot-renderer' });

        const RendererHost = defineComponent({
            setup() {
                return () =>
                    h(
                        FormRenderer,
                        { schema },
                        showCaptcha.value
                            ? {
                                  captcha: () =>
                                      h('div', { 'data-test': 'dynamic-renderer-captcha' }, 'Ready'),
                              }
                            : undefined,
                    );
            },
        });
        const rendererWrapper = mount(RendererHost);
        wrappers.push(rendererWrapper);
        expect(rendererWrapper.find('[data-test="dynamic-renderer-captcha"]').exists()).toBe(false);

        showCaptcha.value = true;
        await nextTick();
        expect(rendererWrapper.find('[data-test="dynamic-renderer-captcha"]').exists()).toBe(true);

        const showProviderCaptcha = ref(false);
        const ProviderHost = defineComponent({
            setup() {
                return () =>
                    h(
                        FormProvider,
                        { schema: makeSchema({ id: 'dynamic-slot-provider' }) },
                        {
                            default: () => h('div', 'Fields'),
                            ...(showProviderCaptcha.value
                                ? {
                                      captcha: () =>
                                          h(
                                              'div',
                                              { 'data-test': 'dynamic-provider-captcha' },
                                              'Provider Ready',
                                          ),
                                  }
                                : {}),
                        },
                    );
            },
        });
        const providerWrapper = mount(ProviderHost);
        wrappers.push(providerWrapper);
        expect(providerWrapper.find('[data-test="dynamic-provider-captcha"]').exists()).toBe(false);

        showProviderCaptcha.value = true;
        await nextTick();
        expect(providerWrapper.find('[data-test="dynamic-provider-captcha"]').exists()).toBe(true);
    });

    it('treats _spam errors as form-level entries in FormErrorSummary without prefix or dead anchor', () => {
        const wrapper = mount(FormErrorSummary, {
            props: {
                errors: {
                    _spam: ['CAPTCHA verification failed. Please try again.'],
                    email: ['The email field is required.'],
                },
            },
        });
        wrappers.push(wrapper);

        const items = wrapper.findAll('li');
        expect(items).toHaveLength(2);
        expect(items[0]?.text()).toBe('CAPTCHA verification failed. Please try again.');
        expect(items[0]?.find('a').exists()).toBe(false);
        expect(wrapper.text()).not.toContain('_spam:');
        expect(items[1]?.find('a').exists()).toBe(true);
    });

    it('isolates one-shot spam payload injection from Precognition validation requests', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn<typeof fetch>().mockImplementation(async () => new Response(null, { status: 204 })),
        );

        const captured: { data: Record<string, unknown> | null } = { data: null };
        const postSpy = vi.spyOn(router, 'post').mockImplementation((_url, data, options) => {
            captured.data = (data ?? null) as Record<string, unknown> | null;
            options?.onFinish?.({} as InertiaActiveVisit);
        });

        let runtime!: FormBuilderRuntime;
        const Host = defineComponent({
            setup() {
                runtime = useFormBuilder(() =>
                    makeSchema({
                        id: 'one-shot-spam-form',
                        validation: {
                            mode: 'per_field',
                            usePrecognition: true,
                            endpoint: '/validate-precog',
                            debounceMs: 100,
                        },
                    }),
                );
                return () => h('div');
            },
        });
        const wrapper = mount(Host);
        wrappers.push(wrapper);

        runtime.setHoneypotValue?.('bot-entry');
        runtime.setCaptchaToken?.('turnstile-once-tok');

        // 1. Precognition before submit must NOT include spam fields
        await runtime.validateFields(['email']);
        expect(mockedState.capturedXhr).toHaveLength(1);
        const beforeData = mockedState.capturedXhr[0]?.data as Record<string, unknown>;
        expect(beforeData).not.toHaveProperty('_fb_hp_website');
        expect(beforeData).not.toHaveProperty('_fb_hp_token');
        expect(beforeData).not.toHaveProperty('cf-turnstile-response');

        // 2. Final submit MUST include spam fields
        await runtime.submit();
        expect(captured.data).not.toBeNull();
        expect(captured.data?._fb_hp_website).toBe('bot-entry');
        expect(captured.data?._fb_hp_token).toBe('signed-hp-tok');
        expect(captured.data?.['cf-turnstile-response']).toBe('turnstile-once-tok');

        // 3. Subsequent Precognition MUST NOT leak spam fields (one-shot reset)
        await runtime.validateFields(['email']);
        expect(mockedState.capturedXhr).toHaveLength(2);
        const afterData = mockedState.capturedXhr[1]?.data as Record<string, unknown>;
        expect(afterData).not.toHaveProperty('_fb_hp_website');
        expect(afterData).not.toHaveProperty('_fb_hp_token');
        expect(afterData).not.toHaveProperty('cf-turnstile-response');

        // 4. Even if submit throws synchronously, finally resets one-shot flag
        postSpy.mockImplementationOnce(() => {
            throw new Error('Sync submit boom');
        });
        await runtime.submit();
        await runtime.validateFields(['email']);
        expect(mockedState.capturedXhr).toHaveLength(3);
        const afterThrowData = mockedState.capturedXhr[2]?.data as Record<string, unknown>;
        expect(afterThrowData).not.toHaveProperty('_fb_hp_website');
        expect(afterThrowData).not.toHaveProperty('_fb_hp_token');
        expect(afterThrowData).not.toHaveProperty('cf-turnstile-response');
    });

    it('batches validation_failed telemetry skipping _form/_spam/_warnings and does not auto-send form_submitted', async () => {
        const fetchMock = vi
            .fn<typeof fetch>()
            .mockImplementation(async () => new Response(null, { status: 204 }));
        vi.stubGlobal('fetch', fetchMock);

        const postSpy = vi.spyOn(router, 'post').mockImplementation((_url, _data, options) => {
            options?.onError?.({
                email: 'Invalid email',
                name: 'Required',
                _form: 'Form error',
                _spam: 'Spam rejected',
                _warnings: 'Soft warning',
            });
            options?.onFinish?.({} as InertiaActiveVisit);
        });

        let runtime!: FormBuilderRuntime;
        const Host = defineComponent({
            setup() {
                runtime = useFormBuilder(() => makeSchema({ id: 'batched-validation-form' }));
                return () => h('div');
            },
        });
        const wrapper = mount(Host);
        wrappers.push(wrapper);
        await flushPromises();
        fetchMock.mockClear();

        await runtime.submit();
        await flushPromises();

        expect(fetchMock).toHaveBeenCalledTimes(1);
        const batch = parseBatchCall(fetchMock, 0);
        expect(batch.events).toEqual([
            { event_type: 'validation_failed', field_path: 'email', rule_name: 'validation' },
            { event_type: 'validation_failed', field_path: 'name', rule_name: 'validation' },
        ]);

        // Now verify successful submit clears captchaToken on stay_and_rehydrate and does NOT send form_submitted
        fetchMock.mockClear();
        runtime.setCaptchaToken?.('single-use-captcha-token');
        postSpy.mockImplementationOnce((_url, _data, options) => {
            const page: Partial<InertiaPage> = {
                component: 'Test',
                url: '/submit',
                version: null,
                clearHistory: false,
                encryptHistory: false,
                props: {
                    errors: {},
                    flash: {
                        formBuilder: {
                            formId: 'batched-validation-form',
                            postSubmit: 'stay_and_rehydrate',
                            initialValues: { email: 'updated@example.com' },
                        },
                    },
                },
                flash: {},
                rememberedState: {},
            };
            options?.onSuccess?.(page as InertiaPage);
            options?.onFinish?.({} as InertiaActiveVisit);
        });

        await runtime.submit();
        await flushPromises();

        expect(runtime.spamState?.captchaToken).toBe('');
        expect(fetchMock).not.toHaveBeenCalled();
    });

    it('clears captchaToken on JSON stay_and_rehydrate submit and skips step_dropped when submitted', async () => {
        const fetchMock = vi.fn<typeof fetch>().mockImplementation(async (input) => {
            if (String(input) === '/submit') {
                return new Response(
                    JSON.stringify({
                        formId: 'json-wizard-form',
                        postSubmit: 'stay_and_rehydrate',
                        initialValues: { email: 'saved@example.com' },
                    }),
                    { status: 200, headers: { 'Content-Type': 'application/json' } },
                );
            }
            return new Response(null, { status: 204 });
        });
        vi.stubGlobal('fetch', fetchMock);

        const makeWizardSchema = (id: string): FormSchema =>
            makeSchema({
                id,
                mode: 'multi_step',
                schema: [
                    {
                        nodeType: 'container',
                        component: 'step',
                        name: 'details',
                        path: 'details',
                        label: 'Details',
                        description: null,
                        icon: null,
                        columnSpan: { default: 12 },
                        columnStart: null,
                        disabled: false,
                        readonly: false,
                        conditions: { visible: null, disabled: null, readonly: null },
                        props: {},
                        children: [makeField('email')],
                    },
                ],
            });

        // 1. Submitted multi-step form: clears captchaToken, no form_submitted, no step_dropped on unmount
        let submittedRuntime!: FormBuilderRuntime;
        const SubmittedHost = defineComponent({
            setup() {
                submittedRuntime = useFormBuilder(() => makeWizardSchema('json-wizard-form'), {
                    submitMode: 'json',
                });
                return () => h('div');
            },
        });
        const submittedWrapper = mount(SubmittedHost);
        await flushPromises();
        fetchMock.mockClear();

        submittedRuntime.setCaptchaToken?.('json-captcha-tok');
        await submittedRuntime.submit();
        await flushPromises();

        expect(submittedRuntime.spamState?.captchaToken).toBe('');
        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(String(fetchMock.mock.calls[0]?.[0])).toBe('/submit');

        fetchMock.mockClear();
        submittedWrapper.unmount();
        await flushPromises();
        expect(fetchMock).not.toHaveBeenCalled();

        // 2. Unsubmitted multi-step form: pagehide emits step_dropped once with keepalive: true, unmount dedupes
        const AbandonedHost = defineComponent({
            setup() {
                useFormBuilder(() => makeWizardSchema('abandoned-wizard-form'));
                return () => h('div');
            },
        });
        const abandonedWrapper = mount(AbandonedHost);
        await flushPromises();
        fetchMock.mockClear();

        window.dispatchEvent(new Event('pagehide'));
        abandonedWrapper.unmount();
        await flushPromises();

        expect(fetchMock).toHaveBeenCalledTimes(1);
        const dropBatch = parseBatchCall(fetchMock, 0);
        expect(dropBatch.keepalive).toBe(true);
        expect(dropBatch.headers.get('X-Form-Context-Token')).toBe('tok-initial');
        expect(dropBatch.events).toEqual([{ event_type: 'step_dropped', step_name: 'details' }]);
    });

    it('emits zero step_dropped events on pagehide and unmount in view mode with steps', async () => {
        const fetchMock = vi
            .fn<typeof fetch>()
            .mockImplementation(async () => new Response(null, { status: 204 }));
        vi.stubGlobal('fetch', fetchMock);

        let runtime!: FormBuilderRuntime;
        const ViewHost = defineComponent({
            setup() {
                runtime = useFormBuilder(() =>
                    makeSchema({
                        id: 'view-wizard-form',
                        mode: 'view',
                        schema: [
                            {
                                nodeType: 'container',
                                component: 'step',
                                name: 'details',
                                path: 'details',
                                label: 'Details',
                                description: null,
                                icon: null,
                                columnSpan: { default: 12 },
                                columnStart: null,
                                disabled: false,
                                readonly: false,
                                conditions: { visible: null, disabled: null, readonly: null },
                                props: {},
                                children: [makeField('email')],
                            },
                        ],
                    }),
                );
                return () => h('div');
            },
        });
        const wrapper = mount(ViewHost);
        await flushPromises();
        expect(runtime.activeStep.value).toBe('details');
        fetchMock.mockClear();

        window.dispatchEvent(new Event('pagehide'));
        wrapper.unmount();
        await flushPromises();

        expect(fetchMock).not.toHaveBeenCalled();
    });
});
