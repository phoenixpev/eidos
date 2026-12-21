<script setup lang="ts">
import {
    AccordionContent,
    AccordionHeader,
    AccordionItem,
    AccordionRoot,
    AccordionTrigger,
    TabsContent,
    TabsList,
    TabsRoot,
    TabsTrigger,
} from 'reka-ui';
import { computed, inject, shallowRef, watch } from 'vue';
import {
    useFormBuilderRegistry,
    useFormRuntime,
    useNextHeadingLevel,
    useRepeaterRow,
} from '../../composables/context';
import { cn } from '../../engine/cn';
import { nodeTreeContainsPath } from '../../engine/path';
import { BREAKPOINT_MAX_WIDTH_PX, resolveGapClass, resolveGridColsClass } from '../../engine/theme';
import { DATA_SLOT } from '../../registry/constants';
import type { CollapseBreakpoint, ContainerSchema, RepeaterRowScope } from '../../types';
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

const headingTag = computed<string>(() => `h${headingLevel.value}`);

const resolvedTabsLabel = computed<string>(() => {
    const raw = props.node.label;
    if (!raw) {
        return 'Form sections';
    }
    const interpolated = runtime.interpolate(raw, effectiveRowScope.value);
    return interpolated.trim().length > 0 ? interpolated : 'Form sections';
});

const tabEntries = computed(() => {
    return props.node.children
        .filter(
            (child): child is ContainerSchema =>
                child.nodeType === 'container' && child.component === 'tab',
        )
        .map((tab) => {
            const interpolatedLabel = tab.label
                ? runtime.interpolate(tab.label, effectiveRowScope.value)
                : '';
            const interpolatedDescription = tab.description
                ? runtime.interpolate(tab.description, effectiveRowScope.value)
                : '';

            return {
                node: tab,
                state: runtime.getContainerState(
                    tab,
                    props.rowScope ?? null,
                    containerState.value.visible,
                    containerState.value.disabled,
                    containerState.value.readonly,
                ),
                icon: registry.resolveIcon(tab.icon),
                key: tab.name || tab.path,
                label: interpolatedLabel.trim().length > 0 ? interpolatedLabel : tab.name,
                description: interpolatedDescription.trim().length > 0 ? interpolatedDescription : null,
            };
        })
        .filter((entry) => entry.state.visible);
});

const defaultTab = computed<string>(() => {
    const requested = props.node.props.activeTab ?? props.node.props.defaultTab;
    if (typeof requested === 'string' && tabEntries.value.some((t) => t.key === requested)) {
        return requested;
    }
    return tabEntries.value[0]?.key ?? '';
});

const activeTab = shallowRef<string>(defaultTab.value);
const chevronIcon = computed(() => registry.resolveIcon('chevron-down'));

const collapseBreakpoint = computed<CollapseBreakpoint | null>(() => {
    const raw = props.node.props.collapseToAccordionOn;
    if (raw === 'sm' || raw === 'md' || raw === 'lg' || raw === 'xl') {
        return raw;
    }
    return null;
});

const matchesCollapseBreakpoint = shallowRef(false);

watch(
    collapseBreakpoint,
    (bp, _prev, onCleanup) => {
        if (!bp || typeof window === 'undefined' || typeof window.matchMedia !== 'function') {
            matchesCollapseBreakpoint.value = false;
            return;
        }
        const mql = window.matchMedia(`(max-width: ${BREAKPOINT_MAX_WIDTH_PX[bp]}px)`);
        matchesCollapseBreakpoint.value = mql.matches;
        const handleChange = (event: MediaQueryListEvent): void => {
            matchesCollapseBreakpoint.value = event.matches;
        };
        mql.addEventListener('change', handleChange);
        onCleanup(() => {
            mql.removeEventListener('change', handleChange);
        });
    },
    { immediate: true },
);

const isAccordionMode = computed<boolean>(
    () => !isViewMode.value && matchesCollapseBreakpoint.value,
);

watch(isAccordionMode, (accordionNow) => {
    if (!accordionNow && !activeTab.value && tabEntries.value.length > 0) {
        activeTab.value = defaultTab.value;
    }
});

watch(
    tabEntries,
    (entries) => {
        if (entries.length === 0) {
            activeTab.value = '';
            return;
        }
        if (activeTab.value === '' && isAccordionMode.value) {
            return;
        }
        if (!entries.some((entry) => entry.key === activeTab.value)) {
            const first = entries[0];
            if (first) {
                activeTab.value = first.key;
            }
        }
    },
    { immediate: true },
);

watch(
    () => runtime.revealRequest.value,
    (req) => {
        if (!req) {
            return;
        }
        const matched = tabEntries.value.find(
            (entry) =>
                entry.key === req.path ||
                entry.node.path === req.path ||
                nodeTreeContainsPath(entry.node.children, req.path, effectiveRowScope.value),
        );
        if (matched) {
            activeTab.value = matched.key;
        }
    },
    { immediate: true },
);

