import { router } from '@inertiajs/vue3';
import { mount, type VueWrapper } from '@vue/test-utils';
import { defineComponent, h, nextTick } from 'vue';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { AutosaveStatus, type AutosaveStatusState } from '../../../resources/js/index';
import { collectFormulaDependencies, parseFormula } from '@/engine/evaluateFormula';
import type {
    ActionSchema,
    ComputedVariableSchema,
    ContainerSchema,
    FieldFormulaConfig,
    FieldSchema,
    FormBuilderRuntime,
    FormSchema,
    RepeaterRowScope,
} from '@/types';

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
            this.dispatch('load');
            this.dispatch('loadend');
        });
    }

    private dispatch(type: string): void {
        const bucket = this.listeners.get(type);
        if (!bucket) return;
        for (const fn of bucket) {
            fn();
        }
    }
}

import { useFormBuilder, type UseFormBuilderOptions } from '@/composables/useFormBuilder';

function mountFormBuilder(schema: FormSchema, options: UseFormBuilderOptions = {}): {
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

function makeContainer(overrides: Partial<ContainerSchema> = {}): ContainerSchema {
    return {
        nodeType: 'container',
        component: 'group',
        name: 'group',
        path: 'group',
        label: 'Group',
        description: null,
        icon: null,
        columnSpan: { default: 12 },
        columnStart: null,
        disabled: false,
        readonly: false,
        conditions: {
            visible: null,
            disabled: null,
            readonly: null,
        },
        props: {},
        children: [],
        ...overrides,
    };
}

function makeSchema(overrides: Partial<FormSchema> = {}): FormSchema {
    return {
        id: 'profile-form',
        version: 1,
        contextToken: 'ctx_initial',
        errorBag: 'profile-form',
        mode: 'single_page',
        endpoint: { url: '/profile', method: 'POST' },
        ui: {
            theme: 'default',
            density: 'comfortable',
            columns: 12,
            gap: 4,
            labelPosition: 'top',
            showProgress: true,
            dirtyGuard: true,
            clearWhenHidden: 'on_submit',
            timezone: 'UTC',
            wizardNavigation: 'linear',
            errorDisplay: { strategy: 'all', placement: 'inline' },
            modal: { size: 'lg', side: 'right', hideTitle: false },
        },
        validation: {
            mode: 'on_submit',
            usePrecognition: true,
            endpoint: '/_form-builder/profile-form/validate',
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
            email: 'alice@example.com',
            name: 'Alice',
            show_vat: false,
            vat_number: 'GB123',
        },
        readOnlyValues: {},
        deprecatedFields: {},
        schema: [
            makeField({ name: 'email', path: 'email', label: 'Email' }),
            makeField({ name: 'name', path: 'name', label: 'Name' }),
            makeField({ name: 'show_vat', path: 'show_vat', component: 'toggle', label: 'Show VAT' }),
            makeField({
                name: 'vat_number',
                path: 'vat_number',
                label: 'VAT Number',
                clearWhenHidden: 'on_submit',
                conditions: {
                    visible: { op: 'is_true', field: 'show_vat' },
                    disabled: null,
                    readonly: null,
                    required: null,
                    fetch: null,
                },
            }),
        ],
        actions: {
            position: 'footer',
            align: 'end',
            items: [],
        },
        ...overrides,
    };
}

function makeAction(overrides: Partial<ActionSchema> = {}): ActionSchema {
    return {
        type: 'submit',
        name: 'submit',
        label: 'Save',
        loadingLabel: 'Saving...',
        variant: 'primary',
        icon: null,
        disabled: false,
        conditions: { visible: null, disabled: null },
        confirm: null,
        url: null,
        postSubmit: 'redirect',
        preserveFields: [],
        reloadOnly: [],
        ...overrides,
    };
}

type InertiaPostOptions = NonNullable<Parameters<typeof router.post>[2]>;
type InertiaPage = Parameters<NonNullable<InertiaPostOptions['onSuccess']>>[0];
type InertiaActiveVisit = Parameters<NonNullable<InertiaPostOptions['onFinish']>>[0];

function makeInertiaPage(overrides: Partial<InertiaPage> = {}): InertiaPage {
    const page: Partial<InertiaPage> = {
        component: 'Test',
        url: '/profile',
        version: null,
        clearHistory: false,
        encryptHistory: false,
        props: { errors: {} },
        flash: {},
        rememberedState: {},
        ...overrides,
    };
    return page as InertiaPage;
}

function makeInertiaVisit(overrides: Partial<InertiaActiveVisit> = {}): InertiaActiveVisit {
    const noop = (): void => {};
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
        url: new URL('http://localhost/profile'),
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
        ...overrides,
    };
    return visit as InertiaActiveVisit;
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

function make422(errors: Record<string, string[]>): MockXhrResponse {
    return {
        status: 422,
        statusText: 'Unprocessable Content',
        headers: {
            precognition: 'true',
            'content-type': 'application/json',
        },
        body: JSON.stringify({ message: 'Validation failed.', errors }),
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

describe('useFormBuilder (Gate 1b FE Precognition + ErrorBag + Post-Submit)', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        mockedState.precogHandler = null;
        mockedState.capturedRequests = [];
        mockedState.currentPage = { props: {}, flash: undefined };
        vi.stubGlobal('XMLHttpRequest', FakeXMLHttpRequest);
    });

    afterEach(() => {
        vi.useRealTimers();
        vi.unstubAllGlobals();
        vi.restoreAllMocks();
    });

    it('sends Precognition, Precognition-Validate-Only, X-Form-Context-Token, and X-Inertia-Error-Bag headers on validateFields()', async () => {
        mockedState.precogHandler = () => make204();

        const { form, unmount } = mountFormBuilder(makeSchema());

        const ok = await form.validateFields(['email', 'name']);
        expect(ok).toBe(true);

        expect(mockedState.capturedRequests).toHaveLength(1);
        const req = mockedState.capturedRequests[0]!;
        expect(req.method).toBe('post');
        expect(req.url).toBe('/_form-builder/profile-form/validate');
        expect(req.headers['precognition']).toBe('true');
        expect(req.headers['precognition-validate-only']).toBe('email,name');
        expect(req.headers['x-form-context-token']).toBe('ctx_initial');
        expect(req.headers['x-inertia-error-bag']).toBe('profile-form');
        expect(req.data).toEqual({
            email: 'alice@example.com',
            name: 'Alice',
            show_vat: false,
            vat_number: null,
            contextToken: 'ctx_initial',
        });
        unmount();
    });

    it('exports AutosaveStatus component and AutosaveStatusState type without TS2749 collision', () => {
        const state: AutosaveStatusState = 'idle';
        expect(AutosaveStatus).toBeDefined();
        expect(state).toBe('idle');
    });

    it('recovers from malformed array initialValues and sends typed values + contextToken on validateFields()', async () => {
        mockedState.precogHandler = () => make204();

        const { form, unmount } = mountFormBuilder(
            makeSchema({
                initialValues: [] as unknown as Record<string, unknown>,
            }),
        );

        form.setValue('email', 'alice@example.com');
        expect(form.getValue('email')).toBe('alice@example.com');

        const ok = await form.validateFields(['email']);
        expect(ok).toBe(true);
        expect(mockedState.capturedRequests).toHaveLength(1);
        expect(mockedState.capturedRequests[0]?.data).toMatchObject({
            email: 'alice@example.com',
            contextToken: 'ctx_initial',
        });
        unmount();
    });

    it('bypasses dirty guard for non-GET submits while submitting and resets submitting cleanly when canceled', async () => {
        let beforeListener: ((event: { detail?: { visit?: { method?: string } } }) => boolean | void) | null =
            null;
        vi.spyOn(router, 'on').mockImplementation((event, callback) => {
            if (event === 'before') {
                beforeListener = callback as (event: {
                    detail?: { visit?: { method?: string } };
                }) => boolean | void;
            }
            return vi.fn();
        });
        const previousConfirm = Object.getOwnPropertyDescriptor(window, 'confirm');
        const confirmSpy = vi.fn<(message?: string) => boolean>(() => false);
        Object.defineProperty(window, 'confirm', {
            writable: true,
            configurable: true,
            value: confirmSpy,
        });

        try {
            let capturedOpts: {
                onCancel?: () => void;
                onFinish?: () => void;
                onSuccess?: (page: unknown) => void;
            } | null = null;
            const postSpy = vi.spyOn(router, 'post').mockImplementation((_url, _data, opts) => {
                capturedOpts = opts as typeof capturedOpts;
            });

            const { form, unmount } = mountFormBuilder(makeSchema());
            form.setValue('name', 'Dirty Alice');
            expect(form.isDirty.value).toBe(true);
            expect(beforeListener).not.toBeNull();

            // Normal GET navigation while dirty and not submitting is still guarded
            expect(beforeListener!({ detail: { visit: { method: 'get' } } })).toBe(false);
            expect(confirmSpy).toHaveBeenCalledTimes(1);
            confirmSpy.mockClear();

            // Start in-flight POST submit; non-GET visit must bypass dirty guard
            const firstSubmit = form.submit();
            expect(form.submitting.value).toBe(true);
            expect(beforeListener!({ detail: { visit: { method: 'post' } } })).toBeUndefined();
            expect(confirmSpy).not.toHaveBeenCalled();

            // Simulate canceled/aborted submit without onFinish — submitting must reset cleanly
            capturedOpts!.onCancel?.();
            await firstSubmit;
            expect(form.submitting.value).toBe(false);

            // Subsequent submit must not be wedged
            postSpy.mockImplementationOnce((_url, _data, opts) => {
                opts?.onSuccess?.(makeInertiaPage());
                opts?.onFinish?.(makeInertiaVisit());
            });
            await form.submit();
            expect(postSpy).toHaveBeenCalledTimes(2);
            expect(form.submitting.value).toBe(false);
            unmount();
        } finally {
            if (previousConfirm) {
                Object.defineProperty(window, 'confirm', previousConfirm);
            } else {
                Reflect.deleteProperty(window, 'confirm');
            }
        }
    });

    it('preserves all error messages via withAllErrors() and validates unchanged fields', async () => {
        mockedState.precogHandler = () =>
            make422({
                email: ['Email is invalid.', 'Email domain is blocked.'],
            });

        const { form, unmount } = mountFormBuilder(makeSchema());

        // Do NOT modify email — unchanged field must still trigger Precognition request
        const ok = await form.validateFields(['email']);
        expect(ok).toBe(false);
        expect(mockedState.capturedRequests).toHaveLength(1);
        expect(form.getErrors('email')).toEqual([
            'Email is invalid.',
            'Email domain is blocked.',
        ]);

        // Re-validating the unchanged field again still sends a request
        mockedState.precogHandler = () => make204();
        const secondPromise = form.validateFields(['email']);
        await vi.advanceTimersByTimeAsync(10);
        const okSecond = await secondPromise;
        expect(okSecond).toBe(true);
        expect(mockedState.capturedRequests).toHaveLength(2);
        expect(form.getErrors('email')).toEqual([]);
        unmount();
    });

    it('preserves sibling errors when calling setSingleError()', () => {
        const { form, unmount } = mountFormBuilder(makeSchema());

        form.setErrors({
            email: ['Email is taken.'],
            name: ['Name is too short.'],
        });
        form.setSingleError('vat_number', 'Invalid VAT');

        expect(form.getErrors('email')).toEqual(['Email is taken.']);
        expect(form.getErrors('name')).toEqual(['Name is too short.']);
        expect(form.getErrors('vat_number')).toEqual(['Invalid VAT']);

        // Clearing one field error does not wipe siblings
        form.setSingleError('name', []);
        expect(form.getErrors('email')).toEqual(['Email is taken.']);
        expect(form.getErrors('name')).toEqual([]);
        expect(form.getErrors('vat_number')).toEqual(['Invalid VAT']);
        unmount();
    });

    it('isolates error bags and Precognition headers between two concurrent forms on one page', async () => {
        mockedState.precogHandler = (req) => {
            const bag = req.headers['x-inertia-error-bag'];
            if (bag === 'form-alpha') {
                return make422({ email: ['Alpha email error'] });
            }
            return make422({ email: ['Beta email error'] });
        };

        const postSpy = vi.spyOn(router, 'post').mockImplementation((_url, _data, opts) => {
            if (opts?.errorBag === 'form-alpha') {
                opts.onError?.({ email: 'Alpha submit error' });
            } else {
                opts?.onError?.({ email: 'Beta submit error' });
            }
            opts?.onFinish?.(makeInertiaVisit());
        });

        const { form: alpha, unmount: unmountAlpha } = mountFormBuilder(
            makeSchema({
                id: 'form-alpha',
                errorBag: 'form-alpha',
                contextToken: 'tok_alpha',
                validation: {
                    mode: 'on_blur',
                    usePrecognition: true,
                    endpoint: '/_form-builder/form-alpha/validate',
                    debounceMs: 0,
                },
            }),
        );
        const { form: beta, unmount: unmountBeta } = mountFormBuilder(
            makeSchema({
                id: 'form-beta',
                errorBag: 'form-beta',
                contextToken: 'tok_beta',
                validation: {
                    mode: 'on_blur',
                    usePrecognition: true,
                    endpoint: '/_form-builder/form-beta/validate',
                    debounceMs: 0,
                },
            }),
        );

        await Promise.all([alpha.validateFields(['email']), beta.validateFields(['email'])]);

        expect(alpha.getErrors('email')).toEqual(['Alpha email error']);
        expect(beta.getErrors('email')).toEqual(['Beta email error']);

        await Promise.all([alpha.submit(), beta.submit()]);
        expect(postSpy).toHaveBeenCalledTimes(2);
        expect(postSpy.mock.calls[0]?.[2]?.errorBag).toBe('form-alpha');
        expect(postSpy.mock.calls[1]?.[2]?.errorBag).toBe('form-beta');
        expect(alpha.getErrors('email')).toEqual(['Alpha submit error']);
        expect(beta.getErrors('email')).toEqual(['Beta submit error']);
        unmountAlpha();
        unmountBeta();
    });

    it('handles cross-bag onError({}) quirk without recording a false validation failure', async () => {
        const events: string[] = [];
        mockedState.currentPage = {
            props: {
                flash: {
                    formBuilder: {
                        formId: 'profile-form',
                        postSubmit: 'stay_and_rehydrate',
                        contextToken: 'ctx_rotated_on_quirk',
                        initialValues: { email: 'fresh@example.com', name: 'Fresh' },
                    },
                },
            },
        };

        vi.spyOn(router, 'post').mockImplementation((_url, _data, opts) => {
            opts?.onError?.({});
            opts?.onFinish?.(makeInertiaVisit());
        });

        const { form, unmount } = mountFormBuilder(makeSchema(), {
            onEvent: (event, ..._args) => {
                events.push(event);
            },
        });

        await form.submit();

        expect(events).not.toContain('validation-failed');
        expect(events).not.toContain('submit-error');
        expect(events).toContain('submit-success');
        expect(form.contextToken.value).toBe('ctx_rotated_on_quirk');
        expect(form.getValue('email')).toBe('fresh@example.com');
        unmount();
    });

    it('clears stale localErrors on cross-bag onError({}) when no flash payload is present', async () => {
        const events: string[] = [];
        mockedState.currentPage = { props: {}, flash: undefined };

        const postSpy = vi
            .spyOn(router, 'post')
            .mockImplementationOnce((_url, _data, opts) => {
                opts?.onError?.({ email: 'Stale submit error' });
                opts?.onFinish?.(makeInertiaVisit());
            })
            .mockImplementationOnce((_url, _data, opts) => {
                opts?.onError?.({});
                opts?.onFinish?.(makeInertiaVisit());
            });

        const { form, unmount } = mountFormBuilder(makeSchema(), {
            onEvent: (event, ..._args) => {
                events.push(event);
            },
        });

        await form.submit();
        expect(form.getErrors('email')).toEqual(['Stale submit error']);
        events.length = 0;

        await form.submit();

        expect(postSpy).toHaveBeenCalledTimes(2);
        expect(form.getErrors('email')).toEqual([]);
        expect(form.hasErrors.value).toBe(false);
        expect(events).not.toContain('validation-failed');
        expect(events).not.toContain('submit-error');
        expect(events).not.toContain('submit-success');
        unmount();
    });

    it('rotates contextToken from both page.props.flash.formBuilder and top-level page.flash.formBuilder', async () => {
        // Case 1: page.props.flash.formBuilder
        const postSpy = vi.spyOn(router, 'post').mockImplementationOnce((_url, _data, opts) => {
            opts?.onSuccess?.(
                makeInertiaPage({
                    props: {
                        errors: {},
                        flash: {
                            formBuilder: {
                                formId: 'profile-form',
                                postSubmit: 'stay_and_rehydrate',
                                contextToken: 'ctx_from_props_flash',
                                initialValues: { email: 'updated@example.com', name: 'Alice 2' },
                            },
                        },
                    },
                }),
            );
            opts?.onFinish?.(makeInertiaVisit());
        });

        const { form, unmount } = mountFormBuilder(makeSchema());
        await form.submit(makeAction({ postSubmit: 'stay_and_rehydrate' }));
        expect(form.contextToken.value).toBe('ctx_from_props_flash');
        expect(form.getValue('email')).toBe('updated@example.com');
        expect(form.isDirty.value).toBe(false);

        // Case 2: top-level page.flash.formBuilder
        postSpy.mockImplementationOnce((_url, _data, opts) => {
            opts?.onSuccess?.(
                makeInertiaPage({
                    flash: {
                        formBuilder: {
                            formId: 'profile-form',
                            postSubmit: 'reset_and_stay',
                            contextToken: 'ctx_from_top_flash',
                        },
                    },
                }),
            );
            opts?.onFinish?.(makeInertiaVisit());
        });

        form.setValue('email', 'kept@example.com');
        form.setValue('name', 'Cleared');
        await form.submit(
            makeAction({
                postSubmit: 'reset_and_stay',
                preserveFields: ['email'],
            }),
        );
        expect(form.contextToken.value).toBe('ctx_from_top_flash');
        expect(form.getValue('email')).toBe('kept@example.com');
        expect(form.getValue('name')).toBe('Alice 2');
        unmount();
    });

    it('executes all 4 post-submit behaviors and strips hidden values via clearWhenHidden on submit', async () => {
        const emitted: Array<{ postSubmit: string }> = [];
        const onCloseModal = vi.fn();
        const reloadSpy = vi.spyOn(router, 'reload').mockImplementation(() => {});
        const capturedPayloads: Array<Record<string, unknown>> = [];

        vi.spyOn(router, 'post').mockImplementation((_url, data, opts) => {
            capturedPayloads.push(data as Record<string, unknown>);
            opts?.onSuccess?.(makeInertiaPage());
            opts?.onFinish?.(makeInertiaVisit());
        });

        const { form, unmount } = mountFormBuilder(makeSchema(), {
            onCloseModal,
            onEvent: (event, ...args) => {
                if (event === 'submit-success') {
                    emitted.push(args[0] as { postSubmit: string });
                }
            },
        });

        // 1. redirect (and verifies clearWhenHidden(on_submit) strips vat_number in payload but keeps in-memory value)
        await form.submit(makeAction({ postSubmit: 'redirect' }));
        expect(capturedPayloads[0]?.vat_number).toBeNull();
        expect(capturedPayloads[0]?.contextToken).toBe('ctx_initial');
        expect(form.getValue('vat_number')).toBe('GB123');

        // 2. stay_and_rehydrate (without flash keeps current values as new baseline)
        form.setValue('name', 'Updated Name');
        expect(form.isDirty.value).toBe(true);
        await form.submit(makeAction({ postSubmit: 'stay_and_rehydrate' }));
        expect(form.isDirty.value).toBe(false);
        expect(form.getValue('name')).toBe('Updated Name');

        // 3. reset_and_stay (with preserveFields)
        form.setValue('email', 'keep@example.com');
        form.setValue('name', 'Temporary Name');
        await form.submit(
            makeAction({
                postSubmit: 'reset_and_stay',
                preserveFields: ['email'],
            }),
        );
        expect(form.getValue('email')).toBe('keep@example.com');
        expect(form.getValue('name')).toBe('Updated Name');

        // 4. close_and_refresh_parent
        await form.submit(
            makeAction({
                postSubmit: 'close_and_refresh_parent',
                reloadOnly: ['projects', 'stats'],
            }),
        );
        expect(onCloseModal).toHaveBeenCalledTimes(1);
        expect(reloadSpy).toHaveBeenCalledWith({ only: ['projects', 'stats'] });

        expect(emitted.map((e) => e.postSubmit)).toEqual([
            'redirect',
            'stay_and_rehydrate',
            'reset_and_stay',
            'close_and_refresh_parent',
        ]);
        unmount();
    });

    it('supports blur_then_live: validates on first blur, then switches to debounced live validation only while invalid', async () => {
        mockedState.precogHandler = () => make422({ email: ['Must be a valid email.'] });

        const { form, unmount } = mountFormBuilder(
            makeSchema({
                validation: {
                    mode: 'blur_then_live',
                    usePrecognition: true,
                    endpoint: '/_form-builder/profile-form/validate',
                    debounceMs: 200,
                },
            }),
        );

        // Before first blur, typing triggers zero Precognition requests
        form.setValue('email', 'bad');
        await vi.advanceTimersByTimeAsync(500);
        expect(mockedState.capturedRequests).toHaveLength(0);

        // First blur triggers validation and sets error
        form.handleFieldBlur('email');
        await flushMicrotasks();
        expect(mockedState.capturedRequests).toHaveLength(1);
        expect(form.getErrors('email')).toEqual(['Must be a valid email.']);

        // Now that it is invalid, typing triggers debounced live validation
        mockedState.precogHandler = () => make204();
        form.setValue('email', 'alice@good.com');
        await vi.advanceTimersByTimeAsync(199);
        expect(mockedState.capturedRequests).toHaveLength(1);
        await vi.advanceTimersByTimeAsync(1);
        await flushMicrotasks();
        expect(mockedState.capturedRequests).toHaveLength(2);
        expect(form.getErrors('email')).toEqual([]);

        // Once valid again, typing stops live-validating until blurred again
        form.setValue('email', 'alice2@good.com');
        await vi.advanceTimersByTimeAsync(500);
        expect(mockedState.capturedRequests).toHaveLength(2);
        unmount();
    });

    it('excludes prefixed Group password fields inside single and nested Repeaters from local_storage autosave', async () => {
        window.localStorage.clear();
        try {
            const schema = makeSchema({
                id: 'prefixed-autosave-form',
                autosave: {
                    enabled: true,
                    driver: 'local_storage',
                    debounceMs: 0,
                    endpoint: null,
                    ttlHours: 24,
                    pendingRestore: null,
                },
                initialValues: {
                    credentials: [
                        {
                            auth: {
                                username: 'svc-account',
                                token: 'top-secret-token',
                            },
                        },
                    ],
                    outer: [
                        {
                            meta: {
                                credentials: [
                                    {
                                        auth: {
                                            label: 'Primary Key',
                                            secret: 'nested-secret-value',
                                        },
                                    },
                                ],
                            },
                        },
                    ],
                },
                schema: [
                    {
                        nodeType: 'container',
                        component: 'repeater',
                        name: 'credentials',
                        path: 'credentials',
                        label: 'Credentials',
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
                                nodeType: 'container',
                                component: 'group',
                                name: 'auth_group',
                                path: 'auth',
                                label: 'Auth',
                                description: null,
                                icon: null,
                                columnSpan: { default: 12 },
                                columnStart: null,
                                disabled: false,
                                readonly: false,
                                conditions: { visible: null, disabled: null, readonly: null },
                                props: {},
                                children: [
                                    makeField({
                                        name: 'username',
                                        path: 'auth.username',
                                        label: 'Username',
                                    }),
                                    makeField({
                                        component: 'password',
                                        name: 'token',
                                        path: 'auth.token',
                                        label: 'Token',
                                        excludeFromAutosave: true,
                                    }),
                                ],
                            },
                        ],
                    },
                    {
                        nodeType: 'container',
                        component: 'repeater',
                        name: 'outer',
                        path: 'outer',
                        label: 'Outer',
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
                                nodeType: 'container',
                                component: 'group',
                                name: 'meta_group',
                                path: 'meta',
                                label: 'Meta',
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
                                        nodeType: 'container',
                                        component: 'repeater',
                                        name: 'credentials',
                                        path: 'meta.credentials',
                                        label: 'Nested Credentials',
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
                                                nodeType: 'container',
                                                component: 'group',
                                                name: 'nested_auth_group',
                                                path: 'auth',
                                                label: 'Nested Auth',
                                                description: null,
                                                icon: null,
                                                columnSpan: { default: 12 },
                                                columnStart: null,
                                                disabled: false,
                                                readonly: false,
                                                conditions: {
                                                    visible: null,
                                                    disabled: null,
                                                    readonly: null,
                                                },
                                                props: {},
                                                children: [
                                                    makeField({
                                                        name: 'label',
                                                        path: 'auth.label',
                                                        label: 'Label',
                                                    }),
                                                    makeField({
                                                        component: 'password',
                                                        name: 'secret',
                                                        path: 'auth.secret',
                                                        label: 'Secret',
                                                        excludeFromAutosave: true,
                                                    }),
                                                ],
                                            },
                                        ],
                                    },
                                ],
                            },
                        ],
                    },
                ],
            });

            const { form, unmount } = mountFormBuilder(schema);
            await form.autosave.saveNow();

            const raw = window.localStorage.getItem('fb:autosave:prefixed-autosave-form');
            expect(raw).not.toBeNull();
            expect(raw).not.toContain('top-secret-token');
            expect(raw).not.toContain('nested-secret-value');

            const stored = JSON.parse(raw!) as { values: Record<string, unknown> };
            expect(stored.values).toEqual({
                credentials: [{ auth: { username: 'svc-account' } }],
                outer: [{ meta: { credentials: [{ auth: { label: 'Primary Key' } }] } }],
            });

            // In-memory values remain untouched
            expect(form.getValue('credentials.0.auth.token')).toBe('top-secret-token');
            expect(form.getValue('outer.0.meta.credentials.0.auth.secret')).toBe(
                'nested-secret-value',
            );
            unmount();
        } finally {
            window.localStorage.clear();
        }
    });

    it('cascades reverse-declared 3-group prefixed on_hidden conditions immediately when a.mode changes', () => {
        const schema = makeSchema({
            id: 'cascade-live-form',
            initialValues: {
                a: { mode: 'business' },
                b: { tier: 'enterprise' },
                c: { vat: 'GB123', country: 'GB' },
            },
            schema: [
                makeContainer({
                    component: 'group',
                    name: 'group_c',
                    path: 'c',
                    children: [
                        makeField({
                            name: 'vat',
                            path: 'c.vat',
                            clearWhenHidden: 'on_hidden',
                            conditions: {
                                visible: { op: 'equals', field: 'b.tier', value: 'enterprise' },
                                disabled: null,
                                readonly: null,
                                required: null,
                                fetch: null,
                            },
                        }),
                        makeField({
                            name: 'country',
                            path: 'c.country',
                            clearWhenHidden: 'on_hidden',
                        }),
                    ],
                }),
                makeContainer({
                    component: 'group',
                    name: 'group_b',
                    path: 'b',
                    conditions: {
                        visible: { op: 'equals', field: 'a.mode', value: 'business' },
                        disabled: null,
                        readonly: null,
                    },
                    children: [
                        makeField({
                            name: 'tier',
                            path: 'b.tier',
                            clearWhenHidden: 'on_hidden',
                        }),
                    ],
                }),
                makeContainer({
                    component: 'group',
                    name: 'group_a',
                    path: 'a',
                    children: [
                        makeField({
                            name: 'mode',
                            path: 'a.mode',
                        }),
                    ],
                }),
            ],
        });

        const { form, unmount } = mountFormBuilder(schema);

        expect(form.getValue('b.tier')).toBe('enterprise');
        expect(form.getValue('c.vat')).toBe('GB123');
        expect(form.getValue('c.country')).toBe('GB');

        form.setValue('a.mode', 'personal');

        expect(form.getValue('a.mode')).toBe('personal');
        expect(form.getValue('b.tier')).toBeNull();
        expect(form.getValue('c.vat')).toBeNull();
        expect(form.getValue('c.country')).toBe('GB');
        unmount();
    });

    it('cascades sibling prefixed groups and parent frame conditions inside a repeater row via runLiveClearHidden()', () => {
        const schema = makeSchema({
            id: 'repeater-cascade-live-form',
            initialValues: {
                group_a: { flag: 'enabled' },
                items: [
                    {
                        group_a: { toggle: true },
                        group_b: { note: 'row-0-note', keep: 'row-0-keep' },
                    },
                    {
                        group_a: { toggle: true },
                        group_b: { note: 'row-1-note', keep: 'row-1-keep' },
                    },
                ],
            },
            schema: [
                makeContainer({
                    component: 'repeater',
                    name: 'items',
                    path: 'items',
                    children: [
                        makeContainer({
                            component: 'group',
                            name: 'row_b',
                            path: 'group_b',
                            children: [
                                makeField({
                                    name: 'note',
                                    path: 'group_b.note',
                                    clearWhenHidden: 'on_hidden',
                                    conditions: {
                                        visible: { op: 'is_true', field: '$.group_a.toggle' },
                                        disabled: null,
                                        readonly: null,
                                        required: null,
                                        fetch: null,
                                    },
                                }),
                                makeField({
                                    name: 'keep',
                                    path: 'group_b.keep',
                                    clearWhenHidden: 'on_hidden',
                                }),
                            ],
                        }),
                        makeContainer({
                            component: 'group',
                            name: 'row_a',
                            path: 'group_a',
                            conditions: {
                                visible: {
                                    op: 'equals',
                                    field: '../group_a.flag',
                                    value: 'enabled',
                                },
                                disabled: null,
                                readonly: null,
                            },
                            children: [
                                makeField({
                                    component: 'toggle',
                                    name: 'toggle',
                                    path: 'group_a.toggle',
                                    clearWhenHidden: 'on_hidden',
                                }),
                            ],
                        }),
                    ],
                }),
                makeContainer({
                    component: 'group',
                    name: 'outer_a',
                    path: 'group_a',
                    children: [
                        makeField({
                            name: 'flag',
                            path: 'group_a.flag',
                        }),
                    ],
                }),
            ],
        });

        const { form, unmount } = mountFormBuilder(schema);

        // Toggling one row clears only that row's sibling prefixed group field
        form.setValue('items.0.group_a.toggle', false);

        expect(form.getValue('items.0.group_b.note')).toBeNull();
        expect(form.getValue('items.0.group_b.keep')).toBe('row-0-keep');
        expect(form.getValue('items.1.group_a.toggle')).toBe(true);
        expect(form.getValue('items.1.group_b.note')).toBe('row-1-note');
        expect(form.getValue('items.1.group_b.keep')).toBe('row-1-keep');

        // Disabling the parent flag hides row_a and cascades to clear $.group_b.note in row 1
        form.setValue('group_a.flag', 'disabled');

        expect(form.getValue('items.1.group_a.toggle')).toBeNull();
        expect(form.getValue('items.1.group_b.note')).toBeNull();
        expect(form.getValue('items.1.group_b.keep')).toBe('row-1-keep');
        unmount();
    });

    it('strips password and excludeFromDrafts fields (including prefixed Groups inside Repeaters) on saveDraft() without mutating values', async () => {
        const returnedDraft = {
            id: 'draft_1',
            label: 'My Draft',
            version: 1,
            lastActiveStep: null,
            updatedAt: '2026-12-21T00:00:00Z',
            values: { email: 'alice@example.com' },
        };
        const fetchMock = vi.fn<typeof fetch>().mockResolvedValue(
            new Response(JSON.stringify({ draft: returnedDraft }), {
                status: 201,
                headers: { 'content-type': 'application/json' },
            }),
        );
        vi.stubGlobal('fetch', fetchMock);

        const schema = makeSchema({
            id: 'draft-strip-form',
            drafts: {
                enabled: true,
                activeDraftId: null,
                endpoint: '/drafts',
                availableDrafts: [],
            },
            initialValues: {
                email: 'alice@example.com',
                current_password: 'top-secret-password',
                tax_id: 'secret-tax-id',
                credentials: [
                    {
                        auth: {
                            username: 'svc-account',
                            token: 'repeater-password-secret',
                            api_key: 'repeater-excluded-key',
                        },
                    },
                ],
                outer: [
                    {
                        meta: {
                            credentials: [
                                {
                                    auth: {
                                        label: 'Primary Key',
                                        secret: 'nested-password-secret',
                                        pin: 'nested-excluded-pin',
                                    },
                                },
                            ],
                        },
                    },
                ],
            },
            schema: [
                makeField({ name: 'email', path: 'email', label: 'Email' }),
                makeField({
                    component: 'password',
                    name: 'current_password',
                    path: 'current_password',
                    label: 'Current Password',
                }),
                makeField({
                    name: 'tax_id',
                    path: 'tax_id',
                    label: 'Tax ID',
                    excludeFromDrafts: true,
                }),
                makeContainer({
                    component: 'repeater',
                    name: 'credentials',
                    path: 'credentials',
                    label: 'Credentials',
                    children: [
                        makeContainer({
                            component: 'group',
                            name: 'auth_group',
                            path: 'auth',
                            label: 'Auth',
                            children: [
                                makeField({
                                    name: 'username',
                                    path: 'auth.username',
                                    label: 'Username',
                                }),
                                makeField({
                                    component: 'password',
                                    name: 'token',
                                    path: 'auth.token',
                                    label: 'Token',
                                }),
                                makeField({
                                    name: 'api_key',
                                    path: 'auth.api_key',
                                    label: 'API Key',
                                    excludeFromDrafts: true,
                                }),
                            ],
                        }),
                    ],
                }),
                makeContainer({
                    component: 'repeater',
                    name: 'outer',
                    path: 'outer',
                    label: 'Outer',
                    children: [
                        makeContainer({
                            component: 'group',
                            name: 'meta_group',
                            path: 'meta',
                            label: 'Meta',
                            children: [
                                makeContainer({
                                    component: 'repeater',
                                    name: 'credentials',
                                    path: 'meta.credentials',
                                    label: 'Nested Credentials',
                                    children: [
                                        makeContainer({
                                            component: 'group',
                                            name: 'nested_auth_group',
                                            path: 'auth',
                                            label: 'Nested Auth',
                                            children: [
                                                makeField({
                                                    name: 'label',
                                                    path: 'auth.label',
                                                    label: 'Label',
                                                }),
                                                makeField({
                                                    component: 'password',
                                                    name: 'secret',
                                                    path: 'auth.secret',
                                                    label: 'Secret',
                                                }),
                                                makeField({
                                                    name: 'pin',
                                                    path: 'auth.pin',
                                                    label: 'PIN',
                                                    excludeFromDrafts: true,
                                                }),
                                            ],
                                        }),
                                    ],
                                }),
                            ],
                        }),
                    ],
                }),
            ],
        });

        const { form, unmount } = mountFormBuilder(schema);
        const saved = await form.saveDraft('My Draft');

        expect(saved).toEqual(returnedDraft);
        expect(form.activeDraftId.value).toBe('draft_1');
        expect(fetchMock).toHaveBeenCalledTimes(1);

        const [url, init] = fetchMock.mock.calls[0]!;
        expect(url).toBe('/drafts');
        expect(init?.method).toBe('POST');
        const headers = new Headers(init?.headers);
        expect(headers.get('X-Form-Context-Token')).toBe('ctx_initial');
        expect(headers.get('Content-Type')).toBe('application/json');

        const rawBody = String(init?.body);
        expect(rawBody).not.toContain('top-secret-password');
        expect(rawBody).not.toContain('secret-tax-id');
        expect(rawBody).not.toContain('repeater-password-secret');
        expect(rawBody).not.toContain('repeater-excluded-key');
        expect(rawBody).not.toContain('nested-password-secret');
        expect(rawBody).not.toContain('nested-excluded-pin');

        expect(JSON.parse(rawBody)).toEqual({
            contextToken: 'ctx_initial',
            label: 'My Draft',
            lastActiveStep: null,
            values: {
                email: 'alice@example.com',
                credentials: [{ auth: { username: 'svc-account' } }],
                outer: [{ meta: { credentials: [{ auth: { label: 'Primary Key' } }] } }],
            },
        });

        // In-memory values remain untouched
        expect(form.getValue('current_password')).toBe('top-secret-password');
        expect(form.getValue('tax_id')).toBe('secret-tax-id');
        expect(form.getValue('credentials.0.auth.token')).toBe('repeater-password-secret');
        expect(form.getValue('credentials.0.auth.api_key')).toBe('repeater-excluded-key');
        expect(form.getValue('outer.0.meta.credentials.0.auth.secret')).toBe(
            'nested-password-secret',
        );
        expect(form.getValue('outer.0.meta.credentials.0.auth.pin')).toBe('nested-excluded-pin');
        unmount();
    });

    it('cancels pending debounced live validation timers when submit() starts', async () => {
        mockedState.precogHandler = () => make204();
        let capturedOpts: InertiaPostOptions | null = null;
        const postSpy = vi.spyOn(router, 'post').mockImplementation((_url, _data, opts) => {
            capturedOpts = opts ?? null;
        });

        const { form, unmount } = mountFormBuilder(
            makeSchema({
                validation: {
                    mode: 'per_field',
                    usePrecognition: true,
                    endpoint: '/_form-builder/profile-form/validate',
                    debounceMs: 200,
                },
            }),
        );

        try {
            form.setValue('email', 'pending@example.com');
            await vi.advanceTimersByTimeAsync(100);
            expect(mockedState.capturedRequests).toHaveLength(0);

            const submitPromise = form.submit();
            expect(postSpy).toHaveBeenCalledTimes(1);
            expect(form.submitting.value).toBe(true);
            expect(form.formState.value).toBe('submitting');

            // Past the original debounce window while submit is still in flight
            await vi.advanceTimersByTimeAsync(500);
            await flushMicrotasks();
            expect(mockedState.capturedRequests).toHaveLength(0);

            // Settle via onFinish without onSuccess so only submit()'s timer clear is exercised
            capturedOpts!.onFinish?.(makeInertiaVisit());
            await submitPromise;

            await vi.advanceTimersByTimeAsync(500);
            await flushMicrotasks();
            expect(mockedState.capturedRequests).toHaveLength(0);
        } finally {
            unmount();
        }
    });

    it('resets submitting and formState to idle when an external inertia:before listener prevents submit', async () => {
        const visit = makeInertiaVisit();
        const postSpy = vi.spyOn(router, 'post').mockImplementationOnce((_url, _data, opts) => {
            if (opts?.onBefore?.(visit) === false) {
                return;
            }
            const beforeEvent = new CustomEvent('inertia:before', {
                cancelable: true,
                detail: { visit },
            });
            if (!document.dispatchEvent(beforeEvent)) {
                return;
            }
            opts?.onStart?.(visit);
        });

        const externalBefore = (event: Event): void => {
            event.preventDefault();
        };
        document.addEventListener('inertia:before', externalBefore);

        const { form, unmount } = mountFormBuilder(makeSchema());
        try {
            const canceledSubmit = form.submit();
            expect(form.submitting.value).toBe(false);
            expect(form.formState.value).toBe('idle');
            await canceledSubmit;

            // Subsequent submit after removing the external listener still succeeds cleanly
            document.removeEventListener('inertia:before', externalBefore);
            postSpy.mockImplementationOnce((_url, _data, opts) => {
                opts?.onSuccess?.(makeInertiaPage());
                opts?.onFinish?.(makeInertiaVisit());
            });
            await form.submit();
            expect(postSpy).toHaveBeenCalledTimes(2);
            expect(form.submitting.value).toBe(false);
            expect(form.formState.value).toBe('idle');
        } finally {
            document.removeEventListener('inertia:before', externalBefore);
            unmount();
        }
    });
});

