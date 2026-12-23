<script setup lang="ts">
import {
    PopoverContent,
    PopoverPortal,
    PopoverRoot,
    PopoverTrigger,
    TreeItem,
    TreeRoot,
} from 'reka-ui';
import {
    computed,
    inject,
    nextTick,
    shallowRef,
    useTemplateRef,
    watch,
    type CSSProperties,
    type InjectionKey,
} from 'vue';
import { useOptionalFormRuntime, useRepeaterRow } from '../../composables/context';
import {
    useTreeOptions,
    type ReadonlyTreeOptionItem,
} from '../../composables/useTreeOptions';
import { useVirtualOptions, type VirtualItemSlice } from '../../composables/useVirtualOptions';
import { cn } from '../../engine/cn';
import { DENSITY_CLASSES, THEME_PRESET_CLASSES } from '../../engine/theme';
import type {
    TreeOptionItem,
    TreeSelectable,
    TreeSelectConfig,
    TreeStoreStrategy,
} from '../../types/fields-additional';
import type { FieldComponentProps, FieldSchema } from '../../types/schema';
import FieldWrapper from './shared/FieldWrapper.vue';

type TreeModelValue = string | number | Array<string | number> | null;

const FORM_MODAL_DEPTH_KEY: InjectionKey<number> = Symbol.for('eidos:form-builder:modal-depth');

const props = defineProps<FieldComponentProps<TreeModelValue>>();

const emit = defineEmits<{
    'update:modelValue': [value: TreeModelValue];
    blur: [event: FocusEvent];
    focus: [event: FocusEvent];
}>();

const runtime = useOptionalFormRuntime();
const rowScope = useRepeaterRow();
const modalDepth = inject(FORM_MODAL_DEPTH_KEY, 0);

const open = shallowRef(false);
const searchInputRef = useTemplateRef<HTMLInputElement>('searchInput');
const triggerRef = useTemplateRef<HTMLButtonElement>('triggerEl');
const scrollContainerRef = useTemplateRef<HTMLElement>('scrollContainerEl');
const popupListId = computed(() => `${props.id}-tree-popup`);

function readTreeConfig(field: FieldSchema): TreeSelectConfig {
    const raw =
        (field.props.tree as Partial<TreeSelectConfig> | undefined) ??
        ((field as FieldSchema & { tree?: Partial<TreeSelectConfig> }).tree);
    const multiple = raw?.multiple ?? field.props.multiple === true;
    const cascade = multiple && (raw?.cascade ?? field.props.cascade === true);
    const selectable: TreeSelectable =
        raw?.selectable === 'leaf_only' ? 'leaf_only' : 'any';
    const storeStrategy: TreeStoreStrategy =
        raw?.storeStrategy === 'leaves' ||
        raw?.storeStrategy === 'ancestors' ||
        raw?.storeStrategy === 'all'
            ? raw.storeStrategy
            : cascade
              ? 'leaves'
              : 'all';
    const lazy = raw?.lazy ?? (field.props.lazy === true || field.remote !== null);
    const expandToLevel =
        typeof raw?.expandToLevel === 'number' && Number.isFinite(raw.expandToLevel)
            ? raw.expandToLevel
            : 0;
    const showPath = raw?.showPath ?? field.props.showPath === true;
    const maxItems =
        typeof raw?.maxItems === 'number' && Number.isFinite(raw.maxItems) && raw.maxItems > 0
            ? raw.maxItems
            : typeof field.props.maxItems === 'number' && Number.isFinite(field.props.maxItems)
              ? field.props.maxItems
              : null;
    return {
        multiple,
        selectable,
        cascade,
        storeStrategy,
        lazy,
        expandToLevel,
        showPath,
        virtualizeAbove:
            typeof raw?.virtualizeAbove === 'number' ? raw.virtualizeAbove : 200,
        maxItems,
    };
}

const config = computed<TreeSelectConfig>(() => readTreeConfig(props.field));
const isSearchable = computed(() =>
    props.field.remote !== null
        ? props.field.remote.searchable !== false
        : props.field.props.searchable === true,
);
const isClearable = computed(() => props.field.props.clearable !== false);
const isViewMode = computed(() => runtime?.schema.value.mode === 'view');
const isControlDisabled = computed(() => props.disabled || props.readonly);

const effectiveFieldState = computed(() =>
    runtime ? runtime.getFieldState(props.field, rowScope.value) : null,
);

