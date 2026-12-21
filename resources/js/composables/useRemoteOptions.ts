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
    OptionItem,
    RemoteOptionsConfig,
    RemoteOptionsMeta,
    RemoteOptionsResponse,
    RepeaterRowScope,
} from '../types';

export interface UseRemoteOptionsOptions {
    path: MaybeRefOrGetter<string>;
    remote: MaybeRefOrGetter<RemoteOptionsConfig | null>;
    contextToken: MaybeRefOrGetter<string>;
    state: MaybeRefOrGetter<Record<string, unknown>>;
    rowScope?: MaybeRefOrGetter<RepeaterRowScope | null>;
    visible?: MaybeRefOrGetter<boolean>;
    fetchAllowed?: MaybeRefOrGetter<boolean>;
    currentValue?: MaybeRefOrGetter<unknown>;
    onClearValue?: () => void;
    onFilterValues?: (validValues: Array<string | number>) => void;
    onLoaded?: (payload: { path: string; count: number; page: number; hasMore: boolean }) => void;
}

function toValueArray(value: unknown): Array<string | number> {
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

function mergeUniqueOptions(primary: OptionItem[], secondary: OptionItem[]): OptionItem[] {
    const seen = new Set<string>();
    const merged: OptionItem[] = [];

    for (const item of primary) {
        const key = `${typeof item.value}:${String(item.value)}`;
        if (!seen.has(key)) {
            seen.add(key);
            merged.push(item);
        }
    }

    for (const item of secondary) {
        const key = `${typeof item.value}:${String(item.value)}`;
        if (!seen.has(key)) {
            seen.add(key);
            merged.push(item);
        }
    }

    return merged;
}

const MAX_CACHE_ENTRIES = 100;

export function useRemoteOptions(options: UseRemoteOptionsOptions) {
    const items = ref<OptionItem[]>([]);
    const selectedOptions = ref<OptionItem[]>([]);
    const search = shallowRef('');
    const page = shallowRef(1);
    const meta = shallowRef<RemoteOptionsMeta>({
        current_page: 1,
        per_page: 20,
        has_more: false,
        total: null,
    });
    const loading = shallowRef(false);
    const loadingMore = shallowRef(false);
    const error = shallowRef<string | null>(null);
    const hasLoaded = shallowRef(false);

    const cache = new Map<string, RemoteOptionsResponse>();
    let activeAbort: AbortController | null = null;
    let searchTimer: ReturnType<typeof setTimeout> | null = null;
    let requestSeq = 0;
    let staleOnReveal = false;
    let disposed = false;

    const isVisible = computed(() => toValue(options.visible) ?? true);
    const isFetchAllowed = computed(() => toValue(options.fetchAllowed) ?? true);
    const isWaiting = computed(() => Boolean(toValue(options.remote)) && !isFetchAllowed.value);
    const waitingPlaceholder = computed(() => toValue(options.remote)?.waitingPlaceholder ?? null);
    const hasMore = computed(() => meta.value.has_more);
    const total = computed(() => meta.value.total);

    const optionsWithPinned = computed<OptionItem[]>(() =>
        mergeUniqueOptions(selectedOptions.value, items.value),
    );

    function seedHydratedSelected(remote: RemoteOptionsConfig | null): void {
        if (!remote?.hydratedSelected?.length) {
            return;
        }
        selectedOptions.value = mergeUniqueOptions(selectedOptions.value, remote.hydratedSelected);
    }

    seedHydratedSelected(toValue(options.remote));

    function getDependenciesPayload(): Record<string, unknown> {
        const remote = toValue(options.remote);
        if (!remote || remote.dependsOn.length === 0) {
            return {};
        }
        const state = toValue(options.state);
        const scope = options.rowScope ? toValue(options.rowScope) : null;
        const deps: Record<string, unknown> = {};
        for (const dep of remote.dependsOn) {
            deps[dep] = getByPath(state, dep, scope);
        }
        return deps;
    }

    const dependencyKey = computed(() => {
        const remote = toValue(options.remote);
        if (!remote || remote.dependsOn.length === 0) {
            return '';
        }
        return JSON.stringify(getDependenciesPayload());
    });

    function buildCacheKey(
        endpoint: string,
        contextToken: string,
        term: string,
        targetPage: number,
        perPage: number,
        depKey: string,
    ): string {
        return JSON.stringify([endpoint, contextToken, term, targetPage, perPage, depKey]);
    }

    function setCacheEntry(key: string, value: RemoteOptionsResponse): void {
        if (cache.has(key)) {
            cache.delete(key);
        } else if (cache.size >= MAX_CACHE_ENTRIES) {
            const oldestKey = cache.keys().next().value;
            if (oldestKey !== undefined) {
                cache.delete(oldestKey);
            }
        }
        cache.set(key, value);
    }

    function abortInFlight(): void {
        if (activeAbort) {
            activeAbort.abort();
            activeAbort = null;
        }
    }

    function clearSearchTimer(): void {
        if (searchTimer !== null) {
            clearTimeout(searchTimer);
            searchTimer = null;
        }
    }

    function pinSelected(newSelected: OptionItem[]): void {
        selectedOptions.value = mergeUniqueOptions(newSelected, []);
    }

    /**
     * Prepends, deduplicates, and pins a newly created option without invalidating
     * the remote search cache (used by nested `createOptionForm` modals).
     */
    function injectOption(option: OptionItem): void {
        if (
            (typeof option.value !== 'string' && typeof option.value !== 'number') ||
            typeof option.label !== 'string'
        ) {
            return;
        }
        items.value = mergeUniqueOptions([option], items.value);
        selectedOptions.value = mergeUniqueOptions([option], selectedOptions.value);
    }

    function syncSelectedFromValues(rawValue: unknown): void {
        const wanted = toValueArray(rawValue);
        if (wanted.length === 0) {
            selectedOptions.value = [];
            return;
        }
        const lookup = new Map<string, OptionItem>();
        for (const item of mergeUniqueOptions(selectedOptions.value, items.value)) {
            lookup.set(`${typeof item.value}:${String(item.value)}`, item);
        }
        const next: OptionItem[] = [];
        for (const value of wanted) {
            const found = lookup.get(`${typeof value}:${String(value)}`);
            if (found) {
                next.push(found);
            }
        }
        selectedOptions.value = next;
    }

    async function fetchOptions(fetchOpts: {
        append?: boolean;
        targetPage?: number;
        skipCache?: boolean;
        reconcileKeepValid?: boolean;
    } = {}): Promise<void> {
        const remote = toValue(options.remote);
        if (!remote) {
            return;
        }

        if (!isVisible.value) {
            staleOnReveal = true;
            abortInFlight();
            return;
        }

        if (!isFetchAllowed.value) {
            abortInFlight();
            return;
        }

        const term = search.value;
        if (remote.minChars > 0 && term.length > 0 && term.length < remote.minChars) {
            return;
        }

        const append = fetchOpts.append ?? false;
        const targetPage = fetchOpts.targetPage ?? (append ? page.value + 1 : 1);
        const deps = getDependenciesPayload();
        const depKey = dependencyKey.value;
        const contextToken = toValue(options.contextToken);
        const cacheKey = buildCacheKey(
            remote.endpoint,
            contextToken,
            term,
            targetPage,
            remote.perPage,
            depKey,
        );

        if (!fetchOpts.skipCache) {
            const cached = cache.get(cacheKey);
            if (cached) {
                // Refresh LRU order and supersede any in-flight request
                cache.delete(cacheKey);
                cache.set(cacheKey, cached);
                abortInFlight();
                requestSeq += 1;
                loading.value = false;
                loadingMore.value = false;
                applyResponse(cached, append, targetPage, fetchOpts.reconcileKeepValid ?? false);
                return;
            }
        }

        abortInFlight();
        const controller = new AbortController();
        activeAbort = controller;
        const seq = ++requestSeq;

        if (append) {
            loadingMore.value = true;
        } else {
            loading.value = true;
        }
        error.value = null;

        try {
            const selectedValues = toValueArray(toValue(options.currentValue));
            const response = await formFetch<RemoteOptionsResponse>(remote.endpoint, {
                method: 'POST',
                contextToken,
                signal: controller.signal,
                body: {
                    contextToken,
                    search: term,
                    page: targetPage,
                    perPage: remote.perPage,
                    dependencies: deps,
                    selected: selectedValues,
                },
            });

            if (disposed || seq !== requestSeq) {
                return;
            }

            setCacheEntry(cacheKey, response);
            applyResponse(response, append, targetPage, fetchOpts.reconcileKeepValid ?? false);
        } catch (err) {
            if (disposed || seq !== requestSeq || isAbortError(err)) {
                return;
            }
            error.value = err instanceof Error ? err.message : 'Unable to load options.';
        } finally {
            if (!disposed && seq === requestSeq) {
                loading.value = false;
                loadingMore.value = false;
                if (activeAbort === controller) {
                    activeAbort = null;
                }
            }
        }
    }

    function applyResponse(
        response: RemoteOptionsResponse,
        append: boolean,
        targetPage: number,
        reconcileKeepValid: boolean,
    ): void {
        const nextData = Array.isArray(response.data) ? response.data : [];
        items.value = append ? mergeUniqueOptions(items.value, nextData) : nextData;
        page.value = response.meta?.current_page ?? targetPage;
        meta.value = response.meta ?? {
            current_page: targetPage,
            per_page: toValue(options.remote)?.perPage ?? 20,
            has_more: false,
            total: nextData.length,
        };
        hasLoaded.value = true;
        staleOnReveal = false;
        error.value = null;

        if (Array.isArray(response.selected) && response.selected.length > 0) {
            selectedOptions.value = mergeUniqueOptions(selectedOptions.value, response.selected);
        }

        if (reconcileKeepValid && options.onFilterValues && !meta.value.has_more) {
            const allowedKeys = new Set(
                nextData.map((item) => `${typeof item.value}:${String(item.value)}`),
            );
            if (Array.isArray(response.selected)) {
                for (const item of response.selected) {
                    allowedKeys.add(`${typeof item.value}:${String(item.value)}`);
                }
            }
            const currentValues = toValueArray(toValue(options.currentValue));
            const validValues = currentValues.filter((val) =>
                allowedKeys.has(`${typeof val}:${String(val)}`),
            );
            selectedOptions.value = selectedOptions.value.filter((item) =>
                allowedKeys.has(`${typeof item.value}:${String(item.value)}`),
            );
            if (validValues.length !== currentValues.length) {
                options.onFilterValues(validValues);
            }
        }

        options.onLoaded?.({
            path: toValue(options.path),
            count: nextData.length,
            page: page.value,
            hasMore: meta.value.has_more,
        });
    }

    function setSearch(term: string): void {
        search.value = term;
        page.value = 1;
        clearSearchTimer();

        const remote = toValue(options.remote);
        if (!remote) {
            return;
        }
        if (remote.minChars > 0 && term.length > 0 && term.length < remote.minChars) {
            return;
        }

        const delay = Math.max(0, remote.debounceMs);
        searchTimer = setTimeout(() => {
            searchTimer = null;
            void fetchOptions({ targetPage: 1 });
        }, delay);
    }

    async function loadMore(): Promise<void> {
        if (loading.value || loadingMore.value || !hasMore.value) {
            return;
        }
        await fetchOptions({ append: true, targetPage: page.value + 1 });
    }

    async function retry(): Promise<void> {
        await fetchOptions({ targetPage: 1, skipCache: true });
    }

    watch(
        () => toValue(options.remote),
        (nextRemote) => {
            seedHydratedSelected(nextRemote);
        },
    );

    watch(dependencyKey, (nextKey, prevKey) => {
        if (nextKey === prevKey) {
            return;
        }
        const remote = toValue(options.remote);
        if (!remote) {
            return;
        }

        abortInFlight();
        clearSearchTimer();
        search.value = '';
        page.value = 1;

        if (!isVisible.value) {
            staleOnReveal = true;
            if (remote.dependencyBehavior === 'clear_and_refetch') {
                selectedOptions.value = [];
                items.value = [];
                options.onClearValue?.();
            }
            return;
        }

        if (remote.dependencyBehavior === 'clear_and_refetch') {
            selectedOptions.value = [];
            items.value = [];
            options.onClearValue?.();
            if (isFetchAllowed.value) {
                void fetchOptions({ targetPage: 1, skipCache: true });
            }
            return;
        }

        if (remote.dependencyBehavior === 'keep_valid_only') {
            if (isFetchAllowed.value) {
                void fetchOptions({
                    targetPage: 1,
                    skipCache: true,
                    reconcileKeepValid: true,
                });
            }
            return;
        }

        // refetch_only
        if (isFetchAllowed.value) {
            void fetchOptions({ targetPage: 1, skipCache: true });
        }
    });

    watch(
        [isVisible, isFetchAllowed],
        ([visibleNow, fetchNow], [prevVisible, prevFetch]) => {
            if (!toValue(options.remote)) {
                return;
            }
            if (!visibleNow) {
                abortInFlight();
                return;
            }
            if (!fetchNow) {
                abortInFlight();
                return;
            }
            const becameVisible = visibleNow && !prevVisible;
            const becameAllowed = fetchNow && !prevFetch;
            if (becameVisible || becameAllowed) {
                if (!hasLoaded.value || staleOnReveal) {
                    void fetchOptions({ targetPage: 1 });
                }
            }
        },
    );

    if (getCurrentScope()) {
        onScopeDispose(() => {
            disposed = true;
            abortInFlight();
            clearSearchTimer();
        });
    }

    return {
        items: readonly(items),
        selectedOptions: readonly(selectedOptions),
        optionsWithPinned,
        search: readonly(search),
        page: readonly(page),
        hasMore,
        total,
        loading: readonly(loading),
        loadingMore: readonly(loadingMore),
        error: readonly(error),
        isWaiting,
        waitingPlaceholder,
        hasLoaded: readonly(hasLoaded),
        fetchOptions,
        setSearch,
        loadMore,
        retry,
        pinSelected,
        injectOption,
        syncSelectedFromValues,
    };
}
