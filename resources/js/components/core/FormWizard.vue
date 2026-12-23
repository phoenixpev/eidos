<script setup lang="ts">
import { computed, nextTick, onScopeDispose, useTemplateRef, watch } from 'vue';
import {
    useFormBuilderRegistry,
    useFormRuntime,
} from '../../composables/context';
import { cn } from '../../engine/cn';
import { resolveNextStepTransition, type StepTransitionResult } from '../../engine/stepNavigation';
import { ACTION_VARIANT_CLASSES } from '../../engine/theme';
import type { ContainerSchema, SchemaNode, StepRuntimeState, WizardNavigation } from '../../types';
import StepLayout from '../layouts/StepLayout.vue';

const props = defineProps<{
    showProgress?: boolean;
    navigation?: WizardNavigation;
}>();

const runtime = useFormRuntime();
const registry = useFormBuilderRegistry();

function collectSteps(nodes: SchemaNode[]): ContainerSchema[] {
    const steps: ContainerSchema[] = [];

    const walk = (list: SchemaNode[]): void => {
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

const stepContainerMap = computed(() => {
    const map = new Map<string, ContainerSchema>();
    for (const step of collectSteps(runtime.schema.value.schema)) {
        map.set(step.name, step);
    }
    return map;
});

const visibleSteps = computed<StepRuntimeState[]>(() => runtime.visibleSteps.value);
const currentIndex = computed<number>(() => runtime.currentStepIndex.value);

const effectiveNavigation = computed<WizardNavigation>(
    () => props.navigation ?? runtime.schema.value.ui.wizardNavigation,
);

const shouldShowProgress = computed<boolean>(
    () => props.showProgress ?? runtime.schema.value.ui.showProgress,
);

const progressPercent = computed<number>(() => {
    const total = visibleSteps.value.length;
    if (total === 0 || currentIndex.value < 0) {
        return 0;
    }
    return Math.round(((currentIndex.value + 1) / total) * 100);
});

const activeStepContainer = computed<ContainerSchema | null>(() => {
    const name = runtime.activeStep.value ?? visibleSteps.value[0]?.name;
    if (!name) {
        return null;
    }
    return stepContainerMap.value.get(name) ?? null;
});

const stepLayoutComponent = computed(() => registry.resolveLayout('step') ?? StepLayout);

const hasExplicitStepActions = computed<boolean>(() => {
    return runtime.schema.value.actions.items.some(
        (action) => action.type === 'next_step' || action.type === 'previous_step',
    );
});

const earlyEndEl = useTemplateRef<HTMLElement>('earlyEndEl');
let isDisposed = false;
onScopeDispose(() => {
    isDisposed = true;
});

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

const earlyEnd = computed(() => runtime.earlyEnd.value);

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

const hasPrevious = computed<boolean>(
    () =>
        earlyEnd.value !== null ||
        runtime.stepHistory.value.length > 1 ||
        currentIndex.value > 0,
);
const hasNext = computed<boolean>(
    () => earlyEnd.value === null && activeTransition.value.kind !== 'complete',
);

const liveAnnouncement = computed<string>(() => {
    if (earlyEnd.value !== null) {
        const msg = earlyEnd.value.message?.trim();
        return msg ? `Form ended early: ${msg}` : 'Form ended early. Ready to submit.';
    }
    if (visibleSteps.value.length > 0 && activeStepContainer.value) {
        const title = runtime.interpolate(
            activeStepContainer.value.label || activeStepContainer.value.name,
        );
        return `Step ${Math.max(1, currentIndex.value + 1)} of ${visibleSteps.value.length}: ${title}`;
    }
    return '';
});

watch(earlyEnd, async (next) => {
    if (!next) {
        return;
    }
    await nextTick();
    if (isDisposed || !earlyEnd.value) {
        return;
    }
    earlyEndEl.value?.focus();
});

const checkIcon = computed(() => registry.resolveIcon('check'));
const alertIcon = computed(() => registry.resolveIcon('alert-circle'));
const loaderIcon = computed(() => registry.resolveIcon('loader-circle'));

function submitEarlyEnd(): void {
    const requestedAction = earlyEnd.value?.submitAction;
    if (requestedAction) {
        const matched = runtime.schema.value.actions.items.find(
            (item) => item.name === requestedAction,
        );
        if (matched) {
            void runtime.requestAction(matched);
            return;
        }
    }
    const primarySubmit =
        runtime.schema.value.actions.items.find(
            (item) => item.type === 'submit' && item.variant === 'primary',
        ) ?? runtime.schema.value.actions.items.find((item) => item.type === 'submit');
    if (primarySubmit) {
        void runtime.requestAction(primarySubmit);
        return;
    }
    void runtime.submit();
}

function isStepDirty(stepName: string): boolean {
    const container = stepContainerMap.value.get(stepName);
    return container ? runtime.isContainerDirty(container) : false;
}

function isStepButtonDisabled(index: number): boolean {
    if (effectiveNavigation.value === 'free') {
        return false;
    }
    return currentIndex.value !== -1 && index > currentIndex.value + 1;
}

function getStepButtonClasses(step: StepRuntimeState, index: number): string {
    const base =
        'group flex w-full items-center gap-2.5 rounded-[var(--radius-fb-input)] border px-3 py-2 text-start text-sm fb-touch-target motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring disabled:cursor-not-allowed disabled:opacity-50';

    if (step.status === 'has-errors') {
        return cn(base, 'border-fb-danger/60 bg-fb-danger/5 text-fb-danger');
    }
    if (step.status === 'active') {
        return cn(base, 'border-fb-primary bg-fb-primary/10 font-semibold text-fb-foreground');
    }
    if (step.status === 'complete') {
        return cn(base, 'border-fb-success/40 bg-fb-surface text-fb-foreground hover:bg-fb-surface-muted');
    }
    if (step.status === 'skipped') {
        return cn(base, 'border-dashed border-fb-border bg-fb-surface-muted/30 text-fb-muted italic');
    }
    if (isStepButtonDisabled(index)) {
        return cn(base, 'border-fb-border bg-fb-surface-muted/40 text-fb-muted');
    }
    return cn(base, 'border-fb-border bg-fb-surface text-fb-muted hover:bg-fb-surface-muted hover:text-fb-foreground');
}

function getIndicatorClasses(step: StepRuntimeState): string {
    const base =
        'inline-flex size-6 shrink-0 items-center justify-center rounded-full text-xs font-semibold';

    if (step.status === 'has-errors') {
        return cn(base, 'bg-fb-danger text-fb-danger-foreground');
    }
    if (step.status === 'active') {
        return cn(base, 'bg-fb-primary text-fb-primary-foreground');
    }
    if (step.status === 'complete') {
        return cn(base, 'bg-fb-success text-fb-success-foreground');
    }
    if (step.status === 'skipped') {
        return cn(base, 'border border-dashed border-fb-border bg-fb-surface-muted/50 text-fb-muted');
    }
    return cn(base, 'border border-fb-border bg-fb-surface-muted text-fb-muted');
}

function handleStepClick(stepName: string, index: number): void {
    if (isStepButtonDisabled(index)) {
        return;
    }
    if (effectiveNavigation.value === 'free') {
        void runtime.goToStep(stepName, { skipValidation: true });
        return;
    }
    void runtime.goToStep(stepName);
}

function handleNextClick(): void {
    const transition = activeTransition.value;
    // shortcut: end_early falls back to runtime.nextStep() (still validates linear schemas), update when nextStep() accepts { skipValidation }.
    if (
        effectiveNavigation.value === 'free' &&
        runtime.schema.value.ui.wizardNavigation === 'linear' &&
        (transition.kind === 'next' || transition.kind === 'jump')
    ) {
        void runtime.goToStep(transition.target, { skipValidation: true });
        return;
    }
    void runtime.nextStep();
}
</script>

<template>
    <div v-if="visibleSteps.length > 0" class="space-y-5">
        <div v-if="shouldShowProgress" class="space-y-2 print:hidden">
            <div class="flex items-center justify-between text-xs text-fb-muted">
                <span>
                    Step {{ Math.max(1, currentIndex + 1) }} of {{ visibleSteps.length }}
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

        <nav aria-label="Form steps" class="print:hidden">
            <ol class="flex flex-wrap gap-2">
                <li
                    v-for="(step, idx) in visibleSteps"
                    :key="step.name"
                    class="min-w-[10rem] flex-1"
                >
                    <button
                        type="button"
                        :data-form-step="step.name"
                        :data-form-step-state="idx === currentIndex ? 'current' : step.status"
                        :data-state="step.status"
                        :aria-current="idx === currentIndex ? 'step' : undefined"
                        :disabled="isStepButtonDisabled(idx)"
                        :class="getStepButtonClasses(step, idx)"
                        @click="handleStepClick(step.name, idx)"
                    >
                        <span :class="getIndicatorClasses(step)" aria-hidden="true">
                            <component
                                :is="alertIcon"
                                v-if="step.status === 'has-errors' && alertIcon"
                                class="size-3.5"
                            />
                            <svg
                                v-else-if="step.status === 'has-errors'"
                                class="size-3.5"
                                viewBox="0 0 24 24"
                                fill="none"
                                stroke="currentColor"
                                stroke-width="2.5"
                            >
                                <path d="M12 8v5m0 3.5h.01" stroke-linecap="round" />
                            </svg>
                            <component
                                :is="checkIcon"
                                v-else-if="step.status === 'complete' && checkIcon"
                                class="size-3.5"
                            />
                            <svg
                                v-else-if="step.status === 'complete'"
                                class="size-3.5"
                                viewBox="0 0 24 24"
                                fill="none"
                                stroke="currentColor"
                                stroke-width="2.5"
                            >
                                <path d="m5 12 4.5 4.5L19 7" stroke-linecap="round" stroke-linejoin="round" />
                            </svg>
                            <span v-else-if="step.status === 'skipped'">—</span>
                            <span v-else>{{ idx + 1 }}</span>
                        </span>

                        <span class="min-w-0 flex-1 truncate">
                            {{ step.label }}
                            <span v-if="step.status === 'skipped'" class="sr-only"> (skipped)</span>
                        </span>

                        <span
                            v-if="isStepDirty(step.name)"
                            class="inline-block size-1.5 shrink-0 rounded-full bg-fb-warning"
                            title="Unsaved changes"
                        >
                            <span class="sr-only">Unsaved changes</span>
                        </span>

                        <span
                            v-if="step.errorCount > 0"
                            class="inline-flex min-w-5 shrink-0 items-center justify-center rounded-full bg-fb-danger px-1.5 py-0.5 text-[11px] font-semibold leading-none text-fb-danger-foreground"
                        >
                            {{ step.errorCount }}
                            <span class="sr-only">
                                {{ step.errorCount === 1 ? 'error' : 'errors' }}
                            </span>
                        </span>
                    </button>
                </li>
            </ol>
        </nav>

        <span
            class="sr-only"
            role="status"
            aria-live="polite"
            aria-atomic="true"
        >
            {{ liveAnnouncement }}
        </span>

        <div
            v-if="earlyEnd"
            ref="earlyEndEl"
            tabindex="-1"
            role="region"
            aria-label="Form completion"
            data-state="early-end"
            class="space-y-4 rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-6 text-start focus:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
        >
            <div class="space-y-1.5">
                <p
                    v-if="earlyEnd.outcome"
                    class="text-xs font-semibold uppercase tracking-wide text-fb-muted"
                >
                    {{ earlyEnd.outcome }}
                </p>
                <p class="text-sm text-fb-foreground">
                    {{
                        earlyEnd.message ??
                        'Based on your answers, no further steps are required. You can go back to edit your answers or submit now.'
                    }}
                </p>
            </div>

            <div class="flex items-center justify-between gap-2 pt-2 print:hidden">
                <button
                    type="button"
                    data-form-action="previous_step"
                    :class="
                        cn(
                            'inline-flex items-center gap-2 rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium fb-touch-target motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2',
                            ACTION_VARIANT_CLASSES.outline,
                        )
                    "
                    @click="runtime.clearEarlyEnd()"
                >
                    Back
                </button>

                <button
                    type="button"
                    data-form-action="submit"
                    :disabled="runtime.submitting.value"
                    :class="
                        cn(
                            'inline-flex items-center gap-2 rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium fb-touch-target motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50',
                            ACTION_VARIANT_CLASSES.primary,
                        )
                    "
                    @click="submitEarlyEnd()"
                >
                    <span>{{ runtime.submitting.value ? 'Submitting...' : 'Submit' }}</span>
                </button>
            </div>
        </div>

        <Transition
            v-else
            mode="out-in"
            enter-active-class="motion-safe:transition-opacity motion-safe:duration-150"
            enter-from-class="opacity-0"
            enter-to-class="opacity-100"
            leave-active-class="motion-safe:transition-opacity motion-safe:duration-100"
            leave-from-class="opacity-100"
            leave-to-class="opacity-0"
        >
            <component
                :is="stepLayoutComponent"
                v-if="activeStepContainer"
                :key="activeStepContainer.name"
                :node="activeStepContainer"
            />
        </Transition>

        <div
            v-if="!earlyEnd && !hasExplicitStepActions && (hasPrevious || hasNext)"
            class="flex items-center justify-between gap-2 pt-2 print:hidden"
        >
            <button
                v-if="hasPrevious"
                type="button"
                data-form-action="previous_step"
                :class="
                    cn(
                        'inline-flex items-center gap-2 rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium fb-touch-target motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2',
                        ACTION_VARIANT_CLASSES.outline,
                    )
                "
                @click="runtime.previousStep()"
            >
                Back
            </button>
            <span v-else />

            <button
                v-if="hasNext"
                type="button"
                data-form-action="next_step"
                :disabled="runtime.validating.value"
                :class="
                    cn(
                        'inline-flex items-center gap-2 rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium fb-touch-target motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50',
                        ACTION_VARIANT_CLASSES.primary,
                    )
                "
                @click="handleNextClick()"
            >
                <component
                    :is="loaderIcon"
                    v-if="runtime.validating.value && loaderIcon"
                    class="size-4 motion-safe:animate-spin"
                    aria-hidden="true"
                />
                <svg
                    v-else-if="runtime.validating.value"
                    class="size-4 motion-safe:animate-spin"
                    viewBox="0 0 24 24"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="2"
                    aria-hidden="true"
                >
                    <circle cx="12" cy="12" r="9" class="opacity-25" />
                    <path d="M21 12a9 9 0 0 0-9-9" stroke-linecap="round" />
                </svg>
                <span>{{ runtime.validating.value ? 'Validating...' : 'Next' }}</span>
            </button>
        </div>
    </div>
</template>
