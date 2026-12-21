import { computed, effectScope, shallowRef } from 'vue';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { useFormShortcuts } from '@/composables/useFormShortcuts';
import type { ActionSchema, FormBuilderRuntime, FormSchema, StepRuntimeState } from '@/types';

function makeAction(overrides: Partial<ActionSchema> = {}): ActionSchema {
    return {
        type: 'submit',
        name: 'submit',
        label: 'Save',
        loadingLabel: 'Saving...',
        variant: 'primary',
        icon: null,
        disabled: false,
        shortcut: null,
        conditions: { visible: null, disabled: null },
        confirm: null,
        url: null,
        postSubmit: 'redirect',
        preserveFields: [],
        reloadOnly: [],
        ...overrides,
    };
}

function makeSchema(overrides: Partial<FormSchema> = {}): FormSchema {
    return {
        id: 'shortcut-form',
        version: 1,
        contextToken: 'tok_sc',
        errorBag: 'shortcut-form',
        mode: 'single_page',
        endpoint: { url: '/save', method: 'POST' },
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
            shortcuts: {
                enabled: true,
                submit: 'Mod+Enter',
                saveDraft: 'Mod+S',
                escape: 'auto',
            },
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
        initialValues: {},
        readOnlyValues: {},
        deprecatedFields: {},
        schema: [],
        actions: {
            position: 'footer',
            align: 'end',
            items: [makeAction()],
        },
        ...overrides,
    };
}

function makeMockRuntime(
    schemaInput: FormSchema,
    overrides: Partial<{
        values: Record<string, unknown>;
        submitting: boolean;
        validating: boolean;
        savingDraft: boolean;
        visibleSteps: StepRuntimeState[];
        currentStepIndex: number;
        pendingConfirmAction: ActionSchema | null;
    }> = {},
) {
    const schema = shallowRef<FormSchema>(schemaInput);
    const submitting = shallowRef(overrides.submitting ?? false);
    const validating = shallowRef(overrides.validating ?? false);
    const savingDraft = shallowRef(overrides.savingDraft ?? false);
    const visibleSteps = shallowRef<StepRuntimeState[]>(overrides.visibleSteps ?? []);
    const currentStepIndex = shallowRef<number>(overrides.currentStepIndex ?? -1);
    const pendingConfirmAction = shallowRef<ActionSchema | null>(
        overrides.pendingConfirmAction ?? null,
    );

    const requestAction = vi.fn(async (_action: ActionSchema) => {});
    const submit = vi.fn(async () => {});
    const nextStep = vi.fn(async () => true);
    const saveDraft = vi.fn(async () => null);
    const emitEvent = vi.fn();

    const runtime = {
        schema,
        values: overrides.values ?? {},
        computedVariables: computed<Record<string, unknown>>(() => ({})),
        submitting,
        validating,
        savingDraft,
        visibleSteps,
        currentStepIndex,
        pendingConfirmAction,
        requestAction,
        submit,
        nextStep,
        saveDraft,
        emitEvent,
    } as unknown as FormBuilderRuntime;

    return {
        runtime,
        schema,
        submitting,
        validating,
        savingDraft,
        visibleSteps,
        currentStepIndex,
        pendingConfirmAction,
        requestAction,
        submit,
        nextStep,
        saveDraft,
        emitEvent,
    };
}

function dispatchKey(el: HTMLElement, init: KeyboardEventInit): KeyboardEvent {
    const event = new KeyboardEvent('keydown', {
        bubbles: true,
        cancelable: true,
        ...init,
    });
    el.dispatchEvent(event);
    return event;
}

