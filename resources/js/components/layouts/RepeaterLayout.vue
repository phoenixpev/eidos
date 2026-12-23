<script setup lang="ts">
import {
    AccordionContent,
    AccordionHeader,
    AccordionItem,
    AccordionRoot,
    AccordionTrigger,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogOverlay,
    AlertDialogPortal,
    AlertDialogRoot,
    AlertDialogTitle,
} from 'reka-ui';
import {
    computed,
    defineComponent,
    getCurrentInstance,
    inject,
    nextTick,
    onBeforeUnmount,
    ref,
    shallowRef,
    toRaw,
    useTemplateRef,
    watch,
    type InjectionKey,
    type PropType,
} from 'vue';
import {
    provideRepeaterRow,
    useFormBuilderRegistry,
    useFormRuntime,
    useNextHeadingLevel,
    useRepeaterRow,
} from '../../composables/context';
import { useRepeaterCount } from '../../composables/useRepeaterCount';
import { cn } from '../../engine/cn';
import { CSV_MAX_INPUT_BYTES, mapCsvToRepeaterRows } from '../../engine/csvImport';
import {
    cloneValue,
    collectFieldNodes,
    deepEqual,
    getByPath,
    isPlainObject,
    isSafeKey,
    remapRepeaterErrors,
    resolveFieldModelPath,
    setByPathMutable,
} from '../../engine/path';
import {
    ACTION_VARIANT_CLASSES,
    DENSITY_CLASSES,
    THEME_PRESET_CLASSES,
    resolveGapClass,
    resolveGridColsClass,
} from '../../engine/theme';
import { DATA_SLOT, REPEATER_COMPONENTS } from '../../registry/constants';
import type {
    ContainerSchema,
    FieldSchema,
    FieldValueSource,
    RepeaterCountFrom,
    RepeaterRowScope,
    SchemaNode,
} from '../../types';
import FormNode from '../core/FormNode.vue';
import { FORM_VIEW_MODE_KEY } from '../core/FormProvider.vue';

const FORM_MODAL_DEPTH_KEY: InjectionKey<number> = Symbol.for('eidos:form-builder:modal-depth');

function findFieldLabelByPath(nodes: readonly SchemaNode[], targetPath: string): string | null {
    for (const node of nodes) {
        if (node.nodeType === 'field') {
            if (node.path === targetPath || node.name === targetPath) {
                return node.label;
            }
        } else if (node.nodeType === 'container') {
            const match = findFieldLabelByPath(node.children, targetPath);
            if (match !== null) {
                return match;
            }
        }
    }
    return null;
}

const RepeaterRowProvider = defineComponent({
    name: 'RepeaterRowProvider',
    props: {
        scope: {
            type: Object as PropType<RepeaterRowScope>,
            required: true,
        },
    },
    setup(providerProps, { slots }) {
        provideRepeaterRow(() => providerProps.scope);
        return () => slots.default?.();
    },
});

const props = withDefaults(
    defineProps<{
        node: ContainerSchema;
        parentVisible?: boolean;
        parentDisabled?: boolean;
        parentReadonly?: boolean;
        rowScope?: RepeaterRowScope | null;
    }>(),
    {
        parentVisible: true,
        parentDisabled: false,
        parentReadonly: false,
        rowScope: undefined,
    },
);

const runtime = useFormRuntime();
const registry = useFormBuilderRegistry();
const injectedRowScope = useRepeaterRow();
const headingLevel = useNextHeadingLevel();
const rootRef = useTemplateRef<HTMLDivElement>('root');
const csvFileInputRef = useTemplateRef<HTMLInputElement>('csvFileInput');
const isViewMode = inject(
    FORM_VIEW_MODE_KEY,
    computed(() => false),
);

const effectiveParentScope = computed<RepeaterRowScope | null>(() => {
    return props.rowScope !== undefined ? props.rowScope : injectedRowScope.value;
});

const repeaterPath = computed<string>(() =>
    resolveFieldModelPath(props.node.path, effectiveParentScope.value),
);

const containerState = computed(() =>
    runtime.getContainerState(
        props.node,
        effectiveParentScope.value,
        props.parentVisible,
        props.parentDisabled,
        props.parentReadonly,
    ),
);

const compositeErrors = computed<string[]>(() => runtime.getCompositeErrors(repeaterPath.value));

const rows = computed<Record<string, unknown>[]>(() => {
    const raw = runtime.getValue(repeaterPath.value);
    if (!Array.isArray(raw)) {
        return [];
    }
    return raw.map((item) => (isPlainObject(item) ? item : {}));
});

const rowKeyMap = new WeakMap<object, string>();
let rowKeyCounter = 0;

function getRowKey(row: Record<string, unknown>): string {
    const raw = toRaw(row);
    const existing = rowKeyMap.get(raw);
    if (existing) {
        return existing;
    }
    rowKeyCounter += 1;
    const key = `row-${rowKeyCounter}`;
    rowKeyMap.set(raw, key);
    return key;
}

const minItems = computed<number>(() => {
    const raw = props.node.props.minItems;
    return typeof raw === 'number' && Number.isFinite(raw) && raw >= 0 ? Math.floor(raw) : 0;
});

const maxItems = computed<number | null>(() => {
    const raw = props.node.props.maxItems;
    return typeof raw === 'number' && Number.isFinite(raw) && raw >= 0 ? Math.floor(raw) : null;
});

const addLabel = computed<string>(() => {
    return typeof props.node.props.addLabel === 'string' && props.node.props.addLabel.length > 0
        ? props.node.props.addLabel
        : 'Add item';
});

const emptyMessage = computed<string>(() => {
    const raw = props.node.props.emptyMessage ?? props.node.props.emptyState;
    return typeof raw === 'string' && raw.length > 0 ? raw : 'No items added yet.';
});

