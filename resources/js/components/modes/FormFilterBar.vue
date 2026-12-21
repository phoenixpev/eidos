<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import {
    computed,
    nextTick,
    onMounted,
    onScopeDispose,
    shallowRef,
    useSlots,
    useTemplateRef,
    watch,
} from 'vue';
import { provideFormRuntime, useOptionalFormRuntime } from '../../composables/context';
import { useFormBuilder } from '../../composables/useFormBuilder';
import { getClearedValue } from '../../engine/clearHidden';
import { cn } from '../../engine/cn';
import { isEmptyValue, valuesEqual } from '../../engine/evaluateCondition';
import {
    cloneValue,
    getByPath,
    isPlainObject,
    isSafeKey,
    setByPathMutable,
} from '../../engine/path';
import {
    ACTION_VARIANT_CLASSES,
    resolveGapClass,
    resolveGridColsClass,
} from '../../engine/theme';
import { sanitizeSameOriginUrl } from '../../engine/urlSafety';
import { DATA_SLOT, MULTI_VALUE_COMPONENTS } from '../../registry/constants';
import type { ActiveFilterChip, FieldSchema, FormSchema } from '../../types';
import FormNode from '../core/FormNode.vue';
import ActiveFilterChips, {
    collectVisibleFilterFields,
    deriveFilterChips,
    isDateRangeValue,
} from './ActiveFilterChips.vue';

type QueryLeaf = string | number | boolean | null;
type QueryValue = QueryLeaf | QueryLeaf[] | Record<string, QueryLeaf>;
type QueryPayload = Record<string, QueryValue>;

const FORBIDDEN_QUERY_KEYS = new Set<string>([
    'contextToken',
    '_token',
    '_method',
    '_action',
    'acknowledged_warnings',
]);

const BOOLEAN_FIELD_COMPONENTS = new Set<string>(['checkbox', 'toggle']);

const props = withDefaults(
    defineProps<{
        schema?: FormSchema;
        debounceMs?: number;
        syncQuery?: boolean;
        only?: string[];
        preserveScroll?: boolean;
        autoSubmit?: boolean;
        showChips?: boolean;
        showClearAll?: boolean;
        queryPrefix?: string;
        baseUrl?: string;
        ariaLabel?: string;
    }>(),
    {
        schema: undefined,
        debounceMs: undefined,
        syncQuery: undefined,
        only: undefined,
        preserveScroll: undefined,
        autoSubmit: undefined,
        showChips: true,
        showClearAll: true,
        queryPrefix: '',
        baseUrl: undefined,
        ariaLabel: undefined,
    },
);

const emit = defineEmits<{
    apply: [filters: Record<string, unknown>];
    clear: [];
    'remove-chip': [payload: { path: string; value?: unknown }];
}>();

const existingRuntime = useOptionalFormRuntime();
const initialStandaloneSchema = props.schema;
const ownedRuntime =
    !existingRuntime && initialStandaloneSchema
        ? useFormBuilder(() => props.schema ?? initialStandaloneSchema, { submitMode: 'inertia' })
        : null;

if (ownedRuntime) {
    provideFormRuntime(ownedRuntime);
}

const runtime = existingRuntime ?? ownedRuntime;
const slots = useSlots();
const searchEl = useTemplateRef<HTMLElement>('searchEl');
const statusAnnouncement = shallowRef<string>('');
const rendersClearButtonInActions = computed<boolean>(
    () => props.showClearAll && !slots.actions,
);

const activeSchema = computed<FormSchema | null>(() => runtime?.schema.value ?? props.schema ?? null);

const effectiveDebounceMs = computed<number>(() => {
    const raw = props.debounceMs ?? activeSchema.value?.ui.filter?.debounceMs ?? 300;
    return Number.isFinite(raw) ? Math.max(0, raw) : 300;
});

const effectiveSyncQuery = computed<boolean>(
    () => props.syncQuery ?? activeSchema.value?.ui.filter?.syncQuery ?? true,
);

const effectiveOnly = computed<string[]>(
    () => props.only ?? activeSchema.value?.ui.filter?.only ?? [],
);

const effectivePreserveScroll = computed<boolean>(
    () => props.preserveScroll ?? activeSchema.value?.ui.filter?.preserveScroll ?? true,
);

