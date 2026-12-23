import { router } from '@inertiajs/vue3';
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
import { sanitizeSameOriginUrl } from '../engine/urlSafety';
import type { InboxPageProps } from '../types/submissions';

export interface UseSubmissionInboxOptions {
    reloadUrl?: string;
    only?: string[];
}

export interface InboxFilterState {
    status: string[];
    q: string;
    from: string;
    to: string;
    sort: string;
    dir: 'asc' | 'desc';
    page: number;
    overdue: boolean;
    assigned: 'me' | '';
    filter: Record<string, { op: string; value: unknown }>;
}

export interface UseSubmissionInboxReturn {
    filters: Readonly<Ref<InboxFilterState>>;
    loading: Readonly<Ref<boolean>>;
    error: Readonly<Ref<string | null>>;
    resultCount: ComputedRef<number>;
    announcement: Readonly<Ref<string>>;
    setStatuses: (statuses: string[]) => void;
    setSearch: (query: string) => void;
    setDateRange: (from: string, to: string) => void;
    setFilter: (path: string, spec: { op: string; value: unknown } | null) => void;
    setSort: (sort: string, dir?: 'asc' | 'desc') => void;
    setPage: (page: number) => void;
    setOverdue: (overdue: boolean) => void;
    setAssigned: (assigned: 'me' | '') => void;
    resetFilters: () => void;
    refresh: () => void;
}

function parseInitialFilters(raw: Record<string, unknown> | undefined): InboxFilterState {
    const source = raw ?? {};
    const status = Array.isArray(source.status)
        ? source.status.filter((entry): entry is string => typeof entry === 'string' && entry.length > 0)
        : typeof source.status === 'string' && source.status.length > 0
          ? [source.status]
          : [];
    const dir = source.dir === 'asc' ? 'asc' : 'desc';
    const rawPage = typeof source.page === 'number' ? source.page : Number(source.page ?? 1);
    const page = Number.isFinite(rawPage) && rawPage >= 1 ? Math.floor(rawPage) : 1;
    const rawFilter =
        source.filter && typeof source.filter === 'object' && !Array.isArray(source.filter)
            ? (source.filter as Record<string, unknown>)
            : {};
    const filter: Record<string, { op: string; value: unknown }> = {};
    for (const [key, entry] of Object.entries(rawFilter)) {
        if (entry && typeof entry === 'object' && !Array.isArray(entry)) {
            const spec = entry as Record<string, unknown>;
            if (typeof spec.op === 'string' && spec.op.length > 0) {
                filter[key] = { op: spec.op, value: spec.value };
            }
        }
    }

    return {
        status,
        q: typeof source.q === 'string' ? source.q : '',
        from: typeof source.from === 'string' ? source.from : '',
        to: typeof source.to === 'string' ? source.to : '',
        sort: typeof source.sort === 'string' && source.sort.length > 0 ? source.sort : 'submitted_at',
        dir,
        page,
        overdue: source.overdue === true || source.overdue === '1' || source.overdue === 'true',
        assigned: source.assigned === 'me' ? 'me' : '',
        filter,
    };
}

function serializeQuery(state: InboxFilterState): Record<string, string | number | string[]> {
    const query: Record<string, string | number | string[]> = {};
    if (state.status.length > 0) {
        query.status = state.status;
    }
    if (state.q.trim().length > 0) {
        query.q = state.q.trim();
    }
    if (state.from.trim().length > 0) {
        query.from = state.from.trim();
    }
    if (state.to.trim().length > 0) {
        query.to = state.to.trim();
    }
    if (state.sort.length > 0 && state.sort !== 'submitted_at') {
        query.sort = state.sort;
    }
    if (state.dir === 'asc') {
        query.dir = 'asc';
    }
    if (state.page > 1) {
        query.page = state.page;
    }
    if (state.overdue) {
        query.overdue = '1';
    }
    if (state.assigned === 'me') {
        query.assigned = 'me';
    }
    for (const [path, spec] of Object.entries(state.filter)) {
        query[`filter[${path}][op]`] = spec.op;
        if (spec.value !== null && spec.value !== undefined) {
            query[`filter[${path}][value]`] =
                typeof spec.value === 'object' ? JSON.stringify(spec.value) : String(spec.value);
        }
    }
    return query;
}

function formatResultAnnouncement(total: number): string {
    if (total === 0) {
        return 'No submissions found';
    }
    if (total === 1) {
        return '1 submission';
    }
    return `${total} submissions`;
}

