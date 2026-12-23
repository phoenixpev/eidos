/**
 * Vitest helpers for @eidos/laravel-forms.
 * Uses minimal structural types so `vue-tsc` passes even when optional peer packages
 * (`vitest`, `@vue/test-utils`) are not installed.
 */
import type { Component } from 'vue';
import FormRenderer from '../../components/core/FormRenderer.vue';
import { createFormBuilder } from '../../plugin';
import type { FormBuilderEvents } from '../../types/events';
import type { FormSchema, OptionItem } from '../../types/schema';
import { FormSelectors, StrayFormRequestError, fieldSelector } from '../index';

export type FormEventMap = FormBuilderEvents;

export type TestSchemaInput = Partial<Omit<FormSchema, 'schema'>> & {
    schema: FormSchema['schema'];
};

export type FakeRoute =
    | 'validate'
    | 'options'
    | 'lookup'
    | 'schema'
    | 'drafts'
    | 'autosave'
    | 'uploads'
    | 'submit'
    | 'ai.classify';

export interface FakeRequestCall {
    route: FakeRoute;
    field?: string;
    body: unknown;
}

export type FakeRouteHandler = (req: {
    field?: string;
    body: unknown;
}) => unknown | Promise<unknown>;

export type FakeOptionsSource =
    | OptionItem[]
    | ((query: { search: string; dependencies: Record<string, unknown> }) => OptionItem[]);

export interface FakeFormHttp {
    on(route: FakeRoute, handler: FakeRouteHandler): FakeFormHttp;
    options(field: string, items: FakeOptionsSource): FakeFormHttp;
    validationErrors(errors: Record<string, string[]>): FakeFormHttp;
    preventStrayRequests(enabled?: boolean): FakeFormHttp;
    readonly calls: ReadonlyArray<FakeRequestCall>;
    dispatch(route: FakeRoute, req: { field?: string; body: unknown }): Promise<unknown>;
    readonly fetch: typeof fetch;
}

export interface VitestDomWrapperLike {
    exists(): boolean;
    isVisible(): boolean;
    attributes(key?: string): string | Record<string, string> | undefined;
    text(): string;
    setValue(value: unknown): Promise<void>;
    trigger(eventName: string, options?: Record<string, unknown>): Promise<void>;
    find(selector: string): VitestDomWrapperLike;
    findAll(selector: string): VitestDomWrapperLike[];
}

export interface VitestVueWrapperLike extends VitestDomWrapperLike {
    vm: Record<string, unknown>;
    emitted(eventName?: string): Record<string, unknown[][]> | unknown[][] | undefined;
    unmount(): void;
}

export type VitestMountFn = (
    component: Component,
    options?: Record<string, unknown>,
) => VitestVueWrapperLike;

export interface MountFormOptions {
    values?: Record<string, unknown>;
    http?: FakeFormHttp;
    components?: Record<string, Component>;
    theme?: Record<string, unknown>;
    slots?: Record<string, unknown>;
    attachTo?: HTMLElement | string;
    mount?: VitestMountFn;
}

export interface MountedField {
    readonly element: VitestDomWrapperLike;
    exists(): boolean;
    isVisible(): boolean;
    isDisabled(): boolean;
    isRequired(): boolean;
    value(): unknown;
    setValue(value: unknown): Promise<void>;
    blur(): Promise<void>;
    errors(): string[];
}

export interface MountedForm {
    readonly wrapper: VitestVueWrapperLike;
    readonly http: FakeFormHttp;
    readonly state: Readonly<Record<string, unknown>>;
    field(path: string): MountedField;
    setValues(values: Record<string, unknown>): Promise<void>;
    submit(): Promise<{ ok: boolean; status: number; errors: Record<string, string[]> }>;
    nextStep(): Promise<void>;
    previousStep(): Promise<void>;
    currentStep(): string | null;
    emitted<K extends keyof FormEventMap>(event: K): FormEventMap[K][];
    unmount(): void;
}

const VUE_TEST_UTILS_PKG = '@vue/test-utils';
const NODE_FS_PKG = 'node:fs/promises';

