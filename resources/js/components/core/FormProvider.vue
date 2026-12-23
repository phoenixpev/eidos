<script lang="ts">
import type { Component, ComputedRef, InjectionKey, Slots } from 'vue';
import { evaluateCondition } from '../../engine/evaluateCondition';
import { createRegistry } from '../../registry/createRegistry';
import type { FormBuilderRegistry, FormBuilderRuntime, MapAdapter, ThemeConfig } from '../../types';

export const FORM_SLOTS_KEY: InjectionKey<Slots> = Symbol('eidos:form-builder:slots');

export const FORM_VIEW_MODE_KEY: InjectionKey<ComputedRef<boolean>> = Symbol(
    'eidos:form-builder:view-mode',
);

export const DISPLAY_COMPONENT_NAMES = new Set<string>([
    'alert',
    'heading',
    'paragraph',
    'divider',
    'summary',
]);

export interface RegistryOverrideInput {
    components?: Record<string, Component>;
    fields?: Record<string, Component>;
    display?: Record<string, Component>;
    layouts?: Record<string, Component>;
    actions?: Record<string, Component>;
    mapAdapters?: Record<string, MapAdapter>;
    theme?: Partial<ThemeConfig>;
}

export function createMergedRegistry(
    parent: FormBuilderRegistry,
    overrides: RegistryOverrideInput,
): FormBuilderRegistry {
    const hasOverrides =
        Boolean(overrides.components && Object.keys(overrides.components).length > 0) ||
        Boolean(overrides.fields && Object.keys(overrides.fields).length > 0) ||
        Boolean(overrides.display && Object.keys(overrides.display).length > 0) ||
        Boolean(overrides.layouts && Object.keys(overrides.layouts).length > 0) ||
        Boolean(overrides.actions && Object.keys(overrides.actions).length > 0) ||
        Boolean(overrides.mapAdapters && Object.keys(overrides.mapAdapters).length > 0) ||
        Boolean(overrides.theme);

    if (!hasOverrides) {
        return parent;
    }

    const merged = createRegistry({
        iconResolver: parent.iconResolver,
        theme: {
            preset: overrides.theme?.preset ?? parent.theme.preset,
            density: overrides.theme?.density ?? parent.theme.density,
            labelPosition: overrides.theme?.labelPosition ?? parent.theme.labelPosition,
            errorDisplay: overrides.theme?.errorDisplay
                ? { ...overrides.theme.errorDisplay }
                : { ...parent.theme.errorDisplay },
            baseHeadingLevel: overrides.theme?.baseHeadingLevel ?? parent.theme.baseHeadingLevel,
        },
    });

    for (const [k, v] of parent.components.entries()) merged.components.set(k, v);
    for (const [k, v] of parent.fields.entries()) merged.fields.set(k, v);
    for (const [k, v] of parent.display.entries()) merged.display.set(k, v);
    for (const [k, v] of parent.layouts.entries()) merged.layouts.set(k, v);
    for (const [k, v] of parent.actions.entries()) merged.actions.set(k, v);
    for (const [k, v] of parent.autosaveDrivers.entries()) merged.autosaveDrivers.set(k, v);
    for (const [k, v] of parent.mapAdapters.entries()) merged.mapAdapters.set(k, v);

    if (overrides.components) {
        for (const [key, comp] of Object.entries(overrides.components)) {
            merged.registerComponent(key, comp);
            if (DISPLAY_COMPONENT_NAMES.has(key) || parent.display.has(key)) {
                merged.registerDisplay(key, comp);
            } else {
                merged.registerField(key, comp);
            }
        }
    }
    if (overrides.fields) {
        for (const [key, comp] of Object.entries(overrides.fields)) {
            merged.registerField(key, comp);
        }
    }
    if (overrides.display) {
        for (const [key, comp] of Object.entries(overrides.display)) {
            merged.registerDisplay(key, comp);
        }
    }
    if (overrides.layouts) {
        for (const [key, comp] of Object.entries(overrides.layouts)) {
            merged.registerLayout(key, comp);
        }
    }
    if (overrides.actions) {
        for (const [key, comp] of Object.entries(overrides.actions)) {
            merged.registerAction(key, comp);
        }
    }
    if (overrides.mapAdapters) {
        for (const [key, adapter] of Object.entries(overrides.mapAdapters)) {
            merged.registerMapAdapter(key, adapter);
        }
    }

    return merged;
}

