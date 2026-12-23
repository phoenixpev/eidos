import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { computed, defineComponent, h, nextTick, ref, shallowRef } from 'vue';
import {
    ActionButton,
    BOT_CLEARANCE_HEADER,
    CheckboxGroupField,
    ENGINE_VERSION,
    FORM_RUNTIME_KEY,
    FileUploadField,
    FormProvider,
    FormRenderer,
    ImageUploadField,
    RadioGroupField,
    TIMER_EXPIRED_HEADER,
    TIMER_START_HEADER,
    createRegistry,
    createServerAutosaveDriver,
    registerBotDriver,
    resetBotClearanceCache,
    useAutosave,
    useFormBuilder,
    useServerConditions,
    type ActionSchema,
    type BotClientDriver,
    type BotDetectionSchema,
    type FieldSchema,
    type FormBuilderRuntime,
    type FormSchema,
    type QuizResult,
    type SchemaVariables,
} from '@/index';

const mockPrecogState = vi.hoisted(() => ({
    lastValidateConfig: null as {
        only?: string[];
        headers?: Record<string, string>;
        onPrecognitionSuccess?: (response?: {
            status?: number;
            headers?: unknown;
            data?: unknown;
        }) => void;
        onFinish?: () => void;
    } | null,
    nextSuccessResponse: {
        status: 204,
        headers: new Headers({ 'Precognition-Success': 'true' }),
        data: undefined as unknown,
    },
    submitCalls: [] as Array<{ method: string; url: string; options: Record<string, unknown> }>,
    nextSubmitPage: null as unknown,
    reset() {
        this.lastValidateConfig = null;
        this.nextSuccessResponse = {
            status: 204,
            headers: new Headers({ 'Precognition-Success': 'true' }),
            data: undefined,
        };
        this.submitCalls = [];
        this.nextSubmitPage = null;
    },
}));

vi.mock('@inertiajs/vue3', async () => {
    const vue = await import('vue');
    return {
        usePage: () => vue.reactive({ props: { flash: {} } }),
        router: { reload: vi.fn() },
        Link: vue.defineComponent({
            props: { href: { type: String, default: '#' } },
            setup(props, { slots }) {
                return () => vue.h('a', { href: props.href }, slots.default?.());
            },
        }),
        useForm: (initial: Record<string, unknown>) => {
            const form: Record<string, unknown> = {
                ...initial,
                errors: {},
                processing: false,
                validating: false,
                transform(fn: (data: Record<string, unknown>) => Record<string, unknown>) {
                    form._transform = fn;
                    return form;
                },
                withPrecognition() {
                    return form;
                },
                withAllErrors() {
                    return form;
                },
                setValidationTimeout() {
                    return form;
                },
                clearErrors() {
                    form.errors = {};
                },
                validate(config: NonNullable<typeof mockPrecogState.lastValidateConfig>) {
                    mockPrecogState.lastValidateConfig = config;
                    config.onPrecognitionSuccess?.(mockPrecogState.nextSuccessResponse);
                    config.onFinish?.();
                },
                submit(method: string, url: string, options: Record<string, unknown>) {
                    mockPrecogState.submitCalls.push({ method, url, options });
                    if (mockPrecogState.nextSubmitPage !== null) {
                        const onSuccess = options.onSuccess as ((page: unknown) => void) | undefined;
                        onSuccess?.(mockPrecogState.nextSubmitPage);
                    }
                    const onFinish = options.onFinish as (() => void) | undefined;
                    onFinish?.();
                },
            };
            return form;
        },
    };
});

function jsonResponse(
    body: unknown,
    status = 200,
    extraHeaders: Record<string, string> = {},
): Response {
    return new Response(JSON.stringify(body), {
        status,
        headers: {
            'content-type': 'application/json',
            ...extraHeaders,
        },
    });
}

