<script lang="ts">
import type { InjectionKey } from 'vue';

export const FORM_MODAL_DEPTH_KEY: InjectionKey<number> = Symbol.for('eidos:form-builder:modal-depth');
export const MAX_MODAL_NESTING_DEPTH = 3;
</script>

<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import {
    DialogContent,
    DialogDescription,
    DialogOverlay,
    DialogPortal,
    DialogRoot,
    DialogTitle,
    VisuallyHidden,
} from 'reka-ui';
import { computed, inject, provide, ref, useSlots, watch, type Component } from 'vue';
import {
    useFormBuilderRegistry,
    useHeadingLevel,
    useOptionalFormRuntime,
} from '../../composables/context';
import { didSubmitActionReload } from '../../composables/internal/formModalSync';
import {
    useFormModal,
    type LazySchemaRequest,
    type RoutableModalConfig,
} from '../../composables/useFormModal';
import { cn } from '../../engine/cn';
import { cloneValue, collectFieldNodes, isPlainObject, isSafeKey, setByPathMutable } from '../../engine/path';
import {
    ACTION_VARIANT_CLASSES,
    DENSITY_CLASSES,
    MODAL_SIZE_CLASSES,
    SLIDE_OVER_SIDE_CLASSES,
    resolveGapClass,
    resolveGridColsClass,
} from '../../engine/theme';
import { DATA_SLOT } from '../../registry/constants';
import type {
    FormBuilderEvents,
    FormSchema,
    FormSubmitMode,
    ModalSize,
    OptionItem,
    PostSubmitBehavior,
    SlideOverSide,
    ThemeConfig,
} from '../../types';
import ActionArea from '../actions/ActionArea.vue';
import ConfirmModal from '../actions/ConfirmModal.vue';
import FormComparisonView from '../modes/FormComparisonView.vue';
import AutosaveBanner from './AutosaveBanner.vue';
import AutosaveStatus from './AutosaveStatus.vue';
import FormClosedView from './FormClosedView.vue';
import FormErrorSummary from './FormErrorSummary.vue';
import FormNode from './FormNode.vue';
import FormProvider from './FormProvider.vue';
import FormSkeleton, { type FormSkeletonProps } from './FormSkeleton.vue';
import FormView from './FormView.vue';
import FormWizard from './FormWizard.vue';

const props = withDefaults(
    defineProps<{
        open?: boolean;
        schema?: FormSchema | null;
        lazy?: LazySchemaRequest | null;
        mode?: 'modal' | 'slide_over';
        size?: ModalSize;
        side?: SlideOverSide;
        title?: string;
        description?: string;
        hideTitle?: boolean;
        dirtyGuard?: boolean;
        reloadOnly?: string[];
        components?: Record<string, Component>;
        fields?: Record<string, Component>;
        display?: Record<string, Component>;
        layouts?: Record<string, Component>;
        actions?: Record<string, Component>;
        theme?: Partial<ThemeConfig>;
        baseHeadingLevel?: number;
        referenceUpdatedAt?: string | null;
        submitMode?: FormSubmitMode;
        initialValueOverrides?: Record<string, unknown>;
        routable?: RoutableModalConfig | null;
        skeleton?: Omit<FormSkeletonProps, 'schema'> | null;
    }>(),
    {
        open: undefined,
        schema: null,
        lazy: null,
        mode: undefined,
        size: undefined,
        side: undefined,
        title: undefined,
        description: undefined,
        hideTitle: undefined,
        dirtyGuard: undefined,
        reloadOnly: () => [],
        components: undefined,
        fields: undefined,
        display: undefined,
        layouts: undefined,
        actions: undefined,
        theme: undefined,
        baseHeadingLevel: undefined,
        referenceUpdatedAt: null,
        submitMode: undefined,
        initialValueOverrides: undefined,
        routable: null,
        skeleton: null,
    },
);

const emit = defineEmits<
    {
        'update:open': [value: boolean];
        close: [];
    } & FormBuilderEvents
>();

const slots = useSlots();
const registry = useFormBuilderRegistry();
const headingLevel = useHeadingLevel();
const ancestorRuntime = useOptionalFormRuntime();
const providerRef = ref<InstanceType<typeof FormProvider> | null>(null);

const parentModalDepth = inject(FORM_MODAL_DEPTH_KEY, 0);
provide(FORM_MODAL_DEPTH_KEY, parentModalDepth + 1);

