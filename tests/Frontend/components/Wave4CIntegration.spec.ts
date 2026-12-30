import { router } from '@inertiajs/vue3';
import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, effectScope, h, nextTick, ref } from 'vue';
import FormFieldInline from '@/components/core/FormFieldInline.vue';
import { createHcaptchaDriver } from '@/bot-detection/drivers/hcaptcha';
import { createRecaptchaDriver } from '@/bot-detection/drivers/recaptcha';
import { createTurnstileDriver } from '@/bot-detection/drivers/turnstile';
import {
    ScriptLoadError,
    loadExternalScript,
    resetScriptLoaderCache,
} from '@/bot-detection/scriptLoader';
import {
    DEFAULT_MAX_EXTENSIONS,
    FormProvider,
    BOT_CLEARANCE_HEADER,
    CONTEXT_TOKEN_HEADER,
    FORM_BUILDER_HEADER,
    FormAccessGate,
    FormBotDetection,
    FormFieldVerification,
    FormHttpError,
    FormIdleWarning,
    FormMaskedValue,
    FormReauthModal,
    FormRenderer,
    FormSessionBanner,
    FormView,
    SESSION_EXPIRES_HEADER,
    collectRedactedPaths,
    formFetch,
    getFormHeaders,
    isMaskedValue,
    parseSessionExpiresHeader,
    readSessionExpiresHeader,
    resetBotClearanceCache,
    useBotDetection,
    useFieldVerification,
    useFormAccess,
    useFormBuilder,
    useMaskedField,
    useSessionRecovery,
    type BotClientDriver,
    type BotDriverContext,
    type FieldSchema,
    type FormBuilderRuntime,
    type FormSchema,
} from '@/index';

function mountFormRuntime(
    schema: FormSchema,
    options: Parameters<typeof useFormBuilder>[1] = {},
): { runtime: FormBuilderRuntime; unmount: () => void } {
    let runtime!: FormBuilderRuntime;
    const Harness = defineComponent({
        setup() {
            runtime = useFormBuilder(schema, options);
            return () => h('div');
        },
    });
    const wrapper = mount(Harness);
    return { runtime, unmount: () => wrapper.unmount() };
}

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

