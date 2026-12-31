import { router } from '@inertiajs/vue3';
import { mount, type VueWrapper } from '@vue/test-utils';
import { defineComponent, h, nextTick, provide, reactive, type Component, type InjectionKey } from 'vue';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import FormErrorSummary from '@/components/core/FormErrorSummary.vue';
import FormField from '@/components/core/FormField.vue';
import FormModal from '@/components/core/FormModal.vue';
import FormProvider from '@/components/core/FormProvider.vue';
import FormRenderer from '@/components/core/FormRenderer.vue';
import CheckboxField from '@/components/fields/CheckboxField.vue';
import CheckboxGroupField from '@/components/fields/CheckboxGroupField.vue';
import ComboboxField from '@/components/fields/ComboboxField.vue';
import CurrencyField from '@/components/fields/CurrencyField.vue';
import DatePickerField from '@/components/fields/DatePickerField.vue';
import FileUploadField from '@/components/fields/FileUploadField.vue';
import ImageUploadField from '@/components/fields/ImageUploadField.vue';
import MultiSelectField from '@/components/fields/MultiSelectField.vue';
import NumberField from '@/components/fields/NumberField.vue';
import PasswordField from '@/components/fields/PasswordField.vue';
import RadioGroupField from '@/components/fields/RadioGroupField.vue';
import SelectField from '@/components/fields/SelectField.vue';
import TextField from '@/components/fields/TextField.vue';
import TextareaField from '@/components/fields/TextareaField.vue';
import ToggleField from '@/components/fields/ToggleField.vue';
import FieldWrapper from '@/components/fields/shared/FieldWrapper.vue';
import { useField } from '@/composables/useField';
import {
    PRECOGNITION_FEEDBACK_HEADER,
    decodePrecognitionFeedbackHeader,
    isSafeActionUrl,
    normalizePrecognitionFeedback,
    readResponseHeader,
    resolveSafeErrorAction,
} from '@/engine/http';
import { buildFieldFeedbackId, buildFieldWarningId } from '@/engine/id';
import { DATA_SLOT } from '@/registry/constants';
import type { ActionableErrorPayload, FieldComponentProps, FieldSchema, FormSchema } from '@/types';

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

type InertiaPostOptions = NonNullable<Parameters<typeof router.post>[2]>;
type InertiaActiveVisit = Parameters<NonNullable<InertiaPostOptions['onFinish']>>[0];

function makeCompletedVisit(): InertiaActiveVisit {
    const visit: Partial<InertiaActiveVisit> = {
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
    };
    return visit as InertiaActiveVisit;
}

