<script setup lang="ts">
import {
    AccordionContent,
    AccordionHeader,
    AccordionItem,
    AccordionRoot,
    AccordionTrigger,
    PopoverContent,
    PopoverPortal,
    PopoverRoot,
    PopoverTrigger,
} from 'reka-ui';
import {
    computed,
    defineComponent,
    inject,
    nextTick,
    onScopeDispose,
    ref,
    shallowRef,
    toRaw,
    useTemplateRef,
    watch,
    type PropType,
} from 'vue';
import {
    provideRepeaterRow,
    useFormBuilderRegistry,
    useFormRuntime,
    useNextHeadingLevel,
    useRepeaterRow,
} from '../../composables/context';
import { cn } from '../../engine/cn';
import { evaluateCondition } from '../../engine/evaluateCondition';
import {
    cloneValue,
    deepEqual,
    getBlockBuilderKeys,
    getBlockDefinitions,
    getByPath,
    isBlockBuilderNode,
    isPlainObject,
    remapRepeaterErrors,
    resolveFieldModelPath,
    setByPathMutable,
} from '../../engine/path';
import {
    ACTION_VARIANT_CLASSES,
    DENSITY_CLASSES,
    THEME_PRESET_CLASSES,
    resolveGapClass,
    resolveGridColsClass,
} from '../../engine/theme';
import { DATA_SLOT, REPEATER_COMPONENTS } from '../../registry/constants';
import type {
    BlockDefinitionSchema,
    ContainerSchema,
    RepeaterRowScope,
    SchemaNode,
} from '../../types';
import { FORM_MODAL_DEPTH_KEY } from '../core/FormModal.vue';
import FormNode from '../core/FormNode.vue';
import { FORM_VIEW_MODE_KEY } from '../core/FormProvider.vue';

const BlockItemRowProvider = defineComponent({
    name: 'BlockItemRowProvider',
    props: {
        scope: {
            type: Object as PropType<RepeaterRowScope>,
            required: true,
        },
    },
    setup(providerProps, { slots }) {
        provideRepeaterRow(() => providerProps.scope);
        return () => slots.default?.();
    },
});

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
const injectedRowScope = useRepeaterRow();
const headingLevel = useNextHeadingLevel();
const modalDepth = inject(FORM_MODAL_DEPTH_KEY, 0);
const rootRef = useTemplateRef<HTMLDivElement>('root');
const isViewMode = inject(
    FORM_VIEW_MODE_KEY,
    computed(() => false),
);

const effectiveParentScope = computed<RepeaterRowScope | null>(() => {
    return props.rowScope !== undefined ? props.rowScope : injectedRowScope.value;
});

const blockBuilderPath = computed<string>(() =>
    resolveFieldModelPath(props.node.path, effectiveParentScope.value),
);

const envelopeKeys = computed(() => getBlockBuilderKeys(props.node));
const typeKey = computed<string>(() => envelopeKeys.value.typeKey);
const dataKey = computed<string>(() => envelopeKeys.value.dataKey);

const blockDefinitions = computed<BlockDefinitionSchema[]>(() =>
    getBlockDefinitions(props.node),
);

const blockDefMap = computed(() => {
    const map = new Map<string, BlockDefinitionSchema>();
    for (const def of blockDefinitions.value) {
        map.set(def.type, def);
    }
    return map;
});

const containerState = computed(() =>
    runtime.getContainerState(
        props.node,
        effectiveParentScope.value,
        props.parentVisible,
        props.parentDisabled,
        props.parentReadonly,
    ),
);

const compositeErrors = computed<string[]>(() =>
    runtime.getCompositeErrors(blockBuilderPath.value),
);

const rawItems = computed<Record<string, unknown>[]>(() => {
    const raw = runtime.getValue(blockBuilderPath.value);
    if (!Array.isArray(raw)) {
        return [];
    }
    return raw.map((item) => (isPlainObject(item) ? item : {}));
});

const itemKeyMap = new WeakMap<object, string>();
let itemKeyCounter = 0;

function getItemKey(item: Record<string, unknown>): string {
    const raw = toRaw(item);
    const existing = itemKeyMap.get(raw);
    if (existing) {
        return existing;
    }
    itemKeyCounter += 1;
    const key = `block-${itemKeyCounter}`;
    itemKeyMap.set(raw, key);
    return key;
}

const minItems = computed<number>(() => {
    const raw = props.node.props.minItems;
    return typeof raw === 'number' && Number.isFinite(raw) && raw >= 0 ? Math.floor(raw) : 0;
});