const gap = computed<number>(() => {
    const raw = props.node.props.gap;
    return typeof raw === 'number' && Number.isFinite(raw) ? raw : runtime.schema.value.ui.gap;
});

function getTabGridClasses(tab: ContainerSchema): string {
    const cols =
        typeof tab.props.columns === 'number' && Number.isFinite(tab.props.columns)
            ? tab.props.columns
            : runtime.schema.value.ui.columns;
    const tabGap =
        typeof tab.props.gap === 'number' && Number.isFinite(tab.props.gap)
            ? tab.props.gap
            : gap.value;
    return cn('grid', resolveGridColsClass(cols), resolveGapClass(tabGap));
}

function handleTabChange(next: string | number): void {
    activeTab.value = String(next);
}

function handleAccordionChange(next: string | string[] | undefined): void {
    activeTab.value = typeof next === 'string' ? next : '';
}
</script>

<template>
    <div
        v-if="containerState.visible && tabEntries.length > 0"
        :data-invalid="containerState.errorCount > 0 ? 'true' : undefined"
        :data-dirty="containerState.isDirty ? 'true' : undefined"
        class="space-y-3"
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

        <div v-if="isViewMode" class="space-y-6">
            <section
                v-for="tab in tabEntries"
                :key="tab.key"
                class="space-y-3 break-inside-avoid rounded-[var(--radius-fb-card)] border border-fb-border p-4 print:border-0 print:p-0"
            >
                <div class="flex items-center gap-2 border-b border-fb-border pb-2 text-start">
                    <component
                        :is="tab.icon"
                        v-if="tab.icon"
                        class="size-4 shrink-0 text-fb-muted"
                        aria-hidden="true"
                    />
                    <component :is="headingTag" class="text-sm font-semibold text-fb-foreground">
                        {{ tab.label }}
                    </component>
                </div>
                <p v-if="tab.description" class="text-start text-sm text-fb-muted">
                    {{ tab.description }}
                </p>
                <div :class="getTabGridClasses(tab.node)">
                    <FormNode
                        v-for="child in tab.node.children"
                        :key="child.path || child.name"
                        :node="child"
                        :parent-visible="tab.state.visible"
                        :parent-disabled="tab.state.disabled"
                        :parent-readonly="tab.state.readonly"
                        :row-scope="props.rowScope"
                    />
                </div>
            </section>
        </div>

        <AccordionRoot
            v-else-if="isAccordionMode"
            type="single"
            collapsible
            :unmount-on-hide="false"
            :model-value="activeTab || undefined"
            data-layout-mode="accordion"
            class="space-y-2"
            @update:model-value="handleAccordionChange"
        >
            <AccordionItem
                v-for="tab in tabEntries"
                :key="tab.key"
                :value="tab.key"
                :disabled="tab.state.disabled"
                class="overflow-hidden rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface"
            >
                <AccordionHeader :as="headingTag" class="m-0">
                    <AccordionTrigger
                        class="flex w-full items-center justify-between gap-3 px-4 py-3 text-start text-sm font-medium text-fb-foreground fb-touch-target focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-fb-ring disabled:cursor-not-allowed disabled:opacity-50"
                    >
                        <span class="flex min-w-0 items-center gap-2">
                            <component
                                :is="tab.icon"
                                v-if="tab.icon"
                                class="size-4 shrink-0 text-fb-muted"
                                aria-hidden="true"
                            />
                            <span class="truncate">{{ tab.label }}</span>
                            <span
                                v-if="tab.state.isDirty"
                                class="inline-block size-1.5 shrink-0 rounded-full bg-fb-warning"
                                title="Unsaved changes"
                            >
                                <span class="sr-only">Unsaved changes</span>
                            </span>
                            <span
                                v-if="tab.state.errorCount > 0"
                                class="inline-flex min-w-5 shrink-0 items-center justify-center rounded-full bg-fb-danger px-1.5 py-0.5 text-[11px] font-semibold leading-none text-fb-danger-foreground"
                            >
                                {{ tab.state.errorCount }}
                                <span class="sr-only">
                                    {{ tab.state.errorCount === 1 ? 'error' : 'errors' }}
                                </span>
                            </span>
                        </span>
                        <component
                            :is="chevronIcon"
                            v-if="chevronIcon"
                            :class="
                                cn(
                                    'size-4 shrink-0 text-fb-muted motion-safe:transition-transform print:hidden',
                                    activeTab === tab.key ? 'rotate-180' : '',
                                )
                            "
                            aria-hidden="true"
                        />
                        <svg
                            v-else
                            :class="
                                cn(
                                    'size-4 shrink-0 text-fb-muted motion-safe:transition-transform print:hidden',
                                    activeTab === tab.key ? 'rotate-180' : '',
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
                <AccordionContent class="space-y-4 border-t border-fb-border p-4 print:block!">
                    <p v-if="tab.description" class="text-start text-sm text-fb-muted">
                        {{ tab.description }}
                    </p>
                    <div
                        v-if="tab.state.compositeErrors.length > 0"
                        :data-slot="DATA_SLOT.fieldError"
                        role="alert"
                        class="rounded-[var(--radius-fb-input)] border border-fb-danger/40 bg-fb-danger/5 px-3 py-2 text-start text-sm text-fb-danger"
                    >
                        <p v-for="(err, idx) in tab.state.compositeErrors" :key="idx">
                            {{ err }}
                        </p>
                    </div>
                    <div :class="getTabGridClasses(tab.node)">
                        <FormNode
                            v-for="child in tab.node.children"
                            :key="child.path || child.name"
                            :node="child"
                            :parent-visible="tab.state.visible"
                            :parent-disabled="tab.state.disabled"
                            :parent-readonly="tab.state.readonly"
                            :row-scope="props.rowScope"
                        />
                    </div>
                </AccordionContent>
            </AccordionItem>
        </AccordionRoot>

        <TabsRoot
            v-else
            :model-value="activeTab"
            :unmount-on-hide="false"
            data-layout-mode="tabs"
            class="space-y-4"
            @update:model-value="handleTabChange"
        >
            <TabsList
                class="flex flex-wrap gap-1 border-b border-fb-border pb-px print:hidden"
                :aria-label="resolvedTabsLabel"
            >
                <TabsTrigger
                    v-for="tab in tabEntries"
                    :key="tab.key"
                    :value="tab.key"
                    :disabled="tab.state.disabled"
                    :class="
                        cn(
                            'inline-flex items-center gap-2 border-b-2 border-transparent px-3 py-2 text-sm font-medium text-fb-muted fb-touch-target',
                            'motion-safe:transition-colors hover:text-fb-foreground',
                            'focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-fb-ring',
                            'data-[state=active]:border-fb-primary data-[state=active]:text-fb-foreground',
                            'disabled:cursor-not-allowed disabled:opacity-50',
                        )
                    "
                >
                    <component
                        :is="tab.icon"
                        v-if="tab.icon"
                        class="size-4 shrink-0"
                        aria-hidden="true"
                    />
                    <span>{{ tab.label }}</span>
                    <span
                        v-if="tab.state.isDirty"
                        class="inline-block size-1.5 rounded-full bg-fb-warning"
                        title="Unsaved changes"
                    >
                        <span class="sr-only">Unsaved changes</span>
                    </span>
                    <span
                        v-if="tab.state.errorCount > 0"
                        class="inline-flex min-w-5 items-center justify-center rounded-full bg-fb-danger px-1.5 py-0.5 text-[11px] font-semibold leading-none text-fb-danger-foreground"
                    >
                        {{ tab.state.errorCount }}
                        <span class="sr-only">
                            {{ tab.state.errorCount === 1 ? 'error' : 'errors' }}
                        </span>
                    </span>
                </TabsTrigger>
            </TabsList>

            <TabsContent
                v-for="tab in tabEntries"
                :key="tab.key"
                :value="tab.key"
                class="space-y-4 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring data-[state=inactive]:hidden print:block! print:space-y-3 print:border-t print:border-fb-border print:pt-4"
            >
                <div class="hidden items-center gap-2 text-start print:flex">
                    <component :is="headingTag" class="text-sm font-semibold text-fb-foreground">
                        {{ tab.label }}
                    </component>
                </div>

                <p v-if="tab.description" class="text-start text-sm text-fb-muted">
                    {{ tab.description }}
                </p>

                <div
                    v-if="tab.state.compositeErrors.length > 0"
                    :data-slot="DATA_SLOT.fieldError"
                    role="alert"
                    class="rounded-[var(--radius-fb-input)] border border-fb-danger/40 bg-fb-danger/5 px-3 py-2 text-start text-sm text-fb-danger"
                >
                    <p v-for="(err, idx) in tab.state.compositeErrors" :key="idx">
                        {{ err }}
                    </p>
                </div>

                <div :class="getTabGridClasses(tab.node)">
                    <FormNode
                        v-for="child in tab.node.children"
                        :key="child.path || child.name"
                        :node="child"
                        :parent-visible="tab.state.visible"
                        :parent-disabled="tab.state.disabled"
                        :parent-readonly="tab.state.readonly"
                        :row-scope="props.rowScope"
                    />
                </div>
            </TabsContent>
        </TabsRoot>
    </div>
</template>
