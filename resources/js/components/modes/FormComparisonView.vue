<script lang="ts">
import { isSafeKey } from '../../engine/path';

export type FormComparisonStatus = 'added' | 'changed' | 'removed' | 'unchanged';

export interface FormComparisonRow {
    path: string;
    label: string;
    status: FormComparisonStatus;
    originalPresent: boolean;
    proposedPresent: boolean;
    originalValue: unknown;
    proposedValue: unknown;
}

export interface FormComparisonViewProps {
    originalValues: Record<string, unknown>;
    proposedValues: Record<string, unknown>;
    labels?: Record<string, string>;
    onlyChanged?: boolean;
    fieldPaths?: string[];
    baseHeadingLevel?: number;
}

interface StatusStyle {
    label: string;
    badgeClass: string;
    iconClass: string;
}

const MAX_COMPARE_DEPTH = 64;
const MAX_FORMAT_DEPTH = 16;

const STATUS_STYLES: Record<FormComparisonStatus, StatusStyle> = {
    added: {
        label: 'Added',
        badgeClass: 'border-fb-success/50 bg-fb-success/10 text-fb-foreground',
        iconClass: 'text-fb-success',
    },
    changed: {
        label: 'Changed',
        badgeClass: 'border-fb-warning/50 bg-fb-warning/10 text-fb-foreground',
        iconClass: 'text-fb-warning',
    },
    removed: {
        label: 'Removed',
        badgeClass: 'border-fb-danger/50 bg-fb-danger/10 text-fb-foreground',
        iconClass: 'text-fb-danger',
    },
    unchanged: {
        label: 'Unchanged',
        badgeClass: 'border-fb-border bg-fb-surface-muted text-fb-foreground',
        iconClass: 'text-fb-muted',
    },
};

function isSafePath(path: string): boolean {
    if (path.length === 0) {
        return false;
    }
    return path.split('.').every((segment) => isSafeKey(segment));
}

function hasOwnSafe(obj: Record<string, unknown>, key: string): boolean {
    return isSafeKey(key) && Object.prototype.hasOwnProperty.call(obj, key);
}

function readComparisonEntry(
    source: Record<string, unknown>,
    path: string,
): { present: boolean; value: unknown } {
    if (hasOwnSafe(source, path)) {
        const value = source[path];
        return { present: value !== undefined, value };
    }
    if (!path.includes('.')) {
        return { present: false, value: undefined };
    }

    const segments = path.split('.');
    let current: unknown = source;
    for (const segment of segments) {
        if (!isSafeKey(segment) || typeof current !== 'object' || current === null) {
            return { present: false, value: undefined };
        }
        if (Array.isArray(current)) {
            if (!/^\d+$/.test(segment)) {
                return { present: false, value: undefined };
            }
            const index = Number(segment);
            if (index >= current.length) {
                return { present: false, value: undefined };
            }
            current = current[index];
            continue;
        }
        if (Object.prototype.hasOwnProperty.call(current, segment)) {
            current = (current as Record<string, unknown>)[segment];
            continue;
        }
        return { present: false, value: undefined };
    }

    return { present: current !== undefined, value: current };
}

function safeDeepEqual(
    a: unknown,
    b: unknown,
    active: WeakMap<object, WeakSet<object>> = new WeakMap(),
    depth = 0,
): boolean {
    if (Object.is(a, b)) {
        return true;
    }
    if (depth > MAX_COMPARE_DEPTH) {
        return false;
    }
    if (a === null || b === null || typeof a !== 'object' || typeof b !== 'object') {
        return false;
    }

    if (a instanceof Date || b instanceof Date) {
        return (
            a instanceof Date &&
            b instanceof Date &&
            Object.is(a.getTime(), b.getTime())
        );
    }

    const seenForA = active.get(a);
    if (seenForA?.has(b)) {
        return true;
    }

    let bucket = seenForA;
    if (!bucket) {
        bucket = new WeakSet<object>();
        active.set(a, bucket);
    }
    bucket.add(b);

    try {
        if (Array.isArray(a) || Array.isArray(b)) {
            if (!Array.isArray(a) || !Array.isArray(b) || a.length !== b.length) {
                return false;
            }
            for (let i = 0; i < a.length; i += 1) {
                if (!safeDeepEqual(a[i], b[i], active, depth + 1)) {
                    return false;
                }
            }
            return true;
        }

        const recA = a as Record<string, unknown>;
        const recB = b as Record<string, unknown>;
        const keysA = Object.keys(recA).filter((key) => isSafeKey(key));
        const keysB = Object.keys(recB).filter((key) => isSafeKey(key));
        if (keysA.length !== keysB.length) {
            return false;
        }

        for (const key of keysA) {
            if (!Object.prototype.hasOwnProperty.call(recB, key)) {
                return false;
            }
            if (!safeDeepEqual(recA[key], recB[key], active, depth + 1)) {
                return false;
            }
        }
        return true;
    } finally {
        bucket.delete(b);
        if (seenForA === undefined) {
            active.delete(a);
        }
    }
}