describe('useFormShortcuts', () => {
    const scopes: Array<{ stop: () => void }> = [];

    function trackScope<T extends { stop: () => void }>(scope: T): T {
        scopes.push(scope);
        return scope;
    }

    afterEach(() => {
        scopes.splice(0).forEach((scope) => scope.stop());
        document.body.innerHTML = '';
        vi.restoreAllMocks();
    });

    it('attaches keydown listener strictly to the form root element — never window or document', () => {
        const winAdd = vi.spyOn(window, 'addEventListener');
        const docAdd = vi.spyOn(document, 'addEventListener');
        const form = document.createElement('form');
        const formAdd = vi.spyOn(form, 'addEventListener');
        const formRemove = vi.spyOn(form, 'removeEventListener');
        document.body.appendChild(form);

        const mock = makeMockRuntime(makeSchema());
        const scope = trackScope(effectScope());
        scope.run(() => {
            useFormShortcuts({ target: form, runtime: mock.runtime, isMac: false });
        });

        expect(formAdd).toHaveBeenCalledWith('keydown', expect.any(Function));
        expect(winAdd).not.toHaveBeenCalledWith('keydown', expect.any(Function));
        expect(docAdd).not.toHaveBeenCalledWith('keydown', expect.any(Function));

        scope.stop();
        expect(formRemove).toHaveBeenCalledWith('keydown', expect.any(Function));
    });

    it('swaps and detaches listeners cleanly when the target ref changes', async () => {
        const formA = document.createElement('form');
        const formB = document.createElement('form');
        document.body.append(formA, formB);

        const target = shallowRef<HTMLFormElement | null>(formA);
        const mock = makeMockRuntime(makeSchema());
        const scope = trackScope(effectScope());
        scope.run(() => {
            useFormShortcuts({ target, runtime: mock.runtime, isMac: false });
        });

        dispatchKey(formA, { key: 'Enter', ctrlKey: true });
        expect(mock.requestAction).toHaveBeenCalledTimes(1);

        target.value = formB;
        await Promise.resolve();

        dispatchKey(formA, { key: 'Enter', ctrlKey: true });
        expect(mock.requestAction).toHaveBeenCalledTimes(1);

        dispatchKey(formB, { key: 'Enter', ctrlKey: true });
        expect(mock.requestAction).toHaveBeenCalledTimes(2);
    });

    it('ignores isComposing, keyCode 229, defaultPrevented, repeat, mode=view, shortcuts.enabled=false, and active pendingConfirmAction', () => {
        const form = document.createElement('form');
        document.body.appendChild(form);

        const mock = makeMockRuntime(makeSchema());
        const scope = trackScope(effectScope());
        scope.run(() => {
            useFormShortcuts({ target: form, runtime: mock.runtime, isMac: false });
        });

        // isComposing
        const composing = dispatchKey(form, { key: 'Enter', ctrlKey: true, isComposing: true });
        expect(composing.defaultPrevented).toBe(false);

        // keyCode 229 (Safari IME)
        const ime229 = new KeyboardEvent('keydown', {
            key: 'Enter',
            ctrlKey: true,
            keyCode: 229,
            bubbles: true,
            cancelable: true,
        });
        form.dispatchEvent(ime229);
        expect(ime229.defaultPrevented).toBe(false);

        // repeat
        const repeated = dispatchKey(form, { key: 'Enter', ctrlKey: true, repeat: true });
        expect(repeated.defaultPrevented).toBe(false);

        // defaultPrevented
        const prevented = new KeyboardEvent('keydown', {
            key: 'Enter',
            ctrlKey: true,
            bubbles: true,
            cancelable: true,
        });
        prevented.preventDefault();
        form.dispatchEvent(prevented);

        // mode === 'view'
        mock.schema.value = makeSchema({ mode: 'view' });
        const viewEvt = dispatchKey(form, { key: 'Enter', ctrlKey: true });
        expect(viewEvt.defaultPrevented).toBe(false);

        // shortcuts.enabled === false
        mock.schema.value = makeSchema({
            ui: {
                ...makeSchema().ui,
                shortcuts: {
                    enabled: false,
                    submit: 'Mod+Enter',
                    saveDraft: 'Mod+S',
                    escape: 'auto',
                },
            },
        });
        const disabledEvt = dispatchKey(form, { key: 'Enter', ctrlKey: true });
        expect(disabledEvt.defaultPrevented).toBe(false);

        // pendingConfirmAction already open
        mock.schema.value = makeSchema();
        mock.pendingConfirmAction.value = makeAction();
        const pendingEvt = dispatchKey(form, { key: 'Enter', ctrlKey: true });
        expect(pendingEvt.defaultPrevented).toBe(false);

        expect(mock.requestAction).not.toHaveBeenCalled();
        expect(mock.emitEvent).not.toHaveBeenCalled();
    });

    it('calls preventDefault() on Mod+S ONLY when drafts.enabled === true', () => {
        const form = document.createElement('form');
        document.body.appendChild(form);

        const mock = makeMockRuntime(makeSchema());
        const scope = trackScope(effectScope());
        scope.run(() => {
            useFormShortcuts({ target: form, runtime: mock.runtime, isMac: false });
        });

        // drafts.enabled === false -> browser default allowed
        const noDraftEvt = dispatchKey(form, { key: 's', ctrlKey: true });
        expect(noDraftEvt.defaultPrevented).toBe(false);
        expect(mock.saveDraft).not.toHaveBeenCalled();
        expect(mock.emitEvent).not.toHaveBeenCalled();

        // Explicit save_draft action with shortcut while drafts.enabled === false -> still NOT prevented
        mock.schema.value = makeSchema({
            actions: {
                position: 'footer',
                align: 'end',
                items: [
                    makeAction({
                        type: 'save_draft',
                        name: 'save_draft',
                        shortcut: 'Mod+Shift+S',
                    }),
                ],
            },
        });
        const explicitNoDraftEvt = dispatchKey(form, {
            key: 's',
            ctrlKey: true,
            shiftKey: true,
        });
        expect(explicitNoDraftEvt.defaultPrevented).toBe(false);

        // drafts.enabled === true without explicit save_draft action -> preventDefault + runtime.saveDraft()
        mock.schema.value = makeSchema({
            drafts: {
                enabled: true,
                activeDraftId: null,
                endpoint: '/drafts',
                availableDrafts: [],
            },
        });
        const draftEvt = dispatchKey(form, { key: 's', ctrlKey: true });
        expect(draftEvt.defaultPrevented).toBe(true);
        expect(mock.saveDraft).toHaveBeenCalledTimes(1);
        expect(mock.emitEvent).toHaveBeenCalledWith('shortcut-triggered', {
            combo: 'Mod+S',
            action: 'save_draft',
        });

        // While already saving draft -> still preventDefault, no duplicate call
        mock.savingDraft.value = true;
        const busyDraftEvt = dispatchKey(form, { key: 's', ctrlKey: true });
        expect(busyDraftEvt.defaultPrevented).toBe(true);
        expect(mock.saveDraft).toHaveBeenCalledTimes(1);

        // Explicit save_draft action routes through requestAction (honoring confirm dialog)
        mock.savingDraft.value = false;
        const saveDraftAction = makeAction({
            type: 'save_draft',
            name: 'draft_btn',
            confirm: {
                title: 'Save?',
                description: 'Overwrite draft?',
                confirmLabel: 'Save',
                cancelLabel: 'Cancel',
                destructive: false,
            },
        });
        mock.schema.value = makeSchema({
            drafts: {
                enabled: true,
                activeDraftId: null,
                endpoint: '/drafts',
                availableDrafts: [],
            },
            actions: {
                position: 'footer',
                align: 'end',
                items: [saveDraftAction],
            },
        });
        const actionDraftEvt = dispatchKey(form, { key: 's', ctrlKey: true });
        expect(actionDraftEvt.defaultPrevented).toBe(true);
        expect(mock.requestAction).toHaveBeenCalledWith(saveDraftAction);
    });

    it('advances wizard step on non-final step and submits primary action on final step via requestAction', () => {
        const form = document.createElement('form');
        document.body.appendChild(form);

        const nextAction = makeAction({ type: 'next_step', name: 'next_step', label: 'Next' });
        const secondarySubmit = makeAction({
            type: 'submit',
            name: 'save_continue',
            variant: 'secondary',
        });
        const primarySubmit = makeAction({
            type: 'submit',
            name: 'publish',
            variant: 'primary',
            confirm: {
                title: 'Publish?',
                description: 'Proceed to publish.',
                confirmLabel: 'Publish',
                cancelLabel: 'Cancel',
                destructive: false,
            },
        });

        const steps: StepRuntimeState[] = [
            {
                name: 'step_1',
                label: 'One',
                index: 0,
                visible: true,
                status: 'active',
                errorCount: 0,
                skippable: false,
                optional: false,
            },
            {
                name: 'step_2',
                label: 'Two',
                index: 1,
                visible: true,
                status: 'incomplete',
                errorCount: 0,
                skippable: false,
                optional: false,
            },
        ];

        const mock = makeMockRuntime(
            makeSchema({
                mode: 'multi_step',
                actions: {
                    position: 'footer',
                    align: 'end',
                    items: [nextAction, secondarySubmit, primarySubmit],
                },
            }),
            { visibleSteps: steps, currentStepIndex: 0 },
        );

        const scope = trackScope(effectScope());
        scope.run(() => {
            useFormShortcuts({ target: form, runtime: mock.runtime, isMac: true });
        });

        // Non-final step -> triggers next_step on Meta+Enter
        const stepEvt = dispatchKey(form, { key: 'Enter', metaKey: true });
        expect(stepEvt.defaultPrevented).toBe(true);
        expect(mock.requestAction).toHaveBeenLastCalledWith(nextAction);
        expect(mock.emitEvent).toHaveBeenLastCalledWith('shortcut-triggered', {
            combo: 'Mod+Enter',
            action: 'next_step',
        });

        // Final step -> selects primary submit action via requestAction (never bypassing confirm)
        mock.currentStepIndex.value = 1;
        const submitEvt = dispatchKey(form, { key: 'Enter', metaKey: true });
        expect(submitEvt.defaultPrevented).toBe(true);
        expect(mock.requestAction).toHaveBeenLastCalledWith(primarySubmit);
        expect(mock.submit).not.toHaveBeenCalled();
    });

    it('supports implicit wizard nextStep() when no explicit next_step action is configured', () => {
        const form = document.createElement('form');
        document.body.appendChild(form);

        const steps: StepRuntimeState[] = [
            {
                name: 'step_1',
                label: 'One',
                index: 0,
                visible: true,
                status: 'active',
                errorCount: 0,
                skippable: false,
                optional: false,
            },
            {
                name: 'step_2',
                label: 'Two',
                index: 1,
                visible: true,
                status: 'incomplete',
                errorCount: 0,
                skippable: false,
                optional: false,
            },
        ];

        const mock = makeMockRuntime(
            makeSchema({
                mode: 'multi_step',
                actions: { position: 'footer', align: 'end', items: [] },
            }),
            { visibleSteps: steps, currentStepIndex: 0 },
        );

        const scope = trackScope(effectScope());
        scope.run(() => {
            useFormShortcuts({ target: form, runtime: mock.runtime, isMac: false });
        });

        const evt = dispatchKey(form, { key: 'Enter', ctrlKey: true });
        expect(evt.defaultPrevented).toBe(true);
        expect(mock.nextStep).toHaveBeenCalledTimes(1);
    });

    it('does not bypass a disabled submit action and handles textarea Mod+Enter without blocking plain Enter', () => {
        const form = document.createElement('form');
        const textarea = document.createElement('textarea');
        form.appendChild(textarea);
        document.body.appendChild(form);

        const mock = makeMockRuntime(
            makeSchema({
                actions: {
                    position: 'footer',
                    align: 'end',
                    items: [makeAction({ disabled: true })],
                },
            }),
        );

        const scope = trackScope(effectScope());
        scope.run(() => {
            useFormShortcuts({ target: form, runtime: mock.runtime, isMac: false });
        });

        // Disabled submit action must not trigger submit
        dispatchKey(textarea, { key: 'Enter', ctrlKey: true });
        expect(mock.requestAction).not.toHaveBeenCalled();
        expect(mock.submit).not.toHaveBeenCalled();

        // Plain Enter in textarea must not be prevented
        mock.schema.value = makeSchema();
        const plainEnter = dispatchKey(textarea, { key: 'Enter' });
        expect(plainEnter.defaultPrevented).toBe(false);
        expect(mock.requestAction).not.toHaveBeenCalled();

        // Mod+Enter inside textarea submits
        const modEnter = dispatchKey(textarea, { key: 'Enter', ctrlKey: true });
        expect(modEnter.defaultPrevented).toBe(true);
        expect(mock.requestAction).toHaveBeenCalledTimes(1);
    });

    it('handles explicit per-action shortcuts and escape="cancel" without hijacking escape="auto" or false', () => {
        const form = document.createElement('form');
        document.body.appendChild(form);

        const customAction = makeAction({
            type: 'custom',
            name: 'archive',
            label: 'Archive',
            shortcut: 'Alt+A',
            url: '/archive',
        });
        const cancelAction = makeAction({
            type: 'cancel',
            name: 'cancel',
            label: 'Cancel',
        });

        const mock = makeMockRuntime(
            makeSchema({
                actions: {
                    position: 'footer',
                    align: 'end',
                    items: [customAction, cancelAction],
                },
            }),
        );

        const scope = trackScope(effectScope());
        scope.run(() => {
            useFormShortcuts({ target: form, runtime: mock.runtime, isMac: false });
        });

        // Explicit per-action shortcut fires
        const altA = dispatchKey(form, { key: 'a', altKey: true });
        expect(altA.defaultPrevented).toBe(true);
        expect(mock.requestAction).toHaveBeenCalledWith(customAction);
        expect(mock.emitEvent).toHaveBeenCalledWith('shortcut-triggered', {
            combo: 'Alt+A',
            action: 'archive',
        });

        // escape='auto' ignores Escape
        const autoEsc = dispatchKey(form, { key: 'Escape' });
        expect(autoEsc.defaultPrevented).toBe(false);

        // escape=false ignores Escape
        mock.schema.value = makeSchema({
            ui: {
                ...makeSchema().ui,
                shortcuts: {
                    enabled: true,
                    submit: 'Mod+Enter',
                    saveDraft: 'Mod+S',
                    escape: false,
                },
            },
            actions: { position: 'footer', align: 'end', items: [cancelAction] },
        });
        const falseEsc = dispatchKey(form, { key: 'Escape' });
        expect(falseEsc.defaultPrevented).toBe(false);

        // escape='cancel' fires enabled cancel action
        mock.schema.value = makeSchema({
            ui: {
                ...makeSchema().ui,
                shortcuts: {
                    enabled: true,
                    submit: 'Mod+Enter',
                    saveDraft: 'Mod+S',
                    escape: 'cancel',
                },
            },
            actions: { position: 'footer', align: 'end', items: [cancelAction] },
        });
        const cancelEsc = dispatchKey(form, { key: 'Escape' });
        expect(cancelEsc.defaultPrevented).toBe(true);
        expect(mock.requestAction).toHaveBeenLastCalledWith(cancelAction);
        expect(mock.emitEvent).toHaveBeenLastCalledWith('shortcut-triggered', {
            combo: 'Escape',
            action: 'cancel',
        });
    });

    it('isolates co-mounted forms so Mod+Enter only triggers the focused form', () => {
        const formA = document.createElement('form');
        const inputA = document.createElement('input');
        formA.appendChild(inputA);

        const formB = document.createElement('form');
        const inputB = document.createElement('input');
        formB.appendChild(inputB);

        document.body.append(formA, formB);

        const mockA = makeMockRuntime(makeSchema({ id: 'form-a' }));
        const mockB = makeMockRuntime(makeSchema({ id: 'form-b' }));

        const scope = trackScope(effectScope());
        scope.run(() => {
            useFormShortcuts({ target: formA, runtime: mockA.runtime, isMac: false });
            useFormShortcuts({ target: formB, runtime: mockB.runtime, isMac: false });
        });

        dispatchKey(inputA, { key: 'Enter', ctrlKey: true });
        expect(mockA.requestAction).toHaveBeenCalledTimes(1);
        expect(mockB.requestAction).not.toHaveBeenCalled();

        dispatchKey(inputB, { key: 'Enter', ctrlKey: true });
        expect(mockA.requestAction).toHaveBeenCalledTimes(1);
        expect(mockB.requestAction).toHaveBeenCalledTimes(1);
    });

    it('prevents default and does not fall through when a visible explicit shortcut is disabled or loading', () => {
        const form = document.createElement('form');
        document.body.appendChild(form);

        const disabledSubmit = makeAction({
            type: 'submit',
            name: 'disabled_submit',
            shortcut: 'Mod+Enter',
            disabled: true,
        });
        const fallbackCustom = makeAction({
            type: 'custom',
            name: 'fallback_custom',
            shortcut: 'Mod+Enter',
            disabled: false,
            url: null,
        });

        const mock = makeMockRuntime(
            makeSchema({
                actions: {
                    position: 'footer',
                    align: 'end',
                    items: [disabledSubmit, fallbackCustom],
                },
            }),
        );

        const scope = trackScope(effectScope());
        scope.run(() => {
            useFormShortcuts({ target: form, runtime: mock.runtime, isMac: false });
        });

        // Disabled visible explicit shortcut prevents default and blocks fallthrough
        const disabledEvt = dispatchKey(form, { key: 'Enter', ctrlKey: true });
        expect(disabledEvt.defaultPrevented).toBe(true);
        expect(mock.requestAction).not.toHaveBeenCalled();
        expect(mock.submit).not.toHaveBeenCalled();
        expect(mock.emitEvent).not.toHaveBeenCalled();

        // Loading visible explicit shortcut also prevents default and blocks fallthrough
        mock.schema.value = makeSchema({
            actions: {
                position: 'footer',
                align: 'end',
                items: [{ ...disabledSubmit, disabled: false }, fallbackCustom],
            },
        });
        mock.submitting.value = true;
        const loadingEvt = dispatchKey(form, { key: 'Enter', ctrlKey: true });
        expect(loadingEvt.defaultPrevented).toBe(true);
        expect(mock.requestAction).not.toHaveBeenCalled();
        expect(mock.emitEvent).not.toHaveBeenCalled();

        // Hidden explicit shortcut still allows a later visible matching action to run
        mock.submitting.value = false;
        mock.schema.value = makeSchema({
            actions: {
                position: 'footer',
                align: 'end',
                items: [
                    {
                        ...disabledSubmit,
                        disabled: false,
                        conditions: {
                            visible: { field: 'show', op: 'equals', value: true },
                            disabled: null,
                        },
                    },
                    fallbackCustom,
                ],
            },
        });
        const hiddenEvt = dispatchKey(form, { key: 'Enter', ctrlKey: true });
        expect(hiddenEvt.defaultPrevented).toBe(true);
        expect(mock.requestAction).toHaveBeenCalledTimes(1);
        expect(mock.requestAction).toHaveBeenCalledWith(fallbackCustom);
    });

    it('bails out of Escape shortcuts without preventDefault when an inline overlay is open', () => {
        const form = document.createElement('form');
        const expandedTrigger = document.createElement('button');
        expandedTrigger.setAttribute('aria-expanded', 'true');
        const input = document.createElement('input');
        form.append(expandedTrigger, input);
        document.body.appendChild(form);

        const cancelAction = makeAction({
            type: 'cancel',
            name: 'cancel',
            label: 'Cancel',
        });

        const mock = makeMockRuntime(
            makeSchema({
                ui: {
                    ...makeSchema().ui,
                    shortcuts: {
                        enabled: true,
                        submit: 'Mod+Enter',
                        saveDraft: 'Mod+S',
                        escape: 'cancel',
                    },
                },
                actions: {
                    position: 'footer',
                    align: 'end',
                    items: [cancelAction],
                },
            }),
        );

        const scope = trackScope(effectScope());
        scope.run(() => {
            useFormShortcuts({ target: form, runtime: mock.runtime, isMac: false });
        });

        // Block 4 (escape: 'cancel'): open aria-expanded trigger
        const expandedCancelEvt = dispatchKey(expandedTrigger, { key: 'Escape' });
        expect(expandedCancelEvt.defaultPrevented).toBe(false);
        expect(mock.requestAction).not.toHaveBeenCalled();

        // Block 4 (escape: 'cancel'): open tooltip portal in document.body
        const tooltip = document.createElement('div');
        tooltip.setAttribute('role', 'tooltip');
        document.body.appendChild(tooltip);
        const tooltipCancelEvt = dispatchKey(input, { key: 'Escape' });
        expect(tooltipCancelEvt.defaultPrevented).toBe(false);
        expect(mock.requestAction).not.toHaveBeenCalled();
        tooltip.remove();

        // Explicit Escape shortcut (Block 1): open aria-expanded trigger and open tooltip
        const explicitEscape = makeAction({
            type: 'custom',
            name: 'dismiss',
            label: 'Dismiss',
            shortcut: 'Escape',
            url: null,
        });
        mock.schema.value = makeSchema({
            ui: {
                ...makeSchema().ui,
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
                items: [explicitEscape],
            },
        });

        const expandedExplicitEvt = dispatchKey(expandedTrigger, { key: 'Escape' });
        expect(expandedExplicitEvt.defaultPrevented).toBe(false);
        expect(mock.requestAction).not.toHaveBeenCalled();

        const tooltip2 = document.createElement('div');
        tooltip2.setAttribute('role', 'tooltip');
        document.body.appendChild(tooltip2);
        const tooltipExplicitEvt = dispatchKey(input, { key: 'Escape' });
        expect(tooltipExplicitEvt.defaultPrevented).toBe(false);
        expect(mock.requestAction).not.toHaveBeenCalled();
        tooltip2.remove();

        // Without inline overlays, explicit Escape fires normally
        const bareExplicitEvt = dispatchKey(input, { key: 'Escape' });
        expect(bareExplicitEvt.defaultPrevented).toBe(true);
        expect(mock.requestAction).toHaveBeenCalledTimes(1);
        expect(mock.requestAction).toHaveBeenCalledWith(explicitEscape);
    });
});
