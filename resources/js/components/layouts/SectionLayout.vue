<script setup lang="ts">
import {
    AccordionContent,
    AccordionHeader,
    AccordionItem,
    AccordionRoot,
    AccordionTrigger,
} from 'reka-ui';
import { computed, inject, shallowRef, watch } from 'vue';
import {
    useFormBuilderRegistry,
    useFormRuntime,
    useNextHeadingLevel,
    useRepeaterRow,
} from '../../composables/context';
import { cn } from '../../engine/cn';
import { buildSectionId } from '../../engine/id';
import { nodeTreeContainsPath } from '../../engine/path';
import {
    DENSITY_CLASSES,
    THEME_PRESET_CLASSES,
    resolveGapClass,
    resolveGridColsClass,
} from '../../engine/theme';
import { DATA_SLOT } from '../../registry/constants';
import type { ContainerSchema, RepeaterRowScope } from '../../types';
import FormNode from '../core/FormNode.vue';
import { FORM_VIEW_MODE_KEY } from '../core/FormProvider.vue';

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
const isViewMode = inject(
    FORM_VIEW_MODE_KEY,
    computed(() => false),
);

const containerState = computed(() =>
    runtime.getContainerState(
        props.node,
        props.rowScope ?? null,
        props.parentVisible,
        props.parentDisabled,
        props.parentReadonly,
    ),
);

const preset = computed(() => runtime.schema.value.ui.theme);
const density = computed(() => runtime.schema.value.ui.density);
const isCollapsible = computed(() => props.node.props.collapsible === true && !isViewMode.value);
const defaultCollapsed = computed(
    () => props.node.props.collapsed === true || props.node.props.defaultCollapsed === true,
);
const itemValue = computed(() => props.node.path || props.node.name || 'section');
const sectionAnchorId = computed<string>(() =>
    buildSectionId(runtime.schema.value.id, props.node.path || props.node.name || 'section'),
);

const accordionValue = shallowRef<string | undefined>(
    defaultCollapsed.value ? undefined : itemValue.value,
);

watch(
    () => runtime.revealRequest.value,
    (req) => {
        if (!req || !isCollapsible.value) {
            return;
        }
        const matchesSelf =
            req.path === props.node.path ||
            req.path === props.node.name ||
            req.path === sectionAnchorId.value;
        if (
            matchesSelf ||
            nodeTreeContainsPath(props.node.children, req.path, effectiveRowScope.value)
        ) {
            accordionValue.value = itemValue.value;
        }
    },
    { immediate: true },
);

const isOpen = computed<boolean>(() => {
    if (!isCollapsible.value) {
        return true;
    }
    return accordionValue.value === itemValue.value;
});

const headingTag = computed<string>(() => `h${headingLevel.value}`);
const sectionIcon = computed(() => registry.resolveIcon(props.node.icon));
const chevronIcon = computed(() => registry.resolveIcon('chevron-down'));

const columns = computed<number>(() => {
    const raw = props.node.props.columns;
    return typeof raw === 'number' && Number.isFinite(raw) ? raw : runtime.schema.value.ui.columns;
});

const gap = computed<number>(() => {
    const raw = props.node.props.gap;
    return typeof raw === 'number' && Number.isFinite(raw) ? raw : runtime.schema.value.ui.gap;
});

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

const hasHeader = computed<boolean>(() => Boolean(resolvedLabel.value || resolvedDescription.value));

const collapsibleTriggerFallback = computed<string | null>(() => {
    if (resolvedLabel.value || resolvedDescription.value) {
        return null;
    }
    return props.node.name.trim() || 'Section';
});
</script>

<template>
    <section
        v-if="containerState.visible"
        :id="sectionAnchorId"
        :data-slot="DATA_SLOT.section"
        :data-state="isOpen ? 'open' : 'closed'"
        :data-invalid="containerState.errorCount > 0 ? 'true' : undefined"
        :data-dirty="containerState.isDirty ? 'true' : undefined"
        :class="sectionClasses"
    >
        <AccordionRoot
            v-if="isCollapsible"
            v-model="accordionValue"
            type="single"
            collapsible
            :unmount-on-hide="false"
        >
            <AccordionItem :value="itemValue">
                <AccordionHeader :as="headingTag" :data-slot="DATA_SLOT.sectionHeader" class="m-0">
                    <AccordionTrigger
                        :class="
                            cn(
                                'flex w-full items-center justify-between gap-3 text-start fb-touch-target',
                                'focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-fb-ring',
                                paddingClasses,
                            )
                        "
                    >
                        <div class="flex min-w-0 items-start gap-2.5">
                            <component
                                :is="sectionIcon"
                                v-if="sectionIcon"
                                class="mt-0.5 size-4 shrink-0 text-fb-muted"
                                aria-hidden="true"
                            />
                            <div class="min-w-0">
                                <div class="flex flex-wrap items-center gap-2">
                                    <span
                                        v-if="resolvedLabel"
                                        class="text-base font-semibold text-fb-foreground"
                                    >
                                        {{ resolvedLabel }}
                                    </span>
                                    <span
                                        v-else-if="collapsibleTriggerFallback"
                                        class="text-base font-semibold text-fb-foreground"
                                    >
                                        {{ collapsibleTriggerFallback }}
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
                                <p
                                    v-if="resolvedDescription"
                                    class="mt-0.5 text-sm font-normal text-fb-muted"
                                >
                                    {{ resolvedDescription }}
                                </p>
                            </div>
                        </div>

                        <component
                            :is="chevronIcon"
                            v-if="chevronIcon"
                            :class="
                                cn(
                                    'size-4 shrink-0 text-fb-muted motion-safe:transition-transform print:hidden',
                                    isOpen ? 'rotate-180' : '',
                                )
                            "
                            aria-hidden="true"
                        />
                        <svg
                            v-else
                            :class="
                                cn(
                                    'size-4 shrink-0 text-fb-muted motion-safe:transition-transform print:hidden',
                                    isOpen ? 'rotate-180' : '',
                                )
                            "
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="2"
                            aria-hidden="true"
                        >
                            <path d="m6 9 6 6 6-6" stroke-linecap="round" stroke-linejoin="round" />
                        </svg>
                    </AccordionTrigger>
                </AccordionHeader>

                <AccordionContent
                    :data-slot="DATA_SLOT.sectionBody"
                    :class="
                        cn(
                            'space-y-4 border-t border-fb-border print:block!',
                            paddingClasses,
                        )
                    "
                >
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
                </AccordionContent>
            </AccordionItem>
        </AccordionRoot>

        <template v-else>
            <div
                v-if="hasHeader"
                :data-slot="DATA_SLOT.sectionHeader"
                :class="cn('border-b border-fb-border text-start', paddingClasses)"
            >
                <div class="flex items-start gap-2.5">
                    <component
                        :is="sectionIcon"
                        v-if="sectionIcon"
                        class="mt-0.5 size-4 shrink-0 text-fb-muted"
                        aria-hidden="true"
                    />
                    <div class="min-w-0 flex-1">
                        <div class="flex flex-wrap items-center gap-2">
                            <component
                                :is="headingTag"
                                v-if="resolvedLabel"
                                class="text-base font-semibold text-fb-foreground"
                            >
                                {{ resolvedLabel }}
                            </component>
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
                        <p v-if="resolvedDescription" class="mt-0.5 text-sm text-fb-muted">
                            {{ resolvedDescription }}
                        </p>
                    </div>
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
    </section>
</template>
