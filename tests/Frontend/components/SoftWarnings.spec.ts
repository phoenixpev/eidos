import { router } from '@inertiajs/vue3';
import { mount, type VueWrapper } from '@vue/test-utils';
import { defineComponent, h, nextTick, provide, type InjectionKey } from 'vue';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import FormErrorSummary from '@/components/core/FormErrorSummary.vue';
import FormProvider from '@/components/core/FormProvider.vue';
import FieldWrapper from '@/components/fields/shared/FieldWrapper.vue';
import {
    PRECOGNITION_FEEDBACK_HEADER,
    decodePrecognitionFeedbackHeader,
    isSafeActionUrl,
    normalizePrecognitionFeedback,
    readResponseHeader,
    resolveSafeErrorAction,
} from '@/engine/http';
import type { ActionableErrorPayload, FieldSchema, FormSchema } from '@/types';

const mockedState = vi.hoisted(() => ({
    currentPage: { props: {}, flash: undefined } as Record<string, unknown>,
}));

vi.mock('@inertiajs/vue3', async (importOriginal) => {
    const actual = await importOriginal<typeof import('@inertiajs/vue3')>();
    return {
        ...actual,
        usePage: () => mockedState.currentPage,
    };
});

const FORM_MODAL_DEPTH_KEY: InjectionKey<number> = Symbol.for('eidos:form-builder:modal-depth');

function encodeFeedbackHeader(payload: unknown): string {
    const bytes = new TextEncoder().encode(JSON.stringify(payload));
    let binary = '';
    for (const byte of bytes) {
        binary += String.fromCharCode(byte);
    }
    return btoa(binary);
}

function makeField(overrides: Partial<FieldSchema> = {}): FieldSchema {
    return {
        nodeType: 'field',
        component: 'text',
        name: 'discount',
        path: 'discount',
        label: 'Discount',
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
        id: 'soft-warnings-form',
        version: 1,
        contextToken: 'ctx_sw',
        errorBag: 'soft-warnings-form',
        mode: 'single_page',
        endpoint: { url: '/orders', method: 'POST' },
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
            errorDisplay: { strategy: 'all', placement: 'inline' },
            modal: { size: 'lg', side: 'right', hideTitle: false },
        },
        validation: {
            mode: 'on_submit',
            usePrecognition: false,
            endpoint: '/_form-builder/soft-warnings-form/validate',
            debounceMs: 0,
            softMode: 'require_acknowledgement',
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
            discount: 45,
            username: 'alice',
        },
        readOnlyValues: {},
        deprecatedFields: {},
        schema: [
            makeField({ name: 'discount', path: 'discount', label: 'Discount' }),
            makeField({ name: 'username', path: 'username', label: 'Username' }),
        ],
        actions: {
            position: 'footer',
            align: 'end',
            items: [],
        },
        ...overrides,
    };
}

function makeJsonResponse(body: unknown, status = 200): Response {
    return new Response(JSON.stringify(body), {
        status,
        headers: { 'Content-Type': 'application/json' },
    });
}

async function flush(): Promise<void> {
    for (let i = 0; i < 6; i += 1) {
        await Promise.resolve();
    }
    await nextTick();
    for (let i = 0; i < 4; i += 1) {
        await Promise.resolve();
    }
    await nextTick();
}

