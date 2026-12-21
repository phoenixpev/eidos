import { mount, type VueWrapper } from '@vue/test-utils';
import { defineComponent, h, nextTick, ref } from 'vue';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
    CONTEXT_TOKEN_HEADER as BARREL_CONTEXT_TOKEN_HEADER,
    LOCALE_HEADER as BARREL_LOCALE_HEADER,
    SERVER_TIME_HEADER as BARREL_SERVER_TIME_HEADER,
    createValidationCoalescer as barrelCreateValidationCoalescer,
    parseServerTimeHeader as barrelParseServerTimeHeader,
    useSessionRecovery as barrelUseSessionRecovery,
    type ActionableErrorPayload,
    type AllowOtherConfig,
    type ApiErrorPayload,
    type FormBuilderRuntime,
    type FormSchema,
    type OptionItem,
    type OtherOptionValue,
} from '@/index';
import { useFormBuilder, type UseFormBuilderOptions } from '@/composables/useFormBuilder';
import {
    CONTEXT_TOKEN_HEADER as RECOVERY_CONTEXT_TOKEN_HEADER,
    SERVER_TIME_HEADER as RECOVERY_SERVER_TIME_HEADER,
    parseServerTimeHeader,
    useSessionRecovery,
} from '@/composables/useSessionRecovery';
import {
    CONTEXT_TOKEN_HEADER,
    FormHttpError,
    LOCALE_HEADER,
    SERVER_TIME_HEADER,
    formFetch,
    getFormHeaders,
    parseErrorPayload,
} from '@/engine/http';
import { createValidationCoalescer } from '@/engine/validationCoalescer';

interface CapturedXhrRequest {
    url: string;
    method: string;
    headers: Record<string, string>;
    data: unknown;
}

interface MockXhrResponse {
    status: number;
    statusText: string;
    headers: Record<string, string>;
    body: string;
}

