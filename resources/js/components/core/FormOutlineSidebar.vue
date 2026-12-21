<script setup lang="ts">
import {
    computed,
    nextTick,
    onScopeDispose,
    shallowRef,
    watch,
} from 'vue';
import {
    useFormBuilderRegistry,
    useOptionalFormRuntime,
} from '../../composables/context';
import { cn } from '../../engine/cn';
import { isEmptyValue } from '../../engine/evaluateCondition';
import { buildSectionId } from '../../engine/id';
import { DATA_SLOT } from '../../registry/constants';
import type { ContainerSchema, FieldSchema, SchemaNode } from '../../types';

const TRANSPARENT_CONTAINERS = new Set<string>(['grid', 'columns', 'flex', 'group']);
const SKIPPED_CONTAINERS = new Set<string>(['repeater', 'table_repeater', 'block_builder', 'step']);

interface OutlineSectionItem {
    sectionKey: string;
    anchorId: string;
    label: string;
    complete: boolean;
    isDirty: boolean;
    errorCount: number;
}

const props = withDefaults(
    defineProps<{
        position?: 'left' | 'right';
        title?: string;
    }>(),
    {
        position: undefined,
        title: 'On this page',
    },
);

const runtime = useOptionalFormRuntime();
const registry = useFormBuilderRegistry();
const checkIcon = computed(() => registry.resolveIcon('check'));

const effectivePosition = computed<'left' | 'right'>(() => {
    if (props.position === 'left' || props.position === 'right') {
        return props.position;
    }
    const cfg = runtime?.schema.value.ui.outlineSidebar;
    if (cfg && typeof cfg === 'object' && (cfg.position === 'left' || cfg.position === 'right')) {
        return cfg.position;
    }
    return 'right';
});

function collectVisibleRequiredFields(
    nodes: readonly SchemaNode[],
    parentVisible: boolean,
    parentDisabled: boolean,
    parentReadonly: boolean,
): FieldSchema[] {
    if (!runtime) {
        return [];
    }
    const requiredFields: FieldSchema[] = [];

    const walk = (
        list: readonly SchemaNode[],
        vis: boolean,
        dis: boolean,
        ro: boolean,
    ): void => {
        for (const node of list) {
            if (node.nodeType === 'display') {
                continue;
            }
            if (node.nodeType === 'container') {
                if (SKIPPED_CONTAINERS.has(node.component)) {
                    continue;
                }
                const cState = runtime.getContainerState(node, null, vis, dis, ro);
                if (cState.visible) {
                    walk(node.children, cState.visible, cState.disabled, cState.readonly);
                }
                continue;
            }
            const fState = runtime.getFieldState(node, null, vis, dis, ro);
            if (fState.visible && fState.required) {
                requiredFields.push(node);
            }
        }
    };

    walk(nodes, parentVisible, parentDisabled, parentReadonly);
    return requiredFields;
}

function collectVisibleSections(nodes: readonly SchemaNode[]): ContainerSchema[] {
    if (!runtime) {
        return [];
    }
    const found: ContainerSchema[] = [];

    const walk = (list: readonly SchemaNode[], parentVisible: boolean): void => {
        for (const node of list) {
            if (node.nodeType !== 'container') {
                continue;
            }
            if (SKIPPED_CONTAINERS.has(node.component)) {
                continue;
            }
            if (node.component === 'section') {
                const cState = runtime.getContainerState(node, null, parentVisible);
                if (cState.visible) {
                    found.push(node);
                }
                continue;
            }
            if (TRANSPARENT_CONTAINERS.has(node.component)) {
                const cState = runtime.getContainerState(node, null, parentVisible);
                if (cState.visible) {
                    walk(node.children, true);
                }
            }
        }
    };

    walk(nodes, true);
    return found;
}

const sections = computed<OutlineSectionItem[]>(() => {
    if (!runtime) {
        return [];
    }
    const formId = runtime.schema.value.id;
    return collectVisibleSections(runtime.schema.value.schema).map((section) => {
        const sectionKey = section.path || section.name;
        const anchorId = buildSectionId(formId, sectionKey);
        const cState = runtime.getContainerState(section, null, true);
        const requiredFields = collectVisibleRequiredFields(
            section.children,
            cState.visible,
            cState.disabled,
            cState.readonly,
        );
        const allRequiredFilled = requiredFields.every(
            (field) => !isEmptyValue(runtime.getValue(field.path)),
        );
        const complete = cState.errorCount === 0 && allRequiredFilled;
        const rawLabel = section.label?.trim() || section.name.trim() || 'Section';

        return {
            sectionKey,
            anchorId,
            label: runtime.interpolate(rawLabel),
            complete,
            isDirty: cState.isDirty,
            errorCount: cState.errorCount,
        };
    });
});

const activeSectionId = shallowRef<string | null>(null);
const sectionIdSignature = computed<string>(() =>
    sections.value.map((item) => item.anchorId).join('\0'),
);

let observer: IntersectionObserver | null = null;
const intersectingIds = new Set<string>();
let isDisposed = false;

