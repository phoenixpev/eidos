<script lang="ts">
import { reactive, ref } from 'vue';
import type { FormSchemaWithDev } from '../../engine/redact';
import type {
    FormBuilderRuntime,
    FormDebugLogEntry,
    FormDebugLogKind,
    FormDevConfig,
} from '../../types';

export type { FormDebugLogEntry, FormDebugLogKind, FormDevConfig, FormSchemaWithDev };

export type FormBuilderRuntimeWithDebug = FormBuilderRuntime;

export type InspectorTabId =
    | 'state'
    | 'diff'
    | 'conditions'
    | 'formulas'
    | 'network'
    | 'deprecations'
    | 'preview-as'
    | 'graph';

const TOGGLE_BASE_BOTTOM_REM = 1;
const TOGGLE_STACK_STEP_REM = 3.25;

let nextInspectorInstanceId = 0;
const activeInspectorIds = reactive<string[]>([]);
const activeOpenInspectorId = ref<string | null>(null);
</script>

<script setup lang="ts">
import {
    computed,
    defineAsyncComponent,
    nextTick,
    onBeforeUnmount,
    onMounted,
    onScopeDispose,
    shallowRef,
    useId,
    useTemplateRef,
    watch,
} from 'vue';
import { useOptionalFormRuntime } from '../../composables/context';
import { DEFAULT_MAX_RENDERED_GRAPH_NODES } from '../../composables/useDependencyGraph';
import { usePreviewAs } from '../../composables/usePreviewAs';
import { cn } from '../../engine/cn';
import { evaluateCondition } from '../../engine/evaluateCondition';
import { FormHttpError, formFetch, isAbortError } from '../../engine/http';
import {
    cloneValue,
    getBlockBuilderKeys,
    getBlockDefinitions,
    getByPath,
    isBlockBuilderNode,
    isPlainObject,
    isSafeKey,
    joinPath,
    resolveFieldModelPath,
    resolveFieldPath,
    setByPathMutable,
} from '../../engine/path';
import {
    REDACTED_MASK,
    collectRedactedPaths,
    isPathRedacted,
    redactValues,
} from '../../engine/redact';
import { sanitizeSameOriginUrl } from '../../engine/urlSafety';
import { DATA_SLOT, REPEATER_COMPONENTS } from '../../registry/constants';
import type {
    ConditionAst,
    DevToolingSchemaConfig,
    FieldSchema,
    FormSchema,
    PreviewSubjectOption,
    RepeaterRowScope,
    SchemaNode,
} from '../../types';

interface TracedLeaf {
    field: string;
    resolvedPath: string;
    op: string;
    expected: unknown;
    actual: unknown;
    result: boolean;
    redacted: boolean;
}

interface ConditionTraceEntry {
    id: string;
    owner: string;
    kind: string;
    result: boolean;
    leaves: TracedLeaf[];
}

interface FormulaTraceEntry {
    id: string;
    kind: 'variable' | 'field';
    name: string;
    expression: string;
    dependencies: string[];
    value: unknown;
    redacted: boolean;
}

interface DiffRow {
    path: string;
    before: string;
    after: string;
    redacted: boolean;
}

interface InspectorTabMeta {
    id: InspectorTabId;
    label: string;
}

const MAX_LOG_ENTRIES = 50;
const MIN_SEED = 1;
const MAX_SEED = 2_147_483_647;
const VARIABLE_REF_RE = /^\$([A-Za-z_][A-Za-z0-9_]*)$/;

const TABS: readonly InspectorTabMeta[] = [
    { id: 'state', label: 'State' },
    { id: 'diff', label: 'Diff' },
    { id: 'conditions', label: 'Conditions' },
    { id: 'formulas', label: 'Formulas' },
    { id: 'network', label: 'Network' },
    { id: 'deprecations', label: 'Deprecations' },
    { id: 'preview-as', label: 'Preview as' },
    { id: 'graph', label: 'Graph' },
];

const LazyPreviewAsPanel = defineAsyncComponent(
    () => import('./preview/FormDebugInspectorPreviewAs.vue'),
);
const LazyDependencyGraph = defineAsyncComponent(
    () => import('./graph/FormDependencyGraph.vue'),
);

const props = withDefaults(
    defineProps<{
        runtime?: FormBuilderRuntimeWithDebug | null;
        defaultOpen?: boolean;
        /** Bypass schema.dev.inspectorEnabled check strictly for isolated unit tests / Storybook (default false). */
        forceEnable?: boolean;
        /** Optional custom autofill provider for unit tests or custom dev harnesses. */
        autofillHandler?: (seed?: number | null) => Promise<Record<string, unknown> | null>;
        previewEndpoint?: string | null;
        previewSubjectsEndpoint?: string | null;
        previewPersonas?: readonly PreviewSubjectOption[];
        previewAllowRealUsers?: boolean;
        graphMaxRenderedNodes?: number;
    }>(),
    {
        runtime: null,
        defaultOpen: false,
        forceEnable: false,
        autofillHandler: undefined,
        previewEndpoint: undefined,
        previewSubjectsEndpoint: undefined,
        previewPersonas: undefined,
        previewAllowRealUsers: undefined,
        graphMaxRenderedNodes: undefined,
    },
);

const injectedRuntime = useOptionalFormRuntime();
const baseId = useId();
const panelId = computed(() => `${baseId}-panel`);

const toggleBtnRef = useTemplateRef<HTMLButtonElement>('toggleBtn');
const panelRef = useTemplateRef<HTMLElement>('panelEl');
const tabButtonRefs = useTemplateRef<HTMLButtonElement[]>('tabButtons');

const isOpen = shallowRef<boolean>(props.defaultOpen);
const activeTab = shallowRef<InspectorTabId>('state');
const previewTabOpened = shallowRef<boolean>(false);
const seedInput = shallowRef<string | number>('');
const autofilling = shallowRef<boolean>(false);
const autofillStatus = shallowRef<string>('');
const autofillError = shallowRef<boolean>(false);
const localLogs = shallowRef<readonly FormDebugLogEntry[]>([]);
const logsClearedAt = shallowRef<number>(0);

let nextLocalLogId = 1_000_000;
let autofillController: AbortController | null = null;
let isMounted = false;
let isUnmounted = false;
const instanceId = `inspector-${++nextInspectorInstanceId}`;

function unregisterInspector(): void {
    const idx = activeInspectorIds.indexOf(instanceId);
    if (idx !== -1) {
        activeInspectorIds.splice(idx, 1);
    }
    if (activeOpenInspectorId.value === instanceId) {
        activeOpenInspectorId.value = null;
    }
}

function syncInspectorRegistration(enabled: boolean): void {
    if (enabled) {
        if (!activeInspectorIds.includes(instanceId)) {
            activeInspectorIds.push(instanceId);
        }
        return;
    }
    unregisterInspector();
}

watch(
    () => props.defaultOpen,
    (next) => {
        isOpen.value = next;
        if (next && isEnabled.value) {
            activeOpenInspectorId.value = instanceId;
        } else if (!next && activeOpenInspectorId.value === instanceId) {
            activeOpenInspectorId.value = null;
        }
    },
);

