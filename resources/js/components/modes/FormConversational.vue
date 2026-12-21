<script setup lang="ts">
import {
    computed,
    nextTick,
    onScopeDispose,
    shallowRef,
    useTemplateRef,
    watch,
} from 'vue';
import {
    useFormBuilderRegistry,
    useFormRuntime,
    useNextHeadingLevel,
} from '../../composables/context';
import { cn } from '../../engine/cn';
import { isEmptyValue } from '../../engine/evaluateCondition';
import { resolveNextStepTransition, type StepTransitionResult } from '../../engine/stepNavigation';
import { ACTION_VARIANT_CLASSES } from '../../engine/theme';
import { DATA_SLOT } from '../../registry/constants';
import type {
    ActionSchema,
    ContainerSchema,
    FieldSchema,
    SchemaNode,
    StepRuntimeState,
} from '../../types';
import FormField from '../core/FormField.vue';
import StepLayout from '../layouts/StepLayout.vue';

const HIDDEN_FIELD_COMPONENTS = new Set<string>(['hidden', 'hidden_input']);
const NON_DESCENDING_CONTAINERS = new Set<string>(['repeater', 'table_repeater', 'block_builder']);

const props = withDefaults(
    defineProps<{
        showProgress?: boolean;
        showQuestionNumbers?: boolean;
        allowKeyboardEnter?: boolean;
    }>(),
    {
        showProgress: undefined,
        showQuestionNumbers: undefined,
        allowKeyboardEnter: undefined,
    },
);

const runtime = useFormRuntime();
const registry = useFormBuilderRegistry();
const headingLevel = useNextHeadingLevel();

const cardEl = useTemplateRef<HTMLElement>('cardEl');
const headingEl = useTemplateRef<HTMLElement>('headingEl');

const activeFlatPath = shallowRef<string | null>(null);
const flatFallbackIndex = shallowRef<number>(0);

let isDisposed = false;
onScopeDispose(() => {
    isDisposed = true;
});

const effectiveShowProgress = computed<boolean>(
    () => props.showProgress ?? runtime.schema.value.ui.showProgress ?? true,
);

const effectiveShowQuestionNumbers = computed<boolean>(
    () =>
        props.showQuestionNumbers ??
        runtime.schema.value.ui.conversational?.showQuestionNumbers ??
        true,
);

const effectiveAllowKeyboardEnter = computed<boolean>(
    () =>
        props.allowKeyboardEnter ??
        runtime.schema.value.ui.conversational?.allowKeyboardEnter ??
        true,
);

function collectStepContainers(nodes: readonly SchemaNode[]): ContainerSchema[] {
    const steps: ContainerSchema[] = [];

    const walk = (list: readonly SchemaNode[]): void => {
        for (const node of list) {
            if (node.nodeType === 'container') {
                if (node.component === 'step') {
                    steps.push(node);
                } else {
                    walk(node.children);
                }
            }
        }
    };

    walk(nodes);
    return steps;
}

function collectFlatVisibleFields(nodes: readonly SchemaNode[]): FieldSchema[] {
    const fields: FieldSchema[] = [];

    const walk = (
        list: readonly SchemaNode[],
        parentVisible: boolean,
        parentDisabled: boolean,
        parentReadonly: boolean,
    ): void => {
        for (const node of list) {
            if (node.nodeType === 'display') {
                continue;
            }
            if (node.nodeType === 'container') {
                if (NON_DESCENDING_CONTAINERS.has(node.component)) {
                    continue;
                }
                const cState = runtime.getContainerState(
                    node,
                    null,
                    parentVisible,
                    parentDisabled,
                    parentReadonly,
                );
                if (cState.visible) {
                    walk(node.children, cState.visible, cState.disabled, cState.readonly);
                }
                continue;
            }
            if (HIDDEN_FIELD_COMPONENTS.has(node.component)) {
                continue;
            }
            const fState = runtime.getFieldState(
                node,
                null,
                parentVisible,
                parentDisabled,
                parentReadonly,
            );
            if (fState.visible) {
                fields.push(node);
            }
        }
    };

    walk(nodes, true, false, false);
    return fields;
}

