import {
    computed,
    readonly,
    shallowRef,
    toValue,
    type ComputedRef,
    type MaybeRefOrGetter,
    type Ref,
} from 'vue';
import { evaluateCondition } from '../engine/evaluateCondition';
import { buildDependencyGraph } from '../engine/graph';
import {
    getBlockBuilderKeys,
    getBlockDefinitions,
    getByPath,
    isBlockBuilderNode,
    isPlainObject,
    resolveFieldPath,
} from '../engine/path';
import {
    REDACTED_MASK,
    collectRedactedPaths,
    isPathRedacted,
    redactValues,
} from '../engine/redact';
import { REPEATER_COMPONENTS } from '../registry/constants';
import type {
    DependencyGraph,
    ExplainConditionTrace,
    ExplainLeaf,
    ExplainTrace,
    GraphCycle,
    GraphNodeSelectedEventPayload,
} from '../types/dev-tooling';
import type { RepeaterRowScope } from '../types/runtime';
import type { ConditionAst, FormSchema, SchemaNode } from '../types/schema';

export const DEFAULT_MAX_RENDERED_GRAPH_NODES = 400;
const VARIABLE_REF_RE = /^\$([A-Za-z_][A-Za-z0-9_]*)$/;

export interface UseDependencyGraphOptions {
    values?: MaybeRefOrGetter<Record<string, unknown>>;
    computedVariables?: MaybeRefOrGetter<Record<string, unknown>>;
    maxRenderedNodes?: MaybeRefOrGetter<number>;
    onNodeSelected?: (payload: GraphNodeSelectedEventPayload) => void;
}

export interface UseDependencyGraphReturn {
    graph: ComputedRef<DependencyGraph>;
    selectedNodeId: Readonly<Ref<string | null>>;
    cycleByNodeId: ComputedRef<ReadonlyMap<string, GraphCycle>>;
    maxRenderedNodes: ComputedRef<number>;
    isLargeGraph: ComputedRef<boolean>;
    selectNode: (nodeId: string | null) => void;
    explain: (nodeId: string) => ExplainTrace;
}

interface IndexedNode {
    nodeId: string;
    node: SchemaNode;
    rowScope: RepeaterRowScope | null;
}

function resolveWildcardNodeId(
    rawPath: string,
    wildcardPrefix: string,
    containerPath: string,
    containerName: string,
): string {
    const trimmed = rawPath.startsWith('$.') ? rawPath.slice(2) : rawPath;
    if (!wildcardPrefix) {
        return trimmed;
    }
    let relative = trimmed;
    if (containerPath && relative.startsWith(`${containerPath}.`)) {
        relative = relative.slice(containerPath.length + 1);
    } else if (containerName && relative.startsWith(`${containerName}.`)) {
        relative = relative.slice(containerName.length + 1);
    }
    return relative ? `${wildcardPrefix}.${relative}` : wildcardPrefix;
}

function collectTaintedVariables(
    schema: FormSchema,
    redactedPaths: readonly string[],
): Set<string> {
    const tainted = new Set<string>();
    const vars = schema.computedVariables ?? [];
    if (vars.length === 0 || redactedPaths.length === 0) {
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
                isPathRedacted(resolveFieldPath(dep, null), redactedPaths),
            );
            const varTainted = cv.dependencies.variables.some((depVar) => tainted.has(depVar));
            if (fieldTainted || varTainted) {
                tainted.add(cv.name);
                changed = true;
            }
        }
    }

    return tainted;
}

function isConditionAst(value: unknown): value is ConditionAst {
    if (!isPlainObject(value)) {
        return false;
    }
    if (Array.isArray(value.and) || Array.isArray(value.or) || isPlainObject(value.not)) {
        return true;
    }
    if (typeof value.op !== 'string') {
        return false;
    }
    if (value.op === 'and' || value.op === 'or') {
        return Array.isArray(value.rules);
    }
    if (value.op === 'not') {
        return isPlainObject(value.rule);
    }
    if (value.op === 'const') {
        return typeof value.value === 'boolean';
    }
    if (value.op === 'server') {
        return typeof value.key === 'string';
    }
    return typeof value.field === 'string';
}

