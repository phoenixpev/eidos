import {
    computed,
    effectScope,
    getCurrentScope,
    onScopeDispose,
    readonly,
    shallowRef,
    toValue,
    watch,
    type ComputedRef,
    type EffectScope,
    type MaybeRefOrGetter,
    type Ref,
} from 'vue';

export const DEFAULT_VIRTUAL_THRESHOLD = 50 as const;
export const DEFAULT_VIRTUAL_ESTIMATE_SIZE = 36 as const;
export const DEFAULT_VIRTUAL_OVERSCAN = 5 as const;

export interface VirtualItemSlice {
    key: string | number | bigint;
    index: number;
    start: number;
    end: number;
    size: number;
}

export interface VirtualizerLike {
    getVirtualItems: () => VirtualItemSlice[];
    getTotalSize: () => number;
    scrollToIndex: (
        index: number,
        options?: { align?: 'auto' | 'start' | 'center' | 'end'; behavior?: 'auto' | 'smooth' },
    ) => void;
    measure?: () => void;
}

export type UseVirtualizerFn = (
    options: ComputedRef<{
        count: number;
        getScrollElement: () => Element | null;
        estimateSize: (index: number) => number;
        overscan: number;
        enabled?: boolean;
    }>,
) => ComputedRef<VirtualizerLike> | Ref<VirtualizerLike>;

export interface UseVirtualOptionsParams {
    count: MaybeRefOrGetter<number>;
    scrollElement: MaybeRefOrGetter<HTMLElement | null>;
    enabled?: MaybeRefOrGetter<boolean>;
    threshold?: MaybeRefOrGetter<number>;
    estimateSize?: number | ((index: number) => number);
    overscan?: number;
    loader?: () => Promise<UseVirtualizerFn | null>;
}

export interface UseVirtualOptionsReturn {
    isVirtualized: ComputedRef<boolean>;
    isModuleAvailable: Readonly<Ref<boolean>>;
    virtualItems: ComputedRef<VirtualItemSlice[]>;
    totalSize: ComputedRef<number>;
    scrollToIndex: (index: number, align?: 'auto' | 'start' | 'center' | 'end') => void;
    measure: () => void;
}

let registeredVirtualizer: UseVirtualizerFn | null = null;
let cachedDefaultState: 'unknown' | 'unavailable' | 'loaded' = 'unknown';
let cachedDefaultVirtualizer: UseVirtualizerFn | null = null;
let inFlightDefaultLoad: Promise<UseVirtualizerFn | null> | null = null;

async function defaultOptionalVirtualLoader(): Promise<UseVirtualizerFn | null> {
    try {
        const pkg = ['@tanstack', 'vue-virtual'].join('/');
        const mod: unknown = await import(/* @vite-ignore */ pkg);
        if (
            typeof mod === 'object' &&
            mod !== null &&
            'useVirtualizer' in mod &&
            typeof mod.useVirtualizer === 'function'
        ) {
            return mod.useVirtualizer as UseVirtualizerFn;
        }
        return null;
    } catch {
        return null;
    }
}

async function loadDefaultVirtualizerCached(): Promise<UseVirtualizerFn | null> {
    if (cachedDefaultState === 'loaded') {
        return cachedDefaultVirtualizer;
    }
    if (cachedDefaultState === 'unavailable') {
        return null;
    }
    if (inFlightDefaultLoad) {
        return inFlightDefaultLoad;
    }

    inFlightDefaultLoad = defaultOptionalVirtualLoader()
        .then((fn) => {
            if (typeof fn === 'function') {
                cachedDefaultVirtualizer = fn;
                cachedDefaultState = 'loaded';
                return fn;
            }
            cachedDefaultVirtualizer = null;
            cachedDefaultState = 'unavailable';
            return null;
        })
        .catch(() => {
            cachedDefaultVirtualizer = null;
            cachedDefaultState = 'unavailable';
            return null;
        })
        .finally(() => {
            inFlightDefaultLoad = null;
        });

    return inFlightDefaultLoad;
}

export function registerVirtualizer(fn: UseVirtualizerFn | null): void {
    registeredVirtualizer = fn;
}

export function resetVirtualizerCacheForTests(): void {
    registeredVirtualizer = null;
    cachedDefaultState = 'unknown';
    cachedDefaultVirtualizer = null;
    inFlightDefaultLoad = null;
}

function getInitialAvailability(hasCustomLoader: boolean): boolean {
    if (registeredVirtualizer !== null) {
        return true;
    }
    if (!hasCustomLoader && cachedDefaultState === 'loaded') {
        return true;
    }
    return false;
}

/**
 * Optional `@tanstack/vue-virtual` adapter activating strictly above `threshold`
 * (default `50`: 50 stays standard DOM, 51+ virtualizes). Falls back silently to
 * standard rendering when the optional peer package is absent or its loader fails.
 */