const effectiveAutoSubmit = computed<boolean>(
    () => props.autoSubmit ?? activeSchema.value?.ui.filter?.autoSubmit ?? true,
);

const visibleFields = computed<FieldSchema[]>(() => {
    if (!runtime) {
        return [];
    }
    return collectVisibleFilterFields(
        runtime.schema.value.schema,
        runtime.values,
        runtime.computedVariables.value,
    );
});

const activeChips = computed<ActiveFilterChip[]>(() => {
    if (!runtime) {
        return [];
    }
    return deriveFilterChips(
        runtime.schema.value.schema,
        runtime.values,
        runtime.computedVariables.value,
    );
});

const gridClasses = computed<string>(() =>
    cn(
        'grid',
        resolveGridColsClass(activeSchema.value?.ui.columns),
        resolveGapClass(activeSchema.value?.ui.gap),
    ),
);

function isSafePath(path: string): boolean {
    if (!path) {
        return false;
    }
    const segments = path.split('.');
    return segments.every((segment) => isSafeKey(segment));
}

function isMultiValueField(field: FieldSchema): boolean {
    return MULTI_VALUE_COMPONENTS.has(field.component) || field.props.multiple === true;
}

function isDateRangeField(field: FieldSchema): boolean {
    return field.component === 'date-range' || field.component === 'date_range';
}

function parseQueryKeyPath(rawKey: string): { path: string; arrayItem: boolean; rangePart: 'start' | 'end' | null } | null {
    let key = rawKey;
    if (props.queryPrefix) {
        if (!key.startsWith(props.queryPrefix)) {
            return null;
        }
        key = key.slice(props.queryPrefix.length);
    }

    if (!key) {
        return null;
    }

    let arrayItem = false;
    if (key.endsWith('[]')) {
        arrayItem = true;
        key = key.slice(0, -2);
    }

    const segments: string[] = [];
    const bracketParts = key.replace(/\[([^\]]*)\]/g, '.$1').split('.');
    for (const part of bracketParts) {
        if (part.length === 0) {
            continue;
        }
        if (!isSafeKey(part)) {
            return null;
        }
        segments.push(part);
    }

    if (segments.length === 0) {
        return null;
    }

    const last = segments[segments.length - 1];
    let rangePart: 'start' | 'end' | null = null;
    if (segments.length >= 2 && (last === 'start' || last === 'end')) {
        rangePart = last;
    }

    if (segments.length >= 2 && /^\d+$/.test(last ?? '')) {
        arrayItem = true;
        segments.pop();
    }

    const path = segments.join('.');
    if (FORBIDDEN_QUERY_KEYS.has(path) || FORBIDDEN_QUERY_KEYS.has(segments[0] ?? '')) {
        return null;
    }

    return { path, arrayItem, rangePart };
}

function parseBooleanToken(raw: string): boolean | null {
    const normalized = raw.trim().toLowerCase();
    if (normalized === '1' || normalized === 'true' || normalized === 'on' || normalized === 'yes') {
        return true;
    }
    if (normalized === '0' || normalized === 'false' || normalized === 'off' || normalized === 'no') {
        return false;
    }
    return null;
}

function buildCleanFilters(): Record<string, unknown> {
    if (!runtime) {
        return {};
    }

    const clean: Record<string, unknown> = {};

    for (const field of visibleFields.value) {
        if (!isSafePath(field.path) || FORBIDDEN_QUERY_KEYS.has(field.path)) {
            continue;
        }
        const topSegment = field.path.split('.')[0] ?? '';
        if (FORBIDDEN_QUERY_KEYS.has(topSegment)) {
            continue;
        }

        const raw = getByPath(runtime.values, field.path);
        if (isEmptyValue(raw)) {
            continue;
        }

        if (typeof raw === 'boolean') {
            if (!raw && (BOOLEAN_FIELD_COMPONENTS.has(field.component) || field.options.length === 0)) {
                continue;
            }
            setByPathMutable(clean, field.path, raw);
            continue;
        }

        if (Array.isArray(raw)) {
            const items = raw.filter(
                (entry): entry is string | number | boolean =>
                    !isEmptyValue(entry) && typeof entry !== 'object',
            );
            if (items.length > 0) {
                setByPathMutable(clean, field.path, items);
            }
            continue;
        }

        if (isDateRangeValue(raw)) {
            const start = raw.start.trim();
            const end = raw.end.trim();
            if (start || end) {
                setByPathMutable(clean, field.path, { start, end });
            }
            continue;
        }

        if (typeof raw === 'object') {
            continue;
        }

        setByPathMutable(clean, field.path, cloneValue(raw));
    }

    return clean;
}

