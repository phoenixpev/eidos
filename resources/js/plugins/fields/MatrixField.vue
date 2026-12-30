<script lang="ts">
import { isEmptyValue } from '../../engine/evaluateCondition';
import { isPlainObject, isSafeKey } from '../../engine/path';
import type { OptionItem } from '../../types';

export type MatrixColumnType = 'radio' | 'checkbox' | 'select' | 'number' | 'text';

export type MatrixSummaryType = 'sum' | 'avg' | 'min' | 'max' | 'count';

export interface MatrixColumnSchema {
    key: string;
    label: string;
    type: MatrixColumnType;
    options?: OptionItem[];
    min?: number | null;
    max?: number | null;
    step?: number | null;
    summary?: MatrixSummaryType | null;
    summaryFormat?: string | null;
    placeholder?: string | null;
    required?: boolean;
    disabled?: boolean;
    default?: unknown;
}

export interface MatrixRowDef {
    key?: string;
    label: string;
    description?: string | null;
    default?: Record<string, unknown>;
}

const NUMERIC_STRING_RE = /^[+-]?(?:\d+\.?\d*|\.\d+)$/;

const SUMMARY_LABELS: Record<MatrixSummaryType, string> = {
    sum: 'Sum',
    avg: 'Avg',
    min: 'Min',
    max: 'Max',
    count: 'Count',
};

const VALID_COLUMN_TYPES = new Set<MatrixColumnType>([
    'radio',
    'checkbox',
    'select',
    'number',
    'text',
]);

const VALID_SUMMARY_TYPES = new Set<MatrixSummaryType>([
    'sum',
    'avg',
    'min',
    'max',
    'count',
]);

function normalizeZero(value: number): number {
    return value === 0 ? 0 : value;
}

function toFiniteNumeric(value: unknown): number | null {
    if (typeof value === 'number') {
        return Number.isFinite(value) ? normalizeZero(value) : null;
    }
    if (typeof value === 'string') {
        const trimmed = value.trim();
        if (trimmed === '' || !NUMERIC_STRING_RE.test(trimmed)) {
            return null;
        }
        const parsed = Number(trimmed);
        return Number.isFinite(parsed) ? normalizeZero(parsed) : null;
    }
    return null;
}

/**
 * Computes a column summary across matrix rows using Formula-aligned semantics.
 * Returns `0` for `sum`/`count` on empty rows and `null` for `avg`/`min`/`max`
 * when no numeric values exist (never `NaN`).
 */
export function computeMatrixSummary(
    rows: ReadonlyArray<Record<string, unknown>>,
    columnKey: string,
    summary: MatrixSummaryType | null | undefined,
): number | null {
    if (!summary || !isSafeKey(columnKey)) {
        return null;
    }

    if (summary === 'count') {
        let count = 0;
        for (const row of rows) {
            if (!Object.prototype.hasOwnProperty.call(row, columnKey)) {
                continue;
            }
            const value = row[columnKey];
            if (value !== false && !isEmptyValue(value)) {
                count += 1;
            }
        }
        return count;
    }

    const numbers: number[] = [];
    for (const row of rows) {
        if (!Object.prototype.hasOwnProperty.call(row, columnKey)) {
            continue;
        }
        const num = toFiniteNumeric(row[columnKey]);
        if (num !== null) {
            numbers.push(num);
        }
    }

    if (summary === 'sum') {
        if (numbers.length === 0) {
            return 0;
        }
        let total = 0;
        for (const num of numbers) {
            total += num;
        }
        return Number.isFinite(total) ? normalizeZero(total) : null;
    }

    if (numbers.length === 0) {
        return null;
    }

    if (summary === 'avg') {
        let total = 0;
        for (const num of numbers) {
            total += num;
        }
        const avg = total / numbers.length;
        return Number.isFinite(avg) ? normalizeZero(avg) : null;
    }

    const first = numbers[0];
    if (first === undefined) {
        return null;
    }

    if (summary === 'min') {
        let best = first;
        for (let i = 1; i < numbers.length; i += 1) {
            const candidate = numbers[i];
            if (candidate !== undefined && candidate < best) {
                best = candidate;
            }
        }
        return normalizeZero(best);
    }

    if (summary === 'max') {
        let best = first;
        for (let i = 1; i < numbers.length; i += 1) {
            const candidate = numbers[i];
            if (candidate !== undefined && candidate > best) {
                best = candidate;
            }
        }
        return normalizeZero(best);
    }

    return null;
}

/**
 * Formats a computed matrix summary value cleanly, emitting an em dash (`—`)
 * whenever the value is `null` or non-finite.
 */
export function formatMatrixSummary(
    value: number | null,
    summary: MatrixSummaryType | null | undefined,
    format?: string | null,
): string {
    if (value === null || !Number.isFinite(value)) {
        return '—';
    }

    const safe = normalizeZero(value);
    const digits = summary === 'avg' ? 2 : 4;
    const defaultFormatted = Number.isInteger(safe)
        ? String(safe)
        : Math.abs(safe) >= 1e15
          ? String(safe)
          : String(normalizeZero(Number(safe.toFixed(digits))));

    if (typeof format !== 'string' || format.trim() === '') {
        return defaultFormatted;
    }

    const trimmedFormat = format.trim();

    if (trimmedFormat.includes('{value}')) {
        return trimmedFormat.replace(/\{value\}/g, () => defaultFormatted);
    }

    if (trimmedFormat === 'integer') {
        return String(normalizeZero(Math.round(safe)));
    }

    if (trimmedFormat === 'percent') {
        return `${defaultFormatted}%`;
    }

    if (trimmedFormat === 'currency') {
        return new Intl.NumberFormat('en-US', {
            style: 'currency',
            currency: 'USD',
        }).format(safe);
    }

    const decimalMatch = /^decimal:(\d+)$/.exec(trimmedFormat);
    if (decimalMatch && decimalMatch[1] !== undefined) {
        const precision = Math.min(10, Math.max(0, Number(decimalMatch[1])));
        return normalizeZero(Number(safe.toFixed(precision))).toFixed(precision);
    }

    return defaultFormatted;
}

function normalizeOptions(raw: unknown): OptionItem[] {
    if (!Array.isArray(raw)) {
        return [];
    }
    const items: OptionItem[] = [];
    for (const entry of raw) {
        if (!isPlainObject(entry)) {
            continue;
        }
        const value = entry.value;
        if (typeof value !== 'string' && typeof value !== 'number') {
            continue;
        }
        items.push({
            value,
            label: typeof entry.label === 'string' && entry.label.length > 0 ? entry.label : String(value),
            description: typeof entry.description === 'string' ? entry.description : undefined,
            group: typeof entry.group === 'string' ? entry.group : undefined,
            disabled: entry.disabled === true,
        });
    }
    return items;
}