const stepContainerMap = computed(() => {
    const map = new Map<string, ContainerSchema>();
    for (const step of collectStepContainers(runtime.schema.value.schema)) {
        map.set(step.name, step);
    }
    return map;
});

const visibleSteps = computed<StepRuntimeState[]>(() => runtime.visibleSteps.value);
const isStepMode = computed<boolean>(() => visibleSteps.value.length > 0);
const earlyEnd = computed(() => runtime.earlyEnd.value);

const visibleStepContainers = computed<ContainerSchema[]>(() => {
    const containers: ContainerSchema[] = [];
    for (const step of visibleSteps.value) {
        const container = stepContainerMap.value.get(step.name);
        if (container) {
            containers.push(container);
        }
    }
    return containers;
});

const activeStepContainer = computed<ContainerSchema | null>(() => {
    if (!isStepMode.value) {
        return null;
    }
    const name = runtime.activeStep.value ?? visibleSteps.value[0]?.name;
    return name ? (stepContainerMap.value.get(name) ?? null) : null;
});

const activeStepIndex = computed<number>(() => {
    if (!isStepMode.value) {
        return -1;
    }
    const idx = runtime.currentStepIndex.value;
    return idx >= 0 ? idx : 0;
});

const activeTransition = computed<StepTransitionResult>(() => {
    const current = activeStepContainer.value;
    if (!current) {
        return { kind: 'complete' };
    }
    return resolveNextStepTransition(
        current,
        visibleStepContainers.value,
        runtime.stepHistory.value,
        runtime.values,
        runtime.computedVariables.value,
    );
});

const stepLayoutComponent = computed(() => registry.resolveLayout('step') ?? StepLayout);

const flatFields = computed<FieldSchema[]>(() => {
    if (isStepMode.value) {
        return [];
    }
    return collectFlatVisibleFields(runtime.schema.value.schema);
});

watch(
    flatFields,
    (fields) => {
        if (fields.length === 0) {
            activeFlatPath.value = null;
            flatFallbackIndex.value = 0;
            return;
        }
        if (activeFlatPath.value) {
            const idx = fields.findIndex((field) => field.path === activeFlatPath.value);
            if (idx >= 0) {
                flatFallbackIndex.value = idx;
                return;
            }
        }
        const clamped = Math.min(Math.max(0, flatFallbackIndex.value), fields.length - 1);
        flatFallbackIndex.value = clamped;
        activeFlatPath.value = fields[clamped]?.path ?? null;
    },
    { immediate: true },
);

const activeFlatIndex = computed<number>(() => {
    if (flatFields.value.length === 0) {
        return -1;
    }
    if (activeFlatPath.value) {
        const found = flatFields.value.findIndex((field) => field.path === activeFlatPath.value);
        if (found >= 0) {
            return found;
        }
    }
    return Math.min(Math.max(0, flatFallbackIndex.value), flatFields.value.length - 1);
});

const activeFlatField = computed<FieldSchema | null>(() => {
    if (isStepMode.value || activeFlatIndex.value < 0) {
        return null;
    }
    return flatFields.value[activeFlatIndex.value] ?? null;
});

const totalCount = computed<number>(() =>
    isStepMode.value ? visibleSteps.value.length : flatFields.value.length,
);

const currentPosition = computed<number>(() => {
    if (totalCount.value === 0) {
        return 0;
    }
    return isStepMode.value ? activeStepIndex.value + 1 : activeFlatIndex.value + 1;
});

const progressPercent = computed<number>(() => {
    if (earlyEnd.value !== null) {
        return 100;
    }
    if (totalCount.value === 0 || currentPosition.value <= 0) {
        return 0;
    }
    return Math.min(100, Math.round((currentPosition.value / totalCount.value) * 100));
});