const mockedState = vi.hoisted(() => ({
    precogHandler: null as ((req: CapturedXhrRequest) => MockXhrResponse) | null,
    precogAsyncHandler: null as ((req: CapturedXhrRequest) => Promise<MockXhrResponse>) | null,
    capturedRequests: [] as CapturedXhrRequest[],
    currentPage: { props: {}, flash: undefined } as Record<string, unknown>,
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
    private aborted = false;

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

    abort(): void {
        if (this.aborted) {
            return;
        }
        this.aborted = true;
        this.readyState = 4;
        this.onabort?.();
        this.dispatch('abort');
    }

    send(rawBody?: Document | XMLHttpRequestBodyInit | null): void {
        let parsedData: unknown = rawBody ?? null;
        if (typeof rawBody === 'string') {
            try {
                parsedData = JSON.parse(rawBody);
            } catch {
                parsedData = rawBody;
            }
        }

        const captured: CapturedXhrRequest = {
            url: this.reqUrl,
            method: this.reqMethod,
            headers: { ...this.reqHeaders },
            data: parsedData,
        };
        mockedState.capturedRequests.push(captured);

        const deliver = (res: MockXhrResponse): void => {
            if (this.aborted) {
                return;
            }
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
            this.dispatch('load');
            this.dispatch('loadend');
        };

        if (mockedState.precogAsyncHandler) {
            void mockedState.precogAsyncHandler(captured).then(deliver);
            return;
        }

        const res: MockXhrResponse = mockedState.precogHandler
            ? mockedState.precogHandler(captured)
            : {
                  status: 204,
                  statusText: 'No Content',
                  headers: {
                      precognition: 'true',
                      'precognition-success': 'true',
                  },
                  body: '',
              };

        queueMicrotask(() => deliver(res));
    }

    private dispatch(type: string): void {
        const bucket = this.listeners.get(type);
        if (!bucket) {
            return;
        }
        for (const fn of bucket) {
            fn();
        }
    }
}

function makeJsonResponse(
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

function make204(): MockXhrResponse {
    return {
        status: 204,
        statusText: 'No Content',
        headers: {
            precognition: 'true',
            'precognition-success': 'true',
        },
        body: '',
    };
}

function makeJsonXhrError(status: number, payload: Record<string, unknown>): MockXhrResponse {
    return {
        status,
        statusText: status === 403 ? 'Forbidden' : status === 410 ? 'Gone' : 'Error',
        headers: {
            precognition: 'true',
            'content-type': 'application/json',
        },
        body: JSON.stringify(payload),
    };
}

function makeDeferred<T>(): {
    promise: Promise<T>;
    resolve: (value: T) => void;
    reject: (reason?: unknown) => void;
} {
    let resolve!: (value: T) => void;
    let reject!: (reason?: unknown) => void;
    const promise = new Promise<T>((res, rej) => {
        resolve = res;
        reject = rej;
    });
    return { promise, resolve, reject };
}

function makeSchema(overrides: Partial<FormSchema> = {}): FormSchema {
    return {
        id: 'recovery-form',
        version: 1,
        schemaFormat: 2,
        schemaHash: 'hash_schema_1',
        structureHash: 'hash_struct_1',
        contextToken: 'ctx_initial',
        contextRefreshEndpoint: '/_form-builder/recovery-form/context',
        errorBag: 'recovery-form',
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
            errorDisplay: { strategy: 'all', placement: 'inline' },
            modal: { size: 'lg', side: 'right', hideTitle: false },
        },
        validation: {
            mode: 'on_submit',
            usePrecognition: true,
            endpoint: '/_form-builder/recovery-form/validate',
            debounceMs: 150,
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
            enabled: true,
            activeDraftId: null,
            endpoint: '/_form-builder/recovery-form/drafts',
            availableDrafts: [],
        },
        initialValues: {
            email: 'alice@example.com',
            name: 'Alice',
        },
        readOnlyValues: {},
        deprecatedFields: {},
        schema: [
            {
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
            },
            {
                nodeType: 'field',
                component: 'text',
                name: 'name',
                path: 'name',
                label: 'Name',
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
        actions: {
            position: 'footer',
            align: 'end',
            items: [],
        },
        ...overrides,
    };
}

function mountFormBuilder(
    schema: FormSchema,
    options: UseFormBuilderOptions = {},
): {
    form: FormBuilderRuntime;
    unmount: () => void;
} {
    let runtime!: FormBuilderRuntime;
    const Host = defineComponent({
        setup() {
            runtime = useFormBuilder(schema, options);
            return () => h('div');
        },
    });
    const wrapper: VueWrapper = mount(Host);
    return {
        form: runtime,
        unmount: () => wrapper.unmount(),
    };
}

async function flushMicrotasks(): Promise<void> {
    for (let i = 0; i < 12; i += 1) {
        await Promise.resolve();
    }
    await nextTick();
    for (let i = 0; i < 6; i += 1) {
        await Promise.resolve();
    }
    await nextTick();
}

describe('4A-T8 HTTP headers, error parsing, barrel exports, and schema types', () => {
    const fetchMock = vi.fn<typeof fetch>();

    beforeEach(() => {
        fetchMock.mockReset();
        vi.stubGlobal('fetch', fetchMock);
    });

    afterEach(() => {
        vi.unstubAllGlobals();
        vi.restoreAllMocks();
    });

    it('exports matching header constants and recovery/coalescer helpers from barrel and source modules', () => {
        expect(CONTEXT_TOKEN_HEADER).toBe('X-Form-Context-Token');
        expect(LOCALE_HEADER).toBe('X-Form-Locale');
        expect(SERVER_TIME_HEADER).toBe('X-Form-Server-Time');
        expect(CONTEXT_TOKEN_HEADER).toBe(RECOVERY_CONTEXT_TOKEN_HEADER);
        expect(SERVER_TIME_HEADER).toBe(RECOVERY_SERVER_TIME_HEADER);

        expect(BARREL_CONTEXT_TOKEN_HEADER).toBe(CONTEXT_TOKEN_HEADER);
        expect(BARREL_LOCALE_HEADER).toBe(LOCALE_HEADER);
        expect(BARREL_SERVER_TIME_HEADER).toBe(SERVER_TIME_HEADER);
        expect(barrelCreateValidationCoalescer).toBe(createValidationCoalescer);
        expect(barrelUseSessionRecovery).toBe(useSessionRecovery);
        expect(barrelParseServerTimeHeader).toBe(parseServerTimeHeader);

        const option: OptionItem = { value: 'a', label: 'A', icon: 'check', color: '#0ea5e9' };
        const allowOther: AllowOtherConfig = { sentinel: '__other__', label: 'Other' };
        const otherVal: OtherOptionValue = { value: '__other__', other: 'Custom' };
        const apiError: ApiErrorPayload = {
            error: 'legacy_code',
            code: 'context_token_expired',
            message: 'Expired',
        };
        const actionable: ActionableErrorPayload = {
            message: 'Please sign in again.',
            code: 'unauthenticated',
        };
        expect(option.icon).toBe('check');
        expect(allowOther.label).toBe('Other');
        expect(otherVal.other).toBe('Custom');
        expect(apiError.code).toBe('context_token_expired');
        expect(actionable.code).toBe('unauthenticated');
    });

    it('prefers code over error in parseErrorPayload while preserving error and message', async () => {
        expect(
            parseErrorPayload(
                { code: 'context_token_expired', error: 'invalid_context_token', message: 'Expired' },
                403,
            ),
        ).toEqual({
            code: 'context_token_expired',
            error: 'invalid_context_token',
            message: 'Expired',
        });

        expect(
            parseErrorPayload({ error: 'invalid_context_token', message: 'Invalid' }, 403),
        ).toEqual({
            code: 'invalid_context_token',
            error: 'invalid_context_token',
            message: 'Invalid',
        });

        expect(
            parseErrorPayload({ code: '', error: 'legacy_error', message: 'Fallback' }, 400),
        ).toEqual({
            code: 'legacy_error',
            error: 'legacy_error',
            message: 'Fallback',
        });

        expect(parseErrorPayload({ code: 'preview_token_read_only' }, 403)).toEqual({
            code: 'preview_token_read_only',
            error: null,
            message: 'Request failed with status 403.',
        });

        expect(parseErrorPayload(null, 500)).toEqual({
            code: null,
            error: null,
            message: 'Request failed with status 500.',
        });

        const payload = {
            code: 'context_token_expired',
            error: 'legacy_error',
            message: 'Session expired.',
        };
        fetchMock.mockResolvedValueOnce(makeJsonResponse(payload, 403));

        let caught: unknown;
        try {
            await formFetch('/submit', { method: 'POST', contextToken: 'ctx_1' });
        } catch (err) {
            caught = err;
        }
        expect(caught).toBeInstanceOf(FormHttpError);
        const httpError = caught as FormHttpError;
        expect(httpError.status).toBe(403);
        expect(httpError.code).toBe('context_token_expired');
        expect(httpError.message).toBe('Session expired.');
        expect(httpError.payload).toEqual(payload);
    });

    it('adds X-Form-Locale header when provided without breaking existing getFormHeaders callers', async () => {
        expect(getFormHeaders('ctx_1')[CONTEXT_TOKEN_HEADER]).toBe('ctx_1');
        expect(getFormHeaders('ctx_1')[LOCALE_HEADER]).toBeUndefined();

        const withExtra = getFormHeaders('ctx_1', { 'X-Custom': 'yes' });
        expect(withExtra['X-Custom']).toBe('yes');
        expect(withExtra[LOCALE_HEADER]).toBeUndefined();

        const withLocale = getFormHeaders('ctx_1', { 'X-Custom': 'yes' }, 'fr-CA');
        expect(withLocale[CONTEXT_TOKEN_HEADER]).toBe('ctx_1');
        expect(withLocale[LOCALE_HEADER]).toBe('fr-CA');
        expect(withLocale['X-Custom']).toBe('yes');

        expect(getFormHeaders('ctx_1', undefined, '   ')[LOCALE_HEADER]).toBeUndefined();
        expect(getFormHeaders('ctx_1', undefined, null)[LOCALE_HEADER]).toBeUndefined();
        expect(getFormHeaders('ctx_1', undefined, 'en\r\nX-Inject: 1')[LOCALE_HEADER]).toBeUndefined();

        const overridden = getFormHeaders('ctx_1', { [LOCALE_HEADER]: 'de' }, 'fr');
        expect(overridden[LOCALE_HEADER]).toBe('de');

        fetchMock.mockResolvedValueOnce(makeJsonResponse({ ok: true }, 200));
        await formFetch('/submit', {
            method: 'POST',
            contextToken: 'ctx_1',
            locale: 'es',
        });
        const headers = new Headers(fetchMock.mock.calls[0]?.[1]?.headers);
        expect(headers.get(CONTEXT_TOKEN_HEADER)).toBe('ctx_1');
        expect(headers.get(LOCALE_HEADER)).toBe('es');
    });
});

describe('useFormBuilder silent session recovery and validation coalescing', () => {
    const fetchMock = vi.fn<typeof fetch>();

    beforeEach(() => {
        vi.useFakeTimers();
        fetchMock.mockReset();
        mockedState.precogHandler = null;
        mockedState.precogAsyncHandler = null;
        mockedState.capturedRequests = [];
        mockedState.currentPage = { props: {}, flash: undefined };
        vi.stubGlobal('fetch', fetchMock);
        vi.stubGlobal('XMLHttpRequest', FakeXMLHttpRequest);
    });

    afterEach(() => {
        vi.useRealTimers();
        vi.unstubAllGlobals();
        vi.restoreAllMocks();
    });

    it('silently refreshes contextToken once on 419 and retries submitMode=json with updated header and body', async () => {
        const events: Array<{ event: string; payload: unknown }> = [];
        fetchMock
            .mockResolvedValueOnce(makeJsonResponse({ message: 'CSRF expired' }, 419))
            .mockResolvedValueOnce(makeJsonResponse({ contextToken: 'ctx_refreshed' }, 200))
            .mockResolvedValueOnce(
                makeJsonResponse({ formId: 'recovery-form', postSubmit: 'stay_and_rehydrate' }, 200),
            );

        const { form, unmount } = mountFormBuilder(makeSchema(), {
            submitMode: 'json',
            onEvent: (event, ...args) => {
                events.push({ event, payload: args[0] });
            },
        });

        await form.submit();

        expect(fetchMock).toHaveBeenCalledTimes(3);
        expect(fetchMock.mock.calls[0]?.[0]).toBe('/submit');
        expect(fetchMock.mock.calls[1]?.[0]).toBe('/_form-builder/recovery-form/context');
        expect(fetchMock.mock.calls[2]?.[0]).toBe('/submit');

        const retryInit = fetchMock.mock.calls[2]?.[1];
        expect(new Headers(retryInit?.headers).get(CONTEXT_TOKEN_HEADER)).toBe('ctx_refreshed');
        expect(JSON.parse(String(retryInit?.body))).toMatchObject({
            contextToken: 'ctx_refreshed',
            email: 'alice@example.com',
        });

        expect(form.contextToken.value).toBe('ctx_refreshed');
        expect(events.some((e) => e.event === 'submit-success')).toBe(true);
        expect(events.some((e) => e.event === 'submit-error')).toBe(false);
        unmount();
    });

    it('silently recovers on 403 invalid_context_token and context_token_expired in submitMode=json and saveDraft()', async () => {
        fetchMock
            .mockResolvedValueOnce(
                makeJsonResponse(
                    {
                        code: 'invalid_context_token',
                        error: 'invalid_context_token',
                        message: 'Invalid token',
                    },
                    403,
                ),
            )
            .mockResolvedValueOnce(makeJsonResponse({ contextToken: 'ctx_after_invalid' }, 200))
            .mockResolvedValueOnce(
                makeJsonResponse({ formId: 'recovery-form', postSubmit: 'stay_and_rehydrate' }, 200),
            )
            .mockResolvedValueOnce(
                makeJsonResponse(
                    {
                        code: 'context_token_expired',
                        error: 'legacy_error',
                        message: 'Expired',
                    },
                    403,
                ),
            )
            .mockResolvedValueOnce(makeJsonResponse({ contextToken: 'ctx_after_draft' }, 200))
            .mockResolvedValueOnce(
                makeJsonResponse(
                    {
                        draft: {
                            id: 'draft_1',
                            label: 'Saved',
                            version: 1,
                            lastActiveStep: null,
                            updatedAt: '2026-12-21T19:00:00Z',
                            values: { email: 'alice@example.com', name: 'Alice' },
                        },
                    },
                    200,
                ),
            );

        const { form, unmount } = mountFormBuilder(makeSchema(), { submitMode: 'json' });

        await form.submit();
        expect(form.contextToken.value).toBe('ctx_after_invalid');

        const draft = await form.saveDraft('Saved');
        expect(draft?.id).toBe('draft_1');
        expect(form.contextToken.value).toBe('ctx_after_draft');

        const draftRetryInit = fetchMock.mock.calls[5]?.[1];
        expect(new Headers(draftRetryInit?.headers).get(CONTEXT_TOKEN_HEADER)).toBe('ctx_after_draft');
        expect(JSON.parse(String(draftRetryInit?.body))).toMatchObject({
            contextToken: 'ctx_after_draft',
            label: 'Saved',
        });
        unmount();
    });

    it('caps session recovery retries at 1 on repeated 419 responses', async () => {
        const events: Array<{ event: string; payload: unknown }> = [];
        fetchMock
            .mockResolvedValueOnce(makeJsonResponse({ message: 'Expired 1' }, 419))
            .mockResolvedValueOnce(makeJsonResponse({ contextToken: 'ctx_once' }, 200))
            .mockResolvedValueOnce(makeJsonResponse({ message: 'Expired 2' }, 419));

        const { form, unmount } = mountFormBuilder(makeSchema(), {
            submitMode: 'json',
            onEvent: (event, ...args) => {
                events.push({ event, payload: args[0] });
            },
        });

        await form.submit();

        expect(fetchMock).toHaveBeenCalledTimes(3);
        expect(form.contextToken.value).toBe('ctx_once');
        expect(events).toContainEqual({
            event: 'submit-error',
            payload: {
                formId: 'recovery-form',
                errors: {},
                status: 419,
            },
        });
        unmount();
    });

    it('never refreshes or retries 403 preview_token_read_only or 410 guest_link_consumed', async () => {
        const events: Array<{ event: string; payload: unknown }> = [];
        fetchMock
            .mockResolvedValueOnce(
                makeJsonResponse(
                    {
                        code: 'preview_token_read_only',
                        error: 'preview_token_read_only',
                        message: 'Preview token is read-only.',
                    },
                    403,
                ),
            )
            .mockResolvedValueOnce(
                makeJsonResponse(
                    {
                        code: 'guest_link_consumed',
                        error: 'guest_link_consumed',
                        message: 'Guest link already consumed.',
                    },
                    410,
                ),
            );

        const { form, unmount } = mountFormBuilder(makeSchema(), {
            submitMode: 'json',
            onEvent: (event, ...args) => {
                events.push({ event, payload: args[0] });
            },
        });

        await form.submit();
        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(form.contextToken.value).toBe('ctx_initial');

        await form.submit();
        expect(fetchMock).toHaveBeenCalledTimes(2);
        expect(form.contextToken.value).toBe('ctx_initial');

        expect(events).toEqual([
            {
                event: 'submit-error',
                payload: { formId: 'recovery-form', errors: {}, status: 403 },
            },
            {
                event: 'submit-error',
                payload: { formId: 'recovery-form', errors: {}, status: 410 },
            },
        ]);
        unmount();
    });

    it('recovers Precognition validateFields() once on 403 invalid_context_token and never retries preview_token_read_only', async () => {
        let attempt = 0;
        mockedState.precogHandler = () => {
            attempt += 1;
            if (attempt === 1) {
                return makeJsonXhrError(403, {
                    code: 'invalid_context_token',
                    error: 'invalid_context_token',
                    message: 'Expired token.',
                });
            }
            if (attempt === 2) {
                return make204();
            }
            return makeJsonXhrError(403, {
                code: 'preview_token_read_only',
                error: 'preview_token_read_only',
                message: 'Read-only preview token.',
            });
        };
        fetchMock.mockResolvedValueOnce(makeJsonResponse({ contextToken: 'ctx_precog_new' }, 200));

        const { form, unmount } = mountFormBuilder(makeSchema());

        const ok = await form.validateFields(['email']);
        expect(ok).toBe(true);
        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(mockedState.capturedRequests).toHaveLength(2);
        expect(mockedState.capturedRequests[0]?.headers['x-form-context-token']).toBe('ctx_initial');
        expect(mockedState.capturedRequests[1]?.headers['x-form-context-token']).toBe('ctx_precog_new');
        expect(form.contextToken.value).toBe('ctx_precog_new');

        const previewPromise = form.validateFields(['email']);
        await vi.advanceTimersByTimeAsync(150);
        const previewOk = await previewPromise;
        expect(previewOk).toBe(false);
        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(mockedState.capturedRequests).toHaveLength(3);
        unmount();
    });

    it('coalesces burst per_field live validations into one request and cleans up on scope dispose', async () => {
        mockedState.precogHandler = () => make204();
        const { form, unmount } = mountFormBuilder(
            makeSchema({
                validation: {
                    mode: 'per_field',
                    usePrecognition: true,
                    endpoint: '/_form-builder/recovery-form/validate',
                    debounceMs: 150,
                },
            }),
            { submitMode: 'json' },
        );

        form.setValue('email', 'bob@example.com');
        await vi.advanceTimersByTimeAsync(100);
        form.setValue('name', 'Bob');
        await vi.advanceTimersByTimeAsync(149);
        expect(mockedState.capturedRequests).toHaveLength(0);

        await vi.advanceTimersByTimeAsync(1);
        await flushMicrotasks();
        expect(mockedState.capturedRequests).toHaveLength(1);
        expect(mockedState.capturedRequests[0]?.headers['precognition-validate-only']).toBe(
            'email,name',
        );

        // Pending refresh request aborts and pending validation timers clear on unmount
        let refreshSignal: AbortSignal | undefined;
        const refreshDeferred = makeDeferred<Response>();
        fetchMock
            .mockResolvedValueOnce(makeJsonResponse({ message: 'Expired' }, 419))
            .mockImplementationOnce(async (_url, init) => {
                refreshSignal = init?.signal ?? undefined;
                return refreshDeferred.promise;
            });

        const pendingSubmit = form.submit();
        await flushMicrotasks();
        expect(refreshSignal?.aborted).toBe(false);

        form.setValue('email', 'charlie@example.com');
        unmount();
        expect(refreshSignal?.aborted).toBe(true);

        refreshDeferred.resolve(makeJsonResponse({ contextToken: 'ctx_after_unmount' }, 200));
        await pendingSubmit;
        await vi.advanceTimersByTimeAsync(500);
        await flushMicrotasks();

        expect(form.contextToken.value).toBe('ctx_initial');
        expect(mockedState.capturedRequests).toHaveLength(1);
    });

    it('batches heterogeneous field validationDebounceMs into one Precognition-Validate-Only request without double-debouncing', async () => {
        mockedState.precogHandler = () => make204();
        const base = makeSchema({
            validation: {
                mode: 'per_field',
                usePrecognition: true,
                endpoint: '/_form-builder/recovery-form/validate',
                debounceMs: 300,
            },
        });
        const fields = base.schema.map((node) => {
            if (node.nodeType !== 'field') {
                return node;
            }
            return {
                ...node,
                validationDebounceMs: node.path === 'email' ? 50 : 200,
            };
        });

        const { form, unmount } = mountFormBuilder({ ...base, schema: fields });

        // Fast field (50ms) followed by slow field (200ms) batches into one request.
        form.setValue('email', 'one@example.com');
        await vi.advanceTimersByTimeAsync(30);
        form.setValue('name', 'One');
        await vi.advanceTimersByTimeAsync(199);
        expect(mockedState.capturedRequests).toHaveLength(0);

        await vi.advanceTimersByTimeAsync(1);
        await flushMicrotasks();
        expect(mockedState.capturedRequests).toHaveLength(1);
        expect(mockedState.capturedRequests[0]?.headers['precognition-validate-only']).toBe(
            'email,name',
        );

        // Immediately schedule another burst (50ms); Precognition's 300ms timeout must NOT double-stack.
        form.setValue('name', 'Two');
        await vi.advanceTimersByTimeAsync(30);
        form.setValue('email', 'two@example.com');
        await vi.advanceTimersByTimeAsync(49);
        expect(mockedState.capturedRequests).toHaveLength(1);

        await vi.advanceTimersByTimeAsync(1);
        await flushMicrotasks();
        expect(mockedState.capturedRequests).toHaveLength(2);
        expect(mockedState.capturedRequests[1]?.headers['precognition-validate-only']).toBe(
            'name,email',
        );
        unmount();
    });

    it('cancels in-flight refresh and queued validation coalescer when schema.id changes', async () => {
        mockedState.precogHandler = () => make204();
        const formASchema = makeSchema({
            id: 'form-a',
            contextToken: 'ctx_form_a',
            contextRefreshEndpoint: '/_form-builder/form-a/context',
            endpoint: { url: '/submit-a', method: 'POST' },
            validation: {
                mode: 'per_field',
                usePrecognition: true,
                endpoint: '/_form-builder/form-a/validate',
                debounceMs: 150,
            },
        });
        const formBSchema = makeSchema({
            id: 'form-b',
            contextToken: 'ctx_form_b',
            contextRefreshEndpoint: '/_form-builder/form-b/context',
            endpoint: { url: '/submit-b', method: 'POST' },
            validation: {
                mode: 'per_field',
                usePrecognition: true,
                endpoint: '/_form-builder/form-b/validate',
                debounceMs: 150,
            },
        });

        const schemaRef = ref<FormSchema>(formASchema);
        let form!: FormBuilderRuntime;
        const Host = defineComponent({
            setup() {
                form = useFormBuilder(schemaRef, { submitMode: 'json' });
                return () => h('div');
            },
        });
        const wrapper = mount(Host);

        let formARefreshSignal: AbortSignal | undefined;
        const formARefreshDeferred = makeDeferred<Response>();
        fetchMock
            .mockResolvedValueOnce(makeJsonResponse({ message: 'Expired A' }, 419))
            .mockImplementationOnce(async (_url, init) => {
                formARefreshSignal = init?.signal ?? undefined;
                return formARefreshDeferred.promise;
            });

        const pendingSubmitA = form.submit();
        await flushMicrotasks();
        expect(formARefreshSignal?.aborted).toBe(false);

        // Queue a Form A validation timer right before switching schemas.
        form.setValue('email', 'stale-a@example.com');

        schemaRef.value = formBSchema;
        await nextTick();

        expect(formARefreshSignal?.aborted).toBe(true);
        expect(form.contextToken.value).toBe('ctx_form_b');

        // Form A's queued timer must not fire, and late Form A refresh must not overwrite Form B.
        formARefreshDeferred.resolve(makeJsonResponse({ contextToken: 'ctx_form_a_stale' }, 200));
        await pendingSubmitA;
        await vi.advanceTimersByTimeAsync(300);
        await flushMicrotasks();

        expect(form.contextToken.value).toBe('ctx_form_b');
        expect(mockedState.capturedRequests).toHaveLength(0);

        // Both sessionRecovery and validationCoalescer remain usable for Form B.
        fetchMock
            .mockResolvedValueOnce(makeJsonResponse({ message: 'Expired B' }, 419))
            .mockResolvedValueOnce(makeJsonResponse({ contextToken: 'ctx_form_b_new' }, 200))
            .mockResolvedValueOnce(
                makeJsonResponse({ formId: 'form-b', postSubmit: 'stay_and_rehydrate' }, 200),
            );

        await form.submit();
        expect(fetchMock.mock.calls[3]?.[0]).toBe('/_form-builder/form-b/context');
        expect(form.contextToken.value).toBe('ctx_form_b_new');

        form.setValue('email', 'fresh-b@example.com');
        await vi.advanceTimersByTimeAsync(150);
        await flushMicrotasks();
        expect(mockedState.capturedRequests).toHaveLength(1);
        expect(mockedState.capturedRequests[0]?.headers['precognition-validate-only']).toBe(
            'email',
        );
        expect(mockedState.capturedRequests[0]?.headers['x-form-context-token']).toBe(
            'ctx_form_b_new',
        );

        wrapper.unmount();
    });

    it('aborts stale validateFields(paths, signal) without overwriting newer errors/feedback or retrying after abort', async () => {
        const events: Array<{ event: string; payload: unknown }> = [];
        const { form, unmount } = mountFormBuilder(makeSchema(), {
            onEvent: (event, ...args) => {
                events.push({ event, payload: args[0] });
            },
        });

        const validateWithSignal = form.validateFields as (
            paths?: string[],
            signal?: AbortSignal,
        ) => Promise<boolean>;

        // 1. Pre-aborted signal short-circuits without dispatching XHR.
        const preAborted = new AbortController();
        preAborted.abort();
        expect(await validateWithSignal(['email'], preAborted.signal)).toBe(false);
        expect(mockedState.capturedRequests).toHaveLength(0);

        // 2. Late stale 422 response from an aborted request must not overwrite newer feedback/errors.
        const staleDeferred = makeDeferred<MockXhrResponse>();
        const freshDeferred = makeDeferred<MockXhrResponse>();
        let callIndex = 0;
        mockedState.precogAsyncHandler = () => {
            callIndex += 1;
            return callIndex === 1 ? staleDeferred.promise : freshDeferred.promise;
        };

        const c1 = new AbortController();
        const p1 = validateWithSignal(['email'], c1.signal);
        await flushMicrotasks();
        expect(mockedState.capturedRequests).toHaveLength(1);
        c1.abort();
        expect(await p1).toBe(false);

        const c2 = new AbortController();
        const p2 = validateWithSignal(['email'], c2.signal);
        await flushMicrotasks();
        expect(mockedState.capturedRequests).toHaveLength(2);
        const encodedPositive = btoa(
            JSON.stringify({
                positive: { email: 'Looks great!' },
            }),
        );
        freshDeferred.resolve({
            status: 204,
            statusText: 'No Content',
            headers: {
                precognition: 'true',
                'precognition-success': 'true',
                'x-form-precognition-feedback': encodedPositive,
            },
            body: '',
        });
        expect(await p2).toBe(true);
        expect(form.getErrors('email')).toEqual([]);
        expect(form.getPositiveFeedback('email')).toBe('Looks great!');

        staleDeferred.resolve({
            status: 422,
            statusText: 'Unprocessable Entity',
            headers: {
                precognition: 'true',
                'content-type': 'application/json',
            },
            body: JSON.stringify({
                errors: { email: ['Stale email error'] },
                warnings: { email: ['Stale warning'] },
            }),
        });
        await flushMicrotasks();
        expect(form.getErrors('email')).toEqual([]);
        expect(form.getWarnings('email')).toEqual([]);
        expect(form.getPositiveFeedback('email')).toBe('Looks great!');

        // 3. Aborting while sessionRecovery.recover() is in flight stops retry and suppresses submit-error.
        mockedState.precogAsyncHandler = null;
        mockedState.precogHandler = () =>
            makeJsonXhrError(403, {
                code: 'invalid_context_token',
                error: 'invalid_context_token',
                message: 'Expired token.',
            });
        const refreshDeferred = makeDeferred<Response>();
        fetchMock.mockReturnValueOnce(refreshDeferred.promise);

        const c3 = new AbortController();
        const p3 = validateWithSignal(['email'], c3.signal);
        await flushMicrotasks();
        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(mockedState.capturedRequests).toHaveLength(3);

        c3.abort();
        expect(await p3).toBe(false);

        refreshDeferred.resolve(makeJsonResponse({ contextToken: 'ctx_late' }, 200));
        await flushMicrotasks();
        expect(mockedState.capturedRequests).toHaveLength(3);
        expect(events.some((e) => e.event === 'submit-error')).toBe(false);

        unmount();
    });
});