watch(activeOpenInspectorId, (openId) => {
    if (openId !== instanceId && isOpen.value) {
        isOpen.value = false;
    }
});

onBeforeUnmount(() => {
    isUnmounted = true;
    unregisterInspector();
    autofillController?.abort();
    autofillController = null;
});

onScopeDispose(unregisterInspector);

const activeRuntime = computed<FormBuilderRuntime | null>(
    () => props.runtime ?? injectedRuntime,
);

const schemaWithDev = computed<FormSchema | null>(
    () => activeRuntime.value?.schema.value ?? null,
);

const devToolingConfig = computed<DevToolingSchemaConfig | null>(() => {
    const dev = schemaWithDev.value?.dev;
    if (!dev || typeof dev !== 'object') {
        return null;
    }
    return dev as FormDevConfig & DevToolingSchemaConfig;
});

const effectivePreviewEndpoint = computed<string | null>(
    () => props.previewEndpoint ?? devToolingConfig.value?.previewEndpoint ?? null,
);
const effectivePreviewSubjectsEndpoint = computed<string | null>(
    () => props.previewSubjectsEndpoint ?? devToolingConfig.value?.previewSubjectsEndpoint ?? null,
);
const effectivePreviewPersonas = computed<readonly PreviewSubjectOption[]>(
    () => props.previewPersonas ?? devToolingConfig.value?.previewPersonas ?? [],
);
const effectivePreviewAllowRealUsers = computed<boolean>(
    () => props.previewAllowRealUsers ?? devToolingConfig.value?.previewAllowRealUsers ?? true,
);
const effectiveGraphMaxRenderedNodes = computed<number>(
    () =>
        props.graphMaxRenderedNodes ??
        devToolingConfig.value?.graphMaxRenderedNodes ??
        DEFAULT_MAX_RENDERED_GRAPH_NODES,
);

const initialPreviewRuntime = props.runtime ?? injectedRuntime;
const previewController = initialPreviewRuntime
    ? usePreviewAs(initialPreviewRuntime, {
          endpoint: () => effectivePreviewEndpoint.value,
          subjectsEndpoint: () => effectivePreviewSubjectsEndpoint.value,
          personas: () => effectivePreviewPersonas.value,
          allowRealUsers: () => effectivePreviewAllowRealUsers.value,
      })
    : null;

const isEnabled = computed<boolean>(
    () =>
        Boolean(activeRuntime.value && schemaWithDev.value) &&
        (props.forceEnable === true || schemaWithDev.value?.dev?.inspectorEnabled === true),
);

watch(isEnabled, (enabled) => {
    if (isMounted && !isUnmounted) {
        syncInspectorRegistration(enabled);
        if (enabled && isOpen.value) {
            activeOpenInspectorId.value = instanceId;
        }
    }
});

onMounted(() => {
    isMounted = true;
    syncInspectorRegistration(isEnabled.value);
    if (isEnabled.value && isOpen.value) {
        activeOpenInspectorId.value = instanceId;
    }
});

const stackIndex = computed<number>(() => {
    const idx = activeInspectorIds.indexOf(instanceId);
    return idx >= 0 ? idx : 0;
});

const isMultiInspector = computed<boolean>(() => activeInspectorIds.length > 1);

const toggleStyle = computed<{ bottom: string }>(() => ({
    bottom: `${TOGGLE_BASE_BOTTOM_REM + stackIndex.value * TOGGLE_STACK_STEP_REM}rem`,
}));

const panelStyle = computed<{ bottom: string; maxHeight: string }>(() => {
    const bottomRem = Math.min(
        TOGGLE_BASE_BOTTOM_REM + activeInspectorIds.length * TOGGLE_STACK_STEP_REM + 0.5,
        15,
    );
    return {
        bottom: `${bottomRem}rem`,
        maxHeight: `min(calc(100vh - ${bottomRem + 1}rem), 40rem)`,
    };
});

const toggleLabel = computed<string>(() => {
    const formId = schemaWithDev.value?.id;
    return isMultiInspector.value && formId ? `Inspect (${formId})` : 'Inspector';
});

const toggleAriaLabel = computed<string | undefined>(() => {
    const formId = schemaWithDev.value?.id;
    return isMultiInspector.value && formId
        ? `Inspect (${formId}) — Form Debug Inspector`
        : undefined;
});

const redactedPaths = computed<string[]>(() =>
    schemaWithDev.value ? collectRedactedPaths(schemaWithDev.value) : [],
);

const redactedVariables = computed<Set<string>>(() => {
    const schema = schemaWithDev.value;
    const patterns = redactedPaths.value;
    const tainted = new Set<string>();
    const vars = schema?.computedVariables ?? [];
    if (vars.length === 0 || patterns.length === 0) {
        return tainted;
    }

    let changed = true;
    while (changed) {
        changed = false;
        for (const cv of vars) {
            if (tainted.has(cv.name)) {
                continue;
            }
            const fieldTainted = cv.dependencies.fields.some((dep) =>
                isPathRedacted(resolveFieldPath(dep, null), patterns),
            );
            const varTainted = cv.dependencies.variables.some((depVar) =>
                tainted.has(depVar),
            );
            if (fieldTainted || varTainted) {
                tainted.add(cv.name);
                changed = true;
            }
        }
    }

    return tainted;
});

function scrubContextToken(text: string): string {
    const token = activeRuntime.value?.contextToken.value;
    if (!token || token.length < 4) {
        return text;
    }
    let scrubbed = text;
    const encoded = encodeURIComponent(token);
    if (encoded !== token) {
        scrubbed = scrubbed.split(encoded).join(REDACTED_MASK);
    }
    return scrubbed.split(token).join(REDACTED_MASK);
}

function redactAtPath(path: string, value: unknown, patterns: readonly string[]): unknown {
    if (isPathRedacted(path, patterns)) {
        return REDACTED_MASK;
    }
    if (value === null || typeof value !== 'object') {
        return value;
    }
    if (!path) {
        return redactValues(value, patterns);
    }
    const wrapper: Record<string, unknown> = {};
    setByPathMutable(wrapper, path, value);
    const redactedWrapper = redactValues(wrapper, patterns);
    return getByPath(redactedWrapper, path);
}

function formatPreviewValue(value: unknown): string {
    if (value === undefined) {
        return 'undefined';
    }
    if (value === null) {
        return 'null';
    }
    if (typeof value === 'string') {
        return value;
    }
    try {
        return JSON.stringify(value);
    } catch {
        return String(value);
    }
}

function tabButtonId(id: InspectorTabId): string {
    return `${baseId}-tab-${id}`;
}

function tabPanelId(id: InspectorTabId): string {
    return `${baseId}-tabpanel-${id}`;
}

function selectTab(id: InspectorTabId): void {
    activeTab.value = id;
    if (id === 'preview-as') {
        previewTabOpened.value = true;
    }
}

