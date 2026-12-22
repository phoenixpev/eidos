import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, nextTick } from 'vue';
import {
    ActionButton,
    CalculatedField,
    ENGINE_VERSION,
    FormProvider,
    FormReceiptView,
    FormReferenceDisplay,
    FormRenderer,
    FormResumeLaterDialog,
    FormResumeSupersededBanner,
    SERVER_TIME_HEADER,
    defaultFieldComponents,
    evaluateCondition,
    evaluateFormula,
    interpolate,
    useConditions,
    useField,
    useFormBuilder,
    useGuestResume,
    useRepeaterCount,
    useServerConditions,
    type ActionSchema,
    type ContainerSchema,
    type EvaluationContext,
    type FieldNativeAttrs,
    type FieldSchema,
    type FormBuilderRuntime,
    type FormSchema,
} from '@/index';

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
        name: 'email',
        path: 'email',
        label: 'Email',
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
        type: 'resume_later',
        name: 'resume_later',
        label: 'Save and continue later',
        loadingLabel: 'Saving...',
        variant: 'outline',
        icon: null,
        disabled: false,
        conditions: { visible: null, disabled: null },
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
        id: 'wave4d-form',
        version: 1,
        contextToken: 'ctx-wave4d-1',
        errorBag: 'wave4d-form',
        mode: 'single_page',
        endpoint: { url: '/wave4d-submit', method: 'POST' },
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
            endpoint: '',
            debounceMs: 300,
        },
        autosave: {
            enabled: false,
            driver: 'null',
            debounceMs: 50,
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
        schema: [makeField()],
        actions: { position: 'footer', align: 'end', items: [] },
        ...overrides,
    };
}

function makeContext(overrides: Partial<EvaluationContext> = {}): EvaluationContext {
    return {
        state: {},
        computed: {},
        variables: {
            context: {},
            user: { authenticated: false },
        },
        lookupTables: {},
        serverFlags: {},
        isHidden: () => false,
        engine: {
            timezone: 'UTC',
            locale: 'en',
            now: () => Date.parse('2026-06-15T12:00:00.000Z'),
        },
        ...overrides,
    };
}

async function flush(): Promise<void> {
    await Promise.resolve();
    await nextTick();
    await Promise.resolve();
}