const overlayStyle = { zIndex: 40 + parentModalDepth * 10 };
const contentStyle = { zIndex: 45 + parentModalDepth * 10 };

const hasDefaultSlot = computed<boolean>(() => Boolean(slots.default));

let closingInternally = false;
let closingExternally = false;

const modalCtrl = useFormModal({
    schema: props.schema,
    lazy: props.lazy,
    dirtyGuard: props.dirtyGuard,
    routable: props.routable,
    onClosed: () => {
        if (!closingExternally) {
            emit('update:open', false);
            emit('close');
        }
    },
});

const isControlled = computed<boolean>(() => props.open !== undefined);
const effectiveOpen = computed<boolean>(() =>
    isControlled.value ? Boolean(props.open) : modalCtrl.isOpen.value,
);

watch(
    () => modalCtrl.isOpen.value,
    (nextOpen) => {
        if (props.routable && isControlled.value && nextOpen && !props.open) {
            emit('update:open', true);
        }
    },
    { immediate: true },
);

const activeSchema = computed<FormSchema | null>(() => {
    if (hasDefaultSlot.value) {
        return props.schema ?? ancestorRuntime?.schema.value ?? null;
    }
    const base = props.schema ?? modalCtrl.schema.value;
    if (!base) {
        return null;
    }
    const overrides = props.initialValueOverrides;
    if (!overrides || Object.keys(overrides).length === 0) {
        return base;
    }
    const mergedInitialValues = isPlainObject(base.initialValues)
        ? cloneValue(base.initialValues)
        : {};
    for (const [key, val] of Object.entries(overrides)) {
        if (!key || key.split('.').some((segment) => !isSafeKey(segment))) {
            continue;
        }
        setByPathMutable(mergedInitialValues, key, cloneValue(val));
    }
    return {
        ...base,
        initialValues: mergedInitialValues,
    };
});

// Track dirty state from either ancestor runtime (wrapper mode) or inner FormProvider (standalone mode)
const effectiveDirty = computed<boolean>(() => {
    if (hasDefaultSlot.value && ancestorRuntime) {
        return ancestorRuntime.isDirty.value;
    }
    return providerRef.value?.runtime?.isDirty.value ?? false;
});

watch(
    effectiveDirty,
    (dirty) => {
        modalCtrl.setDirty(dirty);
    },
    { immediate: true },
);

watch(
    () => props.open,
    (nextOpen, prevOpen) => {
        if (nextOpen && !prevOpen && !hasDefaultSlot.value) {
            if (props.lazy) {
                void modalCtrl.open({ lazy: props.lazy });
            } else if (props.schema) {
                void modalCtrl.open({ schema: props.schema });
            } else {
                void modalCtrl.open();
            }
        } else if (!nextOpen && prevOpen && !closingInternally) {
            if (hasDefaultSlot.value && ancestorRuntime) {
                ancestorRuntime.bypassDirtyGuard();
            } else if (providerRef.value?.runtime) {
                providerRef.value.runtime.bypassDirtyGuard();
            }
            closingExternally = true;
            try {
                modalCtrl.forceClose();
            } finally {
                closingExternally = false;
            }
        }
    },
    { immediate: true },
);

const effectiveMode = computed<'modal' | 'slide_over'>(() => {
    if (props.mode) {
        return props.mode;
    }
    return activeSchema.value?.mode === 'slide_over' ? 'slide_over' : 'modal';
});

const effectiveSize = computed<ModalSize>(
    () => props.size ?? activeSchema.value?.ui.modal.size ?? 'lg',
);

const effectiveSide = computed<SlideOverSide>(
    () => props.side ?? activeSchema.value?.ui.modal.side ?? 'right',
);

const effectiveHideTitle = computed<boolean>(
    () => props.hideTitle ?? activeSchema.value?.ui.modal.hideTitle ?? false,
);

const effectiveTitle = computed<string>(() => {
    if (props.title) {
        return props.title;
    }
    return activeSchema.value?.id ?? 'Form dialog';
});

const effectiveDescription = computed<string>(() => props.description ?? '');
const hasVisibleDescription = computed<boolean>(() => effectiveDescription.value.length > 0);

const effectiveDirtyGuard = computed<boolean>(
    () => props.dirtyGuard ?? activeSchema.value?.ui.dirtyGuard ?? true,
);