const isCollapsible = computed<boolean>(
    () => props.node.props.collapsible === true && !isViewMode.value,
);
const isCloneable = computed<boolean>(() => props.node.props.cloneable === true);
const isReorderable = computed<boolean>(() => props.node.props.reorderable !== false);
const isCsvImportable = computed<boolean>(() => props.node.props.csvImportable === true);
const csvMaxRows = computed<number | null>(() => {
    const raw = props.node.props.csvMaxRows;
    return typeof raw === 'number' && Number.isFinite(raw) && raw > 0 ? Math.floor(raw) : null;
});
const csvChildFields = computed<FieldSchema[]>(() =>
    collectFieldNodes(props.node.children, { includeRepeaters: false }),
);
const csvStatusMessage = shallowRef<string>('');
const csvStatusIsError = shallowRef<boolean>(false);
let isUnmounted = false;

onBeforeUnmount(() => {
    isUnmounted = true;
});

const defaultCollapsed = computed<boolean>(() => props.node.props.defaultCollapsed === true);
const titleField = computed<string | null>(() => {
    const raw = props.node.props.itemLabel ?? props.node.props.titleField;
    return typeof raw === 'string' && raw.length > 0 ? raw : null;
});

const expandedKeys = ref<string[]>([]);

const preset = computed(() => runtime.schema.value.ui.theme);
const density = computed(() => runtime.schema.value.ui.density);
const headingTag = computed<string>(() => `h${headingLevel.value}`);
const itemHeadingTag = computed<string>(() => `h${Math.min(6, headingLevel.value + 1)}`);

const isInteractive = computed<boolean>(
    () => !containerState.value.disabled && !containerState.value.readonly && !isViewMode.value,
);

const countFromConfig = computed<RepeaterCountFrom | null>(() => {
    const raw = props.node.countFrom ?? props.node.props.countFrom;
    if (!raw || typeof raw !== 'object' || Array.isArray(raw)) {
        return null;
    }
    const rec = raw as Record<string, unknown>;
    if (typeof rec.field !== 'string' || rec.field.trim().length === 0) {
        return null;
    }
    return {
        field: rec.field.trim(),
        shrink: rec.shrink === 'silent' ? 'silent' : 'confirm_if_filled',
        debounceMs:
            typeof rec.debounceMs === 'number' && Number.isFinite(rec.debounceMs)
                ? rec.debounceMs
                : 600,
    };
});
const hasCountFrom = computed<boolean>(() => countFromConfig.value !== null);

const countSourcePath = computed<string | null>(() => {
    const cfg = countFromConfig.value;
    if (!cfg) {
        return null;
    }
    return resolveFieldModelPath(cfg.field, effectiveParentScope.value);
});

const countSourceLabel = computed<string>(() => {
    const cfg = countFromConfig.value;
    if (!cfg) {
        return '';
    }
    const resolvedPath = countSourcePath.value ?? cfg.field;
    return (
        findFieldLabelByPath(runtime.schema.value.schema, resolvedPath) ??
        findFieldLabelByPath(runtime.schema.value.schema, cfg.field) ??
        cfg.field
    );
});

const canAdd = computed<boolean>(
    () =>
        isInteractive.value &&
        !hasCountFrom.value &&
        (maxItems.value === null || rows.value.length < maxItems.value),
);
const canRemove = computed<boolean>(
    () => isInteractive.value && !hasCountFrom.value && rows.value.length > minItems.value,
);

const repeaterCount = useRepeaterCount({
    path: repeaterPath,
    config: countFromConfig,
    sourceValue: () => (countSourcePath.value ? runtime.getValue(countSourcePath.value) : null),
    setSource: (nextVal) => {
        if (countSourcePath.value) {
            runtime.setValue(countSourcePath.value, nextVal, undefined, { source: 'system' });
        }
    },
    rows: () => rows.value,
    setRows: (nextRows, meta) => {
        const prevRows = rows.value;
        const prevLen = prevRows.length;
        if (isCollapsible.value) {
            const expandedSet = new Set(expandedKeys.value);
            const nextExpanded: string[] = [];
            const minLen = Math.min(prevLen, nextRows.length);
            for (let i = 0; i < minLen; i += 1) {
                const prevRow = prevRows[i];
                const nextRow = nextRows[i];
                if (prevRow && nextRow && expandedSet.has(getRowKey(prevRow))) {
                    nextExpanded.push(getRowKey(nextRow));
                }
            }
            if (nextRows.length > prevLen && !defaultCollapsed.value) {
                for (let i = prevLen; i < nextRows.length; i += 1) {
                    const addedRow = nextRows[i];
                    if (addedRow) {
                        nextExpanded.push(getRowKey(addedRow));
                    }
                }
            }
            expandedKeys.value = nextExpanded;
        }
        commitRows(nextRows, meta?.source);
        if (nextRows.length < prevLen) {
            applyRemappedErrors((oldIdx) => (oldIdx >= nextRows.length ? null : oldIdx));
        }
    },
    minItems,
    maxItems,
    visible: () => containerState.value.visible && !isViewMode.value,
    sourceLabel: countSourceLabel,
    createDefaultRow: () => buildDefaultRow(props.node.children),
    getItemLabel: (row, index) => {
        const custom = titleField.value ? getByPath(row, titleField.value) : null;
        return typeof custom === 'string' && custom.trim().length > 0
            ? custom
            : `Item ${index + 1}`;
    },
    history: {
        recordImmediate: runtime.history?.recordImmediate,
        runBatched: runtime.history?.runBatched,
    },
});

const pendingShrink = computed(() => repeaterCount.pendingShrink.value);
const hydrationExcess = computed(() => repeaterCount.hydrationExcess.value);
const keepButtonRef = useTemplateRef<HTMLButtonElement>('keepButton');
const parentModalDepth = getCurrentInstance() ? inject(FORM_MODAL_DEPTH_KEY, 0) : 0;
const shrinkModalZIndexStyle = computed(() => ({ zIndex: 50 + parentModalDepth * 10 }));
let shrinkReturnFocusEl: HTMLElement | null = null;

function findCountSourceControl(): HTMLElement | null {
    const sourcePath = countSourcePath.value;
    const rootEl = rootRef.value;
    if (!sourcePath || !rootEl || typeof document === 'undefined') {
        return null;
    }
    const scope = rootEl.closest('form') ?? rootEl.ownerDocument ?? document;
    const matches = scope.querySelectorAll<HTMLElement>('[name]');
    for (const el of matches) {
        if (el instanceof HTMLInputElement && el.type === 'hidden') {
            continue;
        }
        if (el.getAttribute('name') === sourcePath && !el.hasAttribute('disabled')) {
            return el;
        }
    }
    return null;
}