describe('Wave4DIntegration', () => {
    const wrappers: VueWrapper[] = [];

    function track<T extends VueWrapper>(wrapper: T): T {
        wrappers.push(wrapper);
        return wrapper;
    }

    beforeEach(() => {
        document.body.innerHTML = '';
    });

    afterEach(() => {
        wrappers.splice(0).forEach((w) => w.unmount());
        document.body.innerHTML = '';
        vi.useRealTimers();
        vi.unstubAllGlobals();
        vi.restoreAllMocks();
    });

    it('exports Wave 4D symbols from @/index and registers calculated in defaults.ts', () => {
        expect(ENGINE_VERSION).toBe(2);
        expect(defaultFieldComponents.calculated).toBe(CalculatedField);
        expect(typeof useGuestResume).toBe('function');
        expect(typeof useServerConditions).toBe('function');
        expect(typeof useRepeaterCount).toBe('function');
        expect(FormResumeLaterDialog).toBeDefined();
        expect(FormResumeSupersededBanner).toBeDefined();
        expect(FormReferenceDisplay).toBeDefined();
        expect(CalculatedField).toBeDefined();
    });

    it('preserves legacy v1 evaluateCondition/evaluateFormula semantics while delegating v2 paths', () => {
        // Legacy v1 rejects cross-type equality and computes diffDays as a - b.
        expect(evaluateCondition({ op: 'equals', field: 'n', value: 1 }, { n: '1' })).toBe(false);
        expect(
            evaluateCondition(
                { and: [{ op: 'equals', field: 'a', value: 'yes' }] },
                { a: 'yes' },
            ),
        ).toBe(true);
        expect(evaluateFormula("diffDays('2026-01-10', '2026-01-03')", {})).toBe(7);

        // Engine v2 via EvaluationContext coerces eq() and computes diffDays as b - a.
        const ctx = makeContext({
            state: {
                n: '1',
                hiddenField: 'secret',
                items: [{ score: 10 }, { score: 25 }],
                startDate: '2026-06-10',
            },
            isHidden: (path) => path === 'hiddenField',
        });

        expect(evaluateCondition({ op: 'equals', field: 'n', value: 1 }, ctx)).toBe(true);
        expect(
            evaluateCondition(
                {
                    op: 'and',
                    rules: [
                        { op: 'empty', field: 'hiddenField' },
                        {
                            op: 'any',
                            field: 'items',
                            where: { op: 'gte', field: '$.score', value: 20 },
                        },
                        { op: 'within_last_days', field: 'startDate', value: 7 },
                    ],
                },
                ctx,
            ),
        ).toBe(true);

        expect(
            evaluateCondition(
                { op: 'length_eq', field: 'word', value: 2 },
                { word: 'hi' },
            ),
        ).toBe(true);

        expect(evaluateFormula("diffDays('2026-01-10', '2026-01-03')", ctx)).toBe(-7);
        expect(
            evaluateFormula("diffDays('2026-01-10', '2026-01-03')", {}, { version: 2 }),
        ).toBe(-7);
    });

    it('interpolates $context.* and $user.* schemaVariables cleanly', () => {
        expect(
            interpolate('Welcome {{ $user.name }} ({{ $context.tenant }})', {}, {
                schemaVariables: {
                    context: { tenant: 'Acme' },
                    user: { authenticated: true, name: 'Ada' },
                },
            }),
        ).toBe('Welcome Ada (Acme)');
    });

    it('applies novalidate based on validationMode on FormRenderer', async () => {
        const hintsWrapper = track(
            mount(FormRenderer, {
                attachTo: document.body,
                props: {
                    schema: makeSchema({
                        id: 'mode-hints',
                        validation: {
                            mode: 'on_submit',
                            usePrecognition: false,
                            endpoint: '',
                            debounceMs: 300,
                            validationMode: 'hints',
                        },
                    }),
                },
            }),
        );
        await flush();
        expect(hintsWrapper.find('form').attributes('novalidate')).toBeDefined();

        const browserWrapper = track(
            mount(FormRenderer, {
                attachTo: document.body,
                props: {
                    schema: makeSchema({
                        id: 'mode-browser',
                        validation: {
                            mode: 'on_submit',
                            usePrecognition: false,
                            endpoint: '',
                            debounceMs: 300,
                            validationMode: 'browser',
                        },
                    }),
                },
            }),
        );
        await flush();
        expect(browserWrapper.find('form').attributes('novalidate')).toBeUndefined();
    });

    it('emits engine-mismatch and renders alert banner when schema engine version differs', async () => {
        const wrapper = track(
            mount(FormRenderer, {
                attachTo: document.body,
                props: {
                    schema: makeSchema({
                        engine: {
                            version: 99,
                            timezone: 'UTC',
                            locale: 'en',
                            serverNow: '2026-06-15T12:00:00.000Z',
                            normalizeStrings: true,
                        },
                    }),
                },
            }),
        );
        await flush();

        const banner = wrapper.find('[data-slot="engine-mismatch-banner"]');
        expect(banner.exists()).toBe(true);
        expect(banner.attributes('role')).toBe('alert');
        expect(banner.find('[data-slot="engine-mismatch-reload"]').exists()).toBe(true);
        expect(wrapper.emitted('engine-mismatch')).toEqual([
            [{ formId: 'wave4d-form', expectedVersion: 2, schemaVersion: 99 }],
        ]);
    });

    it('wires ActionButton resume_later to open FormResumeLaterDialog and strips excludeFromDrafts fields', async () => {
        const fetchMock = vi.fn<typeof fetch>(async () =>
            jsonResponse(
                {
                    message: 'Link sent.',
                    maskedEmail: 'a•••@e•••.com',
                    expiresAt: '2027-01-20T00:00:00Z',
                },
                202,
                { [SERVER_TIME_HEADER]: '2026-06-15T12:05:00.000Z' },
            ),
        );
        vi.stubGlobal('fetch', fetchMock);

        const wrapper = track(
            mount(FormRenderer, {
                attachTo: document.body,
                props: {
                    schema: makeSchema({
                        initialValues: { email: 'ada@example.com', pin: '4321' },
                        guestResume: {
                            enabled: true,
                            endpoint: '/_form-builder/wave4d-form/resume-links',
                            resendEndpoint: '/_form-builder/wave4d-form/resume-links/resend',
                            bound: null,
                            askReminderConsent: true,
                        },
                        schema: [
                            makeField({ name: 'email', path: 'email', label: 'Email' }),
                            makeField({
                                name: 'pin',
                                path: 'pin',
                                label: 'PIN',
                                excludeFromDrafts: true,
                            }),
                        ],
                        actions: {
                            position: 'footer',
                            align: 'end',
                            items: [makeAction()],
                        },
                    }),
                },
            }),
        );
        await flush();

        const resumeBtn = wrapper.find('[data-form-action="resume_later"]');
        expect(resumeBtn.exists()).toBe(true);
        await resumeBtn.trigger('click');
        await flush();

        const dialog = document.body.querySelector('[data-slot="resume-later-dialog"]');
        expect(dialog).not.toBeNull();

        const emailInput = dialog?.querySelector<HTMLInputElement>('input[type="email"]');
        expect(emailInput).not.toBeNull();
        if (emailInput) {
            emailInput.value = 'ada@example.com';
            emailInput.dispatchEvent(new Event('input'));
        }
        dialog?.querySelector('form')?.dispatchEvent(new Event('submit', { cancelable: true }));
        await flushPromises();
        await flush();

        expect(fetchMock).toHaveBeenCalledTimes(1);
        const body = JSON.parse(String(fetchMock.mock.calls[0]?.[1]?.body)) as {
            values: Record<string, unknown>;
        };
        expect(body.values).toEqual({ email: 'ada@example.com' });
        expect(document.body.querySelector('[data-slot="resume-later-success"]')).not.toBeNull();

        // Superseded banner appears when runtime marks resume session superseded
        const runtime = (wrapper.vm as unknown as { runtime: FormBuilderRuntime }).runtime;
        runtime.guestResume?.markSuperseded();
        await flush();
        expect(wrapper.find('[data-slot="resume-superseded-banner"]').attributes('role')).toBe(
            'alert',
        );
        expect(wrapper.emitted('resume-superseded')).toEqual([[{ formId: 'wave4d-form' }]]);
    });

    it('hides ActionButton resume_later when guestResume is disabled or absent', async () => {
        const disabledWrapper = track(
            mount(FormProvider, {
                props: {
                    schema: makeSchema({
                        guestResume: {
                            enabled: false,
                            endpoint: '/resume-links',
                            resendEndpoint: '/resume-links/resend',
                            bound: null,
                            askReminderConsent: false,
                        },
                    }),
                },
                slots: {
                    default: () => h(ActionButton, { action: makeAction() }),
                },
            }),
        );
        await flush();
        expect(disabledWrapper.find('[data-form-action="resume_later"]').exists()).toBe(false);

        const absentWrapper = track(
            mount(FormProvider, {
                props: {
                    schema: makeSchema({
                        guestResume: undefined,
                    }),
                },
                slots: {
                    default: () => h(ActionButton, { action: makeAction() }),
                },
            }),
        );
        await flush();
        expect(absentWrapper.find('[data-form-action="resume_later"]').exists()).toBe(false);
    });

    it('renders FormReferenceDisplay and optional emailed-copy line inside FormReceiptView', async () => {
        const writeText = vi.fn().mockResolvedValue(undefined);
        Object.defineProperty(navigator, 'clipboard', {
            configurable: true,
            value: { writeText },
        });

        const wrapper = track(
            mount(FormReceiptView, {
                props: {
                    receipt: {
                        title: 'Received',
                        reference: 'REF-2026-999',
                        receiptEmail: {
                            reference: 'REF-2026-999',
                            emailedTo: 'a•••@e•••.com',
                            pdfAvailable: true,
                        },
                    },
                },
            }),
        );

        expect(wrapper.find('[data-slot="reference-display"]').exists()).toBe(true);
        const copyBtn = wrapper.find('[data-slot="reference-copy-button"]');
        expect(copyBtn.attributes('aria-label')).toBe('Copy reference');
        await copyBtn.trigger('click');
        await flushPromises();
        expect(writeText).toHaveBeenCalledWith('REF-2026-999');
        expect(wrapper.find('[data-slot="reference-copy-status"]').text()).toBe('Copied');

        const emailed = wrapper.find('[data-slot="receipt-emailed-copy"]');
        expect(emailed.exists()).toBe(true);
        expect(emailed.text()).toContain('a•••@e•••.com');
        expect(emailed.text()).toContain('PDF');
    });

    it.each<'repeater' | 'table_repeater'>(['repeater', 'table_repeater'])(
        'wires useRepeaterCount AlertDialog shrink confirm and hydration excess on %s',
        async (component) => {
            vi.useFakeTimers();

            const repeaterNode: ContainerSchema = {
                nodeType: 'container',
                component,
                name: 'children',
                path: 'children',
                label: 'Children',
                description: null,
                icon: null,
                columnSpan: { default: 12 },
                columnStart: null,
                disabled: false,
                readonly: false,
                conditions: { visible: null, disabled: null, readonly: null },
                props: { minItems: 0, maxItems: 5 },
                countFrom: {
                    field: 'children_count',
                    shrink: 'confirm_if_filled',
                    debounceMs: 600,
                },
                children: [makeField({ name: 'title', path: '$.title', label: 'Name' })],
            };

            const wrapper = track(
                mount(FormRenderer, {
                    attachTo: document.body,
                    props: {
                        schema: makeSchema({
                            initialValues: {
                                children_count: 1,
                                children: [{ title: 'Ada' }, { title: 'Bob' }],
                            },
                            schema: [
                                makeField({
                                    name: 'children_count',
                                    path: 'children_count',
                                    component: 'number',
                                    label: 'Children count',
                                }),
                                repeaterNode,
                            ],
                        }),
                    },
                }),
            );
            await flush();

            // Hydration excess alert renders without auto-shrinking.
            const excess = wrapper.find('[data-slot="repeater-hydration-excess"]');
            expect(excess.exists()).toBe(true);
            expect(excess.attributes('role')).toBe('alert');
            expect(wrapper.findAll('[data-slot="repeater-item"]')).toHaveLength(2);

            // Resolving excess opens Reka AlertDialog; Keep reverts source without re-triggering.
            await excess.find('[data-repeater-action="resolve-excess"]').trigger('click');
            await flush();

            const dialog = document.body.querySelector('[data-slot="repeater-shrink-dialog"]');
            expect(dialog).not.toBeNull();
            const keepBtn = dialog?.querySelector<HTMLButtonElement>(
                '[data-repeater-action="shrink-keep"]',
            );
            keepBtn?.click();
            await flush();

            const runtime = (wrapper.vm as unknown as { runtime: FormBuilderRuntime }).runtime;
            expect(runtime.getValue('children_count')).toBe(2);
            expect(document.body.querySelector('[data-slot="repeater-shrink-dialog"]')).toBeNull();

            await vi.advanceTimersByTimeAsync(1500);
            await flush();
            expect(wrapper.findAll('[data-slot="repeater-item"]')).toHaveLength(2);

            // Decreasing source opens dialog again and confirming trims from the end.
            runtime.setValue('children_count', 1);
            await flush();
            await vi.advanceTimersByTimeAsync(600);
            await flush();

            const confirmBtn = document.body.querySelector<HTMLButtonElement>(
                '[data-repeater-action="shrink-confirm"]',
            );
            expect(confirmBtn).not.toBeNull();
            confirmBtn?.click();
            await flush();
            expect(runtime.getValue('children')).toEqual([{ title: 'Ada' }]);
        },
    );

    it('exposes nativeAttrs + dynamic enterkeyhint from useField and schedules midnight rollover in useConditions', async () => {
        vi.useFakeTimers();
        vi.setSystemTime(new Date('2026-06-15T23:59:59.000Z'));

        const rolloverSpy = vi.fn();
        let capturedNativeAttrs: FieldNativeAttrs | null = null;
        let capturedEnterKeyHint: string | undefined;

        const fieldProbe = defineComponent({
            setup() {
                const ctrl = useField(
                    makeField({
                        name: 'email',
                        path: 'email',
                        native: {
                            type: 'email',
                            autocomplete: 'email',
                            maxlength: 120,
                            required: true,
                        },
                    }),
                );
                capturedNativeAttrs = ctrl.nativeAttrs.value;
                capturedEnterKeyHint = ctrl.enterkeyhint.value;
                return () => h('div');
            },
        });

        track(
            mount(FormProvider, {
                props: { schema: makeSchema() },
                slots: { default: () => h(fieldProbe) },
            }),
        );
        await flush();

        expect(capturedNativeAttrs).toEqual({
            type: 'email',
            autocomplete: 'email',
            maxlength: 120,
            required: true,
            enterkeyhint: 'done',
        });
        expect(capturedEnterKeyHint).toBe('done');

        const condWrapper = track(
            mount(
                defineComponent({
                    setup() {
                        const conditions = useConditions(
                            () => ({ d: '2026-06-15' }),
                            undefined,
                            undefined,
                            {
                                engineVersion: 2,
                                onClockRollover: rolloverSpy,
                            },
                        );
                        expect(
                            conditions.evaluate({
                                op: 'within_last_days',
                                field: 'd',
                                value: 0,
                            }),
                        ).toBe(true);
                        return () => h('div');
                    },
                }),
            ),
        );

        // No per-second polling before midnight rollover fires.
        await vi.advanceTimersByTimeAsync(500);
        expect(rolloverSpy).toHaveBeenCalledTimes(0);

        await vi.advanceTimersByTimeAsync(700);
        expect(rolloverSpy).toHaveBeenCalledTimes(1);

        condWrapper.unmount();
        await vi.advanceTimersByTimeAsync(86_400_000 * 2);
        expect(rolloverSpy).toHaveBeenCalledTimes(1);
    });

    it('supports useFormBuilder applyMeta, applyServerTime, calculated reactivity, and runBatched history', async () => {
        let runtime!: FormBuilderRuntime;
        track(
            mount(
                defineComponent({
                    setup() {
                        runtime = useFormBuilder(
                            makeSchema({
                                engine: {
                                    version: 2,
                                    timezone: 'UTC',
                                    locale: 'en',
                                    serverNow: '2026-06-15T12:00:00.000Z',
                                    normalizeStrings: true,
                                },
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
                                    history: { enabled: true, maxEntries: 50, debounceMs: 500 },
                                },
                                initialValues: { qty: 2, price: 15 },
                                schema: [
                                    makeField({ name: 'qty', path: 'qty', component: 'number' }),
                                    makeField({ name: 'price', path: 'price', component: 'number' }),
                                    {
                                        ...makeField({
                                            name: 'total',
                                            path: 'total',
                                            component: 'calculated',
                                            readonly: true,
                                        }),
                                        formula: 'qty * price',
                                        dependsOn: ['qty', 'price'],
                                        format: { kind: 'number', decimals: 2 },
                                        emptyDisplay: '—',
                                        announce: 'polite',
                                    },
                                    {
                                        ...makeField({
                                            name: 'server_score',
                                            path: 'server_score',
                                            component: 'calculated',
                                            readonly: true,
                                            serverOnly: true,
                                        }),
                                        formula: null,
                                    },
                                ],
                                meta: {
                                    calculated: { server_score: 42 },
                                },
                            }),
                        );
                        return () => h('div');
                    },
                }),
            ),
        );
        await flush();

        expect(runtime.getValue('total')).toBe(30);
        expect(runtime.getValue('server_score')).toBe(42);
        expect(runtime.isDirty.value).toBe(false);

        // User writes to calculated fields are ignored.
        runtime.setValue('total', 999, undefined, { source: 'user' });
        expect(runtime.getValue('total')).toBe(30);

        // Changing qty updates calculated total reactively.
        runtime.history.runBatched?.(() => {
            runtime.setValue('qty', 4);
            runtime.setValue('price', 20);
        });
        await flush();
        expect(runtime.getValue('total')).toBe(80);
        expect(runtime.history.undoCount.value).toBe(1);
        runtime.history.undo();
        await flush();
        expect(runtime.getValue('qty')).toBe(2);
        expect(runtime.getValue('price')).toBe(15);
        expect(runtime.getValue('total')).toBe(30);

        // applyServerTime syncs clock skew and applyMeta updates serverOnly calculated & variables.
        runtime.applyServerTime?.('2026-06-15T12:00:10.000Z', 100);
        expect(typeof runtime.serverClockSkewMs?.value).toBe('number');
        runtime.applyMeta?.({
            variables: { context: { tier: 'gold' } },
            calculated: { server_score: 99 },
        });
        expect(runtime.variables?.value.context.tier).toBe('gold');
        expect(runtime.getValue('server_score')).toBe(99);
    });

    it('renders Calculated fields missing props without crashing and binds nativeAttrs / suppresses required when validationMode is off', async () => {
        const calcNoProps = makeField({
            name: 'total',
            path: 'total',
            component: 'calculated',
            label: 'Total',
            readonly: true,
            formula: 'qty * 2',
            dependsOn: ['qty'],
            format: { kind: 'number', decimals: 2 },
        });
        delete (calcNoProps as { props?: Record<string, unknown> }).props;

        const wrapper = track(
            mount(FormRenderer, {
                attachTo: document.body,
                props: {
                    schema: makeSchema({
                        id: 'native-off-and-calc',
                        initialValues: { qty: 3 },
                        validation: {
                            mode: 'on_submit',
                            usePrecognition: false,
                            endpoint: '',
                            debounceMs: 300,
                            validationMode: 'off',
                        },
                        schema: [
                            makeField({
                                name: 'qty',
                                path: 'qty',
                                component: 'text',
                                label: 'Qty',
                                required: true,
                                native: {
                                    required: true,
                                    autocomplete: 'off',
                                    enterkeyhint: 'send',
                                },
                            }),
                            calcNoProps,
                        ],
                    }),
                },
            }),
        );
        await flush();

        const qtyInput = wrapper.find('input[name="qty"]');
        expect(qtyInput.exists()).toBe(true);
        expect(qtyInput.attributes('autocomplete')).toBe('off');
        expect(qtyInput.attributes('enterkeyhint')).toBe('send');
        expect(qtyInput.attributes('required')).toBeUndefined();
        expect(wrapper.find('[data-slot="calculated-value"]').text()).toBe('6.00');
    });
});
