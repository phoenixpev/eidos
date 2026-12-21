import { toValue, watch, type MaybeRefOrGetter } from 'vue';
import { evaluateCondition } from '../engine/evaluateCondition';
import { detectIsMac, matchesShortcut, parseShortcut } from '../engine/shortcuts';
import type { ActionSchema, FormBuilderRuntime, FormShortcutsConfig } from '../types';

export interface UseFormShortcutsOptions {
    target: MaybeRefOrGetter<HTMLElement | null | undefined>;
    runtime: FormBuilderRuntime;
    isMac?: boolean;
}

const DEFAULT_SHORTCUTS_CONFIG: FormShortcutsConfig = {
    enabled: true,
    submit: 'Mod+Enter',
    saveDraft: 'Mod+S',
    escape: 'auto',
};

function isDraftActionType(type: ActionSchema['type']): boolean {
    return type === 'save_draft' || type === 'discard_draft';
}

function isActionLoading(action: ActionSchema, runtime: FormBuilderRuntime): boolean {
    if (action.type === 'submit' || (action.type === 'custom' && action.url)) {
        return runtime.submitting.value;
    }
    if (isDraftActionType(action.type)) {
        return runtime.savingDraft.value;
    }
    if (action.type === 'next_step') {
        return runtime.validating.value;
    }
    return false;
}

function isActionVisible(action: ActionSchema, runtime: FormBuilderRuntime): boolean {
    const visibleSteps = runtime.visibleSteps.value;
    const isWizard = visibleSteps.length > 0;
    const isFinalStep = !isWizard || runtime.currentStepIndex.value >= visibleSteps.length - 1;

    if (isWizard) {
        if (action.type === 'next_step' && isFinalStep) {
            return false;
        }
        if (action.type === 'submit' && !isFinalStep) {
            return false;
        }
    }

    return evaluateCondition(
        action.conditions.visible,
        runtime.values,
        null,
        true,
        runtime.computedVariables.value,
    );
}

function isActionActionable(action: ActionSchema, runtime: FormBuilderRuntime): boolean {
    if (action.disabled) {
        return false;
    }
    if (!isActionVisible(action, runtime)) {
        return false;
    }
    if (
        evaluateCondition(
            action.conditions.disabled,
            runtime.values,
            null,
            false,
            runtime.computedVariables.value,
        )
    ) {
        return false;
    }
    if (isDraftActionType(action.type) && !runtime.schema.value.drafts.enabled) {
        return false;
    }

    const visibleSteps = runtime.visibleSteps.value;
    const isWizard = visibleSteps.length > 0;
    const isFinalStep = !isWizard || runtime.currentStepIndex.value >= visibleSteps.length - 1;

    if (action.type === 'previous_step' && runtime.currentStepIndex.value <= 0) {
        return false;
    }
    if (action.type === 'next_step' && isFinalStep) {
        return false;
    }
    if (isActionLoading(action, runtime)) {
        return false;
    }

    return true;
}

function findPrimaryAction(
    items: ActionSchema[],
    type: ActionSchema['type'],
    runtime: FormBuilderRuntime,
): ActionSchema | null {
    const visible = items.filter((item) => item.type === type && isActionVisible(item, runtime));
    if (visible.length === 0) {
        return null;
    }
    return visible.find((item) => item.variant === 'primary') ?? visible[0] ?? null;
}

function isBareEscapeShortcut(combo: string): boolean {
    const parsed = parseShortcut(combo);
    return (
        parsed !== null &&
        parsed.key === 'Escape' &&
        !parsed.mod &&
        !parsed.ctrl &&
        !parsed.meta &&
        !parsed.alt &&
        !parsed.shift
    );
}

function hasOpenInlineOverlay(event: KeyboardEvent): boolean {
    if (event.target instanceof Element && event.target.closest('[aria-expanded="true"]') !== null) {
        return true;
    }
    return typeof document !== 'undefined' && document.querySelector('[role="tooltip"]') !== null;
}