const maxItems = computed<number | null>(() => {
    const raw = props.node.props.maxItems;
    return typeof raw === 'number' && Number.isFinite(raw) && raw >= 0 ? Math.floor(raw) : null;
});

const addLabel = computed<string>(() => {
    return typeof props.node.props.addLabel === 'string' && props.node.props.addLabel.length > 0
        ? props.node.props.addLabel
        : 'Add block';
});

const emptyMessage = computed<string>(() => {
    const raw = props.node.props.emptyState ?? props.node.props.emptyMessage;
    return typeof raw === 'string' && raw.length > 0 ? raw : 'No blocks added yet.';
});

const isCollapsible = computed<boolean>(
    () => props.node.props.collapsible === true && !isViewMode.value,
);
const isCloneable = computed<boolean>(() => props.node.props.cloneable === true);
const isReorderable = computed<boolean>(() => props.node.props.reorderable !== false);
const showBlockNumbers = computed<boolean>(() => props.node.props.blockNumbers === true);
const defaultCollapsed = computed<boolean>(() => props.node.props.defaultCollapsed === true);

const expandedKeys = ref<string[]>([]);
const pickerOpen = shallowRef(false);

const preset = computed(() => runtime.schema.value.ui.theme);
const density = computed(() => runtime.schema.value.ui.density);
const headingTag = computed<string>(() => `h${headingLevel.value}`);
const itemHeadingTag = computed<string>(() => `h${Math.min(6, headingLevel.value + 1)}`);

const isInteractive = computed<boolean>(
    () => !containerState.value.disabled && !containerState.value.readonly && !isViewMode.value,
);
const canAddMore = computed<boolean>(
    () =>
        isInteractive.value &&
        (maxItems.value === null || rawItems.value.length < maxItems.value),
);
const canRemove = computed<boolean>(
    () => isInteractive.value && rawItems.value.length > minItems.value,
);

const columns = computed<number>(() => {
    const raw = props.node.props.columns;
    return typeof raw === 'number' && Number.isFinite(raw) ? raw : runtime.schema.value.ui.columns;
});

const gap = computed<number>(() => {
    const raw = props.node.props.gap;
    return typeof raw === 'number' && Number.isFinite(raw) ? raw : runtime.schema.value.ui.gap;
});

const bodyGridClasses = computed<string>(() =>
    cn('grid', resolveGridColsClass(columns.value), resolveGapClass(gap.value)),
);

const portalStyle = computed(() => ({
    zIndex: 48 + Math.max(0, modalDepth - 1) * 10,
}));

const plusIcon = computed(() => registry.resolveIcon('plus'));
const trashIcon = computed(() => registry.resolveIcon('trash-2'));
const copyIcon = computed(() => registry.resolveIcon('copy'));
const arrowUpIcon = computed(() => registry.resolveIcon('arrow-up'));
const arrowDownIcon = computed(() => registry.resolveIcon('arrow-down'));
const chevronIcon = computed(() => registry.resolveIcon('chevron-down'));

const countsByType = computed<Record<string, number>>(() => {
    const counts: Record<string, number> = {};
    for (const item of rawItems.value) {
        const blockType = item[typeKey.value];
        if (typeof blockType === 'string' && blockType.length > 0) {
            counts[blockType] = (counts[blockType] ?? 0) + 1;
        }
    }
    return counts;
});

const pickerOptions = computed(() => {
    const vars = runtime.computedVariables.value;
    return blockDefinitions.value
        .map((def) => {
            const visible = evaluateCondition(
                def.conditions.visible,
                runtime.values,
                effectiveParentScope.value,
                true,
                vars,
            );
            const count = countsByType.value[def.type] ?? 0;
            const limitReached = def.maxInstances !== null && count >= def.maxInstances;
            return {
                def,
                icon: registry.resolveIcon(def.icon),
                visible,
                count,
                limitReached,
                selectable: canAddMore.value && visible && !limitReached,
            };
        })
        .filter((entry) => entry.visible);
});

const hasSelectableBlock = computed<boolean>(() =>
    pickerOptions.value.some((entry) => entry.selectable),
);

function buildDefaultBlockData(nodes: SchemaNode[]): Record<string, unknown> {
    const data: Record<string, unknown> = {};

    const walk = (list: SchemaNode[]): void => {
        for (const child of list) {
            if (child.nodeType === 'display') {
                continue;
            }
            if (child.nodeType === 'container') {
                if (REPEATER_COMPONENTS.has(child.component) || isBlockBuilderNode(child)) {
                    const rel = child.path.startsWith('$.') ? child.path.slice(2) : child.path;
                    setByPathMutable(data, rel, []);
                    continue;
                }
                walk(child.children);
                continue;
            }
            const rel = child.path.startsWith('$.') ? child.path.slice(2) : child.path;
            setByPathMutable(
                data,
                rel,
                child.default !== undefined ? cloneValue(child.default) : null,
            );
        }
    };

    walk(nodes);
    return data;
}