describe('SoftWarnings (Sub-Epic 2D.2)', () => {
    const wrappers: VueWrapper[] = [];

    function track<T extends VueWrapper>(wrapper: T): T {
        wrappers.push(wrapper);
        return wrapper;
    }

    beforeEach(() => {
        mockedState.currentPage = { props: {}, flash: undefined };
    });

    afterEach(() => {
        wrappers.splice(0).forEach((w) => w.unmount());
        document.body.innerHTML = '';
        vi.unstubAllGlobals();
        vi.restoreAllMocks();
    });

    describe('decodePrecognitionFeedbackHeader & readResponseHeader', () => {
        it('decodes multi-byte UTF-8 Base64 JSON without mojibake', () => {
            const payload = {
                warnings: {
                    discount: ['Discount exceeds 30% — approval required (é / 日本語 / 🚀).'],
                },
                requiredWarnings: ['discount:a1b2c3d4e5f6'],
                positive: {
                    username: 'Café ready ✓ 日本語',
                },
                info: {
                    vat_number: 'Verified — Société 🚀',
                },
                truncated: true,
            };

            const decoded = decodePrecognitionFeedbackHeader(encodeFeedbackHeader(payload));
            expect(decoded).toEqual({
                warnings: {
                    discount: ['Discount exceeds 30% — approval required (é / 日本語 / 🚀).'],
                },
                requiredWarnings: ['discount:a1b2c3d4e5f6'],
                positive: {
                    username: 'Café ready ✓ 日本語',
                },
                info: {
                    vat_number: 'Verified — Société 🚀',
                },
                actionableErrors: {},
                warningsRequireAcknowledgement: false,
                truncated: true,
            });
        });

        it('strips prototype-pollution keys from decoded feedback maps', () => {
            const rawJson =
                '{"warnings":{"__proto__":["bad"],"constructor":["bad"],"prototype":["bad"],"discount":["ok"]},"positive":{"__proto__":"bad","user":"good"},"info":{"constructor":"bad"},"actionableErrors":{"prototype":[{"message":"bad"}]}}';
            const bytes = new TextEncoder().encode(rawJson);
            let binary = '';
            for (const byte of bytes) {
                binary += String.fromCharCode(byte);
            }

            const decoded = decodePrecognitionFeedbackHeader(btoa(binary));
            expect(decoded).not.toBeNull();
            expect(Object.keys(decoded?.warnings ?? {})).toEqual(['discount']);
            expect(Object.keys(decoded?.positive ?? {})).toEqual(['user']);
            expect(Object.keys(decoded?.info ?? {})).toEqual([]);
            expect(Object.keys(decoded?.actionableErrors ?? {})).toEqual([]);
        });

        it('returns null safely for malformed Base64, invalid UTF-8, or non-object JSON', () => {
            expect(decodePrecognitionFeedbackHeader(null)).toBeNull();
            expect(decodePrecognitionFeedbackHeader(undefined)).toBeNull();
            expect(decodePrecognitionFeedbackHeader('')).toBeNull();
            expect(decodePrecognitionFeedbackHeader('not!base64')).toBeNull();
            expect(decodePrecognitionFeedbackHeader('abc')).toBeNull();
            expect(decodePrecognitionFeedbackHeader(btoa('\xC0\xAF'))).toBeNull();
            expect(decodePrecognitionFeedbackHeader(btoa('not-json'))).toBeNull();
            expect(decodePrecognitionFeedbackHeader(btoa('["array"]'))).toBeNull();
            expect(decodePrecognitionFeedbackHeader(btoa('"string"'))).toBeNull();
            expect(decodePrecognitionFeedbackHeader('A'.repeat(9000))).toBeNull();
        });

        it('reads headers case-insensitively from plain objects, arrays, Headers, and getter-backed objects', () => {
            expect(
                readResponseHeader(
                    { 'X-Form-Precognition-Feedback': 'abc' },
                    PRECOGNITION_FEEDBACK_HEADER,
                ),
            ).toBe('abc');
            expect(
                readResponseHeader(
                    { 'x-form-precognition-feedback': ['first', 'second'] },
                    PRECOGNITION_FEEDBACK_HEADER,
                ),
            ).toBe('first');
            expect(
                readResponseHeader(
                    new Headers({ 'X-Form-Precognition-Feedback': 'from-headers' }),
                    PRECOGNITION_FEEDBACK_HEADER,
                ),
            ).toBe('from-headers');
            expect(
                readResponseHeader(
                    {
                        get: (name: string) =>
                            name.toLowerCase() === PRECOGNITION_FEEDBACK_HEADER
                                ? 'from-axios'
                                : undefined,
                    },
                    PRECOGNITION_FEEDBACK_HEADER,
                ),
            ).toBe('from-axios');
        });
    });

    describe('ActionableError URL allowlist', () => {
        it('allows safe single-slash relative and http(s) URLs without credentials', () => {
            expect(isSafeActionUrl('/')).toBe(true);
            expect(isSafeActionUrl('/login')).toBe(true);
            expect(isSafeActionUrl('/billing/cards?tab=payment#top')).toBe(true);
            expect(isSafeActionUrl('https://app.example.com/login')).toBe(true);
            expect(isSafeActionUrl('http://127.0.0.1:8000/reset')).toBe(true);
        });

        it('rejects javascript, data, vbscript, protocol-relative, backslash, credential, control-char, and oversized URLs', () => {
            const rejected = [
                '',
                'javascript:alert(1)',
                'JAVASCRIPT:alert(1)',
                '  javascript:alert(1)',
                'java\tscript:alert(1)',
                'java\nscript:alert(1)',
                'data:text/html,<script>alert(1)</script>',
                'vbscript:msgbox(1)',
                'file:///etc/passwd',
                'blob:https://example.com/uuid',
                'mailto:a@b.com',
                'tel:+123456',
                '//evil.example.com/phish',
                '///evil.example.com',
                '/\\evil.example.com',
                '/bad\\path',
                'https://user:pass@evil.example.com',
                'https://evil.example.com\\@good.example.com',
                'https://',
                'http:///path',
                'login',
                '../admin',
                `https://example.com/${'a'.repeat(2048)}`,
            ];

            for (const url of rejected) {
                expect(isSafeActionUrl(url), `expected rejected: ${url}`).toBe(false);
            }
        });

        it('resolves inertia, external, event, and rejects cross-origin post actions', () => {
            const sameOriginUrl = `${window.location.origin}/account/verify`;

            expect(
                resolveSafeErrorAction({ label: 'Sign in', url: '/login', method: 'get' }),
            ).toEqual({
                kind: 'inertia',
                label: 'Sign in',
                url: '/login',
                method: 'get',
            });

            expect(
                resolveSafeErrorAction({ label: 'Verify', url: sameOriginUrl, method: 'post' }),
            ).toEqual({
                kind: 'inertia',
                label: 'Verify',
                url: sameOriginUrl,
                method: 'post',
            });

            expect(
                resolveSafeErrorAction({
                    label: 'Docs',
                    url: 'https://docs.example.com/help',
                    method: 'get',
                }),
            ).toEqual({
                kind: 'external',
                label: 'Docs',
                url: 'https://docs.example.com/help',
            });

            expect(
                resolveSafeErrorAction({
                    label: 'Charge',
                    url: 'https://other.example.com/pay',
                    method: 'post',
                }),
            ).toBeNull();

            expect(
                resolveSafeErrorAction({
                    label: 'Retry',
                    event: 'retry-payment',
                }),
            ).toEqual({
                kind: 'event',
                label: 'Retry',
                event: 'retry-payment',
            });

            expect(
                resolveSafeErrorAction({
                    label: 'Evil',
                    url: 'javascript:alert(1)',
                    method: 'get',
                }),
            ).toBeNull();

            const normalized = normalizePrecognitionFeedback({
                actionableErrors: {
                    email: [
                        {
                            message: 'Unsafe link',
                            action: { label: 'Click', url: '//evil.test/login', method: 'get' },
                        },
                    ],
                },
            });
            expect(normalized.actionableErrors.email).toEqual([
                { message: 'Unsafe link', action: null },
            ]);
        });
    });

    describe('FieldWrapper.vue soft warnings, positive/info badges, actionable errors & modalDepth tooltip z-index', () => {
        it('renders amber warning with role="status", aria-describedby, and NEVER sets aria-invalid="true"', () => {
            const wrapper = track(
                mount(FieldWrapper, {
                    props: {
                        field: makeField({ hint: 'Max recommended 30%.' }),
                        id: 'fb-order-discount',
                        errors: [],
                        warnings: ['Discount exceeds 30%.'],
                        positive: 'Should be suppressed by warning',
                        info: 'Info remains visible alongside warning.',
                    },
                    slots: {
                        default: ({ id, describedBy, invalid }) =>
                            h('input', {
                                id,
                                'aria-describedby': describedBy,
                                'aria-invalid': invalid,
                            }),
                    },
                }),
            );

            expect(wrapper.attributes('data-state')).toBe('warning');
            const input = wrapper.get('input');
            expect(input.attributes('aria-invalid')).toBeUndefined();
            expect(input.attributes('aria-describedby')).toBe(
                'fb-order-discount-hint fb-order-discount-warning fb-order-discount-feedback',
            );

            const warningEl = wrapper.get('[data-slot="field-warning"]');
            expect(warningEl.attributes('role')).toBe('status');
            expect(warningEl.attributes('aria-live')).toBe('polite');
            expect(warningEl.text()).toContain('Warning:');
            expect(warningEl.text()).toContain('Discount exceeds 30%.');

            expect(wrapper.find('[data-slot="field-positive"]').exists()).toBe(false);
            expect(wrapper.get('[data-slot="field-info"]').text()).toContain(
                'Info remains visible alongside warning.',
            );
        });

        it('renders positive badge (data-state="valid") and suppresses positive/warning/info when hard error exists', () => {
            const validWrapper = track(
                mount(FieldWrapper, {
                    props: {
                        field: makeField({ name: 'username', path: 'username', label: 'Username' }),
                        id: 'fb-user-name',
                        errors: [],
                        positive: 'Username is available',
                    },
                    slots: {
                        default: ({ id, describedBy, invalid }) =>
                            h('input', {
                                id,
                                'aria-describedby': describedBy,
                                'aria-invalid': invalid,
                            }),
                    },
                }),
            );

            expect(validWrapper.attributes('data-state')).toBe('valid');
            expect(validWrapper.get('input').attributes('aria-describedby')).toBe(
                'fb-user-name-feedback',
            );
            expect(validWrapper.get('[data-slot="field-positive"]').text()).toBe(
                'Username is available',
            );

            const errorWrapper = track(
                mount(FieldWrapper, {
                    props: {
                        field: makeField(),
                        id: 'fb-order-discount-err',
                        errors: ['Discount must be numeric.'],
                        warnings: ['Should be suppressed'],
                        positive: 'Should be suppressed',
                        info: 'Should be suppressed',
                    },
                    slots: {
                        default: ({ id, invalid }) =>
                            h('input', { id, 'aria-invalid': invalid }),
                    },
                }),
            );

            expect(errorWrapper.attributes('data-state')).toBe('invalid');
            expect(errorWrapper.get('input').attributes('aria-invalid')).toBe('true');
            expect(errorWrapper.find('[data-slot="field-warning"]').exists()).toBe(false);
            expect(errorWrapper.find('[data-slot="field-positive"]').exists()).toBe(false);
            expect(errorWrapper.find('[data-slot="field-info"]').exists()).toBe(false);
        });

        it('renders safe Link / external anchor / event button for ActionableError and drops unsafe URLs', async () => {
            const actionableErrors: ActionableErrorPayload[] = [
                {
                    message: 'Email already registered.',
                    action: { label: 'Sign in', url: '/login', method: 'get' },
                },
                {
                    message: 'Need help?',
                    action: {
                        label: 'Read docs',
                        url: 'https://docs.example.com/email',
                        method: 'get',
                    },
                },
                {
                    message: 'Retry check.',
                    action: { label: 'Retry now', event: 'retry-email' },
                },
                {
                    message: 'Unsafe blocked.',
                    action: { label: 'Evil', url: 'javascript:alert(1)', method: 'get' },
                },
                {
                    message: 'Cross-origin POST blocked.',
                    action: {
                        label: 'Submit elsewhere',
                        url: 'https://other.example.com/post',
                        method: 'post',
                    },
                },
            ];

            const wrapper = track(
                mount(FormProvider, {
                    props: {
                        schema: makeSchema({
                            schema: [makeField({ name: 'email', path: 'email', label: 'Email' })],
                        }),
                    },
                    slots: {
                        default: () =>
                            h(FieldWrapper, {
                                field: makeField({ name: 'email', path: 'email', label: 'Email' }),
                                id: 'fb-email',
                                errors: actionableErrors.map((item) => item.message),
                                actionableErrors,
                            }),
                    },
                }),
            );

            await flush();
            const emitSpy = vi.spyOn(wrapper.vm.runtime, 'emitEvent');

            const inertiaLink = wrapper.find('a[href="/login"]');
            expect(inertiaLink.exists()).toBe(true);
            expect(inertiaLink.text()).toBe('Sign in');

            const externalLink = wrapper.find('a[href="https://docs.example.com/email"]');
            expect(externalLink.exists()).toBe(true);
            expect(externalLink.attributes('target')).toBe('_blank');
            expect(externalLink.attributes('rel')).toBe('noopener noreferrer');

            const buttons = wrapper.findAll('button');
            const retryBtn = buttons.find((btn) => btn.text() === 'Retry now');
            expect(retryBtn).toBeDefined();
            await retryBtn!.trigger('click');
            expect(emitSpy).toHaveBeenCalledWith('error-action', {
                path: 'email',
                event: 'retry-email',
                label: 'Retry now',
            });

            expect(wrapper.find('a[href^="javascript:"]').exists()).toBe(false);
            expect(wrapper.find('a[href*="other.example.com"]').exists()).toBe(false);
            expect(wrapper.text()).toContain('Unsafe blocked.');
            expect(wrapper.text()).toContain('Cross-origin POST blocked.');
            expect(wrapper.text()).not.toContain('Evil');
            expect(wrapper.text()).not.toContain('Submit elsewhere');
        });

        it('computes tooltip z-index dynamically from injected modal depth symbol', async () => {
            const Host = defineComponent({
                setup() {
                    provide(FORM_MODAL_DEPTH_KEY, 2);
                    return () =>
                        h(FieldWrapper, {
                            field: makeField({
                                errorDisplay: { strategy: 'all', placement: 'tooltip' },
                            }),
                            id: 'fb-modal-discount',
                            errors: ['Too high.'],
                        });
                },
            });

            const wrapper = track(mount(Host, { attachTo: document.body }));
            await wrapper.get('button[aria-label="Validation error for Discount"]').trigger('click');
            await flush();

            const matching = Array.from(document.body.querySelectorAll<HTMLElement>('*')).find(
                (el) => el.style.zIndex === '68',
            );
            expect(matching).toBeDefined();
            expect(matching?.classList.contains('z-50')).toBe(false);
        });
    });

    describe('FormErrorSummary.vue _form, _warnings acknowledgement panel & focus management', () => {
        it('handles _form external errors, avoids nested anchors, suppresses _warnings, and focuses warning panel', async () => {
            const fetchMock = vi.fn<typeof fetch>();
            vi.stubGlobal('fetch', fetchMock);

            fetchMock.mockResolvedValueOnce(
                makeJsonResponse(
                    {
                        message: 'Please acknowledge warnings.',
                        errors: {
                            _warnings: ['Please acknowledge the warnings before proceeding.'],
                        },
                        warnings: {
                            discount: ['Discount exceeds 30%.'],
                        },
                        requiredWarnings: ['discount:a1b2c3d4e5f6'],
                        warningsRequireAcknowledgement: true,
                        positive: {},
                        info: {},
                        actionableErrors: {},
                    },
                    422,
                ),
            );

            const wrapper = track(
                mount(FormProvider, {
                    attachTo: document.body,
                    props: {
                        schema: makeSchema(),
                        submitMode: 'json',
                    },
                    slots: {
                        default: () => h(FormErrorSummary),
                    },
                }),
            );

            await flush();
            await wrapper.vm.runtime.submit();
            await flush();

            // Red error box suppresses synthetic _warnings when amber acknowledgement box is shown
            expect(wrapper.find('[data-slot="error-summary"]').exists()).toBe(false);

            const warningBox = wrapper.get('[data-slot="warning-summary"]');
            expect(warningBox.attributes('role')).toBe('region');
            expect(warningBox.attributes('aria-labelledby')).toBeTruthy();
            expect(warningBox.text()).toContain('Discount exceeds 30%.');
            expect(document.activeElement).toBe(warningBox.element);

            const checkbox = warningBox.get('input[type="checkbox"]');
            await checkbox.setValue(true);
            await flush();
            expect(
                wrapper.vm.runtime.acknowledgedWarnings.value.has('discount:a1b2c3d4e5f6'),
            ).toBe(true);

            // Second submit sends acknowledged_warnings
            fetchMock.mockResolvedValueOnce(
                makeJsonResponse({
                    formId: 'soft-warnings-form',
                    postSubmit: 'stay_and_rehydrate',
                }),
            );
            await wrapper.vm.runtime.submit();
            await flush();

            const secondBody = JSON.parse(String(fetchMock.mock.calls[1]?.[1]?.body)) as Record<
                string,
                unknown
            >;
            expect(secondBody.acknowledged_warnings).toEqual(['discount:a1b2c3d4e5f6']);

            // Verify _form external error + field actionable error without nested <a>
            const summaryWrapper = track(
                mount(FormErrorSummary, {
                    props: {
                        errors: {
                            _form: ['Gateway timeout.'],
                            email: ['Email already exists.'],
                        },
                        actionableErrors: {
                            _form: [
                                {
                                    message: 'Gateway timeout.',
                                    action: { label: 'Retry payment', event: 'retry-payment' },
                                },
                            ],
                            email: [
                                {
                                    message: 'Email already exists.',
                                    action: { label: 'Sign in', url: '/login', method: 'get' },
                                },
                            ],
                        },
                    },
                }),
            );
            await flush();

            const errorBox = summaryWrapper.get('[data-slot="error-summary"]');
            expect(errorBox.find('a[href*="_form"]').exists()).toBe(false);
            expect(errorBox.findAll('a a')).toHaveLength(0);
            expect(errorBox.text()).toContain('Gateway timeout.');
            expect(errorBox.find('a[href="/login"]').exists()).toBe(true);

            await errorBox.get('button').trigger('click');
            expect(summaryWrapper.emitted('error-action')).toEqual([
                [{ path: '_form', event: 'retry-payment', label: 'Retry payment' }],
            ]);
        });

        it('hydrates Inertia flash feedback parity on submit onError', async () => {
            mockedState.currentPage = {
                props: {
                    flash: {
                        formBuilder: {
                            formId: 'soft-warnings-form',
                            warnings: { discount: ['High discount — confirm.'] },
                            requiredWarnings: ['discount:a1b2c3d4e5f6'],
                            warningsRequireAcknowledgement: true,
                            positive: { username: 'Available' },
                            info: { note: 'Checked' },
                            actionableErrors: {
                                _form: [
                                    {
                                        message: 'Payment declined.',
                                        action: {
                                            label: 'Update card',
                                            url: '/billing/cards',
                                            method: 'get',
                                        },
                                    },
                                ],
                            },
                        },
                    },
                },
            };

            vi.spyOn(router, 'post').mockImplementationOnce((_url, _data, opts) => {
                opts?.onError?.({
                    _warnings: 'Please acknowledge the warnings before proceeding.',
                    _form: 'Payment declined.',
                });
                opts?.onFinish?.({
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
                    url: new URL('http://localhost/orders'),
                    completed: true,
                    cancelled: false,
                    interrupted: false,
                    onCancelToken: () => {},
                    onBefore: () => {},
                    onBeforeUpdate: () => {},
                    onStart: () => {},
                    onProgress: () => {},
                    onFinish: () => {},
                    onCancel: () => {},
                    onSuccess: () => {},
                    onError: () => {},
                    onFlash: () => {},
                    onPrefetched: () => {},
                    onPrefetching: () => {},
                });
            });

            const wrapper = track(
                mount(FormProvider, {
                    props: { schema: makeSchema() },
                    slots: { default: () => h(FormErrorSummary) },
                }),
            );

            await wrapper.vm.runtime.submit();
            await flush();

            expect(wrapper.vm.runtime.getErrors('_warnings')).toEqual([]);
            expect(wrapper.vm.runtime.getErrors('_form')).toEqual(['Payment declined.']);
            expect(wrapper.vm.runtime.getWarnings('discount')).toEqual([
                'High discount — confirm.',
            ]);
            expect(wrapper.vm.runtime.getPositiveFeedback('username')).toBe('Available');
            expect(wrapper.vm.runtime.getInfoFeedback('note')).toBe('Checked');
            expect(wrapper.vm.runtime.getActionableErrors('_form')).toEqual([
                {
                    message: 'Payment declined.',
                    action: {
                        label: 'Update card',
                        url: '/billing/cards',
                        method: 'get',
                        event: null,
                        external: false,
                    },
                },
            ]);
            expect(wrapper.vm.runtime.warningsRequireAcknowledgement.value).toBe(true);
        });
    });
});