function makeField(overrides: Partial<FieldSchema> = {}): FieldSchema {
    return {
        nodeType: 'field',
        component: 'text',
        name: 'phone',
        path: 'phone',
        label: 'Phone',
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

function makeAction(overrides: Partial<ActionSchema> = {}): ActionSchema {
    return {
        type: 'submit',
        name: 'submit',
        label: 'Submit',
        loadingLabel: 'Submitting...',
        variant: 'primary',
        icon: null,
        disabled: false,
        conditions: {
            visible: null,
            disabled: null,
        },
        confirm: null,
        url: null,
        postSubmit: null,
        preserveFields: [],
        reloadOnly: [],
        ...overrides,
    };
}

function makeSchema(overrides: Partial<FormSchema> = {}): FormSchema {
    return {
        id: 'wave4e-form',
        version: 1,
        contextToken: 'ctx-wave4e-token',
        errorBag: 'wave4eForm',
        mode: 'single_page',
        endpoint: { url: '/forms/wave4e-form', method: 'POST' },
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
            errorDisplay: { strategy: 'all', placement: 'inline' },
            modal: { size: 'md', side: 'right', hideTitle: false },
        },
        validation: {
            mode: 'on_submit',
            usePrecognition: true,
            endpoint: '/forms/wave4e-form/validate',
            debounceMs: 0,
        },
        autosave: {
            enabled: false,
            driver: 'null',
            debounceMs: 100,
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
        initialValues: { phone: '', choice: null, choice_other: '' },
        readOnlyValues: {},
        deprecatedFields: {},
        schema: [makeField()],
        actions: {
            position: 'footer',
            align: 'end',
            items: [makeAction()],
        },
        ...overrides,
    };
}

function makeBotDetectionSchema(endpoints: BotDetectionSchema['endpoints']): BotDetectionSchema {
    return {
        version: 1,
        endpoints,
        verifyEndpoint: '/forms/wave4e-form/bot/verify',
        load: 'eager',
        clientTimeoutMs: 2000,
        detectors: [{ name: 'fake', driver: 'fake', token: 'fake-bot-token' }],
        stepUp: null,
        disclosure: null,
        consent: null,
    };
}

function createFakeBotDriver(): BotClientDriver {
    return {
        load: vi.fn(async () => undefined),
        payload: vi.fn(async () => ({ driver: 'fake', token: 'fake-bot-token' })),
    };
}

describe('Wave 4E frontend choke-point integration', () => {
    beforeEach(() => {
        mockPrecogState.reset();
        resetBotClearanceCache();
        registerBotDriver('fake', async () => createFakeBotDriver());
    });

    afterEach(() => {
        vi.restoreAllMocks();
        vi.useRealTimers();
    });

    it('registers Tier 1 core fields, question-pool layout, and map adapters without plugin leaks', () => {
        const registry = createRegistry();
        for (const fieldKey of [
            'tree-select',
            'duration',
            'month',
            'year',
            'week',
            'unit-number',
            'morph-to-select',
        ]) {
            expect(registry.resolveField(fieldKey)).not.toBeNull();
        }
        expect(registry.resolveLayout('question-pool')).not.toBeNull();

        const adapter = {
            name: 'custom-map',
            mount: vi.fn(() => ({
                setView: vi.fn(),
                getCenter: (): [number, number] => [0, 0],
                setMarker: vi.fn(),
                destroy: vi.fn(),
            })),
        };
        registry.registerMapAdapter('custom-map', adapter);
        expect(registry.resolveMapAdapter('custom-map')).toBe(adapter);
        expect(registry.resolveMapAdapter('missing')).toBeNull();
    });

    it('runs submit interceptors sequentially, supports abort, and unregisters idempotently', async () => {
        const order: string[] = [];
        let runtime!: FormBuilderRuntime;

        const Probe = defineComponent({
            setup() {
                runtime = useFormBuilder(() => makeSchema());
                return () => h('div');
            },
        });
        mount(Probe);

        const unregisterA = runtime.registerSubmitInterceptor?.('a', async () => {
            order.push('a');
        });
        const unregisterB = runtime.registerSubmitInterceptor?.('b', async () => {
            order.push('b');
            return 'abort';
        });

        await runtime.submit();
        expect(order).toEqual(['a', 'b']);
        expect(mockPrecogState.submitCalls).toHaveLength(0);

        // Replacing key 'b' prevents stale unregisterB from removing the replacement.
        const unregisterB2 = runtime.registerSubmitInterceptor?.('b', async () => {
            order.push('b2');
        });
        unregisterB?.();

        order.length = 0;
        await runtime.submit();
        expect(order).toEqual(['a', 'b2']);
        expect(mockPrecogState.submitCalls).toHaveLength(1);

        unregisterA?.();
        unregisterB2?.();
    });

    it('applies Precognition HTTP 200 { normalized } wire values to runtime state', async () => {
        let runtime!: FormBuilderRuntime;
        const Probe = defineComponent({
            setup() {
                runtime = useFormBuilder(() =>
                    makeSchema({ initialValues: { phone: '07700 900123' } }),
                );
                return () => h('div');
            },
        });
        mount(Probe);

        mockPrecogState.nextSuccessResponse = {
            status: 200,
            headers: new Headers({ 'Precognition-Success': 'true' }),
            data: { normalized: { phone: '+447700900123' } },
        };

        const valid = await runtime.validateFields(['phone']);
        expect(valid).toBe(true);
        expect(runtime.getValue('phone')).toBe('+447700900123');
    });

    it('forwards X-Form-Bot-Clearance on server autosave when bot mode is clearance', async () => {
        const fetchMock = vi.spyOn(globalThis, 'fetch').mockImplementation(async () =>
            jsonResponse({ savedAt: '2026-12-23T00:00:00.000Z', version: 1 }),
        );

        const driver = createServerAutosaveDriver();
        await driver.save(
            {
                savedAt: '2026-12-23T00:00:00.000Z',
                version: 1,
                lastActiveStep: null,
                values: { phone: '+447700900123' },
                meta: { capacity_holds: { session: 'abc123digest' } },
            },
            {
                formId: 'wave4e-form',
                version: 1,
                endpoint: '/forms/wave4e-form/autosave',
                contextToken: 'ctx-wave4e-token',
                ttlHours: 24,
                clientTabId: 'tab-1',
                botClearance: 'clr-autosave-1',
            },
        );

        const [, init] = fetchMock.mock.calls[0]!;
        const headers = init?.headers as Record<string, string>;
        expect(headers[BOT_CLEARANCE_HEADER]).toBe('clr-autosave-1');
        expect(JSON.parse(String(init?.body))).toMatchObject({
            meta: { capacity_holds: { session: 'abc123digest' } },
        });

        // Verify useAutosave passes clearance resolved from getBotClearance.
        const saveSpy = vi.fn(
            async (
                _entry: unknown,
                _ctx: { botClearance?: string | null },
            ) => ({
                savedAt: '2026-12-23T00:00:00.000Z',
                version: 1,
            }),
        );
        let autosaveCtrl!: ReturnType<typeof useAutosave>;
        const Host = defineComponent({
            setup() {
                autosaveCtrl = useAutosave({
                    formId: 'wave4e-form',
                    version: 1,
                    config: {
                        enabled: true,
                        driver: 'database',
                        debounceMs: 0,
                        endpoint: '/forms/wave4e-form/autosave',
                        ttlHours: 24,
                        pendingRestore: null,
                    },
                    contextToken: 'ctx-wave4e-token',
                    getValues: () => ({ phone: '123' }),
                    getBotClearance: async () => 'clr-from-hook',
                    driver: {
                        save: saveSpy,
                        load: async () => null,
                        clear: async () => undefined,
                    },
                });
                return () => h('div');
            },
        });
        mount(Host, {
            global: {
                plugins: [],
            },
        });
        await autosaveCtrl.saveNow();
        expect(saveSpy).toHaveBeenCalledTimes(1);
        expect(saveSpy.mock.calls[0]?.[1]).toMatchObject({
            botClearance: 'clr-from-hook',
        });
    });

    it('forwards X-Form-Bot-Clearance on FileUploadField and ImageUploadField temp uploads', async () => {
        const fetchMock = vi.spyOn(globalThis, 'fetch').mockImplementation(async (url) => {
            if (String(url).includes('/bot/verify')) {
                return jsonResponse({ clearance: 'clr-upload-xyz', expiresIn: 300 });
            }
            return jsonResponse({
                token: 'tmp_abc',
                name: 'photo.png',
                size: 12,
                mime: 'image/png',
                status: 'clean',
            });
        });

        const fileField = makeField({
            component: 'file',
            name: 'doc',
            path: 'doc',
            label: 'Document',
            props: { uploadEndpoint: '/forms/wave4e-form/uploads/temp' },
        });
        const imageField = makeField({
            component: 'image',
            name: 'avatar',
            path: 'avatar',
            label: 'Avatar',
            props: { uploadEndpoint: '/forms/wave4e-form/uploads/temp' },
        });
        const schema = makeSchema({
            botDetection: makeBotDetectionSchema({ uploads: 'clearance' }),
            schema: [fileField, imageField],
        });

        const fileWrapper = mount(FormProvider, {
            props: { schema },
            slots: {
                default: () =>
                    h(FileUploadField, {
                        id: 'doc-input',
                        field: fileField,
                        modelValue: null,
                        errors: [],
                        disabled: false,
                        readonly: false,
                        required: false,
                        loading: false,
                    }),
            },
        });

        const docInput = fileWrapper.find('input[type="file"]');
        const docFile = new File(['hello'], 'doc.pdf', { type: 'application/pdf' });
        Object.defineProperty(docInput.element, 'files', { value: [docFile] });
        await docInput.trigger('change');
        await flushPromises();

        const docUploadCall = fetchMock.mock.calls.find(([url]) =>
            String(url).includes('/uploads/temp'),
        );
        expect(docUploadCall).toBeDefined();
        expect((docUploadCall![1]?.headers as Record<string, string>)[BOT_CLEARANCE_HEADER]).toBe(
            'clr-upload-xyz',
        );

        fetchMock.mockClear();

        const imageWrapper = mount(FormProvider, {
            props: { schema },
            slots: {
                default: () =>
                    h(ImageUploadField, {
                        id: 'avatar-input',
                        field: imageField,
                        modelValue: null,
                        errors: [],
                        disabled: false,
                        readonly: false,
                        required: false,
                        loading: false,
                    }),
            },
        });

        const imgInput = imageWrapper.find('input[type="file"]');
        const imgFile = new File(['pngbytes'], 'photo.png', { type: 'image/png' });
        Object.defineProperty(imgInput.element, 'files', { value: [imgFile] });
        await imgInput.trigger('change');
        await flushPromises();

        const imgUploadCall = fetchMock.mock.calls.find(([url]) =>
            String(url).includes('/uploads/temp'),
        );
        expect(imgUploadCall).toBeDefined();
        expect((imgUploadCall![1]?.headers as Record<string, string>)[BOT_CLEARANCE_HEADER]).toBe(
            'clr-upload-xyz',
        );
    });

    it('renders RadioGroupField layout="scale" with FormScale and preserves inline + companion allowOther', async () => {
        const scaleField = makeField({
            component: 'radio-group',
            name: 'nps',
            path: 'nps',
            label: 'How likely are you to recommend us?',
            props: { layout: 'scale', colorize: true },
            reporting: {
                kind: 'nps',
                scale: { min: 0, max: 10 },
                reverseScored: false,
                construct: null,
                exclude: [],
            },
            options: Array.from({ length: 11 }, (_, i) => ({
                value: i,
                label: i === 0 ? 'Not likely' : i === 10 ? 'Very likely' : String(i),
            })),
        });

        const scaleWrapper = mount(RadioGroupField, {
            props: {
                id: 'nps',
                field: scaleField,
                modelValue: 9,
                errors: [],
                disabled: false,
                readonly: false,
                required: false,
                loading: false,
            },
        });

        expect(scaleWrapper.find('[data-slot="scale"]').exists()).toBe(true);
        expect(scaleWrapper.findAll('[data-slot="scale-item"]')).toHaveLength(11);

        // Wave 4A inline allowOther BC: emits { value, other }.
        const inlineField = makeField({
            component: 'radio-group',
            name: 'source',
            path: 'source',
            label: 'Source',
            props: { allowOther: { sentinel: '__other__', label: 'Other', placeholder: 'Tell us' } },
            options: [{ value: 'web', label: 'Web' }],
        });
        const inlineWrapper = mount(RadioGroupField, {
            props: {
                id: 'source-inline',
                field: inlineField,
                modelValue: { value: '__other__', other: 'Friend' },
                errors: [],
                disabled: false,
                readonly: false,
                required: false,
                loading: false,
            },
        });
        const inlineOtherInput = inlineWrapper.find('[data-slot="other-input"]');
        expect(inlineOtherInput.exists()).toBe(true);
        await inlineOtherInput.setValue('Conference');
        expect(inlineWrapper.emitted('update:modelValue')?.at(-1)).toEqual([
            { value: '__other__', other: 'Conference' },
        ]);

        // Wave 4E companion allowOther: scalar modelValue + companion path write.
        const companionField = makeField({
            component: 'radio-group',
            name: 'choice',
            path: 'choice',
            label: 'Choice',
            options: [
                { value: 'a', label: 'Alpha' },
                { value: 'other', label: 'Other' },
            ],
            other: {
                value: 'other',
                label: 'Other',
                path: 'choice_other',
                inputLabel: 'Please specify your choice',
                placeholder: 'Type here',
                maxLength: 100,
                required: true,
            },
        });

        let runtime!: FormBuilderRuntime;
        const companionWrapper = mount(FormProvider, {
            props: {
                schema: makeSchema({
                    initialValues: { choice: 'other', choice_other: '' },
                    schema: [companionField],
                }),
            },
            slots: {
                default: ({ form }: { form: FormBuilderRuntime }) => {
                    runtime = form;
                    return h(RadioGroupField, {
                        id: 'choice-companion',
                        field: companionField,
                        modelValue: runtime.getValue('choice') as string | null,
                        errors: [],
                        disabled: false,
                        readonly: false,
                        required: false,
                        loading: false,
                        'onUpdate:modelValue': (val) => runtime.setValue('choice', val),
                    });
                },
            },
        });

        const companionInput = companionWrapper.find('[data-slot="other-input"]');
        expect(companionInput.exists()).toBe(true);
        await companionInput.setValue('Custom option');
        expect(runtime.getValue('choice')).toBe('other');
        expect(runtime.getValue('choice_other')).toBe('Custom option');

        // CheckboxGroupField emits exclusive-cleared on runtime bus.
        const emittedEvents: unknown[] = [];
        const exclField = makeField({
            component: 'checkbox-group',
            name: 'topics',
            path: 'topics',
            label: 'Topics',
            options: [
                { value: 'a', label: 'A' },
                { value: 'none', label: 'None', exclusive: true },
            ],
        });
        const exclWrapper = mount(FormProvider, {
            props: {
                schema: makeSchema({
                    initialValues: { topics: ['a'] },
                    schema: [exclField],
                }),
                onExclusiveCleared: (payload: unknown) => emittedEvents.push(payload),
            },
            slots: {
                default: ({ form }: { form: FormBuilderRuntime }) =>
                    h(CheckboxGroupField, {
                        id: 'topics',
                        field: exclField,
                        modelValue: form.getValue('topics') as string[],
                        errors: [],
                        disabled: false,
                        readonly: false,
                        required: false,
                        loading: false,
                        'onUpdate:modelValue': (val) => form.setValue('topics', val),
                    }),
            },
        });
        const noneBox = exclWrapper.find('#topics-opt-none');
        await noneBox.trigger('click');
        await nextTick();
        expect(emittedEvents).toEqual([{ path: 'topics', selected: 'none', cleared: ['a'] }]);
    });

    it('renders FormQuizResult on show_quiz_result and emits quiz-graded', async () => {
        const quizResult: QuizResult = {
            attemptId: 'att_1',
            attemptNumber: 1,
            attemptsRemaining: 2,
            retryAvailableAt: null,
            scoreRaw: 8,
            scoreMax: 10,
            scorePercent: 80,
            passMark: 70,
            passed: true,
            revealed: true,
            view: 'summary',
            sections: [{ name: 'core', label: 'Core', raw: 8, max: 10 }],
            questions: [],
        };

        mockPrecogState.nextSubmitPage = {
            props: {
                flash: {
                    formBuilder: {
                        formId: 'quiz-form',
                        postSubmit: 'show_quiz_result',
                        receipt: { quizResult },
                    },
                },
            },
        };

        const graded: unknown[] = [];
        const wrapper = mount(FormRenderer, {
            props: {
                schema: makeSchema({
                    id: 'quiz-form',
                    quiz: {
                        attemptsAllowed: 3,
                        feedback: 'after_submit',
                        passMark: 70,
                        showPoints: true,
                        resultView: 'summary',
                        startAttemptEndpoint: '/forms/quiz-form/quiz/attempts',
                        checkEndpoint: '/forms/quiz-form/quiz/check',
                    },
                }),
                onQuizGraded: (payload: unknown) => graded.push(payload),
            },
        });

        await wrapper.find('form').trigger('submit');
        await flushPromises();

        expect(mockPrecogState.submitCalls).toHaveLength(1);
        expect(wrapper.find('[data-slot="quiz-result"]').exists()).toBe(true);
        expect(wrapper.text()).toContain('8 / 10, 80%');
        expect(graded).toEqual([
            {
                attemptId: 'att_1',
                scorePercent: 80,
                passed: true,
            },
        ]);
    });

    it('sends X-Form-Timer-Start and renders FormTimerStart gate when startOn=start_button', async () => {
        const wrapper = mount(FormRenderer, {
            props: {
                schema: makeSchema({
                    id: 'timed-form',
                    timers: {
                        durationSeconds: 300,
                        startOn: 'start_button',
                        onExpire: 'warn_only',
                        warnAt: [60],
                        essential: false,
                        graceSeconds: 30,
                        extendable: { times: 10, addMinutes: 2, promptSeconds: 30 },
                        adjustable: { maxMultiplier: 2 },
                        pausable: { allowed: true, maxPauses: 1, maxTotalSeconds: 60 },
                        endpoint: '/forms/timed-form/timer',
                    },
                }),
            },
        });

        expect(wrapper.find('[data-slot="form-timer-start"]').exists()).toBe(true);
        expect(wrapper.find('input[name="phone"]').exists()).toBe(false);

        // First-interaction timer sends X-Form-Timer-Start header on submit.
        let runtime!: FormBuilderRuntime;
        const Probe = defineComponent({
            setup() {
                runtime = useFormBuilder(() =>
                    makeSchema({
                        id: 'fi-form',
                        timers: {
                            durationSeconds: 120,
                            startOn: 'first_interaction',
                            onExpire: 'warn_only',
                            warnAt: [30],
                            essential: true,
                            graceSeconds: 15,
                            endpoint: '/forms/fi-form/timer',
                        },
                    }),
                );
                return () => h('div');
            },
        });
        mount(Probe);

        runtime.setValue('phone', '555-0100', undefined, { source: 'user' });
        await runtime.submit();
        const headers = mockPrecogState.submitCalls[0]?.options.headers as Record<string, string>;
        expect(headers[TIMER_START_HEADER]).toBe('form');
        expect(headers[TIMER_EXPIRED_HEADER]).toBeUndefined();
    });

    it('hashes $context.* and $user.* runtime variables into useServerConditions cacheKey', async () => {
        const vars = ref<SchemaVariables>({
            context: { region: 'US' },
            user: { authenticated: true, role: 'member' },
        });
        const fetchMock = vi
            .fn<typeof fetch>()
            .mockResolvedValueOnce(jsonResponse({ flags: { allowSpecial: false } }))
            .mockResolvedValueOnce(jsonResponse({ flags: { allowSpecial: true } }));

        let sc!: ReturnType<typeof useServerConditions>;
        const Host = defineComponent({
            setup() {
                sc = useServerConditions({
                    specs: {
                        allowSpecial: {
                            dependsOn: ['$context.region', '$user.role'],
                            debounceMs: 0,
                            pending: 'assume_false',
                        },
                    },
                    state: {},
                    variables: () => vars.value,
                    endpoint: '/forms/wave4e-form/conditions',
                    contextToken: 'ctx-wave4e-token',
                    fetchImpl: fetchMock,
                });
                return () => h('div');
            },
        });
        mount(Host);

        // First change invalidates seeded entry and triggers fetch #1 for $context.region='EU'.
        vars.value = {
            context: { region: 'EU' },
            user: { authenticated: true, role: 'member' },
        };
        await nextTick();
        await sc.flush();
        expect(sc.getValue('allowSpecial')).toBe(false);
        expect(fetchMock).toHaveBeenCalledTimes(1);

        // Changing $user.role produces a distinct cacheKey and triggers fetch #2.
        vars.value = {
            context: { region: 'EU' },
            user: { authenticated: true, role: 'admin' },
        };
        await nextTick();
        await sc.flush();
        expect(fetchMock).toHaveBeenCalledTimes(2);
        expect(sc.getValue('allowSpecial')).toBe(true);

        // Reverting to EU+member hits cache cleanly (still 2 fetches).
        vars.value = {
            context: { region: 'EU' },
            user: { authenticated: true, role: 'member' },
        };
        await nextTick();
        await sc.flush();
        expect(fetchMock).toHaveBeenCalledTimes(2);
        expect(sc.getValue('allowSpecial')).toBe(false);
    });

    it('evaluates ActionButton v2 conditions via runtime.conditions.evaluate for midnight rollover', async () => {
        const clockVersion = shallowRef(0);
        const evalSpy = vi.fn(() => clockVersion.value > 0);
        const fakeRuntime = {
            values: {},
            computedVariables: computed(() => ({})),
            visibleSteps: computed(() => []),
            currentStepIndex: computed(() => 0),
            earlyEnd: shallowRef(null),
            schema: shallowRef(makeSchema({ engine: { version: ENGINE_VERSION, locale: 'en', timezone: 'UTC', serverNow: '2026-12-23T23:59:59Z', normalizeStrings: false } })),
            submitting: shallowRef(false),
            savingDraft: shallowRef(false),
            validating: shallowRef(false),
            conditions: {
                evaluate: (
                    cond: Parameters<NonNullable<FormBuilderRuntime['conditions']>['evaluate']>[0],
                    def?: boolean,
                    scope?: Parameters<NonNullable<FormBuilderRuntime['conditions']>['evaluate']>[2],
                ) => {
                    void clockVersion.value;
                    void cond;
                    void def;
                    void scope;
                    return evalSpy();
                },
                clockVersion,
            },
            requestAction: vi.fn(),
        } as unknown as FormBuilderRuntime;

        const wrapper = mount(ActionButton, {
            props: {
                action: makeAction({
                    conditions: {
                        visible: { op: 'equals', field: 'ready', value: true },
                        disabled: null,
                    },
                }),
            },
            global: {
                provide: {
                    [FORM_RUNTIME_KEY as symbol]: fakeRuntime,
                },
            },
        });

        expect(wrapper.find('button').exists()).toBe(false);
        expect(evalSpy).toHaveBeenCalled();

        clockVersion.value = 1;
        await nextTick();
        expect(wrapper.find('button').exists()).toBe(true);
    });
});