function findElementByZIndex(zIndex: string): HTMLElement | undefined {
    return Array.from(document.body.querySelectorAll<HTMLElement>('*')).find(
        (el) => el.style.zIndex === zIndex,
    );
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

    describe('frozen id helpers, DATA_SLOT constants & useField() 2D.2 contract', () => {
        it('exports buildFieldWarningId, buildFieldFeedbackId, and DATA_SLOT 2D.2 keys', () => {
            expect(buildFieldWarningId('fb-order-discount')).toBe('fb-order-discount-warning');
            expect(buildFieldFeedbackId('fb-order-discount')).toBe('fb-order-discount-feedback');
            expect(DATA_SLOT.fieldWarning).toBe('field-warning');
            expect(DATA_SLOT.fieldPositive).toBe('field-positive');
            expect(DATA_SLOT.fieldInfo).toBe('field-info');
            expect(DATA_SLOT.warningSummary).toBe('warning-summary');
        });

        it('exposes reactive 2D.2 properties and dangling-free ariaDescribedBy from useField()', async () => {
            const discountField = makeField({
                name: 'discount',
                path: 'discount',
                label: 'Discount',
                hint: 'Recommended max 30%.',
            });

            let fieldApi: ReturnType<typeof useField> | null = null;
            const Consumer = defineComponent({
                setup() {
                    fieldApi = useField(() => discountField);
                    return () =>
                        h('input', {
                            id: fieldApi!.id.value,
                            'aria-describedby': fieldApi!.ariaDescribedBy.value,
                        });
                },
            });

            const fetchMock = vi.fn<typeof fetch>();
            vi.stubGlobal('fetch', fetchMock);

            const wrapper = track(
                mount(FormProvider, {
                    props: {
                        schema: makeSchema({ schema: [discountField] }),
                        submitMode: 'json',
                    },
                    slots: {
                        default: () => h(Consumer),
                    },
                }),
            );
            await flush();

            expect(fieldApi).not.toBeNull();
            expect(fieldApi!.warningId.value).toBe('fb-soft-warnings-form-discount-warning');
            expect(fieldApi!.feedbackId.value).toBe('fb-soft-warnings-form-discount-feedback');
            expect(fieldApi!.hasWarning.value).toBe(false);
            expect(fieldApi!.positiveFeedback.value).toBeNull();
            expect(fieldApi!.infoFeedback.value).toBeNull();
            expect(fieldApi!.actionableErrors.value).toEqual([]);
            expect(fieldApi!.ariaDescribedBy.value).toBe('fb-soft-warnings-form-discount-hint');

            // Hydrate positive + info via JSON 200 submit
            fetchMock.mockResolvedValueOnce(
                makeJsonResponse({
                    formId: 'soft-warnings-form',
                    postSubmit: 'stay_and_rehydrate',
                    warnings: {},
                    positive: { discount: 'Looks great' },
                    info: { discount: 'Standard discount tier' },
                }),
            );
            await wrapper.vm.runtime.submit();
            await flush();

            expect(fieldApi!.positiveFeedback.value).toBe('Looks great');
            expect(fieldApi!.infoFeedback.value).toBe('Standard discount tier');
            expect(fieldApi!.ariaDescribedBy.value).toBe(
                'fb-soft-warnings-form-discount-hint fb-soft-warnings-form-discount-feedback',
            );

            // Hydrate warning + info via JSON 422 submit (warning suppresses positive)
            fetchMock.mockResolvedValueOnce(
                makeJsonResponse(
                    {
                        message: 'Please acknowledge warnings.',
                        errors: { _warnings: ['Please acknowledge warnings.'] },
                        warnings: { discount: ['Discount exceeds 30%.'] },
                        requiredWarnings: ['discount:a1b2c3d4e5f6'],
                        warningsRequireAcknowledgement: true,
                        positive: { discount: 'Should be suppressed' },
                        info: { discount: 'Approval info stays visible' },
                        actionableErrors: {},
                    },
                    422,
                ),
            );
            await wrapper.vm.runtime.submit();
            await flush();

            expect(fieldApi!.warnings.value).toEqual(['Discount exceeds 30%.']);
            expect(fieldApi!.hasWarning.value).toBe(true);
            expect(fieldApi!.positiveFeedback.value).toBeNull();
            expect(fieldApi!.infoFeedback.value).toBe('Approval info stays visible');
            expect(fieldApi!.ariaDescribedBy.value).toBe(
                'fb-soft-warnings-form-discount-hint fb-soft-warnings-form-discount-warning fb-soft-warnings-form-discount-feedback',
            );

            // Hard error suppresses warning, positive, and info and exposes actionableErrors
            fetchMock.mockResolvedValueOnce(
                makeJsonResponse(
                    {
                        message: 'Invalid discount.',
                        errors: { discount: ['Invalid discount.'] },
                        warnings: { discount: ['Suppressed warning.'] },
                        requiredWarnings: [],
                        warningsRequireAcknowledgement: false,
                        positive: { discount: 'Suppressed positive.' },
                        info: { discount: 'Suppressed info.' },
                        actionableErrors: {
                            discount: [
                                {
                                    message: 'Invalid discount.',
                                    action: { label: 'View policy', url: '/policy', method: 'get' },
                                },
                            ],
                        },
                    },
                    422,
                ),
            );
            wrapper.vm.runtime.acknowledgeWarnings();
            await wrapper.vm.runtime.submit();
            await flush();

            expect(fieldApi!.hasError.value).toBe(true);
            expect(fieldApi!.hasWarning.value).toBe(false);
            expect(fieldApi!.positiveFeedback.value).toBeNull();
            expect(fieldApi!.infoFeedback.value).toBeNull();
            expect(fieldApi!.actionableErrors.value).toEqual([
                {
                    message: 'Invalid discount.',
                    action: {
                        label: 'View policy',
                        url: '/policy',
                        method: 'get',
                        event: null,
                        external: false,
                    },
                },
            ]);
            expect(fieldApi!.ariaDescribedBy.value).toBe(
                'fb-soft-warnings-form-discount-hint fb-soft-warnings-form-discount-error',
            );
        });
    });

    describe('FieldWrapper.vue soft warnings, positive/info badges, actionable errors, popover a11y & portal z-index', () => {
        it('uses persistent sr-only polite live regions, keeps visible warning/info free of aria-live, and avoids dangling IDs', async () => {
            const wrapper = track(
                mount(FieldWrapper, {
                    props: {
                        field: makeField({ hint: 'Max recommended 30%.' }),
                        id: 'fb-order-discount',
                        errors: [],
                        warnings: [],
                        positive: null,
                        info: null,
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

            // Persistent live regions exist before any warning/feedback arrives
            const liveRegions = wrapper.findAll('span.sr-only[role="status"][aria-live="polite"][aria-atomic="true"]');
            expect(liveRegions.length).toBeGreaterThanOrEqual(2);
            expect(liveRegions.every((el) => el.text() === '')).toBe(true);
            expect(wrapper.get('input').attributes('aria-describedby')).toBe('fb-order-discount-hint');

            await wrapper.setProps({
                warnings: ['Discount exceeds 30%.'],
                positive: 'Should be suppressed by warning',
                info: 'Info remains visible alongside warning.',
            });
            await flush();

            expect(wrapper.attributes('data-state')).toBe('warning');
            const input = wrapper.get('input');
            expect(input.attributes('aria-invalid')).toBeUndefined();
            expect(input.attributes('aria-describedby')).toBe(
                'fb-order-discount-hint fb-order-discount-warning fb-order-discount-feedback',
            );

            const warningEl = wrapper.get(`[data-slot="${DATA_SLOT.fieldWarning}"]`);
            expect(warningEl.attributes('id')).toBe('fb-order-discount-warning');
            expect(warningEl.attributes('role')).toBeUndefined();
            expect(warningEl.attributes('aria-live')).toBeUndefined();
            expect(warningEl.text()).toContain('Warning:');
            expect(warningEl.text()).toContain('Discount exceeds 30%.');

            expect(wrapper.find(`[data-slot="${DATA_SLOT.fieldPositive}"]`).exists()).toBe(false);
            const infoEl = wrapper.get(`[data-slot="${DATA_SLOT.fieldInfo}"]`);
            expect(infoEl.attributes('role')).toBeUndefined();
            expect(infoEl.attributes('aria-live')).toBeUndefined();
            expect(infoEl.text()).toContain('Info remains visible alongside warning.');

            const liveTexts = wrapper
                .findAll('span.sr-only[role="status"][aria-live="polite"][aria-atomic="true"]')
                .map((el) => el.text());
            expect(liveTexts).toContain('Warning: Discount exceeds 30%.');
            expect(liveTexts).toContain('Info remains visible alongside warning.');

            // Clearing removes conditional IDs while keeping live regions mounted
            await wrapper.setProps({ warnings: [], positive: null, info: null });
            await flush();
            expect(wrapper.find(`[data-slot="${DATA_SLOT.fieldWarning}"]`).exists()).toBe(false);
            expect(wrapper.find(`[data-slot="${DATA_SLOT.fieldInfo}"]`).exists()).toBe(false);
            expect(wrapper.get('input').attributes('aria-describedby')).toBe('fb-order-discount-hint');
            expect(
                wrapper.findAll('span.sr-only[role="status"][aria-live="polite"][aria-atomic="true"]')
                    .length,
            ).toBeGreaterThanOrEqual(2);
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
            expect(validWrapper.get(`[data-slot="${DATA_SLOT.fieldPositive}"]`).text()).toBe(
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
            expect(errorWrapper.find(`[data-slot="${DATA_SLOT.fieldWarning}"]`).exists()).toBe(false);
            expect(errorWrapper.find(`[data-slot="${DATA_SLOT.fieldPositive}"]`).exists()).toBe(false);
            expect(errorWrapper.find(`[data-slot="${DATA_SLOT.fieldInfo}"]`).exists()).toBe(false);
        });

        it('renders safe Link / POST target size / external new-tab cue / event button and emits error-action on FormProvider', async () => {
            const actionableErrors: ActionableErrorPayload[] = [
                {
                    message: 'Email already registered.',
                    action: { label: 'Sign in', url: '/login', method: 'get' },
                },
                {
                    message: 'Verification needed.',
                    action: { label: 'Resend', url: '/resend', method: 'post' },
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

            const inertiaLink = wrapper.find('a[href="/login"]');
            expect(inertiaLink.exists()).toBe(true);
            expect(inertiaLink.text()).toBe('Sign in');

            const postBtn = wrapper.findAll('button').find((btn) => btn.text() === 'Resend');
            expect(postBtn).toBeDefined();
            expect(postBtn?.classes()).toContain('inline-flex');
            expect(postBtn?.classes()).toContain('min-h-6');
            expect(postBtn?.classes()).toContain('min-w-6');
            expect(postBtn?.classes()).toContain('items-center');

            const externalLink = wrapper.find('a[href="https://docs.example.com/email"]');
            expect(externalLink.exists()).toBe(true);
            expect(externalLink.attributes('target')).toBe('_blank');
            expect(externalLink.attributes('rel')).toBe('noopener noreferrer');
            expect(externalLink.find('span.sr-only').text()).toBe('(opens in a new tab)');

            const retryBtn = wrapper.findAll('button').find((btn) => btn.text() === 'Retry now');
            expect(retryBtn).toBeDefined();
            expect(retryBtn?.classes()).toContain('min-h-6');
            expect(retryBtn?.classes()).toContain('min-w-6');
            await retryBtn!.trigger('click');
            expect(wrapper.emitted('error-action')).toEqual([
                [
                    {
                        path: 'email',
                        event: 'retry-email',
                        label: 'Retry now',
                    },
                ],
            ]);

            expect(wrapper.find('a[href^="javascript:"]').exists()).toBe(false);
            expect(wrapper.find('a[href*="other.example.com"]').exists()).toBe(false);
            expect(wrapper.text()).toContain('Unsafe blocked.');
            expect(wrapper.text()).toContain('Cross-origin POST blocked.');
            expect(wrapper.text()).not.toContain('Evil');
            expect(wrapper.text()).not.toContain('Submit elsewhere');
        });

        it('switches tooltip-mode ActionableError to keyboard-accessible Popover with Escape close and focus restoration', async () => {
            const actionableErrors: ActionableErrorPayload[] = [
                {
                    message: 'Email conflict.',
                    action: { label: 'Resend', url: '/resend', method: 'post' },
                },
                {
                    message: 'External docs.',
                    action: {
                        label: 'Help guide',
                        url: 'https://docs.example.com/guide',
                        method: 'get',
                    },
                },
                {
                    message: 'Retry lookup.',
                    action: { label: 'Retry lookup', event: 'retry-lookup' },
                },
            ];

            const Host = defineComponent({
                setup() {
                    provide(FORM_MODAL_DEPTH_KEY, 2);
                    return () =>
                        h(
                            FormProvider,
                            {
                                schema: makeSchema({
                                    schema: [
                                        makeField({
                                            name: 'email',
                                            path: 'email',
                                            label: 'Email',
                                            errorDisplay: { strategy: 'all', placement: 'tooltip' },
                                        }),
                                    ],
                                }),
                            },
                            {
                                default: () =>
                                    h(FieldWrapper, {
                                        field: makeField({
                                            name: 'email',
                                            path: 'email',
                                            label: 'Email',
                                            errorDisplay: { strategy: 'all', placement: 'tooltip' },
                                        }),
                                        id: 'fb-tooltip-email',
                                        errors: actionableErrors.map((item) => item.message),
                                        actionableErrors,
                                    }),
                            },
                        );
                },
            });

            const wrapper = track(mount(Host, { attachTo: document.body }));
            await flush();

            const trigger = wrapper.get('button[aria-label="Validation error for Email"]');
            expect(trigger.attributes('aria-expanded')).toBe('false');
            expect(trigger.attributes('aria-haspopup')).toBe('dialog');

            await trigger.trigger('click');
            await flush();

            expect(trigger.attributes('aria-expanded')).toBe('true');
            await vi.waitFor(
                () => {
                    expect(findElementByZIndex('58')).toBeDefined();
                    expect(
                        document.body.querySelector<HTMLElement>('[role="dialog"]'),
                    ).not.toBeNull();
                },
                { timeout: 3000 },
            );

            const dialog = document.body.querySelector<HTMLElement>('[role="dialog"]');
            expect(dialog).not.toBeNull();

            const postBtn = Array.from(dialog!.querySelectorAll('button')).find(
                (btn) => btn.textContent?.trim() === 'Resend',
            );
            expect(postBtn).toBeDefined();
            expect(postBtn?.classList.contains('min-h-6')).toBe(true);
            expect(postBtn?.classList.contains('min-w-6')).toBe(true);

            const extLink = dialog!.querySelector('a[href="https://docs.example.com/guide"]');
            expect(extLink).not.toBeNull();
            expect(extLink?.querySelector('span.sr-only')?.textContent).toBe(
                ' (opens in a new tab)',
            );

            const eventBtn = Array.from(dialog!.querySelectorAll('button')).find(
                (btn) => btn.textContent?.trim() === 'Retry lookup',
            );
            expect(eventBtn).toBeDefined();
            expect(eventBtn?.classList.contains('min-h-6')).toBe(true);
            expect(eventBtn?.classList.contains('min-w-6')).toBe(true);
            eventBtn!.click();
            await flush();

            expect(wrapper.findComponent(FormProvider).emitted('error-action')).toEqual([
                [{ path: 'email', event: 'retry-lookup', label: 'Retry lookup' }],
            ]);

            eventBtn!.focus();
            eventBtn!.dispatchEvent(
                new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }),
            );
            await flush();

            expect(trigger.attributes('aria-expanded')).toBe('false');
            expect(document.activeElement).toBe(trigger.element);
        });

        it.each([
            { depth: 0, expected: '48' },
            { depth: 1, expected: '48' },
            { depth: 2, expected: '58' },
        ])(
            'computes portal z-index $expected at modalDepth=$depth for FieldWrapper, SelectField, MultiSelectField, and ComboboxField',
            async ({ depth, expected }) => {
                // 1. FieldWrapper plain tooltip (no actionable error)
                const tooltipHost = defineComponent({
                    setup() {
                        provide(FORM_MODAL_DEPTH_KEY, depth);
                        return () =>
                            h(FieldWrapper, {
                                field: makeField({
                                    errorDisplay: { strategy: 'all', placement: 'tooltip' },
                                }),
                                id: `fb-modal-tooltip-${depth}`,
                                errors: ['Too high.'],
                            });
                    },
                });
                const tooltipWrapper = track(mount(tooltipHost, { attachTo: document.body }));
                await tooltipWrapper
                    .get('button[aria-label="Validation error for Discount"]')
                    .trigger('click');
                await flush();
                await vi.waitFor(
                    () => {
                        expect(findElementByZIndex(expected)).toBeDefined();
                    },
                    { timeout: 3000 },
                );
                tooltipWrapper.unmount();
                document.body.innerHTML = '';

                // 2. SelectField (searchable popover)
                const selectWrapper = track(
                    mount(SelectField, {
                        attachTo: document.body,
                        global: { provide: { [FORM_MODAL_DEPTH_KEY as symbol]: depth } },
                        props: {
                            field: makeField({
                                component: 'select',
                                name: 'country',
                                path: 'country',
                                label: 'Country',
                                options: [{ value: 'nl', label: 'Netherlands' }],
                                props: { searchable: true },
                            }),
                            modelValue: null,
                            id: `fb-select-z-${depth}`,
                            errors: [],
                            disabled: false,
                            readonly: false,
                            required: false,
                            loading: false,
                        },
                    }),
                );
                await selectWrapper.get(`#fb-select-z-${depth}`).trigger('click');
                await flush();
                await vi.waitFor(
                    () => {
                        expect(
                            document.body.querySelector<HTMLElement>(
                                '[data-reka-popper-content-wrapper]',
                            )?.style.zIndex,
                        ).toBe(expected);
                    },
                    { timeout: 3000 },
                );
                selectWrapper.unmount();
                document.body.innerHTML = '';

                // 3. MultiSelectField
                const multiWrapper = track(
                    mount(MultiSelectField, {
                        attachTo: document.body,
                        global: { provide: { [FORM_MODAL_DEPTH_KEY as symbol]: depth } },
                        props: {
                            field: makeField({
                                component: 'multi-select',
                                name: 'tags',
                                path: 'tags',
                                label: 'Tags',
                                options: [{ value: 'a', label: 'Alpha' }],
                            }),
                            modelValue: [],
                            id: `fb-multi-z-${depth}`,
                            errors: [],
                            disabled: false,
                            readonly: false,
                            required: false,
                            loading: false,
                        },
                    }),
                );
                await multiWrapper.get(`#fb-multi-z-${depth}`).trigger('click');
                await flush();
                await vi.waitFor(
                    () => {
                        expect(
                            document.body.querySelector<HTMLElement>(
                                '[data-reka-popper-content-wrapper]',
                            )?.style.zIndex,
                        ).toBe(expected);
                    },
                    { timeout: 3000 },
                );
                multiWrapper.unmount();
                document.body.innerHTML = '';

                // 4. ComboboxField
                const comboWrapper = track(
                    mount(ComboboxField, {
                        attachTo: document.body,
                        global: { provide: { [FORM_MODAL_DEPTH_KEY as symbol]: depth } },
                        props: {
                            field: makeField({
                                component: 'combobox',
                                name: 'city',
                                path: 'city',
                                label: 'City',
                                options: [{ value: 'ams', label: 'Amsterdam' }],
                            }),
                            modelValue: null,
                            id: `fb-combo-z-${depth}`,
                            errors: [],
                            disabled: false,
                            readonly: false,
                            required: false,
                            loading: false,
                        },
                    }),
                );
                await comboWrapper.get('button[aria-label="Toggle options"]').trigger('click');
                await flush();
                await vi.waitFor(
                    () => {
                        expect(
                            document.body.querySelector<HTMLElement>(
                                '[data-reka-popper-content-wrapper]',
                            )?.style.zIndex,
                        ).toBe(expected);
                    },
                    { timeout: 3000 },
                );
            },
        );
    });

    describe('Event forwarding across FormProvider, FormRenderer & FormModal', () => {
        it('emits real warnings-received and error-action events from FormProvider', async () => {
            const fetchMock = vi.fn<typeof fetch>();
            vi.stubGlobal('fetch', fetchMock);
            fetchMock.mockResolvedValueOnce(
                makeJsonResponse(
                    {
                        message: 'Review warnings.',
                        errors: {
                            _warnings: ['Please acknowledge.'],
                            _form: ['Gateway timeout.'],
                        },
                        warnings: { discount: ['Discount exceeds 30%.'] },
                        requiredWarnings: ['discount:a1b2c3d4e5f6'],
                        warningsRequireAcknowledgement: true,
                        positive: {},
                        info: {},
                        actionableErrors: {
                            _form: [
                                {
                                    message: 'Gateway timeout.',
                                    action: { label: 'Retry', event: 'retry-gateway' },
                                },
                            ],
                        },
                    },
                    422,
                ),
            );

            const wrapper = track(
                mount(FormProvider, {
                    props: { schema: makeSchema(), submitMode: 'json' },
                    slots: { default: () => h(FormErrorSummary) },
                }),
            );
            await flush();

            await wrapper.vm.runtime.submit();
            await flush();

            expect(wrapper.emitted('warnings-received')).toEqual([
                [
                    {
                        warnings: { discount: ['Discount exceeds 30%.'] },
                        requiredWarnings: ['discount:a1b2c3d4e5f6'],
                        requiresAcknowledgement: true,
                        source: 'submit',
                    },
                ],
            ]);

            await wrapper.get(`[data-slot="${DATA_SLOT.errorSummary}"] button`).trigger('click');
            await flush();

            expect(wrapper.emitted('error-action')).toEqual([
                [{ path: '_form', event: 'retry-gateway', label: 'Retry' }],
            ]);
        });

        it('emits real warnings-received and error-action events from FormRenderer', async () => {
            mockedState.currentPage = {
                props: {
                    flash: {
                        formBuilder: {
                            formId: 'soft-warnings-form',
                            warnings: { discount: ['High discount warning.'] },
                            requiredWarnings: ['discount:a1b2c3d4e5f6'],
                            warningsRequireAcknowledgement: true,
                            actionableErrors: {
                                _form: [
                                    {
                                        message: 'Payment failed.',
                                        action: { label: 'Retry payment', event: 'retry-payment' },
                                    },
                                ],
                            },
                        },
                    },
                },
            };

            vi.spyOn(router, 'post').mockImplementationOnce((_url, _data, opts) => {
                opts?.onError?.({
                    _warnings: 'Please acknowledge.',
                    _form: 'Payment failed.',
                });
                opts?.onFinish?.(makeCompletedVisit());
            });

            const wrapper = track(
                mount(FormRenderer, {
                    props: { schema: makeSchema() },
                }),
            );
            await flush();

            await wrapper.get('form').trigger('submit');
            await flush();

            expect(wrapper.emitted('warnings-received')).toEqual([
                [
                    {
                        warnings: { discount: ['High discount warning.'] },
                        requiredWarnings: ['discount:a1b2c3d4e5f6'],
                        requiresAcknowledgement: true,
                        source: 'submit',
                    },
                ],
            ]);

            await wrapper.get(`[data-slot="${DATA_SLOT.errorSummary}"] button`).trigger('click');
            await flush();

            expect(wrapper.emitted('error-action')).toEqual([
                [{ path: '_form', event: 'retry-payment', label: 'Retry payment' }],
            ]);
        });

        it('emits real warnings-received and error-action events from FormModal', async () => {
            const fetchMock = vi.fn<typeof fetch>();
            vi.stubGlobal('fetch', fetchMock);
            fetchMock.mockResolvedValueOnce(
                makeJsonResponse(
                    {
                        message: 'Review warnings.',
                        errors: {
                            _warnings: ['Please acknowledge.'],
                            _form: ['Modal gateway error.'],
                        },
                        warnings: { discount: ['Discount exceeds 30%.'] },
                        requiredWarnings: ['discount:a1b2c3d4e5f6'],
                        warningsRequireAcknowledgement: true,
                        positive: {},
                        info: {},
                        actionableErrors: {
                            _form: [
                                {
                                    message: 'Modal gateway error.',
                                    action: { label: 'Retry modal', event: 'retry-modal' },
                                },
                            ],
                        },
                    },
                    422,
                ),
            );

            const wrapper = track(
                mount(FormModal, {
                    attachTo: document.body,
                    props: {
                        open: true,
                        schema: makeSchema({ mode: 'modal' }),
                        submitMode: 'json',
                    },
                }),
            );
            await flush();

            const formEl = document.body.querySelector('form');
            expect(formEl).not.toBeNull();
            formEl!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
            await flush();

            expect(wrapper.emitted('warnings-received')).toEqual([
                [
                    {
                        warnings: { discount: ['Discount exceeds 30%.'] },
                        requiredWarnings: ['discount:a1b2c3d4e5f6'],
                        requiresAcknowledgement: true,
                        source: 'submit',
                    },
                ],
            ]);

            const retryBtn = document.body.querySelector<HTMLButtonElement>(
                `[data-slot="${DATA_SLOT.errorSummary}"] button`,
            );
            expect(retryBtn).not.toBeNull();
            retryBtn!.click();
            await flush();

            expect(wrapper.emitted('error-action')).toEqual([
                [{ path: '_form', event: 'retry-modal', label: 'Retry modal' }],
            ]);
        });
    });

    describe('FormErrorSummary.vue _form, _warnings acknowledgement panel, multi-message & repeated blocked-submit focus', () => {
        it('handles _form external errors, POST target size, external new-tab cue, avoids nested anchors, suppresses _warnings, and focuses warning panel', async () => {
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
            expect(wrapper.find(`[data-slot="${DATA_SLOT.errorSummary}"]`).exists()).toBe(false);

            const warningBox = wrapper.get(`[data-slot="${DATA_SLOT.warningSummary}"]`);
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

            // Verify _form external error, POST Link target size, external cue, and field actionable error without nested <a>
            const summaryWrapper = track(
                mount(FormErrorSummary, {
                    props: {
                        errors: {
                            _form: ['Gateway timeout.', 'Verification expired.', 'External docs.'],
                            email: ['Email already exists.'],
                        },
                        actionableErrors: {
                            _form: [
                                {
                                    message: 'Gateway timeout.',
                                    action: { label: 'Retry payment', event: 'retry-payment' },
                                },
                                {
                                    message: 'Verification expired.',
                                    action: { label: 'Resend code', url: '/resend', method: 'post' },
                                },
                                {
                                    message: 'External docs.',
                                    action: {
                                        label: 'Status page',
                                        url: 'https://status.example.com',
                                        method: 'get',
                                    },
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

            const errorBox = summaryWrapper.get(`[data-slot="${DATA_SLOT.errorSummary}"]`);
            expect(errorBox.find('a[href*="_form"]').exists()).toBe(false);
            expect(errorBox.findAll('a a')).toHaveLength(0);
            expect(errorBox.text()).toContain('Gateway timeout.');
            expect(errorBox.find('a[href="/login"]').exists()).toBe(true);

            const postBtn = errorBox
                .findAll('button')
                .find((btn) => btn.text() === 'Resend code');
            expect(postBtn).toBeDefined();
            expect(postBtn?.classes()).toContain('inline-flex');
            expect(postBtn?.classes()).toContain('min-h-6');
            expect(postBtn?.classes()).toContain('min-w-6');
            expect(postBtn?.classes()).toContain('items-center');

            const extLink = errorBox.get('a[href="https://status.example.com"]');
            expect(extLink.attributes('target')).toBe('_blank');
            expect(extLink.attributes('rel')).toBe('noopener noreferrer');
            expect(extLink.find('span.sr-only').text()).toBe('(opens in a new tab)');

            const eventBtn = errorBox
                .findAll('button')
                .find((btn) => btn.text() === 'Retry payment');
            expect(eventBtn).toBeDefined();
            expect(eventBtn?.classes()).toContain('min-h-6');
            expect(eventBtn?.classes()).toContain('min-w-6');
            await eventBtn!.trigger('click');
            expect(summaryWrapper.emitted('error-action')).toEqual([
                [{ path: '_form', event: 'retry-payment', label: 'Retry payment' }],
            ]);
        });

        it('displays all non-blank _form and field warning messages inside warning-summary', () => {
            const wrapper = track(
                mount(FormErrorSummary, {
                    props: {
                        warnings: {
                            _form: ['First form warning.', '   ', 'Second form warning.'],
                            discount: ['Exceeds 30%.', '', 'Requires VP approval.'],
                        },
                        requiredWarnings: ['discount:a1b2c3d4e5f6'],
                    },
                }),
            );

            const warningBox = wrapper.get(`[data-slot="${DATA_SLOT.warningSummary}"]`);
            const items = warningBox.findAll('li').map((li) => li.text());
            expect(items).toHaveLength(4);
            expect(items[0]).toContain('First form warning.');
            expect(items[1]).toContain('Second form warning.');
            expect(items[2]).toContain('Exceeds 30%.');
            expect(items[3]).toContain('Requires VP approval.');
        });

        it('refocuses warning-summary, respects prefers-reduced-motion, and re-announces on repeated blocked submits', async () => {
            let prefersReducedMotion = false;
            vi.stubGlobal(
                'matchMedia',
                vi.fn((query: string) => ({
                    matches: query === '(prefers-reduced-motion: reduce)' && prefersReducedMotion,
                    media: query,
                    onchange: null,
                    addListener: () => {},
                    removeListener: () => {},
                    addEventListener: () => {},
                    removeEventListener: () => {},
                    dispatchEvent: () => false,
                })),
            );

            const fetchMock = vi.fn<typeof fetch>();
            vi.stubGlobal('fetch', fetchMock);
            fetchMock.mockResolvedValueOnce(
                makeJsonResponse(
                    {
                        message: 'Please acknowledge warnings.',
                        errors: { _warnings: ['Please acknowledge warnings.'] },
                        warnings: { discount: ['Discount exceeds 30%.'] },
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
                    props: { schema: makeSchema(), submitMode: 'json' },
                    slots: {
                        default: () => [
                            h(FormErrorSummary),
                            h('button', { id: 'other-btn', type: 'button' }, 'Other'),
                        ],
                    },
                }),
            );
            await flush();

            const liveRegion = wrapper.get('span.sr-only[role="status"][aria-live="polite"][aria-atomic="true"]');
            expect(liveRegion.text()).toBe('');

            // First blocked submit (server 422)
            await wrapper.vm.runtime.submit();
            await flush();

            expect(wrapper.vm.runtime.warningFocusSeq.value).toBe(1);
            const warningBox = wrapper.get(`[data-slot="${DATA_SLOT.warningSummary}"]`);
            const scrollSpy = vi.fn();
            (warningBox.element as HTMLElement).scrollIntoView = scrollSpy;

            expect(document.activeElement).toBe(warningBox.element);
            expect(liveRegion.text()).toBe(
                'Submission blocked. Please review and acknowledge the warnings before submitting.',
            );

            // Move focus away, then submit again (client-side blocked submit)
            const otherBtn = wrapper.get('#other-btn').element as HTMLButtonElement;
            otherBtn.focus();
            expect(document.activeElement).toBe(otherBtn);

            await wrapper.vm.runtime.submit();
            await flush();

            expect(wrapper.vm.runtime.warningFocusSeq.value).toBe(2);
            expect(document.activeElement).toBe(warningBox.element);
            expect(scrollSpy).toHaveBeenLastCalledWith({
                behavior: 'smooth',
                block: 'center',
            });
            expect(liveRegion.text()).toBe(
                'Submission blocked. Please review and acknowledge the warnings before submitting.',
            );
            expect(fetchMock).toHaveBeenCalledTimes(1);

            // Third blocked submit with prefers-reduced-motion: reduce -> behavior: 'auto'
            prefersReducedMotion = true;
            otherBtn.focus();
            await wrapper.vm.runtime.submit();
            await flush();

            expect(wrapper.vm.runtime.warningFocusSeq.value).toBe(3);
            expect(document.activeElement).toBe(warningBox.element);
            expect(scrollSpy).toHaveBeenLastCalledWith({
                behavior: 'auto',
                block: 'center',
            });
            expect(liveRegion.text()).toBe(
                'Submission blocked. Please review and acknowledge the warnings before submitting.',
            );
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
                opts?.onFinish?.(makeCompletedVisit());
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
            expect(wrapper.vm.runtime.warningFocusSeq.value).toBe(1);
        });
    });

    describe('FormField and built-in field feedback & slot forwarding', () => {
        const builtInFields: ReadonlyArray<readonly [string, Component, string]> = [
            ['TextField', TextField, 'text'],
            ['DatePickerField', DatePickerField, 'date'],
            ['SelectField', SelectField, 'select'],
            ['NumberField', NumberField, 'number'],
            ['TextareaField', TextareaField, 'textarea'],
            ['PasswordField', PasswordField, 'password'],
            ['MultiSelectField', MultiSelectField, 'multi_select'],
            ['FileUploadField', FileUploadField, 'file_upload'],
            ['ImageUploadField', ImageUploadField, 'image_upload'],
            ['CurrencyField', CurrencyField, 'currency'],
            ['RadioGroupField', RadioGroupField, 'radio_group'],
            ['CheckboxGroupField', CheckboxGroupField, 'checkbox_group'],
        ];

        it.each(builtInFields)(
            '%s forwards feedback props and #label/#error slots into FieldWrapper',
            async (_name, FieldComp, componentType) => {
                const field = makeField({
                    component: componentType,
                    name: 'sample',
                    path: 'sample',
                    label: 'Sample Label',
                    options: componentType === 'select' ? [{ value: 'a', label: 'Option A' }] : [],
                });

                const fieldProps = reactive<FieldComponentProps<null>>({
                    field,
                    modelValue: null,
                    id: `fb-${componentType}`,
                    errors: [],
                    warnings: ['Heads up warning'],
                    positiveMessage: null,
                    infoMessage: 'Helpful info',
                    actionableErrors: [],
                    disabled: false,
                    readonly: false,
                    required: true,
                    loading: false,
                });

                const Host = defineComponent({
                    setup() {
                        return () =>
                            h(FieldComp, fieldProps, {
                                label: (slotProps: { id: string; label: string; required: boolean }) =>
                                    h(
                                        'span',
                                        { 'data-test': 'custom-label' },
                                        `${slotProps.label}${slotProps.required ? ' *' : ''} (${slotProps.id})`,
                                    ),
                                error: (slotProps: {
                                    errors: string[];
                                    errorId: string;
                                    actionableErrors: Array<{
                                        message: string;
                                        action: { label: string } | null;
                                    }>;
                                }) =>
                                    h(
                                        'div',
                                        { 'data-test': 'custom-error', id: slotProps.errorId },
                                        `${slotProps.errors.join('|')}:${slotProps.actionableErrors[0]?.action?.label ?? ''}`,
                                    ),
                            });
                    },
                });

                const wrapper = track(mount(Host));

                expect(wrapper.get('[data-test="custom-label"]').text()).toBe(
                    `Sample Label * (fb-${componentType})`,
                );
                expect(wrapper.get(`[data-slot="${DATA_SLOT.fieldWarning}"]`).text()).toContain(
                    'Heads up warning',
                );
                expect(wrapper.get(`[data-slot="${DATA_SLOT.fieldInfo}"]`).text()).toContain(
                    'Helpful info',
                );
                expect(wrapper.find(`[data-slot="${DATA_SLOT.fieldPositive}"]`).exists()).toBe(false);

                fieldProps.warnings = [];
                fieldProps.positiveMessage = 'Looks valid';
                fieldProps.infoMessage = null;
                await flush();

                expect(wrapper.get(`[data-slot="${DATA_SLOT.fieldPositive}"]`).text()).toBe(
                    'Looks valid',
                );

                fieldProps.errors = ['Needs attention'];
                fieldProps.actionableErrors = [
                    {
                        message: 'Needs attention',
                        action: { label: 'Fix now', event: 'fix' },
                    },
                ];
                await flush();

                expect(wrapper.get('[data-test="custom-error"]').attributes('id')).toBe(
                    `fb-${componentType}-error`,
                );
                expect(wrapper.get('[data-test="custom-error"]').text()).toBe(
                    'Needs attention:Fix now',
                );
            },
        );

        it('forwards feedback props and #label/#error slots from FormField and exposes feedback in #field override scope', async () => {
            const fetchMock = vi.fn<typeof fetch>();
            vi.stubGlobal('fetch', fetchMock);

            const field = makeField({
                component: 'text',
                name: 'discount',
                path: 'discount',
                label: 'Discount',
            });
            const noteField = makeField({
                component: 'text',
                name: 'username',
                path: 'username',
                label: 'Username',
            });

            const capturedScopes: Array<Record<string, unknown>> = [];
            const wrapper = track(
                mount(FormProvider, {
                    props: {
                        schema: makeSchema({ schema: [field, noteField] }),
                        submitMode: 'json',
                    },
                    slots: {
                        default: () => [
                            h(
                                FormField,
                                { name: 'discount' },
                                {
                                    'label-discount': (slotProps: { label: string }) =>
                                        h('span', { 'data-test': 'ff-label' }, `Custom ${slotProps.label}`),
                                    'error-discount': (slotProps: {
                                        errors: string[];
                                        actionableErrors: Array<{ action: { label: string } | null }>;
                                    }) =>
                                        h(
                                            'div',
                                            { 'data-test': 'ff-error' },
                                            `${slotProps.errors.join('|')}:${slotProps.actionableErrors[0]?.action?.label ?? ''}`,
                                        ),
                                },
                            ),
                            h(
                                FormField,
                                { name: 'username' },
                                {
                                    'field-username': (scope: Record<string, unknown>) => {
                                        capturedScopes.push(scope);
                                        return h('div', { 'data-test': 'ff-override' }, 'Override');
                                    },
                                },
                            ),
                        ],
                    },
                }),
            );
            await flush();

            fetchMock.mockResolvedValueOnce(
                makeJsonResponse(
                    {
                        message: 'Review required',
                        errors: { discount: ['Blocked discount'] },
                        warnings: { username: ['Check username'] },
                        requiredWarnings: [],
                        warningsRequireAcknowledgement: false,
                        positive: { discount: 'Should be suppressed' },
                        info: { username: 'Info note' },
                        actionableErrors: {
                            discount: [
                                {
                                    message: 'Blocked discount',
                                    action: { label: 'Open guide', event: 'guide' },
                                },
                            ],
                        },
                    },
                    422,
                ),
            );
            await wrapper.vm.runtime.submit();
            await flush();

            const capturedScope = capturedScopes.at(-1);
            expect(capturedScope).toBeDefined();
            expect(wrapper.get('[data-test="ff-label"]').text()).toBe('Custom Discount');
            expect(wrapper.get('[data-test="ff-error"]').text()).toBe(
                'Blocked discount:Open guide',
            );
            expect(capturedScope?.warnings).toEqual(['Check username']);
            expect(capturedScope?.positiveMessage).toBeNull();
            expect(capturedScope?.infoMessage).toBe('Info note');
            expect(capturedScope?.actionableErrors).toEqual([]);
        });

        it('passes positiveMessage and warnings from FormField to TextField when no hard error exists', async () => {
            const fetchMock = vi.fn<typeof fetch>();
            vi.stubGlobal('fetch', fetchMock);

            const field = makeField({
                component: 'text',
                name: 'discount',
                path: 'discount',
                label: 'Discount',
            });

            const wrapper = track(
                mount(FormProvider, {
                    props: {
                        schema: makeSchema({ schema: [field] }),
                        submitMode: 'json',
                    },
                    slots: {
                        default: () => h(FormField, { name: 'discount' }),
                    },
                }),
            );
            await flush();

            fetchMock.mockResolvedValueOnce(
                makeJsonResponse({
                    formId: 'soft-warnings-form',
                    postSubmit: 'stay_and_rehydrate',
                    warnings: {},
                    positive: { discount: 'All good' },
                    info: { discount: 'Tier A' },
                }),
            );
            await wrapper.vm.runtime.submit();
            await flush();

            expect(wrapper.get(`[data-slot="${DATA_SLOT.fieldPositive}"]`).text()).toBe('All good');
            expect(wrapper.get(`[data-slot="${DATA_SLOT.fieldInfo}"]`).text()).toBe('Tier A');
        });

        it.each([
            ['CheckboxField', CheckboxField, 'checkbox'],
            ['ToggleField', ToggleField, 'toggle'],
        ] as const)(
            '%s forwards feedback props and #error slot into FieldWrapper',
            async (_name, FieldComp, componentType) => {
                const fieldProps = reactive<FieldComponentProps<boolean>>({
                    field: makeField({
                        component: componentType,
                        name: 'agree',
                        path: 'agree',
                        label: 'Agree',
                    }),
                    modelValue: false,
                    id: `fb-${componentType}`,
                    errors: [],
                    warnings: ['Heads up'],
                    positiveMessage: null,
                    infoMessage: 'Info copy',
                    actionableErrors: [],
                    disabled: false,
                    readonly: false,
                    required: true,
                    loading: false,
                });

                const wrapper = track(
                    mount(
                        defineComponent({
                            setup() {
                                return () =>
                                    h(FieldComp, fieldProps, {
                                        error: (slotProps: {
                                            errors: string[];
                                            errorId: string;
                                            actionableErrors: Array<{
                                                message: string;
                                                action: { label: string } | null;
                                            }>;
                                        }) =>
                                            h(
                                                'div',
                                                { 'data-test': 'inline-error', id: slotProps.errorId },
                                                `${slotProps.errors.join('|')}:${slotProps.actionableErrors[0]?.action?.label ?? ''}`,
                                            ),
                                    });
                            },
                        }),
                    ),
                );

                expect(wrapper.get(`[data-slot="${DATA_SLOT.fieldWarning}"]`).text()).toContain(
                    'Heads up',
                );
                expect(wrapper.get(`[data-slot="${DATA_SLOT.fieldInfo}"]`).text()).toContain(
                    'Info copy',
                );

                fieldProps.warnings = [];
                fieldProps.positiveMessage = 'Confirmed';
                fieldProps.infoMessage = null;
                await flush();
                expect(wrapper.get(`[data-slot="${DATA_SLOT.fieldPositive}"]`).text()).toBe(
                    'Confirmed',
                );

                fieldProps.errors = ['Required'];
                fieldProps.actionableErrors = [
                    { message: 'Required', action: { label: 'Read terms', event: 'terms' } },
                ];
                await flush();
                expect(wrapper.get('[data-test="inline-error"]').text()).toBe(
                    'Required:Read terms',
                );
            },
        );

        it('exposes labelId from FieldWrapper #label slot props in both label and legend modes', () => {
            const divWrapper = track(
                mount(FieldWrapper, {
                    props: { field: makeField(), id: 'fb-label-div' },
                    slots: {
                        label: ({ id, labelId, label }: { id: string; labelId: string; label: string }) =>
                            h('span', { id: labelId, 'data-for': id }, label),
                    },
                }),
            );
            expect(divWrapper.get('#fb-label-div-label').attributes('data-for')).toBe('fb-label-div');

            const fieldsetWrapper = track(
                mount(FieldWrapper, {
                    props: { field: makeField(), id: 'fb-label-fs', useFieldset: true },
                    slots: {
                        label: ({ id, labelId, label }: { id: string; labelId: string; label: string }) =>
                            h('span', { 'data-label-id': labelId, 'data-for': id }, label),
                    },
                }),
            );
            expect(fieldsetWrapper.get('legend [data-label-id]').attributes('data-label-id')).toBe(
                'fb-label-fs-label',
            );
        });

        it('forwards submitMode="json" from FormRenderer to useFormBuilder', async () => {
            const fetchMock = vi.fn<typeof fetch>().mockResolvedValueOnce(
                makeJsonResponse({
                    formId: 'soft-warnings-form',
                    postSubmit: 'stay_and_rehydrate',
                }),
            );
            vi.stubGlobal('fetch', fetchMock);
            const postSpy = vi.spyOn(router, 'post');

            const wrapper = track(
                mount(FormRenderer, {
                    props: {
                        schema: makeSchema(),
                        submitMode: 'json',
                    },
                }),
            );
            await flush();

            await wrapper.vm.submit();
            await flush();

            expect(postSpy).not.toHaveBeenCalled();
            expect(fetchMock).toHaveBeenCalledTimes(1);
            expect(fetchMock.mock.calls[0]?.[0]).toBe('/orders');
        });

        it('keeps searchable SelectField ARIA valid and skips capacity-disabled options during keyboard navigation', async () => {
            const wrapper = track(
                mount(SelectField, {
                    attachTo: document.body,
                    props: {
                        field: makeField({
                            component: 'select',
                            name: 'slot',
                            path: 'slot',
                            label: 'Time slot',
                            props: { searchable: true },
                            options: [
                                { value: 'a', label: 'Morning' },
                                { value: 'b', label: 'Afternoon' },
                                { value: 'c', label: 'Evening' },
                            ],
                            capacity: {
                                poll: false,
                                pollSeconds: 30,
                                broadcastChannel: null,
                                holdOnSelect: null,
                                whenFull: 'disable',
                                options: {
                                    a: {
                                        state: 'full',
                                        remaining: 0,
                                    },
                                    b: {
                                        state: 'available',
                                        remaining: 4,
                                    },
                                    c: {
                                        state: 'full',
                                        remaining: 0,
                                    },
                                },
                            },
                        }),
                        modelValue: null,
                        id: 'fb-capacity-select',
                        errors: ['Select an available slot'],
                        required: true,
                        disabled: false,
                        readonly: false,
                        loading: false,
                    },
                }),
            );
            await flush();

            const trigger = wrapper.get('button#fb-capacity-select');
            expect(trigger.attributes('role')).toBeUndefined();
            expect(trigger.attributes('aria-haspopup')).toBe('dialog');
            expect(trigger.attributes('aria-invalid')).toBeUndefined();
            expect(trigger.attributes('aria-required')).toBeUndefined();
            expect(trigger.attributes('aria-describedby')).toBe('fb-capacity-select-error');

            await trigger.trigger('click');
            await vi.waitFor(() => {
                expect(document.body.querySelector('input[role="combobox"]')).not.toBeNull();
            });
            await flush();

            const searchInput = document.body.querySelector(
                'input[role="combobox"]',
            ) as HTMLInputElement;
            expect(searchInput.getAttribute('aria-invalid')).toBe('true');
            expect(searchInput.getAttribute('aria-required')).toBe('true');

            const options = Array.from(
                document.body.querySelectorAll<HTMLButtonElement>('[role="option"]'),
            );
            expect(options[0]?.disabled).toBe(true);
            expect(options[1]?.disabled).toBe(false);
            expect(options[2]?.disabled).toBe(true);
            expect(searchInput.getAttribute('aria-activedescendant')).toBe(options[1]?.id);

            searchInput.dispatchEvent(
                new KeyboardEvent('keydown', { key: 'ArrowDown', bubbles: true, cancelable: true }),
            );
            await flush();
            expect(searchInput.getAttribute('aria-activedescendant')).toBe(options[1]?.id);

            searchInput.dispatchEvent(
                new KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true }),
            );
            await flush();
            expect(wrapper.emitted('update:modelValue')?.[0]).toEqual(['b']);
        });
    });
});
