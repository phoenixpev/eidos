import {
    computed,
    getCurrentScope,
    onScopeDispose,
    readonly,
    ref,
    shallowRef,
    toValue,
    watch,
    type MaybeRefOrGetter,
} from 'vue';
import { formFetch, isAbortError } from '../engine/http';
import { getByPath } from '../engine/path';
import type {
    TreeOptionItem,
    TreeOptionsResponse,
    TreePathSegment,
    TreeSelectable,
    TreeStoreStrategy,
} from '../types/fields-additional';
import type { RepeaterRowScope } from '../types/runtime';

export interface UseTreeOptionsOptions {
    path: MaybeRefOrGetter<string>;
    endpoint?: MaybeRefOrGetter<string | null>;
    contextToken: MaybeRefOrGetter<string>;
    state?: MaybeRefOrGetter<Record<string, unknown>>;
    dependsOn?: MaybeRefOrGetter<readonly string[]>;
    rowScope?: MaybeRefOrGetter<RepeaterRowScope | null>;
    visible?: MaybeRefOrGetter<boolean>;
    staticOptions?: MaybeRefOrGetter<readonly TreeOptionItem[]>;
    lazy?: MaybeRefOrGetter<boolean>;
    multiple?: MaybeRefOrGetter<boolean>;
    cascade?: MaybeRefOrGetter<boolean>;
    selectable?: MaybeRefOrGetter<TreeSelectable>;
    storeStrategy?: MaybeRefOrGetter<TreeStoreStrategy>;
    expandToLevel?: MaybeRefOrGetter<number>;
    minChars?: MaybeRefOrGetter<number>;
    debounceMs?: MaybeRefOrGetter<number>;
    currentValue?: MaybeRefOrGetter<string | number | Array<string | number> | null>;
    hydratedSelected?: MaybeRefOrGetter<readonly TreeOptionItem[]>;
    onUpdateValue?: (next: string | number | Array<string | number> | null) => void;
    onLoaded?: (payload: { field: string; parent: string | number | null }) => void;
}

/**
 * Accepts both mutable `TreeOptionItem` values and Vue's `DeepReadonly<TreeOptionItem>`
 * (whose `meta` index signature becomes `Readonly<unknown>`, rejecting mutable `Record<string, unknown>`).
 */
export type ReadonlyTreeOptionItem = Omit<
    Readonly<TreeOptionItem>,
    'children' | 'path' | 'meta'
> & {
    readonly children?: readonly ReadonlyTreeOptionItem[] | null;
    readonly path?: readonly Readonly<TreePathSegment>[] | null;
    readonly meta?: Readonly<Record<string, unknown>>;
};

const MAX_CHILDREN_CACHE_ENTRIES = 200;
const ROOT_PARENT_KEY = '__root__';

function toNodeKey(value: string | number): string {
    return `${typeof value}:${String(value)}`;
}

function toStringKey(value: string | number): string {
    return String(value);
}

function toSelectedScalarArray(
    value: string | number | Array<string | number> | null | undefined,
): Array<string | number> {
    if (Array.isArray(value)) {
        return value.filter((item): item is string | number => {
            return typeof item === 'string' || typeof item === 'number';
        });
    }
    if (typeof value === 'string' || typeof value === 'number') {
        return value === '' ? [] : [value];
    }
    return [];
}

function cloneNode(item: ReadonlyTreeOptionItem): TreeOptionItem {
    return {
        ...item,
        meta: item.meta ? { ...item.meta } : undefined,
        children: item.children ? cloneTree(item.children) : item.children,
        path: item.path ? item.path.map((seg) => ({ ...seg })) : item.path,
    };
}

function cloneTree(items: readonly ReadonlyTreeOptionItem[]): TreeOptionItem[] {
    return items.map(cloneNode);
}

function collectInitialExpandedKeys(
    items: readonly TreeOptionItem[],
    maxLevel: number,
    level = 0,
    out: string[] = [],
): string[] {
    if (maxLevel <= 0 || level >= maxLevel) {
        return out;
    }
    for (const item of items) {
        if (item.children && item.children.length > 0) {
            out.push(toStringKey(item.value));
            collectInitialExpandedKeys(item.children, maxLevel, level + 1, out);
        }
    }
    return out;
}

