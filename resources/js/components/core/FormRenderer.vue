<script setup lang="ts">
import { computed, provide, shallowRef, useSlots, useTemplateRef, watch, type Component } from 'vue';
import {
    provideFormBuilderPlugin,
    provideFormRuntime,
    provideHeadingLevel,
    useFormBuilderRegistry,
} from '../../composables/context';
import { useFormBuilder } from '../../composables/useFormBuilder';
import { useFormShortcuts } from '../../composables/useFormShortcuts';
import { cn } from '../../engine/cn';
import {
    DENSITY_CLASSES,
    THEME_PRESET_CLASSES,
    resolveGapClass,
    resolveGridColsClass,
} from '../../engine/theme';
import { DATA_SLOT, DEFAULT_BASE_HEADING_LEVEL } from '../../registry/constants';
import type {
    Density,
    FormBuilderEvents,
    FormSchema,
    ThemeConfig,
    ThemePreset,
} from '../../types';
import ActionArea from '../actions/ActionArea.vue';
import ConfirmModal from '../actions/ConfirmModal.vue';
import AutosaveBanner from './AutosaveBanner.vue';
import AutosaveStatus from './AutosaveStatus.vue';
import FormErrorSummary from './FormErrorSummary.vue';
import FormModal from './FormModal.vue';
import FormNode from './FormNode.vue';
import {
    FORM_SLOTS_KEY,
    FORM_VIEW_MODE_KEY,
    createMergedRegistry,
    handleFormSubmit,
} from './FormProvider.vue';
import FormView from './FormView.vue';
import FormWizard from './FormWizard.vue';

const props = withDefaults(
    defineProps<{
        schema: FormSchema;
        components?: Record<string, Component>;
        fields?: Record<string, Component>;
        display?: Record<string, Component>;
        layouts?: Record<string, Component>;
        actions?: Record<string, Component>;
        theme?: Partial<ThemeConfig>;
        baseHeadingLevel?: number;
        open?: boolean;
        title?: string;
        description?: string;
        referenceUpdatedAt?: string | null;
    }>(),
    {
        components: undefined,
        fields: undefined,
        display: undefined,
        layouts: undefined,
        actions: undefined,
        theme: undefined,
        baseHeadingLevel: DEFAULT_BASE_HEADING_LEVEL,
        open: undefined,
        title: undefined,
        description: undefined,
        referenceUpdatedAt: null,
    },
);

const emit = defineEmits<
    FormBuilderEvents & {
        'update:open': [value: boolean];
        close: [];
    }
>();

const slots = useSlots();
const parentRegistry = useFormBuilderRegistry();
const mergedRegistry = createMergedRegistry(parentRegistry, {
    components: props.components,
    fields: props.fields,
    display: props.display,
    layouts: props.layouts,
    actions: props.actions,
    theme: props.theme,
});

provideFormBuilderPlugin({ registry: mergedRegistry });
provide(FORM_SLOTS_KEY, slots);
provide(
    FORM_VIEW_MODE_KEY,
    computed(() => props.schema.mode === 'view'),
);

provideHeadingLevel(
    () => props.baseHeadingLevel ?? props.theme?.baseHeadingLevel ?? DEFAULT_BASE_HEADING_LEVEL,
);

const internalOpen = shallowRef<boolean>(props.open ?? true);

watch(
    () => props.open,
    (next) => {
        if (next !== undefined) {
            internalOpen.value = next;
        }
    },
);

function handleModalOpenChange(nextOpen: boolean): void {
    internalOpen.value = nextOpen;
    emit('update:open', nextOpen);
    if (!nextOpen) {
        emit('close');
    }
}