const canGoBack = computed<boolean>(() => {
    if (earlyEnd.value !== null) {
        return true;
    }
    if (isStepMode.value) {
        return runtime.stepHistory.value.length > 1 || activeStepIndex.value > 0;
    }
    return activeFlatIndex.value > 0;
});

const isFinalCard = computed<boolean>(() => {
    if (earlyEnd.value !== null) {
        return true;
    }
    if (isStepMode.value) {
        return activeTransition.value.kind === 'complete';
    }
    return totalCount.value > 0 && activeFlatIndex.value >= totalCount.value - 1;
});

const primarySubmitAction = computed<ActionSchema | null>(() => {
    const items = runtime.schema.value.actions.items;
    if (earlyEnd.value?.submitAction) {
        const matched = items.find((item) => item.name === earlyEnd.value?.submitAction);
        if (matched) {
            return matched;
        }
    }
    const submits = items.filter((item) => item.type === 'submit');
    return submits.find((item) => item.variant === 'primary') ?? submits[0] ?? null;
});

const submitLabel = computed<string>(() => {
    if (runtime.submitting.value) {
        return primarySubmitAction.value?.loadingLabel ?? 'Submitting...';
    }
    return primarySubmitAction.value?.label ?? 'Submit';
});

const headingTag = computed<string>(() => `h${headingLevel.value}`);

const activeCardKey = computed<string>(() => {
    if (earlyEnd.value !== null) {
        return '__early_end__';
    }
    if (isStepMode.value) {
        return `step:${activeStepContainer.value?.name ?? ''}`;
    }
    return `field:${activeFlatField.value?.path ?? ''}`;
});

const progressAnnouncement = computed<string>(() => {
    if (earlyEnd.value !== null) {
        const msg = earlyEnd.value.message?.trim();
        return msg ? `Form ended early: ${msg}` : 'Form ended early. Ready to submit.';
    }
    if (totalCount.value === 0) {
        return '';
    }
    if (isStepMode.value && activeStepContainer.value) {
        const title = runtime.interpolate(
            activeStepContainer.value.label || activeStepContainer.value.name,
        );
        return `Step ${currentPosition.value} of ${totalCount.value}: ${title}`;
    }
    if (activeFlatField.value) {
        const title = runtime.interpolate(
            activeFlatField.value.label || activeFlatField.value.name,
        );
        return `Question ${currentPosition.value} of ${totalCount.value}: ${title}`;
    }
    return '';
});

const loaderIcon = computed(() => registry.resolveIcon('loader-circle'));

function shouldIgnoreEnter(event: KeyboardEvent): boolean {
    if (event.key !== 'Enter') {
        return true;
    }
    if (event.isComposing || event.keyCode === 229) {
        return true;
    }
    if (event.shiftKey || event.ctrlKey || event.metaKey || event.altKey) {
        return true;
    }
    if (event.defaultPrevented || event.repeat) {
        return true;
    }
    const target = event.target;
    if (!(target instanceof Element)) {
        return false;
    }
    if (
        target.closest(
            'textarea, button, a[href], [role="listbox"], [role="combobox"][aria-expanded="true"], [contenteditable="true"], [contenteditable=""]',
        ) !== null
    ) {
        return true;
    }
    if (target instanceof HTMLElement && target.isContentEditable) {
        return true;
    }
    return false;
}

async function focusActiveCard(expectedCardKey?: string): Promise<void> {
    await nextTick();
    if (isDisposed || !cardEl.value) {
        return;
    }
    if (expectedCardKey !== undefined && cardEl.value.dataset.cardKey !== expectedCardKey) {
        return;
    }
    if (earlyEnd.value !== null) {
        (headingEl.value ?? cardEl.value).focus();
        return;
    }
    const primarySelector =
        '[data-slot="field-input"]:not([disabled]):not([tabindex="-1"]):not(.sr-only), input:not([type="hidden"]):not([disabled]):not([tabindex="-1"]):not(.sr-only), select:not([disabled]):not([tabindex="-1"]):not(.sr-only), textarea:not([disabled]):not([tabindex="-1"]):not(.sr-only)';
    const firstInput = cardEl.value.querySelector<HTMLElement>(primarySelector);
    if (firstInput) {
        firstInput.focus();
        return;
    }
    (headingEl.value ?? cardEl.value).focus();
}