interface IndexedNode {
    node: TreeOptionItem;
    parentKey: string | null;
    childKeys: string[];
    ancestorPath: TreePathSegment[];
}

function indexTree(
    items: readonly TreeOptionItem[],
    parentKey: string | null = null,
    ancestors: readonly TreePathSegment[] = [],
    map: Map<string, IndexedNode> = new Map(),
): Map<string, IndexedNode> {
    for (const item of items) {
        const key = toStringKey(item.value);
        const childItems = item.children ?? [];
        const childKeys = childItems.map((child) => toStringKey(child.value));
        const currentAncestors = item.path && item.path.length > 0 ? [...item.path] : [...ancestors];
        map.set(key, {
            node: item,
            parentKey,
            childKeys,
            ancestorPath: currentAncestors,
        });
        if (childItems.length > 0) {
            indexTree(
                childItems,
                key,
                [...currentAncestors, { value: item.value, label: item.label }],
                map,
            );
        }
    }
    return map;
}

function collectDescendantKeys(
    key: string,
    index: Map<string, IndexedNode>,
    out: string[] = [],
): string[] {
    const entry = index.get(key);
    if (!entry) {
        return out;
    }
    for (const childKey of entry.childKeys) {
        out.push(childKey);
        collectDescendantKeys(childKey, index, out);
    }
    return out;
}

function collectPreOrderKeys(
    items: readonly TreeOptionItem[],
    out: string[] = [],
): string[] {
    for (const item of items) {
        out.push(toStringKey(item.value));
        if (item.children && item.children.length > 0) {
            collectPreOrderKeys(item.children, out);
        }
    }
    return out;
}

function attachChildrenToNode(
    items: readonly TreeOptionItem[],
    parentValue: string | number,
    children: readonly TreeOptionItem[],
): TreeOptionItem[] {
    const targetKey = toStringKey(parentValue);
    return items.map((item) => {
        if (toStringKey(item.value) === targetKey) {
            return {
                ...item,
                hasChildren: children.length > 0,
                children: cloneTree(children),
            };
        }
        if (item.children && item.children.length > 0) {
            return {
                ...item,
                children: attachChildrenToNode(item.children, parentValue, children),
            };
        }
        return item;
    });
}

function isNodeBranch(node: ReadonlyTreeOptionItem): boolean {
    if (node.hasChildren === true) {
        return true;
    }
    return Array.isArray(node.children) && node.children.length > 0;
}

function hashDependencies(deps: Record<string, unknown>): string {
    const sortedKeys = Object.keys(deps).sort();
    const normalized: Record<string, unknown> = {};
    for (const key of sortedKeys) {
        normalized[key] = deps[key];
    }
    return JSON.stringify(normalized);
}

