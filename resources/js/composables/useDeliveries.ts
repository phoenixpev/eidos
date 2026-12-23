import {
    computed,
    getCurrentScope,
    onScopeDispose,
    shallowRef,
    toValue,
    watch,
    type ComputedRef,
    type MaybeRefOrGetter,
    type Ref,
} from 'vue';
import { FormHttpError, formFetch, isAbortError } from '../engine/http';
import { sanitizeSameOriginUrl } from '../engine/urlSafety';
import type { DeliveryDetail, DeliveryStatus, DeliverySummary } from '../types/integrations';

export interface DeliveryFilterState {
    endpoint_key?: string;
    endpoint_id?: string;
    driver?: string;
    form_key?: string;
    submission_reference?: string;
    event?: string;
    status?: DeliveryStatus | '';
    from?: string;
    to?: string;
    cursor?: string | null;
    page?: number;
    per_page?: number;
}

export interface DeliveryPaginationMeta {
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    next_cursor?: string | null;
    prev_cursor?: string | null;
}

export interface UseDeliveriesOptions {
    endpoint?: string;
    pollIntervalMs?: number;
    immediate?: boolean;
    fetchImpl?: typeof fetch;
}

export interface UseDeliveriesReturn {
    items: Readonly<Ref<DeliverySummary[]>>;
    meta: Readonly<Ref<DeliveryPaginationMeta>>;
    loading: Readonly<Ref<boolean>>;
    polling: ComputedRef<boolean>;
    error: Readonly<Ref<string | null>>;
    announcement: Readonly<Ref<string>>;
    hasActiveDeliveries: ComputedRef<boolean>;
    refresh: () => Promise<void>;
    loadDetail: (id: string, opts?: { unmasked?: boolean; reason?: string }) => Promise<DeliveryDetail | null>;
    replay: (id: string, mode?: 'original' | 'latest') => Promise<boolean>;
    cancel: (id: string) => Promise<boolean>;
    dispose: () => void;
}

const DEFAULT_ENDPOINT = '/form-builder/admin/integrations/deliveries';
const DEFAULT_POLL_INTERVAL_MS = 10_000;
const ACTIVE_STATUSES = new Set<DeliveryStatus>(['pending', 'in_flight', 'retrying']);

function buildQueryString(filters: DeliveryFilterState): string {
    const params = new URLSearchParams();
    for (const [key, value] of Object.entries(filters)) {
        if (value !== undefined && value !== null && String(value).trim().length > 0) {
            params.set(key, String(value).trim());
        }
    }
    const qs = params.toString();
    return qs.length > 0 ? `?${qs}` : '';
}

