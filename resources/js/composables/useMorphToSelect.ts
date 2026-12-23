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
import type { MorphToValue, MorphTypeOption } from '../types/fields-additional';
import type { RemoteOptionsResponse } from '../types/runtime';
import type { OptionItem, RemoteOptionsMeta } from '../types/schema';

export interface UseMorphToSelectOptions {
    path: MaybeRefOrGetter<string>;
    types: MaybeRefOrGetter<readonly MorphTypeOption[]>;
    endpoint: MaybeRefOrGetter<string>;
    contextToken: MaybeRefOrGetter<string>;
    visible?: MaybeRefOrGetter<boolean>;
    debounceMs?: MaybeRefOrGetter<number>;
    perPage?: MaybeRefOrGetter<number>;
    hydratedSelected?: MaybeRefOrGetter<OptionItem | null>;
    modelValue: MaybeRefOrGetter<MorphToValue | null | undefined>;
    onUpdateModelValue: (value: MorphToValue | null) => void;
    onTypeChanged?: (nextType: string | null) => void;
    onLoaded?: (payload: {
        path: string;
        type: string;
        count: number;
        page: number;
        hasMore: boolean;
    }) => void;
}

const MAX_CACHE_ENTRIES = 60;

export function useMorphToSelect(options: UseMorphToSelectOptions) {
    const typesList = computed(() => toValue(options.types));
    const isVisible = computed(() => toValue(options.visible) ?? true);
    const debounceMs = computed(() => toValue(options.debounceMs) ?? 250);
    const perPage = computed(() => toValue(options.perPage) ?? 20);

    const activeType = shallowRef<string | null>(null);
    const search = shallowRef('');
    const items = ref<OptionItem[]>([]);
    const selectedOption = shallowRef<OptionItem | null>(null);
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
    let disposed = false;

    const currentValue = computed<MorphToValue | null>(() => {
        const raw = toValue(options.modelValue);
        if (!raw || typeof raw !== 'object') {
            return null;
        }
        return typeof raw.type === 'string' &&
            raw.type.length > 0 &&
            (typeof raw.id === 'string' || typeof raw.id === 'number')
            ? raw
            : null;
    });

    const activeTypeConfig = computed<MorphTypeOption | null>(() => {
        if (!activeType.value) {
            return null;
        }
        return typesList.value.find((item) => item.key === activeType.value) ?? null;
    });

    const isUnavailableType = computed<boolean>(() => {
        const val = currentValue.value;
        if (!val) {
            return false;
        }
        return !typesList.value.some((item) => item.key === val.type);
    });

    const isSingleType = computed<boolean>(() => typesList.value.length === 1);
    const hasMore = computed<boolean>(() => meta.value.has_more);

    const optionsWithPinned = computed<OptionItem[]>(() => {
        const pinned = selectedOption.value;
        if (!pinned) {
            return items.value;
        }
        const pinnedKey = `${typeof pinned.value}:${String(pinned.value)}`;
        if (items.value.some((item) => `${typeof item.value}:${String(item.value)}` === pinnedKey)) {
            return items.value;
        }
        return [pinned, ...items.value];
    });

    function initFromProps(): void {
        const val = currentValue.value;
        if (val) {
            const visibleMatch = typesList.value.find((item) => item.key === val.type);
            if (visibleMatch) {
                activeType.value = visibleMatch.key;
                const hydrated = toValue(options.hydratedSelected);
                if (hydrated && String(hydrated.value) === String(val.id)) {
                    selectedOption.value = hydrated;
                }
            }
            return;
        }
        if (typesList.value.length === 1 && typesList.value[0]) {
            activeType.value = typesList.value[0].key;
        }
    }

    initFromProps();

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

    function buildCacheKey(typeKey: string, term: string, targetPage: number): string {
        return JSON.stringify([toValue(options.contextToken), typeKey, term, targetPage, perPage.value]);
    }

    function setCache(key: string, response: RemoteOptionsResponse): void {
        if (cache.has(key)) {
            cache.delete(key);
        } else if (cache.size >= MAX_CACHE_ENTRIES) {
            const oldest = cache.keys().next().value;
            if (oldest !== undefined) {
                cache.delete(oldest);
            }
        }
        cache.set(key, response);
    }

    function applyResponse(response: RemoteOptionsResponse, append: boolean, targetPage: number): void {
        const data = Array.isArray(response.data) ? response.data : [];
        if (append) {
            const seen = new Set(items.value.map((item) => `${typeof item.value}:${String(item.value)}`));
            const next = [...items.value];
            for (const entry of data) {
                const key = `${typeof entry.value}:${String(entry.value)}`;
                if (!seen.has(key)) {
                    seen.add(key);
                    next.push(entry);
                }
            }
            items.value = next;
        } else {
            items.value = data;
        }
        page.value = response.meta?.current_page ?? targetPage;
        meta.value = response.meta ?? {
            current_page: targetPage,
            per_page: perPage.value,
            has_more: false,
            total: data.length,
        };
        hasLoaded.value = true;
        error.value = null;

        if (activeType.value) {
            options.onLoaded?.({
                path: toValue(options.path),
                type: activeType.value,
                count: data.length,
                page: page.value,
                hasMore: meta.value.has_more,
            });
        }
    }

    async function fetchRecords(fetchOpts: {
        append?: boolean;
        targetPage?: number;
        skipCache?: boolean;
    } = {}): Promise<void> {
        const typeKey = activeType.value;
        const typeCfg = activeTypeConfig.value;
        const endpoint = toValue(options.endpoint);
        if (!typeKey || !typeCfg || !endpoint || !isVisible.value) {
            return;
        }

        const term = search.value;
        if (typeCfg.minChars > 0 && term.length > 0 && term.length < typeCfg.minChars) {
            return;
        }

        const append = fetchOpts.append ?? false;
        const targetPage = fetchOpts.targetPage ?? (append ? page.value + 1 : 1);
        const cacheKey = buildCacheKey(typeKey, term, targetPage);

        if (!fetchOpts.skipCache) {
            const cached = cache.get(cacheKey);
            if (cached) {
                cache.delete(cacheKey);
                cache.set(cacheKey, cached);
                abortInFlight();
                requestSeq += 1;
                loading.value = false;
                loadingMore.value = false;
                applyResponse(cached, append, targetPage);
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
            const contextToken = toValue(options.contextToken);
            const selectedIds =
                currentValue.value && currentValue.value.type === typeKey
                    ? [currentValue.value.id]
                    : [];
            const response = await formFetch<RemoteOptionsResponse>(endpoint, {
                method: 'POST',
                contextToken,
                signal: controller.signal,
                body: {
                    contextToken,
                    type: typeKey,
                    search: term,
                    page: targetPage,
                    perPage: perPage.value,
                    dependencies: {},
                    selected: selectedIds,
                },
            });

            if (disposed || seq !== requestSeq || activeType.value !== typeKey) {
                return;
            }

            setCache(cacheKey, response);
            applyResponse(response, append, targetPage);
        } catch (err) {
            if (disposed || seq !== requestSeq || isAbortError(err)) {
                return;
            }
            error.value = err instanceof Error ? err.message : 'Unable to load records.';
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

    /**
     * Switches the polymorphic target type: clears the record value, aborts any
     * in-flight request, resets local state, and triggers `onTypeChanged`.
     */
    function selectType(nextType: string | null): void {
        const normalized =
            nextType && typesList.value.some((item) => item.key === nextType)
                ? nextType
                : null;

        if (normalized === activeType.value) {
            if (normalized === null && currentValue.value !== null) {
                selectedOption.value = null;
                options.onUpdateModelValue(null);
                options.onTypeChanged?.(null);
            }
            return;
        }

        abortInFlight();
        clearSearchTimer();
        requestSeq += 1;

        activeType.value = normalized;
        search.value = '';
        items.value = [];
        selectedOption.value = null;
        page.value = 1;
        hasLoaded.value = false;
        loading.value = false;
        loadingMore.value = false;
        error.value = null;
        meta.value = {
            current_page: 1,
            per_page: perPage.value,
            has_more: false,
            total: null,
        };

        // Always clear previously selected record when changing type.
        if (currentValue.value !== null) {
            options.onUpdateModelValue(null);
        }

        options.onTypeChanged?.(normalized);

        if (normalized !== null) {
            const cfg = typesList.value.find((item) => item.key === normalized);
            if (cfg && cfg.minChars === 0 && isVisible.value) {
                void fetchRecords({ targetPage: 1 });
            }
        }
    }

    function selectRecord(id: string | number | null): void {
        if (id === null || id === '' || !activeType.value) {
            selectedOption.value = null;
            options.onUpdateModelValue(null);
            return;
        }
        const matched = optionsWithPinned.value.find((item) => String(item.value) === String(id));
        selectedOption.value = matched ?? { value: id, label: String(id) };
        options.onUpdateModelValue({
            type: activeType.value,
            id: matched ? matched.value : id,
        });
    }

    function setSearch(term: string): void {
        search.value = term;
        page.value = 1;
        clearSearchTimer();

        const cfg = activeTypeConfig.value;
        if (!cfg) {
            return;
        }
        if (cfg.minChars > 0 && term.length > 0 && term.length < cfg.minChars) {
            return;
        }

        searchTimer = setTimeout(() => {
            searchTimer = null;
            void fetchRecords({ targetPage: 1 });
        }, Math.max(0, debounceMs.value));
    }

    async function loadMore(): Promise<void> {
        if (loading.value || loadingMore.value || !hasMore.value) {
            return;
        }
        await fetchRecords({ append: true, targetPage: page.value + 1 });
    }

    async function retry(): Promise<void> {
        await fetchRecords({ targetPage: 1, skipCache: true });
    }

    watch(
        () => toValue(options.modelValue),
        (next) => {
            if (!next || typeof next !== 'object') {
                selectedOption.value = null;
                return;
            }
            if (typesList.value.some((item) => item.key === next.type)) {
                activeType.value = next.type;
                const matched = optionsWithPinned.value.find(
                    (item) => String(item.value) === String(next.id),
                );
                if (matched) {
                    selectedOption.value = matched;
                }
            }
        },
    );

    watch(
        () => toValue(options.hydratedSelected),
        (hydrated) => {
            const val = currentValue.value;
            if (hydrated && val && String(hydrated.value) === String(val.id)) {
                selectedOption.value = hydrated;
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
        types: typesList,
        activeType: readonly(activeType),
        activeTypeConfig,
        isSingleType,
        isUnavailableType,
        search: readonly(search),
        items: readonly(items),
        optionsWithPinned,
        selectedOption: readonly(selectedOption),
        loading: readonly(loading),
        loadingMore: readonly(loadingMore),
        error: readonly(error),
        hasLoaded: readonly(hasLoaded),
        hasMore,
        selectType,
        selectRecord,
        setSearch,
        fetchRecords,
        loadMore,
        retry,
    };
}