function classifyEntry(
    originalPresent: boolean,
    originalValue: unknown,
    proposedPresent: boolean,
    proposedValue: unknown,
): FormComparisonStatus {
    if (!originalPresent && !proposedPresent) {
        return 'unchanged';
    }
    if (!originalPresent && proposedPresent) {
        return 'added';
    }
    if (originalPresent && !proposedPresent) {
        return 'removed';
    }
    return safeDeepEqual(originalValue, proposedValue) ? 'unchanged' : 'changed';
}

function sanitizeForJson(
    value: unknown,
    ancestors: WeakSet<object>,
    depth: number,
): unknown {
    if (value === null || value === undefined) {
        return value;
    }
    if (typeof value === 'bigint') {
        return value.toString();
    }
    if (typeof value === 'symbol') {
        return value.toString();
    }
    if (typeof value === 'function') {
        return '[Function]';
    }
    if (typeof value !== 'object') {
        return value;
    }
    if (value instanceof Date) {
        return Number.isNaN(value.getTime()) ? 'Invalid date' : value.toISOString();
    }
    if (depth >= MAX_FORMAT_DEPTH) {
        return '[Max depth]';
    }
    if (ancestors.has(value)) {
        return '[Circular]';
    }

    ancestors.add(value);
    try {
        if (Array.isArray(value)) {
            return value.map((item) => sanitizeForJson(item, ancestors, depth + 1));
        }

        const out = Object.create(null) as Record<string, unknown>;
        for (const key of Object.keys(value as Record<string, unknown>)) {
            if (!isSafeKey(key)) {
                continue;
            }
            out[key] = sanitizeForJson(
                (value as Record<string, unknown>)[key],
                ancestors,
                depth + 1,
            );
        }
        return out;
    } finally {
        ancestors.delete(value);
    }
}

function isSimpleScalar(value: unknown): value is string | number | boolean {
    return typeof value === 'string' || typeof value === 'number' || typeof value === 'boolean';
}

function formatComparisonValue(present: boolean, value: unknown): string {
    if (!present || value === null || value === undefined) {
        return '—';
    }
    if (typeof value === 'boolean') {
        return value ? 'Yes' : 'No';
    }
    if (typeof value === 'string') {
        return value.length === 0 ? '(empty)' : value;
    }
    if (typeof value === 'number') {
        return String(value);
    }
    if (typeof value === 'bigint' || typeof value === 'symbol') {
        return value.toString();
    }
    if (value instanceof Date) {
        return Number.isNaN(value.getTime()) ? 'Invalid date' : value.toISOString();
    }
    if (Array.isArray(value)) {
        if (value.length === 0) {
            return '[]';
        }
        if (value.every(isSimpleScalar)) {
            return value
                .map((item) => (typeof item === 'boolean' ? (item ? 'Yes' : 'No') : String(item)))
                .join(', ');
        }
    }

    try {
        const sanitized = sanitizeForJson(value, new WeakSet<object>(), 0);
        return JSON.stringify(sanitized, null, 2);
    } catch {
        return '[Unserializable]';
    }
}

function isStructuredValue(present: boolean, value: unknown): boolean {
    if (!present || value === null || typeof value !== 'object' || value instanceof Date) {
        return false;
    }
    if (Array.isArray(value)) {
        return value.length > 0 && !value.every(isSimpleScalar);
    }
    return true;
}
</script>