function handleAfterEnter(): void {
    void focusActiveCard(activeCardKey.value);
}

watch(
    activeCardKey,
    (nextKey) => {
        void focusActiveCard(nextKey);
    },
    { flush: 'post' },
);

async function validateActiveFlatField(field: FieldSchema): Promise<boolean> {
    const fState = runtime.getFieldState(field);
    if (runtime.schema.value.validation.usePrecognition && runtime.schema.value.validation.endpoint) {
        return runtime.validateFields([field.path]);
    }
    if (fState.required && isEmptyValue(runtime.getValue(field.path))) {
        const label = fState.label.trim() || field.name;
        runtime.setSingleError(field.path, `${label} is required.`);
        return false;
    }
    runtime.clearErrors(field.path);
    return true;
}

async function advance(): Promise<boolean> {
    if (earlyEnd.value !== null) {
        await submitCurrent();
        return true;
    }

    if (isStepMode.value) {
        if (activeTransition.value.kind === 'complete') {
            await submitCurrent();
            return true;
        }
        return runtime.nextStep();
    }

    const field = activeFlatField.value;
    if (!field) {
        return false;
    }

    const ok = await validateActiveFlatField(field);
    if (!ok) {
        await focusActiveCard();
        return false;
    }

    const nextIdx = activeFlatIndex.value + 1;
    if (nextIdx < flatFields.value.length) {
        flatFallbackIndex.value = nextIdx;
        activeFlatPath.value = flatFields.value[nextIdx]?.path ?? null;
        return true;
    }

    await submitCurrent();
    return true;
}

function goBack(): void {
    if (earlyEnd.value !== null) {
        runtime.previousStep();
        return;
    }
    if (isStepMode.value) {
        runtime.previousStep();
        return;
    }
    const prevIdx = activeFlatIndex.value - 1;
    if (prevIdx >= 0) {
        flatFallbackIndex.value = prevIdx;
        activeFlatPath.value = flatFields.value[prevIdx]?.path ?? null;
    }
}

async function submitCurrent(): Promise<void> {
    if (runtime.submitting.value) {
        return;
    }
    if (!isStepMode.value && activeFlatField.value) {
        const ok = await validateActiveFlatField(activeFlatField.value);
        if (!ok) {
            await focusActiveCard();
            return;
        }
    }
    await runtime.submit(primarySubmitAction.value);
}

function handleKeydown(event: KeyboardEvent): void {
    if (!effectiveAllowKeyboardEnter.value) {
        return;
    }
    if (shouldIgnoreEnter(event)) {
        return;
    }
    event.preventDefault();
    void advance();
}

defineExpose({
    advance,
    goBack,
    currentPosition,
    totalCount,
});
</script>