function handleTabKeydown(event: KeyboardEvent, currentIndex: number): void {
    let targetIndex: number | null = null;
    if (event.key === 'ArrowRight') {
        targetIndex = (currentIndex + 1) % TABS.length;
    } else if (event.key === 'ArrowLeft') {
        targetIndex = (currentIndex - 1 + TABS.length) % TABS.length;
    } else if (event.key === 'Home') {
        targetIndex = 0;
    } else if (event.key === 'End') {
        targetIndex = TABS.length - 1;
    }

    if (targetIndex === null) {
        return;
    }

    const targetTab = TABS[targetIndex];
    if (!targetTab) {
        return;
    }
    event.preventDefault();
    selectTab(targetTab.id);
    void nextTick(() => {
        if (isUnmounted) {
            return;
        }
        const btn = tabButtonRefs.value?.[targetIndex];
        btn?.focus();
    });
}

function togglePanel(): void {
    const nextOpen = !isOpen.value;
    isOpen.value = nextOpen;
    if (nextOpen) {
        activeOpenInspectorId.value = instanceId;
        void nextTick(() => {
            if (isUnmounted) {
                return;
            }
            panelRef.value?.focus();
        });
    } else if (activeOpenInspectorId.value === instanceId) {
        activeOpenInspectorId.value = null;
    }
}

function closePanel(event?: KeyboardEvent): void {
    if (event) {
        event.stopPropagation();
        event.preventDefault();
    }
    isOpen.value = false;
    if (activeOpenInspectorId.value === instanceId) {
        activeOpenInspectorId.value = null;
    }
    void nextTick(() => {
        if (isUnmounted) {
            return;
        }
        toggleBtnRef.value?.focus();
    });
}

// 1. State tab
const maskedStateJson = computed<string>(() => {
    const rt = activeRuntime.value;
    if (!rt) {
        return '{}';
    }
    const masked = redactValues(rt.values, redactedPaths.value);
    const json = JSON.stringify(masked, null, 2) ?? '{}';
    return scrubContextToken(json);
});

const stateMetadata = computed(() => {
    const rt = activeRuntime.value;
    const schema = schemaWithDev.value;
    if (!rt || !schema) {
        return null;
    }
    const errorCount = Object.values(rt.errors.value).reduce((sum, list) => sum + list.length, 0);
    return {
        id: schema.id,
        version: schema.version,
        mode: schema.mode,
        formState: rt.formState.value,
        activeStep: rt.activeStep.value ?? '—',
        errorCount,
        dirtyCount: rt.dirtyFields.value.length,
    };
});

// 2. Dirty diff tab
const diffRows = computed<DiffRow[]>(() => {
    const rt = activeRuntime.value;
    if (!rt) {
        return [];
    }
    const patterns = redactedPaths.value;
    const initial = rt.initialValues.value as Record<string, unknown>;
    return rt.dirtyFields.value.map((path) => {
        const redacted = isPathRedacted(path, patterns);
        const beforeRaw = getByPath(initial, path);
        const afterRaw = getByPath(rt.values, path);
        const beforeVal = redacted ? REDACTED_MASK : redactAtPath(path, beforeRaw, patterns);
        const afterVal = redacted ? REDACTED_MASK : redactAtPath(path, afterRaw, patterns);
        return {
            path,
            before: scrubContextToken(formatPreviewValue(beforeVal)),
            after: scrubContextToken(formatPreviewValue(afterVal)),
            redacted,
        };
    });
});

// 3. Conditions AST trace tab
function collectLeaves(
    ast: ConditionAst,
    state: Record<string, unknown>,
    rowScope: RepeaterRowScope | null,
    variables: Record<string, unknown>,
    patterns: readonly string[],
    taintedVars: ReadonlySet<string>,
    out: TracedLeaf[],
): void {
    if ('and' in ast) {
        for (const child of ast.and) {
            collectLeaves(child, state, rowScope, variables, patterns, taintedVars, out);
        }
        return;
    }
    if ('or' in ast) {
        for (const child of ast.or) {
            collectLeaves(child, state, rowScope, variables, patterns, taintedVars, out);
        }
        return;
    }
    if ('not' in ast) {
        collectLeaves(ast.not, state, rowScope, variables, patterns, taintedVars, out);
        return;
    }

    const varMatch = VARIABLE_REF_RE.exec(ast.field);
    if (varMatch && varMatch[1] !== undefined) {
        const varName = varMatch[1];
        const isVarRedacted = taintedVars.has(varName);
        const rawActual = Object.prototype.hasOwnProperty.call(variables, varName)
            ? variables[varName]
            : null;
        const safeActual = isVarRedacted ? REDACTED_MASK : redactValues(rawActual, patterns);
        const safeExpected = isVarRedacted ? REDACTED_MASK : redactValues(ast.value, patterns);
        out.push({
            field: ast.field,
            resolvedPath: ast.field,
            op: ast.op,
            expected: safeExpected,
            actual: safeActual,
            result: evaluateCondition(ast, state, rowScope, true, variables),
            redacted:
                isVarRedacted ||
                safeActual === REDACTED_MASK ||
                safeExpected === REDACTED_MASK,
        });
        return;
    }

    const resolvedPath = resolveFieldPath(ast.field, rowScope);
    const isRedacted =
        isPathRedacted(resolvedPath, patterns) || isPathRedacted(ast.field, patterns);
    const rawActual = getByPath(state, ast.field, rowScope);
    const actual = isRedacted ? REDACTED_MASK : redactAtPath(resolvedPath, rawActual, patterns);
    const expected = isRedacted ? REDACTED_MASK : redactValues(ast.value, patterns);

    out.push({
        field: ast.field,
        resolvedPath,
        op: ast.op,
        expected,
        actual,
        result: evaluateCondition(ast, state, rowScope, true, variables),
        redacted: isRedacted,
    });
}

function pushConditionTrace(
    out: ConditionTraceEntry[],
    owner: string,
    kind: string,
    ast: ConditionAst | null | undefined,
    defaultWhenNull: boolean,
    state: Record<string, unknown>,
    rowScope: RepeaterRowScope | null,
    variables: Record<string, unknown>,
    patterns: readonly string[],
    taintedVars: ReadonlySet<string>,
): void {
    if (!ast) {
        return;
    }
    const leaves: TracedLeaf[] = [];
    collectLeaves(ast, state, rowScope, variables, patterns, taintedVars, leaves);
    out.push({
        id: `${owner}:${kind}:${out.length}`,
        owner,
        kind,
        result: evaluateCondition(ast, state, rowScope, defaultWhenNull, variables),
        leaves,
    });
}

function readRepeaterRows(state: Record<string, unknown>, repeaterPath: string): Record<string, unknown>[] {
    const raw = getByPath(state, repeaterPath);
    if (!Array.isArray(raw)) {
        return [];
    }
    return raw.filter((item): item is Record<string, unknown> => isPlainObject(item));
}