watch(
    pendingShrink,
    (next, prev) => {
        if (next !== null && prev === null && typeof document !== 'undefined') {
            const active = document.activeElement;
            shrinkReturnFocusEl =
                active instanceof HTMLElement &&
                active !== document.body &&
                active !== document.documentElement
                    ? active
                    : findCountSourceControl();
        }
    },
    { flush: 'sync' },
);

function handleShrinkKeep(): void {
    repeaterCount.cancelShrink();
}

function handleShrinkConfirm(): void {
    repeaterCount.confirmShrink();
}

function handleShrinkOpenChange(nextOpen: boolean): void {
    if (!nextOpen && pendingShrink.value !== null) {
        repeaterCount.cancelShrink();
    }
}

function handleShrinkOpenAutoFocus(event: Event): void {
    event.preventDefault();
    void nextTick(() => {
        keepButtonRef.value?.focus();
    });
}

function handleShrinkCloseAutoFocus(event: Event): void {
    const captured = shrinkReturnFocusEl;
    shrinkReturnFocusEl = null;
    const sourceEl = findCountSourceControl();
    const preferred =
        sourceEl && sourceEl.isConnected
            ? sourceEl
            : captured && captured.isConnected
              ? captured
              : null;

    if (preferred) {
        event.preventDefault();
        preferred.focus();
        return;
    }

    const rootEl = rootRef.value;
    if (!rootEl) {
        return;
    }
    event.preventDefault();
    const firstRowControl = rootEl.querySelector<HTMLElement>(
        '[data-repeater-index="0"] input:not([type="hidden"]):not([disabled]), [data-repeater-index="0"] select:not([disabled]), [data-repeater-index="0"] textarea:not([disabled])',
    );
    if (firstRowControl) {
        firstRowControl.focus();
        return;
    }
    if (!rootEl.hasAttribute('tabindex')) {
        rootEl.setAttribute('tabindex', '-1');
    }
    rootEl.focus();
}

watch(
    [rootRef, countSourcePath],
    ([rootEl, sourcePath], _prev, onCleanup) => {
        if (!rootEl || !sourcePath || typeof document === 'undefined') {
            return;
        }
        const targetContainer: EventTarget = rootEl.closest('form') ?? rootEl.ownerDocument ?? document;
        const handleFocusOut = (event: Event): void => {
            const target = event.target;
            if (target instanceof Element && target.getAttribute('name') === sourcePath) {
                repeaterCount.onSourceBlur();
            }
        };
        targetContainer.addEventListener('focusout', handleFocusOut);
        onCleanup(() => {
            targetContainer.removeEventListener('focusout', handleFocusOut);
        });
    },
    { immediate: true },
);

const columns = computed<number>(() => {
    const raw = props.node.props.columns;
    return typeof raw === 'number' && Number.isFinite(raw) ? raw : runtime.schema.value.ui.columns;
});

const gap = computed<number>(() => {
    const raw = props.node.props.gap;
    return typeof raw === 'number' && Number.isFinite(raw) ? raw : runtime.schema.value.ui.gap;
});

const bodyGridClasses = computed<string>(() =>
    cn('grid', resolveGridColsClass(columns.value), resolveGapClass(gap.value)),
);

const plusIcon = computed(() => registry.resolveIcon('plus'));
const trashIcon = computed(() => registry.resolveIcon('trash-2'));
const copyIcon = computed(() => registry.resolveIcon('copy'));
const arrowUpIcon = computed(() => registry.resolveIcon('arrow-up'));
const arrowDownIcon = computed(() => registry.resolveIcon('arrow-down'));
const chevronIcon = computed(() => registry.resolveIcon('chevron-down'));

function buildDefaultRow(nodes: SchemaNode[]): Record<string, unknown> {
    const row: Record<string, unknown> = {};

    const walk = (list: SchemaNode[]): void => {
        for (const child of list) {
            if (child.nodeType === 'display') {
                continue;
            }
            if (child.nodeType === 'container') {
                if (REPEATER_COMPONENTS.has(child.component)) {
                    const rel = stripRepeaterPrefix(child.path);
                    setByPathMutable(row, rel, []);
                    continue;
                }
                walk(child.children);
                continue;
            }
            const rel = stripRepeaterPrefix(child.path);
            setByPathMutable(
                row,
                rel,
                child.default !== undefined ? cloneValue(child.default) : null,
            );
        }
    };

    walk(nodes);
    return row;
}

function stripRepeaterPrefix(fieldPath: string): string {
    if (fieldPath.startsWith('$.')) {
        return fieldPath.slice(2);
    }
    const base = props.node.path;
    if (base && fieldPath.startsWith(`${base}.`)) {
        return fieldPath.slice(base.length + 1);
    }
    if (props.node.name && fieldPath.startsWith(`${props.node.name}.`)) {
        return fieldPath.slice(props.node.name.length + 1);
    }
    return fieldPath;
}

const rowItems = computed(() =>
    rows.value.map((row, index) => {
        const key = getRowKey(row);
        const itemPath = `${repeaterPath.value}.${index}`;
        const scope: RepeaterRowScope = {
            path: itemPath,
            index,
            row,
            parent: effectiveParentScope.value,
        };
        const errorCount = runtime.getErrorCountForPath(itemPath);
        const initialRow = getByPath(runtime.initialValues.value as Record<string, unknown>, itemPath);
        const isDirty = !deepEqual(row, initialRow);
        const customTitle = titleField.value ? getByPath(row, titleField.value) : null;
        const label =
            typeof customTitle === 'string' && customTitle.trim().length > 0
                ? customTitle
                : `Item ${index + 1}`;
        return { key, index, row, scope, errorCount, isDirty, label };
    }),
);

// Expand existing items by default unless defaultCollapsed is set
if (isCollapsible.value && !defaultCollapsed.value && rowItems.value.length > 0) {
    expandedKeys.value = rowItems.value.map((item) => item.key);
}