function makeFormula(expression: string): FieldFormulaConfig {
    const ast = parseFormula(expression);
    return {
        expression,
        ast,
        dependencies: collectFormulaDependencies(ast),
    };
}

function makeComputedVariable(name: string, expression: string): ComputedVariableSchema {
    const ast = parseFormula(expression);
    return {
        name,
        expression,
        ast,
        dependencies: collectFormulaDependencies(ast),
    };
}

function makeJsonResponse(body: unknown, status = 200): Response {
    return new Response(JSON.stringify(body), {
        status,
        headers: { 'content-type': 'application/json' },
    });
}

describe('useFormBuilder (2D.1)', () => {
    beforeEach(() => {
        mockedState.currentPage = { props: {}, flash: undefined };
    });

    afterEach(() => {
        vi.unstubAllGlobals();
        vi.restoreAllMocks();
    });

    it('cascades repeater and root formulas with topologically ordered computedVariables', () => {
        const schema = makeSchema({
            id: 'invoice-formula-form',
            initialValues: {
                items: [
                    { qty: 2, unit_price: 25, line_total: 0 },
                    { qty: 1, unit_price: 50, line_total: 0 },
                ],
                grand_total: 0,
            },
            computedVariables: [
                makeComputedVariable('subtotal', 'sum(items.*.line_total)'),
                makeComputedVariable('tax', 'round($subtotal * 0.2, 2)'),
                makeComputedVariable('total', 'round($subtotal + $tax, 2)'),
            ],
            schema: [
                makeContainer({
                    component: 'repeater',
                    name: 'items',
                    path: 'items',
                    label: 'Line Items',
                    children: [
                        makeField({ component: 'number', name: 'qty', path: 'qty', label: 'Qty' }),
                        makeField({
                            component: 'number',
                            name: 'unit_price',
                            path: 'unit_price',
                            label: 'Unit Price',
                        }),
                        makeField({
                            component: 'number',
                            name: 'line_total',
                            path: 'line_total',
                            label: 'Line Total',
                            formula: makeFormula('round($.qty * $.unit_price, 2)'),
                        }),
                    ],
                }),
                makeField({
                    component: 'number',
                    name: 'grand_total',
                    path: 'grand_total',
                    label: 'Grand Total',
                    formula: makeFormula('$total'),
                }),
            ],
        });

        const { form, unmount } = mountFormBuilder(schema);
        try {
            // Mount stabilization computes repeater rows -> computedVariables -> root formula and stays pristine.
            expect(form.getValue('items.0.line_total')).toBe(50);
            expect(form.getValue('items.1.line_total')).toBe(50);
            expect(form.computedVariables.value).toEqual({
                subtotal: 100,
                tax: 20,
                total: 120,
            });
            expect(form.getValue('grand_total')).toBe(120);
            expect(form.isDirty.value).toBe(false);

            // Editing a repeater row cascades cleanly through variables and root formula.
            form.setValue('items.0.qty', 4);
            expect(form.getValue('items.0.line_total')).toBe(100);
            expect(form.computedVariables.value).toEqual({
                subtotal: 150,
                tax: 30,
                total: 180,
            });
            expect(form.getValue('grand_total')).toBe(180);
            expect(form.isDirty.value).toBe(true);
        } finally {
            unmount();
        }
    });

    it('runs live clearHidden for fields and sections gated on $var computed variables', () => {
        const schema = makeSchema({
            id: 'var-clear-hidden-form',
            initialValues: {
                amount: 120,
                approver: 'Jane Doe',
                approval_note: 'Needs manager sign-off',
            },
            computedVariables: [makeComputedVariable('total', 'round(amount * 1, 2)')],
            schema: [
                makeField({ component: 'number', name: 'amount', path: 'amount', label: 'Amount' }),
                makeContainer({
                    component: 'section',
                    name: 'approval',
                    path: 'approval',
                    label: 'Approval',
                    conditions: {
                        visible: { op: 'gte', field: '$total', value: 100 },
                        disabled: null,
                        readonly: null,
                    },
                    children: [
                        makeField({
                            name: 'approver',
                            path: 'approver',
                            label: 'Approver',
                            clearWhenHidden: 'on_hidden',
                        }),
                    ],
                }),
                makeField({
                    name: 'approval_note',
                    path: 'approval_note',
                    label: 'Approval Note',
                    clearWhenHidden: 'on_hidden',
                    conditions: {
                        visible: { op: 'gt', field: '$total', value: 50 },
                        disabled: null,
                        readonly: null,
                        required: null,
                        fetch: null,
                    },
                }),
            ],
        });

        const { form, unmount } = mountFormBuilder(schema);
        try {
            expect(form.computedVariables.value.total).toBe(120);
            expect(form.getValue('approver')).toBe('Jane Doe');
            expect(form.getValue('approval_note')).toBe('Needs manager sign-off');

            // Drop below section threshold (100) while staying above field threshold (50).
            form.setValue('amount', 80);
            expect(form.computedVariables.value.total).toBe(80);
            expect(form.getValue('approver')).toBeNull();
            expect(form.getValue('approval_note')).toBe('Needs manager sign-off');

            // Drop below field threshold (50) as well.
            form.setValue('amount', 40);
            expect(form.computedVariables.value.total).toBe(40);
            expect(form.getValue('approval_note')).toBeNull();
        } finally {
            unmount();
        }
    });

    it('marks touchedByUser only for source=user and never for formula, default, lookup, system, or blur', () => {
        const { form, unmount } = mountFormBuilder(makeSchema());
        try {
            form.setValue('name', 'Formula Val', undefined, { source: 'formula' });
            expect(form.isTouchedByUser('name')).toBe(false);
            expect(form.isTouched('name')).toBe(false);

            form.setValue('name', 'Default Val', undefined, { source: 'default' });
            expect(form.isTouchedByUser('name')).toBe(false);

            form.setValue('name', 'Lookup Val', undefined, { source: 'lookup' });
            expect(form.isTouchedByUser('name')).toBe(false);

            form.setValue('name', 'System Val', undefined, { source: 'system' });
            expect(form.isTouchedByUser('name')).toBe(false);

            form.handleFieldBlur('name');
            expect(form.isTouched('name')).toBe(true);
            expect(form.isTouchedByUser('name')).toBe(false);

            form.setValue('name', 'User Val', undefined, { source: 'user' });
            expect(form.isTouched('name')).toBe(true);
            expect(form.isTouchedByUser('name')).toBe(true);

            // Omitted source defaults to 'user'.
            form.setValue('email', 'user@example.com');
            expect(form.isTouchedByUser('email')).toBe(true);
        } finally {
            unmount();
        }
    });

    it('evaluates defaultFrom field-map and formula configs, preserves hydrated non-empty values on mount, and updates pristine fields only', () => {
        const schema = makeSchema({
            id: 'default-from-form',
            initialValues: {
                country: 'GB',
                currency: null,
                hydrated_currency: 'CAD',
                first_name: 'Ada',
                last_name: 'Lovelace',
                display_name: '',
            },
            schema: [
                makeField({ name: 'country', path: 'country', label: 'Country' }),
                makeField({
                    name: 'currency',
                    path: 'currency',
                    label: 'Currency',
                    defaultFrom: {
                        kind: 'field',
                        source: 'country',
                        map: { GB: 'GBP', US: 'USD', DE: 'EUR' },
                        fallback: 'USD',
                        showResetAction: true,
                    },
                }),
                makeField({
                    name: 'hydrated_currency',
                    path: 'hydrated_currency',
                    label: 'Hydrated Currency',
                    defaultFrom: {
                        kind: 'field',
                        source: 'country',
                        map: { GB: 'GBP', US: 'USD', DE: 'EUR' },
                        fallback: 'USD',
                        showResetAction: true,
                    },
                }),
                makeField({ name: 'first_name', path: 'first_name', label: 'First Name' }),
                makeField({ name: 'last_name', path: 'last_name', label: 'Last Name' }),
                makeField({
                    name: 'display_name',
                    path: 'display_name',
                    label: 'Display Name',
                    defaultFrom: {
                        kind: 'formula',
                        ...makeFormula("concat(first_name, ' ', last_name)"),
                        showResetAction: true,
                    },
                }),
            ],
        });

        const { form, unmount } = mountFormBuilder(schema);
        try {
            // Empty defaultFrom fields populate on mount; hydrated non-empty value is preserved.
            expect(form.getValue('currency')).toBe('GBP');
            expect(form.getValue('hydrated_currency')).toBe('CAD');
            expect(form.getValue('display_name')).toBe('Ada Lovelace');
            expect(form.isDirty.value).toBe(false);

            // Dependency change updates pristine fields (including un-touched hydrated field).
            form.setValue('country', 'US');
            expect(form.getValue('currency')).toBe('USD');
            expect(form.getValue('hydrated_currency')).toBe('USD');

            // User edit protects currency from subsequent dependency updates; hydrated_currency stays pristine.
            form.setValue('currency', 'JPY', undefined, { source: 'user' });
            expect(form.isTouchedByUser('currency')).toBe(true);
            form.setValue('country', 'DE');
            expect(form.getValue('currency')).toBe('JPY');
            expect(form.getValue('hydrated_currency')).toBe('EUR');

            // Formula defaultFrom tracks dependencies until touched by user.
            form.setValue('first_name', 'Grace');
            expect(form.getValue('display_name')).toBe('Grace Lovelace');
            form.setValue('display_name', 'Custom Name', undefined, { source: 'user' });
            form.setValue('last_name', 'Hopper');
            expect(form.getValue('display_name')).toBe('Custom Name');
        } finally {
            unmount();
        }
    });

    it('clears touchedByUser and restores static defaults, defaultFrom values, and root/repeater formulas on resetFieldToDefault()', () => {
        const schema = makeSchema({
            id: 'reset-default-form',
            initialValues: {
                role: 'viewer',
                country: 'DE',
                currency: 'EUR',
                qty: 3,
                price: 10,
                total: 30,
                items: [{ qty: 2, price: 15, line_total: 30 }],
            },
            schema: [
                makeField({ name: 'role', path: 'role', label: 'Role', default: 'viewer' }),
                makeField({ name: 'country', path: 'country', label: 'Country' }),
                makeField({
                    name: 'currency',
                    path: 'currency',
                    label: 'Currency',
                    defaultFrom: {
                        kind: 'field',
                        source: 'country',
                        map: { GB: 'GBP', DE: 'EUR' },
                        fallback: 'USD',
                        showResetAction: true,
                    },
                }),
                makeField({ component: 'number', name: 'qty', path: 'qty', label: 'Qty' }),
                makeField({ component: 'number', name: 'price', path: 'price', label: 'Price' }),
                makeField({
                    component: 'number',
                    name: 'total',
                    path: 'total',
                    label: 'Total',
                    formula: makeFormula('round(qty * price, 2)'),
                }),
                makeContainer({
                    component: 'repeater',
                    name: 'items',
                    path: 'items',
                    label: 'Items',
                    children: [
                        makeField({ component: 'number', name: 'qty', path: 'qty', label: 'Qty' }),
                        makeField({
                            component: 'number',
                            name: 'price',
                            path: 'price',
                            label: 'Price',
                        }),
                        makeField({
                            component: 'number',
                            name: 'line_total',
                            path: 'line_total',
                            label: 'Line Total',
                            formula: makeFormula('round($.qty * $.price, 2)'),
                        }),
                    ],
                }),
            ],
        });

        const { form, unmount } = mountFormBuilder(schema);
        try {
            // Static default field
            form.setValue('role', 'admin', undefined, { source: 'user' });
            expect(form.isTouchedByUser('role')).toBe(true);
            form.resetFieldToDefault('role');
            expect(form.isTouchedByUser('role')).toBe(false);
            expect(form.getValue('role')).toBe('viewer');

            // defaultFrom field
            form.setValue('currency', 'JPY', undefined, { source: 'user' });
            expect(form.isTouchedByUser('currency')).toBe(true);
            form.resetFieldToDefault('currency');
            expect(form.isTouchedByUser('currency')).toBe(false);
            expect(form.getValue('currency')).toBe('EUR');

            // Subsequent dependency change updates reset field again because touchedByUser was cleared.
            form.setValue('country', 'GB');
            expect(form.getValue('currency')).toBe('GBP');

            // Root formula field
            form.markTouchedByUser('total');
            form.values.total = 999;
            form.resetFieldToDefault('total');
            expect(form.isTouchedByUser('total')).toBe(false);
            expect(form.getValue('total')).toBe(30);

            // Repeater formula field
            const items = form.values.items as Array<Record<string, unknown>>;
            const row = items[0]!;
            form.markTouchedByUser('items.0.line_total');
            row.line_total = 777;
            form.resetFieldToDefault('items.0.line_total');
            expect(form.isTouchedByUser('items.0.line_total')).toBe(false);
            expect(form.getValue('items.0.line_total')).toBe(30);
        } finally {
            unmount();
        }
    });

    it('handles submitMode=json responses (200 + createdOption + token rotation, 422 errors, network error, invalid postSubmit fallback, mismatched formId)', async () => {
        const events: Array<{ event: string; payload: unknown }> = [];
        const onCloseModal = vi.fn();
        const reloadSpy = vi.spyOn(router, 'reload').mockImplementation(() => {});
        const fetchMock = vi.fn<typeof fetch>();
        vi.stubGlobal('fetch', fetchMock);

        const { form, unmount } = mountFormBuilder(makeSchema(), {
            submitMode: 'json',
            onCloseModal,
            onEvent: (event, ...args) => {
                events.push({ event, payload: args[0] });
            },
        });

        try {
            // 1. 200 OK with matching formId, createdOption, and token rotation (skips router.reload).
            fetchMock.mockResolvedValueOnce(
                makeJsonResponse({
                    formId: 'profile-form',
                    contextToken: 'ctx_json_rotated',
                    postSubmit: 'close_and_refresh_parent',
                    createdOption: { value: 42, label: 'Acme Corp' },
                }),
            );
            await form.submit(
                makeAction({
                    postSubmit: 'redirect',
                    reloadOnly: ['options'],
                }),
            );
            expect(fetchMock).toHaveBeenCalledTimes(1);
            const [url, init] = fetchMock.mock.calls[0]!;
            expect(url).toBe('/profile');
            expect(init?.method).toBe('POST');
            expect(new Headers(init?.headers).get('X-Form-Context-Token')).toBe('ctx_initial');
            expect(JSON.parse(String(init?.body))).toMatchObject({
                email: 'alice@example.com',
                vat_number: null,
                contextToken: 'ctx_initial',
            });
            expect(form.contextToken.value).toBe('ctx_json_rotated');
            expect(onCloseModal).toHaveBeenCalledTimes(1);
            expect(reloadSpy).not.toHaveBeenCalled();
            expect(events).toContainEqual({
                event: 'submit-success',
                payload: {
                    formId: 'profile-form',
                    postSubmit: 'close_and_refresh_parent',
                    createdOption: { value: 42, label: 'Acme Corp' },
                },
            });
            expect(form.submitting.value).toBe(false);

            // 2. Invalid postSubmit falls back to action.postSubmit (also works when formId is omitted).
            events.length = 0;
            form.setValue('name', 'Dirty Before Fallback');
            expect(form.isDirty.value).toBe(true);
            fetchMock.mockResolvedValueOnce(
                makeJsonResponse({
                    contextToken: 'ctx_json_fallback',
                    postSubmit: 'evil_unlisted_behavior',
                }),
            );
            await form.submit(makeAction({ postSubmit: 'stay_and_rehydrate' }));
            expect(form.contextToken.value).toBe('ctx_json_fallback');
            expect(form.isDirty.value).toBe(false);
            expect(events).toContainEqual({
                event: 'submit-success',
                payload: {
                    formId: 'profile-form',
                    postSubmit: 'stay_and_rehydrate',
                },
            });

            // 3. 422 response sets local errors and emits validation-failed + submit-error.
            events.length = 0;
            fetchMock.mockResolvedValueOnce(
                makeJsonResponse(
                    {
                        message: 'Validation failed.',
                        errors: { email: ['Email already exists.'] },
                    },
                    422,
                ),
            );
            await form.submit(makeAction({ postSubmit: 'redirect' }));
            expect(form.getErrors('email')).toEqual(['Email already exists.']);
            expect(form.contextToken.value).toBe('ctx_json_fallback');
            expect(events).toContainEqual({
                event: 'validation-failed',
                payload: {
                    errors: { email: ['Email already exists.'] },
                    source: 'submit',
                },
            });
            expect(events).toContainEqual({
                event: 'submit-error',
                payload: {
                    formId: 'profile-form',
                    errors: { email: ['Email already exists.'] },
                    status: 422,
                },
            });
            expect(events.some((entry) => entry.event === 'submit-success')).toBe(false);

            // 4. Mismatched formId is ignored: no token rotation, no error clear, no close, no submit-success.
            events.length = 0;
            onCloseModal.mockClear();
            fetchMock.mockResolvedValueOnce(
                makeJsonResponse({
                    formId: 'other-form',
                    contextToken: 'ctx_wrong_form',
                    postSubmit: 'close_and_refresh_parent',
                    createdOption: { value: 99, label: 'Wrong' },
                }),
            );
            await form.submit(makeAction({ postSubmit: 'redirect' }));
            expect(form.contextToken.value).toBe('ctx_json_fallback');
            expect(form.getErrors('email')).toEqual(['Email already exists.']);
            expect(onCloseModal).not.toHaveBeenCalled();
            expect(events.some((entry) => entry.event === 'submit-success')).toBe(false);
            expect(form.submitting.value).toBe(false);

            // 5. Network failure emits submit-error without status and resets submitting.
            events.length = 0;
            fetchMock.mockRejectedValueOnce(new TypeError('Network unavailable'));
            await form.submit(makeAction({ postSubmit: 'redirect' }));
            expect(events).toContainEqual({
                event: 'submit-error',
                payload: {
                    formId: 'profile-form',
                    errors: { email: ['Email already exists.'] },
                },
            });
            expect(events.some((entry) => entry.event === 'submit-success')).toBe(false);
            expect(form.submitting.value).toBe(false);
        } finally {
            unmount();
        }
    });

    it('falls back to action postSubmit when Inertia flash contains an invalid postSubmit value', async () => {
        const events: Array<{ event: string; payload: unknown }> = [];
        vi.spyOn(router, 'post').mockImplementationOnce((_url, _data, opts) => {
            opts?.onSuccess?.(
                makeInertiaPage({
                    props: {
                        errors: {},
                        flash: {
                            formBuilder: {
                                formId: 'profile-form',
                                postSubmit: 'not_a_valid_behavior',
                                contextToken: 'ctx_flash_valid',
                            },
                        },
                    },
                }),
            );
            opts?.onFinish?.(makeInertiaVisit());
        });

        const { form, unmount } = mountFormBuilder(makeSchema(), {
            onEvent: (event, ...args) => {
                events.push({ event, payload: args[0] });
            },
        });
        try {
            form.setValue('name', 'Temporary');
            await form.submit(makeAction({ postSubmit: 'reset_and_stay' }));
            expect(form.contextToken.value).toBe('ctx_flash_valid');
            expect(form.getValue('name')).toBe('Alice');
            expect(events).toContainEqual({
                event: 'submit-success',
                payload: {
                    formId: 'profile-form',
                    postSubmit: 'reset_and_stay',
                },
            });
        } finally {
            unmount();
        }
    });

    it('redacts password and sensitive fields in runtime.interpolate() including repeater rowScope', () => {
        const schema = makeSchema({
            id: 'interpolate-redaction-form',
            initialValues: {
                name: 'Alice',
                secret_pass: 'hunter2',
                api_key: 'sk_live_12345',
                items: [
                    {
                        title: 'Primary Key',
                        token: 'tok_row_secret',
                        pin: '9999',
                    },
                ],
            },
            computedVariables: [makeComputedVariable('greeting', "concat('Hello ', name)")],
            schema: [
                makeField({ name: 'name', path: 'name', label: 'Name' }),
                makeField({
                    component: 'password',
                    name: 'secret_pass',
                    path: 'secret_pass',
                    label: 'Password',
                }),
                makeField({
                    component: 'text',
                    name: 'api_key',
                    path: 'api_key',
                    label: 'API Key',
                    props: { sensitive: true },
                }),
                makeContainer({
                    component: 'repeater',
                    name: 'items',
                    path: 'items',
                    label: 'Keys',
                    children: [
                        makeField({ name: 'title', path: 'title', label: 'Title' }),
                        makeField({
                            component: 'password',
                            name: 'token',
                            path: 'token',
                            label: 'Token',
                        }),
                        makeField({
                            component: 'text',
                            name: 'pin',
                            path: 'pin',
                            label: 'PIN',
                            props: { sensitive: true },
                        }),
                    ],
                }),
            ],
        });

        const { form, unmount } = mountFormBuilder(schema);
        try {
            expect(
                form.interpolate(
                    'User: {{ name }}, pass: {{ secret_pass | fallback:"[redacted]" }}, key: {{ api_key | fallback:"[hidden]" }}, var: {{ $greeting }}',
                ),
            ).toBe('User: Alice, pass: [redacted], key: [hidden], var: Hello Alice');

            expect(form.interpolate('{{ secret_pass }}|{{ api_key }}')).toBe('|');
            expect(form.interpolate('{{ items.0.token }}|{{ items.0.pin }}')).toBe('|');

            const items = form.values.items as Array<Record<string, unknown>>;
            const rowScope: RepeaterRowScope = {
                path: 'items.0',
                index: 0,
                row: items[0]!,
                parent: null,
            };
            expect(
                form.interpolate(
                    '{{ $.title }} / {{ $.token | fallback:"***" }} / {{ $.pin | fallback:"***" }} / {{ ../name }}',
                    rowScope,
                ),
            ).toBe('Primary Key / *** / *** / Alice');
        } finally {
            unmount();
        }
    });

    it('hydrates 204 feedback headers, blocks unacknowledged require_acknowledgement submits, omits empty acknowledged_warnings, and revokes on user edit', async () => {
        const events: Array<{ event: string; payload: unknown }> = [];
        const encodeHeader = (payload: unknown): string => {
            const bytes = new TextEncoder().encode(JSON.stringify(payload));
            let binary = '';
            for (const byte of bytes) {
                binary += String.fromCharCode(byte);
            }
            return btoa(binary);
        };

        mockedState.capturedRequests = [];
        vi.stubGlobal('XMLHttpRequest', FakeXMLHttpRequest);
        mockedState.precogHandler = (req) => {
            const only = req.headers['precognition-validate-only'];
            if (only === 'discount') {
                return {
                    status: 204,
                    statusText: 'No Content',
                    headers: {
                        precognition: 'true',
                        'precognition-success': 'true',
                        'x-form-precognition-feedback': encodeHeader({
                            warnings: { discount: ['Exceeds 30% — approval needed.'] },
                            requiredWarnings: ['discount:a1b2c3d4e5f6'],
                        }),
                    },
                    body: '',
                };
            }
            return {
                status: 204,
                statusText: 'No Content',
                headers: {
                    precognition: 'true',
                    'precognition-success': 'true',
                    'x-form-precognition-feedback': encodeHeader({
                        positive: { name: 'Looks great — café!' },
                    }),
                },
                body: '',
            };
        };

        const postSpy = vi.spyOn(router, 'post').mockImplementation((_url, _data, opts) => {
            opts?.onSuccess?.(makeInertiaPage());
            opts?.onFinish?.(makeInertiaVisit());
        });

        const { form, unmount } = mountFormBuilder(
            makeSchema({
                initialValues: { email: 'alice@example.com', name: 'Alice', discount: 45 },
                schema: [
                    makeField({ name: 'email', path: 'email', label: 'Email' }),
                    makeField({ name: 'name', path: 'name', label: 'Name' }),
                    makeField({
                        component: 'number',
                        name: 'discount',
                        path: 'discount',
                        label: 'Discount',
                        softValidationMode: 'require_acknowledgement',
                    }),
                ],
            }),
            {
                onEvent: (event, ...args) => {
                    events.push({ event, payload: args[0] });
                },
            },
        );

        try {
            // 1. Validate discount -> 204 header sets warning + requiredWarnings
            expect(await form.validateFields(['discount'])).toBe(true);
            expect(form.getWarnings('discount')).toEqual(['Exceeds 30% — approval needed.']);
            expect(form.requiredWarnings.value).toEqual(['discount:a1b2c3d4e5f6']);
            expect(form.hasUnacknowledgedRequiredWarnings.value).toBe(true);
            expect(events.some((e) => e.event === 'warnings-received')).toBe(true);

            // 2. Partial Precognition on sibling field preserves discount warning
            expect(await form.validateFields(['name'])).toBe(true);
            expect(form.getPositiveFeedback('name')).toBe('Looks great — café!');
            expect(form.getWarnings('discount')).toEqual(['Exceeds 30% — approval needed.']);
            expect(form.requiredWarnings.value).toEqual(['discount:a1b2c3d4e5f6']);

            // 3. Submit blocked while required warning is unacknowledged (no POST)
            await form.submit();
            expect(postSpy).not.toHaveBeenCalled();
            expect(form.warningsRequireAcknowledgement.value).toBe(true);

            // 4. Editing discount clears warning & acknowledgement, omitting acknowledged_warnings
            form.acknowledgeWarnings();
            expect(form.acknowledgedWarnings.value.has('discount:a1b2c3d4e5f6')).toBe(true);
            form.setValue('discount', 10, undefined, { source: 'user' });
            expect(form.getWarnings('discount')).toEqual([]);
            expect(form.requiredWarnings.value).toEqual([]);
            expect(form.acknowledgedWarnings.value.size).toBe(0);
            expect(form.warningsRequireAcknowledgement.value).toBe(false);

            await form.submit();
            expect(postSpy).toHaveBeenCalledTimes(1);
            expect(postSpy.mock.calls[0]?.[1]).not.toHaveProperty('acknowledged_warnings');
            expect(mockedState.capturedRequests.length).toBeGreaterThanOrEqual(2);

            // 5. Re-validate discount warning, acknowledge, and verify acknowledged_warnings is sent
            expect(await form.validateFields(['discount'])).toBe(true);
            form.acknowledgeWarnings();
            await form.submit();
            expect(postSpy).toHaveBeenCalledTimes(2);
            expect(postSpy.mock.calls[1]?.[1]).toMatchObject({
                acknowledged_warnings: ['discount:a1b2c3d4e5f6'],
            });

            // 6. 422 Precognition body hydrates actionableErrors/warnings/positive and suppresses warning on errored field
            mockedState.precogHandler = () => ({
                status: 422,
                statusText: 'Unprocessable Content',
                headers: {
                    precognition: 'true',
                    'content-type': 'application/json',
                },
                body: JSON.stringify({
                    message: 'Validation failed.',
                    errors: { email: ['Email is already registered.'] },
                    warnings: {
                        email: ['Suppressed warning on errored field.'],
                        discount: ['High discount warning from 422 body.'],
                    },
                    requiredWarnings: ['discount:f6e5d4c3b2a1'],
                    positive: {
                        email: 'Suppressed positive on errored field.',
                        name: 'Name verified',
                    },
                    info: { name: 'Profile active' },
                    actionableErrors: {
                        email: [
                            {
                                message: 'Email is already registered.',
                                action: {
                                    label: 'Sign in',
                                    url: '/login',
                                    method: 'get',
                                    event: null,
                                    external: false,
                                },
                            },
                        ],
                    },
                }),
            });
            expect(await form.validateFields(['email', 'discount', 'name'])).toBe(false);
            expect(form.getWarnings('email')).toEqual([]);
            expect(form.getPositiveFeedback('email')).toBeNull();
            expect(form.getWarnings('discount')).toEqual(['High discount warning from 422 body.']);
            expect(form.getPositiveFeedback('name')).toBe('Name verified');
            expect(form.getInfoFeedback('name')).toBe('Profile active');
            expect(form.getActionableErrors('email')).toEqual([
                {
                    message: 'Email is already registered.',
                    action: {
                        label: 'Sign in',
                        url: '/login',
                        method: 'get',
                        event: null,
                        external: false,
                    },
                },
            ]);
        } finally {
            unmount();
            mockedState.precogHandler = null;
            mockedState.capturedRequests = [];
        }
    });
});