function toQueryPayload(filters: Record<string, unknown>): QueryPayload {
    const out: QueryPayload = {};

    const toQueryValue = (val: unknown): QueryValue | undefined => {
        if (val === null || val === undefined) {
            return undefined;
        }
        if (typeof val === 'string' || typeof val === 'number' || typeof val === 'boolean') {
            return val;
        }
        if (Array.isArray(val)) {
            const leaves: QueryLeaf[] = val.filter(
                (item): item is string | number | boolean =>
                    typeof item === 'string' ||
                    typeof item === 'number' ||
                    typeof item === 'boolean',
            );
            return leaves.length > 0 ? leaves : undefined;
        }
        if (isDateRangeValue(val)) {
            return {
                start: val.start,
                end: val.end,
            };
        }
        return undefined;
    };

    const flatten = (record: Record<string, unknown>, prefix: string): void => {
        for (const [key, val] of Object.entries(record)) {
            if (!isSafeKey(key) || FORBIDDEN_QUERY_KEYS.has(key)) {
                continue;
            }
            const nextKey = prefix ? `${prefix}.${key}` : key;
            const converted = toQueryValue(val);
            if (converted !== undefined) {
                out[`${props.queryPrefix}${nextKey}`] = converted;
            } else if (isPlainObject(val)) {
                flatten(val, nextKey);
            }
        }
    };

    flatten(filters, '');
    return out;
}

function resolveTargetUrl(): string | null {
    const rawTarget =
        props.baseUrl ??
        (activeSchema.value?.endpoint.url ||
            (typeof window !== 'undefined' ? window.location.pathname : ''));
    if (!rawTarget) {
        return null;
    }
    return sanitizeSameOriginUrl(rawTarget);
}

let debounceTimer: ReturnType<typeof setTimeout> | null = null;
let lastDispatchedSerialized = '';
let isDisposed = false;
const isHydrating = shallowRef<boolean>(false);
const hasMounted = shallowRef<boolean>(false);

function clearPendingTimer(): void {
    if (debounceTimer !== null) {
        clearTimeout(debounceTimer);
        debounceTimer = null;
    }
}

onScopeDispose(() => {
    isDisposed = true;
    clearPendingTimer();
});

async function restoreFocusToFilters(): Promise<void> {
    await nextTick();
    if (isDisposed || !searchEl.value) {
        return;
    }
    const firstInput = searchEl.value.querySelector<HTMLElement>(
        '[data-slot="field-input"]:not([disabled]):not([tabindex="-1"]):not(.sr-only), input:not([type="hidden"]):not([disabled]):not([tabindex="-1"]):not(.sr-only), select:not([disabled]):not([tabindex="-1"]):not(.sr-only), textarea:not([disabled]):not([tabindex="-1"]):not(.sr-only)',
    );
    if (firstInput) {
        firstInput.focus();
        return;
    }
    searchEl.value.focus();
}

function dispatchQuery(filters: Record<string, unknown>): void {
    emit('apply', filters);

    if (!effectiveSyncQuery.value) {
        return;
    }

    const safeUrl = resolveTargetUrl();
    if (!safeUrl) {
        return;
    }

    const queryPayload = toQueryPayload(filters);
    router.get(safeUrl, queryPayload, {
        preserveState: true,
        preserveScroll: effectivePreserveScroll.value,
        replace: true,
        ...(effectiveOnly.value.length > 0 ? { only: effectiveOnly.value } : {}),
    });
}

function applyFilters(immediate = true): void {
    clearPendingTimer();
    const filters = buildCleanFilters();
    const serialized = JSON.stringify(filters);

    if (immediate) {
        lastDispatchedSerialized = serialized;
        dispatchQuery(filters);
        return;
    }

    if (serialized === lastDispatchedSerialized) {
        return;
    }

    const waitMs = effectiveDebounceMs.value;
    if (waitMs <= 0) {
        lastDispatchedSerialized = serialized;
        dispatchQuery(filters);
        return;
    }

    debounceTimer = setTimeout(() => {
        debounceTimer = null;
        const latest = buildCleanFilters();
        const latestSerialized = JSON.stringify(latest);
        if (latestSerialized !== lastDispatchedSerialized) {
            lastDispatchedSerialized = latestSerialized;
            dispatchQuery(latest);
        }
    }, waitMs);
}

