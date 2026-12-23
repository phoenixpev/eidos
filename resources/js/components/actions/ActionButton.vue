<script setup lang="ts">
import { computed, shallowRef, watch } from 'vue';
import {
    useFormBuilderRegistry,
    useOptionalFormRuntime,
} from '../../composables/context';
import { cn } from '../../engine/cn';
import { evaluateCondition } from '../../engine/evaluateCondition';
import { toAriaKeyShortcuts } from '../../engine/shortcuts';
import { ACTION_VARIANT_CLASSES } from '../../engine/theme';
import { ENGINE_VERSION } from '../../engine/version';
import { DATA_SLOT } from '../../registry/constants';
import type { ActionSchema, RepeaterRowScope } from '../../types';
import ConfirmModal from './ConfirmModal.vue';

const {
    action,
    disabled = false,
    loading = false,
    parentVisible = true,
    parentDisabled = false,
    rowScope = null,
} = defineProps<{
    action: ActionSchema;
    disabled?: boolean;
    loading?: boolean;
    parentVisible?: boolean;
    parentDisabled?: boolean;
    rowScope?: RepeaterRowScope | null;
}>();

const emit = defineEmits<{
    trigger: [action: ActionSchema];
}>();

const runtime = useOptionalFormRuntime();
const registry = useFormBuilderRegistry();
const confirmOpen = shallowRef(false);

const stateValues = computed<Record<string, unknown>>(() => runtime?.values ?? {});
const computedVariables = computed<Record<string, unknown>>(
    () => runtime?.computedVariables.value ?? {},
);

const isWizard = computed<boolean>(() =>
    Boolean(runtime && runtime.visibleSteps.value.length > 0),
);

const isFinalWizardStep = computed<boolean>(() => {
    if (!runtime || runtime.visibleSteps.value.length === 0) {
        return true;
    }
    return runtime.currentStepIndex.value >= runtime.visibleSteps.value.length - 1;
});

const isV2Engine = computed<boolean>(
    () => runtime?.schema.value.engine?.version === ENGINE_VERSION,
);

const isVisible = computed<boolean>(() => {
    if (!parentVisible) {
        return false;
    }
    if (isWizard.value && runtime) {
        if (
            runtime.earlyEnd.value !== null &&
            (action.type === 'next_step' || action.type === 'previous_step')
        ) {
            return false;
        }
        if (action.type === 'next_step' && isFinalWizardStep.value) {
            return false;
        }
        if (action.type === 'submit' && !isFinalWizardStep.value) {
            return false;
        }
    }
    if (
        action.type === 'resume_later' &&
        runtime &&
        runtime.schema.value.guestResume?.enabled !== true
    ) {
        return false;
    }
    if (isV2Engine.value && action.conditions.visible) {
        if (runtime?.conditions) {
            return runtime.conditions.evaluate(action.conditions.visible, true, rowScope);
        }
        const evalCtx = runtime?.evaluationContext?.(rowScope);
        if (evalCtx) {
            return evaluateCondition(action.conditions.visible, evalCtx);
        }
    }
    return evaluateCondition(
        action.conditions.visible,
        stateValues.value,
        rowScope,
        true,
        computedVariables.value,
    );
});

watch(isVisible, (visible) => {
    if (!visible && confirmOpen.value) {
        confirmOpen.value = false;
    }
});

const isRuntimeLoading = computed<boolean>(() => {
    if (loading) {
        return true;
    }
    if (!runtime) {
        return false;
    }
    if (action.type === 'submit' || (action.type === 'custom' && action.url)) {
        return runtime.submitting.value;
    }
    if (action.type === 'save_draft' || action.type === 'discard_draft') {
        return runtime.savingDraft.value;
    }
    if (action.type === 'next_step') {
        return runtime.validating.value;
    }
    if (action.type === 'resume_later') {
        return runtime.guestResume?.status.value === 'sending';
    }
    return false;
});

const isStepBoundaryDisabled = computed<boolean>(() => {
    if (!runtime) {
        return false;
    }
    if (action.type === 'previous_step') {
        return runtime.currentStepIndex.value <= 0;
    }
    if (action.type === 'next_step') {
        const lastIndex = runtime.visibleSteps.value.length - 1;
        return lastIndex >= 0 && runtime.currentStepIndex.value >= lastIndex;
    }
    if (action.type === 'submit' && isWizard.value) {
        return !isFinalWizardStep.value;
    }
    return false;
});

const effectiveDisabled = computed<boolean>(() => {
    if (disabled || parentDisabled || action.disabled || isRuntimeLoading.value) {
        return true;
    }
    if (isStepBoundaryDisabled.value) {
        return true;
    }
    if (isV2Engine.value && action.conditions.disabled) {
        if (runtime?.conditions) {
            return runtime.conditions.evaluate(action.conditions.disabled, false, rowScope);
        }
        const evalCtx = runtime?.evaluationContext?.(rowScope);
        if (evalCtx) {
            return evaluateCondition(action.conditions.disabled, evalCtx);
        }
    }
    return evaluateCondition(
        action.conditions.disabled,
        stateValues.value,
        rowScope,
        false,
        computedVariables.value,
    );
});