const staticTreeOptions = computed<readonly TreeOptionItem[]>(() => {
    const raw = (effectiveFieldState.value?.options ?? props.field.options) as TreeOptionItem[];
    return Array.isArray(raw) ? raw : [];
});

const hydratedSelected = computed<readonly TreeOptionItem[]>(() => {
    const raw = props.field.remote?.hydratedSelected as TreeOptionItem[] | undefined;
    return Array.isArray(raw) ? raw : [];
});

const tree = useTreeOptions({
    path: () => props.field.path,
    endpoint: () => props.field.remote?.endpoint ?? null,
    contextToken: () => runtime?.contextToken.value ?? '',
    state: () => runtime?.values ?? {},
    dependsOn: () => props.field.remote?.dependsOn ?? props.field.dependsOn ?? [],
    rowScope: () => rowScope.value,
    visible: () => effectiveFieldState.value?.visible ?? true,
    staticOptions: () => staticTreeOptions.value,
    lazy: () => config.value.lazy,
    multiple: () => config.value.multiple,
    cascade: () => config.value.cascade,
    selectable: () => config.value.selectable,
    storeStrategy: () => config.value.storeStrategy,
    expandToLevel: () => config.value.expandToLevel,
    minChars: () => props.field.remote?.minChars ?? 2,
    debounceMs: () => props.field.remote?.debounceMs ?? 250,
    currentValue: () => props.modelValue,
    hydratedSelected: () => hydratedSelected.value,
    onUpdateValue: (next) => {
        const maxItems = config.value.maxItems;
        if (config.value.multiple && Array.isArray(next) && typeof maxItems === 'number') {
            if (next.length > maxItems) {
                return;
            }
        }
        emit('update:modelValue', next);
        if (!config.value.multiple && next !== null) {
            open.value = false;
            void nextTick(() => triggerRef.value?.focus());
        }
    },
    onLoaded: (payload) => {
        runtime?.emitEvent('remote-loaded', {
            path: payload.field,
            count: tree.nodes.value.length,
            page: 1,
            hasMore: false,
        });
    },
});

const themePreset = computed(() => runtime?.schema.value.ui.theme ?? 'default');
const density = computed(() => runtime?.schema.value.ui.density ?? 'comfortable');

const triggerClasses = computed(() =>
    cn(
        'fb-touch-target flex min-h-10 w-full items-center justify-between gap-2 text-start transition-colors motion-safe:duration-150',
        THEME_PRESET_CLASSES[themePreset.value].fieldInput,
        DENSITY_CLASSES[density.value].inputPadding,
        DENSITY_CLASSES[density.value].textSize,
        props.errors.length > 0 && 'border-fb-danger focus-visible:ring-fb-danger',
        isControlDisabled.value && 'cursor-not-allowed opacity-60',
        props.readonly && 'bg-fb-surface-muted/60',
    ),
);

const isSearchingMode = computed(
    () =>
        isSearchable.value &&
        tree.search.value.trim().length > 0 &&
        (tree.hasSearched.value || tree.searching.value || tree.searchError.value !== null),
);

function cloneMutableNodes(
    items: readonly ReadonlyTreeOptionItem[],
): TreeOptionItem[] {
    return items.map((item) => ({
        ...item,
        meta: item.meta ? { ...item.meta } : undefined,
        path: item.path ? item.path.map((seg) => ({ ...seg })) : item.path,
        children: item.children ? cloneMutableNodes(item.children) : undefined,
    }));
}

const mutableTreeItems = computed<TreeOptionItem[]>(() =>
    cloneMutableNodes(tree.nodes.value),
);

const expandedKeyList = computed<string[]>(() => [...tree.expandedKeys.value]);
const expandedKeySet = computed<Set<string>>(() => new Set(tree.expandedKeys.value));

function countVisibleTreeNodes(
    items: readonly TreeOptionItem[],
    expanded: ReadonlySet<string>,
): number {
    let count = 0;
    for (const item of items) {
        count += 1;
        if (
            item.children &&
            item.children.length > 0 &&
            expanded.has(String(item.value))
        ) {
            count += countVisibleTreeNodes(item.children, expanded);
        }
    }
    return count;
}

const visibleFlatNodeCount = computed<number>(() =>
    countVisibleTreeNodes(mutableTreeItems.value, expandedKeySet.value),
);

const virtual = useVirtualOptions({
    count: () => visibleFlatNodeCount.value,
    scrollElement: () => scrollContainerRef.value,
    threshold: () => config.value.virtualizeAbove ?? 200,
    enabled: () =>
        open.value &&
        !isSearchingMode.value &&
        scrollContainerRef.value !== null &&
        visibleFlatNodeCount.value > (config.value.virtualizeAbove ?? 200),
    estimateSize: () => 36,
});