const blockItems = computed(() =>
    rawItems.value.map((item, index) => {
        const key = getItemKey(item);
        const rawType = item[typeKey.value];
        const typedBlockType = typeof rawType === 'string' ? rawType : '';
        const def = blockDefMap.value.get(typedBlockType) ?? null;
        const rawData = item[dataKey.value];
        const itemData = isPlainObject(rawData) ? rawData : {};
        const itemPath = `${blockBuilderPath.value}.${index}`;
        const scope: RepeaterRowScope = {
            path: `${itemPath}.${dataKey.value}`,
            index,
            row: itemData,
            parent: effectiveParentScope.value,
        };
        const errorCount = runtime.getErrorCountForPath(itemPath);
        const initialItem = getByPath(
            runtime.initialValues.value as Record<string, unknown>,
            itemPath,
        );
        const isDirty = !deepEqual(item, initialItem);
        const count = countsByType.value[typedBlockType] ?? 0;
        const canCloneThis =
            canAddMore.value &&
            isCloneable.value &&
            def !== null &&
            (def.maxInstances === null || count < def.maxInstances);
        const baseLabel = def ? def.label : typedBlockType || 'Block';
        const displayLabel = showBlockNumbers.value ? `${index + 1}. ${baseLabel}` : baseLabel;

        return {
            key,
            index,
            item,
            blockType: typedBlockType,
            def,
            icon: def ? registry.resolveIcon(def.icon) : null,
            displayLabel,
            scope,
            errorCount,
            isDirty,
            canClone: canCloneThis,
        };
    }),
);

const seenBlockKeys = new Set<string>();
let isDisposed = false;

onScopeDispose(() => {
    isDisposed = true;
});

watch(
    blockItems,
    (items) => {
        const currentKeys = new Set(items.map((entry) => entry.key));
        const pruned = expandedKeys.value.filter((key) => currentKeys.has(key));
        const nextExpanded = [...pruned];
        let changed = pruned.length !== expandedKeys.value.length;

        for (const entry of items) {
            if (!seenBlockKeys.has(entry.key)) {
                seenBlockKeys.add(entry.key);
                if (
                    isCollapsible.value &&
                    !defaultCollapsed.value &&
                    !nextExpanded.includes(entry.key)
                ) {
                    nextExpanded.push(entry.key);
                    changed = true;
                }
            }
        }

        for (const key of Array.from(seenBlockKeys)) {
            if (!currentKeys.has(key)) {
                seenBlockKeys.delete(key);
            }
        }

        if (changed) {
            expandedKeys.value = nextExpanded;
        }
    },
    { immediate: true },
);

function applyRemappedErrors(mapIndex: (oldIndex: number) => number | null): void {
    const { nextErrors, changed } = remapRepeaterErrors(
        runtime.errors.value,
        blockBuilderPath.value,
        mapIndex,
    );
    if (changed) {
        runtime.setErrors(nextErrors);
    }
}

function restoreFocusAfterMove(targetIndex: number, preferred: 'move-up' | 'move-down'): void {
    void nextTick(() => {
        if (isDisposed || !rootRef.value) {
            return;
        }
        const el = rootRef.value.querySelector<HTMLElement>(
            `[data-repeater-index="${targetIndex}"]`,
        );
        if (!el) {
            return;
        }
        const alt = preferred === 'move-up' ? 'move-down' : 'move-up';
        const target =
            el.querySelector<HTMLButtonElement>(
                `button[data-repeater-action="${preferred}"]:not(:disabled)`,
            ) ??
            el.querySelector<HTMLButtonElement>(
                `button[data-repeater-action="${alt}"]:not(:disabled)`,
            ) ??
            el.querySelector<HTMLButtonElement>(
                'button[data-repeater-action="remove"]:not(:disabled)',
            );
        target?.focus();
    });
}