export function isSchemaReadOnlyOrClosed(schema: {
    mode: string;
    availability?: { open: boolean } | null;
}): boolean {
    return (
        schema.mode === 'view' ||
        schema.mode === 'comparison' ||
        schema.availability?.open === false
    );
}

export function handleFormSubmit(runtime: FormBuilderRuntime): void {
    if (
        isSchemaReadOnlyOrClosed(runtime.schema.value) ||
        runtime.pendingConfirmAction.value !== null
    ) {
        return;
    }

    const vars = runtime.computedVariables.value;
    const visibleSteps = runtime.visibleSteps.value;
    const isWizard = visibleSteps.length > 0;
    const isFinalStep = !isWizard || runtime.currentStepIndex.value >= visibleSteps.length - 1;
    const visibleSubmits = runtime.schema.value.actions.items.filter((item) => {
        if (item.type !== 'submit') {
            return false;
        }
        if (isWizard && !isFinalStep) {
            return false;
        }
        return evaluateCondition(item.conditions.visible, runtime.values, null, true, vars);
    });
    const primarySubmit =
        visibleSubmits.find((item) => item.variant === 'primary') ?? visibleSubmits[0] ?? null;

    if (primarySubmit) {
        if (
            primarySubmit.disabled ||
            runtime.submitting.value ||
            evaluateCondition(primarySubmit.conditions.disabled, runtime.values, null, false, vars)
        ) {
            return;
        }
        void runtime.requestAction(primarySubmit);
        return;
    }

    void runtime.submit();
}
</script>

<script setup lang="ts">
import { computed, provide, useSlots, useTemplateRef } from 'vue';
import {
    provideFormBuilderPlugin,
    provideFormRuntime,
    provideHeadingLevel,
    useFormBuilderRegistry,
} from '../../composables/context';
import { useFormBuilder } from '../../composables/useFormBuilder';
import { useFormShortcuts } from '../../composables/useFormShortcuts';
import { DATA_SLOT, DEFAULT_BASE_HEADING_LEVEL } from '../../registry/constants';
import type { FormBuilderEvents, FormSchema, FormSubmitMode } from '../../types';
import ConfirmModal from '../actions/ConfirmModal.vue';
import FormSpamField from './FormSpamField.vue';

const props = defineProps<{
    schema: FormSchema;
    components?: Record<string, Component>;
    fields?: Record<string, Component>;
    display?: Record<string, Component>;
    layouts?: Record<string, Component>;
    actions?: Record<string, Component>;
    mapAdapters?: Record<string, MapAdapter>;
    theme?: Partial<ThemeConfig>;
    baseHeadingLevel?: number;
    referenceUpdatedAt?: string | null;
    submitMode?: FormSubmitMode;
}>();

const emit = defineEmits<FormBuilderEvents>();

const slots = useSlots();
const parentRegistry = useFormBuilderRegistry();
const mergedRegistry = createMergedRegistry(parentRegistry, {
    components: props.components,
    fields: props.fields,
    display: props.display,
    layouts: props.layouts,
    actions: props.actions,
    mapAdapters: props.mapAdapters,
    theme: props.theme,
});

const isReadOnlyOrClosed = computed<boolean>(() => isSchemaReadOnlyOrClosed(props.schema));

provideFormBuilderPlugin({ registry: mergedRegistry });
provide(FORM_SLOTS_KEY, slots);
provide(FORM_VIEW_MODE_KEY, isReadOnlyOrClosed);

provideHeadingLevel(
    () => props.baseHeadingLevel ?? props.theme?.baseHeadingLevel ?? DEFAULT_BASE_HEADING_LEVEL,
);

