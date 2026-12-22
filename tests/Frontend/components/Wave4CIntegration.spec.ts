import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { effectScope, nextTick, ref } from 'vue';
import {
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
    type FieldSchema,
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
    });

    afterEach(() => {
        vi.useRealTimers();
        vi.unstubAllGlobals();
        vi.restoreAllMocks();
        localStorage.clear();
        document.body.innerHTML = '';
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

        const scope = effectScope();
        const runtime = scope.run(() =>
            useFormBuilder(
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
            ),
        )!;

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

        scope.stop();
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

        const scope = effectScope();
        const runtime = scope.run(() =>
            useFormBuilder(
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
            ),
        )!;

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

        scope.stop();
    });

    it('mounts FormAccessGate when schema.access is locked and leaks zero form fields', () => {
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

        expect(wrapper.find('[data-slot="access-gate"]').exists()).toBe(true);
        expect(wrapper.find('input[name="secret_field"]').exists()).toBe(false);
        expect(wrapper.text()).not.toContain('Top Secret Field');

        wrapper.unmount();
    });

    it('mounts FormFieldVerification via FieldWrapper when field.verification is present', () => {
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
            expect(document.body.querySelector('[data-slot="idle-warning"]')).toBeNull();

            await vi.advanceTimersByTimeAsync(31_000);
            await nextTick();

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
        const scope = effectScope();
        const editRuntime = scope.run(() =>
            useFormBuilder(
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
            ),
        )!;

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

        scope.stop();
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
        const scope = effectScope();
        const runtime = scope.run(() =>
            useFormBuilder(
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
            ),
        )!;

        expect(() => runtime.handleFieldBlur('bio')).not.toThrow();
        expect(runtime.isTouched('bio')).toBe(true);
        scope.stop();
    });
});