function applyRemappedErrors(mapIndex: (oldIndex: number) => number | null): void {
    const { nextErrors, changed } = remapRepeaterErrors(
        runtime.errors.value,
        repeaterPath.value,
        mapIndex,
    );
    if (changed) {
        runtime.setErrors(nextErrors);
    }
}

function restoreFocusAfterMove(targetIndex: number, preferred: 'move-up' | 'move-down'): void {
    void nextTick(() => {
        const rowEl = rootRef.value?.querySelector<HTMLElement>(
            `[data-repeater-index="${targetIndex}"]`,
        );
        if (!rowEl) {
            return;
        }
        const alt = preferred === 'move-up' ? 'move-down' : 'move-up';
        const target =
            rowEl.querySelector<HTMLButtonElement>(
                `button[data-repeater-action="${preferred}"]:not(:disabled)`,
            ) ??
            rowEl.querySelector<HTMLButtonElement>(
                `button[data-repeater-action="${alt}"]:not(:disabled)`,
            ) ??
            rowEl.querySelector<HTMLButtonElement>(
                'button[data-repeater-action="remove"]:not(:disabled)',
            );
        target?.focus();
    });
}

function restoreFocusAfterRemove(removedIndex: number, nextLength: number): void {
    void nextTick(() => {
        if (!rootRef.value) {
            return;
        }
        if (nextLength === 0) {
            rootRef.value
                .querySelector<HTMLButtonElement>('button[data-repeater-action="add"]:not(:disabled)')
                ?.focus();
            return;
        }
        const focusIdx = Math.min(removedIndex, nextLength - 1);
        const rowEl = rootRef.value.querySelector<HTMLElement>(
            `[data-repeater-index="${focusIdx}"]`,
        );
        const target =
            rowEl?.querySelector<HTMLButtonElement>(
                'button[data-repeater-action="remove"]:not(:disabled)',
            ) ??
            rowEl?.querySelector<HTMLElement>(
                'input:not([type="hidden"]):not([disabled]), select:not([disabled]), textarea:not([disabled])',
            ) ??
            rootRef.value.querySelector<HTMLButtonElement>(
                'button[data-repeater-action="add"]:not(:disabled)',
            );
        target?.focus();
    });
}

function commitRows(nextRows: Record<string, unknown>[], source?: FieldValueSource): void {
    runtime.setValue(repeaterPath.value, nextRows, undefined, source ? { source } : undefined);
}

function getRemainingCsvRowCapacity(): number | null {
    const remaining =
        maxItems.value !== null ? Math.max(0, maxItems.value - rows.value.length) : null;
    if (remaining !== null && csvMaxRows.value !== null) {
        return Math.min(remaining, csvMaxRows.value);
    }
    return remaining ?? csvMaxRows.value;
}

function formatCsvImportError(errorCode: string | null): string {
    switch (errorCode) {
        case 'input_too_large':
            return 'CSV import failed: input exceeds the 1 MB size limit.';
        case 'formula_injection_blocked':
            return 'CSV import blocked because a cell contained a formula expression.';
        case 'too_many_rows':
            return 'CSV import failed: too many rows.';
        case 'too_many_columns':
            return 'CSV import failed: too many columns.';
        case 'too_many_cells':
            return 'CSV import failed: too many cells.';
        case 'cell_too_large':
            return 'CSV import failed: a cell exceeded the maximum allowed length.';
        case 'unterminated_quote':
        case 'invalid_quote_sequence':
            return 'CSV import failed: invalid CSV quoting.';
        default:
            return 'CSV import failed. Please check the file format.';
    }
}

function buildImportedRow(mapped: Record<string, unknown>): Record<string, unknown> {
    const base = buildDefaultRow(props.node.children);
    for (const [key, value] of Object.entries(mapped)) {
        if (isSafeKey(key)) {
            base[key] = value;
        }
    }
    return base;
}

function applyCsvImportText(text: string): void {
    if (!isInteractive.value || !isCsvImportable.value) {
        return;
    }

    const capacity = getRemainingCsvRowCapacity();
    if (capacity === 0) {
        csvStatusIsError.value = true;
        csvStatusMessage.value = 'Cannot import rows because the maximum item limit has been reached.';
        return;
    }

    const result = mapCsvToRepeaterRows(text, csvChildFields.value, {
        maxItems: capacity,
    });

    if (!result.ok) {
        csvStatusIsError.value = true;
        csvStatusMessage.value = formatCsvImportError(result.error);
        return;
    }

    if (result.rows.length === 0) {
        csvStatusIsError.value = false;
        csvStatusMessage.value = 'No rows found to import.';
        return;
    }

    const appended = result.rows.map(buildImportedRow);
    const nextRows = [...rows.value, ...appended];
    if (isCollapsible.value) {
        expandedKeys.value = [...expandedKeys.value, ...appended.map(getRowKey)];
    }

    // Flush any pending edit before the import and commit the imported rows as one undoable step.
    runtime.history.recordImmediate();
    commitRows(nextRows);
    runtime.history.recordImmediate();

    const formulaWarnings = result.warnings.filter((w) => w.code === 'formula_sanitized').length;
    const parts: string[] = [
        `Imported ${appended.length} ${appended.length === 1 ? 'row' : 'rows'}.`,
    ];
    if (result.truncatedCount > 0) {
        parts.push(
            `${result.truncatedCount} ${result.truncatedCount === 1 ? 'row was' : 'rows were'} skipped due to the row limit.`,
        );
    }
    if (formulaWarnings > 0) {
        parts.push(
            `Sanitized ${formulaWarnings} potential formula ${formulaWarnings === 1 ? 'cell' : 'cells'}.`,
        );
    }
    csvStatusIsError.value = false;
    csvStatusMessage.value = parts.join(' ');
}

function triggerCsvFileDialog(): void {
    if (!canAdd.value || !isCsvImportable.value) {
        return;
    }
    csvFileInputRef.value?.click();
}

