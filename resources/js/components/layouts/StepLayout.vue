<script setup lang="ts">
import { computed } from 'vue';
import {
    useFormBuilderRegistry,
    useFormRuntime,
    useNextHeadingLevel,
    useRepeaterRow,
} from '../../composables/context';
import { cn } from '../../engine/cn';
import { buildStepId } from '../../engine/id';
import {
    DENSITY_CLASSES,
    THEME_PRESET_CLASSES,
    resolveGapClass,
    resolveGridColsClass,
} from '../../engine/theme';
import { DATA_SLOT } from '../../registry/constants';
import type { ContainerSchema, RepeaterRowScope, StepStatus } from '../../types';
import FormNode from '../core/FormNode.vue';

const props = withDefaults(
    defineProps<{
        node: ContainerSchema;
        parentVisible?: boolean;
        parentDisabled?: boolean;
        parentReadonly?: boolean;
        rowScope?: RepeaterRowScope | null;
    }>(),
    {
        parentVisible: true,
        parentDisabled: false,
        parentReadonly: false,
        rowScope: undefined,
    },
);

const runtime = useFormRuntime();
const registry = useFormBuilderRegistry();
const headingLevel = useNextHeadingLevel();
const injectedRowScope = useRepeaterRow();
const effectiveRowScope = computed<RepeaterRowScope | null>(() =>
    props.rowScope !== undefined ? props.rowScope : injectedRowScope.value,
);

const resolvedLabel = computed<string | null>(() => {
    const raw = props.node.label;
    if (!raw) {
        return null;
    }
    const interpolated = runtime.interpolate(raw, effectiveRowScope.value);
    return interpolated.trim().length > 0 ? interpolated : null;
});

const resolvedDescription = computed<string | null>(() => {
    const raw = props.node.description;
    if (!raw) {
        return null;
    }
    const interpolated = runtime.interpolate(raw, effectiveRowScope.value);
    return interpolated.trim().length > 0 ? interpolated : null;
});

const containerState = computed(() =>
    runtime.getContainerState(
        props.node,
        props.rowScope ?? null,
        props.parentVisible,
        props.parentDisabled,
        props.parentReadonly,
    ),
);

const stepMeta = computed(() =>
    runtime.stepStates.value.find((step) => step.name === props.node.name) ?? null,
);

const stepStatus = computed<StepStatus>(() => stepMeta.value?.status ?? 'active');
const stepTitleId = computed(() => `${buildStepId(runtime.schema.value.id, props.node.name)}-title`);
const headingTag = computed<string>(() => `h${headingLevel.value}`);
const iconComponent = computed(() => registry.resolveIcon(props.node.icon));

const preset = computed(() => runtime.schema.value.ui.theme);
const density = computed(() => runtime.schema.value.ui.density);
const isOptional = computed<boolean>(() => props.node.props.optional === true);

const columns = computed<number>(() => {
    const raw = props.node.props.columns;
    return typeof raw === 'number' && Number.isFinite(raw) ? raw : runtime.schema.value.ui.columns;
});

const gap = computed<number>(() => {
    const raw = props.node.props.gap;
    return typeof raw === 'number' && Number.isFinite(raw) ? raw : runtime.schema.value.ui.gap;
});

const cardClasses = computed<string>(() =>
    cn(
        'space-y-4 break-inside-avoid',
        THEME_PRESET_CLASSES[preset.value].section,
        DENSITY_CLASSES[density.value].sectionPadding,
    ),
);

const bodyGridClasses = computed<string>(() =>
    cn('grid', resolveGridColsClass(columns.value), resolveGapClass(gap.value)),
);
</script>

<template>
    <div
        v-if="containerState.visible"
        role="region"
        :aria-labelledby="resolvedLabel ? stepTitleId : undefined"
        :data-form-step="props.node.name"
        :data-state="stepStatus"
        :data-dirty="containerState.isDirty ? 'true' : undefined"
        :data-invalid="containerState.errorCount > 0 ? 'true' : undefined"
        :class="cardClasses"
    >
        <div
            v-if="resolvedLabel || resolvedDescription"
            class="border-b border-fb-border pb-3 text-start"
        >
            <div class="flex flex-wrap items-center gap-2">
                <component
                    :is="iconComponent"
                    v-if="iconComponent"
                    class="size-4 shrink-0 text-fb-muted"
                    aria-hidden="true"
                />
                <component
                    :is="headingTag"
                    v-if="resolvedLabel"
                    :id="stepTitleId"
                    class="text-base font-semibold text-fb-foreground"
                >
                    {{ resolvedLabel }}
                </component>
                <span
                    v-if="isOptional"
                    class="rounded-full bg-fb-surface-muted px-2 py-0.5 text-xs font-medium text-fb-muted"
                >
                    Optional
                </span>
                <span
                    v-if="containerState.isDirty"
                    class="inline-block size-2 rounded-full bg-fb-warning"
                    title="Unsaved changes"
                >
                    <span class="sr-only">Unsaved changes</span>
                </span>
                <span
                    v-if="containerState.errorCount > 0"
                    class="inline-flex items-center rounded-full bg-fb-danger px-2 py-0.5 text-xs font-medium text-fb-danger-foreground"
                >
                    {{ containerState.errorCount }}
                    <span class="sr-only">
                        {{ containerState.errorCount === 1 ? 'error' : 'errors' }}
                    </span>
                </span>
            </div>
            <p v-if="resolvedDescription" class="mt-1 text-sm text-fb-muted">
                {{ resolvedDescription }}
            </p>
        </div>

        <div
            v-if="containerState.compositeErrors.length > 0"
            :data-slot="DATA_SLOT.fieldError"
            role="alert"
            class="rounded-[var(--radius-fb-input)] border border-fb-danger/40 bg-fb-danger/5 px-3 py-2 text-start text-sm text-fb-danger"
        >
            <p v-for="(err, idx) in containerState.compositeErrors" :key="idx">
                {{ err }}
            </p>
        </div>

        <div :class="bodyGridClasses">
            <FormNode
                v-for="child in props.node.children"
                :key="child.path || child.name"
                :node="child"
                :parent-visible="containerState.visible"
                :parent-disabled="containerState.disabled"
                :parent-readonly="containerState.readonly"
                :row-scope="props.rowScope"
            />
        </div>
    </div>
</template>