function collectConditionLeaves(
    ast: ConditionAst | null | undefined,
    state: Record<string, unknown>,
    rowScope: RepeaterRowScope | null,
    variables: Record<string, unknown>,
    redactedPaths: readonly string[],
    taintedVars: ReadonlySet<string>,
    out: ExplainLeaf[],
): void {
    if (!ast || !isPlainObject(ast)) {
        return;
    }

    if ('and' in ast && Array.isArray(ast.and)) {
        for (const child of ast.and) {
            collectConditionLeaves(child, state, rowScope, variables, redactedPaths, taintedVars, out);
        }
        return;
    }
    if ('or' in ast && Array.isArray(ast.or)) {
        for (const child of ast.or) {
            collectConditionLeaves(child, state, rowScope, variables, redactedPaths, taintedVars, out);
        }
        return;
    }
    if ('not' in ast && isConditionAst(ast.not)) {
        collectConditionLeaves(ast.not, state, rowScope, variables, redactedPaths, taintedVars, out);
        return;
    }

    const leaf = ast as unknown as Record<string, unknown>;
    const op = typeof leaf.op === 'string' ? leaf.op : 'unknown';

    if (op === 'and' || op === 'or') {
        if (Array.isArray(leaf.rules)) {
            for (const rule of leaf.rules) {
                collectConditionLeaves(
                    rule as ConditionAst,
                    state,
                    rowScope,
                    variables,
                    redactedPaths,
                    taintedVars,
                    out,
                );
            }
        }
        return;
    }
    if (op === 'not' && isPlainObject(leaf.rule)) {
        collectConditionLeaves(
            leaf.rule as unknown as ConditionAst,
            state,
            rowScope,
            variables,
            redactedPaths,
            taintedVars,
            out,
        );
        return;
    }

    const field = typeof leaf.field === 'string' ? leaf.field : '';
    const varMatch = VARIABLE_REF_RE.exec(field);

    if (varMatch && varMatch[1] !== undefined) {
        const varName = varMatch[1];
        const isVarRedacted = taintedVars.has(varName);
        const rawActual = Object.prototype.hasOwnProperty.call(variables, varName)
            ? variables[varName]
            : null;
        const safeActual = isVarRedacted ? REDACTED_MASK : redactValues(rawActual, redactedPaths);
        const safeExpected = isVarRedacted ? REDACTED_MASK : redactValues(leaf.value, redactedPaths);
        out.push({
            field,
            resolvedPath: field,
            op,
            expected: safeExpected,
            actual: safeActual,
            result: evaluateCondition(ast, state, rowScope, true, variables),
            redacted: isVarRedacted || safeActual === REDACTED_MASK || safeExpected === REDACTED_MASK,
        });
        return;
    }

    const resolvedPath = field ? resolveFieldPath(field, rowScope) : '';
    const redacted =
        (resolvedPath !== '' && isPathRedacted(resolvedPath, redactedPaths)) ||
        (field !== '' && isPathRedacted(field, redactedPaths));
    const rawActual = field ? getByPath(state, field, rowScope) : null;
    const actual = redacted ? REDACTED_MASK : redactValues(rawActual, redactedPaths);
    const expected = redacted ? REDACTED_MASK : redactValues(leaf.value, redactedPaths);

    out.push({
        field,
        resolvedPath,
        op,
        expected,
        actual,
        result: evaluateCondition(ast, state, rowScope, true, variables),
        redacted,
    });
}

function indexSchemaNodes(schema: FormSchema): Map<string, IndexedNode> {
    const index = new Map<string, IndexedNode>();

    const walk = (
        nodes: readonly SchemaNode[],
        wildcardPrefix: string,
        containerPath: string,
        containerName: string,
        rowScope: RepeaterRowScope | null,
    ): void => {
        for (const node of nodes) {
            if (node.nodeType === 'field' || node.nodeType === 'display') {
                const nodeId = resolveWildcardNodeId(
                    node.path || node.name,
                    wildcardPrefix,
                    containerPath,
                    containerName,
                );
                index.set(nodeId, { nodeId, node, rowScope });
                continue;
            }

            const resolvedContainerPath = resolveWildcardNodeId(
                node.path || node.name,
                wildcardPrefix,
                containerPath,
                containerName,
            );
            const containerId = `container:${resolvedContainerPath}`;
            index.set(containerId, { nodeId: containerId, node, rowScope });

            const concreteContainerPath = node.path.startsWith('$.')
                ? node.path.slice(2)
                : node.path;

            if (REPEATER_COMPONENTS.has(node.component)) {
                const nextPrefix = resolvedContainerPath ? `${resolvedContainerPath}.*` : '*';
                const nextScope: RepeaterRowScope = {
                    path: nextPrefix,
                    index: -1,
                    row: {},
                    parent: rowScope,
                };
                walk(node.children ?? [], nextPrefix, concreteContainerPath, node.name, nextScope);
                continue;
            }

            if (isBlockBuilderNode(node)) {
                const { dataKey } = getBlockBuilderKeys(node);
                const nextPrefix = resolvedContainerPath
                    ? `${resolvedContainerPath}.*.${dataKey}`
                    : `*.${dataKey}`;
                const nextScope: RepeaterRowScope = {
                    path: nextPrefix,
                    index: -1,
                    row: {},
                    parent: rowScope,
                };
                for (const block of getBlockDefinitions(node)) {
                    walk(block.children ?? [], nextPrefix, concreteContainerPath, node.name, nextScope);
                }
                continue;
            }

            walk(node.children ?? [], wildcardPrefix, containerPath, containerName, rowScope);
        }
    };

    if (Array.isArray(schema.schema)) {
        walk(schema.schema, '', '', '', null);
    }

    return index;
}