export function useTreeOptions(options: UseTreeOptionsOptions) {
    const treeNodes = ref<TreeOptionItem[]>([]);
    const expandedKeys = ref<string[]>([]);
    const loadingNodeKeys = ref<string[]>([]);
    const loadedParents = ref<string[]>([]);
    const searchResults = ref<TreeOptionItem[]>([]);
    const pinnedItems = ref<TreeOptionItem[]>([]);
    const search = shallowRef('');
    const searching = shallowRef(false);
    const error = shallowRef<string | null>(null);
    const searchError = shallowRef<string | null>(null);
    const hasLoadedRoots = shallowRef(false);
    const hasSearched = shallowRef(false);
    const announcement = shallowRef('');

    const childrenCache = new Map<string, TreeOptionItem[]>();
    const activeChildrenAborts = new Map<string, AbortController>();
    let activeSearchAbort: AbortController | null = null;
    let searchTimer: ReturnType<typeof setTimeout> | null = null;
    let searchSeq = 0;
    let disposed = false;

    const isLazy = computed(() => toValue(options.lazy) === true);
    const isMultiple = computed(() => toValue(options.multiple) === true);
    const isCascade = computed(() => isMultiple.value && toValue(options.cascade) === true);
    const selectableMode = computed<TreeSelectable>(() => toValue(options.selectable) ?? 'any');
    const storeStrategy = computed<TreeStoreStrategy>(() => {
        const explicit = toValue(options.storeStrategy);
        if (explicit) {
            return explicit;
        }
        return isCascade.value ? 'leaves' : 'all';
    });
    const isVisible = computed(() => toValue(options.visible) ?? true);
    const minChars = computed(() => toValue(options.minChars) ?? 2);
    const debounceMs = computed(() => toValue(options.debounceMs) ?? 250);

    const dependenciesPayload = computed<Record<string, unknown>>(() => {
        const depsList = toValue(options.dependsOn) ?? [];
        if (depsList.length === 0 || !options.state) {
            return {};
        }
        const state = toValue(options.state);
        const scope = options.rowScope ? toValue(options.rowScope) : null;
        const deps: Record<string, unknown> = {};
        for (const dep of depsList) {
            deps[dep] = getByPath(state, dep, scope);
        }
        return deps;
    });

    const dependencyHash = computed(() => hashDependencies(dependenciesPayload.value));

    const nodeIndex = computed(() => indexTree(treeNodes.value));

    const selectedValues = computed<Array<string | number>>(() =>
        toSelectedScalarArray(toValue(options.currentValue)),
    );

    const selectedKeySet = computed<Set<string>>(
        () => new Set(selectedValues.value.map(toStringKey)),
    );

    const itemLookupByStringKey = computed<Map<string, TreeOptionItem>>(() => {
        const map = new Map<string, TreeOptionItem>();
        for (const [key, indexed] of nodeIndex.value.entries()) {
            map.set(key, indexed.node);
        }
        for (const item of searchResults.value) {
            map.set(toStringKey(item.value), item);
        }
        for (const item of pinnedItems.value) {
            if (!map.has(toStringKey(item.value))) {
                map.set(toStringKey(item.value), item);
            }
        }
        return map;
    });

    function seedHydrated(): void {
        const hydrated = toValue(options.hydratedSelected) ?? [];
        if (hydrated.length === 0) {
            return;
        }
        const seen = new Set<string>();
        const next: TreeOptionItem[] = [];
        for (const item of [...pinnedItems.value, ...hydrated]) {
            const key = toNodeKey(item.value);
            if (!seen.has(key)) {
                seen.add(key);
                next.push(item);
            }
        }
        pinnedItems.value = next;
    }

    seedHydrated();

    function seedStaticTree(): void {
        if (isLazy.value) {
            return;
        }
        const staticItems = toValue(options.staticOptions) ?? [];
        treeNodes.value = cloneTree(staticItems);
        const expandDepth = toValue(options.expandToLevel) ?? 0;
        if (expandDepth > 0 && expandedKeys.value.length === 0) {
            expandedKeys.value = collectInitialExpandedKeys(treeNodes.value, expandDepth);
        }
    }

    seedStaticTree();

    function buildChildrenCacheKey(parent: string | number | null, depHash: string): string {
        const parentToken = parent === null ? ROOT_PARENT_KEY : toNodeKey(parent);
        return JSON.stringify([parentToken, depHash]);
    }

    function setChildrenCache(key: string, value: TreeOptionItem[]): void {
        if (childrenCache.has(key)) {
            childrenCache.delete(key);
        } else if (childrenCache.size >= MAX_CHILDREN_CACHE_ENTRIES) {
            const oldest = childrenCache.keys().next().value;
            if (oldest !== undefined) {
                childrenCache.delete(oldest);
            }
        }
        childrenCache.set(key, cloneTree(value));
    }

    function abortAllChildrenFetches(): void {
        for (const controller of activeChildrenAborts.values()) {
            controller.abort();
        }
        activeChildrenAborts.clear();
        loadingNodeKeys.value = [];
    }

    function abortSearch(): void {
        if (activeSearchAbort) {
            activeSearchAbort.abort();
            activeSearchAbort = null;
        }
    }

    function clearSearchTimer(): void {
        if (searchTimer !== null) {
            clearTimeout(searchTimer);
            searchTimer = null;
        }
    }

    function isNodeSelectable(node: ReadonlyTreeOptionItem): boolean {
        if (node.disabled === true || node.selectable === false) {
            return false;
        }
        if (selectableMode.value === 'leaf_only' && isNodeBranch(node)) {
            return false;
        }
        return true;
    }

    function formatPath(item: TreeOptionItem): string {
        const indexed = nodeIndex.value.get(toStringKey(item.value));
        const segments =
            item.path && item.path.length > 0
                ? item.path
                : (indexed?.ancestorPath ?? []);
        if (segments.length === 0) {
            return item.label;
        }
        return [...segments.map((seg) => seg.label), item.label].join(' \u203a ');
    }

    function getDisplayItems(values: readonly (string | number)[]): Array<{
        value: string | number;
        label: string;
        pathLabel: string;
        unavailable: boolean;
    }> {
        return values.map((val) => {
            const found = itemLookupByStringKey.value.get(toStringKey(val));
            if (!found) {
                return {
                    value: val,
                    label: String(val),
                    pathLabel: String(val),
                    unavailable: true,
                };
            }
            return {
                value: found.value,
                label: found.label,
                pathLabel: formatPath(found),
                unavailable: false,
            };
        });
    }

    /**
     * Expands the currently stored canonical selection into the full set of
     * implicitly checked leaf/branch keys for tri-state evaluation.
     */
    const effectiveCheckedKeySet = computed<Set<string>>(() => {
        const rawSet = selectedKeySet.value;
        if (!isCascade.value) {
            return rawSet;
        }

        const idx = nodeIndex.value;
        const expanded = new Set<string>(rawSet);

        // Under Ancestors strategy, a checked ancestor implies all loaded descendants.
        if (storeStrategy.value === 'ancestors' || storeStrategy.value === 'all') {
            for (const key of rawSet) {
                for (const descKey of collectDescendantKeys(key, idx)) {
                    expanded.add(descKey);
                }
            }
        }

        return expanded;
    });

    const checkedStateMap = computed<Map<string, boolean | 'mixed'>>(() => {
        const map = new Map<string, boolean | 'mixed'>();
        const rawSet = selectedKeySet.value;
        if (!isCascade.value) {
            for (const key of rawSet) {
                map.set(key, true);
            }
            return map;
        }

        const idx = nodeIndex.value;
        const eff = effectiveCheckedKeySet.value;
        const loadedSet = new Set(loadedParents.value);
        const visiting = new Set<string>();

        const compute = (key: string): boolean | 'mixed' => {
            const cached = map.get(key);
            if (cached !== undefined) {
                return cached;
            }
            if (visiting.has(key)) {
                return eff.has(key);
            }
            const entry = idx.get(key);
            if (!entry || entry.childKeys.length === 0) {
                const leafState = eff.has(key);
                map.set(key, leafState);
                return leafState;
            }

            visiting.add(key);
            let checkedCount = 0;
            let mixedCount = 0;
            for (const childKey of entry.childKeys) {
                const childState = compute(childKey);
                if (childState === true) {
                    checkedCount += 1;
                } else if (childState === 'mixed') {
                    mixedCount += 1;
                }
            }
            visiting.delete(key);

            let result: boolean | 'mixed';
            if (checkedCount === entry.childKeys.length) {
                result = true;
            } else if (checkedCount > 0 || mixedCount > 0) {
                result = 'mixed';
            } else {
                result = eff.has(key) && isLazy.value && !loadedSet.has(key) ? true : false;
            }
            map.set(key, result);
            return result;
        };

        for (const key of idx.keys()) {
            compute(key);
        }

        return map;
    });

    function checkedState(value: string | number): boolean | 'mixed' {
        const key = toStringKey(value);
        if (!isCascade.value) {
            return selectedKeySet.value.has(key);
        }
        const cached = checkedStateMap.value.get(key);
        return cached !== undefined ? cached : effectiveCheckedKeySet.value.has(key);
    }

    function normalizeForStrategy(
        checkedLeavesOrNodes: ReadonlySet<string>,
    ): Array<string | number> {
        const idx = nodeIndex.value;
        const strategy = storeStrategy.value;
        const valueByStrKey = new Map<string, string | number>();
        for (const [key, entry] of idx.entries()) {
            valueByStrKey.set(key, entry.node.value);
        }
        for (const item of searchResults.value) {
            valueByStrKey.set(toStringKey(item.value), item.value);
        }
        for (const val of selectedValues.value) {
            if (!valueByStrKey.has(toStringKey(val))) {
                valueByStrKey.set(toStringKey(val), val);
            }
        }

        const resultKeys = new Set<string>();

        if (!isCascade.value) {
            for (const key of checkedLeavesOrNodes) {
                resultKeys.add(key);
            }
        } else if (strategy === 'leaves') {
            for (const key of checkedLeavesOrNodes) {
                const entry = idx.get(key);
                if (!entry || entry.childKeys.length === 0) {
                    resultKeys.add(key);
                }
            }
        } else if (strategy === 'ancestors') {
            const fullChecked = new Set<string>(checkedLeavesOrNodes);

            // Compute bottom-up whether each loaded branch is fully checked.
            const isFullyChecked = (key: string): boolean => {
                const entry = idx.get(key);
                if (!entry || entry.childKeys.length === 0) {
                    return fullChecked.has(key);
                }
                const allChildrenFull = entry.childKeys.every((childKey) =>
                    isFullyChecked(childKey),
                );
                if (allChildrenFull) {
                    fullChecked.add(key);
                    return true;
                }
                fullChecked.delete(key);
                return false;
            };

            for (const root of treeNodes.value) {
                isFullyChecked(toStringKey(root.value));
            }

            for (const key of fullChecked) {
                const entry = idx.get(key);
                const parentFull =
                    entry?.parentKey !== null &&
                    entry?.parentKey !== undefined &&
                    fullChecked.has(entry.parentKey);
                if (!parentFull) {
                    resultKeys.add(key);
                }
            }
        } else {
            // strategy === 'all'
            const fullChecked = new Set<string>(checkedLeavesOrNodes);
            const markAncestors = (key: string): boolean => {
                const entry = idx.get(key);
                if (!entry || entry.childKeys.length === 0) {
                    return fullChecked.has(key);
                }
                const allFull = entry.childKeys.every((childKey) => markAncestors(childKey));
                if (allFull) {
                    fullChecked.add(key);
                } else {
                    fullChecked.delete(key);
                }
                return allFull;
            };
            for (const root of treeNodes.value) {
                markAncestors(toStringKey(root.value));
            }
            for (const key of fullChecked) {
                resultKeys.add(key);
            }
        }

        const preOrder = collectPreOrderKeys(treeNodes.value);
        const ordered: Array<string | number> = [];
        const emitted = new Set<string>();

        for (const key of preOrder) {
            if (resultKeys.has(key) && !emitted.has(key)) {
                emitted.add(key);
                ordered.push(valueByStrKey.get(key) ?? key);
            }
        }
        // Preserve any lazy / search-picked values not yet in the loaded static tree order.
        for (const key of resultKeys) {
            if (!emitted.has(key)) {
                emitted.add(key);
                ordered.push(valueByStrKey.get(key) ?? key);
            }
        }

        return ordered;
    }

    function commitValues(next: string | number | Array<string | number> | null): void {
        options.onUpdateValue?.(next);
    }

    function pinItem(item: ReadonlyTreeOptionItem): void {
        const key = toNodeKey(item.value);
        if (pinnedItems.value.some((existing) => toNodeKey(existing.value) === key)) {
            return;
        }
        pinnedItems.value = [...pinnedItems.value, cloneNode(item)];
    }

    function findCheckedAncestorKey(
        key: string,
        node?: ReadonlyTreeOptionItem,
    ): string | null {
        const idx = nodeIndex.value;
        let current = idx.get(key)?.parentKey ?? null;
        while (current !== null) {
            if (selectedKeySet.value.has(current)) {
                return current;
            }
            current = idx.get(current)?.parentKey ?? null;
        }
        // Fallback for lazy search hits whose ancestors are not yet in `nodeIndex`.
        if (node?.path && node.path.length > 0) {
            for (const segment of node.path) {
                const segKey = toStringKey(segment.value);
                if (selectedKeySet.value.has(segKey)) {
                    return segKey;
                }
            }
        }
        return null;
    }

    async function loadChildren(parent: string | number | null): Promise<TreeOptionItem[] | null> {
        const endpoint = toValue(options.endpoint) ?? null;
        if (!endpoint || !isVisible.value) {
            return null;
        }

        const depHash = dependencyHash.value;
        const cacheKey = buildChildrenCacheKey(parent, depHash);
        const cached = childrenCache.get(cacheKey);
        if (cached) {
            // Refresh LRU position.
            childrenCache.delete(cacheKey);
            childrenCache.set(cacheKey, cached);
            const cloned = cloneTree(cached);
            if (parent === null) {
                treeNodes.value = cloned;
                hasLoadedRoots.value = true;
            } else {
                const parentKey = toStringKey(parent);
                treeNodes.value = attachChildrenToNode(treeNodes.value, parent, cloned);
                if (!loadedParents.value.includes(parentKey)) {
                    loadedParents.value = [...loadedParents.value, parentKey];
                }
            }
            return cloned;
        }

        const parentKey = parent === null ? ROOT_PARENT_KEY : toStringKey(parent);
        activeChildrenAborts.get(parentKey)?.abort();
        const controller = new AbortController();
        activeChildrenAborts.set(parentKey, controller);

        if (!loadingNodeKeys.value.includes(parentKey)) {
            loadingNodeKeys.value = [...loadingNodeKeys.value, parentKey];
        }
        if (parent !== null) {
            const parentLabel = nodeIndex.value.get(parentKey)?.node.label ?? String(parent);
            announcement.value = `Loading children of ${parentLabel}`;
        }
        error.value = null;

        try {
            const contextToken = toValue(options.contextToken);
            const response = await formFetch<TreeOptionsResponse>(endpoint, {
                method: 'POST',
                contextToken,
                signal: controller.signal,
                body: {
                    contextToken,
                    mode: 'children',
                    parent,
                    dependencies: dependenciesPayload.value,
                },
            });

            if (disposed || activeChildrenAborts.get(parentKey) !== controller) {
                return null;
            }

            const data = Array.isArray(response.data) ? response.data : [];
            setChildrenCache(cacheKey, data);

            if (Array.isArray(response.selected) && response.selected.length > 0) {
                for (const item of response.selected) {
                    pinItem(item);
                }
            }

            if (parent === null) {
                treeNodes.value = cloneTree(data);
                hasLoadedRoots.value = true;
            } else {
                treeNodes.value = attachChildrenToNode(treeNodes.value, parent, data);
                if (!loadedParents.value.includes(parentKey)) {
                    loadedParents.value = [...loadedParents.value, parentKey];
                }
            }

            options.onLoaded?.({
                field: toValue(options.path),
                parent,
            });
            return data;
        } catch (err) {
            if (disposed || isAbortError(err)) {
                return null;
            }
            error.value = err instanceof Error ? err.message : 'Unable to load tree options.';
            announcement.value = error.value;
            return null;
        } finally {
            if (activeChildrenAborts.get(parentKey) === controller) {
                activeChildrenAborts.delete(parentKey);
                loadingNodeKeys.value = loadingNodeKeys.value.filter((k) => k !== parentKey);
            }
        }
    }

    async function loadRoots(): Promise<void> {
        if (!isLazy.value) {
            seedStaticTree();
            hasLoadedRoots.value = true;
            return;
        }
        await loadChildren(null);
    }

    function isExpanded(value: string | number): boolean {
        return expandedKeys.value.includes(toStringKey(value));
    }

    function isNodeLoading(value: string | number): boolean {
        return loadingNodeKeys.value.includes(toStringKey(value));
    }

    async function expand(value: string | number): Promise<void> {
        const key = toStringKey(value);
        if (!expandedKeys.value.includes(key)) {
            expandedKeys.value = [...expandedKeys.value, key];
        }
        if (isLazy.value && !loadedParents.value.includes(key)) {
            await loadChildren(value);
        }
    }

    function collapse(value: string | number): void {
        const key = toStringKey(value);
        expandedKeys.value = expandedKeys.value.filter((k) => k !== key);
    }

    async function toggleExpand(value: string | number): Promise<void> {
        if (isExpanded(value)) {
            collapse(value);
        } else {
            await expand(value);
        }
    }

    async function toggle(itemOrValue: ReadonlyTreeOptionItem | string | number): Promise<void> {
        const rawValue = typeof itemOrValue === 'object' ? itemOrValue.value : itemOrValue;
        const key = toStringKey(rawValue);
        const node: ReadonlyTreeOptionItem | undefined =
            typeof itemOrValue === 'object'
                ? itemOrValue
                : itemLookupByStringKey.value.get(key);

        if (node && !isNodeSelectable(node)) {
            return;
        }

        if (node) {
            pinItem(node);
        }

        if (!isMultiple.value) {
            if (selectedKeySet.value.has(key)) {
                commitValues(null);
            } else {
                commitValues(rawValue);
            }
            return;
        }

        if (!isCascade.value) {
            const next = selectedKeySet.value.has(key)
                ? selectedValues.value.filter((v) => toStringKey(v) !== key)
                : [...selectedValues.value, rawValue];
            commitValues(next);
            return;
        }

        // Cascade + Ancestors + lazy edge case: unchecking a node under a checked
        // ancestor whose siblings may not yet be loaded.
        const currentState = checkedState(rawValue);
        if (currentState === true && isLazy.value && storeStrategy.value === 'ancestors') {
            const ancestorKey = findCheckedAncestorKey(key, node);
            if (ancestorKey !== null && !loadedParents.value.includes(ancestorKey)) {
                const ancestorNode =
                    nodeIndex.value.get(ancestorKey)?.node ??
                    itemLookupByStringKey.value.get(ancestorKey) ??
                    node?.path?.find((seg) => toStringKey(seg.value) === ancestorKey);
                if (ancestorNode) {
                    await loadChildren(ancestorNode.value);
                }
            }
        }

        const idx = nodeIndex.value;
        const working = new Set<string>(effectiveCheckedKeySet.value);
        const subtreeKeys = [key, ...collectDescendantKeys(key, idx)];

        if (currentState === true) {
            for (const targetKey of subtreeKeys) {
                working.delete(targetKey);
            }
            // Clear any checked ancestor because at least one descendant is now unchecked.
            let parentKey = idx.get(key)?.parentKey ?? null;
            while (parentKey !== null) {
                working.delete(parentKey);
                parentKey = idx.get(parentKey)?.parentKey ?? null;
            }
        } else {
            for (const targetKey of subtreeKeys) {
                working.add(targetKey);
            }
        }

        commitValues(normalizeForStrategy(working));
    }

    function filterStaticTree(items: readonly TreeOptionItem[], term: string): TreeOptionItem[] {
        const lower = term.toLowerCase();
        const matches: TreeOptionItem[] = [];
        const walk = (nodes: readonly TreeOptionItem[], ancestors: TreePathSegment[]) => {
            for (const node of nodes) {
                const matchesSelf =
                    node.label.toLowerCase().includes(lower) ||
                    (node.description?.toLowerCase().includes(lower) ?? false);
                if (matchesSelf) {
                    matches.push({
                        ...node,
                        path: ancestors.length > 0 ? [...ancestors] : null,
                    });
                }
                if (node.children && node.children.length > 0) {
                    walk(node.children, [...ancestors, { value: node.value, label: node.label }]);
                }
            }
        };
        walk(items, []);
        return matches;
    }

    async function runSearch(term: string): Promise<void> {
        const trimmed = term.trim();
        if (trimmed.length === 0) {
            abortSearch();
            searchResults.value = [];
            searching.value = false;
            searchError.value = null;
            hasSearched.value = false;
            return;
        }
        if (trimmed.length < minChars.value) {
            return;
        }

        if (!isLazy.value) {
            const matches = filterStaticTree(treeNodes.value, trimmed);
            searchResults.value = matches;
            hasSearched.value = true;
            searchError.value = null;
            announcement.value =
                matches.length === 1 ? '1 result' : `${matches.length} results`;
            return;
        }

        const endpoint = toValue(options.endpoint) ?? null;
        if (!endpoint || !isVisible.value) {
            return;
        }

        abortSearch();
        const controller = new AbortController();
        activeSearchAbort = controller;
        const seq = ++searchSeq;
        searching.value = true;
        searchError.value = null;

        try {
            const contextToken = toValue(options.contextToken);
            const response = await formFetch<TreeOptionsResponse>(endpoint, {
                method: 'POST',
                contextToken,
                signal: controller.signal,
                body: {
                    contextToken,
                    mode: 'search',
                    search: trimmed,
                    page: 1,
                    dependencies: dependenciesPayload.value,
                },
            });

            if (disposed || seq !== searchSeq) {
                return;
            }

            const data = Array.isArray(response.data) ? response.data : [];
            searchResults.value = data;
            hasSearched.value = true;
            announcement.value = data.length === 1 ? '1 result' : `${data.length} results`;
        } catch (err) {
            if (disposed || seq !== searchSeq || isAbortError(err)) {
                return;
            }
            searchError.value =
                err instanceof Error ? err.message : 'Unable to search options.';
            announcement.value = searchError.value;
        } finally {
            if (!disposed && seq === searchSeq) {
                searching.value = false;
                if (activeSearchAbort === controller) {
                    activeSearchAbort = null;
                }
            }
        }
    }

    function setSearch(term: string): void {
        search.value = term;
        clearSearchTimer();
        if (term.trim().length === 0) {
            void runSearch('');
            return;
        }
        if (term.trim().length < minChars.value) {
            searchResults.value = [];
            hasSearched.value = false;
            return;
        }
        searchTimer = setTimeout(() => {
            searchTimer = null;
            void runSearch(term);
        }, Math.max(0, debounceMs.value));
    }

    async function retryNode(parent: string | number | null): Promise<void> {
        const cacheKey = buildChildrenCacheKey(parent, dependencyHash.value);
        childrenCache.delete(cacheKey);
        await loadChildren(parent);
    }

    async function retrySearch(): Promise<void> {
        await runSearch(search.value);
    }

    watch(
        () => toValue(options.staticOptions),
        () => {
            if (!isLazy.value) {
                seedStaticTree();
            }
        },
        { deep: true },
    );

    watch(
        () => toValue(options.hydratedSelected),
        () => {
            seedHydrated();
        },
    );

    watch(dependencyHash, (nextHash, prevHash) => {
        if (nextHash === prevHash) {
            return;
        }
        abortAllChildrenFetches();
        abortSearch();
        clearSearchTimer();
        childrenCache.clear();
        loadedParents.value = [];
        expandedKeys.value = [];
        searchResults.value = [];
        hasSearched.value = false;
        error.value = null;
        searchError.value = null;
        if (isLazy.value) {
            treeNodes.value = [];
            hasLoadedRoots.value = false;
            if (isVisible.value) {
                void loadRoots();
            }
        }
    });

    if (getCurrentScope()) {
        onScopeDispose(() => {
            disposed = true;
            abortAllChildrenFetches();
            abortSearch();
            clearSearchTimer();
        });
    }

    return {
        nodes: readonly(treeNodes),
        expandedKeys: readonly(expandedKeys),
        loadingNodes: readonly(loadingNodeKeys),
        search: readonly(search),
        searchResults: readonly(searchResults),
        searching: readonly(searching),
        error: readonly(error),
        searchError: readonly(searchError),
        announcement: readonly(announcement),
        hasLoadedRoots: readonly(hasLoadedRoots),
        hasSearched: readonly(hasSearched),
        selected: selectedValues,
        selectedItems: computed(() => getDisplayItems(selectedValues.value)),
        checkedState,
        isExpanded,
        isNodeLoading,
        isNodeSelectable,
        expand,
        collapse,
        toggleExpand,
        toggle,
        setSearch,
        retryNode,
        retrySearch,
        loadRoots,
        loadChildren,
        formatPath,
    };
}