<script setup lang="ts">
import { computed, shallowRef, useId, watch } from 'vue';
import { clampHeadingLevel, useHeadingLevel } from '../../composables/context';
import { cn } from '../../engine/cn';

const props = withDefaults(defineProps<FormComparisonViewProps>(), {
    labels: undefined,
    onlyChanged: false,
    fieldPaths: undefined,
    baseHeadingLevel: undefined,
});

const inheritedHeadingLevel = useHeadingLevel();
const captionId = useId();
const filterInputId = useId();
const showOnlyChanged = shallowRef<boolean>(props.onlyChanged);

const resolvedHeadingLevel = computed<number>(() =>
    props.baseHeadingLevel !== undefined
        ? clampHeadingLevel(props.baseHeadingLevel)
        : inheritedHeadingLevel.value,
);

const headingTag = computed<string>(() => `h${resolvedHeadingLevel.value}`);

watch(
    () => props.onlyChanged,
    (next) => {
        showOnlyChanged.value = Boolean(next);
    },
);

const allRows = computed<FormComparisonRow[]>(() => {
    const keys: string[] = [];
    const seen = new Set<string>();

    const addKey = (candidate: string): void => {
        if (!isSafePath(candidate) || seen.has(candidate)) {
            return;
        }
        seen.add(candidate);
        keys.push(candidate);
    };

    if (props.fieldPaths) {
        for (const path of props.fieldPaths) {
            addKey(path);
        }
    } else {
        for (const key of Object.keys(props.originalValues)) {
            addKey(key);
        }
        for (const key of Object.keys(props.proposedValues)) {
            addKey(key);
        }
    }

    return keys.map((path) => {
        const original = readComparisonEntry(props.originalValues, path);
        const proposed = readComparisonEntry(props.proposedValues, path);
        const label =
            props.labels && Object.prototype.hasOwnProperty.call(props.labels, path)
                ? (props.labels[path] ?? path)
                : path;

        return {
            path,
            label,
            status: classifyEntry(original.present, original.value, proposed.present, proposed.value),
            originalPresent: original.present,
            proposedPresent: proposed.present,
            originalValue: original.value,
            proposedValue: proposed.value,
        };
    });
});

const changedCount = computed<number>(
    () => allRows.value.filter((row) => row.status !== 'unchanged').length,
);

const visibleRows = computed<FormComparisonRow[]>(() =>
    showOnlyChanged.value
        ? allRows.value.filter((row) => row.status !== 'unchanged')
        : allRows.value,
);

const displayRows = computed(() =>
    visibleRows.value.map((row) => ({
        row,
        originalEmpty:
            !row.originalPresent || row.originalValue === null || row.originalValue === undefined,
        originalText: formatComparisonValue(row.originalPresent, row.originalValue),
        originalStructured: isStructuredValue(row.originalPresent, row.originalValue),
        proposedEmpty:
            !row.proposedPresent || row.proposedValue === null || row.proposedValue === undefined,
        proposedText: formatComparisonValue(row.proposedPresent, row.proposedValue),
        proposedStructured: isStructuredValue(row.proposedPresent, row.proposedValue),
    })),
);

const summaryText = computed<string>(() => {
    const total = allRows.value.length;
    if (total === 0) {
        return 'No fields';
    }
    const changes = changedCount.value;
    if (changes === 0) {
        return showOnlyChanged.value
            ? `Showing 0 of ${total} ${total === 1 ? 'field' : 'fields'} (no changes)`
            : `No changes across ${total} ${total === 1 ? 'field' : 'fields'}`;
    }
    if (showOnlyChanged.value) {
        const shown = visibleRows.value.length;
        return `Showing ${shown} ${shown === 1 ? 'change' : 'changes'} of ${total} ${total === 1 ? 'field' : 'fields'}`;
    }
    return `${changes} ${changes === 1 ? 'change' : 'changes'} of ${total} ${total === 1 ? 'field' : 'fields'}`;
});
</script>