function disconnectObserver(): void {
    if (observer) {
        observer.disconnect();
        observer = null;
    }
    intersectingIds.clear();
}

function setupObserver(): void {
    disconnectObserver();
    if (
        isDisposed ||
        typeof window === 'undefined' ||
        typeof document === 'undefined' ||
        typeof IntersectionObserver === 'undefined'
    ) {
        return;
    }
    if (sections.value.length === 0) {
        return;
    }

    const orderedIds = sections.value.map((item) => item.anchorId);
    const localObserver = new IntersectionObserver(
        (entries) => {
            for (const entry of entries) {
                const id = entry.target.id;
                if (!id) {
                    continue;
                }
                if (entry.isIntersecting) {
                    intersectingIds.add(id);
                } else {
                    intersectingIds.delete(id);
                }
            }
            const firstVisible = orderedIds.find((id) => intersectingIds.has(id));
            if (firstVisible) {
                activeSectionId.value = firstVisible;
            }
        },
        {
            rootMargin: '-15% 0px -70% 0px',
            threshold: 0,
        },
    );

    observer = localObserver;
    for (const id of orderedIds) {
        const el = document.getElementById(id);
        if (el) {
            localObserver.observe(el);
        }
    }
}

watch(
    sections,
    (list) => {
        if (list.length === 0) {
            activeSectionId.value = null;
            return;
        }
        const stillExists =
            activeSectionId.value !== null &&
            list.some((item) => item.anchorId === activeSectionId.value);
        if (!stillExists) {
            activeSectionId.value = list[0]?.anchorId ?? null;
        }
    },
    { immediate: true },
);

watch(
    sectionIdSignature,
    () => {
        void nextTick(() => {
            setupObserver();
        });
    },
    { immediate: true },
);

onScopeDispose(() => {
    isDisposed = true;
    disconnectObserver();
});

async function handleSelect(item: OutlineSectionItem): Promise<void> {
    if (!runtime) {
        return;
    }
    runtime.requestRevealPath(item.sectionKey);
    activeSectionId.value = item.anchorId;
    await nextTick();
    if (isDisposed || typeof document === 'undefined') {
        return;
    }
    const target = document.getElementById(item.anchorId);
    if (!target) {
        return;
    }
    const reduceMotion =
        typeof window !== 'undefined' &&
        window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
    if (typeof target.scrollIntoView === 'function') {
        target.scrollIntoView({
            behavior: reduceMotion ? 'auto' : 'smooth',
            block: 'start',
        });
    }
}
</script>

<template>
    <nav
        v-if="sections.length > 0"
        :aria-label="props.title"
        :data-slot="DATA_SLOT.outlineSidebar"
        :data-position="effectivePosition"
        class="hidden print:hidden lg:sticky lg:top-6 lg:block"
    >
        <p class="mb-2 text-xs font-semibold tracking-wide text-fb-muted uppercase">
            {{ props.title }}
        </p>
        <ul class="space-y-1 border-s border-fb-border-subtle ps-2">
            <li v-for="item in sections" :key="item.anchorId">
                <a
                    :href="`#${item.anchorId}`"
                    :data-section-key="item.sectionKey"
                    :aria-current="activeSectionId === item.anchorId ? 'location' : undefined"
                    :class="
                        cn(
                            'flex items-center gap-2 rounded-[var(--radius-fb-input)] px-2.5 py-1.5 text-sm fb-touch-target motion-safe:transition-colors',
                            'focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring',
                            activeSectionId === item.anchorId
                                ? 'bg-fb-primary/10 font-semibold text-fb-primary'
                                : 'text-fb-muted hover:bg-fb-surface-muted hover:text-fb-foreground',
                        )
                    "
                    @click.prevent="handleSelect(item)"
                >
                    <span class="min-w-0 flex-1 truncate">{{ item.label }}</span>

                    <span
                        v-if="item.isDirty"
                        class="inline-block size-2 shrink-0 rounded-full bg-fb-warning"
                        title="Unsaved changes"
                    >
                        <span class="sr-only">Unsaved changes</span>
                    </span>

                    <span
                        v-if="item.errorCount > 0"
                        class="inline-flex min-w-5 shrink-0 items-center justify-center rounded-full bg-fb-danger px-1.5 py-0.5 text-[11px] font-semibold leading-none text-fb-danger-foreground"
                    >
                        {{ item.errorCount }}
                        <span class="sr-only">
                            {{ item.errorCount === 1 ? 'error' : 'errors' }}
                        </span>
                    </span>

                    <span
                        v-else-if="item.complete"
                        class="inline-flex shrink-0 items-center text-fb-success"
                    >
                        <component
                            :is="checkIcon"
                            v-if="checkIcon"
                            class="size-3.5"
                            aria-hidden="true"
                        />
                        <svg
                            v-else
                            class="size-3.5"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="2.5"
                            aria-hidden="true"
                        >
                            <path d="m5 12 4.5 4.5L19 7" stroke-linecap="round" stroke-linejoin="round" />
                        </svg>
                        <span class="sr-only">Complete</span>
                    </span>
                </a>
            </li>
        </ul>
    </nav>
</template>
