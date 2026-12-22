import {
    computed,
    getCurrentScope,
    onScopeDispose,
    readonly,
    shallowRef,
    toValue,
    watch,
    type MaybeRefOrGetter,
} from 'vue';
import { cloneValue, deepEqual, isPlainObject } from '../engine/path';

export type RepeaterShrinkBehavior = 'confirm_if_filled' | 'silent';

export interface RepeaterCountFrom {
    field: string;
    shrink: RepeaterShrinkBehavior;
    debounceMs: number;
}

export interface PendingRepeaterShrink {
    path: string;
    from: number;
    to: number;
    removeCount: number;
    indices: number[];
    labels: string[];
    title: string;
    description: string;
}

export interface RepeaterHydrationExcess {
    path: string;
    currentCount: number;
    targetCount: number;
    excessCount: number;
    sourceLabel: string;
    message: string;
}

export interface RepeaterCountHistoryHook {
    recordImmediate?: () => void;
    runBatched?: (mutation: () => void) => void;
}

export interface RepeaterCountChangedPayload {
    path: string;
    from: number;
    to: number;
    confirmed: boolean;
}

export interface UseRepeaterCountOptions {
    path: MaybeRefOrGetter<string>;
    config: MaybeRefOrGetter<RepeaterCountFrom | null>;
    sourceValue: MaybeRefOrGetter<unknown>;
    setSource: (value: number) => void;
    rows: MaybeRefOrGetter<Array<Record<string, unknown>>>;
    setRows: (
        rows: Array<Record<string, unknown>>,
        meta?: { source?: 'user' | 'system' },
    ) => void;
    minItems?: MaybeRefOrGetter<number>;
    maxItems?: MaybeRefOrGetter<number | null>;
    visible?: MaybeRefOrGetter<boolean>;
    sourceLabel?: MaybeRefOrGetter<string>;
    createDefaultRow?: (index: number) => Record<string, unknown>;
    isRowPristine?: (index: number, row: Record<string, unknown>) => boolean;
    getItemLabel?: (row: Record<string, unknown>, index: number) => string;
    history?: RepeaterCountHistoryHook;
    onChanged?: (payload: RepeaterCountChangedPayload) => void;
}

const DEFAULT_DEBOUNCE_MS = 600;
const NUMERIC_STRING_RE = /^-?\d+(\.\d+)?([eE][+-]?\d+)?$/;
// Explicit E10 T-set whitespace pattern (avoiding native trim() divergence).
const TRIM_T_RE =
    /^[\u0009-\u000D\u0020\u0085\u00A0\u1680\u2000-\u200A\u200B\u200E\u2028\u2029\u202F\u205F\u3000\uFEFF]+|[\u0009-\u000D\u0020\u0085\u00A0\u1680\u2000-\u200A\u200B\u200E\u2028\u2029\u202F\u205F\u3000\uFEFF]+$/g;

function trimEngineWhitespace(raw: string): string {
    return raw.replace(TRIM_T_RE, '');
}

function toEngineNumber(value: unknown): number | null {
    if (typeof value === 'number') {
        return Number.isFinite(value) ? value : null;
    }
    if (typeof value === 'string') {
        const trimmed = trimEngineWhitespace(value);
        if (trimmed.length === 0 || !NUMERIC_STRING_RE.test(trimmed)) {
            return null;
        }
        const parsed = Number(trimmed);
        return Number.isFinite(parsed) ? parsed : null;
    }
    return null;
}

function isBlankValue(value: unknown): boolean {
    if (value === null || value === undefined) {
        return true;
    }
    if (typeof value === 'string') {
        return trimEngineWhitespace(value).length === 0;
    }
    if (Array.isArray(value)) {
        return value.length === 0;
    }
    if (isPlainObject(value)) {
        const values = Object.values(value);
        return values.length === 0 || values.every((item) => isBlankValue(item));
    }
    // false and 0 are explicitly non-blank per E10 §0.5.
    return false;
}

function clampDebounceMs(raw: number | undefined): number {
    if (raw === undefined || !Number.isFinite(raw)) {
        return DEFAULT_DEBOUNCE_MS;
    }
    return Math.max(0, Math.round(raw));
}

function clampMinItems(raw: number | undefined): number {
    if (raw === undefined || !Number.isFinite(raw)) {
        return 0;
    }
    return Math.max(0, Math.floor(raw));
}

function clampMaxItems(raw: number | null | undefined, minItems: number): number | null {
    if (raw === null || raw === undefined || !Number.isFinite(raw)) {
        return null;
    }
    return Math.max(minItems, Math.floor(raw));
}

function formatEntryWord(count: number): string {
    return count === 1 ? 'entry' : 'entries';
}

function buildShrinkDescription(labels: readonly string[]): string {
    const first = labels[0];
    if (labels.length === 0 || first === undefined) {
        return 'The selected entries will be removed.';
    }
    if (labels.length === 1) {
        return `${first} has answers that will be deleted.`;
    }
    return `${labels.join(', ')} have answers that will be deleted.`;
}