function normalizeOptionalNumber(raw: unknown): number | null {
    return typeof raw === 'number' && Number.isFinite(raw) ? raw : null;
}
</script>

<script setup lang="ts">
import {
    computed,
    defineComponent,
    nextTick,
    onBeforeUnmount,
    ref,
    shallowRef,
    useTemplateRef,
    watch,
    type PropType,
} from 'vue';
import FormNode from '../../components/core/FormNode.vue';
import FieldWrapper from '../../components/fields/shared/FieldWrapper.vue';
import {
    provideFormRuntime,
    provideRepeaterRow,
    useOptionalFormRuntime,
    useRepeaterRow,
} from '../../composables/context';
import { cn } from '../../engine/cn';
import {
    cloneValue,
    getByPath,
    remapRepeaterErrors,
    resolveFieldModelPath,
    setByPathMutable,
} from '../../engine/path';
import { ACTION_VARIANT_CLASSES } from '../../engine/theme';
import type {
    FieldComponentProps,
    FieldSchema,
    FormBuilderRuntime,
    RepeaterRowScope,
    SetValueOptions,
} from '../../types';

const props = defineProps<FieldComponentProps<Array<Record<string, unknown>> | null>>();

const emit = defineEmits<{
    'update:modelValue': [value: Array<Record<string, unknown>>];
    blur: [event: FocusEvent];
    focus: [event: FocusEvent];
}>();

const runtime = useOptionalFormRuntime();
const parentRowScope = useRepeaterRow();
const rootRef = useTemplateRef<HTMLDivElement>('root');

const expandedKeys = shallowRef<ReadonlySet<string>>(new Set());
const rowKeys = ref<string[]>([]);
let rowKeyCounter = 0;
let isUnmounted = false;

onBeforeUnmount(() => {
    isUnmounted = true;
});

function nextRowKey(): string {
    rowKeyCounter += 1;
    return `matrix-row-${rowKeyCounter}`;
}

function getRowKey(index: number): string {
    return rowKeys.value[index] ?? `matrix-row-fallback-${index}`;
}

const concretePath = computed<string>(() =>
    resolveFieldModelPath(props.field.path, parentRowScope.value),
);

const columns = computed<MatrixColumnSchema[]>(() => {
    const raw = props.field.props.columns;
    if (!Array.isArray(raw)) {
        return [];
    }
    const parsed: MatrixColumnSchema[] = [];
    for (const item of raw) {
        if (!isPlainObject(item) || typeof item.key !== 'string' || !isSafeKey(item.key)) {
            continue;
        }
        const rawType = typeof item.type === 'string' ? item.type : 'text';
        const type: MatrixColumnType = VALID_COLUMN_TYPES.has(rawType as MatrixColumnType)
            ? (rawType as MatrixColumnType)
            : 'text';
        const rawSummary = typeof item.summary === 'string' ? item.summary : null;
        const summary: MatrixSummaryType | null =
            rawSummary !== null && VALID_SUMMARY_TYPES.has(rawSummary as MatrixSummaryType)
                ? (rawSummary as MatrixSummaryType)
                : null;
        parsed.push({
            key: item.key,
            label:
                typeof item.label === 'string' && item.label.length > 0
                    ? item.label
                    : item.key,
            type,
            options: normalizeOptions(item.options),
            min: normalizeOptionalNumber(item.min),
            max: normalizeOptionalNumber(item.max),
            step: normalizeOptionalNumber(item.step),
            summary,
            summaryFormat: typeof item.summaryFormat === 'string' ? item.summaryFormat : null,
            placeholder: typeof item.placeholder === 'string' ? item.placeholder : null,
            required: item.required === true,
            disabled: item.disabled === true,
            default: item.default,
        });
    }
    return parsed;
});

const rowDefs = computed<MatrixRowDef[]>(() => {
    const raw = props.field.props.rows;
    if (!Array.isArray(raw)) {
        return [];
    }
    const parsed: MatrixRowDef[] = [];
    for (const item of raw) {
        if (!isPlainObject(item)) {
            continue;
        }
        const label =
            typeof item.label === 'string' && item.label.length > 0
                ? item.label
                : typeof item.key === 'string' && item.key.length > 0
                  ? item.key
                  : `Row ${parsed.length + 1}`;
        parsed.push({
            key: typeof item.key === 'string' && isSafeKey(item.key) ? item.key : undefined,
            label,
            description: typeof item.description === 'string' ? item.description : null,
            default: isPlainObject(item.default) ? item.default : undefined,
        });
    }
    return parsed;
});

const allowAddRows = computed<boolean>(() => props.field.props.allowAddRows === true);

const minRows = computed<number>(() => {
    const raw = props.field.props.minRows;
    return typeof raw === 'number' && Number.isFinite(raw) && raw >= 0 ? Math.floor(raw) : 0;
});

const maxRows = computed<number | null>(() => {
    const raw = props.field.props.maxRows;
    return typeof raw === 'number' && Number.isFinite(raw) && raw >= 0 ? Math.floor(raw) : null;
});

const copyDefaultValueFromLastEntry = computed<boolean>(
    () => props.field.props.copyDefaultValueFromLastEntry === true,
);

const expandableDetailSchema = computed<FieldSchema[]>(() => {
    const raw = props.field.props.expandableDetailSchema;
    if (!Array.isArray(raw)) {
        return [];
    }
    return raw.filter(
        (item): item is FieldSchema =>
            isPlainObject(item) &&
            item.nodeType === 'field' &&
            typeof item.name === 'string' &&
            isSafeKey(item.name),
    );
});

const hasExpandableDetail = computed<boolean>(() => expandableDetailSchema.value.length > 0);
const hasAnySummary = computed<boolean>(() => columns.value.some((col) => col.summary !== null && col.summary !== undefined));

const declaredFieldKeys = computed<ReadonlySet<string>>(() => {
    const keys = new Set<string>();
    for (const col of columns.value) {
        keys.add(col.key);
    }
    for (const detail of expandableDetailSchema.value) {
        keys.add(detail.name);
    }
    return keys;
});