export function useDeliveries(
    filtersSource: MaybeRefOrGetter<DeliveryFilterState> = {},
    options: UseDeliveriesOptions = {},
): UseDeliveriesReturn {
    const endpoint = (options.endpoint ?? DEFAULT_ENDPOINT).replace(/\/+$/, '');
    const pollIntervalMs = options.pollIntervalMs ?? DEFAULT_POLL_INTERVAL_MS;

    const items = shallowRef<DeliverySummary[]>([]);
    const meta = shallowRef<DeliveryPaginationMeta>({
        current_page: 1,
        last_page: 1,
        per_page: 25,
        total: 0,
    });
    const loading = shallowRef(false);
    const error = shallowRef<string | null>(null);
    const announcement = shallowRef('');
    const pollingActive = shallowRef(false);

    let pollTimer: ReturnType<typeof setTimeout> | null = null;
    let activeAbort: AbortController | null = null;
    let detailAbort: AbortController | null = null;
    let disposed = false;

    const hasActiveDeliveries = computed<boolean>(() =>
        items.value.some((row) => ACTIVE_STATUSES.has(row.status)),
    );

    const polling = computed<boolean>(() => pollingActive.value && hasActiveDeliveries.value);

    function clearTimer(): void {
        if (pollTimer !== null) {
            clearTimeout(pollTimer);
            pollTimer = null;
        }
    }

    function stopPolling(): void {
        clearTimer();
        pollingActive.value = false;
    }

    function schedulePoll(): void {
        clearTimer();
        if (disposed || !hasActiveDeliveries.value) {
            pollingActive.value = false;
            return;
        }
        if (typeof document !== 'undefined' && document.hidden) {
            pollingActive.value = false;
            return;
        }
        pollingActive.value = true;
        pollTimer = setTimeout(() => {
            pollTimer = null;
            void fetchList(true);
        }, pollIntervalMs);
    }

    function handleVisibilityChange(): void {
        if (disposed || typeof document === 'undefined') {
            return;
        }
        if (document.hidden) {
            stopPolling();
            return;
        }
        if (hasActiveDeliveries.value) {
            schedulePoll();
        }
    }

    if (typeof document !== 'undefined') {
        document.addEventListener('visibilitychange', handleVisibilityChange);
    }

    async function fetchList(isPoll: boolean = false): Promise<void> {
        if (disposed) {
            return;
        }
        const filters = toValue(filtersSource);
        const safeUrl = sanitizeSameOriginUrl(`${endpoint}${buildQueryString(filters)}`);
        if (!safeUrl) {
            error.value = 'Invalid deliveries endpoint URL.';
            return;
        }

        if (activeAbort) {
            activeAbort.abort();
        }
        const controller = new AbortController();
        activeAbort = controller;

        if (!isPoll) {
            loading.value = true;
            error.value = null;
        }

        const prevStatusById = new Map(items.value.map((row) => [row.id, row.status]));

        try {
            const response = await formFetch<{
                data?: DeliverySummary[];
                meta?: DeliveryPaginationMeta;
            }>(safeUrl, {
                method: 'GET',
                signal: controller.signal,
                fetchImpl: options.fetchImpl,
            });
            if (disposed || controller.signal.aborted) {
                return;
            }
            const nextRows = Array.isArray(response?.data) ? response.data : [];
            items.value = nextRows;
            if (response?.meta) {
                meta.value = response.meta;
            }
            if (isPoll) {
                let changedCount = 0;
                for (const row of nextRows) {
                    const prev = prevStatusById.get(row.id);
                    if (prev !== undefined && prev !== row.status) {
                        changedCount += 1;
                    }
                }
                if (changedCount > 0) {
                    announcement.value =
                        changedCount === 1
                            ? '1 delivery updated'
                            : `${changedCount} deliveries updated`;
                }
            }
            schedulePoll();
        } catch (cause) {
            if (disposed || isAbortError(cause)) {
                return;
            }
            error.value =
                cause instanceof FormHttpError
                    ? cause.message
                    : 'Unable to load webhook deliveries.';
            stopPolling();
        } finally {
            if (activeAbort === controller) {
                activeAbort = null;
                if (!disposed && !isPoll) {
                    loading.value = false;
                }
            }
        }
    }

    async function loadDetail(
        id: string,
        opts: { unmasked?: boolean; reason?: string } = {},
    ): Promise<DeliveryDetail | null> {
        if (disposed) {
            return null;
        }
        const params = new URLSearchParams();
        if (opts.unmasked) {
            params.set('unmasked', '1');
        }
        if (opts.reason) {
            params.set('reason', opts.reason);
        }
        const suffix = params.toString() ? `?${params.toString()}` : '';
        const safeUrl = sanitizeSameOriginUrl(`${endpoint}/${encodeURIComponent(id)}${suffix}`);
        if (!safeUrl) {
            return null;
        }
        if (detailAbort) {
            detailAbort.abort();
        }
        const controller = new AbortController();
        detailAbort = controller;
        try {
            const response = await formFetch<{ data?: DeliveryDetail } | DeliveryDetail>(safeUrl, {
                method: 'GET',
                signal: controller.signal,
                fetchImpl: options.fetchImpl,
            });
            if (disposed || controller.signal.aborted) {
                return null;
            }
            if (response && 'data' in response && response.data) {
                return response.data;
            }
            return response as DeliveryDetail;
        } catch (cause) {
            if (disposed || isAbortError(cause)) {
                return null;
            }
            error.value =
                cause instanceof FormHttpError
                    ? cause.message
                    : 'Unable to load delivery details.';
            return null;
        } finally {
            if (detailAbort === controller) {
                detailAbort = null;
            }
        }
    }

    async function replay(id: string, mode: 'original' | 'latest' = 'original'): Promise<boolean> {
        const safeUrl = sanitizeSameOriginUrl(`${endpoint}/${encodeURIComponent(id)}/replay`);
        if (!safeUrl || disposed) {
            return false;
        }
        try {
            await formFetch(safeUrl, {
                method: 'POST',
                body: { mode },
                fetchImpl: options.fetchImpl,
            });
            if (disposed) {
                return false;
            }
            announcement.value = 'Delivery queued for replay.';
            await fetchList(false);
            return true;
        } catch (cause) {
            if (!disposed) {
                error.value =
                    cause instanceof FormHttpError
                        ? cause.message
                        : 'Unable to replay delivery.';
            }
            return false;
        }
    }

    async function cancel(id: string): Promise<boolean> {
        const safeUrl = sanitizeSameOriginUrl(`${endpoint}/${encodeURIComponent(id)}/cancel`);
        if (!safeUrl || disposed) {
            return false;
        }
        try {
            await formFetch(safeUrl, {
                method: 'POST',
                fetchImpl: options.fetchImpl,
            });
            if (disposed) {
                return false;
            }
            announcement.value = 'Delivery cancelled.';
            await fetchList(false);
            return true;
        } catch (cause) {
            if (!disposed) {
                error.value =
                    cause instanceof FormHttpError
                        ? cause.message
                        : 'Unable to cancel delivery.';
            }
            return false;
        }
    }

    function dispose(): void {
        disposed = true;
        stopPolling();
        if (activeAbort) {
            activeAbort.abort();
            activeAbort = null;
        }
        if (detailAbort) {
            detailAbort.abort();
            detailAbort = null;
        }
        if (typeof document !== 'undefined') {
            document.removeEventListener('visibilitychange', handleVisibilityChange);
        }
    }

    watch(
        () => toValue(filtersSource),
        () => {
            if (options.immediate !== false) {
                void fetchList(false);
            }
        },
        { deep: true, immediate: options.immediate !== false },
    );

    if (getCurrentScope()) {
        onScopeDispose(dispose);
    }

    return {
        items,
        meta,
        loading,
        polling,
        error,
        announcement,
        hasActiveDeliveries,
        refresh: () => fetchList(false),
        loadDetail,
        replay,
        cancel,
        dispose,
    };
}