function restoreFocusAfterRemove(removedIndex: number, nextLength: number): void {
    void nextTick(() => {
        if (isDisposed || !rootRef.value) {
            return;
        }
        if (nextLength === 0) {
            rootRef.value
                .querySelector<HTMLButtonElement>('button[data-repeater-action="add"]:not(:disabled)')
                ?.focus();
            return;
        }
        const focusIdx = Math.min(removedIndex, nextLength - 1);
        const el = rootRef.value.querySelector<HTMLElement>(`[data-repeater-index="${focusIdx}"]`);
        const target =
            el?.querySelector<HTMLButtonElement>(
                'button[data-repeater-action="remove"]:not(:disabled)',
            ) ??
            el?.querySelector<HTMLElement>(
                'input:not([type="hidden"]):not([disabled]), select:not([disabled]), textarea:not([disabled])',
            ) ??
            rootRef.value.querySelector<HTMLButtonElement>(
                'button[data-repeater-action="add"]:not(:disabled)',
            );
        target?.focus();
    });
}

function restoreFocusAfterAdd(newIndex: number): void {
    void nextTick(() => {
        if (isDisposed || !rootRef.value) {
            return;
        }
        const el = rootRef.value.querySelector<HTMLElement>(`[data-repeater-index="${newIndex}"]`);
        const target =
            el?.querySelector<HTMLElement>(
                '[data-slot="field-input"]:not([disabled]):not([tabindex="-1"]):not(.sr-only), input:not([type="hidden"]):not([disabled]):not([tabindex="-1"]):not(.sr-only), select:not([disabled]):not([tabindex="-1"]):not(.sr-only), textarea:not([disabled]):not([tabindex="-1"]):not(.sr-only)',
            ) ??
            el?.querySelector<HTMLButtonElement>(
                'button[data-repeater-action="remove"]:not(:disabled)',
            ) ??
            rootRef.value.querySelector<HTMLButtonElement>(
                'button[data-repeater-action="add"]:not(:disabled)',
            );
        target?.focus();
    });
}

function commitItems(nextItems: Record<string, unknown>[]): void {
    runtime.setValue(blockBuilderPath.value, nextItems);
}

function addBlock(blockType: string): void {
    const option = pickerOptions.value.find((entry) => entry.def.type === blockType);
    if (!option || !option.selectable) {
        return;
    }

    const newItem: Record<string, unknown> = {
        [typeKey.value]: option.def.type,
        [dataKey.value]: buildDefaultBlockData(option.def.children),
    };
    const key = getItemKey(newItem);
    const nextItems = [...rawItems.value, newItem];
    if (isCollapsible.value) {
        expandedKeys.value = [...expandedKeys.value, key];
    }
    pickerOpen.value = false;
    commitItems(nextItems);
    restoreFocusAfterAdd(nextItems.length - 1);
}

function removeBlock(index: number): void {
    if (!canRemove.value) {
        return;
    }
    const target = rawItems.value[index];
    const targetKey = target ? getItemKey(target) : null;
    const nextItems = rawItems.value.filter((_, idx) => idx !== index);
    if (targetKey) {
        expandedKeys.value = expandedKeys.value.filter((key) => key !== targetKey);
    }
    commitItems(nextItems);
    applyRemappedErrors((oldIdx) =>
        oldIdx === index ? null : oldIdx > index ? oldIdx - 1 : oldIdx,
    );
    restoreFocusAfterRemove(index, nextItems.length);
}

function cloneBlock(index: number): void {
    const entry = blockItems.value[index];
    if (!entry || !entry.canClone) {
        return;
    }
    const cloned = cloneValue(entry.item);
    const key = getItemKey(cloned);
    const nextItems = [...rawItems.value];
    const newIndex = index + 1;
    nextItems.splice(newIndex, 0, cloned);
    if (isCollapsible.value) {
        expandedKeys.value = [...expandedKeys.value, key];
    }
    commitItems(nextItems);
    applyRemappedErrors((oldIdx) => (oldIdx > index ? oldIdx + 1 : oldIdx));
    restoreFocusAfterAdd(newIndex);
}

function moveBlock(from: number, to: number): void {
    if (!isInteractive.value || !isReorderable.value) {
        return;
    }
    if (to < 0 || to >= rawItems.value.length || from === to) {
        return;
    }
    const nextItems = [...rawItems.value];
    const [moved] = nextItems.splice(from, 1);
    if (!moved) {
        return;
    }
    nextItems.splice(to, 0, moved);
    commitItems(nextItems);
    applyRemappedErrors((oldIdx) => {
        if (oldIdx === from) return to;
        if (from < to && oldIdx > from && oldIdx <= to) return oldIdx - 1;
        if (from > to && oldIdx >= to && oldIdx < from) return oldIdx + 1;
        return oldIdx;
    });
    restoreFocusAfterMove(to, to < from ? 'move-up' : 'move-down');
}