const rowHeaderLabel = computed<string>(() => {
    const raw = props.field.props.rowHeaderLabel;
    return typeof raw === 'string' && raw.trim().length > 0 ? raw.trim() : 'Row';
});

const addRowLabel = computed<string>(() => {
    const raw = props.field.props.addRowLabel;
    return typeof raw === 'string' && raw.trim().length > 0 ? raw.trim() : 'Add row';
});

const emptyMessage = computed<string>(() => {
    const raw = props.field.props.emptyMessage;
    return typeof raw === 'string' && raw.trim().length > 0 ? raw.trim() : 'No rows added yet.';
});

const isInteractive = computed<boolean>(() => !props.disabled && !props.readonly);

const sourceRows = computed<Record<string, unknown>[]>(() => {
    if (!Array.isArray(props.modelValue)) {
        return [];
    }
    return props.modelValue.map((item) => (isPlainObject(item) ? item : {}));
});

function resolveRowDef(row: Record<string, unknown>, index: number): MatrixRowDef | undefined {
    const candidateKey =
        typeof row.key === 'string'
            ? row.key
            : typeof row._rowKey === 'string'
              ? row._rowKey
              : null;
    if (candidateKey !== null) {
        const matched = rowDefs.value.find((def) => def.key === candidateKey);
        if (matched) {
            return matched;
        }
    }
    return rowDefs.value[index];
}

function buildDefaultRow(def?: MatrixRowDef): Record<string, unknown> {
    const next: Record<string, unknown> = {};

    for (const col of columns.value) {
        if (!isSafeKey(col.key)) {
            continue;
        }
        if (col.default !== undefined) {
            next[col.key] = cloneValue(col.default);
        } else if (col.type === 'checkbox') {
            next[col.key] = col.options && col.options.length > 0 ? [] : false;
        } else {
            next[col.key] = null;
        }
    }

    for (const detail of expandableDetailSchema.value) {
        if (!isSafeKey(detail.name)) {
            continue;
        }
        if (!(detail.name in next)) {
            next[detail.name] = detail.default !== undefined ? cloneValue(detail.default) : null;
        }
    }

    if (def?.default) {
        for (const [k, v] of Object.entries(def.default)) {
            if (isSafeKey(k)) {
                next[k] = cloneValue(v);
            }
        }
    }

    return next;
}

const usingPredefinedRowsFallback = computed<boolean>(
    () => sourceRows.value.length === 0 && !allowAddRows.value && rowDefs.value.length > 0,
);

const effectiveRows = computed<Record<string, unknown>[]>(() => {
    if (usingPredefinedRowsFallback.value) {
        return rowDefs.value.map((def) => buildDefaultRow(def));
    }
    return sourceRows.value;
});

watch(
    () => effectiveRows.value.length,
    (len) => {
        const nextKeys = rowKeys.value.slice(0, len);
        while (nextKeys.length < len) {
            nextKeys.push(nextRowKey());
        }
        rowKeys.value = nextKeys;
        if (expandedKeys.value.size > 0) {
            const validKeys = new Set(nextKeys);
            let changed = false;
            const nextExpanded = new Set<string>();
            for (const key of expandedKeys.value) {
                if (validKeys.has(key)) {
                    nextExpanded.add(key);
                } else {
                    changed = true;
                }
            }
            if (changed) {
                expandedKeys.value = nextExpanded;
            }
        }
    },
    { immediate: true },
);

const displayRows = computed(() =>
    effectiveRows.value.map((row, index) => {
        const def = usingPredefinedRowsFallback.value
            ? rowDefs.value[index]
            : resolveRowDef(row, index);
        const key = getRowKey(index);
        const label =
            def?.label ??
            (typeof row.label === 'string' && row.label.trim().length > 0
                ? row.label
                : `Row ${index + 1}`);
        const description = def?.description ?? null;
        const scope: RepeaterRowScope = {
            path: `${concretePath.value}.${index}`,
            index,
            row,
            parent: parentRowScope.value,
        };
        return { key, index, row, label, description, scope };
    }),
);

const canAdd = computed<boolean>(
    () =>
        allowAddRows.value &&
        isInteractive.value &&
        (maxRows.value === null || sourceRows.value.length < maxRows.value),
);

const canRemove = computed<boolean>(
    () => allowAddRows.value && isInteractive.value && sourceRows.value.length > minRows.value,
);

const totalColSpan = computed<number>(
    () =>
        1 +
        columns.value.length +
        (hasExpandableDetail.value ? 1 : 0) +
        (allowAddRows.value ? 1 : 0),
);

const summaryCells = computed(() =>
    columns.value.map((col) => {
        if (!col.summary) {
            return {
                key: col.key,
                summary: null as MatrixSummaryType | null,
                label: '',
                raw: null as number | null,
                formatted: '',
            };
        }
        const raw = computeMatrixSummary(effectiveRows.value, col.key, col.summary);
        return {
            key: col.key,
            summary: col.summary,
            label: SUMMARY_LABELS[col.summary],
            raw,
            formatted: formatMatrixSummary(raw, col.summary, col.summaryFormat),
        };
    }),
);

function getWritableRows(): Record<string, unknown>[] {
    if (sourceRows.value.length > 0) {
        return sourceRows.value.map((row) => cloneValue(row));
    }
    if (usingPredefinedRowsFallback.value) {
        return rowDefs.value.map((def) => buildDefaultRow(def));
    }
    return [];
}

function parseFallbackRowPath(
    path: string,
): { rowIndex: number; relativePath: string | null } | null {
    const prefix = `${concretePath.value}.`;
    if (!path.startsWith(prefix)) {
        return null;
    }
    const match = path.slice(prefix.length).match(/^(\d+)(?:\.(.+))?$/);
    if (!match || match[1] === undefined) {
        return null;
    }
    const rowIndex = Number(match[1]);
    if (!Number.isInteger(rowIndex) || rowIndex < 0 || rowIndex >= rowDefs.value.length) {
        return null;
    }
    return {
        rowIndex,
        relativePath: match[2] ?? null,
    };
}