const conditionTraces = computed<ConditionTraceEntry[]>(() => {
    const rt = activeRuntime.value;
    const schema = schemaWithDev.value;
    if (!rt || !schema) {
        return [];
    }

    const state = rt.values;
    const variables = rt.computedVariables?.value ?? {};
    const patterns = redactedPaths.value;
    const taintedVars = redactedVariables.value;
    const traces: ConditionTraceEntry[] = [];

    const walk = (nodes: readonly SchemaNode[], rowScope: RepeaterRowScope | null): void => {
        for (const node of nodes) {
            const owner = rowScope ? resolveFieldModelPath(node.path, rowScope) : node.path || node.name;

            if (node.nodeType === 'field') {
                pushConditionTrace(traces, owner, 'visible', node.conditions.visible, true, state, rowScope, variables, patterns, taintedVars);
                pushConditionTrace(traces, owner, 'disabled', node.conditions.disabled, false, state, rowScope, variables, patterns, taintedVars);
                pushConditionTrace(traces, owner, 'readonly', node.conditions.readonly, false, state, rowScope, variables, patterns, taintedVars);
                pushConditionTrace(traces, owner, 'required', node.conditions.required, false, state, rowScope, variables, patterns, taintedVars);
                pushConditionTrace(traces, owner, 'fetch', node.conditions.fetch, true, state, rowScope, variables, patterns, taintedVars);
                node.overrides.forEach((override, idx) => {
                    pushConditionTrace(traces, owner, `override[${idx}]`, override.when, false, state, rowScope, variables, patterns, taintedVars);
                });
                continue;
            }

            if (node.nodeType === 'display') {
                pushConditionTrace(traces, owner, 'visible', node.conditions.visible, true, state, rowScope, variables, patterns, taintedVars);
                node.overrides.forEach((override, idx) => {
                    pushConditionTrace(traces, owner, `override[${idx}]`, override.when, false, state, rowScope, variables, patterns, taintedVars);
                });
                continue;
            }

            pushConditionTrace(traces, owner, 'visible', node.conditions.visible, true, state, rowScope, variables, patterns, taintedVars);
            pushConditionTrace(traces, owner, 'disabled', node.conditions.disabled, false, state, rowScope, variables, patterns, taintedVars);
            pushConditionTrace(traces, owner, 'readonly', node.conditions.readonly, false, state, rowScope, variables, patterns, taintedVars);

            if (REPEATER_COMPONENTS.has(node.component)) {
                const rows = readRepeaterRows(state, owner);
                if (rows.length === 0) {
                    const emptyScope: RepeaterRowScope = {
                        path: `${owner}.*`,
                        index: -1,
                        row: {},
                        parent: rowScope,
                    };
                    walk(node.children, emptyScope);
                } else {
                    rows.forEach((row, index) => {
                        const childScope: RepeaterRowScope = {
                            path: `${owner}.${index}`,
                            index,
                            row,
                            parent: rowScope,
                        };
                        walk(node.children, childScope);
                    });
                }
                continue;
            }

            if (isBlockBuilderNode(node)) {
                const { dataKey } = getBlockBuilderKeys(node);
                const blocks = getBlockDefinitions(node);
                blocks.forEach((block) => {
                    pushConditionTrace(
                        traces,
                        `${owner}[${block.type}]`,
                        'visible',
                        block.conditions.visible,
                        true,
                        state,
                        rowScope,
                        variables,
                        patterns,
                        taintedVars,
                    );
                });
                const rows = readRepeaterRows(state, owner);
                if (rows.length === 0) {
                    const emptyScope: RepeaterRowScope = {
                        path: `${owner}.*.${dataKey}`,
                        index: -1,
                        row: {},
                        parent: rowScope,
                    };
                    blocks.forEach((block) => walk(block.children, emptyScope));
                } else {
                    rows.forEach((row, index) => {
                        const dataObj = isPlainObject(row[dataKey]) ? row[dataKey] : {};
                        const childScope: RepeaterRowScope = {
                            path: `${owner}.${index}.${dataKey}`,
                            index,
                            row: dataObj,
                            parent: rowScope,
                        };
                        blocks.forEach((block) => walk(block.children, childScope));
                    });
                }
                continue;
            }

            walk(node.children, rowScope);
        }
    };

    walk(schema.schema, null);

    for (const action of schema.actions.items) {
        const owner = `action:${action.name}`;
        pushConditionTrace(traces, owner, 'visible', action.conditions.visible, true, state, null, variables, patterns, taintedVars);
        pushConditionTrace(traces, owner, 'disabled', action.conditions.disabled, false, state, null, variables, patterns, taintedVars);
    }

    return traces;
});

// 4. Formulas tab
const formulaEntries = computed<FormulaTraceEntry[]>(() => {
    const rt = activeRuntime.value;
    const schema = schemaWithDev.value;
    if (!rt || !schema) {
        return [];
    }

    const patterns = redactedPaths.value;
    const taintedVars = redactedVariables.value;
    const entries: FormulaTraceEntry[] = [];
    const computedVars = rt.computedVariables?.value ?? {};

    for (const cv of schema.computedVariables ?? []) {
        const isVarRedacted = taintedVars.has(cv.name);
        const rawVal = Object.prototype.hasOwnProperty.call(computedVars, cv.name)
            ? computedVars[cv.name]
            : undefined;
        const safeVal = isVarRedacted ? REDACTED_MASK : redactValues(rawVal, patterns);
        entries.push({
            id: `var:${cv.name}`,
            kind: 'variable',
            name: `$${cv.name}`,
            expression: cv.expression,
            dependencies: [
                ...cv.dependencies.fields,
                ...cv.dependencies.variables.map((v) => `$${v}`),
            ],
            value: safeVal,
            redacted: isVarRedacted || safeVal === REDACTED_MASK,
        });
    }

    const walk = (nodes: readonly SchemaNode[], rowScope: RepeaterRowScope | null): void => {
        for (const node of nodes) {
            if (node.nodeType === 'field' && node.formula && typeof node.formula === 'object') {
                const resolvedPath = rowScope
                    ? resolveFieldModelPath(node.path, rowScope)
                    : node.path;
                const depsTainted =
                    node.formula.dependencies.fields.some((dep) =>
                        isPathRedacted(resolveFieldPath(dep, rowScope), patterns),
                    ) ||
                    node.formula.dependencies.variables.some((depVar) =>
                        taintedVars.has(depVar),
                    );
                const redacted = isPathRedacted(resolvedPath, patterns) || depsTainted;
                const rawVal = getByPath(rt.values, resolvedPath);
                const safeVal = redacted
                    ? REDACTED_MASK
                    : redactAtPath(resolvedPath, rawVal, patterns);
                entries.push({
                    id: `field:${resolvedPath}`,
                    kind: 'field',
                    name: resolvedPath,
                    expression: node.formula.expression,
                    dependencies: [
                        ...node.formula.dependencies.fields,
                        ...node.formula.dependencies.variables.map((v) => `$${v}`),
                    ],
                    value: safeVal,
                    redacted,
                });
                continue;
            }

            if (node.nodeType === 'container') {
                const containerPath = rowScope
                    ? resolveFieldModelPath(node.path, rowScope)
                    : node.path;
                if (REPEATER_COMPONENTS.has(node.component)) {
                    const rows = readRepeaterRows(rt.values, containerPath);
                    if (rows.length === 0) {
                        walk(node.children, {
                            path: `${containerPath}.*`,
                            index: -1,
                            row: {},
                            parent: rowScope,
                        });
                    } else {
                        rows.forEach((row, index) => {
                            walk(node.children, {
                                path: `${containerPath}.${index}`,
                                index,
                                row,
                                parent: rowScope,
                            });
                        });
                    }
                } else if (isBlockBuilderNode(node)) {
                    const { dataKey } = getBlockBuilderKeys(node);
                    const blocks = getBlockDefinitions(node);
                    const rows = readRepeaterRows(rt.values, containerPath);
                    if (rows.length === 0) {
                        const emptyScope: RepeaterRowScope = {
                            path: `${containerPath}.*.${dataKey}`,
                            index: -1,
                            row: {},
                            parent: rowScope,
                        };
                        blocks.forEach((block) => walk(block.children, emptyScope));
                    } else {
                        rows.forEach((row, index) => {
                            const dataObj = isPlainObject(row[dataKey]) ? row[dataKey] : {};
                            blocks.forEach((block) =>
                                walk(block.children, {
                                    path: `${containerPath}.${index}.${dataKey}`,
                                    index,
                                    row: dataObj,
                                    parent: rowScope,
                                }),
                            );
                        });
                    }
                } else {
                    walk(node.children, rowScope);
                }
            }
        }
    };

    walk(schema.schema, null);
    return entries;
});

