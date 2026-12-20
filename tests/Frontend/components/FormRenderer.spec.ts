import { router } from '@inertiajs/vue3';
import { mount, type VueWrapper } from '@vue/test-utils';
import { h, nextTick } from 'vue';
import { afterEach, describe, expect, it, vi } from 'vitest';
import FormRenderer from '@/components/core/FormRenderer.vue';
import type { FieldSchema, FormMode, FormSchema } from '@/types';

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
        required: true,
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

function makeSchema(mode: FormMode = 'single_page', overrides: Partial<FormSchema> = {}): FormSchema {
    const schemaNodes =
        mode === 'multi_step'
            ? [
                  {
                      nodeType: 'container' as const,
                      component: 'step',
                      name: 'step_one',
                      path: 'step_one',
                      label: 'Step One',
                      description: null,
                      icon: null,
                      columnSpan: { default: 12 },
                      columnStart: null,
                      disabled: false,
                      readonly: false,
                      conditions: { visible: null, disabled: null, readonly: null },
                      props: {},
                      children: [makeField()],
                  },
              ]
            : [makeField()];

    return {
        id: `demo-${mode}`,
        version: 1,
        contextToken: 'tok_ren',
        errorBag: `demo-${mode}`,
        mode,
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
            errorDisplay: { strategy: 'first', placement: 'inline' },
            modal: { size: 'lg', side: 'right', hideTitle: false },
        },
        validation: {
            mode: 'on_submit',
            usePrecognition: false,
            endpoint: '',
            debounceMs: 350,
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
        initialValues: { email: 'alice@example.com' },
        readOnlyValues: {},
        deprecatedFields: {},
        schema: schemaNodes,
        actions: {
            position: 'footer',
            align: 'end',
            items: [
                {
                    type: 'submit',
                    name: 'submit',
                    label: 'Save Form',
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
                },
            ],
        },
        ...overrides,
    };
}

async function flush(): Promise<void> {
    await Promise.resolve();
    await nextTick();
    await Promise.resolve();
}

describe('FormRenderer', () => {
    const wrappers: VueWrapper[] = [];

    function track<T extends VueWrapper>(wrapper: T): T {
        wrappers.push(wrapper);
        return wrapper;
    }

    afterEach(() => {
        wrappers.splice(0).forEach((w) => w.unmount());
        document.body.innerHTML = '';
        vi.restoreAllMocks();
    });

    it.each<FormMode>(['single_page', 'multi_step', 'modal', 'slide_over', 'view', 'freeform'])(
        'renders mode=%s with deterministic data-form-id and data-form-state',
        async (mode) => {
            track(
                mount(FormRenderer, {
                    attachTo: document.body,
                    props: {
                        schema: makeSchema(mode),
                        open: true,
                    },
                    slots:
                        mode === 'freeform'
                            ? {
                                  default: () => h('div', { class: 'custom-freeform' }, 'Freeform slot'),
                              }
                            : undefined,
                }),
            );
            await flush();

            const root = document.body.querySelector(`[data-form-id="demo-${mode}"]`);
            expect(root).not.toBeNull();
            expect(root?.getAttribute('data-form-state')).toBe('idle');

            if (mode === 'multi_step') {
                expect(document.body.querySelector('[data-form-step="step_one"]')).not.toBeNull();
            }
            if (mode === 'view') {
                expect(document.body.querySelector('[data-mode="view"]')).not.toBeNull();
            }
            if (mode === 'freeform') {
                expect(document.body.textContent).toContain('Freeform slot');
            }
        },
    );

    it('emits typed field-change and submit-success events and reflects invalid form state', async () => {
        vi.spyOn(router, 'post').mockImplementation((_url, _data, opts) => {
            opts?.onSuccess?.({
                component: 'Test',
                url: '/submit',
                version: null,
                clearHistory: false,
                encryptHistory: false,
                props: { errors: {} },
            } as never);
            opts?.onFinish?.({} as never);
        });

        const wrapper = track(
            mount(FormRenderer, {
                props: { schema: makeSchema('single_page') },
            }),
        );
        await flush();

        const input = wrapper.get('input[name="email"]');
        await input.setValue('bob@example.com');
        expect(wrapper.emitted('field-change')?.[0]).toEqual([
            {
                path: 'email',
                value: 'bob@example.com',
                previousValue: 'alice@example.com',
            },
        ]);

        wrapper.vm.runtime.setErrors({ email: ['Invalid email'] });
        await flush();
        expect(wrapper.get('[data-form-id="demo-single_page"]').attributes('data-form-state')).toBe(
            'invalid',
        );

        await wrapper.get('form').trigger('submit');
        await flush();
        expect(wrapper.emitted('submit-success')?.[0]).toEqual([
            {
                formId: 'demo-single_page',
                postSubmit: 'redirect',
            },
        ]);
    });

    it('supports #field-* slot overrides', async () => {
        const wrapper = track(
            mount(FormRenderer, {
                props: { schema: makeSchema('single_page') },
                slots: {
                    'field-email': ({ modelValue, update }: { modelValue: unknown; update: (v: unknown) => void }) =>
                        h(
                            'button',
                            {
                                type: 'button',
                                'data-testid': 'custom-email-slot',
                                onClick: () => update('slot@example.com'),
                            },
                            `Custom: ${String(modelValue)}`,
                        ),
                },
            }),
        );
        await flush();

        const custom = wrapper.get('[data-testid="custom-email-slot"]');
        expect(custom.text()).toBe('Custom: alice@example.com');
        await custom.trigger('click');
        await flush();
        expect(custom.text()).toBe('Custom: slot@example.com');
    });

    it('applies theme preset and density attributes and classes', async () => {
        const wrapper = track(
            mount(FormRenderer, {
                props: {
                    schema: makeSchema('single_page', {
                        ui: {
                            ...makeSchema('single_page').ui,
                            theme: 'minimal',
                            density: 'compact',
                        },
                    }),
                },
            }),
        );
        await flush();

        const root = wrapper.get('[data-form-id="demo-single_page"]');
        expect(root.attributes('data-theme')).toBe('minimal');
        expect(root.attributes('data-density')).toBe('compact');
        expect(root.classes()).toContain('bg-transparent');
        expect(root.classes()).toContain('space-y-3');

        const bordered = track(
            mount(FormRenderer, {
                props: {
                    schema: makeSchema('single_page'),
                    theme: { preset: 'bordered', density: 'spacious' },
                },
            }),
        );
        await flush();

        const borderedRoot = bordered.get('[data-form-id="demo-single_page"]');
        expect(borderedRoot.attributes('data-theme')).toBe('bordered');
        expect(borderedRoot.attributes('data-density')).toBe('spacious');
        expect(borderedRoot.classes()).toContain('space-y-7');
    });

    it('renders FormView read-only mode with print classes and readonly inputs', async () => {
        const wrapper = track(
            mount(FormRenderer, {
                props: { schema: makeSchema('view') },
            }),
        );
        await flush();

        const viewContainer = wrapper.get('[data-mode="view"]');
        expect(viewContainer.classes()).toContain('print:bg-white');
        expect(viewContainer.classes()).toContain('print:text-black');
        expect(wrapper.find('input[name="email"]').attributes('readonly')).toBeDefined();
    });
});