function hydrateFromQueryString(): void {
    if (!runtime || !effectiveSyncQuery.value || typeof window === 'undefined') {
        return;
    }
    const search = window.location.search;
    if (!search || search === '?') {
        return;
    }

    const fieldMap = new Map<string, FieldSchema>();
    for (const field of visibleFields.value) {
        if (isSafePath(field.path) && !FORBIDDEN_QUERY_KEYS.has(field.path)) {
            fieldMap.set(field.path, field);
        }
    }

    const params = new URLSearchParams(search);
    const collectedArrays = new Map<string, string[]>();
    const collectedRanges = new Map<string, { start: string; end: string }>();
    const scalarUpdates = new Map<string, unknown>();

    for (const [rawKey, rawValue] of params.entries()) {
        const parsed = parseQueryKeyPath(rawKey);
        if (!parsed) {
            continue;
        }

        if (parsed.rangePart !== null) {
            const basePath = parsed.path.slice(0, -(parsed.rangePart.length + 1));
            const rangeField = fieldMap.get(basePath);
            if (rangeField && isDateRangeField(rangeField)) {
                const existing = collectedRanges.get(basePath) ?? { start: '', end: '' };
                existing[parsed.rangePart] = rawValue;
                collectedRanges.set(basePath, existing);
                continue;
            }
        }

        const field = fieldMap.get(parsed.path);
        if (!field) {
            continue;
        }

        if (parsed.arrayItem || isMultiValueField(field)) {
            const list = collectedArrays.get(field.path) ?? [];
            if (rawValue !== '') {
                list.push(rawValue);
            }
            collectedArrays.set(field.path, list);
            continue;
        }

        if (BOOLEAN_FIELD_COMPONENTS.has(field.component)) {
            const boolVal = parseBooleanToken(rawValue);
            if (boolVal !== null) {
                scalarUpdates.set(field.path, boolVal);
            }
            continue;
        }

        scalarUpdates.set(field.path, rawValue);
    }

    if (scalarUpdates.size === 0 && collectedArrays.size === 0 && collectedRanges.size === 0) {
        return;
    }

    isHydrating.value = true;
    try {
        for (const [path, val] of scalarUpdates.entries()) {
            const field = fieldMap.get(path);
            runtime.setValue(path, val, field);
        }
        for (const [path, list] of collectedArrays.entries()) {
            const field = fieldMap.get(path);
            runtime.setValue(path, list, field);
        }
        for (const [path, range] of collectedRanges.entries()) {
            const field = fieldMap.get(path);
            runtime.setValue(path, range, field);
        }
    } finally {
        isHydrating.value = false;
    }
}

const serializedCleanFilters = computed<string>(() => JSON.stringify(buildCleanFilters()));

onMounted(() => {
    hydrateFromQueryString();
    lastDispatchedSerialized = JSON.stringify(buildCleanFilters());
    hasMounted.value = true;
});

watch(serializedCleanFilters, () => {
    if (!hasMounted.value || isHydrating.value || !effectiveAutoSubmit.value) {
        return;
    }
    applyFilters(false);
});

watch(
    () => activeChips.value.length,
    (len) => {
        if (len > 0 && statusAnnouncement.value === 'All filters cleared.') {
            statusAnnouncement.value = '';
        }
    },
);

function removeChip(chip: ActiveFilterChip): void {
    if (!runtime) {
        return;
    }
    const field = visibleFields.value.find((candidate) => candidate.path === chip.path);
    if (chip.itemValue !== undefined) {
        const current = runtime.getValue(chip.path);
        if (Array.isArray(current)) {
            const next = current.filter((item) => !valuesEqual(item, chip.itemValue));
            runtime.setValue(chip.path, next, field);
        }
    } else if (field && BOOLEAN_FIELD_COMPONENTS.has(field.component)) {
        runtime.setValue(chip.path, false, field);
    } else {
        runtime.setValue(chip.path, field ? getClearedValue(field) : null, field);
    }

    emit('remove-chip', {
        path: chip.path,
        ...(chip.itemValue !== undefined ? { value: chip.itemValue } : {}),
    });

    if (effectiveAutoSubmit.value) {
        applyFilters(true);
    }

    if (activeChips.value.length === 0) {
        statusAnnouncement.value = 'All filters cleared.';
        void restoreFocusToFilters();
    } else {
        statusAnnouncement.value = `Removed filter ${chip.label}: ${chip.displayValue}.`;
    }
}