function getVirtualTreeRows<T>(items: readonly T[]): Array<{ vItem: VirtualItemSlice; item: T }> {
    if (!virtual.isVirtualized.value) {
        return [];
    }
    const rows: Array<{ vItem: VirtualItemSlice; item: T }> = [];
    for (const vItem of virtual.virtualItems.value) {
        const item = items[vItem.index];
        if (item !== undefined) {
            rows.push({ vItem, item });
        }
    }
    return rows;
}

function getTreeItemStyle(level: number, start?: number): CSSProperties {
    const base: CSSProperties = {
        paddingInlineStart: `${(level - 1) * 1.25 + 0.5}rem`,
    };
    if (start !== undefined) {
        base.position = 'absolute';
        base.top = '0px';
        base.insetInlineStart = '0px';
        base.width = '100%';
        base.transform = `translateY(${start}px)`;
    }
    return base;
}

watch(visibleFlatNodeCount, () => {
    if (virtual.isVirtualized.value) {
        virtual.measure();
    }
});

function getNodeKey(node: TreeOptionItem): string {
    return String(node.value);
}

function getNodeChildren(node: TreeOptionItem): TreeOptionItem[] | undefined {
    return node.children && node.children.length > 0 ? node.children : undefined;
}

function nodeHasExpandToggle(node: TreeOptionItem): boolean {
    if (node.hasChildren === true) {
        return true;
    }
    return Array.isArray(node.children) && node.children.length > 0;
}

function nodeCheckedState(node: ReadonlyTreeOptionItem): boolean | 'mixed' {
    return tree.checkedState(node.value);
}

function nodeAriaChecked(node: TreeOptionItem): 'true' | 'false' | 'mixed' | undefined {
    if (!config.value.multiple) {
        return undefined;
    }
    const state = nodeCheckedState(node);
    if (state === 'mixed') {
        return 'mixed';
    }
    return state ? 'true' : 'false';
}

function nodeDataState(node: ReadonlyTreeOptionItem): string {
    if (tree.isNodeLoading(node.value)) {
        return 'loading';
    }
    if (!tree.isNodeSelectable(node)) {
        return 'disabled';
    }
    const state = nodeCheckedState(node);
    if (state === 'mixed') {
        return 'indeterminate';
    }
    return state ? 'checked' : 'unchecked';
}

function handleNodeSelect(node: ReadonlyTreeOptionItem): void {
    if (isControlDisabled.value) {
        return;
    }
    if (!tree.isNodeSelectable(node)) {
        return;
    }
    void tree.toggle(node);
}

function handleNodeToggle(node: TreeOptionItem): void {
    if (!nodeHasExpandToggle(node)) {
        return;
    }
    void tree.toggleExpand(node.value);
}

function handleRemoveChip(value: string | number): void {
    if (isControlDisabled.value) {
        return;
    }
    void tree.toggle(value);
}

function handleClear(): void {
    if (isControlDisabled.value) {
        return;
    }
    emit('update:modelValue', config.value.multiple ? [] : null);
    void nextTick(() => triggerRef.value?.focus());
}

function handleSearchInput(event: Event): void {
    const target = event.target as HTMLInputElement;
    tree.setSearch(target.value);
}

watch(open, (isOpen) => {
    if (!isOpen) {
        return;
    }
    if (config.value.lazy && !tree.hasLoadedRoots.value) {
        void tree.loadRoots();
    }
    if (isSearchable.value) {
        void nextTick(() => {
            searchInputRef.value?.focus();
        });
    }
});

const placeholderText = computed(() => props.field.placeholder ?? 'Select...');
</script>

