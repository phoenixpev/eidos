import { router } from '@inertiajs/vue3';
import { mount, type VueWrapper } from '@vue/test-utils';
import { nextTick } from 'vue';
import { afterEach, describe, expect, it, vi } from 'vitest';
import FormModal from '@/components/core/FormModal.vue';
import type { FormSchema } from '@/types';

function makeModalSchema(overrides: Partial<FormSchema> = {}): FormSchema {
    return {
        id: 'edit-project-modal',
        version: 1,
        contextToken: 'tok_modal',
        errorBag: 'edit-project-modal',
        mode: 'modal',
        endpoint: { url: '/projects', method: 'POST' },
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
        initialValues: { title: 'Initial Title' },
        readOnlyValues: {},
        deprecatedFields: {},
        schema: [
            {
                nodeType: 'field',
                component: 'text',
                name: 'title',
                path: 'title',
                label: 'Project Title',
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

function createDeferred<T>() {
    let resolve!: (value: T) => void;
    let reject!: (reason?: unknown) => void;
    const promise = new Promise<T>((res, rej) => {
        resolve = res;
        reject = rej;
    });
    return { promise, resolve, reject };
}

async function flush(): Promise<void> {
    await Promise.resolve();
    await Promise.resolve();
    await nextTick();
    await Promise.resolve();
    await nextTick();
}

describe('FormModal', () => {
    const wrappers: VueWrapper[] = [];

    function track<T extends VueWrapper>(wrapper: T): T {
        wrappers.push(wrapper);
        return wrapper;
    }

    afterEach(() => {
        wrappers.splice(0).forEach((w) => w.unmount());
        document.body.innerHTML = '';
        vi.unstubAllGlobals();
    });

    it('always renders DialogTitle and DialogDescription even when hideTitle is true', async () => {
        track(
            mount(FormModal, {
                attachTo: document.body,
                props: {
                    open: true,
                    schema: makeModalSchema({
                        ui: {
                            ...makeModalSchema().ui,
                            modal: { size: 'lg', side: 'right', hideTitle: true },
                        },
                    }),
                    title: 'Edit Project',
                    hideTitle: true,
                },
            }),
        );
        await flush();

        const dialog = document.body.querySelector('[role="dialog"]');
        expect(dialog).not.toBeNull();
        const labelledBy = dialog?.getAttribute('aria-labelledby');
        const describedBy = dialog?.getAttribute('aria-describedby');
        expect(labelledBy).toBeTruthy();
        expect(describedBy).toBeTruthy();

        const titleEl = labelledBy ? document.getElementById(labelledBy) : null;
        const descEl = describedBy ? document.getElementById(describedBy) : null;
        expect(titleEl?.textContent?.trim()).toBe('Edit Project');
        expect(descEl?.textContent?.trim()).toBe('Edit Project');
    });

    it('shows lazy loading skeleton while fetching schema, surfaces error alert, and retries cleanly', async () => {
        const firstDeferred = createDeferred<Response>();
        const fetchMock = vi
            .fn<typeof fetch>()
            .mockReturnValueOnce(firstDeferred.promise)
            .mockResolvedValueOnce(
                new Response(JSON.stringify(makeModalSchema({ id: 'lazy-loaded-form' })), {
                    status: 200,
                    headers: { 'content-type': 'application/json' },
                }),
            );
        vi.stubGlobal('fetch', fetchMock);

        track(
            mount(FormModal, {
                attachTo: document.body,
                props: {
                    open: true,
                    lazy: {
                        url: '/_form-builder/lazy-loaded-form/schema',
                        token: 'schema_tok_1',
                    },
                    title: 'Lazy Form',
                },
            }),
        );
        await flush();

        // Loading skeleton is rendered with accessible status & aria-busy
        const skeleton = document.body.querySelector('[role="status"][aria-busy="true"]');
        expect(skeleton).not.toBeNull();

        // Fail initial request -> error alert with Retry button
        firstDeferred.resolve(
            new Response(JSON.stringify({ message: 'Forbidden token' }), {
                status: 403,
                headers: { 'content-type': 'application/json' },
            }),
        );
        await flush();
        await flush();

        const alert = document.body.querySelector('[role="alert"]');
        expect(alert?.textContent).toContain('Forbidden token');

        const retryBtn = Array.from(document.body.querySelectorAll('button')).find(
            (btn) => btn.textContent?.trim() === 'Retry',
        );
        expect(retryBtn).toBeDefined();
        retryBtn?.click();
        await flush();
        await flush();

        expect(fetchMock).toHaveBeenCalledTimes(2);
        expect(document.body.textContent).toContain('Project Title');
    });

    it('intercepts close button and Escape key when dirty guard is active until user confirms discard', async () => {
        const wrapper = track(
            mount(FormModal, {
                attachTo: document.body,
                props: {
                    open: true,
                    schema: makeModalSchema(),
                    title: 'Dirty Guard Dialog',
                },
            }),
        );
        await flush();

        // Make form dirty
        const input = document.body.querySelector('input[name="title"]') as HTMLInputElement;
        expect(input).not.toBeNull();
        input.value = 'Modified Title';
        input.dispatchEvent(new Event('input', { bubbles: true }));
        await flush();

        // Clicking Close button opens ConfirmModal instead of closing immediately
        const closeBtn = document.body.querySelector('button[aria-label="Close"]') as HTMLButtonElement;
        closeBtn.click();
        await flush();

        expect(wrapper.emitted('close')).toBeUndefined();
        expect(document.body.textContent).toContain('Unsaved changes');

        // Keep editing dismisses ConfirmModal and keeps form open
        const keepEditingBtn = Array.from(document.body.querySelectorAll('button')).find(
            (btn) => btn.textContent?.trim() === 'Keep editing',
        );
        keepEditingBtn?.click();
        await flush();
        expect(wrapper.emitted('close')).toBeUndefined();

        // Pressing Escape opens ConfirmModal again
        const dialog = document.body.querySelector('[data-slot="modal-content"]') as HTMLElement;
        dialog.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
        await flush();
        expect(document.body.textContent).toContain('Discard and close');
        expect(wrapper.emitted('close')).toBeUndefined();

        // Confirm discard closes modal
        const discardBtn = Array.from(document.body.querySelectorAll('button')).find(
            (btn) => btn.textContent?.trim() === 'Discard and close',
        );
        discardBtn?.click();
        await flush();

        expect(wrapper.emitted('update:open')?.[0]).toEqual([false]);
        expect(wrapper.emitted('close')).toHaveLength(1);
    });

    it('forwards shortcut-triggered and stacks action ConfirmModal cleanly above FormModal without closing parent on Escape', async () => {
        const base = makeModalSchema();
        const wrapper = track(
            mount(FormModal, {
                attachTo: document.body,
                props: {
                    open: true,
                    title: 'Confirmed Action Modal',
                    schema: makeModalSchema({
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
                            position: 'footer',
                            align: 'end',
                            items: [
                                {
                                    type: 'submit',
                                    name: 'submit',
                                    label: 'Save Project',
                                    loadingLabel: 'Saving...',
                                    variant: 'primary',
                                    icon: null,
                                    disabled: false,
                                    shortcut: 'Mod+Enter',
                                    conditions: { visible: null, disabled: null },
                                    confirm: {
                                        title: 'Save Project?',
                                        description: 'Confirm saving this project.',
                                        confirmLabel: 'Confirm Save',
                                        cancelLabel: 'Back',
                                        destructive: false,
                                    },
                                    url: null,
                                    postSubmit: 'close_and_refresh_parent',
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

        // Trigger Mod+Enter from input inside FormModal
        const input = document.body.querySelector('input[name="title"]') as HTMLInputElement;
        input.dispatchEvent(
            new KeyboardEvent('keydown', {
                key: 'Enter',
                ctrlKey: true,
                bubbles: true,
                cancelable: true,
            }),
        );
        await flush();

        expect(wrapper.emitted('shortcut-triggered')?.[0]).toEqual([
            { combo: 'Mod+Enter', action: 'submit' },
        ]);
        expect(document.body.textContent).toContain('Save Project?');
        expect(wrapper.emitted('close')).toBeUndefined();

        // Escape dismisses ONLY the top-most ConfirmModal — FormModal remains open
        const dialogs = document.body.querySelectorAll('[role="dialog"]');
        expect(dialogs).toHaveLength(2);
        const confirmDialog = dialogs[dialogs.length - 1] as HTMLElement;
        confirmDialog.dispatchEvent(
            new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }),
        );
        await flush();

        expect(document.body.querySelectorAll('[role="dialog"]')).toHaveLength(1);
        expect(document.body.textContent).not.toContain('Save Project?');
        expect(wrapper.emitted('close')).toBeUndefined();
    });

    it('routes implicit bare-Enter form submit inside FormModal through primary submit confirm guard', async () => {
        const postSpy = vi.spyOn(router, 'post').mockImplementation(() => {});
        try {
            const base = makeModalSchema();
            track(
                mount(FormModal, {
                    attachTo: document.body,
                    props: {
                        open: true,
                        title: 'Bare Enter Confirm Modal',
                        schema: makeModalSchema({
                            actions: {
                                position: 'footer',
                                align: 'end',
                                items: [
                                    {
                                        type: 'submit',
                                        name: 'submit',
                                        label: 'Save Project',
                                        loadingLabel: 'Saving...',
                                        variant: 'primary',
                                        icon: null,
                                        disabled: false,
                                        conditions: { visible: null, disabled: null },
                                        confirm: {
                                            title: 'Confirm Modal Save',
                                            description: 'Save changes to this project?',
                                            confirmLabel: 'Confirm Save',
                                            cancelLabel: 'Back',
                                            destructive: false,
                                        },
                                        url: null,
                                        postSubmit: 'close_and_refresh_parent',
                                        preserveFields: [],
                                        reloadOnly: [],
                                    },
                                ],
                            },
                            ui: { ...base.ui },
                        }),
                    },
                }),
            );
            await flush();

            const form = document.body.querySelector('form[data-form-id="edit-project-modal"]');
            expect(form).not.toBeNull();
            form?.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
            await flush();

            expect(postSpy).not.toHaveBeenCalled();
            expect(document.body.querySelectorAll('[role="dialog"]')).toHaveLength(2);
            expect(document.body.textContent).toContain('Confirm Modal Save');

            const backBtn = Array.from(document.body.querySelectorAll('button')).find(
                (btn) => btn.textContent?.trim() === 'Back',
            );
            backBtn?.click();
            await flush();

            expect(postSpy).not.toHaveBeenCalled();
            expect(document.body.querySelectorAll('[role="dialog"]')).toHaveLength(1);
        } finally {
            postSpy.mockRestore();
        }
    });
});