async function handleCsvFileChange(event: Event): Promise<void> {
    const input = event.target;
    if (!(input instanceof HTMLInputElement)) {
        return;
    }
    const file = input.files?.[0];
    input.value = '';
    if (!file || !isInteractive.value || !isCsvImportable.value) {
        return;
    }
    if (file.size > CSV_MAX_INPUT_BYTES) {
        csvStatusIsError.value = true;
        csvStatusMessage.value = 'CSV import failed: file exceeds the 1 MB size limit.';
        return;
    }
    try {
        const text = await file.text();
        if (isUnmounted) {
            return;
        }
        applyCsvImportText(text);
    } catch {
        if (!isUnmounted) {
            csvStatusIsError.value = true;
            csvStatusMessage.value = 'CSV import failed: could not read the selected file.';
        }
    }
}

function handlePaste(event: ClipboardEvent): void {
    if (!isCsvImportable.value || !isInteractive.value) {
        return;
    }
    if (event.target instanceof HTMLInputElement && event.target.type === 'file') {
        return;
    }
    if (
        event.target instanceof HTMLTextAreaElement ||
        (event.target instanceof HTMLElement && event.target.isContentEditable)
    ) {
        return;
    }
    const text = event.clipboardData?.getData('text/plain') ?? '';
    if (!text || (!text.includes('\t') && !text.includes('\n') && !text.includes('\r'))) {
        return;
    }
    event.preventDefault();
    applyCsvImportText(text);
}

function restoreFocusAfterAdd(newIndex: number): void {
    void nextTick(() => {
        if (!rootRef.value) {
            return;
        }
        const rowEl = rootRef.value.querySelector<HTMLElement>(
            `[data-repeater-index="${newIndex}"]`,
        );
        const target =
            rowEl?.querySelector<HTMLElement>(
                '[data-slot="field-input"]:not([disabled]):not([tabindex="-1"]):not(.sr-only), input:not([type="hidden"]):not([disabled]):not([tabindex="-1"]):not(.sr-only), select:not([disabled]):not([tabindex="-1"]):not(.sr-only), textarea:not([disabled]):not([tabindex="-1"]):not(.sr-only)',
            ) ??
            rootRef.value.querySelector<HTMLButtonElement>(
                'button[data-repeater-action="add"]:not(:disabled)',
            ) ??
            rowEl?.querySelector<HTMLButtonElement>(
                'button[data-repeater-action="remove"]:not(:disabled)',
            );
        target?.focus();
    });
}

function addItem(): void {
    if (!canAdd.value) {
        return;
    }
    const newRow = buildDefaultRow(props.node.children);
    const key = getRowKey(newRow);
    const nextRows = [...rows.value, newRow];
    if (isCollapsible.value) {
        expandedKeys.value = [...expandedKeys.value, key];
    }
    commitRows(nextRows);
    restoreFocusAfterAdd(nextRows.length - 1);
}

function removeItem(index: number): void {
    if (!canRemove.value) {
        return;
    }
    const target = rows.value[index];
    const targetKey = target ? getRowKey(target) : null;
    const nextRows = rows.value.filter((_, idx) => idx !== index);
    if (targetKey) {
        expandedKeys.value = expandedKeys.value.filter((key) => key !== targetKey);
    }
    commitRows(nextRows);
    applyRemappedErrors((oldIdx) =>
        oldIdx === index ? null : oldIdx > index ? oldIdx - 1 : oldIdx,
    );
    restoreFocusAfterRemove(index, nextRows.length);
}

function cloneItem(index: number): void {
    if (!canAdd.value || !isCloneable.value) {
        return;
    }
    const source = rows.value[index];
    if (!source) {
        return;
    }
    const cloned = cloneValue(source);
    const key = getRowKey(cloned);
    const nextRows = [...rows.value];
    const newIndex = index + 1;
    nextRows.splice(newIndex, 0, cloned);
    if (isCollapsible.value) {
        expandedKeys.value = [...expandedKeys.value, key];
    }
    commitRows(nextRows);
    applyRemappedErrors((oldIdx) => (oldIdx > index ? oldIdx + 1 : oldIdx));
    restoreFocusAfterAdd(newIndex);
}

function moveItem(from: number, to: number): void {
    if (!isInteractive.value || !isReorderable.value) {
        return;
    }
    if (to < 0 || to >= rows.value.length || from === to) {
        return;
    }
    const nextRows = [...rows.value];
    const [moved] = nextRows.splice(from, 1);
    if (!moved) {
        return;
    }
    nextRows.splice(to, 0, moved);
    commitRows(nextRows);
    applyRemappedErrors((oldIdx) => {
        if (oldIdx === from) return to;
        if (from < to && oldIdx > from && oldIdx <= to) return oldIdx - 1;
        if (from > to && oldIdx >= to && oldIdx < from) return oldIdx + 1;
        return oldIdx;
    });
    restoreFocusAfterMove(to, to < from ? 'move-up' : 'move-down');
}

function isExpanded(key: string): boolean {
    return expandedKeys.value.includes(key);
}

const iconButtonClasses =
    'inline-flex items-center justify-center rounded-[var(--radius-fb-input)] p-1.5 text-fb-muted fb-touch-target motion-safe:transition-colors hover:bg-fb-surface-muted hover:text-fb-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring disabled:cursor-not-allowed disabled:opacity-40 print:hidden';
</script>