export function useVirtualOptions(params: UseVirtualOptionsParams): UseVirtualOptionsReturn {
    const hasCustomLoader = typeof params.loader === 'function';
    const isModuleAvailableRef = shallowRef<boolean>(getInitialAvailability(hasCustomLoader));
    const virtualizerHolder = shallowRef<{
        ref: ComputedRef<VirtualizerLike> | Ref<VirtualizerLike>;
    } | null>(null);

    let virtualizerScope: EffectScope | null = null;
    let loadAttempted = false;
    let disposed = false;

    const itemCount = computed<number>(() => {
        const raw = toValue(params.count);
        return Number.isFinite(raw) ? Math.max(0, Math.floor(raw)) : 0;
    });

    const thresholdValue = computed<number>(() => {
        const raw = toValue(params.threshold ?? DEFAULT_VIRTUAL_THRESHOLD);
        return Number.isFinite(raw) ? Math.max(0, Math.floor(raw)) : DEFAULT_VIRTUAL_THRESHOLD;
    });

    const isEnabled = computed<boolean>(() => toValue(params.enabled ?? true) === true);

    const isOverThreshold = computed<boolean>(
        () => isEnabled.value && itemCount.value > thresholdValue.value,
    );

    const virtualizerOptions = computed(() => {
        const rawEstimate = params.estimateSize ?? DEFAULT_VIRTUAL_ESTIMATE_SIZE;
        const estimateSizeFn =
            typeof rawEstimate === 'function' ? rawEstimate : () => rawEstimate;

        return {
            count: itemCount.value,
            getScrollElement: () => toValue(params.scrollElement),
            estimateSize: estimateSizeFn,
            overscan: params.overscan ?? DEFAULT_VIRTUAL_OVERSCAN,
            enabled: isOverThreshold.value,
        };
    });

    function mountVirtualizer(fn: UseVirtualizerFn): void {
        if (disposed || virtualizerHolder.value !== null) {
            return;
        }
        const scope = effectScope(true);
        const instance = scope.run(() => fn(virtualizerOptions));
        if (!instance) {
            scope.stop();
            isModuleAvailableRef.value = false;
            return;
        }
        virtualizerScope = scope;
        virtualizerHolder.value = { ref: instance };
        isModuleAvailableRef.value = true;
    }

    function resolveSyncVirtualizer(): UseVirtualizerFn | null {
        if (registeredVirtualizer !== null) {
            return registeredVirtualizer;
        }
        if (!hasCustomLoader && cachedDefaultState === 'loaded') {
            return cachedDefaultVirtualizer;
        }
        return null;
    }

    async function ensureVirtualizerLoaded(): Promise<void> {
        if (disposed || virtualizerHolder.value !== null) {
            return;
        }

        const syncFn = resolveSyncVirtualizer();
        if (syncFn !== null) {
            mountVirtualizer(syncFn);
            return;
        }

        if (loadAttempted) {
            return;
        }
        if (!hasCustomLoader && cachedDefaultState === 'unavailable') {
            isModuleAvailableRef.value = false;
            return;
        }

        loadAttempted = true;
        let resolved: UseVirtualizerFn | null = null;
        try {
            resolved = params.loader
                ? await params.loader()
                : await loadDefaultVirtualizerCached();
        } catch {
            resolved = null;
        }

        if (disposed) {
            return;
        }

        if (typeof resolved === 'function') {
            mountVirtualizer(resolved);
        } else {
            isModuleAvailableRef.value = false;
        }
    }

    const stopWatch = watch(
        isOverThreshold,
        (over) => {
            if (over && virtualizerHolder.value === null) {
                const syncFn = resolveSyncVirtualizer();
                if (syncFn !== null) {
                    mountVirtualizer(syncFn);
                } else {
                    void ensureVirtualizerLoaded();
                }
            }
        },
        { immediate: true },
    );

    if (getCurrentScope()) {
        onScopeDispose(() => {
            disposed = true;
            stopWatch();
            virtualizerScope?.stop();
            virtualizerScope = null;
            virtualizerHolder.value = null;
        });
    }

    const isVirtualized = computed<boolean>(
        () => isOverThreshold.value && isModuleAvailableRef.value && virtualizerHolder.value !== null,
    );

    const virtualItems = computed<VirtualItemSlice[]>(() => {
        const holder = virtualizerHolder.value;
        if (!isVirtualized.value || !holder) {
            return [];
        }
        return holder.ref.value.getVirtualItems();
    });

    const totalSize = computed<number>(() => {
        const holder = virtualizerHolder.value;
        if (!isVirtualized.value || !holder) {
            return 0;
        }
        return holder.ref.value.getTotalSize();
    });

    function scrollToIndex(
        index: number,
        align: 'auto' | 'start' | 'center' | 'end' = 'auto',
    ): void {
        const holder = virtualizerHolder.value;
        if (!isVirtualized.value || !holder || itemCount.value === 0) {
            return;
        }
        const clamped = Math.min(Math.max(0, Math.floor(index)), itemCount.value - 1);
        holder.ref.value.scrollToIndex(clamped, { align });
    }

    function measure(): void {
        virtualizerHolder.value?.ref.value.measure?.();
    }

    return {
        isVirtualized,
        isModuleAvailable: readonly(isModuleAvailableRef),
        virtualItems,
        totalSize,
        scrollToIndex,
        measure,
    };
}