function createFallbackRuntimeProxy(base: FormBuilderRuntime): FormBuilderRuntime {
    return new Proxy(base, {
        get(target, prop, receiver) {
            if (prop === 'setValue') {
                return (
                    path: string,
                    nextValue: unknown,
                    targetField?: FieldSchema,
                    setOptions?: SetValueOptions,
                ): void => {
                    if (usingPredefinedRowsFallback.value) {
                        const parsed = parseFallbackRowPath(path);
                        if (parsed) {
                            if (!isInteractive.value) {
                                return;
                            }
                            const nextRows = getWritableRows();
                            const targetRow = nextRows[parsed.rowIndex];
                            if (!targetRow) {
                                return;
                            }
                            if (parsed.relativePath !== null) {
                                setByPathMutable(targetRow, parsed.relativePath, nextValue);
                            } else if (isPlainObject(nextValue)) {
                                nextRows[parsed.rowIndex] = cloneValue(nextValue);
                            } else {
                                return;
                            }
                            emit('update:modelValue', nextRows);
                            return;
                        }
                    }
                    target.setValue(path, nextValue, targetField, setOptions);
                };
            }
            if (prop === 'getValue') {
                return (path: string): unknown => {
                    if (usingPredefinedRowsFallback.value) {
                        const parsed = parseFallbackRowPath(path);
                        if (parsed) {
                            const row = effectiveRows.value[parsed.rowIndex];
                            if (!row) {
                                return null;
                            }
                            return parsed.relativePath === null
                                ? row
                                : getByPath(row, parsed.relativePath);
                        }
                    }
                    return target.getValue(path);
                };
            }
            return Reflect.get(target, prop, receiver);
        },
    });
}

const fallbackRuntimeProxy = runtime ? createFallbackRuntimeProxy(runtime) : null;

const MatrixRowScopeProvider = defineComponent({
    name: 'MatrixRowScopeProvider',
    props: {
        scope: {
            type: Object as PropType<RepeaterRowScope>,
            required: true,
        },
    },
    setup(providerProps, { slots }) {
        provideRepeaterRow(() => providerProps.scope);
        if (fallbackRuntimeProxy) {
            provideFormRuntime(fallbackRuntimeProxy);
        }
        return () => slots.default?.();
    },
});

function updateRowCell(rowIndex: number, columnKey: string, value: unknown): void {
    if (!isInteractive.value || !isSafeKey(columnKey)) {
        return;
    }
    const nextRows = getWritableRows();
    const targetRow = nextRows[rowIndex];
    if (!targetRow) {
        return;
    }
    targetRow[columnKey] = value;
    emit('update:modelValue', nextRows);
}

function isColumnDisabled(col: MatrixColumnSchema): boolean {
    return props.disabled || props.readonly || col.disabled === true;
}

function cellDomId(rowIndex: number, colKey: string): string {
    return `${props.id}-r${rowIndex}-${colKey}`;
}

function radioGroupName(rowIndex: number, colIndex: number, colKey: string): string {
    return `${props.id}-r${rowIndex}-c${colIndex}-${colKey}`;
}

function detailPanelId(rowIndex: number): string {
    return `${props.id}-detail-${rowIndex}`;
}

function detailInputId(rowIndex: number, fieldName: string): string {
    return `${props.id}-r${rowIndex}-detail-${fieldName}`;
}

function cellAriaLabel(rowLabel: string, colLabel: string): string {
    return `${rowLabel} — ${colLabel}`;
}

function isRowExpanded(rowKey: string): boolean {
    return expandedKeys.value.has(rowKey);
}

function toggleRowExpanded(rowKey: string): void {
    const next = new Set(expandedKeys.value);
    if (next.has(rowKey)) {
        next.delete(rowKey);
    } else {
        next.add(rowKey);
    }
    expandedKeys.value = next;
}

function isOptionChecked(cellValue: unknown, optionValue: string | number): boolean {
    if (!Array.isArray(cellValue)) {
        return false;
    }
    return cellValue.includes(optionValue);
}

function handleRadioChange(rowIndex: number, col: MatrixColumnSchema, option: OptionItem): void {
    if (isColumnDisabled(col) || option.disabled) {
        return;
    }
    updateRowCell(rowIndex, col.key, option.value);
}

function handleSingleCheckboxChange(rowIndex: number, col: MatrixColumnSchema, event: Event): void {
    if (isColumnDisabled(col)) {
        return;
    }
    const target = event.target as HTMLInputElement;
    updateRowCell(rowIndex, col.key, target.checked);
}

function handleMultiCheckboxChange(
    rowIndex: number,
    col: MatrixColumnSchema,
    option: OptionItem,
    event: Event,
): void {
    if (isColumnDisabled(col) || option.disabled) {
        return;
    }
    const target = event.target as HTMLInputElement;
    const current = effectiveRows.value[rowIndex]?.[col.key];
    const currentList: Array<string | number> = Array.isArray(current)
        ? current.filter((v): v is string | number => typeof v === 'string' || typeof v === 'number')
        : [];
    const exists = currentList.includes(option.value);
    let nextList: Array<string | number>;
    if (target.checked && !exists) {
        nextList = [...currentList, option.value];
    } else if (!target.checked && exists) {
        nextList = currentList.filter((v) => v !== option.value);
    } else {
        return;
    }
    updateRowCell(rowIndex, col.key, nextList);
}

function handleSelectChange(rowIndex: number, col: MatrixColumnSchema, event: Event): void {
    if (isColumnDisabled(col)) {
        return;
    }
    const target = event.target as HTMLSelectElement;
    if (target.value === '') {
        updateRowCell(rowIndex, col.key, null);
        return;
    }
    const matched = (col.options ?? []).find((opt) => String(opt.value) === target.value);
    if (matched?.disabled) {
        return;
    }
    updateRowCell(rowIndex, col.key, matched ? matched.value : target.value);
}

function handleNumberInput(rowIndex: number, col: MatrixColumnSchema, event: Event): void {
    if (props.disabled || props.readonly || col.disabled) {
        return;
    }
    const target = event.target as HTMLInputElement;
    const raw = target.value.trim();
    if (raw === '') {
        updateRowCell(rowIndex, col.key, null);
        return;
    }
    const parsed = Number(raw);
    if (Number.isFinite(parsed)) {
        updateRowCell(rowIndex, col.key, parsed === 0 ? 0 : parsed);
    }
}

function handleTextInput(rowIndex: number, col: MatrixColumnSchema, event: Event): void {
    if (props.disabled || props.readonly || col.disabled) {
        return;
    }
    const target = event.target as HTMLInputElement;
    updateRowCell(rowIndex, col.key, target.value);
}