function buildHydrationMessage(excessCount: number, sourceLabel: string): string {
    const noun = formatEntryWord(excessCount);
    return `This section has ${excessCount} more ${noun} than '${sourceLabel}'.`;
}

export function useRepeaterCount(options: UseRepeaterCountOptions) {
    const pendingShrink = shallowRef<PendingRepeaterShrink | null>(null);
    const hydrationExcess = shallowRef<RepeaterHydrationExcess | null>(null);

    let debounceTimer: ReturnType<typeof setTimeout> | null = null;
    let suppressedSource: { raw: number; numeric: number } | null = null;
    let disposed = false;

    const getMinItems = (): number => clampMinItems(toValue(options.minItems));
    const getMaxItems = (minItems: number): number | null =>
        clampMaxItems(toValue(options.maxItems), minItems);
    const isVisible = (): boolean => toValue(options.visible) ?? true;
    const getSourceLabel = (): string => {
        const label = toValue(options.sourceLabel)?.trim();
        if (label && label.length > 0) {
            return label;
        }
        return toValue(options.config)?.field ?? 'source field';
    };

    const target = computed<number>(() => {
        const min = getMinItems();
        const max = getMaxItems(min);
        const parsed = toEngineNumber(toValue(options.sourceValue));
        if (parsed === null) {
            return min;
        }
        const floored = Math.floor(parsed);
        const boundedLow = Math.max(min, floored);
        return max !== null ? Math.min(max, boundedLow) : boundedLow;
    });

    function clearDebounceTimer(): void {
        if (debounceTimer !== null) {
            clearTimeout(debounceTimer);
            debounceTimer = null;
        }
    }

    function createRow(index: number): Record<string, unknown> {
        return options.createDefaultRow ? cloneValue(options.createDefaultRow(index)) : {};
    }

    function isRowFilledAndNonPristine(index: number, row: Record<string, unknown>): boolean {
        if (options.isRowPristine && options.isRowPristine(index, row)) {
            return false;
        }
        if (options.createDefaultRow) {
            const baseline = options.createDefaultRow(index);
            if (deepEqual(row, baseline)) {
                return false;
            }
        }
        return Object.values(row).some((value) => !isBlankValue(value));
    }

    function commitRowsMutation(
        nextRows: Array<Record<string, unknown>>,
        from: number,
        to: number,
        confirmed: boolean,
        source?: 'user' | 'system',
    ): void {
        const path = toValue(options.path);
        const runMutation = (): void => {
            options.setRows(nextRows, source ? { source } : undefined);
        };

        if (source === 'system') {
            runMutation();
        } else if (options.history?.runBatched) {
            options.history.runBatched(runMutation);
        } else {
            runMutation();
            options.history?.recordImmediate?.();
        }

        options.onChanged?.({
            path,
            from,
            to,
            confirmed,
        });
    }

    function buildPendingShrink(
        currentRows: Array<Record<string, unknown>>,
        to: number,
    ): PendingRepeaterShrink {
        const path = toValue(options.path);
        const from = currentRows.length;
        const removeCount = from - to;
        const indices: number[] = [];
        const filledLabels: string[] = [];

        for (let i = to; i < from; i += 1) {
            indices.push(i);
            const row = currentRows[i] ?? {};
            if (isRowFilledAndNonPristine(i, row)) {
                const label = options.getItemLabel
                    ? options.getItemLabel(row, i)
                    : `Entry ${i + 1}`;
                filledLabels.push(label);
            }
        }

        return {
            path,
            from,
            to,
            removeCount,
            indices,
            labels: filledLabels,
            title: `Remove ${removeCount} ${formatEntryWord(removeCount)}?`,
            description: buildShrinkDescription(filledLabels),
        };
    }

    function growRowsTo(
        currentRows: Array<Record<string, unknown>>,
        to: number,
        isHydration = false,
    ): void {
        const from = currentRows.length;
        if (to <= from) {
            return;
        }
        const nextRows = [...currentRows];
        for (let i = from; i < to; i += 1) {
            nextRows.push(createRow(i));
        }
        pendingShrink.value = null;
        hydrationExcess.value = null;
        commitRowsMutation(nextRows, from, to, false, isHydration ? 'system' : undefined);
    }

    function shrinkRows(
        currentRows: Array<Record<string, unknown>>,
        to: number,
        shrinkBehavior: RepeaterShrinkBehavior,
        forceConfirmCheck = true,
    ): void {
        const from = currentRows.length;
        if (to >= from) {
            return;
        }

        const hasFilledRow =
            forceConfirmCheck &&
            shrinkBehavior === 'confirm_if_filled' &&
            currentRows.slice(to).some((row, offset) => isRowFilledAndNonPristine(to + offset, row));

        if (hasFilledRow) {
            pendingShrink.value = buildPendingShrink(currentRows, to);
            return;
        }

        pendingShrink.value = null;
        hydrationExcess.value = null;
        const nextRows = currentRows.slice(0, to);
        commitRowsMutation(nextRows, from, to, false);
    }

    function applySync(isHydration: boolean): void {
        if (disposed || !isVisible()) {
            return;
        }
        const cfg = toValue(options.config);
        if (!cfg) {
            pendingShrink.value = null;
            hydrationExcess.value = null;
            return;
        }

        const currentRows = toValue(options.rows);
        const desired = target.value;

        if (currentRows.length < desired) {
            growRowsTo(currentRows, desired, isHydration);
            return;
        }

        if (currentRows.length === desired) {
            pendingShrink.value = null;
            hydrationExcess.value = null;
            return;
        }

        if (isHydration) {
            // Never auto-shrink on initial hydration; surface an inline alert instead.
            const excessCount = currentRows.length - desired;
            hydrationExcess.value = {
                path: toValue(options.path),
                currentCount: currentRows.length,
                targetCount: desired,
                excessCount,
                sourceLabel: getSourceLabel(),
                message: buildHydrationMessage(excessCount, getSourceLabel()),
            };
            return;
        }

        hydrationExcess.value = null;
        shrinkRows(currentRows, desired, cfg.shrink, true);
    }

    function scheduleSync(): void {
        clearDebounceTimer();
        if (disposed || !isVisible()) {
            return;
        }
        const cfg = toValue(options.config);
        if (!cfg) {
            return;
        }
        const delay = clampDebounceMs(cfg.debounceMs);
        if (delay <= 0) {
            applySync(false);
            return;
        }
        debounceTimer = setTimeout(() => {
            debounceTimer = null;
            applySync(false);
        }, delay);
    }

    function flush(): void {
        clearDebounceTimer();
        applySync(false);
    }

    function onSourceBlur(): void {
        if (debounceTimer !== null) {
            flush();
        }
    }

    function resolveHydrationExcess(): void {
        if (disposed) {
            return;
        }
        const cfg = toValue(options.config);
        if (!cfg) {
            return;
        }
        const currentRows = toValue(options.rows);
        const desired = target.value;
        if (currentRows.length <= desired) {
            hydrationExcess.value = null;
            pendingShrink.value = null;
            return;
        }
        shrinkRows(currentRows, desired, cfg.shrink, true);
    }

    function confirmShrink(): boolean {
        const pending = pendingShrink.value;
        if (disposed || !pending) {
            return false;
        }
        const currentRows = toValue(options.rows);
        const from = currentRows.length;
        const to = Math.min(from, Math.max(0, pending.to));
        pendingShrink.value = null;
        hydrationExcess.value = null;
        const nextRows = currentRows.slice(0, to);
        commitRowsMutation(nextRows, from, to, true);
        return true;
    }

    function cancelShrink(): boolean {
        const pending = pendingShrink.value;
        if (disposed || !pending) {
            return false;
        }
        clearDebounceTimer();
        pendingShrink.value = null;
        hydrationExcess.value = null;

        const currentCount = toValue(options.rows).length;
        const prevSourceRaw = toValue(options.sourceValue);
        // Guard the watcher before reverting the source field so it never re-triggers shrink.
        if (!Object.is(prevSourceRaw, currentCount)) {
            suppressedSource = {
                raw: currentCount,
                numeric: currentCount,
            };
        }
        options.setSource(currentCount);
        return true;
    }

    function dispose(): void {
        if (disposed) {
            return;
        }
        disposed = true;
        clearDebounceTimer();
    }

    // Initial hydration check: auto-grow if fewer rows, expose hydrationExcess (never auto-shrink) if more.
    applySync(true);

    watch(
        () => toValue(options.sourceValue),
        (nextRaw) => {
            if (disposed) {
                return;
            }
            if (suppressedSource !== null) {
                const parsedNext = toEngineNumber(nextRaw);
                const matchesSuppressed =
                    Object.is(nextRaw, suppressedSource.raw) ||
                    (parsedNext !== null && Math.floor(parsedNext) === suppressedSource.numeric);
                suppressedSource = null;
                if (matchesSuppressed) {
                    return;
                }
            }
            if (!isVisible()) {
                return;
            }
            scheduleSync();
        },
    );

    watch(isVisible, (visible, wasVisible) => {
        if (disposed) {
            return;
        }
        if (!visible) {
            clearDebounceTimer();
            pendingShrink.value = null;
            return;
        }
        if (!wasVisible) {
            applySync(false);
        }
    });

    watch(
        () => toValue(options.rows).length,
        (nextLen) => {
            if (disposed) {
                return;
            }
            const excess = hydrationExcess.value;
            if (excess) {
                const desired = target.value;
                if (nextLen <= desired) {
                    hydrationExcess.value = null;
                } else {
                    const excessCount = nextLen - desired;
                    hydrationExcess.value = {
                        ...excess,
                        currentCount: nextLen,
                        targetCount: desired,
                        excessCount,
                        message: buildHydrationMessage(excessCount, getSourceLabel()),
                    };
                }
            }
        },
    );

    if (getCurrentScope()) {
        onScopeDispose(dispose);
    }

    return {
        target,
        pendingShrink: readonly(pendingShrink),
        hydrationExcess: readonly(hydrationExcess),
        flush,
        onSourceBlur,
        resolveHydrationExcess,
        confirmShrink,
        cancelShrink,
        dispose,
    };
}