<template>
    <FieldWrapper
        :field="field"
        :id="id"
        :errors="errors"
        :disabled="disabled"
        :readonly="readonly"
        :required="required"
        :loading="loading"
    >
        <template #default="{ describedBy, invalid, required: ariaRequired }">
            <!-- View mode -->
            <div v-if="isViewMode" class="flex flex-wrap gap-1.5" data-slot="tree-view">
                <span
                    v-if="tree.selectedItems.value.length === 0"
                    class="text-fb-muted text-sm"
                >
                    {{ field.emptyDisplay ?? '—' }}
                </span>
                <span
                    v-for="item in tree.selectedItems.value"
                    :key="`view:${String(item.value)}`"
                    :data-state="item.unavailable ? 'invalid' : undefined"
                    :class="
                        cn(
                            'inline-flex items-center rounded-[var(--radius-fb-input)] px-2 py-0.5 text-sm',
                            item.unavailable
                                ? 'border-fb-danger/40 bg-fb-danger/10 text-fb-danger border'
                                : 'bg-fb-surface-muted text-fb-foreground',
                        )
                    "
                >
                    {{ config.showPath ? item.pathLabel : item.label }}
                    <span v-if="item.unavailable" class="sr-only">(no longer available)</span>
                </span>
            </div>

            <!-- Interactive mode -->
            <div v-else class="space-y-2">
                <div
                    v-if="config.multiple && tree.selectedItems.value.length > 0"
                    role="group"
                    class="flex flex-wrap gap-1.5"
                    aria-label="Selected options"
                >
                    <span
                        v-for="item in tree.selectedItems.value"
                        :key="`chip:${String(item.value)}`"
                        :data-state="item.unavailable ? 'invalid' : undefined"
                        :class="
                            cn(
                                'inline-flex max-w-full items-center gap-1 rounded-[var(--radius-fb-input)] py-0.5 ps-2 pe-1 text-xs font-medium',
                                item.unavailable
                                    ? 'border-fb-danger/40 bg-fb-danger/10 text-fb-danger border'
                                    : 'bg-fb-surface-muted text-fb-foreground',
                            )
                        "
                    >
                        <span class="truncate">
                            {{ config.showPath ? item.pathLabel : item.label }}
                        </span>
                        <span v-if="item.unavailable" class="sr-only">
                            (no longer available)
                        </span>
                        <button
                            v-if="!isControlDisabled"
                            type="button"
                            :aria-label="`Remove ${item.label}`"
                            class="fb-touch-target text-fb-muted hover:text-fb-foreground focus-visible:ring-fb-ring inline-flex shrink-0 items-center justify-center rounded-full p-0.5 focus-visible:outline-none focus-visible:ring-2"
                            @click="handleRemoveChip(item.value)"
                        >
                            <svg aria-hidden="true" class="size-3" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">
                                <path d="M18 6 6 18" />
                                <path d="m6 6 12 12" />
                            </svg>
                        </button>
                    </span>
                </div>

                <PopoverRoot v-model:open="open">
                    <div class="relative flex w-full items-center gap-1">
                        <PopoverTrigger as-child>
                            <button
                                :id="id"
                                ref="triggerEl"
                                type="button"
                                role="combobox"
                                aria-haspopup="tree"
                                :aria-expanded="open"
                                :aria-controls="open ? popupListId : undefined"
                                :aria-describedby="describedBy"
                                :aria-invalid="invalid"
                                :aria-required="ariaRequired"
                                :disabled="isControlDisabled"
                                data-slot="field-input"
                                :data-form-field="field.path"
                                :class="cn(triggerClasses, 'min-w-0 flex-1')"
                                @blur="emit('blur', $event)"
                                @focus="emit('focus', $event)"
                            >
                                <span class="flex min-w-0 flex-1 items-center">
                                    <span
                                        v-if="tree.selectedItems.value.length === 0"
                                        class="text-fb-muted truncate"
                                    >
                                        {{ placeholderText }}
                                    </span>
                                    <span
                                        v-else-if="config.multiple"
                                        class="truncate"
                                    >
                                        {{
                                            tree.selectedItems.value.length === 1
                                                ? (config.showPath
                                                      ? tree.selectedItems.value[0]?.pathLabel
                                                      : tree.selectedItems.value[0]?.label)
                                                : `${tree.selectedItems.value.length} selected`
                                        }}
                                    </span>
                                    <span
                                        v-else-if="tree.selectedItems.value[0]"
                                        :data-state="tree.selectedItems.value[0].unavailable ? 'invalid' : undefined"
                                        :class="
                                            cn(
                                                'truncate',
                                                tree.selectedItems.value[0].unavailable && 'text-fb-danger',
                                            )
                                        "
                                    >
                                        {{
                                            config.showPath
                                                ? tree.selectedItems.value[0].pathLabel
                                                : tree.selectedItems.value[0].label
                                        }}
                                        <span v-if="tree.selectedItems.value[0].unavailable" class="sr-only">
                                            (no longer available)
                                        </span>
                                    </span>
                                </span>

                                <svg aria-hidden="true" class="text-fb-muted size-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="m6 9 6 6 6-6" />
                                </svg>
                            </button>
                        </PopoverTrigger>

                        <button
                            v-if="isClearable && !isControlDisabled && tree.selectedItems.value.length > 0"
                            type="button"
                            aria-label="Clear selection"
                            class="fb-touch-target text-fb-muted hover:text-fb-foreground focus-visible:ring-fb-ring inline-flex shrink-0 items-center justify-center rounded-full p-1 focus-visible:outline-none focus-visible:ring-2"
                            @click="handleClear"
                        >
                            <svg aria-hidden="true" class="size-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round">
                                <path d="M18 6 6 18" />
                                <path d="m6 6 12 12" />
                            </svg>
                        </button>
                    </div>

                    <span class="sr-only" aria-live="polite" aria-atomic="true">
                        {{ tree.announcement.value }}
                    </span>

                    <PopoverPortal>
                        <PopoverContent
                            :side-offset="4"
                            align="start"
                            class="border-fb-border bg-fb-surface text-fb-foreground max-h-80 w-[var(--reka-popover-trigger-width)] min-w-64 overflow-hidden rounded-[var(--radius-fb-card)] border shadow-md"
                            :style="{ zIndex: 48 + Math.max(0, modalDepth - 1) * 10 }"
                        >
                            <div v-if="isSearchable" class="border-fb-border-subtle border-b p-2">
                                <input
                                    ref="searchInput"
                                    type="search"
                                    :value="tree.search.value"
                                    placeholder="Search..."
                                    aria-label="Search options"
                                    class="border-fb-border bg-fb-surface text-fb-foreground placeholder:text-fb-muted focus-visible:ring-fb-ring w-full rounded-[var(--radius-fb-input)] border px-2.5 py-1.5 text-sm focus-visible:outline-none focus-visible:ring-2"
                                    @input="handleSearchInput"
                                />
                            </div>

                            <div ref="scrollContainerEl" class="max-h-64 overflow-y-auto p-1">
                                <!-- Search results view -->
                                <template v-if="isSearchingMode">
                                    <div
                                        v-if="tree.searching.value"
                                        :id="popupListId"
                                        role="status"
                                        aria-busy="true"
                                        class="text-fb-muted flex items-center gap-2 px-3 py-2 text-xs"
                                    >
                                        <span>Searching...</span>
                                    </div>
                                    <div
                                        v-else-if="tree.searchError.value"
                                        :id="popupListId"
                                        role="alert"
                                        class="text-fb-danger flex items-center justify-between gap-2 px-3 py-2 text-xs"
                                    >
                                        <span>{{ tree.searchError.value }}</span>
                                        <button
                                            type="button"
                                            class="fb-touch-target border-fb-danger/40 focus-visible:ring-fb-ring rounded-[var(--radius-fb-input)] border px-2 py-1 text-xs font-medium focus-visible:outline-none focus-visible:ring-2"
                                            @click="tree.retrySearch()"
                                        >
                                            Retry
                                        </button>
                                    </div>
                                    <div
                                        v-else-if="tree.searchResults.value.length === 0"
                                        :id="popupListId"
                                        class="text-fb-muted px-3 py-2.5 text-center text-xs"
                                    >
                                        No options found.
                                    </div>
                                    <ul
                                        v-else
                                        :id="popupListId"
                                        role="listbox"
                                        :aria-label="field.label"
                                        :aria-multiselectable="config.multiple || undefined"
                                        class="space-y-0.5"
                                    >
                                        <li
                                            v-for="item in tree.searchResults.value"
                                            :key="`search:${String(item.value)}`"
                                            role="none"
                                        >
                                            <button
                                                type="button"
                                                role="option"
                                                :aria-selected="nodeCheckedState(item) === true"
                                                :aria-disabled="!tree.isNodeSelectable(item) ? 'true' : undefined"
                                                data-slot="tree-node"
                                                :data-state="nodeDataState(item)"
                                                :data-form-field="field.path"
                                                class="fb-touch-target hover:bg-fb-surface-muted focus-visible:ring-fb-ring flex w-full items-center justify-between gap-2 rounded-[var(--radius-fb-input)] px-2.5 py-1.5 text-start text-sm focus-visible:outline-none focus-visible:ring-2"
                                                @click="handleNodeSelect(item)"
                                            >
                                                <span class="min-w-0 flex-1">
                                                    <span class="block truncate font-medium">{{ item.label }}</span>
                                                    <span
                                                        v-if="item.path && item.path.length > 0"
                                                        class="text-fb-muted block truncate text-xs"
                                                    >
                                                        {{ item.path.map((s) => s.label).join(' \u203a ') }}
                                                    </span>
                                                </span>
                                                <svg
                                                    v-if="nodeCheckedState(item) === true"
                                                    aria-hidden="true"
                                                    class="text-fb-primary size-4 shrink-0"
                                                    viewBox="0 0 24 24"
                                                    fill="none"
                                                    stroke="currentColor"
                                                    stroke-width="2"
                                                    stroke-linecap="round"
                                                    stroke-linejoin="round"
                                                >
                                                    <path d="M20 6 9 17l-5-5" />
                                                </svg>
                                            </button>
                                        </li>
                                    </ul>
                                </template>

                                <!-- Tree view -->
                                <template v-else>
                                    <div
                                        v-if="config.lazy && tree.isNodeLoading('__root__')"
                                        :id="popupListId"
                                        role="status"
                                        aria-busy="true"
                                        class="text-fb-muted flex items-center gap-2 px-3 py-2.5 text-xs"
                                    >
                                        <span>Loading options...</span>
                                    </div>
                                    <div
                                        v-else-if="tree.error.value"
                                        :id="popupListId"
                                        role="alert"
                                        class="text-fb-danger flex items-center justify-between gap-2 px-3 py-2 text-xs"
                                    >
                                        <span>{{ tree.error.value }}</span>
                                        <button
                                            type="button"
                                            class="fb-touch-target border-fb-danger/40 focus-visible:ring-fb-ring rounded-[var(--radius-fb-input)] border px-2 py-1 text-xs font-medium focus-visible:outline-none focus-visible:ring-2"
                                            @click="tree.retryNode(null)"
                                        >
                                            Retry
                                        </button>
                                    </div>
                                    <div
                                        v-else-if="mutableTreeItems.length === 0"
                                        :id="popupListId"
                                        class="text-fb-muted px-3 py-2.5 text-center text-xs"
                                    >
                                        No options available.
                                    </div>
                                    <TreeRoot
                                        v-else
                                        :id="popupListId"
                                        v-slot="{ flattenItems }"
                                        :items="mutableTreeItems"
                                        :get-key="getNodeKey"
                                        :get-children="getNodeChildren"
                                        :expanded="expandedKeyList"
                                        :multiple="config.multiple"
                                        :disabled="isControlDisabled"
                                        :aria-multiselectable="config.multiple ? 'true' : undefined"
                                        :aria-label="field.label"
                                        class="space-y-0.5 outline-none"
                                    >
                                        <div
                                            v-if="virtual.isVirtualized.value"
                                            role="none"
                                            class="relative w-full"
                                            :style="{ height: `${virtual.totalSize.value}px` }"
                                        >
                                            <TreeItem
                                                v-for="row in getVirtualTreeRows(flattenItems)"
                                                :key="row.item._id"
                                                :value="row.item.value"
                                                :level="row.item.level"
                                                :data-index="row.vItem.index"
                                                :aria-checked="nodeAriaChecked(row.item.value)"
                                                :aria-expanded="
                                                    nodeHasExpandToggle(row.item.value)
                                                        ? tree.isExpanded(row.item.value.value)
                                                        : undefined
                                                "
                                                :aria-busy="tree.isNodeLoading(row.item.value.value) ? 'true' : undefined"
                                                :aria-disabled="!tree.isNodeSelectable(row.item.value) ? 'true' : undefined"
                                                data-slot="tree-node"
                                                :data-state="nodeDataState(row.item.value)"
                                                :data-form-field="field.path"
                                                :style="getTreeItemStyle(row.item.level, row.vItem.start)"
                                                class="fb-touch-target hover:bg-fb-surface-muted focus-visible:ring-fb-ring flex cursor-pointer items-center gap-1.5 rounded-[var(--radius-fb-input)] py-1.5 pe-2 text-sm outline-none select-none focus-visible:ring-2"
                                                @select.prevent="handleNodeSelect(row.item.value)"
                                                @toggle.prevent="handleNodeToggle(row.item.value)"
                                            >
                                                <span
                                                    v-if="nodeHasExpandToggle(row.item.value)"
                                                    aria-hidden="true"
                                                    class="text-fb-muted hover:text-fb-foreground inline-flex size-5 shrink-0 cursor-pointer items-center justify-center rounded-sm"
                                                    @click.stop="handleNodeToggle(row.item.value)"
                                                >
                                                    <svg
                                                        v-if="tree.isNodeLoading(row.item.value.value)"
                                                        aria-hidden="true"
                                                        class="size-3.5 motion-safe:animate-spin"
                                                        viewBox="0 0 24 24"
                                                        fill="none"
                                                        stroke="currentColor"
                                                        stroke-width="2"
                                                        stroke-linecap="round"
                                                    >
                                                        <path d="M21 12a9 9 0 1 1-6.219-8.56" />
                                                    </svg>
                                                    <svg
                                                        v-else
                                                        aria-hidden="true"
                                                        :class="
                                                            cn(
                                                                'size-3.5 transition-transform motion-safe:duration-150',
                                                                tree.isExpanded(row.item.value.value) && 'rotate-90',
                                                            )
                                                        "
                                                        viewBox="0 0 24 24"
                                                        fill="none"
                                                        stroke="currentColor"
                                                        stroke-width="2"
                                                        stroke-linecap="round"
                                                        stroke-linejoin="round"
                                                    >
                                                        <path d="m9 18 6-6-6-6" />
                                                    </svg>
                                                </span>
                                                <span v-else class="inline-block size-5 shrink-0" aria-hidden="true" />

                                                <span
                                                    v-if="config.multiple"
                                                    :aria-disabled="!tree.isNodeSelectable(row.item.value) ? 'true' : undefined"
                                                    data-slot="tree-checkbox"
                                                    :class="
                                                        cn(
                                                            'inline-flex size-4 shrink-0 items-center justify-center rounded-[3px] border',
                                                            nodeCheckedState(row.item.value) === true
                                                                ? 'border-fb-primary bg-fb-primary text-fb-primary-foreground'
                                                                : nodeCheckedState(row.item.value) === 'mixed'
                                                                  ? 'border-fb-primary bg-fb-primary/15 text-fb-primary'
                                                                  : 'border-fb-border bg-fb-surface',
                                                            !tree.isNodeSelectable(row.item.value) && 'opacity-40',
                                                        )
                                                    "
                                                >
                                                    <svg
                                                        v-if="nodeCheckedState(row.item.value) === true"
                                                        aria-hidden="true"
                                                        class="size-3"
                                                        viewBox="0 0 24 24"
                                                        fill="none"
                                                        stroke="currentColor"
                                                        stroke-width="3"
                                                        stroke-linecap="round"
                                                        stroke-linejoin="round"
                                                    >
                                                        <path d="M20 6 9 17l-5-5" />
                                                    </svg>
                                                    <svg
                                                        v-else-if="nodeCheckedState(row.item.value) === 'mixed'"
                                                        aria-hidden="true"
                                                        class="size-3"
                                                        viewBox="0 0 24 24"
                                                        fill="none"
                                                        stroke="currentColor"
                                                        stroke-width="3"
                                                        stroke-linecap="round"
                                                    >
                                                        <path d="M5 12h14" />
                                                    </svg>
                                                </span>

                                                <span
                                                    :class="
                                                        cn(
                                                            'min-w-0 flex-1 truncate',
                                                            !tree.isNodeSelectable(row.item.value) && 'text-fb-muted',
                                                        )
                                                    "
                                                >
                                                    {{ row.item.value.label }}
                                                </span>

                                                <svg
                                                    v-if="!config.multiple && nodeCheckedState(row.item.value) === true"
                                                    aria-hidden="true"
                                                    class="text-fb-primary size-4 shrink-0"
                                                    viewBox="0 0 24 24"
                                                    fill="none"
                                                    stroke="currentColor"
                                                    stroke-width="2"
                                                    stroke-linecap="round"
                                                    stroke-linejoin="round"
                                                >
                                                    <path d="M20 6 9 17l-5-5" />
                                                </svg>
                                            </TreeItem>
                                        </div>

                                        <template v-else>
                                            <TreeItem
                                                v-for="item in flattenItems"
                                                :key="item._id"
                                                :value="item.value"
                                                :level="item.level"
                                                :aria-checked="nodeAriaChecked(item.value)"
                                                :aria-expanded="
                                                    nodeHasExpandToggle(item.value)
                                                        ? tree.isExpanded(item.value.value)
                                                        : undefined
                                                "
                                                :aria-busy="tree.isNodeLoading(item.value.value) ? 'true' : undefined"
                                                :aria-disabled="!tree.isNodeSelectable(item.value) ? 'true' : undefined"
                                                data-slot="tree-node"
                                                :data-state="nodeDataState(item.value)"
                                                :data-form-field="field.path"
                                                :style="getTreeItemStyle(item.level)"
                                                class="fb-touch-target hover:bg-fb-surface-muted focus-visible:ring-fb-ring flex cursor-pointer items-center gap-1.5 rounded-[var(--radius-fb-input)] py-1.5 pe-2 text-sm outline-none select-none focus-visible:ring-2"
                                                @select.prevent="handleNodeSelect(item.value)"
                                                @toggle.prevent="handleNodeToggle(item.value)"
                                            >
                                                <span
                                                    v-if="nodeHasExpandToggle(item.value)"
                                                    aria-hidden="true"
                                                    class="text-fb-muted hover:text-fb-foreground inline-flex size-5 shrink-0 cursor-pointer items-center justify-center rounded-sm"
                                                    @click.stop="handleNodeToggle(item.value)"
                                                >
                                                    <svg
                                                        v-if="tree.isNodeLoading(item.value.value)"
                                                        aria-hidden="true"
                                                        class="size-3.5 motion-safe:animate-spin"
                                                        viewBox="0 0 24 24"
                                                        fill="none"
                                                        stroke="currentColor"
                                                        stroke-width="2"
                                                        stroke-linecap="round"
                                                    >
                                                        <path d="M21 12a9 9 0 1 1-6.219-8.56" />
                                                    </svg>
                                                    <svg
                                                        v-else
                                                        aria-hidden="true"
                                                        :class="
                                                            cn(
                                                                'size-3.5 transition-transform motion-safe:duration-150',
                                                                tree.isExpanded(item.value.value) && 'rotate-90',
                                                            )
                                                        "
                                                        viewBox="0 0 24 24"
                                                        fill="none"
                                                        stroke="currentColor"
                                                        stroke-width="2"
                                                        stroke-linecap="round"
                                                        stroke-linejoin="round"
                                                    >
                                                        <path d="m9 18 6-6-6-6" />
                                                    </svg>
                                                </span>
                                                <span v-else class="inline-block size-5 shrink-0" aria-hidden="true" />

                                                <span
                                                    v-if="config.multiple"
                                                    :aria-disabled="!tree.isNodeSelectable(item.value) ? 'true' : undefined"
                                                    data-slot="tree-checkbox"
                                                    :class="
                                                        cn(
                                                            'inline-flex size-4 shrink-0 items-center justify-center rounded-[3px] border',
                                                            nodeCheckedState(item.value) === true
                                                                ? 'border-fb-primary bg-fb-primary text-fb-primary-foreground'
                                                                : nodeCheckedState(item.value) === 'mixed'
                                                                  ? 'border-fb-primary bg-fb-primary/15 text-fb-primary'
                                                                  : 'border-fb-border bg-fb-surface',
                                                            !tree.isNodeSelectable(item.value) && 'opacity-40',
                                                        )
                                                    "
                                                >
                                                    <svg
                                                        v-if="nodeCheckedState(item.value) === true"
                                                        aria-hidden="true"
                                                        class="size-3"
                                                        viewBox="0 0 24 24"
                                                        fill="none"
                                                        stroke="currentColor"
                                                        stroke-width="3"
                                                        stroke-linecap="round"
                                                        stroke-linejoin="round"
                                                    >
                                                        <path d="M20 6 9 17l-5-5" />
                                                    </svg>
                                                    <svg
                                                        v-else-if="nodeCheckedState(item.value) === 'mixed'"
                                                        aria-hidden="true"
                                                        class="size-3"
                                                        viewBox="0 0 24 24"
                                                        fill="none"
                                                        stroke="currentColor"
                                                        stroke-width="3"
                                                        stroke-linecap="round"
                                                    >
                                                        <path d="M5 12h14" />
                                                    </svg>
                                                </span>

                                                <span
                                                    :class="
                                                        cn(
                                                            'min-w-0 flex-1 truncate',
                                                            !tree.isNodeSelectable(item.value) && 'text-fb-muted',
                                                        )
                                                    "
                                                >
                                                    {{ item.value.label }}
                                                </span>

                                                <svg
                                                    v-if="!config.multiple && nodeCheckedState(item.value) === true"
                                                    aria-hidden="true"
                                                    class="text-fb-primary size-4 shrink-0"
                                                    viewBox="0 0 24 24"
                                                    fill="none"
                                                    stroke="currentColor"
                                                    stroke-width="2"
                                                    stroke-linecap="round"
                                                    stroke-linejoin="round"
                                                >
                                                    <path d="M20 6 9 17l-5-5" />
                                                </svg>
                                            </TreeItem>
                                        </template>
                                    </TreeRoot>
                                </template>
                            </div>
                        </PopoverContent>
                    </PopoverPortal>
                </PopoverRoot>
            </div>
        </template>
    </FieldWrapper>
</template>