const showDiscardConfirm = computed<boolean>(() => modalCtrl.showDiscardConfirm.value);

const closeIcon = computed(() => registry.resolveIcon('x'));
const alertIcon = computed(() => registry.resolveIcon('alert-circle'));

const contentClasses = computed<string>(() => {
    if (effectiveMode.value === 'slide_over') {
        return cn(
            'fixed flex h-full w-full flex-col border-fb-border bg-fb-surface text-fb-foreground shadow-2xl focus:outline-none',
            'motion-safe:transition-transform motion-safe:duration-200',
            SLIDE_OVER_SIDE_CLASSES[effectiveSide.value],
            MODAL_SIZE_CLASSES[effectiveSize.value],
        );
    }

    return cn(
        'fixed start-1/2 top-1/2 flex max-h-[calc(100vh-2rem)] w-[calc(100vw-2rem)] -translate-x-1/2 -translate-y-1/2 flex-col',
        'rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface text-fb-foreground shadow-2xl focus:outline-none',
        'rtl:translate-x-1/2 motion-safe:transition-opacity motion-safe:duration-150',
        MODAL_SIZE_CLASSES[effectiveSize.value],
    );
});

const innerDensity = computed(() => props.theme?.density ?? activeSchema.value?.ui.density ?? 'comfortable');

const modalSkeletonColumns = computed<number>(() => {
    if (props.skeleton?.columns !== undefined) {
        return props.skeleton.columns;
    }
    return effectiveSize.value === 'sm' || effectiveSize.value === 'md' ? 1 : 12;
});

const innerGridClasses = computed<string>(() =>
    cn(
        'grid',
        resolveGridColsClass(activeSchema.value?.ui.columns),
        resolveGapClass(activeSchema.value?.ui.gap),
    ),
);

const closedAvailability = computed(() =>
    activeSchema.value?.availability && activeSchema.value.availability.open === false
        ? activeSchema.value.availability
        : null,
);

const isComparisonMode = computed<boolean>(() => activeSchema.value?.mode === 'comparison');

const comparisonLabels = computed<Record<string, string>>(() => {
    const schema = activeSchema.value;
    if (!schema || schema.mode !== 'comparison') {
        return {};
    }
    const labels: Record<string, string> = {};
    for (const field of collectFieldNodes(schema.schema, { includeRepeaters: false })) {
        if (field.path && field.label) {
            labels[field.path] = field.label;
        }
    }
    return labels;
});