function handleFallbackDetailInput(rowIndex: number, detailField: FieldSchema, event: Event): void {
    if (!isInteractive.value) {
        return;
    }
    const target = event.target;
    if (target instanceof HTMLInputElement && target.type === 'checkbox') {
        updateRowCell(rowIndex, detailField.name, target.checked);
        return;
    }
    if (target instanceof HTMLInputElement && target.type === 'number') {
        const raw = target.value.trim();
        if (raw === '') {
            updateRowCell(rowIndex, detailField.name, null);
            return;
        }
        const parsed = Number(raw);
        if (Number.isFinite(parsed)) {
            updateRowCell(rowIndex, detailField.name, parsed === 0 ? 0 : parsed);
        }
        return;
    }
    if (
        target instanceof HTMLInputElement ||
        target instanceof HTMLTextAreaElement ||
        target instanceof HTMLSelectElement
    ) {
        if (target instanceof HTMLSelectElement && target.value === '') {
            updateRowCell(rowIndex, detailField.name, null);
            return;
        }
        if (target instanceof HTMLSelectElement) {
            const matched = detailField.options.find((opt) => String(opt.value) === target.value);
            updateRowCell(rowIndex, detailField.name, matched ? matched.value : target.value);
            return;
        }
        updateRowCell(rowIndex, detailField.name, target.value);
    }
}

function getStringCellValue(row: Record<string, unknown>, key: string): string {
    const val = row[key];
    return val === null || val === undefined ? '' : String(val);
}

function getNumberCellValue(row: Record<string, unknown>, key: string): string {
    const val = row[key];
    if (val === null || val === undefined || val === '') {
        return '';
    }
    const parsed = Number(val);
    return Number.isFinite(parsed) ? String(parsed) : '';
}

function focusRowAfterAdd(newIndex: number): void {
    void nextTick(() => {
        if (isUnmounted || !rootRef.value) {
            return;
        }
        const rowEl = rootRef.value.querySelector<HTMLElement>(`[data-matrix-row="${newIndex}"]`);
        const target =
            rowEl?.querySelector<HTMLElement>(
                'input:not([type="hidden"]):not([disabled]), select:not([disabled]), textarea:not([disabled]), button:not([disabled])',
            ) ??
            rootRef.value.querySelector<HTMLButtonElement>(
                'button[data-matrix-action="add"]:not(:disabled)',
            );
        target?.focus();
    });
}

function focusAfterRemove(removedIndex: number, nextLength: number): void {
    void nextTick(() => {
        if (isUnmounted || !rootRef.value) {
            return;
        }
        if (nextLength === 0) {
            rootRef.value
                .querySelector<HTMLButtonElement>('button[data-matrix-action="add"]:not(:disabled)')
                ?.focus();
            return;
        }
        const focusIdx = Math.min(removedIndex, nextLength - 1);
        const rowEl = rootRef.value.querySelector<HTMLElement>(`[data-matrix-row="${focusIdx}"]`);
        const target =
            rowEl?.querySelector<HTMLButtonElement>(
                'button[data-matrix-action="remove"]:not(:disabled)',
            ) ??
            rootRef.value.querySelector<HTMLButtonElement>(
                'button[data-matrix-action="add"]:not(:disabled)',
            );
        target?.focus();
    });
}

function addRow(): void {
    if (!canAdd.value) {
        return;
    }
    const current = sourceRows.value;
    const nextRowDef = rowDefs.value[current.length];
    let nextRow: Record<string, unknown>;
    if (copyDefaultValueFromLastEntry.value && current.length > 0) {
        const lastRow = current[current.length - 1];
        if (lastRow) {
            nextRow = cloneValue(lastRow);
            delete nextRow._rowKey;
            if (!declaredFieldKeys.value.has('key')) {
                delete nextRow.key;
            }
            if (!declaredFieldKeys.value.has('label')) {
                delete nextRow.label;
            }
            if (nextRowDef?.key !== undefined && !declaredFieldKeys.value.has('key')) {
                nextRow.key = nextRowDef.key;
            }
        } else {
            nextRow = buildDefaultRow(nextRowDef);
        }
    } else {
        nextRow = buildDefaultRow(nextRowDef);
    }
    const nextRows = [...current.map((row) => cloneValue(row)), nextRow];
    rowKeys.value = [...rowKeys.value.slice(0, current.length), nextRowKey()];
    emit('update:modelValue', nextRows);
    focusRowAfterAdd(nextRows.length - 1);
}

function removeRow(index: number): void {
    if (!canRemove.value || index < 0 || index >= sourceRows.value.length) {
        return;
    }
    const removedKey = rowKeys.value[index];
    if (removedKey && expandedKeys.value.has(removedKey)) {
        const nextExpanded = new Set(expandedKeys.value);
        nextExpanded.delete(removedKey);
        expandedKeys.value = nextExpanded;
    }
    rowKeys.value = rowKeys.value.filter((_, idx) => idx !== index);
    const nextRows = sourceRows.value
        .filter((_, idx) => idx !== index)
        .map((row) => cloneValue(row));
    emit('update:modelValue', nextRows);

    if (runtime) {
        const { nextErrors, changed } = remapRepeaterErrors(
            runtime.errors.value,
            concretePath.value,
            (oldIdx) => (oldIdx === index ? null : oldIdx > index ? oldIdx - 1 : oldIdx),
        );
        if (changed) {
            runtime.setErrors(nextErrors);
        }
    }

    focusAfterRemove(index, nextRows.length);
}

const cellInputClasses =
    'border-fb-border bg-fb-surface text-fb-foreground placeholder:text-fb-muted focus-visible:ring-fb-ring w-full min-w-24 rounded-[var(--radius-fb-input)] border px-2.5 py-1.5 text-sm motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 disabled:cursor-not-allowed disabled:opacity-60';
const iconButtonClasses =
    'fb-touch-target text-fb-muted hover:bg-fb-surface-muted hover:text-fb-foreground focus-visible:ring-fb-ring inline-flex items-center justify-center rounded-[var(--radius-fb-input)] p-1.5 motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 disabled:cursor-not-allowed disabled:opacity-40';
</script>