const runtime = useFormBuilder(() => props.schema, {
    referenceUpdatedAt: () => props.referenceUpdatedAt ?? null,
    submitMode: () => props.submitMode ?? 'inertia',
    onEvent: (event, ...args) => {
        switch (event) {
            case 'field-change':
                emit('field-change', args[0] as FormBuilderEvents['field-change'][0]);
                break;
            case 'step-change':
                emit('step-change', args[0] as FormBuilderEvents['step-change'][0]);
                break;
            case 'step-early-end':
                emit('step-early-end', args[0] as FormBuilderEvents['step-early-end'][0]);
                break;
            case 'validation-failed':
                emit('validation-failed', args[0] as FormBuilderEvents['validation-failed'][0]);
                break;
            case 'warnings-received':
                emit('warnings-received', args[0] as FormBuilderEvents['warnings-received'][0]);
                break;
            case 'error-action':
                emit('error-action', args[0] as FormBuilderEvents['error-action'][0]);
                break;
            case 'draft-saved':
                emit('draft-saved', args[0] as FormBuilderEvents['draft-saved'][0]);
                break;
            case 'autosave-status':
                emit('autosave-status', args[0] as FormBuilderEvents['autosave-status'][0]);
                break;
            case 'remote-loaded':
                emit('remote-loaded', args[0] as FormBuilderEvents['remote-loaded'][0]);
                break;
            case 'submit-success':
                emit('submit-success', args[0] as FormBuilderEvents['submit-success'][0]);
                break;
            case 'lookup-completed':
                emit('lookup-completed', args[0] as FormBuilderEvents['lookup-completed'][0]);
                break;
            case 'option-created':
                emit('option-created', args[0] as FormBuilderEvents['option-created'][0]);
                break;
            case 'submit-error':
                emit('submit-error', args[0] as FormBuilderEvents['submit-error'][0]);
                break;
            case 'shortcut-triggered':
                emit('shortcut-triggered', args[0] as FormBuilderEvents['shortcut-triggered'][0]);
                break;
            case 'cross-tab-update':
                emit('cross-tab-update', args[0] as FormBuilderEvents['cross-tab-update'][0]);
                break;
            case 'receipt-shown':
                emit('receipt-shown', args[0] as FormBuilderEvents['receipt-shown'][0]);
                break;
            case 'review-comment':
                emit('review-comment', args[0] as FormBuilderEvents['review-comment'][0]);
                break;
            case 'review-status':
                emit('review-status', args[0] as FormBuilderEvents['review-status'][0]);
                break;
            case 'field-revealed':
                emit('field-revealed', args[0] as FormBuilderEvents['field-revealed'][0]);
                break;
            case 'field-remasked':
                emit('field-remasked', args[0] as FormBuilderEvents['field-remasked'][0]);
                break;
            case 'bot-status':
                emit('bot-status', args[0] as FormBuilderEvents['bot-status'][0]);
                break;
            case 'bot-challenge':
                emit('bot-challenge', args[0] as FormBuilderEvents['bot-challenge'][0]);
                break;
            case 'bot-blocked':
                emit('bot-blocked', args[0] as FormBuilderEvents['bot-blocked'][0]);
                break;
            case 'session-expired':
                emit('session-expired', args[0] as FormBuilderEvents['session-expired'][0]);
                break;
            case 'payment-status':
                emit('payment-status', args[0] as FormBuilderEvents['payment-status'][0]);
                break;
            case 'capture-state':
                emit('capture-state', args[0] as FormBuilderEvents['capture-state'][0]);
                break;
            case 'capture-error':
                emit('capture-error', args[0] as FormBuilderEvents['capture-error'][0]);
                break;
            case 'annotation-saved':
                emit('annotation-saved', args[0] as FormBuilderEvents['annotation-saved'][0]);
                break;
            case 'upload-status':
                emit('upload-status', args[0] as FormBuilderEvents['upload-status'][0]);
                break;
            case 'exclusive-cleared':
                emit('exclusive-cleared', args[0] as FormBuilderEvents['exclusive-cleared'][0]);
                break;
            case 'capacity-updated':
                emit('capacity-updated', args[0] as FormBuilderEvents['capacity-updated'][0]);
                break;
            case 'capacity-hold-changed':
                emit(
                    'capacity-hold-changed',
                    args[0] as FormBuilderEvents['capacity-hold-changed'][0],
                );
                break;
            case 'quiz-answer-checked':
                emit(
                    'quiz-answer-checked',
                    args[0] as FormBuilderEvents['quiz-answer-checked'][0],
                );
                break;
            case 'quiz-graded':
                emit('quiz-graded', args[0] as FormBuilderEvents['quiz-graded'][0]);
                break;
            case 'timer-started':
                emit('timer-started', args[0] as FormBuilderEvents['timer-started'][0]);
                break;
            case 'timer-warning':
                emit('timer-warning', args[0] as FormBuilderEvents['timer-warning'][0]);
                break;
            case 'timer-extended':
                emit('timer-extended', args[0] as FormBuilderEvents['timer-extended'][0]);
                break;
            case 'timer-paused':
                emit('timer-paused', args[0] as FormBuilderEvents['timer-paused'][0]);
                break;
            case 'timer-resumed':
                emit('timer-resumed', args[0] as FormBuilderEvents['timer-resumed'][0]);
                break;
            case 'timer-expired':
                emit('timer-expired', args[0] as FormBuilderEvents['timer-expired'][0]);
                break;
        }
    },
});