const actionPosition = computed(() => activeSchema.value?.actions.position ?? 'footer');
const showHeaderActions = computed(
    () =>
        !closedAvailability.value &&
        !isComparisonMode.value &&
        (actionPosition.value === 'header' || actionPosition.value === 'both'),
);
const showFooterActions = computed(
    () =>
        !closedAvailability.value &&
        !isComparisonMode.value &&
        (actionPosition.value === 'footer' ||
            actionPosition.value === 'footer_sticky' ||
            actionPosition.value === 'both'),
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

const isMultiStep = computed<boolean>(() => {
    if (!activeSchema.value) {
        return false;
    }
    return hasStepContainer(activeSchema.value.schema);
});

function requestClose(): void {
    modalCtrl.setDirty(effectiveDirty.value);
    if (effectiveDirtyGuard.value && effectiveDirty.value) {
        modalCtrl.requestClose();
        return;
    }
    forceClose();
}

function forceClose(): void {
    if (hasDefaultSlot.value && ancestorRuntime) {
        ancestorRuntime.bypassDirtyGuard();
    } else if (providerRef.value?.runtime) {
        providerRef.value.runtime.bypassDirtyGuard();
    }
    closingInternally = true;
    try {
        modalCtrl.forceClose();
    } finally {
        closingInternally = false;
    }
}

function handleOpenChange(nextOpen: boolean): void {
    if (!nextOpen) {
        requestClose();
        return;
    }
    emit('update:open', true);
}

function handleOutsideOrEscape(event: Event): void {
    if (effectiveDirtyGuard.value && effectiveDirty.value) {
        event.preventDefault();
        modalCtrl.requestClose();
    }
}

function handleConfirmOpenChange(nextOpen: boolean): void {
    if (!nextOpen) {
        modalCtrl.cancelDiscardClose();
    }
}

function handleDiscardConfirmed(): void {
    forceClose();
}

function handleSubmitSuccess(payload: {
    formId: string;
    postSubmit: PostSubmitBehavior;
    createdOption?: OptionItem | null;
}): void {
    const alreadyReloaded = didSubmitActionReload(payload.formId);
    emit('submit-success', payload);
    if (payload.postSubmit === 'close_and_refresh_parent') {
        forceClose();
        if (
            props.submitMode !== 'json' &&
            !alreadyReloaded &&
            props.reloadOnly.length > 0 &&
            typeof router?.reload === 'function'
        ) {
            router.reload({ only: props.reloadOnly });
        }
    }
}

defineExpose({
    open: (override?: { schema?: FormSchema; lazy?: LazySchemaRequest }) => modalCtrl.open(override),
    close: requestClose,
    forceClose,
    retry: modalCtrl.retry,
});
</script>

<template>
    <DialogRoot :open="effectiveOpen" @update:open="handleOpenChange">
        <DialogPortal>
            <DialogOverlay
                :style="overlayStyle"
                class="fixed inset-0 bg-black/50 backdrop-blur-[1px] motion-safe:transition-opacity"
            />
            <DialogContent
                :data-slot="DATA_SLOT.modalContent"
                :data-state="effectiveOpen ? 'open' : 'closed'"
                :style="contentStyle"
                :class="contentClasses"
                @escape-key-down="handleOutsideOrEscape"
                @pointer-down-outside="handleOutsideOrEscape"
            >
                <div
                    :class="
                        cn(
                            'flex shrink-0 items-start justify-between gap-4 border-b border-fb-border px-5 py-4 text-start',
                            effectiveHideTitle && !hasVisibleDescription ? 'border-b-0 pb-0' : '',
                        )
                    "
                >
                    <div class="min-w-0 flex-1 space-y-1">
                        <VisuallyHidden v-if="effectiveHideTitle">
                            <DialogTitle>{{ effectiveTitle }}</DialogTitle>
                        </VisuallyHidden>
                        <DialogTitle v-else class="text-lg font-semibold text-fb-foreground">
                            {{ effectiveTitle }}
                        </DialogTitle>

                        <DialogDescription v-if="hasVisibleDescription" class="text-sm text-fb-muted">
                            {{ effectiveDescription }}
                        </DialogDescription>
                        <VisuallyHidden v-else>
                            <DialogDescription>{{ effectiveTitle }}</DialogDescription>
                        </VisuallyHidden>
                    </div>

                    <button
                        type="button"
                        aria-label="Close"
                        class="inline-flex shrink-0 items-center justify-center rounded-[var(--radius-fb-input)] p-1.5 text-fb-muted fb-touch-target motion-safe:transition-colors hover:bg-fb-surface-muted hover:text-fb-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                        @click="requestClose"
                    >
                        <component :is="closeIcon" v-if="closeIcon" class="size-4" aria-hidden="true" />
                        <svg
                            v-else
                            class="size-4"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="2"
                            aria-hidden="true"
                        >
                            <path d="M18 6 6 18M6 6l12 12" stroke-linecap="round" />
                        </svg>
                    </button>
                </div>

                <div class="flex-1 overflow-y-auto overscroll-contain px-5 py-4">
                    <slot v-if="hasDefaultSlot" />

                    <FormSkeleton
                        v-else-if="modalCtrl.loading.value"
                        :layout="props.skeleton?.layout"
                        :columns="modalSkeletonColumns"
                        :gap="props.skeleton?.gap"
                        :density="props.skeleton?.density ?? innerDensity"
                        :rows="props.skeleton?.rows"
                        :mode="props.skeleton?.mode ?? effectiveMode"
                        :show-steps="props.skeleton?.showSteps"
                        :show-actions="props.skeleton?.showActions"
                        :label="props.skeleton?.label"
                    />

                    <div
                        v-else-if="modalCtrl.error.value"
                        role="alert"
                        class="space-y-3 rounded-[var(--radius-fb-card)] border border-fb-danger/40 bg-fb-danger/5 p-4 text-start text-sm"
                    >
                        <div class="flex items-start gap-2.5 text-fb-danger">
                            <component
                                :is="alertIcon"
                                v-if="alertIcon"
                                class="mt-0.5 size-4 shrink-0"
                                aria-hidden="true"
                            />
                            <svg
                                v-else
                                class="mt-0.5 size-4 shrink-0"
                                viewBox="0 0 24 24"
                                fill="none"
                                stroke="currentColor"
                                stroke-width="2"
                                aria-hidden="true"
                            >
                                <circle cx="12" cy="12" r="9" />
                                <path d="M12 8v4m0 4h.01" stroke-linecap="round" />
                            </svg>
                            <p class="font-medium">{{ modalCtrl.error.value }}</p>
                        </div>
                        <button
                            v-if="props.lazy"
                            type="button"
                            :class="
                                cn(
                                    'inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-3 py-1.5 text-xs font-medium fb-touch-target motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2',
                                    ACTION_VARIANT_CLASSES.outline,
                                )
                            "
                            @click="modalCtrl.retry()"
                        >
                            Retry
                        </button>
                    </div>

                    <FormClosedView
                        v-else-if="closedAvailability"
                        :availability="closedAvailability"
                        :base-heading-level="props.baseHeadingLevel ?? headingLevel"
                    />

                    <FormComparisonView
                        v-else-if="isComparisonMode && activeSchema"
                        :original-values="activeSchema.originalValues ?? {}"
                        :proposed-values="activeSchema.proposedValues ?? {}"
                        :labels="comparisonLabels"
                        :base-heading-level="props.baseHeadingLevel ?? headingLevel"
                    />

                    <FormProvider
                        v-else-if="activeSchema"
                        ref="providerRef"
                        :schema="activeSchema"
                        :components="props.components"
                        :fields="props.fields"
                        :display="props.display"
                        :layouts="props.layouts"
                        :actions="props.actions"
                        :theme="props.theme"
                        :base-heading-level="props.baseHeadingLevel ?? headingLevel"
                        :reference-updated-at="props.referenceUpdatedAt"
                        :submit-mode="props.submitMode"
                        @field-change="emit('field-change', $event)"
                        @step-change="emit('step-change', $event)"
                        @step-early-end="emit('step-early-end', $event)"
                        @validation-failed="emit('validation-failed', $event)"
                        @warnings-received="emit('warnings-received', $event)"
                        @error-action="emit('error-action', $event)"
                        @draft-saved="emit('draft-saved', $event)"
                        @autosave-status="emit('autosave-status', $event)"
                        @remote-loaded="emit('remote-loaded', $event)"
                        @submit-success="handleSubmitSuccess"
                        @lookup-completed="emit('lookup-completed', $event)"
                        @option-created="emit('option-created', $event)"
                        @submit-error="emit('submit-error', $event)"
                        @shortcut-triggered="emit('shortcut-triggered', $event)"
                        @cross-tab-update="emit('cross-tab-update', $event)"
                        @receipt-shown="emit('receipt-shown', $event)"
                        @review-comment="emit('review-comment', $event)"
                        @review-status="emit('review-status', $event)"
                    >
                        <div :class="cn(DENSITY_CLASSES[innerDensity].formGap)">
                            <AutosaveBanner />
                            <FormErrorSummary />

                            <ActionArea
                                v-if="showHeaderActions"
                                :actions="activeSchema.actions"
                                :sticky="false"
                            />

                            <FormView v-if="activeSchema.mode === 'view'" />
                            <FormWizard v-else-if="isMultiStep" />
                            <div v-else :class="innerGridClasses">
                                <FormNode
                                    v-for="node in activeSchema.schema"
                                    :key="node.path || node.name"
                                    :node="node"
                                />
                            </div>

                            <ActionArea
                                v-if="showFooterActions"
                                :actions="activeSchema.actions"
                                :sticky="actionPosition === 'footer_sticky'"
                            />

                            <AutosaveStatus />
                        </div>

                        <template v-if="$slots.captcha" #captcha="captchaScope">
                            <slot name="captcha" v-bind="captchaScope" />
                        </template>
                    </FormProvider>
                </div>
            </DialogContent>
        </DialogPortal>
    </DialogRoot>

    <ConfirmModal
        :open="showDiscardConfirm"
        title="Unsaved changes"
        description="You have unsaved changes. Are you sure you want to leave and discard them?"
        confirm-label="Discard and close"
        cancel-label="Keep editing"
        :destructive="true"
        @update:open="handleConfirmOpenChange"
        @confirm="handleDiscardConfirmed"
        @cancel="modalCtrl.cancelDiscardClose()"
    />
</template>