export function useSubmissionInbox(
    propsSource: MaybeRefOrGetter<InboxPageProps>,
    options: UseSubmissionInboxOptions = {},
): UseSubmissionInboxReturn {
    const filters = shallowRef<InboxFilterState>(parseInitialFilters(toValue(propsSource).filters));
    const loading = shallowRef(false);
    const error = shallowRef<string | null>(null);
    const announcement = shallowRef('');
    const onlyProps = options.only ?? ['inbox'];
    let disposed = false;

    const resultCount = computed<number>(() => toValue(propsSource).submissions.meta.total);

    watch(
        () => toValue(propsSource).filters,
        (next) => {
            filters.value = parseInitialFilters(next);
        },
        { deep: true },
    );

    watch(resultCount, (total, prev) => {
        if (total !== prev) {
            announcement.value = formatResultAnnouncement(total);
        }
    });

    function resolveTargetUrl(): string {
        if (options.reloadUrl) {
            const safe = sanitizeSameOriginUrl(options.reloadUrl);
            if (safe) {
                return safe;
            }
        }
        if (typeof window !== 'undefined' && window.location) {
            const safe = sanitizeSameOriginUrl(window.location.pathname);
            if (safe) {
                return safe;
            }
        }
        const formKey = toValue(propsSource).form.key;
        return `/form-builder/admin/inbox/${encodeURIComponent(formKey)}`;
    }

    function navigate(nextState: InboxFilterState): void {
        filters.value = nextState;
        error.value = null;
        loading.value = true;

        const targetUrl = resolveTargetUrl();
        router.get(targetUrl, serializeQuery(nextState), {
            only: onlyProps,
            preserveState: true,
            preserveScroll: true,
            replace: true,
            onSuccess: () => {
                if (!disposed) {
                    announcement.value = formatResultAnnouncement(resultCount.value);
                }
            },
            onError: (errors) => {
                if (!disposed) {
                    const first = Object.values(errors)[0];
                    error.value =
                        typeof first === 'string' && first.length > 0
                            ? first
                            : 'Unable to load submissions.';
                }
            },
            onFinish: () => {
                if (!disposed) {
                    loading.value = false;
                }
            },
        });
    }

    function setStatuses(statuses: string[]): void {
        navigate({ ...filters.value, status: [...statuses], page: 1 });
    }

    function setSearch(query: string): void {
        navigate({ ...filters.value, q: query, page: 1 });
    }

    function setDateRange(from: string, to: string): void {
        navigate({ ...filters.value, from, to, page: 1 });
    }

    function setFilter(path: string, spec: { op: string; value: unknown } | null): void {
        const nextFilter = { ...filters.value.filter };
        if (spec === null) {
            delete nextFilter[path];
        } else {
            nextFilter[path] = spec;
        }
        navigate({ ...filters.value, filter: nextFilter, page: 1 });
    }

    function setSort(sort: string, dir?: 'asc' | 'desc'): void {
        const nextDir: 'asc' | 'desc' =
            dir ??
            (filters.value.sort === sort
                ? filters.value.dir === 'asc'
                    ? 'desc'
                    : 'asc'
                : 'asc');
        navigate({ ...filters.value, sort, dir: nextDir, page: 1 });
    }

    function setPage(page: number): void {
        const safePage = Number.isFinite(page) && page >= 1 ? Math.floor(page) : 1;
        navigate({ ...filters.value, page: safePage });
    }

    function setOverdue(overdue: boolean): void {
        navigate({ ...filters.value, overdue, page: 1 });
    }

    function setAssigned(assigned: 'me' | ''): void {
        navigate({ ...filters.value, assigned, page: 1 });
    }

    function resetFilters(): void {
        navigate({
            status: [],
            q: '',
            from: '',
            to: '',
            sort: 'submitted_at',
            dir: 'desc',
            page: 1,
            overdue: false,
            assigned: '',
            filter: {},
        });
    }

    function refresh(): void {
        navigate({ ...filters.value });
    }

    if (getCurrentScope()) {
        onScopeDispose(() => {
            disposed = true;
        });
    }

    return {
        filters,
        loading,
        error,
        resultCount,
        announcement,
        setStatuses,
        setSearch,
        setDateRange,
        setFilter,
        setSort,
        setPage,
        setOverdue,
        setAssigned,
        resetFilters,
        refresh,
    };
}