export function defineTestSchema(input: TestSchemaInput): FormSchema {
    return {
        ...input,
        id: input.id ?? 'test-form',
        version: input.version ?? 1,
        contextToken: input.contextToken ?? 'testing',
        errorBag: input.errorBag ?? 'default',
        mode: input.mode ?? 'single_page',
        endpoint: input.endpoint ?? { url: '/_fake/submit', method: 'POST' },
        ui: input.ui ?? {
            theme: 'default',
            density: 'comfortable',
            columns: 12,
            gap: 4,
            labelPosition: 'top',
            showProgress: true,
            dirtyGuard: false,
            clearWhenHidden: 'on_hidden',
            timezone: 'UTC',
            wizardNavigation: 'linear',
            errorDisplay: { strategy: 'all', placement: 'inline' },
            modal: { size: 'lg', side: 'right', hideTitle: false },
        },
        validation: input.validation ?? {
            mode: 'on_submit',
            usePrecognition: false,
            endpoint: '/_fake/validate',
            debounceMs: 0,
        },
        autosave: input.autosave ?? {
            enabled: false,
            driver: 'null',
            debounceMs: 500,
            endpoint: null,
            ttlHours: 24,
            pendingRestore: null,
        },
        drafts: input.drafts ?? {
            enabled: false,
            activeDraftId: null,
            endpoint: null,
            availableDrafts: [],
        },
        initialValues: input.initialValues ?? {},
        readOnlyValues: input.readOnlyValues ?? {},
        deprecatedFields: input.deprecatedFields ?? {},
        actions: input.actions ?? {
            position: 'footer',
            align: 'end',
            items: [
                {
                    type: 'submit',
                    name: 'submit',
                    label: 'Submit',
                    loadingLabel: 'Submitting…',
                    variant: 'primary',
                    icon: null,
                    disabled: false,
                    conditions: { visible: null, disabled: null },
                    confirm: null,
                    url: null,
                    postSubmit: 'stay_and_rehydrate',
                    preserveFields: [],
                    reloadOnly: [],
                },
            ],
        },
        schema: input.schema,
    };
}

export async function loadFormFixture(path: string): Promise<FormSchema> {
    const fsMod = (await import(/* @vite-ignore */ NODE_FS_PKG)) as {
        readFile?: (filePath: string, encoding: string) => Promise<string>;
    };
    if (typeof fsMod.readFile !== 'function') {
        throw new Error(
            '[@eidos/laravel-forms/testing/vitest] loadFormFixture() requires a Node.js runtime.',
        );
    }
    const raw = await fsMod.readFile(path, 'utf8');
    const parsed: unknown = JSON.parse(raw);
    if (typeof parsed !== 'object' || parsed === null || !('schema' in parsed)) {
        throw new Error(`Invalid form fixture at "${path}": missing "schema" property.`);
    }
    return parsed as FormSchema;
}

function parseFakeRoute(url: string): { route: FakeRoute; field?: string } | null {
    const pathname = url.split('?')[0] ?? url;
    const match = pathname.match(/\/_fake\/([^/]+)(?:\/(.+))?$/);
    if (!match) {
        return null;
    }
    const rawRoute = match[1];
    const tail = match[2];
    switch (rawRoute) {
        case 'validate':
        case 'options':
        case 'lookup':
        case 'schema':
        case 'drafts':
        case 'autosave':
        case 'uploads':
        case 'submit':
        case 'ai.classify':
            return tail !== undefined
                ? { route: rawRoute, field: decodeURIComponent(tail) }
                : { route: rawRoute };
        default:
            return null;
    }
}