const customComponent = computed(() => {
    return registry.resolveAction(action.name) ?? registry.resolveAction(action.type);
});

const iconComponent = computed(() => registry.resolveIcon(action.icon));
const loaderIcon = computed(() => registry.resolveIcon('loader-circle'));

const buttonType = computed<'submit' | 'button'>(() => {
    if (action.type === 'submit' && !action.confirm) {
        return 'submit';
    }
    return 'button';
});

const displayLabel = computed<string>(() => {
    if (isRuntimeLoading.value && action.loadingLabel) {
        return action.loadingLabel;
    }
    return action.label;
});

const dataState = computed<string | undefined>(() => {
    if (isRuntimeLoading.value) {
        return 'loading';
    }
    if (effectiveDisabled.value) {
        return 'disabled';
    }
    return undefined;
});

const buttonClasses = computed<string>(() =>
    cn(
        'inline-flex items-center justify-center gap-2 rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium fb-touch-target',
        'motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2',
        'disabled:cursor-not-allowed disabled:opacity-50 aria-disabled:cursor-not-allowed aria-disabled:opacity-50',
        ACTION_VARIANT_CLASSES[action.variant] ?? ACTION_VARIANT_CLASSES.secondary,
    ),
);

const ariaKeyShortcuts = computed<string | undefined>(() => {
    if (!action.shortcut) {
        return undefined;
    }
    if (runtime?.schema.value.mode === 'view') {
        return undefined;
    }
    if (runtime && !(runtime.schema.value.ui.shortcuts?.enabled ?? true)) {
        return undefined;
    }
    if (
        runtime &&
        (action.type === 'save_draft' || action.type === 'discard_draft') &&
        !runtime.schema.value.drafts.enabled
    ) {
        return undefined;
    }
    const formatted = toAriaKeyShortcuts(action.shortcut);
    return formatted || undefined;
});

async function runStandaloneAction(): Promise<void> {
    emit('trigger', action);
}

function triggerAction(): void {
    if (runtime) {
        void runtime.requestAction(action, {
            onConfirmed: () => emit('trigger', action),
        });
        return;
    }
    if (action.confirm) {
        confirmOpen.value = true;
        return;
    }
    void runStandaloneAction();
}

function handleClick(event: MouseEvent): void {
    if (effectiveDisabled.value) {
        event.preventDefault();
        return;
    }
    // Always prevent default submit so the exact ActionSchema (name, url, postSubmit, confirm)
    // is routed through runtime.requestAction() instead of a generic form submit.
    if (runtime || action.confirm) {
        event.preventDefault();
    }
    triggerAction();
}

function handleCustomTrigger(): void {
    if (effectiveDisabled.value) {
        return;
    }
    triggerAction();
}

async function handleConfirmed(): Promise<void> {
    try {
        await runStandaloneAction();
    } finally {
        confirmOpen.value = false;
    }
}
</script>

<template>
    <template v-if="isVisible">
        <component
            :is="customComponent"
            v-if="customComponent"
            :action="action"
            :disabled="effectiveDisabled"
            :loading="isRuntimeLoading"
            :aria-keyshortcuts="ariaKeyShortcuts"
            :data-slot="DATA_SLOT.actionButton"
            :data-form-action="action.name"
            :data-state="dataState"
            @trigger="handleCustomTrigger"
        />

        <button
            v-else
            :type="buttonType"
            :disabled="effectiveDisabled"
            :aria-busy="isRuntimeLoading ? 'true' : undefined"
            :aria-keyshortcuts="ariaKeyShortcuts"
            :data-slot="DATA_SLOT.actionButton"
            :data-form-action="action.name"
            :data-state="dataState"
            :class="buttonClasses"
            @click="handleClick"
        >
            <component
                :is="loaderIcon"
                v-if="isRuntimeLoading && loaderIcon"
                class="size-4 shrink-0 motion-safe:animate-spin"
                aria-hidden="true"
            />
            <svg
                v-else-if="isRuntimeLoading"
                class="size-4 shrink-0 motion-safe:animate-spin"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
                aria-hidden="true"
            >
                <circle cx="12" cy="12" r="9" class="opacity-25" />
                <path d="M21 12a9 9 0 0 0-9-9" stroke-linecap="round" />
            </svg>
            <component
                :is="iconComponent"
                v-else-if="iconComponent"
                class="size-4 shrink-0"
                aria-hidden="true"
            />
            <span>{{ displayLabel }}</span>
        </button>

        <ConfirmModal
            v-if="!runtime && action.confirm"
            v-model:open="confirmOpen"
            :title="action.confirm.title"
            :description="action.confirm.description"
            :confirm-label="action.confirm.confirmLabel"
            :cancel-label="action.confirm.cancelLabel"
            :destructive="action.confirm.destructive"
            :loading="isRuntimeLoading"
            @confirm="handleConfirmed"
        />
    </template>
</template>