provideFormRuntime(runtime);

const formEl = useTemplateRef<HTMLFormElement>('formEl');

useFormShortcuts({
    target: formEl,
    runtime,
});

const pendingConfirmAction = computed(() => runtime.pendingConfirmAction.value);

const isPendingConfirmLoading = computed<boolean>(() => {
    const action = pendingConfirmAction.value;
    if (!action) {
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
    return false;
});

function handleConfirmOpenChange(nextOpen: boolean): void {
    if (!nextOpen) {
        runtime.cancelPendingAction();
    }
}

function handleConfirmPendingAction(): void {
    void runtime.confirmPendingAction();
}

function onFormSubmit(): void {
    handleFormSubmit(runtime);
}

function handleHoneypotUpdate(value: string): void {
    runtime.setHoneypotValue?.(value);
}

function handleCaptchaTokenUpdate(token: string): void {
    runtime.setCaptchaToken?.(token);
}

const slotScope = computed(() => ({
    form: runtime,
    state: runtime.formState.value,
    submit: runtime.submit,
    processing: runtime.submitting.value,
    validating: runtime.validating.value,
    isDirty: runtime.isDirty.value,
    errors: runtime.errors.value,
    reset: runtime.reset,
    saveDraft: runtime.saveDraft,
}));

defineExpose({
    runtime,
    submit: runtime.submit,
    reset: runtime.reset,
    saveDraft: runtime.saveDraft,
});
</script>

<template>
    <form
        ref="formEl"
        :data-form-id="props.schema.id"
        :data-form-state="runtime.formState.value"
        :data-slot="DATA_SLOT.formRoot"
        novalidate
        @submit.prevent="onFormSubmit()"
    >
        <slot v-bind="slotScope" />

        <FormSpamField
            v-if="!isReadOnlyOrClosed && props.schema.spam"
            :spam="props.schema.spam"
            :honeypot-value="runtime.spamState?.honeypotValue ?? ''"
            :captcha-token="runtime.spamState?.captchaToken ?? ''"
            @update:honeypot-value="handleHoneypotUpdate"
            @update:captcha-token="handleCaptchaTokenUpdate"
        >
            <template v-if="$slots.captcha" #captcha="captchaScope">
                <slot name="captcha" v-bind="captchaScope" />
            </template>
        </FormSpamField>

        <ConfirmModal
            v-if="!isReadOnlyOrClosed"
            :open="pendingConfirmAction !== null"
            :title="pendingConfirmAction?.confirm?.title ?? ''"
            :description="pendingConfirmAction?.confirm?.description ?? ''"
            :confirm-label="pendingConfirmAction?.confirm?.confirmLabel ?? 'Confirm'"
            :cancel-label="pendingConfirmAction?.confirm?.cancelLabel ?? 'Cancel'"
            :destructive="pendingConfirmAction?.confirm?.destructive ?? false"
            :loading="isPendingConfirmLoading"
            @update:open="handleConfirmOpenChange"
            @confirm="handleConfirmPendingAction"
            @cancel="runtime.cancelPendingAction()"
        />
    </form>
</template>