export function createFakeFormHttp(): FakeFormHttp {
    const handlers = new Map<FakeRoute, FakeRouteHandler>();
    const optionSources = new Map<string, FakeOptionsSource>();
    const callLog: FakeRequestCall[] = [];
    let nextValidationErrors: Record<string, string[]> | null = null;
    let strictStray = true;

    const api: FakeFormHttp = {
        get calls(): ReadonlyArray<FakeRequestCall> {
            return callLog;
        },

        on(route: FakeRoute, handler: FakeRouteHandler): FakeFormHttp {
            handlers.set(route, handler);
            return api;
        },

        options(field: string, items: FakeOptionsSource): FakeFormHttp {
            optionSources.set(field, items);
            return api;
        },

        validationErrors(errors: Record<string, string[]>): FakeFormHttp {
            nextValidationErrors = { ...errors };
            return api;
        },

        preventStrayRequests(enabled = true): FakeFormHttp {
            strictStray = enabled;
            return api;
        },

        async dispatch(
            route: FakeRoute,
            req: { field?: string; body: unknown },
        ): Promise<unknown> {
            callLog.push({ route, field: req.field, body: req.body });

            if ((route === 'validate' || route === 'submit') && nextValidationErrors !== null) {
                const errors = nextValidationErrors;
                nextValidationErrors = null;
                return { status: 422, errors };
            }

            if (route === 'options' && req.field && optionSources.has(req.field)) {
                const source = optionSources.get(req.field);
                const payload =
                    typeof req.body === 'object' && req.body !== null
                        ? (req.body as { search?: string; dependencies?: Record<string, unknown> })
                        : {};
                const data =
                    typeof source === 'function'
                        ? source({
                              search: payload.search ?? '',
                              dependencies: payload.dependencies ?? {},
                          })
                        : (source ?? []);
                return {
                    data,
                    meta: {
                        current_page: 1,
                        per_page: data.length,
                        has_more: false,
                        total: data.length,
                    },
                };
            }

            const handler = handlers.get(route);
            if (handler) {
                return handler(req);
            }

            if (strictStray) {
                throw new StrayFormRequestError(route, req.field);
            }

            return { ok: true };
        },

        fetch: async (input: RequestInfo | URL, init?: RequestInit): Promise<Response> => {
            const url = typeof input === 'string' ? input : input instanceof URL ? input.toString() : input.url;
            const parsedRoute = parseFakeRoute(url);
            if (!parsedRoute) {
                if (strictStray) {
                    throw new StrayFormRequestError(url);
                }
                return new Response(JSON.stringify({ ok: true }), {
                    status: 200,
                    headers: { 'content-type': 'application/json' },
                });
            }

            let body: unknown = null;
            if (typeof init?.body === 'string' && init.body.length > 0) {
                try {
                    body = JSON.parse(init.body) as unknown;
                } catch {
                    body = init.body;
                }
            }

            const result = await api.dispatch(parsedRoute.route, {
                field: parsedRoute.field,
                body,
            });

            const status =
                typeof result === 'object' &&
                result !== null &&
                'status' in result &&
                typeof (result as { status: unknown }).status === 'number'
                    ? (result as { status: number }).status
                    : 200;

            return new Response(JSON.stringify(result), {
                status,
                headers: { 'content-type': 'application/json' },
            });
        },
    };

    return api;
}

async function resolveMountFn(customMount?: VitestMountFn): Promise<VitestMountFn> {
    if (customMount) {
        return customMount;
    }
    const mod = (await import(/* @vite-ignore */ VUE_TEST_UTILS_PKG)) as {
        mount?: VitestMountFn;
    };
    if (typeof mod.mount !== 'function') {
        throw new Error(
            '[@eidos/laravel-forms/testing/vitest] @vue/test-utils is required for mountForm().',
        );
    }
    return mod.mount;
}

