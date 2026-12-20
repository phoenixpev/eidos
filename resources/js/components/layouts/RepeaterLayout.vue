<script setup lang="ts">
import {
    AccordionContent,
    AccordionHeader,
    AccordionItem,
    AccordionRoot,
    AccordionTrigger,
} from 'reka-ui';
import {
    computed,
    defineComponent,
    inject,
    nextTick,
    ref,
    toRaw,
    useTemplateRef,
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
import {
    cloneValue,
    deepEqual,
    getByPath,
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
import type { ContainerSchema, RepeaterRowScope, SchemaNode } from '../../types';
import FormNode from '../core/FormNode.vue';
import { FORM_VIEW_MODE_KEY } from '../core/FormProvider.vue';

const RepeaterRowProvider = defineComponent({
    name: 'RepeaterRowProvider',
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
const rootRef = useTemplateRef<HTMLDivElement>('root');
const isViewMode = inject(
    FORM_VIEW_MODE_KEY,
    computed(() => false),
);

const effectiveParentScope = computed<RepeaterRowScope | null>(() => {
    return props.rowScope !== undefined ? props.rowScope : injectedRowScope.value;
});

const repeaterPath = computed<string>(() =>
    resolveFieldModelPath(props.node.path, effectiveParentScope.value),
);

const containerState = computed(() =>
    runtime.getContainerState(
        props.node,
        effectiveParentScope.value,
        props.parentVisible,
        props.parentDisabled,
        props.parentReadonly,
    ),
);

const compositeErrors = computed<string[]>(() => runtime.getCompositeErrors(repeaterPath.value));

const rows = computed<Record<string, unknown>[]>(() => {
    const raw = runtime.getValue(repeaterPath.value);
    if (!Array.isArray(raw)) {
        return [];
    }
    return raw.map((item) => (isPlainObject(item) ? item : {}));
});

const rowKeyMap = new WeakMap<object, string>();
let rowKeyCounter = 0;

function getRowKey(row: Record<string, unknown>): string {
    const raw = toRaw(row);
    const existing = rowKeyMap.get(raw);
    if (existing) {
        return existing;
    }
    rowKeyCounter += 1;
    const key = `row-${rowKeyCounter}`;
    rowKeyMap.set(raw, key);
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
        : 'Add item';
});

const emptyMessage = computed<string>(() => {
    const raw = props.node.props.emptyMessage ?? props.node.props.emptyState;
    return typeof raw === 'string' && raw.length > 0 ? raw : 'No items added yet.';
});

const isCollapsible = computed<boolean>(
    () => props.node.props.collapsible === true && !isViewMode.value,
);
const isCloneable = computed<boolean>(() => props.node.props.cloneable === true);
const isReorderable = computed<boolean>(() => props.node.props.reorderable !== false);
const defaultCollapsed = computed<boolean>(() => props.node.props.defaultCollapsed === true);
const titleField = computed<string | null>(() => {
    const raw = props.node.props.itemLabel ?? props.node.props.titleField;
    return typeof raw === 'string' && raw.length > 0 ? raw : null;
});

const expandedKeys = ref<string[]>([]);

const preset = computed(() => runtime.schema.value.ui.theme);
const density = computed(() => runtime.schema.value.ui.density);
const headingTag = computed<string>(() => `h${headingLevel.value}`);
const itemHeadingTag = computed<string>(() => `h${Math.min(6, headingLevel.value + 1)}`);

const isInteractive = computed<boolean>(
    () => !containerState.value.disabled && !containerState.value.readonly && !isViewMode.value,
);
const canAdd = computed<boolean>(
    () => isInteractive.value && (maxItems.value === null || rows.value.length < maxItems.value),
);
const canRemove = computed<boolean>(
    () => isInteractive.value && rows.value.length > minItems.value,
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

const plusIcon = computed(() => registry.resolveIcon('plus'));
const trashIcon = computed(() => registry.resolveIcon('trash-2'));
const copyIcon = computed(() => registry.resolveIcon('copy'));
const arrowUpIcon = computed(() => registry.resolveIcon('arrow-up'));
const arrowDownIcon = computed(() => registry.resolveIcon('arrow-down'));
const chevronIcon = computed(() => registry.resolveIcon('chevron-down'));

function buildDefaultRow(nodes: SchemaNode[]): Record<string, unknown> {
    const row: Record<string, unknown> = {};

    const walk = (list: SchemaNode[]): void => {
        for (const child of list) {
            if (child.nodeType === 'display') {
                continue;
            }
            if (child.nodeType === 'container') {
                if (REPEATER_COMPONENTS.has(child.component)) {
                    const rel = stripRepeaterPrefix(child.path);
                    setByPathMutable(row, rel, []);
                    continue;
                }
                walk(child.children);
                continue;
            }
            const rel = stripRepeaterPrefix(child.path);
            setByPathMutable(
                row,
                rel,
                child.default !== undefined ? cloneValue(child.default) : null,
            );
        }
    };

    walk(nodes);
    return row;
}

function stripRepeaterPrefix(fieldPath: string): string {
    if (fieldPath.startsWith('$.')) {
        return fieldPath.slice(2);
    }
    const base = props.node.path;
    if (base && fieldPath.startsWith(`${base}.`)) {
        return fieldPath.slice(base.length + 1);
    }
    if (props.node.name && fieldPath.startsWith(`${props.node.name}.`)) {
        return fieldPath.slice(props.node.name.length + 1);
    }
    return fieldPath;
}

const rowItems = computed(() =>
    rows.value.map((row, index) => {
        const key = getRowKey(row);
        const itemPath = `${repeaterPath.value}.${index}`;
        const scope: RepeaterRowScope = {
            path: itemPath,
            index,
            row,
            parent: effectiveParentScope.value,
        };
        const errorCount = runtime.getErrorCountForPath(itemPath);
        const initialRow = getByPath(runtime.initialValues.value as Record<string, unknown>, itemPath);
        const isDirty = !deepEqual(row, initialRow);
        const customTitle = titleField.value ? getByPath(row, titleField.value) : null;
        const label =
            typeof customTitle === 'string' && customTitle.trim().length > 0
                ? customTitle
                : `Item ${index + 1}`;
        return { key, index, row, scope, errorCount, isDirty, label };
    }),
);

// Expand existing items by default unless defaultCollapsed is set
if (isCollapsible.value && !defaultCollapsed.value && rowItems.value.length > 0) {
    expandedKeys.value = rowItems.value.map((item) => item.key);
}

function applyRemappedErrors(mapIndex: (oldIndex: number) => number | null): void {
    const { nextErrors, changed } = remapRepeaterErrors(
        runtime.errors.value,
        repeaterPath.value,
        mapIndex,
    );
    if (changed) {
        runtime.setErrors(nextErrors);
    }
}

function restoreFocusAfterMove(targetIndex: number, preferred: 'move-up' | 'move-down'): void {
    void nextTick(() => {
        const rowEl = rootRef.value?.querySelector<HTMLElement>(
            `[data-repeater-index="${targetIndex}"]`,
        );
        if (!rowEl) {
            return;
        }
        const alt = preferred === 'move-up' ? 'move-down' : 'move-up';
        const target =
            rowEl.querySelector<HTMLButtonElement>(
                `button[data-repeater-action="${preferred}"]:not(:disabled)`,
            ) ??
            rowEl.querySelector<HTMLButtonElement>(
                `button[data-repeater-action="${alt}"]:not(:disabled)`,
            ) ??
            rowEl.querySelector<HTMLButtonElement>(
                'button[data-repeater-action="remove"]:not(:disabled)',
            );
        target?.focus();
    });
}

function restoreFocusAfterRemove(removedIndex: number, nextLength: number): void {
    void nextTick(() => {
        if (!rootRef.value) {
            return;
        }
        if (nextLength === 0) {
            rootRef.value
                .querySelector<HTMLButtonElement>('button[data-repeater-action="add"]:not(:disabled)')
                ?.focus();
            return;
        }
        const focusIdx = Math.min(removedIndex, nextLength - 1);
        const rowEl = rootRef.value.querySelector<HTMLElement>(
            `[data-repeater-index="${focusIdx}"]`,
        );
        const target =
            rowEl?.querySelector<HTMLButtonElement>(
                'button[data-repeater-action="remove"]:not(:disabled)',
            ) ??
            rowEl?.querySelector<HTMLElement>(
                'input:not([type="hidden"]):not([disabled]), select:not([disabled]), textarea:not([disabled])',
            ) ??
            rootRef.value.querySelector<HTMLButtonElement>(
                'button[data-repeater-action="add"]:not(:disabled)',
            );
        target?.focus();
    });
}

function commitRows(nextRows: Record<string, unknown>[]): void {
    runtime.setValue(repeaterPath.value, nextRows);
}

function restoreFocusAfterAdd(newIndex: number): void {
    void nextTick(() => {
        if (!rootRef.value) {
            return;
        }
        const rowEl = rootRef.value.querySelector<HTMLElement>(
            `[data-repeater-index="${newIndex}"]`,
        );
        const target =
            rowEl?.querySelector<HTMLElement>(
                '[data-slot="field-input"]:not([disabled]):not([tabindex="-1"]):not(.sr-only), input:not([type="hidden"]):not([disabled]):not([tabindex="-1"]):not(.sr-only), select:not([disabled]):not([tabindex="-1"]):not(.sr-only), textarea:not([disabled]):not([tabindex="-1"]):not(.sr-only)',
            ) ??
            rootRef.value.querySelector<HTMLButtonElement>(
                'button[data-repeater-action="add"]:not(:disabled)',
            ) ??
            rowEl?.querySelector<HTMLButtonElement>(
                'button[data-repeater-action="remove"]:not(:disabled)',
            );
        target?.focus();
    });
}

function addItem(): void {
    if (!canAdd.value) {
        return;
    }
    const newRow = buildDefaultRow(props.node.children);
    const key = getRowKey(newRow);
    const nextRows = [...rows.value, newRow];
    if (isCollapsible.value) {
        expandedKeys.value = [...expandedKeys.value, key];
    }
    commitRows(nextRows);
    restoreFocusAfterAdd(nextRows.length - 1);
}

function removeItem(index: number): void {
    if (!canRemove.value) {
        return;
    }
    const target = rows.value[index];
    const targetKey = target ? getRowKey(target) : null;
    const nextRows = rows.value.filter((_, idx) => idx !== index);
    if (targetKey) {
        expandedKeys.value = expandedKeys.value.filter((key) => key !== targetKey);
    }
    commitRows(nextRows);
    applyRemappedErrors((oldIdx) =>
        oldIdx === index ? null : oldIdx > index ? oldIdx - 1 : oldIdx,
    );
    restoreFocusAfterRemove(index, nextRows.length);
}

function cloneItem(index: number): void {
    if (!canAdd.value || !isCloneable.value) {
        return;
    }
    const source = rows.value[index];
    if (!source) {
        return;
    }
    const cloned = cloneValue(source);
    const key = getRowKey(cloned);
    const nextRows = [...rows.value];
    const newIndex = index + 1;
    nextRows.splice(newIndex, 0, cloned);
    if (isCollapsible.value) {
        expandedKeys.value = [...expandedKeys.value, key];
    }
    commitRows(nextRows);
    applyRemappedErrors((oldIdx) => (oldIdx > index ? oldIdx + 1 : oldIdx));
    restoreFocusAfterAdd(newIndex);
}

function moveItem(from: number, to: number): void {
    if (!isInteractive.value || !isReorderable.value) {
        return;
    }
    if (to < 0 || to >= rows.value.length || from === to) {
        return;
    }
    const nextRows = [...rows.value];
    const [moved] = nextRows.splice(from, 1);
    if (!moved) {
        return;
    }
    nextRows.splice(to, 0, moved);
    commitRows(nextRows);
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
        :data-slot="DATA_SLOT.repeater"
        :data-form-field="repeaterPath"
        :data-invalid="containerState.errorCount > 0 ? 'true' : undefined"
        :data-dirty="containerState.isDirty ? 'true' : undefined"
        class="space-y-3"
    >
        <div
            v-if="props.node.label || props.node.description || canAdd"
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

            <button
                v-if="isInteractive && rows.length > 0"
                type="button"
                data-repeater-action="add"
                :disabled="!canAdd"
                :class="
                    cn(
                        'inline-flex items-center gap-1.5 rounded-[var(--radius-fb-input)] px-3 py-1.5 text-xs font-medium fb-touch-target motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50 print:hidden',
                        ACTION_VARIANT_CLASSES.outline,
                    )
                "
                @click="addItem"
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
            v-if="rowItems.length === 0"
            class="flex flex-col items-center justify-center gap-3 rounded-[var(--radius-fb-card)] border border-dashed border-fb-border bg-fb-surface-muted/40 px-4 py-8 text-center"
        >
            <p class="text-sm text-fb-muted">{{ emptyMessage }}</p>
            <button
                v-if="canAdd"
                type="button"
                data-repeater-action="add"
                :class="
                    cn(
                        'inline-flex items-center gap-1.5 rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium fb-touch-target motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 print:hidden',
                        ACTION_VARIANT_CLASSES.primary,
                    )
                "
                @click="addItem"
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
        </div>

        <AccordionRoot
            v-else-if="isCollapsible"
            v-model="expandedKeys"
            type="multiple"
            :unmount-on-hide="false"
            class="space-y-3"
        >
            <AccordionItem
                v-for="item in rowItems"
                :key="item.key"
                :value="item.key"
                :data-slot="DATA_SLOT.repeaterItem"
                :data-repeater-index="item.index"
                :data-invalid="item.errorCount > 0 ? 'true' : undefined"
                :data-dirty="item.isDirty ? 'true' : undefined"
                :class="
                    cn(
                        THEME_PRESET_CLASSES[preset].card,
                        'break-inside-avoid',
                        item.errorCount > 0 ? 'border-fb-danger/50' : '',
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
                                        isExpanded(item.key) ? 'rotate-180' : '',
                                    )
                                "
                                aria-hidden="true"
                            />
                            <svg
                                v-else
                                :class="
                                    cn(
                                        'size-4 shrink-0 text-fb-muted motion-safe:transition-transform print:hidden',
                                        isExpanded(item.key) ? 'rotate-180' : '',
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
                            <span class="truncate">{{ item.label }}</span>
                            <span
                                v-if="item.isDirty"
                                class="inline-block size-1.5 shrink-0 rounded-full bg-fb-warning"
                                title="Unsaved changes"
                            >
                                <span class="sr-only">Unsaved changes</span>
                            </span>
                            <span
                                v-if="item.errorCount > 0"
                                class="inline-flex shrink-0 items-center rounded-full bg-fb-danger px-1.5 py-0.5 text-[11px] font-semibold leading-none text-fb-danger-foreground"
                            >
                                {{ item.errorCount }}
                                <span class="sr-only">
                                    {{ item.errorCount === 1 ? 'error' : 'errors' }}
                                </span>
                            </span>
                        </AccordionTrigger>
                    </AccordionHeader>

                    <div v-if="isInteractive" class="flex shrink-0 items-center gap-0.5 print:hidden">
                        <template v-if="isReorderable">
                            <button
                                type="button"
                                data-repeater-action="move-up"
                                :disabled="item.index === 0"
                                :aria-label="`Move item ${item.index + 1} up`"
                                :class="iconButtonClasses"
                                @click="moveItem(item.index, item.index - 1)"
                            >
                                <component :is="arrowUpIcon" v-if="arrowUpIcon" class="size-4" aria-hidden="true" />
                                <svg v-else class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                    <path d="m18 15-6-6-6 6" stroke-linecap="round" stroke-linejoin="round" />
                                </svg>
                            </button>
                            <button
                                type="button"
                                data-repeater-action="move-down"
                                :disabled="item.index === rowItems.length - 1"
                                :aria-label="`Move item ${item.index + 1} down`"
                                :class="iconButtonClasses"
                                @click="moveItem(item.index, item.index + 1)"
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
                            :disabled="!canAdd"
                            :aria-label="`Duplicate item ${item.index + 1}`"
                            :class="iconButtonClasses"
                            @click="cloneItem(item.index)"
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
                            :aria-label="`Remove item ${item.index + 1}`"
                            :class="cn(iconButtonClasses, 'hover:text-fb-danger')"
                            @click="removeItem(item.index)"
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
                    <RepeaterRowProvider :scope="item.scope">
                        <div :class="bodyGridClasses">
                            <FormNode
                                v-for="child in props.node.children"
                                :key="child.path || child.name"
                                :node="child"
                                :parent-visible="containerState.visible"
                                :parent-disabled="containerState.disabled"
                                :parent-readonly="containerState.readonly"
                                :row-scope="item.scope"
                            />
                        </div>
                    </RepeaterRowProvider>
                </AccordionContent>
            </AccordionItem>
        </AccordionRoot>

        <div v-else class="space-y-3">
            <div
                v-for="item in rowItems"
                :key="item.key"
                :data-slot="DATA_SLOT.repeaterItem"
                :data-repeater-index="item.index"
                :data-invalid="item.errorCount > 0 ? 'true' : undefined"
                :data-dirty="item.isDirty ? 'true' : undefined"
                :class="
                    cn(
                        THEME_PRESET_CLASSES[preset].card,
                        'break-inside-avoid',
                        item.errorCount > 0 ? 'border-fb-danger/50' : '',
                    )
                "
            >
                <div class="flex items-center justify-between gap-2 border-b border-fb-border px-3 py-2">
                    <div class="flex min-w-0 items-center gap-2 text-start">
                        <span class="truncate text-sm font-medium text-fb-foreground">
                            {{ item.label }}
                        </span>
                        <span
                            v-if="item.isDirty"
                            class="inline-block size-1.5 shrink-0 rounded-full bg-fb-warning"
                            title="Unsaved changes"
                        >
                            <span class="sr-only">Unsaved changes</span>
                        </span>
                        <span
                            v-if="item.errorCount > 0"
                            class="inline-flex shrink-0 items-center rounded-full bg-fb-danger px-1.5 py-0.5 text-[11px] font-semibold leading-none text-fb-danger-foreground"
                        >
                            {{ item.errorCount }}
                            <span class="sr-only">
                                {{ item.errorCount === 1 ? 'error' : 'errors' }}
                            </span>
                        </span>
                    </div>

                    <div v-if="isInteractive" class="flex shrink-0 items-center gap-0.5 print:hidden">
                        <template v-if="isReorderable">
                            <button
                                type="button"
                                data-repeater-action="move-up"
                                :disabled="item.index === 0"
                                :aria-label="`Move item ${item.index + 1} up`"
                                :class="iconButtonClasses"
                                @click="moveItem(item.index, item.index - 1)"
                            >
                                <component :is="arrowUpIcon" v-if="arrowUpIcon" class="size-4" aria-hidden="true" />
                                <svg v-else class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                    <path d="m18 15-6-6-6 6" stroke-linecap="round" stroke-linejoin="round" />
                                </svg>
                            </button>
                            <button
                                type="button"
                                data-repeater-action="move-down"
                                :disabled="item.index === rowItems.length - 1"
                                :aria-label="`Move item ${item.index + 1} down`"
                                :class="iconButtonClasses"
                                @click="moveItem(item.index, item.index + 1)"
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
                            :disabled="!canAdd"
                            :aria-label="`Duplicate item ${item.index + 1}`"
                            :class="iconButtonClasses"
                            @click="cloneItem(item.index)"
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
                            :aria-label="`Remove item ${item.index + 1}`"
                            :class="cn(iconButtonClasses, 'hover:text-fb-danger')"
                            @click="removeItem(item.index)"
                        >
                            <component :is="trashIcon" v-if="trashIcon" class="size-4" aria-hidden="true" />
                            <svg v-else class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                <path d="M3 6h18M8 6V4h8v2m-9 0 1 14h8l1-14" stroke-linecap="round" stroke-linejoin="round" />
                            </svg>
                        </button>
                    </div>
                </div>

                <div :class="DENSITY_CLASSES[density].sectionPadding">
                    <RepeaterRowProvider :scope="item.scope">
                        <div :class="bodyGridClasses">
                            <FormNode
                                v-for="child in props.node.children"
                                :key="child.path || child.name"
                                :node="child"
                                :parent-visible="containerState.visible"
                                :parent-disabled="containerState.disabled"
                                :parent-readonly="containerState.readonly"
                                :row-scope="item.scope"
                            />
                        </div>
                    </RepeaterRowProvider>
                </div>
            </div>
        </div>
    </div>
</template>