// 5. Network tab (bounded 50-entry ring buffer, newest first)
const networkLogs = computed<FormDebugLogEntry[]>(() => {
    const runtimeEntries = activeRuntime.value?.debugLog?.value ?? [];
    const merged = [...runtimeEntries, ...localLogs.value]
        .filter((entry) => entry.id >= logsClearedAt.value || localLogs.value.includes(entry))
        .map((entry) => ({
            ...entry,
            url: scrubContextToken(entry.url),
        }));
    merged.sort((a, b) => b.timestamp.localeCompare(a.timestamp) || b.id - a.id);
    return merged.slice(0, MAX_LOG_ENTRIES);
});

function appendLocalLog(entry: Omit<FormDebugLogEntry, 'id' | 'timestamp'>): void {
    const created: FormDebugLogEntry = {
        ...entry,
        id: nextLocalLogId,
        timestamp: new Date().toISOString(),
    };
    nextLocalLogId += 1;
    localLogs.value = [created, ...localLogs.value].slice(0, MAX_LOG_ENTRIES);
}

function clearNetworkLogs(): void {
    const runtimeEntries = activeRuntime.value?.debugLog?.value ?? [];
    const maxRuntimeId = runtimeEntries.reduce((max, entry) => Math.max(max, entry.id), 0);
    activeRuntime.value?.clearDebugLog?.();
    localLogs.value = [];
    logsClearedAt.value = maxRuntimeId + 1;
}

// 6. Deprecations tab
const deprecationEntries = computed<Array<{ path: string; message: string }>>(() => {
    const map = schemaWithDev.value?.deprecatedFields ?? {};
    return Object.entries(map).map(([path, message]) => ({ path, message }));
});

// Autofill helpers
function collectSchemaMaps(nodes: readonly SchemaNode[]): {
    fields: Map<string, FieldSchema>;
    repeaters: Set<string>;
} {
    const fields = new Map<string, FieldSchema>();
    const repeaters = new Set<string>();

    const walk = (list: readonly SchemaNode[]): void => {
        for (const node of list) {
            if (node.nodeType === 'field') {
                fields.set(node.path, node);
            } else if (node.nodeType === 'container') {
                if (REPEATER_COMPONENTS.has(node.component) || isBlockBuilderNode(node)) {
                    repeaters.add(node.path);
                    continue;
                }
                walk(node.children);
            }
        }
    };

    walk(nodes);
    return { fields, repeaters };
}

function applyAutofillValues(
    runtime: FormBuilderRuntimeWithDebug,
    payload: Record<string, unknown>,
): number {
    const { fields, repeaters } = collectSchemaMaps(runtime.schema.value.schema);
    let appliedCount = 0;

    const visit = (record: Record<string, unknown>, prefix: string): void => {
        for (const [key, rawVal] of Object.entries(record)) {
            if (!isSafeKey(key)) {
                continue;
            }
            const path = joinPath(prefix, key);
            const matchedField = fields.get(path);
            if (matchedField) {
                runtime.setValue(path, cloneValue(rawVal), matchedField, { source: 'system' });
                appliedCount += 1;
                continue;
            }
            if (repeaters.has(path) || Array.isArray(rawVal)) {
                runtime.setValue(path, cloneValue(rawVal), undefined, { source: 'system' });
                appliedCount += 1;
                continue;
            }
            if (isPlainObject(rawVal) && Object.keys(rawVal).length > 0) {
                visit(rawVal, path);
                continue;
            }
            runtime.setValue(path, cloneValue(rawVal), undefined, { source: 'system' });
            appliedCount += 1;
        }
    };

    visit(payload, '');
    return appliedCount;
}

function parseSeedInput(
    raw: string | number | null | undefined,
): { valid: true; value: number | null } | { valid: false; error: string } {
    if (raw === null || raw === undefined) {
        return { valid: true, value: null };
    }
    const trimmed = String(raw).trim();
    if (trimmed === '') {
        return { valid: true, value: null };
    }
    if (!/^\d+$/.test(trimmed)) {
        return {
            valid: false,
            error: `Seed must be an integer between ${MIN_SEED} and ${MAX_SEED}.`,
        };
    }
    const parsed = Number(trimmed);
    if (!Number.isSafeInteger(parsed) || parsed < MIN_SEED || parsed > MAX_SEED) {
        return {
            valid: false,
            error: `Seed must be an integer between ${MIN_SEED} and ${MAX_SEED}.`,
        };
    }
    return { valid: true, value: parsed };
}