<template>
    <div
        v-if="containerState.visible"
        ref="root"
        :data-slot="DATA_SLOT.repeater"
        :data-form-field="repeaterPath"
        :data-invalid="containerState.errorCount > 0 ? 'true' : undefined"
        :data-dirty="containerState.isDirty ? 'true' : undefined"
        class="space-y-3"
        @paste="handlePaste"
    >
        <input
            v-if="isInteractive && isCsvImportable"
            ref="csvFileInput"
            type="file"
            data-repeater-csv-input
            accept=".csv,.tsv,text/csv,text/tab-separated-values"
            class="sr-only"
            tabindex="-1"
            aria-hidden="true"
            @change="handleCsvFileChange"
        />

        <div
            v-if="props.node.label || props.node.description || canAdd || (isInteractive && isCsvImportable)"
            class="flex flex-wrap items-center justify-between gap-2 text-start"
        >
            <div class="min-w-0 space-y-0.5">
                <div v-if="props.node.label" class="flex flex-wrap items-center gap-2">
                    <component :is="headingTag" class="text-sm font-semibold text-fb-foreground">
                        {{ props.node.label }}
                    </component>
                    <span
                        v-if="containerState.isDirty"
                        class="inline-block size-2 rounded-full bg-fb-warning"
                        title="Unsaved changes"
                    >
                        <span class="sr-only">Unsaved changes</span>
                    </span>
                    <span
                        v-if="containerState.errorCount > 0"
                        class="inline-flex items-center rounded-full bg-fb-danger px-2 py-0.5 text-xs font-medium text-fb-danger-foreground"
                    >
                        {{ containerState.errorCount }}
                        <span class="sr-only">
                            {{ containerState.errorCount === 1 ? 'error' : 'errors' }}
                        </span>
                    </span>
                </div>
                <p v-if="props.node.description" class="text-sm text-fb-muted">
                    {{ props.node.description }}
                </p>
            </div>

            <div v-if="isInteractive && rows.length > 0 && !hasCountFrom" class="flex flex-wrap items-center gap-2 print:hidden">
                <button
                    v-if="isCsvImportable"
                    type="button"
                    data-repeater-action="import-csv"
                    :disabled="!canAdd"
                    :class="
                        cn(
                            'inline-flex items-center gap-1.5 rounded-[var(--radius-fb-input)] px-3 py-1.5 text-xs font-medium fb-touch-target motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50',
                            ACTION_VARIANT_CLASSES.outline,
                        )
                    "
                    @click="triggerCsvFileDialog"
                >
                    <span>Import CSV</span>
                </button>
                <button
                    type="button"
                    data-repeater-action="add"
                    :disabled="!canAdd"
                    :class="
                        cn(
                            'inline-flex items-center gap-1.5 rounded-[var(--radius-fb-input)] px-3 py-1.5 text-xs font-medium fb-touch-target motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-50',
                            ACTION_VARIANT_CLASSES.outline,
                        )
                    "
                    @click="addItem"
                >
                    <component :is="plusIcon" v-if="plusIcon" class="size-3.5" aria-hidden="true" />
                    <svg
                        v-else
                        class="size-3.5"
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke="currentColor"
                        stroke-width="2"
                        aria-hidden="true"
                    >
                        <path d="M12 5v14M5 12h14" stroke-linecap="round" />
                    </svg>
                    <span>{{ addLabel }}</span>
                </button>
            </div>
        </div>

        <p
            v-if="isInteractive && isCsvImportable"
            data-repeater-csv-status
            role="status"
            aria-live="polite"
            :class="
                cn(
                    'text-start text-xs print:hidden',
                    !csvStatusMessage && 'sr-only',
                    csvStatusIsError ? 'text-fb-danger' : 'text-fb-muted',
                )
            "
        >
            {{ csvStatusMessage }}
        </p>

        <div
            v-if="hydrationExcess"
            role="alert"
            data-slot="repeater-hydration-excess"
            class="flex flex-wrap items-center justify-between gap-3 rounded-[var(--radius-fb-input)] border border-fb-warning/40 bg-fb-warning/10 px-3 py-2 text-start text-sm text-fb-foreground"
        >
            <p class="min-w-0 flex-1">{{ hydrationExcess.message }}</p>
            <button
                v-if="isInteractive"
                type="button"
                data-repeater-action="resolve-excess"
                :class="
                    cn(
                        'inline-flex shrink-0 items-center justify-center rounded-[var(--radius-fb-input)] px-3 py-1.5 text-xs font-medium fb-touch-target motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2',
                        ACTION_VARIANT_CLASSES.outline,
                    )
                "
                @click="repeaterCount.resolveHydrationExcess()"
            >
                Remove excess
            </button>
        </div>

        <div
            v-if="compositeErrors.length > 0"
            :data-slot="DATA_SLOT.fieldError"
            role="alert"
            class="rounded-[var(--radius-fb-input)] border border-fb-danger/40 bg-fb-danger/5 px-3 py-2 text-start text-sm text-fb-danger"
        >
            <p v-for="(err, idx) in compositeErrors" :key="idx">
                {{ err }}
            </p>
        </div>

        <div
            v-if="rowItems.length === 0"
            class="flex flex-col items-center justify-center gap-3 rounded-[var(--radius-fb-card)] border border-dashed border-fb-border bg-fb-surface-muted/40 px-4 py-8 text-center"
        >
            <p class="text-sm text-fb-muted">{{ emptyMessage }}</p>
            <div v-if="canAdd" class="flex flex-wrap items-center justify-center gap-2 print:hidden">
                <button
                    type="button"
                    data-repeater-action="add"
                    :class="
                        cn(
                            'inline-flex items-center gap-1.5 rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium fb-touch-target motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2',
                            ACTION_VARIANT_CLASSES.primary,
                        )
                    "
                    @click="addItem"
                >
                    <component :is="plusIcon" v-if="plusIcon" class="size-4" aria-hidden="true" />
                    <svg
                        v-else
                        class="size-4"
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke="currentColor"
                        stroke-width="2"
                        aria-hidden="true"
                    >
                        <path d="M12 5v14M5 12h14" stroke-linecap="round" />
                    </svg>
                    <span>{{ addLabel }}</span>
                </button>
                <button
                    v-if="isCsvImportable"
                    type="button"
                    data-repeater-action="import-csv"
                    :class="
                        cn(
                            'inline-flex items-center gap-1.5 rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium fb-touch-target motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2',
                            ACTION_VARIANT_CLASSES.outline,
                        )
                    "
                    @click="triggerCsvFileDialog"
                >
                    <span>Import CSV</span>
                </button>
            </div>
        </div>

        <AccordionRoot
            v-else-if="isCollapsible"
            v-model="expandedKeys"
            type="multiple"
            :unmount-on-hide="false"
            class="space-y-3"
        >
            <AccordionItem
                v-for="item in rowItems"
                :key="item.key"
                :value="item.key"
                :data-slot="DATA_SLOT.repeaterItem"
                :data-repeater-index="item.index"
                :data-invalid="item.errorCount > 0 ? 'true' : undefined"
                :data-dirty="item.isDirty ? 'true' : undefined"
                :class="
                    cn(
                        THEME_PRESET_CLASSES[preset].card,
                        'break-inside-avoid',
                        item.errorCount > 0 ? 'border-fb-danger/50' : '',
                    )
                "
            >
                <div class="flex items-center justify-between gap-2 px-3 py-2">
                    <AccordionHeader :as="itemHeadingTag" class="m-0 min-w-0 flex-1">
                        <AccordionTrigger
                            class="flex w-full items-center gap-2 text-start text-sm font-medium text-fb-foreground fb-touch-target focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                        >
                            <component
                                :is="chevronIcon"
                                v-if="chevronIcon"
                                :class="
                                    cn(
                                        'size-4 shrink-0 text-fb-muted motion-safe:transition-transform print:hidden',
                                        isExpanded(item.key) ? 'rotate-180' : '',
                                    )
                                "
                                aria-hidden="true"
                            />
                            <svg
                                v-else
                                :class="
                                    cn(
                                        'size-4 shrink-0 text-fb-muted motion-safe:transition-transform print:hidden',
                                        isExpanded(item.key) ? 'rotate-180' : '',
                                    )
                                "
                                viewBox="0 0 24 24"
                                fill="none"
                                stroke="currentColor"
                                stroke-width="2"
                                aria-hidden="true"
                            >
                                <path d="m6 9 6 6 6-6" stroke-linecap="round" stroke-linejoin="round" />
                            </svg>
                            <span class="truncate">{{ item.label }}</span>
                            <span
                                v-if="item.isDirty"
                                class="inline-block size-1.5 shrink-0 rounded-full bg-fb-warning"
                                title="Unsaved changes"
                            >
                                <span class="sr-only">Unsaved changes</span>
                            </span>
                            <span
                                v-if="item.errorCount > 0"
                                class="inline-flex shrink-0 items-center rounded-full bg-fb-danger px-1.5 py-0.5 text-[11px] font-semibold leading-none text-fb-danger-foreground"
                            >
                                {{ item.errorCount }}
                                <span class="sr-only">
                                    {{ item.errorCount === 1 ? 'error' : 'errors' }}
                                </span>
                            </span>
                        </AccordionTrigger>
                    </AccordionHeader>

                    <div v-if="isInteractive" class="flex shrink-0 items-center gap-0.5 print:hidden">
                        <template v-if="isReorderable">
                            <button
                                type="button"
                                data-repeater-action="move-up"
                                :disabled="item.index === 0"
                                :aria-label="`Move item ${item.index + 1} up`"
                                :class="iconButtonClasses"
                                @click="moveItem(item.index, item.index - 1)"
                            >
                                <component :is="arrowUpIcon" v-if="arrowUpIcon" class="size-4" aria-hidden="true" />
                                <svg v-else class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                    <path d="m18 15-6-6-6 6" stroke-linecap="round" stroke-linejoin="round" />
                                </svg>
                            </button>
                            <button
                                type="button"
                                data-repeater-action="move-down"
                                :disabled="item.index === rowItems.length - 1"
                                :aria-label="`Move item ${item.index + 1} down`"
                                :class="iconButtonClasses"
                                @click="moveItem(item.index, item.index + 1)"
                            >
                                <component :is="arrowDownIcon" v-if="arrowDownIcon" class="size-4" aria-hidden="true" />
                                <svg v-else class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                    <path d="m6 9 6 6 6-6" stroke-linecap="round" stroke-linejoin="round" />
                                </svg>
                            </button>
                        </template>
                        <button
                            v-if="isCloneable && !hasCountFrom"
                            type="button"
                            :disabled="!canAdd"
                            :aria-label="`Duplicate item ${item.index + 1}`"
                            :class="iconButtonClasses"
                            @click="cloneItem(item.index)"
                        >
                            <component :is="copyIcon" v-if="copyIcon" class="size-4" aria-hidden="true" />
                            <svg v-else class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                <rect x="9" y="9" width="11" height="11" rx="2" />
                                <path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1" />
                            </svg>
                        </button>
                        <button
                            v-if="!hasCountFrom"
                            type="button"
                            data-repeater-action="remove"
                            :disabled="!canRemove"
                            :aria-label="`Remove item ${item.index + 1}`"
                            :class="cn(iconButtonClasses, 'hover:text-fb-danger')"
                            @click="removeItem(item.index)"
                        >
                            <component :is="trashIcon" v-if="trashIcon" class="size-4" aria-hidden="true" />
                            <svg v-else class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                <path d="M3 6h18M8 6V4h8v2m-9 0 1 14h8l1-14" stroke-linecap="round" stroke-linejoin="round" />
                            </svg>
                        </button>
                    </div>
                </div>

                <AccordionContent
                    :class="cn('border-t border-fb-border print:block!', DENSITY_CLASSES[density].sectionPadding)"
                >
                    <RepeaterRowProvider :scope="item.scope">
                        <div :class="bodyGridClasses">
                            <FormNode
                                v-for="child in props.node.children"
                                :key="child.path || child.name"
                                :node="child"
                                :parent-visible="containerState.visible"
                                :parent-disabled="containerState.disabled"
                                :parent-readonly="containerState.readonly"
                                :row-scope="item.scope"
                            />
                        </div>
                    </RepeaterRowProvider>
                </AccordionContent>
            </AccordionItem>
        </AccordionRoot>

        <div v-else class="space-y-3">
            <div
                v-for="item in rowItems"
                :key="item.key"
                :data-slot="DATA_SLOT.repeaterItem"
                :data-repeater-index="item.index"
                :data-invalid="item.errorCount > 0 ? 'true' : undefined"
                :data-dirty="item.isDirty ? 'true' : undefined"
                :class="
                    cn(
                        THEME_PRESET_CLASSES[preset].card,
                        'break-inside-avoid',
                        item.errorCount > 0 ? 'border-fb-danger/50' : '',
                    )
                "
            >
                <div class="flex items-center justify-between gap-2 border-b border-fb-border px-3 py-2">
                    <div class="flex min-w-0 items-center gap-2 text-start">
                        <span class="truncate text-sm font-medium text-fb-foreground">
                            {{ item.label }}
                        </span>
                        <span
                            v-if="item.isDirty"
                            class="inline-block size-1.5 shrink-0 rounded-full bg-fb-warning"
                            title="Unsaved changes"
                        >
                            <span class="sr-only">Unsaved changes</span>
                        </span>
                        <span
                            v-if="item.errorCount > 0"
                            class="inline-flex shrink-0 items-center rounded-full bg-fb-danger px-1.5 py-0.5 text-[11px] font-semibold leading-none text-fb-danger-foreground"
                        >
                            {{ item.errorCount }}
                            <span class="sr-only">
                                {{ item.errorCount === 1 ? 'error' : 'errors' }}
                            </span>
                        </span>
                    </div>

                    <div v-if="isInteractive" class="flex shrink-0 items-center gap-0.5 print:hidden">
                        <template v-if="isReorderable">
                            <button
                                type="button"
                                data-repeater-action="move-up"
                                :disabled="item.index === 0"
                                :aria-label="`Move item ${item.index + 1} up`"
                                :class="iconButtonClasses"
                                @click="moveItem(item.index, item.index - 1)"
                            >
                                <component :is="arrowUpIcon" v-if="arrowUpIcon" class="size-4" aria-hidden="true" />
                                <svg v-else class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                    <path d="m18 15-6-6-6 6" stroke-linecap="round" stroke-linejoin="round" />
                                </svg>
                            </button>
                            <button
                                type="button"
                                data-repeater-action="move-down"
                                :disabled="item.index === rowItems.length - 1"
                                :aria-label="`Move item ${item.index + 1} down`"
                                :class="iconButtonClasses"
                                @click="moveItem(item.index, item.index + 1)"
                            >
                                <component :is="arrowDownIcon" v-if="arrowDownIcon" class="size-4" aria-hidden="true" />
                                <svg v-else class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                    <path d="m6 9 6 6 6-6" stroke-linecap="round" stroke-linejoin="round" />
                                </svg>
                            </button>
                        </template>
                        <button
                            v-if="isCloneable && !hasCountFrom"
                            type="button"
                            :disabled="!canAdd"
                            :aria-label="`Duplicate item ${item.index + 1}`"
                            :class="iconButtonClasses"
                            @click="cloneItem(item.index)"
                        >
                            <component :is="copyIcon" v-if="copyIcon" class="size-4" aria-hidden="true" />
                            <svg v-else class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                <rect x="9" y="9" width="11" height="11" rx="2" />
                                <path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1" />
                            </svg>
                        </button>
                        <button
                            v-if="!hasCountFrom"
                            type="button"
                            data-repeater-action="remove"
                            :disabled="!canRemove"
                            :aria-label="`Remove item ${item.index + 1}`"
                            :class="cn(iconButtonClasses, 'hover:text-fb-danger')"
                            @click="removeItem(item.index)"
                        >
                            <component :is="trashIcon" v-if="trashIcon" class="size-4" aria-hidden="true" />
                            <svg v-else class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                <path d="M3 6h18M8 6V4h8v2m-9 0 1 14h8l1-14" stroke-linecap="round" stroke-linejoin="round" />
                            </svg>
                        </button>
                    </div>
                </div>

                <div :class="DENSITY_CLASSES[density].sectionPadding">
                    <RepeaterRowProvider :scope="item.scope">
                        <div :class="bodyGridClasses">
                            <FormNode
                                v-for="child in props.node.children"
                                :key="child.path || child.name"
                                :node="child"
                                :parent-visible="containerState.visible"
                                :parent-disabled="containerState.disabled"
                                :parent-readonly="containerState.readonly"
                                :row-scope="item.scope"
                            />
                        </div>
                    </RepeaterRowProvider>
                </div>
            </div>
        </div>

        <AlertDialogRoot
            v-if="hasCountFrom"
            :open="pendingShrink !== null"
            @update:open="handleShrinkOpenChange"
        >
            <AlertDialogPortal>
                <AlertDialogOverlay
                    :style="shrinkModalZIndexStyle"
                    class="fixed inset-0 bg-black/50 backdrop-blur-[1px] motion-safe:transition-opacity"
                />
                <AlertDialogContent
                    data-slot="repeater-shrink-dialog"
                    :data-state="pendingShrink !== null ? 'open' : 'closed'"
                    :style="shrinkModalZIndexStyle"
                    class="fixed start-1/2 top-1/2 max-h-[calc(100vh-2rem)] w-[calc(100vw-2rem)] max-w-md -translate-x-1/2 -translate-y-1/2 overflow-y-auto overscroll-contain rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface p-5 text-start text-fb-foreground shadow-xl focus:outline-none sm:p-6 rtl:translate-x-1/2"
                    @open-auto-focus="handleShrinkOpenAutoFocus"
                    @close-auto-focus="handleShrinkCloseAutoFocus"
                    @escape-key-down="handleShrinkKeep"
                    @pointer-down-outside="(event) => event.preventDefault()"
                >
                    <div class="space-y-2">
                        <AlertDialogTitle class="text-base font-semibold text-fb-foreground">
                            {{ pendingShrink?.title ?? '' }}
                        </AlertDialogTitle>
                        <AlertDialogDescription class="text-sm text-fb-muted">
                            {{ pendingShrink?.description ?? '' }}
                        </AlertDialogDescription>
                    </div>
                    <div class="mt-6 flex flex-wrap items-center justify-end gap-2">
                        <button
                            ref="keepButton"
                            type="button"
                            data-repeater-action="shrink-keep"
                            :class="
                                cn(
                                    'inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium fb-touch-target motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2',
                                    ACTION_VARIANT_CLASSES.outline,
                                )
                            "
                            @click="handleShrinkKeep"
                        >
                            Keep
                        </button>
                        <button
                            type="button"
                            data-repeater-action="shrink-confirm"
                            :class="
                                cn(
                                    'inline-flex items-center justify-center rounded-[var(--radius-fb-input)] px-4 py-2 text-sm font-medium fb-touch-target motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2',
                                    ACTION_VARIANT_CLASSES.destructive,
                                )
                            "
                            @click="handleShrinkConfirm"
                        >
                            Remove
                        </button>
                    </div>
                </AlertDialogContent>
            </AlertDialogPortal>
        </AlertDialogRoot>
    </div>
</template>