<template>
    <div
        data-mode="conversational"
        class="mx-auto w-full max-w-2xl space-y-5"
        @keydown="handleKeydown"
    >
        <div
            v-if="effectiveShowProgress && totalCount > 0"
            class="space-y-2 print:hidden"
        >
            <div class="flex items-center justify-between text-xs text-fb-muted">
                <span>
                    {{
                        earlyEnd
                            ? 'Complete'
                            : isStepMode
                              ? `Step ${currentPosition} of ${totalCount}`
                              : `Question ${currentPosition} of ${totalCount}`
                    }}
                </span>
                <span>{{ progressPercent }}%</span>
            </div>
            <div
                role="progressbar"
                :aria-valuenow="progressPercent"
                aria-valuemin="0"
                aria-valuemax="100"
                aria-label="Form progress"
                class="h-2 w-full overflow-hidden rounded-full bg-fb-surface-muted"
            >
                <div
                    class="h-full rounded-full bg-fb-primary motion-safe:transition-[width] motion-safe:duration-300"
                    :style="{ width: `${progressPercent}%` }"
                />
            </div>
        </div>

        <span
            class="sr-only"
            role="status"
            aria-live="polite"
            aria-atomic="true"
        >
            {{ progressAnnouncement }}
        </span>

        <div
            v-if="earlyEnd !== null"
            ref="cardEl"
            :data-slot="DATA_SLOT.conversationalCard"
            data-state="early-end"
            data-card-key="__early_end__"
            :data-early-end-outcome="earlyEnd.outcome ?? undefined"
            role="region"
            aria-label="Form completion"
            class="space-y-4 rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-6 shadow-xs"
        >
            <component
                :is="headingTag"
                ref="headingEl"
                tabindex="-1"
                class="text-lg font-semibold text-fb-foreground focus:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
            >
                Ready to finish
            </component>
            <p class="text-sm text-fb-muted">
                {{ earlyEnd.message || 'You have reached the end of this form.' }}
            </p>
            <div class="flex flex-wrap items-center justify-between gap-2 pt-2 print:hidden">
                <button
                    type="button"
                    data-conversational-back
                    :class="
                        cn(
                            'inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium fb-touch-target motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2',
                            ACTION_VARIANT_CLASSES.outline,
                        )
                    "
                    @click="goBack"
                >
                    Back
                </button>
                <button
                    type="button"
                    data-conversational-submit
                    :disabled="runtime.submitting.value"
                    :class="
                        cn(
                            'inline-flex items-center justify-center gap-2 rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium fb-touch-target motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50',
                            ACTION_VARIANT_CLASSES.primary,
                        )
                    "
                    @click="submitCurrent"
                >
                    {{ submitLabel }}
                </button>
            </div>
        </div>

        <Transition
            v-else-if="isStepMode && activeStepContainer"
            mode="out-in"
            enter-active-class="motion-safe:transition-opacity motion-safe:duration-150"
            enter-from-class="opacity-0"
            enter-to-class="opacity-100"
            leave-active-class="motion-safe:transition-opacity motion-safe:duration-100"
            leave-from-class="opacity-100"
            leave-to-class="opacity-0"
            @after-enter="handleAfterEnter"
        >
            <div
                ref="cardEl"
                :key="activeStepContainer.name"
                tabindex="-1"
                :data-slot="DATA_SLOT.conversationalCard"
                data-state="active"
                :data-card-key="`step:${activeStepContainer.name}`"
                class="space-y-5 rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-6 shadow-xs focus:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
            >
                <div v-if="effectiveShowQuestionNumbers" class="text-xs font-semibold tracking-wide text-fb-primary uppercase">
                    {{ currentPosition }} / {{ totalCount }}
                </div>

                <component
                    :is="stepLayoutComponent"
                    :node="activeStepContainer"
                />

                <div class="flex flex-wrap items-center justify-between gap-2 pt-2 print:hidden">
                    <button
                        v-if="canGoBack"
                        type="button"
                        data-conversational-back
                        :class="
                            cn(
                                'inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium fb-touch-target motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2',
                                ACTION_VARIANT_CLASSES.outline,
                            )
                        "
                        @click="goBack"
                    >
                        Back
                    </button>
                    <span v-else />

                    <button
                        v-if="isFinalCard"
                        type="button"
                        data-conversational-submit
                        :disabled="runtime.submitting.value"
                        :class="
                            cn(
                                'inline-flex items-center justify-center gap-2 rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium fb-touch-target motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50',
                                ACTION_VARIANT_CLASSES.primary,
                            )
                        "
                        @click="submitCurrent"
                    >
                        {{ submitLabel }}
                    </button>
                    <button
                        v-else
                        type="button"
                        data-conversational-next
                        :disabled="runtime.validating.value"
                        :class="
                            cn(
                                'inline-flex items-center justify-center gap-2 rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium fb-touch-target motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50',
                                ACTION_VARIANT_CLASSES.primary,
                            )
                        "
                        @click="advance"
                    >
                        <component
                            :is="loaderIcon"
                            v-if="runtime.validating.value && loaderIcon"
                            class="size-4 motion-safe:animate-spin"
                            aria-hidden="true"
                        />
                        <span>{{ runtime.validating.value ? 'Validating...' : 'Continue' }}</span>
                    </button>
                </div>
            </div>
        </Transition>

        <Transition
            v-else-if="!isStepMode && activeFlatField"
            mode="out-in"
            enter-active-class="motion-safe:transition-opacity motion-safe:duration-150"
            enter-from-class="opacity-0"
            enter-to-class="opacity-100"
            leave-active-class="motion-safe:transition-opacity motion-safe:duration-100"
            leave-from-class="opacity-100"
            leave-to-class="opacity-0"
            @after-enter="handleAfterEnter"
        >
            <div
                ref="cardEl"
                :key="activeFlatField.path"
                :data-slot="DATA_SLOT.conversationalCard"
                data-state="active"
                :data-card-key="`field:${activeFlatField.path}`"
                class="space-y-5 rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-6 shadow-xs"
            >
                <div class="flex items-baseline gap-2">
                    <span
                        v-if="effectiveShowQuestionNumbers"
                        class="text-sm font-semibold text-fb-primary"
                    >
                        {{ currentPosition }}.
                    </span>
                    <component
                        :is="headingTag"
                        ref="headingEl"
                        tabindex="-1"
                        class="sr-only focus:not-sr-only focus:text-sm focus:font-semibold"
                    >
                        {{ runtime.interpolate(activeFlatField.label || activeFlatField.name) }}
                    </component>
                </div>

                <FormField :field="activeFlatField" />

                <div class="flex flex-wrap items-center justify-between gap-2 pt-2 print:hidden">
                    <button
                        v-if="canGoBack"
                        type="button"
                        data-conversational-back
                        :class="
                            cn(
                                'inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium fb-touch-target motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2',
                                ACTION_VARIANT_CLASSES.outline,
                            )
                        "
                        @click="goBack"
                    >
                        Back
                    </button>
                    <span v-else />

                    <div class="flex items-center gap-3">
                        <span
                            v-if="effectiveAllowKeyboardEnter && !isFinalCard"
                            class="hidden text-xs text-fb-muted sm:inline"
                        >
                            Press <kbd class="rounded border border-fb-border px-1 py-0.5 font-sans text-[11px]">Enter</kbd> to continue
                        </span>
                        <button
                            v-if="isFinalCard"
                            type="button"
                            data-conversational-submit
                            :disabled="runtime.submitting.value || runtime.validating.value"
                            :class="
                                cn(
                                    'inline-flex items-center justify-center gap-2 rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium fb-touch-target motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50',
                                    ACTION_VARIANT_CLASSES.primary,
                                )
                            "
                            @click="submitCurrent"
                        >
                            {{ submitLabel }}
                        </button>
                        <button
                            v-else
                            type="button"
                            data-conversational-next
                            :disabled="runtime.validating.value"
                            :class="
                                cn(
                                    'inline-flex items-center justify-center gap-2 rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium fb-touch-target motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50',
                                    ACTION_VARIANT_CLASSES.primary,
                                )
                            "
                            @click="advance"
                        >
                            <component
                                :is="loaderIcon"
                                v-if="runtime.validating.value && loaderIcon"
                                class="size-4 motion-safe:animate-spin"
                                aria-hidden="true"
                            />
                            <span>{{ runtime.validating.value ? 'Validating...' : 'Continue' }}</span>
                        </button>
                    </div>
                </div>
            </div>
        </Transition>

        <div
            v-else
            :data-slot="DATA_SLOT.conversationalCard"
            data-state="empty"
            class="rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-6 text-center text-sm text-fb-muted"
        >
            No questions to display.
        </div>
    </div>
</template>