async function handleAutofill(): Promise<void> {
    const rt = activeRuntime.value;
    if (!rt || autofilling.value) {
        return;
    }

    const parsedSeed = parseSeedInput(seedInput.value);
    if (!parsedSeed.valid) {
        autofillError.value = true;
        autofillStatus.value = parsedSeed.error;
        return;
    }

    const seed = parsedSeed.value;
    const rawEndpoint = schemaWithDev.value?.dev?.fakeDataEndpoint ?? null;
    let endpoint: string | null = null;
    if (!props.autofillHandler) {
        if (!rawEndpoint) {
            autofillError.value = true;
            autofillStatus.value = 'Autofill failed: No autofill endpoint configured for this form.';
            return;
        }
        endpoint = sanitizeSameOriginUrl(rawEndpoint);
        if (!endpoint) {
            autofillError.value = true;
            autofillStatus.value = 'Autofill failed: Invalid or cross-origin autofill endpoint.';
            return;
        }
    }

    autofillController?.abort();
    const controller = new AbortController();
    autofillController = controller;

    autofilling.value = true;
    autofillError.value = false;
    autofillStatus.value = 'Generating sample data…';
    const startedAt = typeof performance !== 'undefined' ? performance.now() : Date.now();

    try {
        let values: Record<string, unknown> | null = null;

        if (props.autofillHandler) {
            values = await props.autofillHandler(seed);
        } else {
            if (!endpoint) {
                throw new Error('No autofill endpoint configured for this form.');
            }
            const response = await formFetch<{ values?: Record<string, unknown> }>(endpoint, {
                method: 'POST',
                body: {
                    contextToken: rt.contextToken.value,
                    ...(seed !== null ? { seed } : {}),
                },
                signal: controller.signal,
            });
            values = response && isPlainObject(response.values) ? response.values : null;
        }

        if (isUnmounted || controller.signal.aborted) {
            return;
        }

        const durationMs = Math.max(
            0,
            Math.round((typeof performance !== 'undefined' ? performance.now() : Date.now()) - startedAt),
        );

        if (!values || !isPlainObject(values)) {
            throw new Error('Autofill response did not include sample values.');
        }

        const count = applyAutofillValues(rt, values);
        appendLocalLog({
            kind: 'autofill',
            url: props.autofillHandler ? 'custom://autofillHandler' : (endpoint ?? ''),
            status: 200,
            durationMs,
            paths: Object.keys(values),
            ok: true,
            errorCount: 0,
        });

        autofillError.value = false;
        autofillStatus.value =
            seed !== null
                ? `Filled ${count} field(s) with sample data (seed ${seed}).`
                : `Filled ${count} field(s) with sample data.`;
    } catch (err) {
        if (isUnmounted || controller.signal.aborted || isAbortError(err)) {
            return;
        }
        const durationMs = Math.max(
            0,
            Math.round((typeof performance !== 'undefined' ? performance.now() : Date.now()) - startedAt),
        );
        const status = err instanceof FormHttpError ? err.status : null;
        const message =
            err instanceof Error && err.message.trim().length > 0
                ? scrubContextToken(err.message)
                : 'Unable to fetch sample data.';
        appendLocalLog({
            kind: 'autofill',
            url: props.autofillHandler ? 'custom://autofillHandler' : (endpoint ?? ''),
            status,
            durationMs,
            paths: [],
            ok: false,
            errorCount: 1,
        });
        autofillError.value = true;
        autofillStatus.value = `Autofill failed: ${message}`;
    } finally {
        if (autofillController === controller) {
            autofillController = null;
        }
        if (!isUnmounted) {
            autofilling.value = false;
        }
    }
}
</script>