export function useFormShortcuts(options: UseFormShortcutsOptions): void {
    const { target, runtime } = options;

    function handleKeydown(event: KeyboardEvent): void {
        if (event.isComposing || event.keyCode === 229) {
            return;
        }
        if (event.defaultPrevented || event.repeat) {
            return;
        }

        const schema = runtime.schema.value;
        if (schema.mode === 'view') {
            return;
        }
        if (runtime.pendingConfirmAction.value !== null) {
            return;
        }

        const shortcuts = schema.ui.shortcuts ?? DEFAULT_SHORTCUTS_CONFIG;
        if (!shortcuts.enabled) {
            return;
        }

        const isMac = options.isMac ?? detectIsMac();
        const items = schema.actions.items;

        // 1. Explicit per-action shortcuts (respecting visibility, disabled, drafts.enabled, and confirm guards)
        for (const action of items) {
            if (!action.shortcut) {
                continue;
            }
            if (!matchesShortcut(event, action.shortcut, isMac)) {
                continue;
            }
            if (isDraftActionType(action.type) && !schema.drafts.enabled) {
                continue;
            }
            if (!isActionVisible(action, runtime)) {
                continue;
            }
            if (isBareEscapeShortcut(action.shortcut) && hasOpenInlineOverlay(event)) {
                return;
            }
            if (!isActionActionable(action, runtime)) {
                event.preventDefault();
                return;
            }
            event.preventDefault();
            runtime.emitEvent('shortcut-triggered', {
                combo: action.shortcut,
                action: action.name || action.type,
            });
            void runtime.requestAction(action);
            return;
        }

        // 2. Form-level submit / wizard next-step shortcut
        if (shortcuts.submit && matchesShortcut(event, shortcuts.submit, isMac)) {
            const visibleSteps = runtime.visibleSteps.value;
            const isWizard = visibleSteps.length > 0;
            const isFinalStep =
                !isWizard || runtime.currentStepIndex.value >= visibleSteps.length - 1;

            if (isWizard && !isFinalStep) {
                const nextAction = findPrimaryAction(items, 'next_step', runtime);
                if (nextAction) {
                    event.preventDefault();
                    if (!isActionActionable(nextAction, runtime)) {
                        return;
                    }
                    runtime.emitEvent('shortcut-triggered', {
                        combo: shortcuts.submit,
                        action: 'next_step',
                    });
                    void runtime.requestAction(nextAction);
                    return;
                }

                const hasAnyNextAction = items.some((item) => item.type === 'next_step');
                if (!hasAnyNextAction) {
                    event.preventDefault();
                    if (runtime.validating.value || runtime.submitting.value) {
                        return;
                    }
                    runtime.emitEvent('shortcut-triggered', {
                        combo: shortcuts.submit,
                        action: 'next_step',
                    });
                    void runtime.nextStep();
                }
                return;
            }

            const submitAction = findPrimaryAction(items, 'submit', runtime);
            if (submitAction) {
                event.preventDefault();
                if (!isActionActionable(submitAction, runtime)) {
                    return;
                }
                runtime.emitEvent('shortcut-triggered', {
                    combo: shortcuts.submit,
                    action: 'submit',
                });
                void runtime.requestAction(submitAction);
                return;
            }

            const hasAnySubmitAction = items.some((item) => item.type === 'submit');
            if (
                !hasAnySubmitAction &&
                schema.endpoint.url &&
                schema.mode !== 'filter' &&
                schema.mode !== 'conversational' &&
                (schema.mode === 'freeform' || items.length === 0)
            ) {
                event.preventDefault();
                if (runtime.submitting.value) {
                    return;
                }
                runtime.emitEvent('shortcut-triggered', {
                    combo: shortcuts.submit,
                    action: 'submit',
                });
                void runtime.submit();
            }
            return;
        }

        // 3. Form-level save-draft shortcut — preventDefault() ONLY when drafts.enabled === true
        if (shortcuts.saveDraft && matchesShortcut(event, shortcuts.saveDraft, isMac)) {
            if (!schema.drafts.enabled || schema.mode === 'filter') {
                return;
            }

            event.preventDefault();
            const saveDraftAction = findPrimaryAction(items, 'save_draft', runtime);
            if (saveDraftAction) {
                if (!isActionActionable(saveDraftAction, runtime)) {
                    return;
                }
                runtime.emitEvent('shortcut-triggered', {
                    combo: shortcuts.saveDraft,
                    action: 'save_draft',
                });
                void runtime.requestAction(saveDraftAction);
                return;
            }

            const hasAnySaveDraftAction = items.some((item) => item.type === 'save_draft');
            if (!hasAnySaveDraftAction && !runtime.savingDraft.value) {
                runtime.emitEvent('shortcut-triggered', {
                    combo: shortcuts.saveDraft,
                    action: 'save_draft',
                });
                void runtime.saveDraft();
            }
            return;
        }

        // 4. Form-level escape shortcut — 'auto' and false delegate completely to Reka UI
        if (shortcuts.escape === 'cancel' && matchesShortcut(event, 'Escape', isMac)) {
            if (hasOpenInlineOverlay(event)) {
                return;
            }
            const cancelAction = findPrimaryAction(items, 'cancel', runtime);
            if (cancelAction && isActionActionable(cancelAction, runtime)) {
                event.preventDefault();
                runtime.emitEvent('shortcut-triggered', {
                    combo: 'Escape',
                    action: 'cancel',
                });
                void runtime.requestAction(cancelAction);
            }
        }
    }

    // Bind strictly to the owning <form> element — never window or document.
    watch(
        () => toValue(target),
        (el, _prev, onCleanup) => {
            if (!el) {
                return;
            }
            el.addEventListener('keydown', handleKeydown);
            onCleanup(() => {
                el.removeEventListener('keydown', handleKeydown);
            });
        },
        { immediate: true },
    );
}