function isExpanded(key: string): boolean {
    return expandedKeys.value.includes(key);
}

const iconButtonClasses =
    'inline-flex items-center justify-center rounded-[var(--radius-fb-input)] p-1.5 text-fb-muted fb-touch-target motion-safe:transition-colors hover:bg-fb-surface-muted hover:text-fb-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring disabled:cursor-not-allowed disabled:opacity-40 print:hidden';
</script>

<template>
    <div
        v-if="containerState.visible"
        ref="root"
        :data-slot="DATA_SLOT.blockBuilder"
        :data-form-field="blockBuilderPath"
        :data-invalid="containerState.errorCount > 0 ? 'true' : undefined"
        :data-dirty="containerState.isDirty ? 'true' : undefined"
        class="space-y-3"
    >
        <div
            v-if="props.node.label || props.node.description || isInteractive"
            class="flex flex-wrap items-center justify-between gap-2 text-start"
        >
            <div class="min-w-0 space-y-0.5">
                <div v-if="props.node.label" class="flex flex-wrap items-center gap-2">
                    <component :is="headingTag" class="text-sm font-semibold text-fb-foreground">
                        {{ props.node.label }}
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
                <p v-if="props.node.description" class="text-sm text-fb-muted">
                    {{ props.node.description }}
                </p>
            </div>

            <PopoverRoot
                v-if="isInteractive && rawItems.length > 0"
                v-model:open="pickerOpen"
            >
                <PopoverTrigger as-child>
                    <button
                        type="button"
                        data-repeater-action="add"
                        :disabled="!canAddMore || !hasSelectableBlock"
                        :class="
                            cn(
                                'inline-flex items-center gap-1.5 rounded-[var(--radius-fb-input)] px-3 py-1.5 text-xs font-medium fb-touch-target motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50 print:hidden',
                                ACTION_VARIANT_CLASSES.outline,
                            )
                        "
                    >
                        <component :is="plusIcon" v-if="plusIcon" class="size-3.5" aria-hidden="true" />
                        <svg
                            v-else
                            class="size-3.5"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="2"
                            aria-hidden="true"
                        >
                            <path d="M12 5v14M5 12h14" stroke-linecap="round" />
                        </svg>
                        <span>{{ addLabel }}</span>
                    </button>
                </PopoverTrigger>
                <PopoverPortal>
                    <PopoverContent
                        align="end"
                        :side-offset="6"
                        :style="portalStyle"
                        class="w-64 rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-1 text-fb-foreground shadow-md focus:outline-none"
                    >
                        <div class="space-y-0.5">
                            <button
                                v-for="option in pickerOptions"
                                :key="option.def.type"
                                type="button"
                                :data-block-option="option.def.type"
                                :disabled="!option.selectable"
                                class="flex w-full items-start gap-2.5 rounded-[var(--radius-fb-input)] px-2.5 py-2 text-start text-sm fb-touch-target motion-safe:transition-colors hover:bg-fb-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring disabled:cursor-not-allowed disabled:opacity-50"
                                @click="addBlock(option.def.type)"
                            >
                                <component
                                    :is="option.icon"
                                    v-if="option.icon"
                                    class="mt-0.5 size-4 shrink-0 text-fb-muted"
                                    aria-hidden="true"
                                />
                                <span class="min-w-0 flex-1">
                                    <span class="block font-medium text-fb-foreground">
                                        {{ option.def.label }}
                                    </span>
                                    <span
                                        v-if="option.def.description"
                                        class="block text-xs text-fb-muted"
                                    >
                                        {{ option.def.description }}
                                    </span>
                                    <span
                                        v-if="option.limitReached"
                                        class="block text-xs text-fb-warning"
                                    >
                                        Limit reached ({{ option.def.maxInstances }})
                                    </span>
                                </span>
                            </button>
                        </div>
                    </PopoverContent>
                </PopoverPortal>
            </PopoverRoot>
        </div>

        <div
            v-if="compositeErrors.length > 0"
            :data-slot="DATA_SLOT.fieldError"
            role="alert"
            class="rounded-[var(--radius-fb-input)] border border-fb-danger/40 bg-fb-danger/5 px-3 py-2 text-start text-sm text-fb-danger"
        >
            <p v-for="(err, idx) in compositeErrors" :key="idx">
                {{ err }}
            </p>
        </div>

        <div
            v-if="blockItems.length === 0"
            class="flex flex-col items-center justify-center gap-3 rounded-[var(--radius-fb-card)] border border-dashed border-fb-border bg-fb-surface-muted/40 px-4 py-8 text-center"
        >
            <p class="text-sm text-fb-muted">{{ emptyMessage }}</p>
            <PopoverRoot v-if="isInteractive" v-model:open="pickerOpen">
                <PopoverTrigger as-child>
                    <button
                        type="button"
                        data-repeater-action="add"
                        :disabled="!canAddMore || !hasSelectableBlock"
                        :class="
                            cn(
                                'inline-flex items-center gap-1.5 rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium fb-touch-target motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50 print:hidden',
                                ACTION_VARIANT_CLASSES.primary,
                            )
                        "
                    >
                        <component :is="plusIcon" v-if="plusIcon" class="size-4" aria-hidden="true" />
                        <svg
                            v-else
                            class="size-4"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="2"
                            aria-hidden="true"
                        >
                            <path d="M12 5v14M5 12h14" stroke-linecap="round" />
                        </svg>
                        <span>{{ addLabel }}</span>
                    </button>
                </PopoverTrigger>
                <PopoverPortal>
                    <PopoverContent
                        align="center"
                        :side-offset="6"
                        :style="portalStyle"
                        class="w-64 rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-1 text-fb-foreground shadow-md focus:outline-none"
                    >
                        <div class="space-y-0.5">
                            <button
                                v-for="option in pickerOptions"
                                :key="option.def.type"
                                type="button"
                                :data-block-option="option.def.type"
                                :disabled="!option.selectable"
                                class="flex w-full items-start gap-2.5 rounded-[var(--radius-fb-input)] px-2.5 py-2 text-start text-sm fb-touch-target motion-safe:transition-colors hover:bg-fb-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring disabled:cursor-not-allowed disabled:opacity-50"
                                @click="addBlock(option.def.type)"
                            >
                                <component
                                    :is="option.icon"
                                    v-if="option.icon"
                                    class="mt-0.5 size-4 shrink-0 text-fb-muted"
                                    aria-hidden="true"
                                />
                                <span class="min-w-0 flex-1">
                                    <span class="block font-medium text-fb-foreground">
                                        {{ option.def.label }}
                                    </span>
                                    <span
                                        v-if="option.def.description"
                                        class="block text-xs text-fb-muted"
                                    >
                                        {{ option.def.description }}
                                    </span>
                                    <span
                                        v-if="option.limitReached"
                                        class="block text-xs text-fb-warning"
                                    >
                                        Limit reached ({{ option.def.maxInstances }})
                                    </span>
                                </span>
                            </button>
                        </div>
                    </PopoverContent>
                </PopoverPortal>
            </PopoverRoot>
        </div>

        <AccordionRoot
            v-else-if="isCollapsible"
            v-model="expandedKeys"
            type="multiple"
            :unmount-on-hide="false"
            class="space-y-3"
        >
            <AccordionItem
                v-for="entry in blockItems"
                :key="entry.key"
                :value="entry.key"
                :data-slot="DATA_SLOT.blockBuilderItem"
                :data-block-type="entry.blockType"
                :data-repeater-index="entry.index"
                :data-invalid="entry.errorCount > 0 ? 'true' : undefined"
                :data-dirty="entry.isDirty ? 'true' : undefined"
                :class="
                    cn(
                        THEME_PRESET_CLASSES[preset].card,
                        'break-inside-avoid',
                        entry.errorCount > 0 ? 'border-fb-danger/50' : '',
                    )
                "
            >
                <div class="flex items-center justify-between gap-2 px-3 py-2">
                    <AccordionHeader :as="itemHeadingTag" class="m-0 min-w-0 flex-1">
                        <AccordionTrigger
                            class="flex w-full items-center gap-2 text-start text-sm font-medium text-fb-foreground fb-touch-target focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                        >
                            <component
                                :is="chevronIcon"
                                v-if="chevronIcon"
                                :class="
                                    cn(
                                        'size-4 shrink-0 text-fb-muted motion-safe:transition-transform print:hidden',
                                        isExpanded(entry.key) ? 'rotate-180' : '',
                                    )
                                "
                                aria-hidden="true"
                            />
                            <svg
                                v-else
                                :class="
                                    cn(
                                        'size-4 shrink-0 text-fb-muted motion-safe:transition-transform print:hidden',
                                        isExpanded(entry.key) ? 'rotate-180' : '',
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
                            <component
                                :is="entry.icon"
                                v-if="entry.icon"
                                class="size-4 shrink-0 text-fb-muted"
                                aria-hidden="true"
                            />
                            <span class="truncate">{{ entry.displayLabel }}</span>
                            <span
                                v-if="entry.isDirty"
                                class="inline-block size-1.5 shrink-0 rounded-full bg-fb-warning"
                                title="Unsaved changes"
                            >
                                <span class="sr-only">Unsaved changes</span>
                            </span>
                            <span
                                v-if="entry.errorCount > 0"
                                class="inline-flex shrink-0 items-center rounded-full bg-fb-danger px-1.5 py-0.5 text-[11px] font-semibold leading-none text-fb-danger-foreground"
                            >
                                {{ entry.errorCount }}
                                <span class="sr-only">
                                    {{ entry.errorCount === 1 ? 'error' : 'errors' }}
                                </span>
                            </span>
                        </AccordionTrigger>
                    </AccordionHeader>

                    <div v-if="isInteractive" class="flex shrink-0 items-center gap-0.5 print:hidden">
                        <template v-if="isReorderable">
                            <button
                                type="button"
                                data-repeater-action="move-up"
                                :disabled="entry.index === 0"
                                :aria-label="`Move block ${entry.index + 1} up`"
                                :class="iconButtonClasses"
                                @click="moveBlock(entry.index, entry.index - 1)"
                            >
                                <component :is="arrowUpIcon" v-if="arrowUpIcon" class="size-4" aria-hidden="true" />
                                <svg v-else class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                    <path d="m18 15-6-6-6 6" stroke-linecap="round" stroke-linejoin="round" />
                                </svg>
                            </button>
                            <button
                                type="button"
                                data-repeater-action="move-down"
                                :disabled="entry.index === blockItems.length - 1"
                                :aria-label="`Move block ${entry.index + 1} down`"
                                :class="iconButtonClasses"
                                @click="moveBlock(entry.index, entry.index + 1)"
                            >
                                <component :is="arrowDownIcon" v-if="arrowDownIcon" class="size-4" aria-hidden="true" />
                                <svg v-else class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                    <path d="m6 9 6 6 6-6" stroke-linecap="round" stroke-linejoin="round" />
                                </svg>
                            </button>
                        </template>
                        <button
                            v-if="isCloneable"
                            type="button"
                            data-repeater-action="clone"
                            :disabled="!entry.canClone"
                            :aria-label="`Duplicate block ${entry.index + 1}`"
                            :class="iconButtonClasses"
                            @click="cloneBlock(entry.index)"
                        >
                            <component :is="copyIcon" v-if="copyIcon" class="size-4" aria-hidden="true" />
                            <svg v-else class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                <rect x="9" y="9" width="11" height="11" rx="2" />
                                <path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1" />
                            </svg>
                        </button>
                        <button
                            type="button"
                            data-repeater-action="remove"
                            :disabled="!canRemove"
                            :aria-label="`Remove block ${entry.index + 1}`"
                            :class="cn(iconButtonClasses, 'hover:text-fb-danger')"
                            @click="removeBlock(entry.index)"
                        >
                            <component :is="trashIcon" v-if="trashIcon" class="size-4" aria-hidden="true" />
                            <svg v-else class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                <path d="M3 6h18M8 6V4h8v2m-9 0 1 14h8l1-14" stroke-linecap="round" stroke-linejoin="round" />
                            </svg>
                        </button>
                    </div>
                </div>

                <AccordionContent
                    :class="cn('border-t border-fb-border print:block!', DENSITY_CLASSES[density].sectionPadding)"
                >
                    <BlockItemRowProvider v-if="entry.def" :scope="entry.scope">
                        <div :class="bodyGridClasses">
                            <FormNode
                                v-for="child in entry.def.children"
                                :key="child.path || child.name"
                                :node="child"
                                :parent-visible="containerState.visible"
                                :parent-disabled="containerState.disabled"
                                :parent-readonly="containerState.readonly"
                                :row-scope="entry.scope"
                            />
                        </div>
                    </BlockItemRowProvider>
                    <p v-else class="text-sm text-fb-warning">
                        Unknown block type: {{ entry.blockType || 'empty' }}
                    </p>
                </AccordionContent>
            </AccordionItem>
        </AccordionRoot>

        <div v-else class="space-y-3">
            <div
                v-for="entry in blockItems"
                :key="entry.key"
                :data-slot="DATA_SLOT.blockBuilderItem"
                :data-block-type="entry.blockType"
                :data-repeater-index="entry.index"
                :data-invalid="entry.errorCount > 0 ? 'true' : undefined"
                :data-dirty="entry.isDirty ? 'true' : undefined"
                :class="
                    cn(
                        THEME_PRESET_CLASSES[preset].card,
                        'break-inside-avoid',
                        entry.errorCount > 0 ? 'border-fb-danger/50' : '',
                    )
                "
            >
                <div class="flex items-center justify-between gap-2 border-b border-fb-border px-3 py-2">
                    <div class="flex min-w-0 items-center gap-2 text-start">
                        <component
                            :is="entry.icon"
                            v-if="entry.icon"
                            class="size-4 shrink-0 text-fb-muted"
                            aria-hidden="true"
                        />
                        <span class="truncate text-sm font-medium text-fb-foreground">
                            {{ entry.displayLabel }}
                        </span>
                        <span
                            v-if="entry.isDirty"
                            class="inline-block size-1.5 shrink-0 rounded-full bg-fb-warning"
                            title="Unsaved changes"
                        >
                            <span class="sr-only">Unsaved changes</span>
                        </span>
                        <span
                            v-if="entry.errorCount > 0"
                            class="inline-flex shrink-0 items-center rounded-full bg-fb-danger px-1.5 py-0.5 text-[11px] font-semibold leading-none text-fb-danger-foreground"
                        >
                            {{ entry.errorCount }}
                            <span class="sr-only">
                                {{ entry.errorCount === 1 ? 'error' : 'errors' }}
                            </span>
                        </span>
                    </div>

                    <div v-if="isInteractive" class="flex shrink-0 items-center gap-0.5 print:hidden">
                        <template v-if="isReorderable">
                            <button
                                type="button"
                                data-repeater-action="move-up"
                                :disabled="entry.index === 0"
                                :aria-label="`Move block ${entry.index + 1} up`"
                                :class="iconButtonClasses"
                                @click="moveBlock(entry.index, entry.index - 1)"
                            >
                                <component :is="arrowUpIcon" v-if="arrowUpIcon" class="size-4" aria-hidden="true" />
                                <svg v-else class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                    <path d="m18 15-6-6-6 6" stroke-linecap="round" stroke-linejoin="round" />
                                </svg>
                            </button>
                            <button
                                type="button"
                                data-repeater-action="move-down"
                                :disabled="entry.index === blockItems.length - 1"
                                :aria-label="`Move block ${entry.index + 1} down`"
                                :class="iconButtonClasses"
                                @click="moveBlock(entry.index, entry.index + 1)"
                            >
                                <component :is="arrowDownIcon" v-if="arrowDownIcon" class="size-4" aria-hidden="true" />
                                <svg v-else class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                    <path d="m6 9 6 6 6-6" stroke-linecap="round" stroke-linejoin="round" />
                                </svg>
                            </button>
                        </template>
                        <button
                            v-if="isCloneable"
                            type="button"
                            data-repeater-action="clone"
                            :disabled="!entry.canClone"
                            :aria-label="`Duplicate block ${entry.index + 1}`"
                            :class="iconButtonClasses"
                            @click="cloneBlock(entry.index)"
                        >
                            <component :is="copyIcon" v-if="copyIcon" class="size-4" aria-hidden="true" />
                            <svg v-else class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                <rect x="9" y="9" width="11" height="11" rx="2" />
                                <path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1" />
                            </svg>
                        </button>
                        <button
                            type="button"
                            data-repeater-action="remove"
                            :disabled="!canRemove"
                            :aria-label="`Remove block ${entry.index + 1}`"
                            :class="cn(iconButtonClasses, 'hover:text-fb-danger')"
                            @click="removeBlock(entry.index)"
                        >
                            <component :is="trashIcon" v-if="trashIcon" class="size-4" aria-hidden="true" />
                            <svg v-else class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                <path d="M3 6h18M8 6V4h8v2m-9 0 1 14h8l1-14" stroke-linecap="round" stroke-linejoin="round" />
                            </svg>
                        </button>
                    </div>
                </div>

                <div :class="DENSITY_CLASSES[density].sectionPadding">
                    <BlockItemRowProvider v-if="entry.def" :scope="entry.scope">
                        <div :class="bodyGridClasses">
                            <FormNode
                                v-for="child in entry.def.children"
                                :key="child.path || child.name"
                                :node="child"
                                :parent-visible="containerState.visible"
                                :parent-disabled="containerState.disabled"
                                :parent-readonly="containerState.readonly"
                                :row-scope="entry.scope"
                            />
                        </div>
                    </BlockItemRowProvider>
                    <p v-else class="text-sm text-fb-warning">
                        Unknown block type: {{ entry.blockType || 'empty' }}
                    </p>
                </div>
            </div>
        </div>
    </div>
</template>
