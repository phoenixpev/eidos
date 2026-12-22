import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, effectScope, h, nextTick, ref } from 'vue';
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
                    expiresAt: expiresIso,
                },
            }),
        );

        await expect(wrappedPromise).rejects.toBeInstanceOf(FormHttpError);
        expect(await secondStart).toBe(true);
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
});
