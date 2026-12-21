import { router } from '@inertiajs/vue3';
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils';
import { h, nextTick } from 'vue';
import { afterEach, describe, expect, it, vi } from 'vitest';
import ActionButton from '@/components/actions/ActionButton.vue';
import FormProvider from '@/components/core/FormProvider.vue';
import FormRenderer from '@/components/core/FormRenderer.vue';
import { collectFormulaDependencies, parseFormula } from '@/engine/evaluateFormula';
import type { ActionSchema, FieldSchema, FormMode, FormSchema } from '@/types';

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

    it('shares a single coordinated ConfirmModal between submit button clicks and Mod+Enter', async () => {
        const postSpy = vi.spyOn(router, 'post').mockImplementation((_url, _data, opts) => {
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

        const base = makeSchema('single_page');
        const schema = makeSchema('single_page', {
            ui: {
                ...base.ui,
                shortcuts: {
                    enabled: true,
                    submit: 'Mod+Enter',
                    saveDraft: 'Mod+S',
                    escape: 'auto',
                },
            },
            actions: {
                ...base.actions,
                items: [
                    {
                        ...base.actions.items[0]!,
                        shortcut: 'Mod+Enter',
                        confirm: {
                            title: 'Confirm Submission',
                            description: 'Are you ready to submit?',
                            confirmLabel: 'Yes, submit',
                            cancelLabel: 'Go back',
                            destructive: false,
                        },
                    },
                ],
            },
        });

        const wrapper = track(
            mount(FormRenderer, {
                attachTo: document.body,
                props: { schema },
            }),
        );
        await flush();

        // ActionButton exposes WAI-ARIA aria-keyshortcuts when action.shortcut is set
        const submitBtn = wrapper.get('button[data-form-action="submit"]');
        expect(submitBtn.attributes('aria-keyshortcuts')).toBe('Control+Enter Meta+Enter');

        // Mod+Enter opens ConfirmModal instead of submitting directly
        const input = wrapper.get('input[name="email"]');
        await input.trigger('keydown', { key: 'Enter', ctrlKey: true });
        await flush();

        expect(postSpy).not.toHaveBeenCalled();
        expect(document.body.querySelectorAll('[role="dialog"]')).toHaveLength(1);
        expect(document.body.textContent).toContain('Confirm Submission');
        expect(wrapper.emitted('shortcut-triggered')?.[0]).toEqual([
            { combo: 'Mod+Enter', action: 'submit' },
        ]);

        // Cancel closes ConfirmModal without submitting
        const goBackBtn = Array.from(document.body.querySelectorAll('button')).find(
            (btn) => btn.textContent?.trim() === 'Go back',
        );
        goBackBtn?.click();
        await flush();
        expect(postSpy).not.toHaveBeenCalled();
        expect(document.body.querySelectorAll('[role="dialog"]')).toHaveLength(0);

        // Button click opens the exact same coordinated ConfirmModal
        await submitBtn.trigger('click');
        await flush();
        expect(document.body.querySelectorAll('[role="dialog"]')).toHaveLength(1);
        expect(document.body.textContent).toContain('Confirm Submission');

        // Confirming submits exactly once and closes ConfirmModal
        const confirmBtn = Array.from(document.body.querySelectorAll('button')).find(
            (btn) => btn.textContent?.trim() === 'Yes, submit',
        );
        confirmBtn?.click();
        await flushPromises();
        await nextTick();
        expect(postSpy).toHaveBeenCalledTimes(1);
        expect(document.body.querySelectorAll('[role="dialog"]')).toHaveLength(0);
    });

    it('isolates Mod+Enter between co-mounted FormRenderer instances and respects drafts.enabled on Mod+S', async () => {
        const postSpy = vi.spyOn(router, 'post').mockImplementation((_url, _data, opts) => {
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

        const fetchSpy = vi.fn<typeof fetch>().mockResolvedValue(
            new Response(
                JSON.stringify({
                    draft: {
                        id: 'draft-1',
                        label: null,
                        version: 1,
                        lastActiveStep: null,
                        updatedAt: '2026-12-21T00:00:00Z',
                        values: { email: 'alice@example.com' },
                    },
                }),
                { status: 200, headers: { 'content-type': 'application/json' } },
            ),
        );
        vi.stubGlobal('fetch', fetchSpy);

        const base = makeSchema('single_page');
        const formA = track(
            mount(FormRenderer, {
                attachTo: document.body,
                props: {
                    schema: makeSchema('single_page', {
                        id: 'form-a',
                        errorBag: 'form-a',
                        endpoint: { url: '/submit-a', method: 'POST' },
                        drafts: {
                            enabled: false,
                            activeDraftId: null,
                            endpoint: null,
                            availableDrafts: [],
                        },
                    }),
                },
            }),
        );
        const formB = track(
            mount(FormRenderer, {
                attachTo: document.body,
                props: {
                    schema: makeSchema('single_page', {
                        id: 'form-b',
                        errorBag: 'form-b',
                        endpoint: { url: '/submit-b', method: 'POST' },
                        drafts: {
                            enabled: true,
                            activeDraftId: null,
                            endpoint: '/drafts-b',
                            availableDrafts: [],
                        },
                        actions: {
                            ...base.actions,
                            items: [
                                ...base.actions.items,
                                {
                                    type: 'save_draft',
                                    name: 'save_draft',
                                    label: 'Save Draft',
                                    loadingLabel: 'Saving draft...',
                                    variant: 'outline',
                                    icon: null,
                                    disabled: false,
                                    shortcut: 'Mod+S',
                                    conditions: { visible: null, disabled: null },
                                    confirm: null,
                                    url: null,
                                    postSubmit: null,
                                    preserveFields: [],
                                    reloadOnly: [],
                                },
                            ],
                        },
                    }),
                },
            }),
        );
        await flush();

        // Mod+Enter inside Form A only submits Form A
        await formA.get('input[name="email"]').trigger('keydown', { key: 'Enter', ctrlKey: true });
        await flush();
        expect(postSpy).toHaveBeenCalledTimes(1);
        expect(postSpy.mock.calls[0]?.[0]).toBe('/submit-a');
        expect(formA.emitted('shortcut-triggered')).toHaveLength(1);
        expect(formB.emitted('shortcut-triggered')).toBeUndefined();

        // Mod+S on Form A (drafts disabled) does NOT preventDefault
        const modSEventA = new KeyboardEvent('keydown', {
            key: 's',
            ctrlKey: true,
            bubbles: true,
            cancelable: true,
        });
        formA.get('input[name="email"]').element.dispatchEvent(modSEventA);
        await flush();
        expect(modSEventA.defaultPrevented).toBe(false);
        expect(fetchSpy).not.toHaveBeenCalled();

        // Mod+S on Form B (drafts enabled) calls preventDefault and saves draft
        expect(
            formB.get('button[data-form-action="save_draft"]').attributes('aria-keyshortcuts'),
        ).toBe('Control+S Meta+S');
        const modSEventB = new KeyboardEvent('keydown', {
            key: 's',
            ctrlKey: true,
            bubbles: true,
            cancelable: true,
        });
        formB.get('input[name="email"]').element.dispatchEvent(modSEventB);
        await flush();
        expect(modSEventB.defaultPrevented).toBe(true);
        expect(fetchSpy).toHaveBeenCalledTimes(1);
        expect(formB.emitted('shortcut-triggered')?.[0]).toEqual([
            { combo: 'Mod+S', action: 'save_draft' },
        ]);

        vi.unstubAllGlobals();
    });

    it('emits trigger from a confirmed CustomAction ActionButton inside FormProvider and guards view mode aria-keyshortcuts', async () => {
        const customAction: ActionSchema = {
            type: 'custom',
            name: 'archive',
            label: 'Archive',
            loadingLabel: 'Archiving...',
            variant: 'destructive',
            icon: null,
            disabled: false,
            shortcut: 'Alt+X',
            conditions: { visible: null, disabled: null },
            confirm: {
                title: 'Archive record?',
                description: 'This moves the record to archives.',
                confirmLabel: 'Confirm Archive',
                cancelLabel: 'Keep active',
                destructive: true,
            },
            url: null,
            postSubmit: null,
            preserveFields: [],
            reloadOnly: [],
        };

        const onTrigger = vi.fn();
        const wrapper = track(
            mount(FormProvider, {
                attachTo: document.body,
                props: {
                    schema: makeSchema('single_page', {
                        actions: {
                            position: 'footer',
                            align: 'end',
                            items: [customAction],
                        },
                    }),
                },
                slots: {
                    default: () => h(ActionButton, { action: customAction, onTrigger }),
                },
            }),
        );
        await flush();

        const btn = wrapper.get('button[data-form-action="archive"]');
        expect(btn.attributes('aria-keyshortcuts')).toBe('Alt+X');

        // First click opens ConfirmModal without emitting trigger
        await btn.trigger('click');
        await flush();
        expect(onTrigger).not.toHaveBeenCalled();
        expect(document.body.textContent).toContain('Archive record?');

        // Cancelling clears pending callback without emitting trigger
        const cancelBtn = Array.from(document.body.querySelectorAll('button')).find(
            (el) => el.textContent?.trim() === 'Keep active',
        );
        cancelBtn?.click();
        await flush();
        expect(onTrigger).not.toHaveBeenCalled();
        expect(document.body.querySelectorAll('[role="dialog"]')).toHaveLength(0);

        // Re-open and confirm -> trigger emits exactly once with the ActionSchema
        await btn.trigger('click');
        await flush();
        const confirmBtn = Array.from(document.body.querySelectorAll('button')).find(
            (el) => el.textContent?.trim() === 'Confirm Archive',
        );
        confirmBtn?.click();
        await flushPromises();
        await nextTick();
        expect(onTrigger).toHaveBeenCalledTimes(1);
        expect(onTrigger).toHaveBeenCalledWith(customAction);
        expect(document.body.querySelectorAll('[role="dialog"]')).toHaveLength(0);

        // In view mode, aria-keyshortcuts is omitted and clicking does not emit trigger or open ConfirmModal
        const onViewTrigger = vi.fn();
        const viewWrapper = track(
            mount(FormProvider, {
                attachTo: document.body,
                props: {
                    schema: makeSchema('view', {
                        actions: {
                            position: 'footer',
                            align: 'end',
                            items: [customAction],
                        },
                    }),
                },
                slots: {
                    default: () =>
                        h(ActionButton, { action: customAction, onTrigger: onViewTrigger }),
                },
            }),
        );
        await flush();

        const viewBtn = viewWrapper.get('button[data-form-action="archive"]');
        expect(viewBtn.attributes('aria-keyshortcuts')).toBeUndefined();
        await viewBtn.trigger('click');
        await flush();
        expect(onViewTrigger).not.toHaveBeenCalled();
        expect(document.body.querySelectorAll('[role="dialog"]')).toHaveLength(0);
    });

    it('routes implicit bare-Enter form submit through the primary visible submit action confirm guard', async () => {
        const postSpy = vi.spyOn(router, 'post').mockImplementation((_url, _data, opts) => {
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

        const base = makeSchema('single_page');
        const wrapper = track(
            mount(FormRenderer, {
                attachTo: document.body,
                props: {
                    schema: makeSchema('single_page', {
                        actions: {
                            ...base.actions,
                            items: [
                                {
                                    ...base.actions.items[0]!,
                                    name: 'save_draft_submit',
                                    label: 'Save Only',
                                    variant: 'secondary',
                                    confirm: null,
                                },
                                {
                                    ...base.actions.items[0]!,
                                    name: 'publish',
                                    label: 'Publish',
                                    variant: 'primary',
                                    confirm: {
                                        title: 'Confirm Publish',
                                        description: 'Publish this single-field form?',
                                        confirmLabel: 'Yes, publish',
                                        cancelLabel: 'Cancel',
                                        destructive: false,
                                    },
                                },
                            ],
                        },
                    }),
                },
            }),
        );
        await flush();

        // Implicit form submit (as triggered by bare Enter on a single-input form) opens ConfirmModal
        await wrapper.get('form').trigger('submit');
        await flush();
        expect(postSpy).not.toHaveBeenCalled();
        expect(document.body.querySelectorAll('[role="dialog"]')).toHaveLength(1);
        expect(document.body.textContent).toContain('Confirm Publish');

        const confirmBtn = Array.from(document.body.querySelectorAll('button')).find(
            (el) => el.textContent?.trim() === 'Yes, publish',
        );
        confirmBtn?.click();
        await flushPromises();
        await nextTick();
        expect(postSpy).toHaveBeenCalledTimes(1);
        expect(document.body.querySelectorAll('[role="dialog"]')).toHaveLength(0);
    });

    it('forwards lookup-completed and option-created events from runtime', async () => {
        const wrapper = track(
            mount(FormRenderer, {
                props: { schema: makeSchema('single_page') },
            }),
        );
        await flush();

        const lookupPayload = {
            path: 'email',
            found: true,
            appliedFields: ['email'],
            message: 'Matched record.',
        };
        wrapper.vm.runtime.emitEvent('lookup-completed', lookupPayload);

        const optionPayload = {
            path: 'email',
            option: { value: 7, label: 'Created Option' },
        };
        wrapper.vm.runtime.emitEvent('option-created', optionPayload);
        await flush();

        expect(wrapper.emitted('lookup-completed')?.[0]).toEqual([lookupPayload]);
        expect(wrapper.emitted('option-created')?.[0]).toEqual([optionPayload]);
    });

    it('renders and enforces $var-gated submit actions consistently on Mod+Enter', async () => {
        const postSpy = vi.spyOn(router, 'post').mockImplementation(() => {});
        const totalAst = parseFormula('amount * 1');
        const base = makeSchema('single_page');

        const wrapper = track(
            mount(FormRenderer, {
                attachTo: document.body,
                props: {
                    schema: makeSchema('single_page', {
                        initialValues: { amount: 50 },
                        computedVariables: [
                            {
                                name: 'total',
                                expression: 'amount * 1',
                                ast: totalAst,
                                dependencies: collectFormulaDependencies(totalAst),
                            },
                        ],
                        ui: {
                            ...base.ui,
                            shortcuts: {
                                enabled: true,
                                submit: 'Mod+Enter',
                                saveDraft: 'Mod+S',
                                escape: 'auto',
                            },
                        },
                        schema: [
                            makeField({
                                component: 'number',
                                name: 'amount',
                                path: 'amount',
                                label: 'Amount',
                            }),
                        ],
                        actions: {
                            ...base.actions,
                            items: [
                                {
                                    ...base.actions.items[0]!,
                                    name: 'approve',
                                    label: 'Approve',
                                    conditions: {
                                        visible: { op: 'gte', field: '$total', value: 100 },
                                        disabled: { op: 'lt', field: '$total', value: 200 },
                                    },
                                },
                            ],
                        },
                    }),
                },
            }),
        );
        await flush();

        const input = wrapper.get('input[name="amount"]');

        // $total = 50 -> hidden; Mod+Enter neither submits nor emits shortcut-triggered.
        expect(wrapper.find('button[data-form-action="approve"]').exists()).toBe(false);
        await input.trigger('keydown', { key: 'Enter', ctrlKey: true });
        await flush();
        expect(postSpy).not.toHaveBeenCalled();
        expect(wrapper.emitted('shortcut-triggered')).toBeUndefined();

        // $total = 150 -> visible but disabled; Mod+Enter is blocked.
        await input.setValue('150');
        await flush();
        const disabledBtn = wrapper.get('button[data-form-action="approve"]');
        expect(disabledBtn.attributes('disabled')).toBeDefined();
        await input.trigger('keydown', { key: 'Enter', ctrlKey: true });
        await flush();
        expect(postSpy).not.toHaveBeenCalled();
        expect(wrapper.emitted('shortcut-triggered')).toBeUndefined();

        // $total = 250 -> visible and enabled; Mod+Enter triggers submit once.
        await input.setValue('250');
        await flush();
        const enabledBtn = wrapper.get('button[data-form-action="approve"]');
        expect(enabledBtn.attributes('disabled')).toBeUndefined();
        await input.trigger('keydown', { key: 'Enter', ctrlKey: true });
        await flush();
        expect(wrapper.emitted('shortcut-triggered')?.[0]).toEqual([
            { combo: 'Mod+Enter', action: 'submit' },
        ]);
        expect(postSpy).toHaveBeenCalledTimes(1);
    });
});