<template>
    <FieldWrapper
        :field="field"
        :id="id"
        :errors="errors"
        :warnings="warnings"
        :positive="positiveMessage"
        :info="infoMessage"
        :actionable-errors="actionableErrors"
        :disabled="disabled"
        :readonly="readonly"
        :required="required"
        :loading="loading"
        :use-fieldset="true"
        :hide-chrome="true"
    >
        <template #default="{ describedBy, invalid }">
            <div ref="root" class="space-y-2.5" data-slot="matrix-field">
                <div
                    role="region"
                    tabindex="0"
                    :aria-label="`${field.label || 'Matrix'} table`"
                    :class="
                        cn(
                            'border-fb-border bg-fb-surface focus-visible:ring-fb-ring relative overflow-x-auto rounded-[var(--radius-fb-card)] border focus-visible:outline-none focus-visible:ring-2',
                            invalid && 'border-fb-danger',
                        )
                    "
                    data-matrix-scroll
                >
                    <table
                        class="w-full min-w-full border-collapse text-start text-sm"
                        :aria-describedby="describedBy"
                    >
                        <caption v-if="field.label" class="sr-only">
                            {{ field.label }}
                        </caption>

                        <thead class="border-fb-border bg-fb-surface-muted/60 border-b">
                            <tr>
                                <th
                                    scope="col"
                                    class="text-fb-foreground px-3 py-2.5 text-start text-xs font-semibold"
                                >
                                    {{ rowHeaderLabel }}
                                </th>
                                <th
                                    v-for="col in columns"
                                    :key="col.key"
                                    scope="col"
                                    class="text-fb-foreground px-3 py-2.5 text-start text-xs font-semibold"
                                >
                                    <span>{{ col.label }}</span>
                                    <span
                                        v-if="col.required"
                                        class="text-fb-danger ms-0.5"
                                        aria-hidden="true"
                                    >*</span>
                                    <span v-if="col.required" class="sr-only"> (required)</span>
                                </th>
                                <th
                                    v-if="hasExpandableDetail"
                                    scope="col"
                                    class="relative w-px whitespace-nowrap px-3 py-2.5 text-center text-xs font-semibold"
                                >
                                    <span class="sr-only">Details</span>
                                </th>
                                <th
                                    v-if="allowAddRows"
                                    scope="col"
                                    class="relative w-px whitespace-nowrap px-3 py-2.5 text-end text-xs font-semibold"
                                >
                                    <span class="sr-only">Row actions</span>
                                </th>
                            </tr>
                        </thead>

                        <tbody class="divide-fb-border-subtle divide-y">
                            <tr v-if="displayRows.length === 0" data-matrix-empty>
                                <td
                                    :colspan="totalColSpan"
                                    class="text-fb-muted px-4 py-6 text-center text-sm"
                                >
                                    {{ emptyMessage }}
                                </td>
                            </tr>

                            <template v-for="item in displayRows" :key="item.key">
                                <tr :data-matrix-row="item.index" class="align-middle">
                                    <th
                                        scope="row"
                                        class="text-fb-foreground px-3 py-2.5 text-start text-sm font-medium"
                                    >
                                        <div>{{ item.label }}</div>
                                        <p
                                            v-if="item.description"
                                            class="text-fb-muted text-xs font-normal"
                                        >
                                            {{ item.description }}
                                        </p>
                                    </th>

                                    <td
                                        v-for="(col, colIdx) in columns"
                                        :key="col.key"
                                        class="px-3 py-2"
                                        :data-matrix-cell="`${item.index}:${col.key}`"
                                    >
                                        <div
                                            v-if="col.type === 'radio'"
                                            role="radiogroup"
                                            :aria-label="cellAriaLabel(item.label, col.label)"
                                            class="flex flex-wrap items-center gap-2"
                                        >
                                            <template v-if="col.options && col.options.length > 0">
                                                <label
                                                    v-for="opt in col.options"
                                                    :key="`${typeof opt.value}:${String(opt.value)}`"
                                                    :class="
                                                        cn(
                                                            'fb-touch-target inline-flex cursor-pointer items-center gap-1.5 px-1 text-xs',
                                                            (isColumnDisabled(col) || opt.disabled) &&
                                                                'cursor-not-allowed opacity-60',
                                                        )
                                                    "
                                                >
                                                    <input
                                                        type="radio"
                                                        :name="radioGroupName(item.index, colIdx, col.key)"
                                                        :value="String(opt.value)"
                                                        :checked="item.row[col.key] === opt.value"
                                                        :disabled="isColumnDisabled(col) || opt.disabled"
                                                        :required="Boolean(col.required)"
                                                        class="border-fb-border text-fb-primary focus-visible:ring-fb-ring size-4 focus-visible:outline-none focus-visible:ring-2"
                                                        @change="handleRadioChange(item.index, col, opt)"
                                                        @blur="emit('blur', $event)"
                                                        @focus="emit('focus', $event)"
                                                    />
                                                    <span class="text-fb-foreground">{{ opt.label }}</span>
                                                </label>
                                            </template>
                                            <span v-else class="text-fb-muted text-xs">—</span>
                                        </div>

                                        <div
                                            v-else-if="col.type === 'checkbox' && col.options && col.options.length > 0"
                                            role="group"
                                            :aria-label="cellAriaLabel(item.label, col.label)"
                                            class="flex flex-wrap items-center gap-2"
                                        >
                                            <label
                                                v-for="opt in col.options"
                                                :key="`${typeof opt.value}:${String(opt.value)}`"
                                                :class="
                                                    cn(
                                                        'fb-touch-target inline-flex cursor-pointer items-center gap-1.5 px-1 text-xs',
                                                        (isColumnDisabled(col) || opt.disabled) &&
                                                            'cursor-not-allowed opacity-60',
                                                    )
                                                "
                                            >
                                                <input
                                                    type="checkbox"
                                                    :value="String(opt.value)"
                                                    :checked="isOptionChecked(item.row[col.key], opt.value)"
                                                    :disabled="isColumnDisabled(col) || opt.disabled"
                                                    class="border-fb-border text-fb-primary focus-visible:ring-fb-ring size-4 rounded-[4px] focus-visible:outline-none focus-visible:ring-2"
                                                    @change="handleMultiCheckboxChange(item.index, col, opt, $event)"
                                                    @blur="emit('blur', $event)"
                                                    @focus="emit('focus', $event)"
                                                />
                                                <span class="text-fb-foreground">{{ opt.label }}</span>
                                            </label>
                                        </div>

                                        <div v-else-if="col.type === 'checkbox'" class="flex items-center">
                                            <label
                                                :class="
                                                    cn(
                                                        'fb-touch-target inline-flex cursor-pointer items-center justify-center',
                                                        isColumnDisabled(col) && 'cursor-not-allowed opacity-60',
                                                    )
                                                "
                                            >
                                                <input
                                                    :id="cellDomId(item.index, col.key)"
                                                    type="checkbox"
                                                    :aria-label="cellAriaLabel(item.label, col.label)"
                                                    :checked="Boolean(item.row[col.key])"
                                                    :disabled="isColumnDisabled(col)"
                                                    :required="Boolean(col.required)"
                                                    class="border-fb-border text-fb-primary focus-visible:ring-fb-ring size-4 rounded-[4px] focus-visible:outline-none focus-visible:ring-2"
                                                    @change="handleSingleCheckboxChange(item.index, col, $event)"
                                                    @blur="emit('blur', $event)"
                                                    @focus="emit('focus', $event)"
                                                />
                                            </label>
                                        </div>

                                        <select
                                            v-else-if="col.type === 'select'"
                                            :id="cellDomId(item.index, col.key)"
                                            :aria-label="cellAriaLabel(item.label, col.label)"
                                            :value="getStringCellValue(item.row, col.key)"
                                            :disabled="isColumnDisabled(col)"
                                            :required="Boolean(col.required)"
                                            :class="
                                                cn(
                                                    cellInputClasses,
                                                    'focus-visible:outline-solid focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-fb-ring focus-visible:ring-0',
                                                )
                                            "
                                            @change="handleSelectChange(item.index, col, $event)"
                                            @blur="emit('blur', $event)"
                                            @focus="emit('focus', $event)"
                                        >
                                            <option value="">
                                                {{ col.placeholder || 'Select...' }}
                                            </option>
                                            <option
                                                v-for="opt in col.options ?? []"
                                                :key="`${typeof opt.value}:${String(opt.value)}`"
                                                :value="String(opt.value)"
                                                :disabled="opt.disabled"
                                            >
                                                {{ opt.label }}
                                            </option>
                                        </select>

                                        <input
                                            v-else-if="col.type === 'number'"
                                            :id="cellDomId(item.index, col.key)"
                                            type="number"
                                            :aria-label="cellAriaLabel(item.label, col.label)"
                                            :value="getNumberCellValue(item.row, col.key)"
                                            :min="col.min ?? undefined"
                                            :max="col.max ?? undefined"
                                            :step="col.step ?? undefined"
                                            :placeholder="col.placeholder ?? undefined"
                                            :disabled="disabled || col.disabled === true"
                                            :readonly="readonly"
                                            :required="Boolean(col.required)"
                                            :class="cn(cellInputClasses, 'tabular-nums')"
                                            @input="handleNumberInput(item.index, col, $event)"
                                            @blur="emit('blur', $event)"
                                            @focus="emit('focus', $event)"
                                        />

                                        <input
                                            v-else
                                            :id="cellDomId(item.index, col.key)"
                                            type="text"
                                            :aria-label="cellAriaLabel(item.label, col.label)"
                                            :value="getStringCellValue(item.row, col.key)"
                                            :placeholder="col.placeholder ?? undefined"
                                            :disabled="disabled || col.disabled === true"
                                            :readonly="readonly"
                                            :required="Boolean(col.required)"
                                            :class="cellInputClasses"
                                            @input="handleTextInput(item.index, col, $event)"
                                            @blur="emit('blur', $event)"
                                            @focus="emit('focus', $event)"
                                        />
                                    </td>

                                    <td
                                        v-if="hasExpandableDetail"
                                        class="whitespace-nowrap px-2 py-2 text-center"
                                    >
                                        <button
                                            type="button"
                                            data-matrix-action="toggle-detail"
                                            :aria-expanded="isRowExpanded(item.key)"
                                            :aria-controls="detailPanelId(item.index)"
                                            :aria-label="`${isRowExpanded(item.key) ? 'Collapse' : 'Expand'} details for ${item.label}`"
                                            :class="iconButtonClasses"
                                            @click="toggleRowExpanded(item.key)"
                                        >
                                            <svg
                                                aria-hidden="true"
                                                :class="
                                                    cn(
                                                        'size-4 motion-safe:transition-transform',
                                                        isRowExpanded(item.key) && 'rotate-180',
                                                    )
                                                "
                                                viewBox="0 0 24 24"
                                                fill="none"
                                                stroke="currentColor"
                                                stroke-width="2"
                                                stroke-linecap="round"
                                                stroke-linejoin="round"
                                            >
                                                <path d="m6 9 6 6 6-6" />
                                            </svg>
                                        </button>
                                    </td>

                                    <td
                                        v-if="allowAddRows"
                                        class="whitespace-nowrap px-2 py-2 text-end"
                                    >
                                        <button
                                            type="button"
                                            data-matrix-action="remove"
                                            :disabled="!canRemove"
                                            :aria-label="`Remove ${item.label}`"
                                            :class="cn(iconButtonClasses, 'hover:text-fb-danger')"
                                            @click="removeRow(item.index)"
                                        >
                                            <svg
                                                aria-hidden="true"
                                                class="size-4"
                                                viewBox="0 0 24 24"
                                                fill="none"
                                                stroke="currentColor"
                                                stroke-width="2"
                                                stroke-linecap="round"
                                                stroke-linejoin="round"
                                            >
                                                <path d="M3 6h18M8 6V4h8v2m-9 0 1 14h8l1-14" />
                                            </svg>
                                        </button>
                                    </td>
                                </tr>

                                <tr
                                    v-if="hasExpandableDetail"
                                    v-show="isRowExpanded(item.key)"
                                    :hidden="!isRowExpanded(item.key)"
                                    :data-matrix-detail="item.index"
                                    class="bg-fb-surface-muted/30"
                                >
                                    <td :colspan="totalColSpan" class="px-4 py-3">
                                        <div
                                            :id="detailPanelId(item.index)"
                                            role="region"
                                            :aria-label="`Details for ${item.label}`"
                                            class="grid grid-cols-12 gap-3"
                                        >
                                            <MatrixRowScopeProvider v-if="runtime" :scope="item.scope">
                                                <FormNode
                                                    v-for="detailNode in expandableDetailSchema"
                                                    :key="detailNode.path || detailNode.name"
                                                    :node="detailNode"
                                                    :row-scope="item.scope"
                                                    :parent-visible="true"
                                                    :parent-disabled="disabled"
                                                    :parent-readonly="readonly"
                                                />
                                            </MatrixRowScopeProvider>

                                            <template v-else>
                                                <div
                                                    v-for="detailField in expandableDetailSchema"
                                                    :key="detailField.path || detailField.name"
                                                    class="col-span-12 space-y-1 sm:col-span-6"
                                                >
                                                    <label
                                                        v-if="detailField.component === 'checkbox'"
                                                        :for="detailInputId(item.index, detailField.name)"
                                                        :class="
                                                            cn(
                                                                'fb-touch-target text-fb-foreground inline-flex cursor-pointer items-center gap-2 text-xs font-medium',
                                                                (disabled || readonly || detailField.disabled || detailField.readonly) &&
                                                                    'cursor-not-allowed opacity-60',
                                                            )
                                                        "
                                                    >
                                                        <input
                                                            :id="detailInputId(item.index, detailField.name)"
                                                            type="checkbox"
                                                            :checked="Boolean(item.row[detailField.name])"
                                                            :disabled="disabled || readonly || detailField.disabled || detailField.readonly"
                                                            :required="detailField.required"
                                                            class="border-fb-border text-fb-primary focus-visible:ring-fb-ring size-4 rounded-[4px] focus-visible:outline-none focus-visible:ring-2"
                                                            @change="handleFallbackDetailInput(item.index, detailField, $event)"
                                                        />
                                                        <span>
                                                            {{ detailField.label }}
                                                            <span
                                                                v-if="detailField.required"
                                                                aria-hidden="true"
                                                                class="text-fb-danger ms-0.5"
                                                            >*</span>
                                                        </span>
                                                    </label>

                                                    <template v-else>
                                                        <label
                                                            :for="detailInputId(item.index, detailField.name)"
                                                            class="text-fb-foreground block text-xs font-medium"
                                                        >
                                                            {{ detailField.label }}
                                                            <span
                                                                v-if="detailField.required"
                                                                aria-hidden="true"
                                                                class="text-fb-danger ms-0.5"
                                                            >*</span>
                                                        </label>

                                                        <textarea
                                                            v-if="detailField.component === 'textarea'"
                                                            :id="detailInputId(item.index, detailField.name)"
                                                            :value="getStringCellValue(item.row, detailField.name)"
                                                            :placeholder="detailField.placeholder ?? undefined"
                                                            :disabled="disabled || detailField.disabled"
                                                            :readonly="readonly || detailField.readonly"
                                                            :required="detailField.required"
                                                            rows="2"
                                                            :class="cellInputClasses"
                                                            @input="handleFallbackDetailInput(item.index, detailField, $event)"
                                                        />
                                                        <select
                                                            v-else-if="detailField.component === 'select'"
                                                            :id="detailInputId(item.index, detailField.name)"
                                                            :value="getStringCellValue(item.row, detailField.name)"
                                                            :disabled="disabled || readonly || detailField.disabled || detailField.readonly"
                                                            :required="detailField.required"
                                                            :class="
                                                                cn(
                                                                    cellInputClasses,
                                                                    'focus-visible:outline-solid focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-fb-ring focus-visible:ring-0',
                                                                )
                                                            "
                                                            @change="handleFallbackDetailInput(item.index, detailField, $event)"
                                                        >
                                                            <option value="">
                                                                {{ detailField.placeholder || 'Select...' }}
                                                            </option>
                                                            <option
                                                                v-for="opt in detailField.options"
                                                                :key="`${typeof opt.value}:${String(opt.value)}`"
                                                                :value="String(opt.value)"
                                                                :disabled="opt.disabled"
                                                            >
                                                                {{ opt.label }}
                                                            </option>
                                                        </select>
                                                        <input
                                                            v-else-if="detailField.component === 'number'"
                                                            :id="detailInputId(item.index, detailField.name)"
                                                            type="number"
                                                            :value="getNumberCellValue(item.row, detailField.name)"
                                                            :placeholder="detailField.placeholder ?? undefined"
                                                            :disabled="disabled || detailField.disabled"
                                                            :readonly="readonly || detailField.readonly"
                                                            :required="detailField.required"
                                                            :class="cn(cellInputClasses, 'tabular-nums')"
                                                            @input="handleFallbackDetailInput(item.index, detailField, $event)"
                                                        />
                                                        <input
                                                            v-else
                                                            :id="detailInputId(item.index, detailField.name)"
                                                            type="text"
                                                            :value="getStringCellValue(item.row, detailField.name)"
                                                            :placeholder="detailField.placeholder ?? undefined"
                                                            :disabled="disabled || detailField.disabled"
                                                            :readonly="readonly || detailField.readonly"
                                                            :required="detailField.required"
                                                            :class="cellInputClasses"
                                                            @input="handleFallbackDetailInput(item.index, detailField, $event)"
                                                        />
                                                    </template>
                                                </div>
                                            </template>
                                        </div>
                                    </td>
                                </tr>
                            </template>
                        </tbody>

                        <tfoot
                            v-if="hasAnySummary"
                            class="border-fb-border bg-fb-surface-muted/60 border-t"
                        >
                            <tr>
                                <th
                                    scope="row"
                                    class="text-fb-foreground px-3 py-2.5 text-start text-xs font-semibold"
                                >
                                    Summary
                                </th>
                                <td
                                    v-for="summaryCell in summaryCells"
                                    :key="summaryCell.key"
                                    :data-matrix-summary="summaryCell.key"
                                    :data-matrix-summary-type="summaryCell.summary ?? undefined"
                                    class="text-fb-foreground px-3 py-2.5 text-start text-xs font-semibold tabular-nums"
                                >
                                    <template v-if="summaryCell.summary">
                                        <span class="text-fb-muted me-1 font-normal">
                                            {{ summaryCell.label }}:
                                        </span>
                                        <span data-matrix-summary-value>{{ summaryCell.formatted }}</span>
                                    </template>
                                </td>
                                <td v-if="hasExpandableDetail" />
                                <td v-if="allowAddRows" />
                            </tr>
                        </tfoot>
                    </table>
                </div>

                <div v-if="allowAddRows" class="flex items-center justify-between gap-2">
                    <button
                        type="button"
                        data-matrix-action="add"
                        :disabled="!canAdd"
                        :class="
                            cn(
                                'fb-touch-target inline-flex items-center gap-1.5 rounded-[var(--radius-fb-input)] px-3 py-1.5 text-xs font-medium motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50',
                                ACTION_VARIANT_CLASSES.outline,
                            )
                        "
                        @click="addRow"
                    >
                        <svg
                            aria-hidden="true"
                            class="size-3.5"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            stroke-width="2"
                            stroke-linecap="round"
                        >
                            <path d="M12 5v14M5 12h14" />
                        </svg>
                        <span>{{ addRowLabel }}</span>
                    </button>
                    <p v-if="maxRows !== null" class="text-fb-muted text-xs tabular-nums">
                        {{ sourceRows.length }} / {{ maxRows }}
                    </p>
                </div>
            </div>
        </template>
    </FieldWrapper>
</template>