function makeSchema(overrides: Partial<FormSchema> = {}): FormSchema {
    return {
        id: 'wave4c-form',
        version: 1,
        contextToken: 'ctx-wave4c-1',
        contextRefreshEndpoint: '/_form-builder/wave4c-form/context',
        errorBag: 'wave4c-form',
        mode: 'single_page',
        endpoint: { url: '/wave4c-submit', method: 'POST' },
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

describe('Wave4CIntegration', () => {
    beforeEach(() => {
        resetBotClearanceCache();
        localStorage.clear();
        document.body.innerHTML = '';
        document.head.querySelectorAll('meta[name="csrf-token"]').forEach((el) => el.remove());
    });

    afterEach(() => {
        vi.useRealTimers();
        vi.unstubAllGlobals();
        vi.restoreAllMocks();
        localStorage.clear();
        document.body.innerHTML = '';
        document.head.querySelectorAll('meta[name="csrf-token"]').forEach((el) => el.remove());
    });

    it('exports all Wave 4C composables, components, and canonical headers from @/index', () => {
        expect(CONTEXT_TOKEN_HEADER).toBe('X-Form-Context-Token');
        expect(FORM_BUILDER_HEADER).toBe('X-Form-Builder');
        expect(BOT_CLEARANCE_HEADER).toBe('X-Form-Bot-Clearance');
        expect(SESSION_EXPIRES_HEADER).toBe('X-Form-Session-Expires');

        expect(typeof useBotDetection).toBe('function');
        expect(typeof useFormAccess).toBe('function');
        expect(typeof useFieldVerification).toBe('function');
        expect(typeof useMaskedField).toBe('function');
        expect(typeof isMaskedValue).toBe('function');
        expect(typeof parseSessionExpiresHeader).toBe('function');
        expect(typeof readSessionExpiresHeader).toBe('function');

        expect(FormBotDetection).toBeDefined();
        expect(FormAccessGate).toBeDefined();
        expect(FormFieldVerification).toBeDefined();
        expect(FormIdleWarning).toBeDefined();
        expect(FormReauthModal).toBeDefined();
        expect(FormSessionBanner).toBeDefined();
        expect(FormMaskedValue).toBeDefined();
    });

    it('aligns all Wave 4C requests to X-Form-Context-Token and sends X-Form-Builder: 1 (never X-Form-Context)', async () => {
        const headers = getFormHeaders('ctx-hdr');
        expect(headers[CONTEXT_TOKEN_HEADER]).toBe('ctx-hdr');
        expect(headers[FORM_BUILDER_HEADER]).toBe('1');
        expect(Object.keys(headers)).not.toContain('X-Form-Context');

        const botFetch = vi.fn<typeof fetch>(async (_url, init) => {
            const reqHeaders = new Headers(init?.headers);
            expect(reqHeaders.get(CONTEXT_TOKEN_HEADER)).toBe('ctx-bot');
            expect(reqHeaders.get('X-Form-Context')).toBeNull();
            expect(reqHeaders.get(FORM_BUILDER_HEADER)).toBe('1');
            return jsonResponse({
                clearance: 'clr-ok',
                expiresAt: new Date(Date.now() + 300_000).toISOString(),
                scopes: ['drafts'],
            });
        });
        const bot = useBotDetection(
            ref(
                makeSchema({
                    contextToken: 'ctx-bot',
                    botDetection: {
                        version: 1,
                        endpoints: { submit: 'token', verify: 'token', drafts: 'clearance' },
                        verifyEndpoint: '/_form-builder/wave4c-form/bot/verify',
                        load: 'submit',
                        clientTimeoutMs: 1000,
                        detectors: [{ name: 'fake', driver: 'fake', token: 'pass' }],
                        stepUp: null,
                        disclosure: null,
                        consent: null,
                    },
                }),
            ),
            { fetchImpl: botFetch },
        );
        expect(await bot.getClearance()).toBe('clr-ok');
        bot.dispose();

        const accessFetch = vi.fn<typeof fetch>(async (_url, init) => {
            const reqHeaders = new Headers(init?.headers);
            expect(reqHeaders.get(CONTEXT_TOKEN_HEADER)).toBe('ctx-access');
            expect(reqHeaders.get('X-Form-Context')).toBeNull();
            expect(reqHeaders.get(FORM_BUILDER_HEADER)).toBe('1');
            return jsonResponse({ granted: true, reload: false });
        });
        const access = useFormAccess(
            {
                state: 'locked',
                gate: 'password',
                reason: null,
                title: 'Locked',
                message: 'Enter password',
                unlockEndpoint: '/_form-builder/wave4c-form/access/unlock',
            },
            { contextToken: 'ctx-access', fetchImpl: accessFetch },
        );
        expect((await access.unlock('secret')).granted).toBe(true);
        access.dispose();

        const otpFetch = vi.fn<typeof fetch>(async (_url, init) => {
            const reqHeaders = new Headers(init?.headers);
            expect(reqHeaders.get(CONTEXT_TOKEN_HEADER)).toBe('ctx-otp');
            expect(reqHeaders.get('X-Form-Context')).toBeNull();
            expect(reqHeaders.get(FORM_BUILDER_HEADER)).toBe('1');
            return jsonResponse(
                {
                    verificationId: 'ver-1',
                    status: 'sent',
                    targetHint: 'a•••@example.com',
                    expiresAt: new Date(Date.now() + 600_000).toISOString(),
                    resendAvailableAt: new Date(Date.now() + 30_000).toISOString(),
                    sendsRemaining: 3,
                },
                202,
            );
        });
        const verification = useFieldVerification({
            fieldPath: 'email',
            fieldLabel: 'Email',
            config: {
                channel: 'email',
                required: true,
                codeLength: 6,
                sendEndpoint: '/_form-builder/wave4c-form/fields/email/verification/send',
                confirmEndpoint: '/_form-builder/wave4c-form/fields/email/verification/confirm',
            },
            value: 'ada@example.com',
            contextToken: 'ctx-otp',
            fetchImpl: otpFetch,
        });
        await verification.send();
        expect(verification.status.value).toBe('code_sent');
        verification.dispose();
    });

    it('reads X-Form-Session-Expires and wipes sensitive fields on authHash mismatch', async () => {
        const expiresIso = '2026-12-22T12:30:00.000Z';
        const expectedMs = Date.parse(expiresIso);
        const fetchMock = vi.fn<typeof fetch>(async () =>
            jsonResponse({ ok: true }, 200, { [SESSION_EXPIRES_HEADER]: expiresIso }),
        );
        vi.stubGlobal('fetch', fetchMock);

        const { runtime, unmount } = mountFormRuntime(
            makeSchema({
                initialValues: {
                    email: 'ada@example.com',
                    secret_code: 'top-secret',
                    tax_id: { $masked: true, maskToken: 'mtok-1', display: '•••• 6789' },
                    bank_iban: 'GB1234',
                },
                schema: [
                    makeField({ name: 'email', path: 'email', label: 'Email' }),
                    makeField({
                        name: 'secret_code',
                        path: 'secret_code',
                        label: 'Secret',
                        component: 'password',
                    }),
                    makeField({
                        name: 'tax_id',
                        path: 'tax_id',
                        label: 'Tax ID',
                        masked: {
                            display: '•••• 6789',
                            maskToken: 'mtok-1',
                            revealable: true,
                            reasonRequired: false,
                            remaskAfterSeconds: 30,
                            hasValue: true,
                        },
                    }),
                    makeField({ name: 'bank_iban', path: 'bank_iban', label: 'IBAN' }),
                ],
                session: {
                    authHash: 'hash-user-1',
                    sensitivePaths: ['bank_iban'],
                },
            }),
            { submitMode: 'json' },
        );

        let capturedExpires: number | null = null;
        await formFetch('/ping', {
            onSessionExpires: (ms) => {
                capturedExpires = ms;
                runtime.sessionRecovery?.recordSessionExpires(ms);
            },
        });
        expect(capturedExpires).toBe(expectedMs);
        expect(runtime.sessionRecovery?.sessionExpiresAtMs.value).toBe(expectedMs);

        const mismatchError = new FormHttpError('User changed', 409, 'context_user_mismatch');
        await expect(
            runtime.sessionRecovery!.withRecovery(async () => {
                throw mismatchError;
            }),
        ).rejects.toBe(mismatchError);

        expect(runtime.sessionRecovery?.authMismatch.value).toBe(true);
        expect(runtime.sessionRecovery?.bannerKind.value).toBe('mismatch');
        expect(runtime.values.email).toBe('ada@example.com');
        expect(runtime.values.secret_code).toBeNull();
        expect(runtime.values.tax_id).toBeNull();
        expect(runtime.values.bank_iban).toBeNull();

        unmount();
    });

    it('submits _fb_bot and _fb_verifications on JSON submit and retries bot clearance on 428', async () => {
        const requests: Array<{ url: string; headers: Headers; body: Record<string, unknown> }> = [];
        let verifyCalls = 0;

        const fetchMock = vi.fn<typeof fetch>(async (input, init) => {
            const url = String(input);
            const headers = new Headers(init?.headers);
            const rawBody = typeof init?.body === 'string' ? JSON.parse(init.body) : {};
            requests.push({ url, headers, body: rawBody as Record<string, unknown> });

            if (url.endsWith('/bot/verify')) {
                verifyCalls += 1;
                return jsonResponse({
                    clearance: `clr-${verifyCalls}`,
                    expiresAt: new Date(Date.now() + 600_000).toISOString(),
                    scopes: ['drafts'],
                });
            }

            if (url.endsWith('/drafts') && requests.filter((r) => r.url.endsWith('/drafts')).length === 1) {
                return jsonResponse({ code: 'bot_clearance_required', message: 'Need clearance' }, 428);
            }

            if (url.endsWith('/drafts')) {
                return jsonResponse({
                    draft: {
                        id: 'd1',
                        label: null,
                        version: 1,
                        lastActiveStep: null,
                        updatedAt: new Date().toISOString(),
                        values: {},
                    },
                });
            }

            return jsonResponse({ formId: 'wave4c-form', postSubmit: 'stay_and_rehydrate' });
        });
        vi.stubGlobal('fetch', fetchMock);

        const { runtime, unmount } = mountFormRuntime(
            makeSchema({
                initialValues: { email: 'ada@example.com' },
                drafts: {
                    enabled: true,
                    activeDraftId: null,
                    endpoint: '/_form-builder/wave4c-form/drafts',
                    availableDrafts: [],
                },
                botDetection: {
                    version: 1,
                    endpoints: { submit: 'token', verify: 'token', drafts: 'clearance' },
                    verifyEndpoint: '/_form-builder/wave4c-form/bot/verify',
                    load: 'submit',
                    clientTimeoutMs: 1000,
                    detectors: [{ name: 'fake_det', driver: 'fake', token: 'pass-tok' }],
                    stepUp: null,
                    disclosure: null,
                    consent: null,
                },
            }),
            { submitMode: 'json' },
        );

        runtime.setVerificationToken?.('email', 'vtok-email-99');
        await runtime.submit();

        const submitReq = requests.find((r) => r.url === '/wave4c-submit');
        expect(submitReq).toBeDefined();
        expect(submitReq?.headers.get(FORM_BUILDER_HEADER)).toBe('1');
        expect(submitReq?.headers.get(CONTEXT_TOKEN_HEADER)).toBe('ctx-wave4c-1');
        expect(submitReq?.body._fb_bot).toEqual({
            v: 1,
            detectors: {
                fake_det: { driver: 'fake', token: 'pass-tok' },
            },
        });
        expect(submitReq?.body._fb_verifications).toEqual({ email: 'vtok-email-99' });

        await runtime.saveDraft();
        const draftReqs = requests.filter((r) => r.url.endsWith('/drafts'));
        expect(draftReqs).toHaveLength(2);
        expect(draftReqs[0]?.headers.get(BOT_CLEARANCE_HEADER)).toBe('clr-1');
        expect(draftReqs[1]?.headers.get(BOT_CLEARANCE_HEADER)).toBe('clr-2');

        unmount();
    });

    it('mounts FormAccessGate when schema.access is locked and leaks zero form fields', async () => {
        const wrapper = mount(FormRenderer, {
            props: {
                schema: makeSchema({
                    schema: [
                        makeField({
                            name: 'secret_field',
                            path: 'secret_field',
                            label: 'Top Secret Field',
                        }),
                    ],
                    access: {
                        state: 'locked',
                        gate: 'password',
                        reason: null,
                        title: 'Password Required',
                        message: 'Enter password to unlock.',
                        unlockEndpoint: '/_form-builder/wave4c-form/access/unlock',
                    },
                }),
            },
        });
        await vi.dynamicImportSettled();
        await flushPromises();

        expect(wrapper.find('[data-slot="access-gate"]').exists()).toBe(true);
        expect(wrapper.find('input[name="secret_field"]').exists()).toBe(false);
        expect(wrapper.text()).not.toContain('Top Secret Field');

        wrapper.unmount();
    });

    it('mounts FormFieldVerification via FieldWrapper when field.verification is present', async () => {
        const wrapper = mount(FormRenderer, {
            props: {
                schema: makeSchema({
                    schema: [
                        makeField({
                            name: 'email',
                            path: 'email',
                            label: 'Email',
                            verification: {
                                channel: 'email',
                                required: true,
                                codeLength: 6,
                                sendEndpoint: '/_form-builder/wave4c-form/fields/email/verification/send',
                                confirmEndpoint: '/_form-builder/wave4c-form/fields/email/verification/confirm',
                            },
                        }),
                    ],
                }),
            },
        });
        await vi.dynamicImportSettled();
        await flushPromises();

        expect(wrapper.find('[data-slot="verification"]').exists()).toBe(true);
        expect(wrapper.find('[data-slot="verification-action"]').exists()).toBe(true);

        wrapper.unmount();
    });

    it('mounts FormIdleWarning during idle warning window and posts keepalive on Stay signed in', async () => {
        vi.useFakeTimers();
        const startTime = Date.parse('2026-12-22T12:00:00.000Z');
        vi.setSystemTime(startTime);

        const keepaliveCalls: Array<{ url: string; headers: Headers }> = [];
        vi.stubGlobal(
            'fetch',
            vi.fn<typeof fetch>(async (url, init) => {
                keepaliveCalls.push({ url: String(url), headers: new Headers(init?.headers) });
                return jsonResponse({ ok: true });
            }),
        );

        const wrapper = mount(FormRenderer, {
            props: {
                schema: makeSchema({
                    session: {
                        idleTimeoutSeconds: 60,
                        idleWarningSeconds: 30,
                        keepaliveEndpoint: '/_form-builder/wave4c-form/session/keepalive',
                    },
                }),
            },
            attachTo: document.body,
        });

        try {
            await vi.dynamicImportSettled();
            await flushPromises();
            expect(document.body.querySelector('[data-slot="idle-warning"]')).toBeNull();

            await vi.advanceTimersByTimeAsync(31_000);
            await nextTick();
            await flushPromises();

            const dialog = document.body.querySelector('[data-slot="idle-warning"]');
            expect(dialog).not.toBeNull();

            const stayButton = Array.from(dialog?.querySelectorAll('button') ?? []).find((btn) =>
                btn.textContent?.includes('Stay signed in'),
            );
            expect(stayButton).toBeDefined();
            stayButton?.click();
            await flushPromises();
            await nextTick();

            expect(keepaliveCalls).toHaveLength(1);
            expect(keepaliveCalls[0]?.url).toBe('/_form-builder/wave4c-form/session/keepalive');
            expect(keepaliveCalls[0]?.headers.get(FORM_BUILDER_HEADER)).toBe('1');
            expect(keepaliveCalls[0]?.headers.get(CONTEXT_TOKEN_HEADER)).toBe('ctx-wave4c-1');
            expect(document.body.querySelector('[data-slot="idle-warning"]')).toBeNull();
        } finally {
            wrapper.unmount();
        }
    });

    it('mounts FormMaskedValue in FormView, forwards reveal/remask events, and excludes plaintext from autosave', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn<typeof fetch>(async () =>
                jsonResponse({
                    value: '123-45-6789',
                    remaskAfterSeconds: 30,
                    accessLogId: 'log-reveal-1',
                }),
            ),
        );

        const maskedSchema = makeSchema({
            mode: 'view',
            initialValues: {
                ssn: { $masked: true, maskToken: 'mtok-ssn', display: '•••• 6789' },
            },
            schema: [
                makeField({
                    name: 'ssn',
                    path: 'ssn',
                    label: 'SSN',
                    masked: {
                        display: '•••• 6789',
                        maskToken: 'mtok-ssn',
                        revealEndpoint: '/_form-builder/wave4c-form/fields/ssn/reveal',
                        revealable: true,
                        reasonRequired: false,
                        remaskAfterSeconds: 30,
                        hasValue: true,
                    },
                }),
            ],
        });

        const wrapper = mount(FormView, { props: { schema: maskedSchema } });
        await vi.dynamicImportSettled();
        await flushPromises();
        expect(wrapper.find('[data-slot="masked-value"]').exists()).toBe(true);
        expect(wrapper.text()).toContain('•••• 6789');
        expect(wrapper.text()).not.toContain('123-45-6789');

        await wrapper.find('[data-slot="masked-reveal"]').trigger('click');
        await flushPromises();
        await nextTick();

        expect(wrapper.find('[data-slot="masked-revealed"]').text()).toBe('123-45-6789');
        expect(wrapper.emitted('field-revealed')).toEqual([
            [{ path: 'ssn', accessLogId: 'log-reveal-1' }],
        ]);

        await wrapper.find('[data-slot="masked-hide"]').trigger('click');
        await nextTick();

        expect(wrapper.find('[data-slot="masked-revealed"]').exists()).toBe(false);
        expect(wrapper.emitted('field-remasked')).toEqual([
            [{ path: 'ssn', cause: 'manual' }],
        ]);
        wrapper.unmount();

        // Ensure masked field edits are never persisted into autosave storage or undo history.
        const { runtime: editRuntime, unmount: unmountEdit } = mountFormRuntime(
            makeSchema({
                mode: 'single_page',
                ui: {
                    ...makeSchema().ui,
                    history: { enabled: true, maxEntries: 10, debounceMs: 0 },
                },
                autosave: {
                    enabled: true,
                    driver: 'local_storage',
                    debounceMs: 50,
                    endpoint: null,
                    ttlHours: 24,
                    pendingRestore: null,
                },
                initialValues: {
                    email: 'ada@example.com',
                    ssn: { $masked: true, maskToken: 'mtok-ssn', display: '•••• 6789' },
                },
                schema: [
                    makeField({ name: 'email', path: 'email', label: 'Email' }),
                    makeField({
                        name: 'ssn',
                        path: 'ssn',
                        label: 'SSN',
                        masked: {
                            display: '•••• 6789',
                            maskToken: 'mtok-ssn',
                            revealEndpoint: '/_form-builder/wave4c-form/fields/ssn/reveal',
                            revealable: true,
                            reasonRequired: false,
                            remaskAfterSeconds: 30,
                            hasValue: true,
                        },
                    }),
                ],
            }),
        );

        editRuntime.setValue('ssn', '999-99-9999');
        await editRuntime.autosave.saveNow();

        const serializedStorage = Array.from({ length: localStorage.length }, (_, idx) => {
            const key = localStorage.key(idx);
            return key ? (localStorage.getItem(key) ?? '') : '';
        }).join('|');

        expect(serializedStorage).not.toContain('999-99-9999');
        expect(serializedStorage).not.toContain('mtok-ssn');
        expect(editRuntime.history.canUndo.value).toBe(false);
        expect(editRuntime.initialValues.value.ssn).toEqual({
            $masked: true,
            maskToken: 'mtok-ssn',
            display: '•••• 6789',
        });

        unmountEdit();
    });

    it('stays completely inert when Wave 4C schema fields are absent', () => {
        const wrapper = mount(FormRenderer, {
            props: { schema: makeSchema() },
            attachTo: document.body,
        });

        expect(wrapper.find('[data-slot="bot-detection"]').exists()).toBe(false);
        expect(wrapper.find('[data-slot="access-gate"]').exists()).toBe(false);
        expect(wrapper.find('[data-slot="verification"]').exists()).toBe(false);
        expect(wrapper.find('[data-slot="masked-value"]').exists()).toBe(false);
        expect(wrapper.find('[data-slot="session-banner"]').exists()).toBe(false);
        expect(document.body.querySelector('[data-slot="idle-warning"]')).toBeNull();
        expect(document.body.querySelector('[data-slot="reauth-modal"]')).toBeNull();

        wrapper.unmount();
    });

    it('accepts moderation.live and duplicateCheck.live on FieldSchema and handles blur without errors', () => {
        const { runtime, unmount } = mountFormRuntime(
            makeSchema({
                schema: [
                    makeField({
                        name: 'bio',
                        path: 'bio',
                        label: 'Bio',
                        moderation: { live: true },
                        duplicateCheck: { live: true },
                    }),
                ],
            }),
        );

        expect(() => runtime.handleFieldBlur('bio')).not.toThrow();
        expect(runtime.isTouched('bio')).toBe(true);
        unmount();
    });

    it('FE-B1: renders locked schema missing drafts/autosave/validation and re-initializes cleanly on unlockResponse("schema")', async () => {
        const csrfMeta = document.createElement('meta');
        csrfMeta.setAttribute('name', 'csrf-token');
        csrfMeta.setAttribute('content', 'csrf-locked');
        document.head.appendChild(csrfMeta);

        const unlockedSchema = makeSchema({
            contextToken: 'ctx-unlocked',
            initialValues: { email: 'unlocked@example.com' },
            drafts: {
                enabled: true,
                activeDraftId: 'draft-42',
                endpoint: '/_form-builder/wave4c-form/drafts',
                availableDrafts: [
                    {
                        id: 'draft-42',
                        label: 'Saved Draft',
                        version: 1,
                        lastActiveStep: null,
                        updatedAt: '2026-12-22T00:00:00Z',
                    },
                ],
            },
            schema: [makeField({ name: 'email', path: 'email', label: 'Unlocked Email' })],
        });

        vi.stubGlobal(
            'fetch',
            vi.fn<typeof fetch>(async () =>
                jsonResponse({
                    granted: true,
                    reload: false,
                    csrfToken: 'csrf-unlocked',
                    schema: unlockedSchema,
                }),
            ),
        );

        const lockedBase = makeSchema({
            access: {
                state: 'locked',
                gate: 'password',
                reason: null,
                title: 'Locked Form',
                message: 'Enter password.',
                unlockEndpoint: '/_form-builder/wave4c-form/access/unlock',
            },
        });
        const lockedPayload = { ...lockedBase } as Record<string, unknown>;
        delete lockedPayload.drafts;
        delete lockedPayload.autosave;
        delete lockedPayload.validation;

        const wrapper = mount(FormRenderer, {
            props: { schema: lockedPayload as unknown as FormSchema },
            attachTo: document.body,
        });
        await vi.dynamicImportSettled();
        await flushPromises();

        expect(wrapper.find('[data-slot="access-gate"]').exists()).toBe(true);
        expect(wrapper.find('input[name="email"]').exists()).toBe(false);

        await wrapper.find('input[name="password"]').setValue('open-sesame');
        await wrapper.find('form').trigger('submit');
        await flushPromises();
        await nextTick();

        expect(csrfMeta.content).toBe('csrf-unlocked');
        expect(wrapper.find('[data-slot="access-gate"]').exists()).toBe(false);
        expect(wrapper.find('input').exists()).toBe(true);
        expect(wrapper.vm.runtime?.values.email).toBe('unlocked@example.com');
        expect(wrapper.vm.runtime?.activeDraftId.value).toBe('draft-42');
        expect(wrapper.vm.runtime?.availableDrafts.value).toHaveLength(1);
        expect(wrapper.vm.runtime?.contextToken.value).toBe('ctx-unlocked');

        wrapper.unmount();
    });

    it('FE-B2: mountWidget no-ops on same element, clears on null, avoids duplicate stepUp render, and drivers guard container', async () => {
        const renderSpy = vi.fn(async () => undefined);
        const driver: BotClientDriver = {
            load: async (_d, ctx) => ctx.onStatus('ready'),
            render: renderSpy,
            payload: async () => ({ driver: 'turnstile', token: 'ok' }),
        };

        const bot = useBotDetection(
            ref(
                makeSchema({
                    botDetection: {
                        version: 1,
                        endpoints: { submit: 'token' },
                        verifyEndpoint: '/_form-builder/wave4c-form/bot/verify',
                        load: 'eager',
                        clientTimeoutMs: 2000,
                        detectors: [
                            {
                                name: 'ts',
                                driver: 'turnstile',
                                siteKey: 'pk',
                                scriptSrc: 'https://challenges.cloudflare.com/turnstile/v0/api.js',
                                render: { theme: 'auto', appearance: 'always' },
                            },
                        ],
                        stepUp: {
                            name: 'step_ts',
                            driver: 'turnstile',
                            siteKey: 'pk2',
                            scriptSrc: 'https://challenges.cloudflare.com/turnstile/v0/api.js',
                            render: { theme: 'auto', appearance: 'always' },
                            autoResubmit: false,
                        },
                        disclosure: null,
                        consent: null,
                    },
                }),
            ),
            { loadDriver: async () => driver },
        );

        await bot.load();
        const el = document.createElement('div');
        await bot.mountWidget('ts', el);
        await bot.mountWidget('ts', el);
        expect(renderSpy).toHaveBeenCalledTimes(1);

        await bot.mountWidget('ts', null);
        await bot.mountWidget('ts', el);
        expect(renderSpy).toHaveBeenCalledTimes(2);

        const stepEl = document.createElement('div');
        await bot.mountWidget('step_ts', stepEl);
        expect(renderSpy).toHaveBeenCalledTimes(3);
        await bot.mountWidget('step_ts', stepEl);
        expect(renderSpy).toHaveBeenCalledTimes(3);
        bot.dispose();

        // Driver-level guards: recaptcha, turnstile, hcaptcha no-op on same container.
        const rcRender = vi.fn(() => 1);
        const tsRender = vi.fn(() => 'ts-1');
        const hcRender = vi.fn(() => 'hc-1');
        Reflect.set(window, 'grecaptcha', { render: rcRender, execute: vi.fn(), reset: vi.fn() });
        Reflect.set(window, 'turnstile', { render: tsRender, reset: vi.fn(), remove: vi.fn() });
        Reflect.set(window, 'hcaptcha', { render: hcRender, execute: vi.fn(), reset: vi.fn(), remove: vi.fn() });

        const ctx: BotDriverContext = {
            formId: 'f',
            nonce: null,
            locale: 'en',
            colorScheme: 'light',
            onStatus: vi.fn(),
            onToken: vi.fn(),
        };
        const rc = createRecaptchaDriver();
        await rc.load(
            {
                name: 'rc',
                driver: 'recaptcha',
                version: 'v2_checkbox',
                siteKey: 'k',
                scriptSrc: 'https://www.google.com/recaptcha/api.js',
                render: { badge: 'bottomright', theme: 'light', size: 'normal', isolated: true },
            },
            ctx,
        );
        await rc.render?.(el);
        await rc.render?.(el);
        expect(rcRender).toHaveBeenCalledTimes(1);
        rc.destroy?.();

        const ts = createTurnstileDriver();
        await ts.load(
            {
                name: 'ts',
                driver: 'turnstile',
                siteKey: 'k',
                scriptSrc: 'https://challenges.cloudflare.com/turnstile/v0/api.js',
                render: { theme: 'light', appearance: 'always' },
            },
            ctx,
        );
        await ts.render?.(el);
        await ts.render?.(el);
        expect(tsRender).toHaveBeenCalledTimes(1);
        ts.destroy?.();

        const hc = createHcaptchaDriver();
        await hc.load(
            {
                name: 'hc',
                driver: 'hcaptcha',
                siteKey: 'k',
                scriptSrc: 'https://js.hcaptcha.com/1/api.js',
                render: { theme: 'light', size: 'normal' },
            },
            ctx,
        );
        await hc.render?.(el);
        await hc.render?.(el);
        expect(hcRender).toHaveBeenCalledTimes(1);
        hc.destroy?.();
    });

    it('FE-B3: popup reauth accepts form-builder:reauth-complete, awaits refreshCsrf, single-flights startReauth, and avoids auto-retry', async () => {
        const csrfMeta = document.createElement('meta');
        csrfMeta.setAttribute('name', 'csrf-token');
        csrfMeta.setAttribute('content', 'csrf-old');
        document.head.appendChild(csrfMeta);

        const expiresIso = '2026-12-22T15:00:00.000Z';
        const csrfFetch = vi.fn<typeof fetch>(async () =>
            jsonResponse({ csrfToken: 'csrf-refreshed' }),
        );
        vi.stubGlobal('fetch', csrfFetch);

        const fakePopup = { closed: false } as Window;
        const openSpy = vi.spyOn(window, 'open').mockReturnValue(fakePopup);

        const scope = effectScope();
        const recovery = scope.run(() =>
            useSessionRecovery({
                contextRefreshEndpoint: '/_form-builder/wave4c-form/context',
                contextToken: ref('ctx-1'),
                session: {
                    reauthMode: 'popup',
                    reauthStartUrl: '/_form-builder/reauth/start',
                    reauthCompleteOrigin: window.location.origin,
                    csrfEndpoint: '/_form-builder/wave4c-form/session/csrf',
                    authHash: 'user-hash-1',
                },
            }),
        )!;

        const fn = vi.fn(async () => {
            throw new FormHttpError('Unauthenticated', 401);
        });

        const wrappedPromise = recovery.withRecovery(fn);
        const secondStart = recovery.startReauth();
        expect(openSpy).toHaveBeenCalledTimes(1);

        window.dispatchEvent(
            new MessageEvent('message', {
                origin: window.location.origin,
                source: fakePopup,
                data: {
                    type: 'form-builder:reauth-complete',
                    authHash: 'user-hash-1',
                    expiresAt: expiresIso,
                },
            }),
        );

        await expect(wrappedPromise).rejects.toBeInstanceOf(FormHttpError);
        expect(await secondStart).toBe(true);
        expect(recovery.authMismatch.value).toBe(false);
        expect(csrfFetch).toHaveBeenCalledTimes(1);
        expect(csrfMeta.content).toBe('csrf-refreshed');
        expect(recovery.sessionExpiresAtMs.value).toBe(Date.parse(expiresIso));
        expect(recovery.resubmitConfirm.value).toBe(true);
        // Must NOT silently auto-retry before user clicks Submit in FormReauthModal.
        expect(fn).toHaveBeenCalledTimes(1);

        scope.stop();
    });

    it('covers recaptcha invisible v2 timeout/network codes, scriptLoader sync failure, remote stepUp consent, and cache key scoping', async () => {
        vi.useFakeTimers();
        const rcExec = vi.fn(() => undefined);
        Reflect.set(window, 'grecaptcha', {
            render: vi.fn(() => 7),
            execute: rcExec,
            reset: vi.fn(),
        });
        const rc = createRecaptchaDriver();
        await rc.load(
            {
                name: 'rc_inv',
                driver: 'recaptcha',
                version: 'v2_invisible',
                siteKey: 'k',
                scriptSrc: 'https://www.google.com/recaptcha/api.js',
                render: { badge: 'bottomright', theme: 'light', size: 'invisible', isolated: true },
            },
            {
                formId: 'f',
                nonce: null,
                locale: 'en',
                colorScheme: 'light',
                onStatus: vi.fn(),
                onToken: vi.fn(),
            },
        );

        const timeoutPayloadPromise = rc.payload('submit');
        await vi.advanceTimersByTimeAsync(8_000);
        const timeoutPayload = await timeoutPayloadPromise;
        expect('error' in timeoutPayload ? timeoutPayload.error : undefined).toBe('timeout');

        rcExec.mockImplementationOnce(() => {
            throw new Error('boom');
        });
        const netPayload = await rc.payload('submit');
        expect('error' in netPayload ? netPayload.error : undefined).toBe('network');
        rc.destroy?.();
        vi.useRealTimers();

        // scriptLoader sync append failure must not poison cache.
        resetScriptLoaderCache();
        const badUrl = 'https://www.google.com/recaptcha/api.js?syncfail=1';
        const appendSpy = vi
            .spyOn(HTMLHeadElement.prototype, 'appendChild')
            .mockImplementationOnce(() => {
                throw new Error('CSP blocked synchronously');
            });
        await expect(loadExternalScript(badUrl)).rejects.toBeInstanceOf(ScriptLoadError);
        const staged: HTMLScriptElement[] = [];
        appendSpy.mockImplementationOnce(function <T extends Node>(this: Node, node: T): T {
            if (node instanceof HTMLScriptElement) {
                staged.push(node);
            }
            return node;
        });
        const retryPromise = loadExternalScript(badUrl);
        staged[0]?.dispatchEvent(new Event('load'));
        await expect(retryPromise).resolves.toBeUndefined();
        appendSpy.mockRestore();

        // Remote stepUp respects consent.required.
        const stepUpLoad = vi.fn(async () => undefined);
        const consentBot = useBotDetection(
            ref(
                makeSchema({
                    botDetection: {
                        version: 1,
                        endpoints: { submit: 'token' },
                        verifyEndpoint: '/_form-builder/wave4c-form/bot/verify',
                        load: 'submit',
                        clientTimeoutMs: 1000,
                        detectors: [{ name: 'fake', driver: 'fake', token: 'ok' }],
                        stepUp: {
                            name: 'step_remote',
                            driver: 'recaptcha',
                            version: 'v2_checkbox',
                            siteKey: 'k',
                            scriptSrc: 'https://www.google.com/recaptcha/api.js',
                            render: {
                                badge: 'bottomright',
                                theme: 'auto',
                                size: 'normal',
                                isolated: true,
                            },
                            autoResubmit: false,
                        },
                        disclosure: null,
                        consent: { required: true, category: 'functional', provider: 'reCAPTCHA' },
                    },
                }),
            ),
            {
                consent: {
                    granted: async () => false,
                    request: async () => false,
                },
                loadDriver: async () => ({
                    load: stepUpLoad,
                    payload: async () => ({ driver: 'recaptcha', token: 'tok' }),
                }),
            },
        );
        await consentBot.handleError('bot_challenge_required');
        await flushPromises();
        expect(stepUpLoad).not.toHaveBeenCalled();
        expect(consentBot.status.value).toBe('consent-required');
        consentBot.dispose();

        // Clearance cache keyed by formId:contextToken + CSRF header sent on custom fetchImpl.
        resetBotClearanceCache();
        const csrfMeta = document.createElement('meta');
        csrfMeta.setAttribute('name', 'csrf-token');
        csrfMeta.setAttribute('content', 'csrf-bot-check');
        document.head.appendChild(csrfMeta);
        const tokenA = ref('tok-A');
        const customBotFetch = vi.fn<typeof fetch>(async (_url, init) => {
            const headers = new Headers(init?.headers);
            expect(headers.get('X-CSRF-TOKEN')).toBe('csrf-bot-check');
            const body = JSON.parse(String(init?.body)) as { contextToken?: string };
            return jsonResponse({
                clearance: `clr-for-${body.contextToken ?? 'none'}`,
                expiresAt: new Date(Date.now() + 600_000).toISOString(),
                scopes: ['drafts'],
            });
        });
        const botA = useBotDetection(
            ref(
                makeSchema({
                    botDetection: {
                        version: 1,
                        endpoints: { drafts: 'clearance' },
                        verifyEndpoint: '/_form-builder/wave4c-form/bot/verify',
                        load: 'submit',
                        clientTimeoutMs: 1000,
                        detectors: [{ name: 'fake', driver: 'fake', token: 'ok' }],
                        stepUp: null,
                        disclosure: null,
                        consent: null,
                    },
                }),
            ),
            { contextToken: tokenA, fetchImpl: customBotFetch },
        );
        expect(await botA.getClearance()).toBe('clr-for-tok-A');
        tokenA.value = 'tok-B';
        await nextTick();
        expect(await botA.getClearance()).toBe('clr-for-tok-B');
        expect(customBotFetch).toHaveBeenCalledTimes(2);
        botA.dispose();
    });

    it('handles 409 context_user_mismatch, 419 csrf_token_mismatch order, verification value/reset, masked non-strings, redaction, and FormProvider events', async () => {
        // 419 csrf_token_mismatch calls GET csrf BEFORE retrying POST context/refresh.
        const order: string[] = [];
        const fetch419 = vi.fn<typeof fetch>(async (url) => {
            const s = String(url);
            order.push(s);
            if (s.endsWith('/session/csrf')) {
                return jsonResponse({ csrfToken: 'fresh-csrf' });
            }
            if (order.filter((u) => u.endsWith('/context')).length === 1) {
                return jsonResponse({ code: 'csrf_token_mismatch', message: 'Bad CSRF' }, 419);
            }
            return jsonResponse({ contextToken: 'ctx-after-csrf' });
        });
        const recScope = effectScope();
        const rec = recScope.run(() =>
            useSessionRecovery({
                contextRefreshEndpoint: '/_form-builder/wave4c-form/context',
                contextToken: ref('ctx-0'),
                session: { csrfEndpoint: '/_form-builder/wave4c-form/session/csrf' },
                fetchImpl: fetch419,
            }),
        )!;
        expect(await rec.recover()).toBe(true);
        expect(order).toEqual([
            '/_form-builder/wave4c-form/context',
            '/_form-builder/wave4c-form/session/csrf',
            '/_form-builder/wave4c-form/context',
        ]);
        recScope.stop();

        // 409 context_user_mismatch in withRecovery raw Response triggers auth mismatch.
        const mmScope = effectScope();
        const mm = mmScope.run(() =>
            useSessionRecovery({
                contextRefreshEndpoint: '/_form-builder/wave4c-form/context',
                contextToken: ref('ctx-0'),
            }),
        )!;
        await mm.withRecovery(async () =>
            jsonResponse({ code: 'context_user_mismatch', message: 'Mismatch' }, 409),
        );
        expect(mm.authMismatch.value).toBe(true);
        mmScope.stop();

        // useFieldVerification sends optional value on confirm() and resets on edit during code_sent.
        const emailVal = ref('ada@example.com');
        const confirmBodies: Array<Record<string, unknown>> = [];
        const vFetch = vi.fn<typeof fetch>(async (url, init) => {
            if (String(url).endsWith('/send')) {
                return jsonResponse({ verificationId: 'v-1', status: 'sent' }, 202);
            }
            confirmBodies.push(JSON.parse(String(init?.body)) as Record<string, unknown>);
            return jsonResponse({ status: 'verified', verificationToken: 'vt-1', alreadySubmitted: true });
        });
        const vScope = effectScope();
        const verification = vScope.run(() =>
            useFieldVerification({
                fieldPath: 'email',
                config: {
                    channel: 'email',
                    required: true,
                    codeLength: 6,
                    sendEndpoint: '/_form-builder/wave4c-form/fields/email/verification/send',
                    confirmEndpoint: '/_form-builder/wave4c-form/fields/email/verification/confirm',
                },
                value: emailVal,
                fetchImpl: vFetch,
            }),
        )!;
        await verification.send();
        expect(verification.status.value).toBe('code_sent');
        emailVal.value = 'changed@example.com';
        await nextTick();
        expect(verification.status.value).toBe('unverified');
        await verification.send();
        await verification.confirm('123456');
        expect(confirmBodies[0]?.value).toBe('changed@example.com');
        vScope.stop();

        // useMaskedField defaults maxExtensions to 3 and accepts non-string revealed values.
        expect(DEFAULT_MAX_EXTENSIONS).toBe(3);
        vi.stubGlobal(
            'fetch',
            vi.fn<typeof fetch>(async () => jsonResponse({ value: 42, remaskAfterSeconds: 30 })),
        );
        const mScope = effectScope();
        const maskedField = mScope.run(() =>
            useMaskedField('pin', {
                revealEndpoint: '/_form-builder/wave4c-form/fields/pin/reveal',
                maskToken: 'mt-num',
                display: '••',
            }),
        )!;
        await maskedField.reveal();
        expect(maskedField.state.value).toBe('revealed');
        expect(maskedField.revealed.value).toBe('42');
        expect(maskedField.maxExtensions.value).toBe(3);
        mScope.stop();

        // collectRedactedPaths includes node.masked.
        const redactedPaths = collectRedactedPaths(
            makeSchema({
                schema: [
                    makeField({
                        name: 'ssn',
                        path: 'ssn',
                        masked: {
                            display: '••••',
                            maskToken: 'mt',
                            revealable: true,
                            reasonRequired: false,
                            remaskAfterSeconds: 30,
                            hasValue: true,
                        },
                    }),
                ],
            }),
        );
        expect(redactedPaths).toContain('ssn');

        // FormProvider forwards all 6 Wave 4C events.
        const provider = mount(FormProvider, {
            props: { schema: makeSchema() },
        });
        const rt = provider.vm.runtime;
        rt.emitEvent('field-revealed', { path: 'ssn', accessLogId: 'l1' });
        rt.emitEvent('field-remasked', { path: 'ssn', cause: 'manual' });
        rt.emitEvent('bot-status', { formId: 'wave4c-form', detector: 'fake', status: 'ready' });
        rt.emitEvent('bot-challenge', { formId: 'wave4c-form', detector: 'step' });
        rt.emitEvent('bot-blocked', { formId: 'wave4c-form', code: 'bot_unavailable' });
        rt.emitEvent('session-expired', { formId: 'wave4c-form', reason: 'idle' });
        await nextTick();
        expect(provider.emitted('field-revealed')).toHaveLength(1);
        expect(provider.emitted('field-remasked')).toHaveLength(1);
        expect(provider.emitted('bot-status')).toHaveLength(1);
        expect(provider.emitted('bot-challenge')).toHaveLength(1);
        expect(provider.emitted('bot-blocked')).toHaveLength(1);
        expect(provider.emitted('session-expired')).toHaveLength(1);
        provider.unmount();
    });

    it('FE-R1: defers widget render until driver.load resolves for regular and step-up widgets, and avoids duplicate token_expired announcement', async () => {
        let resolveMainLoad!: () => void;
        let resolveStepLoad!: () => void;
        const mainRender = vi.fn(async () => undefined);
        const stepRender = vi.fn(async () => undefined);

        const mainDriver: BotClientDriver = {
            load: (_d, ctx) =>
                new Promise<void>((resolve) => {
                    resolveMainLoad = () => {
                        ctx.onStatus('ready');
                        resolve();
                    };
                }),
            render: mainRender,
            payload: async () => ({ driver: 'turnstile', token: 'ok' }),
        };
        const stepDriver: BotClientDriver = {
            load: (_d, ctx) =>
                new Promise<void>((resolve) => {
                    resolveStepLoad = () => {
                        ctx.onStatus('ready');
                        resolve();
                    };
                }),
            render: stepRender,
            payload: async () => ({ driver: 'turnstile', token: 'step-ok' }),
        };

        let driverLoadIndex = 0;
        const bot = useBotDetection(
            ref(
                makeSchema({
                    botDetection: {
                        version: 1,
                        endpoints: { submit: 'token' },
                        verifyEndpoint: '/_form-builder/wave4c-form/bot/verify',
                        load: 'eager',
                        clientTimeoutMs: 2000,
                        detectors: [
                            {
                                name: 'ts_main',
                                driver: 'turnstile',
                                siteKey: 'pk',
                                scriptSrc: 'https://challenges.cloudflare.com/turnstile/v0/api.js',
                                render: { theme: 'auto', appearance: 'always' },
                            },
                        ],
                        stepUp: {
                            name: 'ts_step',
                            driver: 'turnstile',
                            siteKey: 'pk2',
                            scriptSrc: 'https://challenges.cloudflare.com/turnstile/v0/api.js',
                            render: { theme: 'auto', appearance: 'always' },
                            autoResubmit: false,
                        },
                        disclosure: null,
                        consent: null,
                    },
                }),
            ),
            {
                loadDriver: async () => (driverLoadIndex++ === 0 ? mainDriver : stepDriver),
            },
        );

        const loadTask = bot.load();
        await flushPromises();
        const mainEl = document.createElement('div');
        await bot.mountWidget('ts_main', mainEl);
        // Must NOT render before driver.load() resolves.
        expect(mainRender).not.toHaveBeenCalled();

        resolveMainLoad();
        await loadTask;
        await flushPromises();
        expect(mainRender).toHaveBeenCalledTimes(1);
        expect(mainRender).toHaveBeenCalledWith(mainEl);

        // Step-up widget mounted while stepUp driver.load() is in flight.
        await bot.handleError('bot_challenge_required');
        await flushPromises();
        const stepEl = document.createElement('div');
        const stepMountTask = bot.mountWidget('ts_step', stepEl);
        expect(stepRender).not.toHaveBeenCalled();

        resolveStepLoad();
        await stepMountTask;
        await flushPromises();
        expect(stepRender).toHaveBeenCalledTimes(1);
        expect(stepRender).toHaveBeenCalledWith(stepEl);

        // token_expired on visible widget sets errorMessage (role="alert") without duplicating liveAnnouncement.
        bot.reset();
        expect(await bot.handleError('bot_check_failed', { reason: 'token_expired' })).toBe('fail');
        expect(bot.errorMessage.value).toBeTruthy();
        expect(bot.liveAnnouncement.value).toBe('');

        bot.dispose();
    });

    it('FE-R2: handles inertia:invalid 409/401/419 in useFormBuilder and FormFieldInline while keeping X-Form-Builder: 1', async () => {
        const csrfMeta = document.createElement('meta');
        csrfMeta.setAttribute('name', 'csrf-token');
        csrfMeta.setAttribute('content', 'csrf-initial');
        document.head.appendChild(csrfMeta);

        type InertiaOpts = NonNullable<Parameters<typeof router.post>[2]>;
        type InertiaActiveVisit = Parameters<NonNullable<InertiaOpts['onFinish']>>[0];
        const noop = (): void => {};
        const fakeVisitData: Partial<InertiaActiveVisit> = {
            method: 'post',
            data: {},
            replace: false,
            preserveScroll: true,
            preserveState: true,
            only: [],
            except: [],
            headers: {},
            errorBag: null,
            forceFormData: false,
            queryStringArrayFormat: 'brackets',
            async: false,
            showProgress: true,
            prefetch: false,
            fresh: false,
            reset: [],
            preserveUrl: false,
            invalidateCacheTags: [],
            viewTransition: false,
            url: new URL('http://localhost/wave4c-submit'),
            completed: true,
            cancelled: false,
            interrupted: false,
            onCancelToken: noop,
            onBefore: noop,
            onBeforeUpdate: noop,
            onStart: noop,
            onProgress: noop,
            onFinish: noop,
            onCancel: noop,
            onSuccess: noop,
            onError: noop,
            onFlash: noop,
            onPrefetched: noop,
            onPrefetching: noop,
        };
        const fakeVisit = fakeVisitData as InertiaActiveVisit;

        const dispatchInvalid = (status: number, data: unknown): CustomEvent => {
            const ev = new CustomEvent('inertia:invalid', {
                cancelable: true,
                detail: { response: { status, data } },
            });
            document.dispatchEvent(ev);
            return ev;
        };

        // 1) 409 context_user_mismatch
        const postSpy = vi.spyOn(router, 'post').mockImplementation((_url, _data, opts) => {
            opts?.onStart?.(fakeVisit);
        });
        const events409: Array<{ status?: number }> = [];
        const mismatch = mountFormRuntime(makeSchema(), {
            onEvent: (event, ...args) => {
                if (event === 'submit-error') {
                    events409.push(args[0] as { status?: number });
                }
            },
        });
        const submit409 = mismatch.runtime.submit();
        await flushPromises();
        const ev409 = dispatchInvalid(409, { code: 'context_user_mismatch' });
        await submit409;
        expect(ev409.defaultPrevented).toBe(true);
        expect(mismatch.runtime.sessionRecovery?.authMismatch.value).toBe(true);
        expect(events409[0]?.status).toBe(409);
        mismatch.unmount();

        // 2) 401 starts reauth when reauthMode !== 'none'
        const fakePopup = { closed: false } as Window;
        const open401Spy = vi.spyOn(window, 'open').mockReturnValue(fakePopup);
        const reauth = mountFormRuntime(
            makeSchema({
                session: {
                    reauthMode: 'popup',
                    reauthStartUrl: '/_form-builder/reauth/start',
                    reauthCompleteOrigin: window.location.origin,
                    authHash: 'u-1',
                },
            }),
        );
        const submit401 = reauth.runtime.submit();
        await flushPromises();
        const ev401 = dispatchInvalid(401, { message: 'Unauthenticated' });
        expect(ev401.defaultPrevented).toBe(true);
        expect(open401Spy).toHaveBeenCalledTimes(1);
        expect(reauth.runtime.sessionRecovery?.reauthOpen.value).toBe(false);
        // Complete popup so promise settles without hanging.
        window.dispatchEvent(
            new MessageEvent('message', {
                origin: window.location.origin,
                source: fakePopup,
                data: { type: 'form-builder:reauth-complete', authHash: 'u-1' },
            }),
        );
        await submit401;
        expect(reauth.runtime.sessionRecovery?.reauthOpen.value).toBe(true);
        expect(reauth.runtime.sessionRecovery?.resubmitConfirm.value).toBe(true);
        reauth.unmount();

        // 3) 419 csrf_token_mismatch refreshes CSRF and retries exactly once
        const csrfFetch = vi.fn<typeof fetch>(async () =>
            jsonResponse({ csrfToken: 'csrf-renewed' }),
        );
        vi.stubGlobal('fetch', csrfFetch);
        let postAttempts = 0;
        postSpy.mockImplementation((_url, _data, opts) => {
            postAttempts += 1;
            expect(opts?.headers?.['X-Form-Builder']).toBe('1');
            opts?.onStart?.(fakeVisit);
            if (postAttempts === 2) {
                opts?.onFinish?.(fakeVisit);
            }
        });
        const retry419 = mountFormRuntime(
            makeSchema({
                session: {
                    csrfEndpoint: '/_form-builder/wave4c-form/session/csrf',
                },
            }),
        );
        const submit419 = retry419.runtime.submit();
        await flushPromises();
        const ev419 = dispatchInvalid(419, { code: 'csrf_token_mismatch' });
        await submit419;
        expect(ev419.defaultPrevented).toBe(true);
        expect(csrfFetch).toHaveBeenCalledTimes(1);
        expect(csrfMeta.content).toBe('csrf-renewed');
        expect(postAttempts).toBe(2);
        retry419.unmount();

        // 4) FormFieldInline keeps X-Form-Builder: 1 and prevents default on inertia:invalid 409/401/419
        const visitSpy = vi.spyOn(router, 'visit').mockImplementation((_url, opts) => {
            expect(opts?.headers).toMatchObject({ 'X-Form-Builder': '1' });
            opts?.onStart?.(fakeVisit);
        });
        const inlineWrapper = mount(FormFieldInline, {
            attachTo: document.body,
            props: {
                schema: makeSchema({
                    initialValues: { email: 'ada@example.com' },
                }),
                field: 'email',
                submitMode: 'inertia',
                placement: 'inline',
            },
        });
        await flushPromises();
        await inlineWrapper.get('[data-inline-trigger]').trigger('click');
        await flushPromises();
        await inlineWrapper.get('[data-inline-save]').trigger('click');
        await flushPromises();
        const inlineEv409 = dispatchInvalid(409, { code: 'context_user_mismatch' });
        await flushPromises();
        expect(inlineEv409.defaultPrevented).toBe(true);
        expect(inlineWrapper.emitted('error')?.[0]?.[0]).toMatchObject({ status: 409 });

        await inlineWrapper.get('[data-inline-save]').trigger('click');
        await flushPromises();
        const inlineEv401 = dispatchInvalid(401, { message: 'Sign in required' });
        await flushPromises();
        expect(inlineEv401.defaultPrevented).toBe(true);
        expect(inlineWrapper.emitted('error')?.[1]?.[0]).toMatchObject({ status: 401 });

        await inlineWrapper.get('[data-inline-save]').trigger('click');
        await flushPromises();
        const inlineEv419 = dispatchInvalid(419, { message: 'CSRF expired' });
        await flushPromises();
        expect(inlineEv419.defaultPrevented).toBe(true);
        expect(inlineWrapper.emitted('error')?.[2]?.[0]).toMatchObject({ status: 419 });
        expect(visitSpy).toHaveBeenCalledTimes(3);

        inlineWrapper.unmount();
    });

    it('FE-R4: resets empty masked field to null on cancel-change and handles repeater masked rows + empty new row', async () => {
        const revealRequests: Array<{ url: string; body: Record<string, unknown> }> = [];
        vi.stubGlobal(
            'fetch',
            vi.fn<typeof fetch>(async (url, init) => {
                revealRequests.push({
                    url: String(url),
                    body: JSON.parse(String(init?.body ?? '{}')) as Record<string, unknown>,
                });
                return jsonResponse({ value: '999-00-1111', remaskAfterSeconds: 30 });
            }),
        );

        const wrapper = mount(FormRenderer, {
            props: {
                schema: makeSchema({
                    initialValues: {
                        empty_secret: null,
                        items: [
                            { ssn: { $masked: true, maskToken: 'mtok-row-0', display: '•••• 1111' } },
                            { ssn: null },
                        ],
                    },
                    schema: [
                        makeField({
                            name: 'empty_secret',
                            path: 'empty_secret',
                            label: 'Empty Secret',
                            masked: {
                                display: null,
                                maskToken: null,
                                revealable: false,
                                reasonRequired: false,
                                reasonMode: 'none',
                                remaskAfterSeconds: 30,
                                hasValue: false,
                            },
                        }),
                        {
                            nodeType: 'container',
                            component: 'repeater',
                            name: 'items',
                            path: 'items',
                            label: 'People',
                            description: null,
                            icon: null,
                            columnSpan: { default: 12 },
                            columnStart: null,
                            disabled: false,
                            readonly: false,
                            conditions: { visible: null, disabled: null, readonly: null },
                            props: { minItems: 0, maxItems: 5, addLabel: 'Add person' },
                            children: [
                                makeField({
                                    name: 'ssn',
                                    path: '$.ssn',
                                    label: 'SSN',
                                    masked: {
                                        display: null,
                                        maskToken: null,
                                        revealEndpointTemplate:
                                            '/_form-builder/wave4c-form/fields/__FIELD_PATH__/reveal',
                                        revealable: true,
                                        reasonRequired: false,
                                        reasonMode: 'none',
                                        remaskAfterSeconds: 30,
                                        hasValue: false,
                                    },
                                }),
                            ],
                        },
                    ],
                }),
            },
            attachTo: document.body,
        });

        await vi.dynamicImportSettled();
        await flushPromises();
        await nextTick();

        // Empty top-level masked field: Change -> type -> Cancel change resets value to null.
        const emptyWrapper = wrapper.find('[data-form-field="empty_secret"]');
        await emptyWrapper.find('[data-slot="masked-change"]').trigger('click');
        await nextTick();
        await emptyWrapper.find('[data-slot="masked-edit-input"]').setValue('typed-temp');
        expect(wrapper.vm.runtime.values.empty_secret).toBe('typed-temp');
        await emptyWrapper.find('[data-slot="masked-cancel-change"]').trigger('click');
        await nextTick();
        expect(wrapper.vm.runtime.values.empty_secret).toBeNull();

        // Repeater row 0 has maskedValuePayload -> displays •••• 1111 + Reveal and posts expanded endpoint.
        const maskedDisplays = wrapper.findAll('[data-form-field="items.0.ssn"] [data-slot="masked-value"]');
        expect(maskedDisplays).toHaveLength(1);
        expect(maskedDisplays[0]?.text()).toContain('•••• 1111');
        const revealBtn = maskedDisplays[0]?.find('[data-slot="masked-reveal"]');
        expect(revealBtn?.exists()).toBe(true);
        await revealBtn?.trigger('click');
        await flushPromises();
        expect(revealRequests).toHaveLength(1);
        expect(revealRequests[0]?.url).toBe('/_form-builder/wave4c-form/fields/items.0.ssn/reveal');
        expect(revealRequests[0]?.body.maskToken).toBe('mtok-row-0');

        // Repeater row 1 is empty -> renders normal editable input slot, not masked display.
        const regularInputs = wrapper.findAll('[data-form-field="items.1.ssn"] input[data-slot="field-input"]');
        expect(regularInputs).toHaveLength(1);

        wrapper.unmount();
    });

    it('FE-R3/R5 & SEC-C2-L3: eager/interaction locked bot loading, popup-blocked retry button, and missing authHash rejection', async () => {
        // FE-R3: Locked FormRenderer eager-loads bot & forwards bot-status; interaction loads on input.
        const eagerStatuses: Array<{ detector: string; status: string }> = [];
        const eagerWrapper = mount(FormRenderer, {
            props: {
                schema: makeSchema({
                    access: {
                        state: 'locked',
                        gate: 'password',
                        reason: null,
                        title: 'Locked',
                        message: 'Enter password.',
                        unlockEndpoint: '/_form-builder/wave4c-form/access/unlock',
                    },
                    botDetection: {
                        version: 1,
                        endpoints: { access_unlock: 'token' },
                        verifyEndpoint: '/_form-builder/wave4c-form/bot/verify',
                        load: 'eager',
                        clientTimeoutMs: 1000,
                        detectors: [{ name: 'fake_eager', driver: 'fake', token: 'ok' }],
                        stepUp: null,
                        disclosure: null,
                        consent: null,
                    },
                }),
            },
        });
        await vi.dynamicImportSettled();
        await flushPromises();
        const emittedStatuses = eagerWrapper.emitted('bot-status') ?? [];
        for (const entry of emittedStatuses) {
            eagerStatuses.push(entry[0] as { detector: string; status: string });
        }
        expect(eagerStatuses.some((e) => e.detector === 'fake_eager' && e.status === 'ready')).toBe(
            true,
        );
        eagerWrapper.unmount();

        // Interaction load in FormAccessGate.
        const interactionLoad = vi.fn(async () => undefined);
        const interactionBot = useBotDetection(
            ref(
                makeSchema({
                    botDetection: {
                        version: 1,
                        endpoints: { access_unlock: 'token' },
                        verifyEndpoint: '/_form-builder/wave4c-form/bot/verify',
                        load: 'interaction',
                        clientTimeoutMs: 1000,
                        detectors: [{ name: 'fake_int', driver: 'fake', token: 'ok' }],
                        stepUp: null,
                        disclosure: null,
                        consent: null,
                    },
                }),
            ),
            {
                loadDriver: async () => ({
                    load: interactionLoad,
                    payload: async () => ({ driver: 'fake', token: 'ok' }),
                }),
            },
        );
        const gateWrapper = mount(FormAccessGate, {
            props: {
                access: {
                    state: 'locked',
                    gate: 'password',
                    reason: null,
                    title: 'Locked',
                    message: 'Enter password.',
                    unlockEndpoint: '/_form-builder/wave4c-form/access/unlock',
                },
                bot: interactionBot,
            },
        });
        await flushPromises();
        expect(interactionLoad).not.toHaveBeenCalled();
        await gateWrapper.find('input[name="password"]').setValue('p');
        await flushPromises();
        expect(interactionLoad).toHaveBeenCalledTimes(1);
        gateWrapper.unmount();
        interactionBot.dispose();

        // FE-R5: FormReauthModal uses button (not target="_blank" anchor) & retryPopup reopens popup and resolves original promise.
        const modalWrapper = mount(FormReauthModal, {
            props: {
                open: true,
                popupBlocked: true,
                reauthStartUrl: '/_form-builder/reauth/start',
            },
            attachTo: document.body,
        });
        await nextTick();
        const modalEl = document.body.querySelector('[data-slot="reauth-modal"]');
        expect(modalEl?.querySelector('a[target="_blank"]')).toBeNull();
        expect(modalEl?.textContent).toContain('blocked the sign-in pop-up');
        const retryBtn = Array.from(modalEl?.querySelectorAll('button') ?? []).find((btn) =>
            btn.textContent?.includes('Open sign-in window'),
        );
        expect(retryBtn).toBeDefined();
        retryBtn?.click();
        await nextTick();
        expect(modalWrapper.emitted('retryPopup')).toHaveLength(1);
        modalWrapper.unmount();

        const fakePopup = { closed: false } as Window;
        const openSpy = vi
            .spyOn(window, 'open')
            .mockReturnValueOnce(null)
            .mockReturnValueOnce(fakePopup);
        const r5Scope = effectScope();
        const r5Recovery = r5Scope.run(() =>
            useSessionRecovery({
                contextRefreshEndpoint: '/_form-builder/wave4c-form/context',
                contextToken: ref('ctx-r5'),
                session: {
                    reauthMode: 'popup',
                    reauthStartUrl: '/_form-builder/reauth/start',
                    reauthCompleteOrigin: window.location.origin,
                    authHash: 'hash-r5',
                },
            }),
        )!;
        const initialPromise = r5Recovery.startReauth();
        expect(r5Recovery.popupBlocked.value).toBe(true);
        expect(r5Recovery.reauthOpen.value).toBe(true);
        const retryPromise = r5Recovery.startReauth();
        expect(retryPromise).toBe(initialPromise);
        expect(r5Recovery.popupBlocked.value).toBe(false);
        expect(r5Recovery.reauthOpen.value).toBe(false);
        expect(openSpy).toHaveBeenCalledTimes(2);
        window.dispatchEvent(
            new MessageEvent('message', {
                origin: window.location.origin,
                source: fakePopup,
                data: { type: 'form-builder:reauth-complete', authHash: 'hash-r5' },
            }),
        );
        expect(await initialPromise).toBe(true);
        r5Scope.stop();

        // SEC-C2-L3: Missing authHash on reauth-complete when initialAuthHash is set triggers authMismatch.
        const secPopup = { closed: false } as Window;
        openSpy.mockReturnValueOnce(secPopup);
        const secScope = effectScope();
        const secRecovery = secScope.run(() =>
            useSessionRecovery({
                contextRefreshEndpoint: '/_form-builder/wave4c-form/context',
                contextToken: ref('ctx-sec'),
                session: {
                    reauthMode: 'popup',
                    reauthStartUrl: '/_form-builder/reauth/start',
                    reauthCompleteOrigin: window.location.origin,
                    authHash: 'hash-expected',
                },
            }),
        )!;
        const secPromise = secRecovery.startReauth();
        window.dispatchEvent(
            new MessageEvent('message', {
                origin: window.location.origin,
                source: secPopup,
                data: { type: 'form-builder:reauth-complete' },
            }),
        );
        expect(await secPromise).toBe(false);
        expect(secRecovery.authMismatch.value).toBe(true);
        secScope.stop();
    });

    it('a11y: renders session banner without schema.session, focuses verification container on locked OTP, and fixes FormIdleWarning announcements', async () => {
        // 1) Session banner mounts when schema.session is omitted.
        const noSessionWrapper = mount(FormRenderer, {
            props: { schema: makeSchema() },
            attachTo: document.body,
        });
        await vi.dynamicImportSettled();
        await flushPromises();
        expect(noSessionWrapper.find('[data-slot="session-banner"]').exists()).toBe(false);
        noSessionWrapper.vm.runtime.sessionRecovery?.triggerAuthMismatch();
        await vi.dynamicImportSettled();
        await flushPromises();
        await nextTick();
        expect(noSessionWrapper.find('[data-slot="session-banner"]').exists()).toBe(true);
        expect(noSessionWrapper.find('[data-slot="session-banner"]').attributes('data-state')).toBe(
            'mismatch',
        );
        noSessionWrapper.unmount();

        // 2) FormFieldVerification focuses codeContainer (tabindex="-1") when OTP plugin is registered and locked.
        const StubOtp = defineComponent({
            name: 'StubOtp',
            props: { modelValue: { type: String, default: '' } },
            emits: ['update:modelValue'],
            setup(props, { emit }) {
                return () =>
                    h('input', {
                        type: 'text',
                        value: props.modelValue,
                        'data-testid': 'stub-otp',
                        onInput: (ev: Event) => {
                            emit(
                                'update:modelValue',
                                ev.target instanceof HTMLInputElement ? ev.target.value : '',
                            );
                        },
                    });
            },
        });
        const vFetch = vi.fn<typeof fetch>(async (url) => {
            if (String(url).endsWith('/send')) {
                return jsonResponse({ verificationId: 'v-lock', status: 'sent' }, 202);
            }
            return jsonResponse({ code: 'max_attempts', message: 'Locked' }, 423);
        });
        const lockWrapper = mount(FormProvider, {
            props: {
                schema: makeSchema(),
                fields: { otp: StubOtp },
            },
            slots: {
                default: () =>
                    h(FormFieldVerification, {
                        fieldPath: 'email',
                        fieldLabel: 'Email',
                        verification: {
                            channel: 'email',
                            required: true,
                            codeLength: 6,
                            sendEndpoint:
                                '/_form-builder/wave4c-form/fields/email/verification/send',
                            confirmEndpoint:
                                '/_form-builder/wave4c-form/fields/email/verification/confirm',
                        },
                        value: 'ada@example.com',
                        fetchImpl: vFetch,
                    }),
            },
            attachTo: document.body,
        });
        await flushPromises();
        await lockWrapper.find('[data-slot="verification-action"]').trigger('click');
        await flushPromises();
        await nextTick();
        const codeContainer = lockWrapper.find('[data-slot="verification-code"]');
        expect(codeContainer.attributes('tabindex')).toBe('-1');
        await lockWrapper.find('[data-testid="stub-otp"]').setValue('123456');
        await nextTick();
        const confirmBtn = lockWrapper
            .findAll('button')
            .find((b) => b.text().trim() === 'Confirm');
        expect(confirmBtn).toBeDefined();
        await confirmBtn?.trigger('click');
        await flushPromises();
        await nextTick();
        await nextTick();
        expect(lockWrapper.find('[data-slot="verification"]').attributes('data-state')).toBe(
            'locked',
        );
        expect(document.activeElement).toBe(codeContainer.element);
        lockWrapper.unmount();

        // 2b) FormBotDetection ignores disabled activeElement when capturing previousChallengeFocusEl.
        const disabledBtn = document.createElement('button');
        disabledBtn.disabled = true;
        document.body.appendChild(disabledBtn);
        disabledBtn.focus();
        const botFocusWrapper = mount(FormProvider, {
            props: {
                schema: makeSchema({
                    botDetection: {
                        version: 1,
                        endpoints: { submit: 'token' },
                        verifyEndpoint: '/_form-builder/wave4c-form/bot/verify',
                        load: 'submit',
                        clientTimeoutMs: 1000,
                        detectors: [{ name: 'fake', driver: 'fake', token: 'ok' }],
                        stepUp: {
                            name: 'step_fake',
                            driver: 'fake',
                            token: 'step-ok',
                            autoResubmit: false,
                        },
                        disclosure: null,
                        consent: null,
                    },
                }),
            },
            slots: {
                default: ({ form }: { form: FormBuilderRuntime }) =>
                    h('div', [
                        h('button', { type: 'submit', 'data-testid': 'submit-fallback' }, 'Send'),
                        form.botDetection ? h(FormBotDetection, { bot: form.botDetection }) : null,
                    ]),
            },
            attachTo: document.body,
        });
        const focusBot = botFocusWrapper.vm.runtime.botDetection!;
        await focusBot.handleError('bot_challenge_required');
        await flushPromises();
        await nextTick();
        focusBot.reset();
        await nextTick();
        await nextTick();
        expect(document.activeElement).not.toBe(disabledBtn);
        expect(document.activeElement).not.toBe(document.body);
        botFocusWrapper.unmount();
        disabledBtn.remove();

        // 3) FormIdleWarning uses persistent role="status" live region for Draft saved and lowercase guest stay label.
        const idleWrapper = mount(FormIdleWarning, {
            props: {
                open: true,
                secondsRemaining: 90,
                guest: true,
                draftsEnabled: true,
                stayLabel: 'Keep going',
            },
            attachTo: document.body,
        });
        await nextTick();
        await nextTick();
        const dialog = document.body.querySelector('[data-slot="idle-warning"]');
        expect(dialog?.textContent).toContain('Choose to keep going.');
        await idleWrapper.setProps({ draftSaved: true });
        await nextTick();
        const draftSavedEl = dialog?.querySelector('[data-slot="idle-draft-saved"]');
        expect(draftSavedEl?.getAttribute('role')).toBeNull();
        const statusEl = dialog?.querySelector('[role="status"]');
        expect(statusEl?.textContent?.trim()).toBe('Draft saved.');
        idleWrapper.unmount();
    });

    it('Gate 4C Cycle 3: modal reauth validates authHash via csrfEndpoint, popup stays fail-closed, retry closes modal, and Inertia 401 none avoids redirect', async () => {
        const csrfMeta = document.createElement('meta');
        csrfMeta.setAttribute('name', 'csrf-token');
        csrfMeta.setAttribute('content', 'csrf-initial');
        document.head.appendChild(csrfMeta);

        const csrfEndpoint = '/_form-builder/wave4c-form/session/csrf';

        // 1) Authenticated modal reauth with same-user csrfEndpoint response calls refreshCsrf once & succeeds without authMismatch.
        const sameUserFetch = vi.fn<typeof fetch>(async () =>
            jsonResponse({ csrfToken: 'csrf-same-user', authHash: 'hash-u1' }),
        );
        const sameScope = effectScope();
        const sameRecovery = sameScope.run(() =>
            useSessionRecovery({
                contextRefreshEndpoint: '/_form-builder/wave4c-form/context',
                contextToken: ref('ctx-modal-same'),
                session: {
                    reauthMode: 'modal',
                    csrfEndpoint,
                    authHash: 'hash-u1',
                },
                fetchImpl: sameUserFetch,
            }),
        )!;
        const samePromise = sameRecovery.startReauth();
        expect(sameRecovery.reauthOpen.value).toBe(true);
        await sameRecovery.completeReauth();
        expect(await samePromise).toBe(true);
        expect(sameUserFetch).toHaveBeenCalledTimes(1);
        expect(sameRecovery.authMismatch.value).toBe(false);
        expect(sameRecovery.resubmitConfirm.value).toBe(true);
        expect(sameRecovery.reauthOpen.value).toBe(true);
        expect(csrfMeta.content).toBe('csrf-same-user');
        sameScope.stop();

        // 2) Modal reauth returning 409 context_user_mismatch triggers authMismatch and wipes sensitive fields.
        vi.stubGlobal(
            'fetch',
            vi.fn<typeof fetch>(async () =>
                jsonResponse(
                    { code: 'context_user_mismatch', message: 'User changed' },
                    409,
                ),
            ),
        );
        const mismatch409 = mountFormRuntime(
            makeSchema({
                initialValues: { email: 'keep@example.com', secret: 'wipe-me' },
                schema: [
                    makeField({ name: 'email', path: 'email', label: 'Email' }),
                    makeField({
                        name: 'secret',
                        path: 'secret',
                        label: 'Secret',
                        component: 'password',
                    }),
                ],
                session: {
                    reauthMode: 'modal',
                    csrfEndpoint,
                    authHash: 'hash-u1',
                },
            }),
        );
        const mismatch409Promise = mismatch409.runtime.sessionRecovery!.startReauth();
        await mismatch409.runtime.sessionRecovery!.completeReauth();
        expect(await mismatch409Promise).toBe(false);
        expect(mismatch409.runtime.sessionRecovery?.authMismatch.value).toBe(true);
        expect(mismatch409.runtime.values.email).toBe('keep@example.com');
        expect(mismatch409.runtime.values.secret).toBeNull();
        mismatch409.unmount();

        // 3) Modal reauth returning mismatched or missing authHash triggers authMismatch.
        for (const body of [
            { csrfToken: 'csrf-other', authHash: 'hash-u2' },
            { csrfToken: 'csrf-missing-hash' },
        ]) {
            const badHashFetch = vi.fn<typeof fetch>(async () => jsonResponse(body));
            const badScope = effectScope();
            const badRecovery = badScope.run(() =>
                useSessionRecovery({
                    contextRefreshEndpoint: '/_form-builder/wave4c-form/context',
                    contextToken: ref('ctx-modal-bad'),
                    session: {
                        reauthMode: 'modal',
                        csrfEndpoint,
                        authHash: 'hash-u1',
                    },
                    fetchImpl: badHashFetch,
                }),
            )!;
            const badPromise = badRecovery.startReauth();
            await badRecovery.completeReauth();
            expect(await badPromise).toBe(false);
            expect(badHashFetch).toHaveBeenCalledTimes(1);
            expect(badRecovery.authMismatch.value).toBe(true);
            badScope.stop();
        }

        // 4) Modal reauth with transient network failure (refreshCsrf returns null) settles false without authMismatch or wiping answers.
        vi.stubGlobal(
            'fetch',
            vi.fn<typeof fetch>(async () => {
                throw new Error('Network offline');
            }),
        );
        const netFail = mountFormRuntime(
            makeSchema({
                initialValues: { email: 'keep@example.com', secret: 'still-here' },
                schema: [
                    makeField({ name: 'email', path: 'email', label: 'Email' }),
                    makeField({
                        name: 'secret',
                        path: 'secret',
                        label: 'Secret',
                        component: 'password',
                    }),
                ],
                session: {
                    reauthMode: 'modal',
                    csrfEndpoint,
                    authHash: 'hash-u1',
                },
            }),
        );
        const netPromise = netFail.runtime.sessionRecovery!.startReauth();
        await netFail.runtime.sessionRecovery!.completeReauth();
        expect(await netPromise).toBe(false);
        expect(netFail.runtime.sessionRecovery?.authMismatch.value).toBe(false);
        expect(netFail.runtime.sessionRecovery?.resubmitConfirm.value).toBe(false);
        expect(netFail.runtime.values.secret).toBe('still-here');
        netFail.unmount();

        // 5) Popup postMessage missing authHash stays fail-closed even when csrfEndpoint is configured (never calls csrfEndpoint).
        const popupCsrfFetch = vi.fn<typeof fetch>(async () =>
            jsonResponse({ csrfToken: 'csrf-should-not-run', authHash: 'hash-u1' }),
        );
        const secPopup = { closed: false } as Window;
        const openSpy = vi
            .spyOn(window, 'open')
            .mockReturnValueOnce(secPopup)
            .mockReturnValueOnce(null)
            .mockReturnValueOnce({ closed: false } as Window);
        const popupScope = effectScope();
        const popupRecovery = popupScope.run(() =>
            useSessionRecovery({
                contextRefreshEndpoint: '/_form-builder/wave4c-form/context',
                contextToken: ref('ctx-popup-fail-closed'),
                session: {
                    reauthMode: 'popup',
                    reauthStartUrl: '/_form-builder/reauth/start',
                    reauthCompleteOrigin: window.location.origin,
                    csrfEndpoint,
                    authHash: 'hash-u1',
                },
                fetchImpl: popupCsrfFetch,
            }),
        )!;
        const popupPromise = popupRecovery.startReauth();
        window.dispatchEvent(
            new MessageEvent('message', {
                origin: window.location.origin,
                source: secPopup,
                data: { type: 'form-builder:reauth-complete' },
            }),
        );
        expect(await popupPromise).toBe(false);
        expect(popupRecovery.authMismatch.value).toBe(true);
        expect(popupCsrfFetch).not.toHaveBeenCalled();
        popupScope.stop();

        // 6) Popup retry succeeding clears both popupBlocked and reauthOpen.
        const retryScope = effectScope();
        const retryRecovery = retryScope.run(() =>
            useSessionRecovery({
                contextRefreshEndpoint: '/_form-builder/wave4c-form/context',
                contextToken: ref('ctx-popup-retry'),
                session: {
                    reauthMode: 'popup',
                    reauthStartUrl: '/_form-builder/reauth/start',
                    reauthCompleteOrigin: window.location.origin,
                    authHash: 'hash-u1',
                },
            }),
        )!;
        const blockedPromise = retryRecovery.startReauth();
        expect(retryRecovery.popupBlocked.value).toBe(true);
        expect(retryRecovery.reauthOpen.value).toBe(true);
        expect(retryRecovery.startReauth()).toBe(blockedPromise);
        expect(retryRecovery.popupBlocked.value).toBe(false);
        expect(retryRecovery.reauthOpen.value).toBe(false);
        expect(openSpy).toHaveBeenCalledTimes(3);
        retryRecovery.cancelReauth();
        await blockedPromise;
        retryScope.stop();

        // 7) Inertia 401 with reauthMode: 'none' does NOT call window.location.assign and sets bannerKind === 'expired'.
        const assignSpy = vi.spyOn(window.location, 'assign').mockImplementation(() => {});
        type InertiaOpts = NonNullable<Parameters<typeof router.post>[2]>;
        type InertiaActiveVisit = Parameters<NonNullable<InertiaOpts['onFinish']>>[0];
        const noop = (): void => {};
        const fakeVisitData: Partial<InertiaActiveVisit> = {
            method: 'post',
            data: {},
            replace: false,
            preserveScroll: true,
            preserveState: true,
            only: [],
            except: [],
            headers: {},
            errorBag: null,
            forceFormData: false,
            queryStringArrayFormat: 'brackets',
            async: false,
            showProgress: true,
            prefetch: false,
            fresh: false,
            reset: [],
            preserveUrl: false,
            invalidateCacheTags: [],
            viewTransition: false,
            url: new URL('http://localhost/wave4c-submit'),
            completed: true,
            cancelled: false,
            interrupted: false,
            onCancelToken: noop,
            onBefore: noop,
            onBeforeUpdate: noop,
            onStart: noop,
            onProgress: noop,
            onFinish: noop,
            onCancel: noop,
            onSuccess: noop,
            onError: noop,
            onFlash: noop,
            onPrefetched: noop,
            onPrefetching: noop,
        };
        const fakeVisit = fakeVisitData as InertiaActiveVisit;
        vi.spyOn(router, 'post').mockImplementation((_url, _data, opts) => {
            opts?.onStart?.(fakeVisit);
        });
        const none401 = mountFormRuntime(
            makeSchema({
                initialValues: { email: 'unsaved@example.com' },
                session: {
                    reauthMode: 'none',
                    reauthStartUrl: '/_form-builder/reauth/start',
                },
            }),
        );
        const noneSubmit = none401.runtime.submit();
        await flushPromises();
        const ev401 = new CustomEvent('inertia:invalid', {
            cancelable: true,
            detail: { response: { status: 401, data: { message: 'Unauthenticated' } } },
        });
        document.dispatchEvent(ev401);
        await noneSubmit;
        expect(ev401.defaultPrevented).toBe(true);
        expect(assignSpy).not.toHaveBeenCalled();
        expect(none401.runtime.sessionRecovery?.bannerKind.value).toBe('expired');
        expect(none401.runtime.values.email).toBe('unsaved@example.com');
        none401.unmount();

        // 8) Non-csrf_token_mismatch 419 without contextRefreshEndpoint returns false (no retry) when refreshCsrf fails.
        const failCsrfFetch = vi.fn<typeof fetch>(async () =>
            jsonResponse({ message: 'CSRF unavailable' }, 500),
        );
        vi.stubGlobal('fetch', failCsrfFetch);
        let builderPosts = 0;
        vi.spyOn(router, 'post').mockImplementation((_url, _data, opts) => {
            builderPosts += 1;
            opts?.onStart?.(fakeVisit);
        });
        const noRefreshBuilder = mountFormRuntime(
            makeSchema({
                contextRefreshEndpoint: '',
                session: { csrfEndpoint },
            }),
        );
        const builderSubmit = noRefreshBuilder.runtime.submit();
        await flushPromises();
        document.dispatchEvent(
            new CustomEvent('inertia:invalid', {
                cancelable: true,
                detail: { response: { status: 419, data: { message: 'Expired' } } },
            }),
        );
        await builderSubmit;
        expect(failCsrfFetch).toHaveBeenCalledTimes(1);
        expect(builderPosts).toBe(1);
        noRefreshBuilder.unmount();

        let inlineVisits = 0;
        vi.spyOn(router, 'visit').mockImplementation((_url, opts) => {
            inlineVisits += 1;
            opts?.onStart?.(fakeVisit);
        });
        const inlineSchema = makeSchema({
            contextRefreshEndpoint: '',
            initialValues: { email: 'ada@example.com' },
            session: { csrfEndpoint },
        });
        const inlineErrors: unknown[] = [];
        const inlineNoRefresh = mount(FormProvider, {
            attachTo: document.body,
            props: { schema: inlineSchema },
            slots: {
                default: () =>
                    h(FormFieldInline, {
                        schema: inlineSchema,
                        field: 'email',
                        submitMode: 'inertia',
                        placement: 'inline',
                        onError: (payload: unknown) => {
                            inlineErrors.push(payload);
                        },
                    }),
            },
        });
        await flushPromises();
        await inlineNoRefresh.get('[data-inline-trigger]').trigger('click');
        await flushPromises();
        await inlineNoRefresh.get('[data-inline-save]').trigger('click');
        await flushPromises();
        document.dispatchEvent(
            new CustomEvent('inertia:invalid', {
                cancelable: true,
                detail: { response: { status: 419, data: { message: 'Expired' } } },
            }),
        );
        await flushPromises();
        expect(failCsrfFetch).toHaveBeenCalledTimes(2);
        expect(inlineVisits).toBe(1);
        expect(inlineErrors[0]).toMatchObject({ status: 419 });
        inlineNoRefresh.unmount();
    });
});