function clearAll(): void {
    clearPendingTimer();
    if (runtime) {
        const fields = collectVisibleFilterFields(
            runtime.schema.value.schema,
            runtime.values,
            runtime.computedVariables.value,
        );
        for (const field of fields) {
            if (BOOLEAN_FIELD_COMPONENTS.has(field.component)) {
                runtime.setValue(field.path, false, field);
            } else {
                runtime.setValue(field.path, getClearedValue(field), field);
            }
        }
    }

    lastDispatchedSerialized = JSON.stringify({});
    statusAnnouncement.value = 'All filters cleared.';
    emit('clear');

    if (effectiveSyncQuery.value) {
        const safeUrl = resolveTargetUrl();
        if (safeUrl) {
            router.get(safeUrl, {}, {
                preserveState: true,
                preserveScroll: effectivePreserveScroll.value,
                replace: true,
                ...(effectiveOnly.value.length > 0 ? { only: effectiveOnly.value } : {}),
            });
        }
    }

    void restoreFocusToFilters();
}

function handleEnterKey(event: KeyboardEvent): void {
    if (event.isComposing || event.keyCode === 229) {
        return;
    }
    const target = event.target;
    if (
        target instanceof Element &&
        target.closest(
            'textarea, button, [role="listbox"], [role="combobox"][aria-expanded="true"], [contenteditable="true"], [contenteditable=""]',
        ) !== null
    ) {
        return;
    }
    if (target instanceof HTMLElement && target.isContentEditable) {
        return;
    }
    event.preventDefault();
    applyFilters(true);
}

defineExpose({
    applyFilters,
    clearAll,
    removeChip,
    activeChips,
});
</script>

<template>
    <div
        v-if="runtime && activeSchema"
        ref="searchEl"
        role="search"
        tabindex="-1"
        :aria-label="props.ariaLabel ?? 'Filter results'"
        data-mode="filter"
        :data-slot="DATA_SLOT.filterBar"
        class="space-y-3 focus:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
        @keydown.enter="handleEnterKey"
    >
        <span
            class="sr-only"
            role="status"
            aria-live="polite"
            aria-atomic="true"
        >
            {{ statusAnnouncement }}
        </span>
        <div :class="gridClasses">
            <FormNode
                v-for="node in activeSchema.schema"
                :key="node.path || node.name"
                :node="node"
            />
        </div>

        <div class="flex flex-wrap items-center justify-end gap-2 print:hidden">
            <slot
                name="actions"
                :apply="() => applyFilters(true)"
                :clear="clearAll"
                :has-filters="activeChips.length > 0"
                :active-count="activeChips.length"
            >
                <button
                    v-if="props.showClearAll && activeChips.length > 0"
                    type="button"
                    data-filter-clear
                    :class="
                        cn(
                            'inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-3 py-1.5 text-sm font-medium fb-touch-target motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2',
                            ACTION_VARIANT_CLASSES.ghost,
                        )
                    "
                    @click="clearAll"
                >
                    Clear filters
                </button>

                <button
                    v-if="!effectiveAutoSubmit"
                    type="button"
                    data-filter-apply
                    :class="
                        cn(
                            'inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-4 py-1.5 text-sm font-medium fb-touch-target motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2',
                            ACTION_VARIANT_CLASSES.primary,
                        )
                    "
                    @click="applyFilters(true)"
                >
                    Apply filters
                </button>
            </slot>
        </div>

        <slot
            name="chips"
            :chips="activeChips"
            :remove-chip="removeChip"
            :clear-all="clearAll"
        >
            <ActiveFilterChips
                v-if="props.showChips && activeChips.length > 0"
                :chips="activeChips"
                :show-clear-all="rendersClearButtonInActions ? false : props.showClearAll"
                @remove="removeChip"
                @clear-all="clearAll"
            />
        </slot>
    </div>
</template>