const runtime = useFormBuilder(() => props.schema, {
    referenceUpdatedAt: () => props.referenceUpdatedAt ?? null,
    onCloseModal: () => handleModalOpenChange(false),
    onEvent: (event, ...args) => {
        switch (event) {
            case 'field-change':
                emit('field-change', args[0] as FormBuilderEvents['field-change'][0]);
                break;
            case 'step-change':
                emit('step-change', args[0] as FormBuilderEvents['step-change'][0]);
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

const effectivePreset = computed<ThemePreset>(
    () => props.theme?.preset ?? props.schema.ui.theme ?? 'default',
);

const effectiveDensity = computed<Density>(
    () => props.theme?.density ?? props.schema.ui.density ?? 'comfortable',
);

const rootClasses = computed<string>(() =>
    cn(
        THEME_PRESET_CLASSES[effectivePreset.value].root,
        DENSITY_CLASSES[effectiveDensity.value].textSize,
        DENSITY_CLASSES[effectiveDensity.value].formGap,
        'print:bg-white print:text-black',
    ),
);

const gridClasses = computed<string>(() =>
    cn(
        'grid',
        resolveGridColsClass(props.schema.ui.columns),
        resolveGapClass(props.schema.ui.gap),
    ),
);

const actionPosition = computed(() => props.schema.actions.position);
const showHeaderActions = computed(
    () => actionPosition.value === 'header' || actionPosition.value === 'both',
);
const showFooterActions = computed(
    () =>
        actionPosition.value === 'footer' ||
        actionPosition.value === 'footer_sticky' ||
        actionPosition.value === 'both',
);
const isCustomActions = computed(() => actionPosition.value === 'custom');

const isModalMode = computed<boolean>(
    () => props.schema.mode === 'modal' || props.schema.mode === 'slide_over',
);

function hasStepContainer(nodes: FormSchema['schema']): boolean {
    for (const node of nodes) {
        if (node.nodeType === 'container') {
            if (node.component === 'step' || hasStepContainer(node.children)) {
                return true;
            }
        }
    }
    return false;
}

const hasSteps = computed<boolean>(() => hasStepContainer(props.schema.schema));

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
    <div
        v-if="props.schema.mode === 'view'"
        :data-form-id="props.schema.id"
        :data-form-state="runtime.formState.value"
        :data-slot="DATA_SLOT.formRoot"
        :data-theme="effectivePreset"
        :data-density="effectiveDensity"
        :class="rootClasses"
    >
        <FormView />
    </div>

    <FormModal
        v-else-if="isModalMode"
        :open="internalOpen"
        :schema="props.schema"
        :mode="props.schema.mode === 'slide_over' ? 'slide_over' : 'modal'"
        :size="props.schema.ui.modal.size"
        :side="props.schema.ui.modal.side"
        :title="props.title"
        :description="props.description"
        :hide-title="props.schema.ui.modal.hideTitle"
        :dirty-guard="props.schema.ui.dirtyGuard"
        @update:open="handleModalOpenChange"
    >
        <form
            ref="formEl"
            :data-form-id="props.schema.id"
            :data-form-state="runtime.formState.value"
            :data-slot="DATA_SLOT.formRoot"
            :data-theme="effectivePreset"
            :data-density="effectiveDensity"
            :class="rootClasses"
            novalidate
            @submit.prevent="handleFormSubmit(runtime)"
        >
            <AutosaveBanner />

            <FormErrorSummary />

            <ActionArea
                v-if="showHeaderActions"
                :actions="props.schema.actions"
                :sticky="false"
            />

            <FormWizard v-if="hasSteps" />

            <div v-else :class="gridClasses">
                <FormNode
                    v-for="node in props.schema.schema"
                    :key="node.path || node.name"
                    :node="node"
                />
            </div>

            <slot v-if="isCustomActions" name="actions" v-bind="slotScope" />

            <ActionArea
                v-if="showFooterActions"
                :actions="props.schema.actions"
                :sticky="actionPosition === 'footer_sticky'"
            />

            <AutosaveStatus />
        </form>
    </FormModal>

    <form
        v-else
        ref="formEl"
        :data-form-id="props.schema.id"
        :data-form-state="runtime.formState.value"
        :data-slot="DATA_SLOT.formRoot"
        :data-theme="effectivePreset"
        :data-density="effectiveDensity"
        :class="rootClasses"
        novalidate
        @submit.prevent="handleFormSubmit(runtime)"
    >
        <slot v-if="props.schema.mode === 'freeform'" v-bind="slotScope" />

        <template v-else>
            <AutosaveBanner />

            <FormErrorSummary />

            <ActionArea
                v-if="showHeaderActions"
                :actions="props.schema.actions"
                :sticky="false"
            />

            <FormWizard v-if="props.schema.mode === 'multi_step'" />

            <div v-else :class="gridClasses">
                <FormNode
                    v-for="node in props.schema.schema"
                    :key="node.path || node.name"
                    :node="node"
                />
            </div>

            <slot v-if="isCustomActions" name="actions" v-bind="slotScope" />

            <ActionArea
                v-if="showFooterActions"
                :actions="props.schema.actions"
                :sticky="actionPosition === 'footer_sticky'"
            />

            <AutosaveStatus />
        </template>
    </form>

    <ConfirmModal
        v-if="props.schema.mode !== 'view'"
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
</template>