export function useDependencyGraph(
    schemaRef: MaybeRefOrGetter<FormSchema>,
    options: UseDependencyGraphOptions = {},
): UseDependencyGraphReturn {
    const selectedNodeId = shallowRef<string | null>(null);

    const graph = computed<DependencyGraph>(() => buildDependencyGraph(toValue(schemaRef)));

    const maxRenderedNodes = computed<number>(() => {
        const value = toValue(options.maxRenderedNodes);
        return typeof value === 'number' && Number.isFinite(value) && value > 0
            ? Math.floor(value)
            : DEFAULT_MAX_RENDERED_GRAPH_NODES;
    });

    const isLargeGraph = computed<boolean>(
        () => graph.value.nodes.length > maxRenderedNodes.value,
    );

    const cycleByNodeId = computed<ReadonlyMap<string, GraphCycle>>(() => {
        const map = new Map<string, GraphCycle>();
        for (const cycle of graph.value.cycles) {
            for (const nodeId of cycle.nodeIds) {
                const existing = map.get(nodeId);
                // Prefer error severity when a node participates in a value-flow cycle.
                if (!existing || (existing.severity === 'warning' && cycle.severity === 'error')) {
                    map.set(nodeId, cycle);
                }
            }
        }
        return map;
    });

    const indexedNodes = computed<Map<string, IndexedNode>>(() =>
        indexSchemaNodes(toValue(schemaRef)),
    );

    const redactedPaths = computed<string[]>(() => collectRedactedPaths(toValue(schemaRef)));

    const taintedVariables = computed<Set<string>>(() =>
        collectTaintedVariables(toValue(schemaRef), redactedPaths.value),
    );

    function selectNode(nodeId: string | null): void {
        selectedNodeId.value = nodeId;
        if (nodeId !== null) {
            options.onNodeSelected?.({ nodeId });
        }
    }

    function explain(nodeId: string): ExplainTrace {
        const currentGraph = graph.value;
        const graphNode = currentGraph.nodes.find((n) => n.id === nodeId);
        const upstream = currentGraph.edges.filter((e) => e.to === nodeId);
        const downstream = currentGraph.edges.filter((e) => e.from === nodeId);
        const cycle = cycleByNodeId.value.get(nodeId) ?? null;

        if (!graphNode || graphNode.ghost) {
            return {
                nodeId,
                exists: Boolean(graphNode),
                ghost: graphNode?.ghost === true,
                visible: null,
                disabled: null,
                readonly: null,
                required: null,
                conditions: [],
                upstream,
                downstream,
                cycle,
            };
        }

        const entry = indexedNodes.value.get(nodeId);
        const state = toValue(options.values) ?? {};
        const variables = toValue(options.computedVariables) ?? {};
        const patterns = redactedPaths.value;
        const taintedVars = taintedVariables.value;
        const conditions: ExplainConditionTrace[] = [];

        const traceKind = (
            kind: string,
            ast: ConditionAst | null | undefined,
            defaultWhenNull: boolean,
        ): boolean | null => {
            if (!ast) {
                return defaultWhenNull;
            }
            const leaves: ExplainLeaf[] = [];
            collectConditionLeaves(ast, state, entry?.rowScope ?? null, variables, patterns, taintedVars, leaves);
            const result = evaluateCondition(ast, state, entry?.rowScope ?? null, defaultWhenNull, variables);
            conditions.push({ kind, result, leaves });
            return result;
        };

        if (!entry) {
            return {
                nodeId,
                exists: true,
                ghost: false,
                visible: null,
                disabled: null,
                readonly: null,
                required: null,
                conditions,
                upstream,
                downstream,
                cycle,
            };
        }

        if (entry.node.nodeType === 'field') {
            const visible = traceKind('visible', entry.node.conditions.visible, true);
            const disabled = traceKind('disabled', entry.node.conditions.disabled, false);
            const readonlyState = traceKind('readonly', entry.node.conditions.readonly, false);
            const required = traceKind('required', entry.node.conditions.required, entry.node.required);
            traceKind('fetch', entry.node.conditions.fetch, true);
            entry.node.overrides.forEach((override, idx) => {
                traceKind(`override[${idx}]`, override.when, false);
            });
            return {
                nodeId,
                exists: true,
                ghost: false,
                visible,
                disabled,
                readonly: readonlyState,
                required,
                conditions,
                upstream,
                downstream,
                cycle,
            };
        }

        if (entry.node.nodeType === 'display') {
            const visible = traceKind('visible', entry.node.conditions.visible, true);
            entry.node.overrides.forEach((override, idx) => {
                traceKind(`override[${idx}]`, override.when, false);
            });
            return {
                nodeId,
                exists: true,
                ghost: false,
                visible,
                disabled: null,
                readonly: null,
                required: null,
                conditions,
                upstream,
                downstream,
                cycle,
            };
        }

        const visible = traceKind('visible', entry.node.conditions.visible, true);
        const disabled = traceKind('disabled', entry.node.conditions.disabled, false);
        const readonlyState = traceKind('readonly', entry.node.conditions.readonly, false);

        return {
            nodeId,
            exists: true,
            ghost: false,
            visible,
            disabled,
            readonly: readonlyState,
            required: null,
            conditions,
            upstream,
            downstream,
            cycle,
        };
    }

    return {
        graph,
        selectedNodeId: readonly(selectedNodeId),
        cycleByNodeId,
        maxRenderedNodes,
        isLargeGraph,
        selectNode,
        explain,
    };
}
