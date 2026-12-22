<script setup lang="ts">
import { computed } from 'vue';
import {
    useFormBuilderRegistry,
    useFormRuntime,
    useNextHeadingLevel,
    useRepeaterRow,
} from '../../composables/context';
import { cn } from '../../engine/cn';
import { buildSectionId } from '../../engine/id';
import {
    DENSITY_CLASSES,
    THEME_PRESET_CLASSES,
    resolveGapClass,
    resolveGridColsClass,
} from '../../engine/theme';
import { DATA_SLOT } from '../../registry/constants';
import type { ContainerSchema, RepeaterRowScope } from '../../types';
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

const containerState = computed(() =>
    runtime.getContainerState(
        props.node,
        effectiveRowScope.value,
        props.parentVisible,
        props.parentDisabled,
        props.parentReadonly,
    ),
);

const preset = computed(() => runtime.schema.value.ui.theme);
const density = computed(() => runtime.schema.value.ui.density);
const headingTag = computed<string>(() => `h${headingLevel.value}`);
const poolIcon = computed(() => registry.resolveIcon(props.node.icon));

const poolAnchorId = computed<string>(() =>
    buildSectionId(runtime.schema.value.id, props.node.path || props.node.name || 'pool'),
);

const columns = computed<number>(() => {
    const raw = props.node.props.columns;
    return typeof raw === 'number' && Number.isFinite(raw) ? raw : runtime.schema.value.ui.columns;
});

const gap = computed<number>(() => {
    const raw = props.node.props.gap;
    return typeof raw === 'number' && Number.isFinite(raw) ? raw : runtime.schema.value.ui.gap;
});

const resolvedLabel = computed<string | null>(() => {
    const raw = props.node.label ?? (typeof props.node.props.heading === 'string' ? props.node.props.heading : null);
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

const showCount = computed<boolean>(() => props.node.props.showCount !== false);

const drawnCountLabel = computed<string>(() => {
    const count = props.node.children.length;
    return count === 1 ? '1 question' : `${count} questions`;
});

const hasHeader = computed<boolean>(() =>
    Boolean(resolvedLabel.value || resolvedDescription.value || (showCount.value && props.node.children.length > 0)),
);

const sectionClasses = computed<string>(() =>
    cn(
        THEME_PRESET_CLASSES[preset.value].section,
        'scroll-mt-20 break-inside-avoid print:border print:border-fb-border print:shadow-none',
    ),
);

const paddingClasses = computed<string>(() => DENSITY_CLASSES[density.value].sectionPadding);
const bodyGridClasses = computed<string>(() =>
    cn('grid', resolveGridColsClass(columns.value), resolveGapClass(gap.value)),
);
</script>

<template>
    <section
        v-if="containerState.visible"
        :id="poolAnchorId"
        data-slot="question-pool"
        :data-pool-name="props.node.name"
        :data-invalid="containerState.errorCount > 0 ? 'true' : undefined"
        :data-dirty="containerState.isDirty ? 'true' : undefined"
        :class="sectionClasses"
    >
        <div
            v-if="hasHeader"
            :data-slot="DATA_SLOT.sectionHeader"
            :class="cn('border-b border-fb-border text-start', paddingClasses)"
        >
            <div class="flex items-start justify-between gap-3">
                <div class="flex min-w-0 items-start gap-2.5">
                    <component
                        :is="poolIcon"
                        v-if="poolIcon"
                        class="mt-0.5 size-4 shrink-0 text-fb-muted"
                        aria-hidden="true"
                    />
                    <div class="min-w-0 space-y-0.5">
                        <div class="flex flex-wrap items-center gap-2">
                            <component
                                :is="headingTag"
                                v-if="resolvedLabel"
                                class="text-base font-semibold text-fb-foreground"
                            >
                                {{ resolvedLabel }}
                            </component>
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
                        <p v-if="resolvedDescription" class="text-sm text-fb-muted">
                            {{ resolvedDescription }}
                        </p>
                    </div>
                </div>

                <span
                    v-if="showCount && props.node.children.length > 0"
                    data-slot="question-pool-count"
                    class="shrink-0 text-xs font-medium text-fb-muted tabular-nums"
                >
                    {{ drawnCountLabel }}
                </span>
            </div>
        </div>

        <div :data-slot="DATA_SLOT.sectionBody" :class="cn('space-y-4', paddingClasses)">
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

            <p v-if="props.node.children.length === 0" class="text-start text-sm text-fb-muted">
                No questions available in this pool.
            </p>

            <div v-else :class="bodyGridClasses">
                <FormNode
                    v-for="child in props.node.children"
                    :key="child.path || child.name"
                    :node="child"
                    :parent-visible="containerState.visible"
                    :parent-disabled="containerState.disabled"
                    :parent-readonly="containerState.readonly"
                    :row-scope="effectiveRowScope"
                />
            </div>
        </div>
    </section>
</template>