export async function mountForm(
    schemaInput: FormSchema | TestSchemaInput,
    options: MountFormOptions = {},
): Promise<MountedForm> {
    const schema = defineTestSchema({
        ...schemaInput,
        initialValues: {
            ...(schemaInput.initialValues ?? {}),
            ...(options.values ?? {}),
        },
    });
    const http = options.http ?? createFakeFormHttp();
    const mount = await resolveMountFn(options.mount);
    const localState: Record<string, unknown> = { ...schema.initialValues };

    const wrapper = mount(FormRenderer as Component, {
        props: {
            schema,
            ...(options.components ? { components: options.components } : {}),
            ...(options.theme ? { theme: options.theme } : {}),
        },
        ...(options.slots ? { slots: options.slots } : {}),
        ...(options.attachTo ? { attachTo: options.attachTo } : {}),
        global: {
            plugins: [
                createFormBuilder({
                    ...(options.components ? { components: options.components } : {}),
                    ...(options.theme ? { theme: options.theme } : {}),
                }),
            ],
        },
    });

    const field = (path: string): MountedField => {
        const inputEl = () => wrapper.find(fieldSelector(path)).find(FormSelectors.fieldInput);

        return {
            get element(): VitestDomWrapperLike {
                return wrapper.find(fieldSelector(path));
            },
            exists: () => wrapper.find(fieldSelector(path)).exists(),
            isVisible: () => {
                const el = wrapper.find(fieldSelector(path));
                return el.exists() && el.isVisible();
            },
            isDisabled: () => {
                const el = inputEl();
                return el.exists() && (el.attributes('disabled') !== undefined || el.attributes('aria-disabled') === 'true');
            },
            isRequired: () => {
                const el = inputEl();
                return el.exists() && (el.attributes('required') !== undefined || el.attributes('aria-required') === 'true');
            },
            value: () => {
                const el = wrapper.find(fieldSelector(path));
                const raw = el.exists() ? el.attributes(FormSelectors.valueAttr) : undefined;
                if (typeof raw === 'string') {
                    return JSON.parse(raw) as unknown;
                }
                return localState[path];
            },
            setValue: async (value: unknown) => {
                localState[path] = value;
                const el = inputEl();
                if (el.exists()) {
                    await el.setValue(value);
                }
            },
            blur: async () => {
                const el = inputEl();
                if (el.exists()) {
                    await el.trigger('blur');
                }
            },
            errors: () => {
                const el = wrapper.find(fieldSelector(path));
                if (!el.exists()) {
                    return [];
                }
                return el
                    .findAll(FormSelectors.fieldError)
                    .map((node) => node.text().trim())
                    .filter((msg) => msg.length > 0);
            },
        };
    };

    const setValues = async (values: Record<string, unknown>): Promise<void> => {
        for (const [path, value] of Object.entries(values)) {
            await field(path).setValue(value);
        }
    };

    const submit = async (): Promise<{
        ok: boolean;
        status: number;
        errors: Record<string, string[]>;
    }> => {
        const result = (await http.dispatch('submit', { body: { ...localState } })) as {
            status?: number;
            errors?: Record<string, string[]>;
        } | null;
        const status = typeof result?.status === 'number' ? result.status : 200;
        const errors = result?.errors && typeof result.errors === 'object' ? result.errors : {};
        return {
            ok: status >= 200 && status < 300 && Object.keys(errors).length === 0,
            status,
            errors,
        };
    };

    const nextStep = async (): Promise<void> => {
        const btn = wrapper.find(`[${FormSelectors.actionAttr}="next"]`);
        if (btn.exists()) {
            await btn.trigger('click');
        }
    };

    const previousStep = async (): Promise<void> => {
        const btn = wrapper.find(`[${FormSelectors.actionAttr}="previous"]`);
        if (btn.exists()) {
            await btn.trigger('click');
        }
    };

    const currentStep = (): string | null => {
        const active = wrapper.find(FormSelectors.currentStep);
        if (!active.exists()) {
            return null;
        }
        const attr = active.attributes(FormSelectors.stepAttr);
        return typeof attr === 'string' ? attr : null;
    };

    const emitted = <K extends keyof FormEventMap>(event: K): FormEventMap[K][] => {
        const recorded = wrapper.emitted(String(event));
        return Array.isArray(recorded) ? (recorded as unknown as FormEventMap[K][]) : [];
    };

    return {
        wrapper,
        http,
        state: localState,
        field,
        setValues,
        submit,
        nextStep,
        previousStep,
        currentStep,
        emitted,
        unmount: () => wrapper.unmount(),
    };
}