<template>
    <section
        data-slot="form-comparison-view"
        :aria-labelledby="captionId"
        class="space-y-3 rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-4 text-start text-fb-foreground shadow-xs"
    >
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="space-y-0.5">
                <component
                    :is="headingTag"
                    :id="captionId"
                    class="text-sm font-semibold text-fb-foreground"
                >
                    Field comparison
                </component>
                <p role="status" aria-live="polite" class="text-xs text-fb-muted">
                    {{ summaryText }}
                </p>
            </div>

            <label
                :for="filterInputId"
                class="fb-touch-target inline-flex cursor-pointer items-center gap-2 rounded-[var(--radius-fb-input)] px-2 py-1 text-xs font-medium text-fb-foreground hover:bg-fb-surface-muted focus-within:outline-2 focus-within:outline-transparent focus-within:ring-2 focus-within:ring-fb-ring"
            >
                <input
                    :id="filterInputId"
                    v-model="showOnlyChanged"
                    type="checkbox"
                    data-comparison-filter
                    class="size-4 rounded border-fb-border accent-fb-primary focus-visible:outline-none"
                />
                <span>Show changes only</span>
            </label>
        </div>

        <div
            v-if="allRows.length === 0"
            data-comparison-empty="no-fields"
            class="rounded-[var(--radius-fb-input)] border border-fb-border-subtle bg-fb-surface-muted/50 px-4 py-6 text-center text-sm text-fb-muted"
        >
            No fields to compare.
        </div>

        <div
            v-else-if="visibleRows.length === 0"
            data-comparison-empty="no-changes"
            class="rounded-[var(--radius-fb-input)] border border-fb-border-subtle bg-fb-surface-muted/50 px-4 py-6 text-center text-sm text-fb-muted"
        >
            No changes detected. Uncheck "Show changes only" to view unchanged fields.
        </div>

        <div
            v-else
            tabindex="0"
            role="region"
            aria-label="Field comparison table"
            class="overflow-x-auto rounded-[var(--radius-fb-input)] border border-fb-border-subtle focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
        >
            <table role="table" class="block w-full border-collapse text-start text-sm sm:table">
                <caption class="sr-only">
                    Comparison of original and proposed form values
                </caption>
                <thead role="rowgroup" class="sr-only sm:not-sr-only sm:table-header-group sm:bg-fb-surface-muted">
                    <tr role="row" class="sm:table-row">
                        <th
                            scope="col"
                            role="columnheader"
                            class="px-3 py-2 text-start text-xs font-semibold text-fb-foreground"
                        >
                            Field
                        </th>
                        <th
                            scope="col"
                            role="columnheader"
                            class="px-3 py-2 text-start text-xs font-semibold text-fb-foreground"
                        >
                            Status
                        </th>
                        <th
                            scope="col"
                            role="columnheader"
                            class="px-3 py-2 text-start text-xs font-semibold text-fb-foreground"
                        >
                            Original
                        </th>
                        <th
                            scope="col"
                            role="columnheader"
                            class="px-3 py-2 text-start text-xs font-semibold text-fb-foreground"
                        >
                            Proposed
                        </th>
                    </tr>
                </thead>
                <tbody role="rowgroup" class="block divide-y divide-fb-border-subtle sm:table-row-group">
                    <tr
                        v-for="item in displayRows"
                        :key="item.row.path"
                        role="row"
                        :data-comparison-row="item.row.path"
                        :data-status="item.row.status"
                        :class="
                            cn(
                                'grid grid-cols-1 gap-2 p-3 sm:table-row sm:p-0',
                                item.row.status !== 'unchanged' && 'bg-fb-surface-muted/30',
                            )
                        "
                    >
                        <th
                            scope="row"
                            role="rowheader"
                            class="text-start align-top font-medium text-fb-foreground sm:table-cell sm:px-3 sm:py-2.5"
                        >
                            {{ item.row.label }}
                        </th>

                        <td role="cell" class="align-top sm:table-cell sm:px-3 sm:py-2.5">
                            <span
                                data-slot="comparison-status-badge"
                                :class="
                                    cn(
                                        'inline-flex items-center gap-1.5 rounded-full border px-2 py-0.5 text-xs font-medium whitespace-nowrap',
                                        STATUS_STYLES[item.row.status].badgeClass,
                                    )
                                "
                            >
                                <svg
                                    v-if="item.row.status === 'added'"
                                    :class="cn('size-3.5 shrink-0', STATUS_STYLES.added.iconClass)"
                                    viewBox="0 0 24 24"
                                    fill="none"
                                    stroke="currentColor"
                                    stroke-width="2"
                                    stroke-linecap="round"
                                    stroke-linejoin="round"
                                    aria-hidden="true"
                                >
                                    <circle cx="12" cy="12" r="9" />
                                    <path d="M12 8v8" />
                                    <path d="M8 12h8" />
                                </svg>
                                <svg
                                    v-else-if="item.row.status === 'changed'"
                                    :class="cn('size-3.5 shrink-0', STATUS_STYLES.changed.iconClass)"
                                    viewBox="0 0 24 24"
                                    fill="none"
                                    stroke="currentColor"
                                    stroke-width="2"
                                    stroke-linecap="round"
                                    stroke-linejoin="round"
                                    aria-hidden="true"
                                >
                                    <path d="M17 3a2.85 2.83 0 1 1 4 4L7.5 20.5 2 22l1.5-5.5Z" />
                                </svg>
                                <svg
                                    v-else-if="item.row.status === 'removed'"
                                    :class="cn('size-3.5 shrink-0', STATUS_STYLES.removed.iconClass)"
                                    viewBox="0 0 24 24"
                                    fill="none"
                                    stroke="currentColor"
                                    stroke-width="2"
                                    stroke-linecap="round"
                                    stroke-linejoin="round"
                                    aria-hidden="true"
                                >
                                    <circle cx="12" cy="12" r="9" />
                                    <path d="M8 12h8" />
                                </svg>
                                <svg
                                    v-else
                                    :class="cn('size-3.5 shrink-0', STATUS_STYLES.unchanged.iconClass)"
                                    viewBox="0 0 24 24"
                                    fill="none"
                                    stroke="currentColor"
                                    stroke-width="2"
                                    stroke-linecap="round"
                                    stroke-linejoin="round"
                                    aria-hidden="true"
                                >
                                    <path d="M5 9h14" />
                                    <path d="M5 15h14" />
                                </svg>
                                <span>{{ STATUS_STYLES[item.row.status].label }}</span>
                            </span>
                        </td>

                        <td
                            role="cell"
                            data-comparison-col="original"
                            class="align-top text-fb-muted sm:table-cell sm:px-3 sm:py-2.5"
                        >
                            <span class="mb-0.5 block text-xs font-medium text-fb-muted sm:hidden">
                                Original
                            </span>
                            <pre
                                v-if="item.originalStructured"
                                class="max-w-full overflow-x-auto rounded-[var(--radius-fb-input)] bg-fb-surface-muted p-2 font-mono text-xs whitespace-pre-wrap break-words text-fb-foreground"
                            >{{ item.originalText }}</pre>
                            <template v-else-if="item.originalEmpty">
                                <span aria-hidden="true">—</span>
                                <span class="sr-only">Empty</span>
                            </template>
                            <span v-else class="break-words text-fb-foreground">
                                {{ item.originalText }}
                            </span>
                        </td>

                        <td
                            role="cell"
                            data-comparison-col="proposed"
                            class="align-top text-fb-foreground sm:table-cell sm:px-3 sm:py-2.5"
                        >
                            <span class="mb-0.5 block text-xs font-medium text-fb-muted sm:hidden">
                                Proposed
                            </span>
                            <pre
                                v-if="item.proposedStructured"
                                class="max-w-full overflow-x-auto rounded-[var(--radius-fb-input)] bg-fb-surface-muted p-2 font-mono text-xs whitespace-pre-wrap break-words text-fb-foreground"
                            >{{ item.proposedText }}</pre>
                            <template v-else-if="item.proposedEmpty">
                                <span aria-hidden="true">—</span>
                                <span class="sr-only">Empty</span>
                            </template>
                            <span v-else class="break-words text-fb-foreground">
                                {{ item.proposedText }}
                            </span>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </section>
</template>