<template>
    <div v-if="isEnabled" class="print:hidden">
        <button
            ref="toggleBtn"
            type="button"
            :data-slot="DATA_SLOT.debugInspectorToggle"
            :aria-expanded="isOpen"
            :aria-controls="panelId"
            :aria-label="toggleAriaLabel"
            :style="toggleStyle"
            class="fb-touch-target fixed end-4 z-30 inline-flex max-w-[calc(100vw-2rem)] items-center gap-2 rounded-full border border-fb-border bg-fb-foreground px-3.5 py-2 text-xs font-semibold text-fb-surface shadow-lg motion-safe:transition-colors hover:opacity-90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring focus-visible:ring-offset-2"
            @click="togglePanel"
        >
            <svg
                aria-hidden="true"
                class="size-3.5 shrink-0"
                viewBox="0 0 24 24"
                fill="none"
                stroke="currentColor"
                stroke-width="2"
                stroke-linecap="round"
                stroke-linejoin="round"
            >
                <path d="m8 2 1.88 1.88M14.12 3.88 16 2M9 7.13v-1a3.003 3.003 0 1 1 6 0v1" />
                <path d="M12 20c-3.3 0-6-2.7-6-6v-3a4 4 0 0 1 4-4h4a4 4 0 0 1 4 4v3c0 3.3-2.7 6-6 6Z" />
                <path d="M12 20v-9M6.53 9C4.6 8.8 3 7.1 3 5M6 13H2M3 21c0-2.1 1.7-3.9 3.8-4M20.97 5c0 2.1-1.6 3.8-3.5 4M22 13h-4M17.2 17c2.1.1 3.8 1.9 3.8 4" />
            </svg>
            <span class="truncate">{{ toggleLabel }}</span>
        </button>

        <section
            v-if="isOpen"
            :id="panelId"
            ref="panelEl"
            :data-slot="DATA_SLOT.debugInspectorPanel"
            role="region"
            aria-label="Form Debug Inspector"
            tabindex="-1"
            :style="panelStyle"
            class="fixed end-4 z-50 flex w-[min(calc(100vw-2rem),38rem)] flex-col overflow-hidden rounded-[var(--radius-fb-card)] border border-fb-border bg-fb-surface text-fb-foreground shadow-2xl focus:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
            @keydown.escape="closePanel"
        >
            <!-- Header -->
            <header class="flex items-center justify-between gap-2 border-b border-fb-border-subtle bg-fb-surface-muted px-3 py-2">
                <div class="min-w-0">
                    <h2 class="truncate text-xs font-semibold text-fb-foreground">
                        Form Debug Inspector
                    </h2>
                    <p v-if="stateMetadata" class="truncate text-[11px] text-fb-muted">
                        {{ stateMetadata.id }} · v{{ stateMetadata.version }} · {{ stateMetadata.mode }}
                    </p>
                </div>
                <button
                    type="button"
                    aria-label="Close debug inspector"
                    class="fb-touch-target inline-flex items-center justify-center rounded-[var(--radius-fb-input)] p-1 text-fb-muted hover:bg-fb-border-subtle/60 hover:text-fb-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                    @click="closePanel()"
                >
                    <svg
                        aria-hidden="true"
                        class="size-4"
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke="currentColor"
                        stroke-width="2"
                        stroke-linecap="round"
                    >
                        <path d="M18 6 6 18M6 6l12 12" />
                    </svg>
                </button>
            </header>

            <!-- Autofill Toolbar -->
            <div
                :data-slot="DATA_SLOT.inspectorAutofill"
                class="flex flex-wrap items-center gap-2 border-b border-fb-border-subtle bg-fb-surface px-3 py-2"
            >
                <label class="flex items-center gap-1.5 text-[11px] text-fb-muted">
                    <span>Seed</span>
                    <input
                        v-model="seedInput"
                        type="number"
                        min="1"
                        max="2147483647"
                        step="1"
                        placeholder="auto"
                        aria-label="Autofill seed (optional)"
                        class="w-24 rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-2 py-1 text-xs text-fb-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                    />
                </label>
                <button
                    type="button"
                    :aria-disabled="autofilling ? 'true' : undefined"
                    :aria-busy="autofilling ? 'true' : undefined"
                    class="fb-touch-target inline-flex items-center rounded-[var(--radius-fb-input)] bg-fb-primary px-2.5 py-1 text-xs font-medium text-fb-primary-foreground motion-safe:transition-opacity hover:opacity-90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring aria-disabled:cursor-not-allowed aria-disabled:opacity-60"
                    @click="handleAutofill"
                >
                    {{ autofilling ? 'Filling…' : 'Autofill Sample Data' }}
                </button>
                <p
                    role="status"
                    aria-live="polite"
                    :class="
                        cn(
                            'min-w-0 flex-1 text-end text-[11px]',
                            autofillError ? 'font-medium text-fb-danger' : 'text-fb-muted',
                        )
                    "
                >
                    {{ autofillStatus }}
                </p>
            </div>

            <!-- Tabs -->
            <div
                role="tablist"
                aria-label="Inspector sections"
                class="flex overflow-x-auto border-b border-fb-border-subtle bg-fb-surface-muted/60 px-2"
            >
                <button
                    v-for="(tab, idx) in TABS"
                    :id="tabButtonId(tab.id)"
                    ref="tabButtons"
                    :key="tab.id"
                    type="button"
                    role="tab"
                    :aria-selected="activeTab === tab.id"
                    :aria-controls="tabPanelId(tab.id)"
                    :tabindex="activeTab === tab.id ? 0 : -1"
                    :class="
                        cn(
                            'fb-touch-target inline-flex shrink-0 items-center gap-1.5 border-b-2 px-2.5 py-2 text-xs font-medium motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-fb-ring',
                            activeTab === tab.id
                                ? 'border-fb-primary text-fb-primary'
                                : 'border-transparent text-fb-muted hover:text-fb-foreground',
                        )
                    "
                    @click="selectTab(tab.id)"
                    @keydown="handleTabKeydown($event, idx)"
                >
                    <span>{{ tab.label }}</span>
                    <span
                        v-if="tab.id === 'diff' && diffRows.length > 0"
                        class="rounded-full bg-fb-primary/15 px-1.5 py-0.5 text-[10px] font-semibold text-fb-primary"
                    >
                        {{ diffRows.length }}
                    </span>
                    <span
                        v-else-if="tab.id === 'network' && networkLogs.length > 0"
                        class="rounded-full bg-fb-border-subtle px-1.5 py-0.5 text-[10px] font-semibold text-fb-foreground"
                    >
                        {{ networkLogs.length }}
                    </span>
                    <span
                        v-else-if="tab.id === 'deprecations' && deprecationEntries.length > 0"
                        data-slot="inspector-deprecation-badge"
                        class="rounded-full bg-fb-warning px-1.5 py-0.5 text-[10px] font-semibold text-fb-warning-foreground"
                    >
                        {{ deprecationEntries.length }}
                    </span>
                </button>
            </div>

            <!-- Active Tab Panel -->
            <div
                tabindex="0"
                class="flex-1 overflow-auto p-3 text-xs focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-fb-ring"
            >
                <!-- 1. State -->
                <div
                    v-if="activeTab === 'state'"
                    :id="tabPanelId('state')"
                    role="tabpanel"
                    :aria-labelledby="tabButtonId('state')"
                    class="space-y-3"
                >
                    <dl v-if="stateMetadata" class="grid grid-cols-2 gap-2 sm:grid-cols-4">
                        <div class="rounded-[var(--radius-fb-input)] border border-fb-border-subtle bg-fb-surface-muted/50 px-2.5 py-1.5">
                            <dt class="text-[10px] uppercase tracking-wide text-fb-muted">State</dt>
                            <dd class="font-medium text-fb-foreground">{{ stateMetadata.formState }}</dd>
                        </div>
                        <div class="rounded-[var(--radius-fb-input)] border border-fb-border-subtle bg-fb-surface-muted/50 px-2.5 py-1.5">
                            <dt class="text-[10px] uppercase tracking-wide text-fb-muted">Step</dt>
                            <dd class="truncate font-medium text-fb-foreground">{{ stateMetadata.activeStep }}</dd>
                        </div>
                        <div class="rounded-[var(--radius-fb-input)] border border-fb-border-subtle bg-fb-surface-muted/50 px-2.5 py-1.5">
                            <dt class="text-[10px] uppercase tracking-wide text-fb-muted">Dirty</dt>
                            <dd class="font-medium text-fb-foreground">{{ stateMetadata.dirtyCount }}</dd>
                        </div>
                        <div class="rounded-[var(--radius-fb-input)] border border-fb-border-subtle bg-fb-surface-muted/50 px-2.5 py-1.5">
                            <dt class="text-[10px] uppercase tracking-wide text-fb-muted">Errors</dt>
                            <dd :class="cn('font-medium', stateMetadata.errorCount > 0 ? 'text-fb-danger' : 'text-fb-foreground')">
                                {{ stateMetadata.errorCount }}
                            </dd>
                        </div>
                    </dl>
                    <pre
                        data-slot="inspector-state-json"
                        class="overflow-x-auto rounded-[var(--radius-fb-input)] border border-fb-border-subtle bg-fb-surface-muted p-2.5 font-mono text-[11px] leading-relaxed text-fb-foreground"
                    >{{ maskedStateJson }}</pre>
                </div>

                <!-- 2. Dirty Diff -->
                <div
                    v-else-if="activeTab === 'diff'"
                    :id="tabPanelId('diff')"
                    role="tabpanel"
                    :aria-labelledby="tabButtonId('diff')"
                >
                    <p v-if="diffRows.length === 0" class="py-6 text-center text-fb-muted">
                        No dirty fields yet.
                    </p>
                    <div v-else class="overflow-x-auto rounded-[var(--radius-fb-input)] border border-fb-border-subtle">
                        <table class="w-full border-collapse text-start text-[11px]">
                            <thead class="bg-fb-surface-muted text-fb-muted">
                                <tr>
                                    <th scope="col" class="px-2.5 py-1.5 text-start font-semibold">Path</th>
                                    <th scope="col" class="px-2.5 py-1.5 text-start font-semibold">Before</th>
                                    <th scope="col" class="px-2.5 py-1.5 text-start font-semibold">After</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-fb-border-subtle">
                                <tr v-for="row in diffRows" :key="row.path">
                                    <td class="px-2.5 py-1.5 font-mono font-medium text-fb-foreground">
                                        {{ row.path }}
                                    </td>
                                    <td class="px-2.5 py-1.5 font-mono text-fb-muted">
                                        {{ row.before }}
                                    </td>
                                    <td class="px-2.5 py-1.5 font-mono text-fb-foreground">
                                        {{ row.after }}
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- 3. Conditions -->
                <div
                    v-else-if="activeTab === 'conditions'"
                    :id="tabPanelId('conditions')"
                    role="tabpanel"
                    :aria-labelledby="tabButtonId('conditions')"
                    class="space-y-2.5"
                >
                    <p v-if="conditionTraces.length === 0" class="py-6 text-center text-fb-muted">
                        No conditional rules defined on this form.
                    </p>
                    <article
                        v-for="trace in conditionTraces"
                        :key="trace.id"
                        class="space-y-1.5 rounded-[var(--radius-fb-input)] border border-fb-border-subtle bg-fb-surface p-2.5"
                    >
                        <header class="flex items-center justify-between gap-2">
                            <span class="truncate font-mono text-[11px] font-semibold text-fb-foreground">
                                {{ trace.owner }} · {{ trace.kind }}
                            </span>
                            <span
                                :class="
                                    cn(
                                        'shrink-0 rounded px-1.5 py-0.5 text-[10px] font-semibold',
                                        trace.result
                                            ? 'bg-fb-success/15 text-fb-success'
                                            : 'bg-fb-surface-muted text-fb-muted',
                                    )
                                "
                            >
                                {{ trace.result ? 'true' : 'false' }}
                            </span>
                        </header>
                        <ul class="space-y-1 text-[11px]">
                            <li
                                v-for="(leaf, leafIdx) in trace.leaves"
                                :key="`${trace.id}-leaf-${leafIdx}`"
                                class="flex flex-wrap items-center gap-x-2 gap-y-0.5 font-mono text-fb-muted"
                            >
                                <span class="text-fb-foreground">{{ leaf.field }}</span>
                                <span>{{ leaf.op }}</span>
                                <span>expected={{ formatPreviewValue(leaf.expected) }}</span>
                                <span>actual={{ formatPreviewValue(leaf.actual) }}</span>
                                <span
                                    :class="leaf.result ? 'font-semibold text-fb-success' : 'font-semibold text-fb-danger'"
                                >
                                    =&gt; {{ leaf.result ? 'true' : 'false' }}
                                </span>
                            </li>
                        </ul>
                    </article>
                </div>

                <!-- 4. Formulas -->
                <div
                    v-else-if="activeTab === 'formulas'"
                    :id="tabPanelId('formulas')"
                    role="tabpanel"
                    :aria-labelledby="tabButtonId('formulas')"
                    class="space-y-2.5"
                >
                    <p v-if="formulaEntries.length === 0" class="py-6 text-center text-fb-muted">
                        No computed variables or formulas defined on this form.
                    </p>
                    <article
                        v-for="entry in formulaEntries"
                        :key="entry.id"
                        class="space-y-1 rounded-[var(--radius-fb-input)] border border-fb-border-subtle bg-fb-surface p-2.5"
                    >
                        <header class="flex items-center justify-between gap-2">
                            <span class="font-mono text-[11px] font-semibold text-fb-foreground">
                                {{ entry.name }}
                            </span>
                            <span class="font-mono text-[11px] text-fb-primary">
                                {{ formatPreviewValue(entry.value) }}
                            </span>
                        </header>
                        <p class="font-mono text-[11px] text-fb-muted">
                            {{ entry.expression }}
                        </p>
                        <p v-if="entry.dependencies.length > 0" class="text-[10px] text-fb-muted">
                            Deps: {{ entry.dependencies.join(', ') }}
                        </p>
                    </article>
                </div>

                <!-- 5. Network Log -->
                <div
                    v-else-if="activeTab === 'network'"
                    :id="tabPanelId('network')"
                    role="tabpanel"
                    :aria-labelledby="tabButtonId('network')"
                    class="space-y-2"
                >
                    <div class="flex items-center justify-between">
                        <span class="text-[11px] text-fb-muted">
                            Latest {{ networkLogs.length }} request(s) (max {{ MAX_LOG_ENTRIES }})
                        </span>
                        <button
                            type="button"
                            class="fb-touch-target rounded-[var(--radius-fb-input)] border border-fb-border px-2 py-0.5 text-[11px] font-medium text-fb-foreground hover:bg-fb-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                            @click="clearNetworkLogs"
                        >
                            Clear
                        </button>
                    </div>
                    <p v-if="networkLogs.length === 0" class="py-6 text-center text-fb-muted">
                        No network activity recorded yet.
                    </p>
                    <div v-else class="overflow-x-auto rounded-[var(--radius-fb-input)] border border-fb-border-subtle">
                        <table class="w-full border-collapse text-start text-[11px]">
                            <thead class="bg-fb-surface-muted text-fb-muted">
                                <tr>
                                    <th scope="col" class="px-2 py-1 text-start font-semibold">Kind</th>
                                    <th scope="col" class="px-2 py-1 text-start font-semibold">Status</th>
                                    <th scope="col" class="px-2 py-1 text-start font-semibold">Duration</th>
                                    <th scope="col" class="px-2 py-1 text-start font-semibold">Paths</th>
                                    <th scope="col" class="px-2 py-1 text-start font-semibold">Errors</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-fb-border-subtle">
                                <tr v-for="entry in networkLogs" :key="`${entry.id}-${entry.timestamp}`">
                                    <td class="px-2 py-1 font-medium text-fb-foreground">
                                        {{ entry.kind }}
                                    </td>
                                    <td :class="cn('px-2 py-1 font-mono', entry.ok ? 'text-fb-success' : 'text-fb-danger')">
                                        {{ entry.status ?? '—' }}
                                    </td>
                                    <td class="px-2 py-1 font-mono text-fb-muted">
                                        {{ entry.durationMs }}ms
                                    </td>
                                    <td class="max-w-[10rem] truncate px-2 py-1 font-mono text-fb-muted">
                                        {{ entry.paths.length > 0 ? entry.paths.join(', ') : '—' }}
                                    </td>
                                    <td class="px-2 py-1 font-mono text-fb-muted">
                                        {{ entry.errorCount }}
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- 6. Deprecations -->
                <div
                    v-else-if="activeTab === 'deprecations'"
                    :id="tabPanelId('deprecations')"
                    role="tabpanel"
                    :aria-labelledby="tabButtonId('deprecations')"
                    class="space-y-2"
                >
                    <p v-if="deprecationEntries.length === 0" class="py-6 text-center text-fb-muted">
                        No deprecated fields reported.
                    </p>
                    <ul v-else class="space-y-2">
                        <li
                            v-for="item in deprecationEntries"
                            :key="item.path"
                            class="rounded-[var(--radius-fb-input)] border border-fb-warning/40 bg-fb-warning/10 p-2.5 text-[11px]"
                        >
                            <p class="font-mono font-semibold text-fb-foreground">{{ item.path }}</p>
                            <p class="mt-0.5 text-fb-muted">{{ item.message }}</p>
                        </li>
                    </ul>
                </div>

                <!-- 7. Preview as -->
                <div
                    v-if="previewTabOpened"
                    v-show="activeTab === 'preview-as'"
                    :id="tabPanelId('preview-as')"
                    role="tabpanel"
                    :aria-labelledby="tabButtonId('preview-as')"
                >
                    <LazyPreviewAsPanel
                        :runtime="activeRuntime"
                        :controller="previewController"
                        :endpoint="effectivePreviewEndpoint"
                        :subjects-endpoint="effectivePreviewSubjectsEndpoint"
                        :personas="effectivePreviewPersonas"
                        :allow-real-users="effectivePreviewAllowRealUsers"
                    />
                </div>

                <!-- 8. Dependency Graph -->
                <div
                    v-if="activeTab === 'graph' && schemaWithDev"
                    :id="tabPanelId('graph')"
                    role="tabpanel"
                    :aria-labelledby="tabButtonId('graph')"
                >
                    <LazyDependencyGraph
                        :schema="schemaWithDev"
                        :values="activeRuntime?.values"
                        :computed-variables="activeRuntime?.computedVariables?.value"
                        :max-rendered-nodes="effectiveGraphMaxRenderedNodes"
                    />
                </div>
            </div>
        </section>
    </div>
</template>
