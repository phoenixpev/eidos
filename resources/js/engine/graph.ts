/**
 * Pure, framework-free dependency graph builder and Tarjan SCC cycle detector.
 * Contains zero DOM or Vue imports so it can move directly into @eidos/form-builder-core.
 */
import { REPEATER_COMPONENTS } from '../registry/constants';
import {
    VALUE_FLOW_EDGE_KINDS,
    type DependencyGraph,
    type GraphCycle,
    type GraphEdge,
    type GraphEdgeKind,
    type GraphNode,
} from '../types/dev-tooling';
import type {
    ComputedVariableSchema,
    ConditionAst,
    ContainerSchema,
    FieldDefaultFromConfig,
    FieldFormulaConfig,
    FormSchema,
    FormulaAst,
    SchemaNode,
} from '../types/schema';
import type { ConditionAstV2 } from '../types/engine';
import { collectFormulaDependencies } from './formula/parser';
import {
    getBlockBuilderKeys,
    getBlockDefinitions,
    isBlockBuilderNode,
    isPlainObject,
} from './path';

const VALUE_FLOW_SET = new Set<GraphEdgeKind>(VALUE_FLOW_EDGE_KINDS);
const PIPING_TARGET_RE = /^(?:\$\.|(?:\.\.\/)+)?[A-Za-z0-9_$-]+(?:\.[A-Za-z0-9_*-]+)*$/;
const EXTERNAL_VAR_PREFIXES = ['$context.', '$user.'] as const;
const CONTAINER_PREFIX = 'container:' as const;
const GHOST_NODE_LABEL = 'not visible to you' as const;

const DISPLAY_PIPING_KEYS = ['content', 'title', 'message', 'body', 'text', 'description'] as const;

function compareCodeUnits(a: string, b: string): number {
    if (a < b) {
        return -1;
    }
    if (a > b) {
        return 1;
    }
    return 0;
}

export function isValueFlowEdgeKind(kind: GraphEdgeKind): boolean {
    return VALUE_FLOW_SET.has(kind);
}

function isExternalOrLoopRef(ref: string): boolean {
    if (ref === '$index' || ref === '' || ref === '$') {
        return true;
    }
    return EXTERNAL_VAR_PREFIXES.some((prefix) => ref.startsWith(prefix));
}

function findClosingBraces(template: string, start: number): number | null {
    let quote: string | null = null;
    let escaped = false;
    for (let i = start; i < template.length - 1; i += 1) {
        const ch = template[i];
        if (quote !== null) {
            if (escaped) {
                escaped = false;
                continue;
            }
            if (ch === '\\') {
                escaped = true;
                continue;
            }
            if (ch === quote) {
                quote = null;
            }
            continue;
        }
        if (ch === '"' || ch === "'") {
            quote = ch;
            continue;
        }
        if (ch === '}' && template[i + 1] === '}') {
            return i;
        }
    }
    return null;
}

/**
 * Extracts raw field/variable paths referenced by `{{ path | filter }}` answer-piping placeholders.
 * Respects escaped `\{{` sequences and ignores filter arguments such as `fallback: "..."`.
 */
export function extractPipingReferences(template: string): string[] {
    if (!template || !template.includes('{{')) {
        return [];
    }

    const refs: string[] = [];
    let offset = 0;

    while (offset < template.length) {
        const openPos = template.indexOf('{{', offset);
        if (openPos === -1) {
            break;
        }
        if (openPos > offset && template[openPos - 1] === '\\') {
            offset = openPos + 2;
            continue;
        }
        const closePos = findClosingBraces(template, openPos + 2);
        if (closePos === null) {
            break;
        }
        const inner = template.slice(openPos + 2, closePos).trim();
        const pipeIdx = inner.indexOf('|');
        const target = (pipeIdx === -1 ? inner : inner.slice(0, pipeIdx)).trim();
        if (target && PIPING_TARGET_RE.test(target) && !isExternalOrLoopRef(target)) {
            refs.push(target);
        }
        offset = closePos + 2;
    }

    return refs;
}

function resolveWildcardPath(
    rawPath: string,
    rowPrefix: string | null,
    containerPath: string,
    containerName: string,
): string {
    const trimmed = rawPath.startsWith('$.') ? rawPath.slice(2) : rawPath;
    if (!rowPrefix) {
        return trimmed;
    }

    let relative = trimmed;
    if (containerPath && relative.startsWith(`${containerPath}.`)) {
        relative = relative.slice(containerPath.length + 1);
    } else if (containerName && relative.startsWith(`${containerName}.`)) {
        relative = relative.slice(containerName.length + 1);
    }

    if (!relative) {
        return rowPrefix;
    }
    return `${rowPrefix}.${relative}`;
}

function resolveGraphReference(rawRef: string, rowFrames: readonly string[]): string | null {
    const trimmed = rawRef.trim();
    if (!trimmed || isExternalOrLoopRef(trimmed)) {
        return null;
    }

    if (trimmed.startsWith('$') && !trimmed.startsWith('$.')) {
        return trimmed;
    }

    const currentPrefix = rowFrames.length > 0 ? rowFrames[rowFrames.length - 1] ?? null : null;

    if (trimmed.startsWith('$.')) {
        const tail = trimmed.slice(2);
        if (!tail) {
            return null;
        }
        return currentPrefix ? `${currentPrefix}.${tail}` : tail;
    }

    if (trimmed.startsWith('../')) {
        let remaining = trimmed;
        let depth = rowFrames.length;
        while (remaining.startsWith('../')) {
            remaining = remaining.slice(3);
            if (depth > 0) {
                depth -= 1;
            }
        }
        if (!remaining) {
            return null;
        }
        const targetPrefix = depth > 0 ? rowFrames[depth - 1] ?? null : null;
        return targetPrefix ? `${targetPrefix}.${remaining}` : remaining;
    }

    return trimmed;
}

function collectFormulaAstV1Deps(ast: FormulaAst, outFields: Set<string>, outVars: Set<string>): void {
    switch (ast.type) {
        case 'literal':
            return;
        case 'ref':
            if (ast.path) {
                outFields.add(ast.path);
            }
            return;
        case 'var':
            if (ast.name) {
                outVars.add(ast.name);
            }
            return;
        case 'unary':
            collectFormulaAstV1Deps(ast.arg, outFields, outVars);
            return;
        case 'binary':
            collectFormulaAstV1Deps(ast.left, outFields, outVars);
            collectFormulaAstV1Deps(ast.right, outFields, outVars);
            return;
        case 'call':
            for (const arg of ast.args) {
                collectFormulaAstV1Deps(arg, outFields, outVars);
            }
            return;
    }
}

function collectFromFormulaSpec(
    spec: FieldFormulaConfig | ComputedVariableSchema | string | null | undefined,
    rowFrames: readonly string[],
): string[] {
    if (!spec) {
        return [];
    }

    const out = new Set<string>();

    const addRef = (raw: string): void => {
        const resolved = resolveGraphReference(raw, rowFrames);
        if (resolved) {
            out.add(resolved);
        }
    };

    if (typeof spec === 'string') {
        try {
            for (const dep of collectFormulaDependencies(spec)) {
                addRef(dep);
            }
        } catch {
            // Malformed formulas are reported by formula linters; graph builder stays total.
        }
        return Array.from(out);
    }

    if (spec.dependencies) {
        for (const fieldRef of spec.dependencies.fields ?? []) {
            addRef(fieldRef);
        }
        for (const varName of spec.dependencies.variables ?? []) {
            if (varName) {
                addRef(varName.startsWith('$') ? varName : `$${varName}`);
            }
        }
        return Array.from(out);
    }

    if (spec.ast && typeof spec.ast === 'object') {
        const fields = new Set<string>();
        const vars = new Set<string>();
        collectFormulaAstV1Deps(spec.ast, fields, vars);
        for (const fieldRef of fields) {
            addRef(fieldRef);
        }
        for (const varName of vars) {
            addRef(varName.startsWith('$') ? varName : `$${varName}`);
        }
        return Array.from(out);
    }

    if (typeof spec.expression === 'string' && spec.expression.length > 0) {
        try {
            for (const dep of collectFormulaDependencies(spec.expression)) {
                addRef(dep);
            }
        } catch {
            // Ignore malformed expressions cleanly.
        }
    }

    return Array.from(out);
}

interface ConditionRefs {
    refs: string[];
    serverKeys: string[];
}

function collectConditionRefs(
    ast: ConditionAst | ConditionAstV2 | null | undefined,
    rowFrames: readonly string[],
): ConditionRefs {
    const refs = new Set<string>();
    const serverKeys = new Set<string>();

    const walk = (node: unknown, currentFrames: readonly string[]): void => {
        if (!isPlainObject(node)) {
            return;
        }

        // v1 combinators
        if (Array.isArray(node.and)) {
            for (const child of node.and) {
                walk(child, currentFrames);
            }
            return;
        }
        if (Array.isArray(node.or)) {
            for (const child of node.or) {
                walk(child, currentFrames);
            }
            return;
        }
        if (isPlainObject(node.not)) {
            walk(node.not, currentFrames);
            return;
        }

        const op = node.op;
        // v2 combinators
        if (op === 'and' || op === 'or') {
            if (Array.isArray(node.rules)) {
                for (const child of node.rules) {
                    walk(child, currentFrames);
                }
            }
            return;
        }
        if (op === 'not') {
            walk(node.rule, currentFrames);
            return;
        }
        if (op === 'const') {
            return;
        }
        if (op === 'server') {
            if (typeof node.key === 'string' && node.key.length > 0) {
                serverKeys.add(node.key);
            }
            return;
        }

        let nextFrames = currentFrames;
        if (typeof node.field === 'string' && node.field.length > 0) {
            const resolvedField = resolveGraphReference(node.field, currentFrames);
            if (resolvedField) {
                refs.add(resolvedField);
                if (op === 'any' || op === 'all' || op === 'none' || op === 'count') {
                    nextFrames = [...currentFrames, `${resolvedField}.*`];
                }
            }
        }

        if (typeof node.valueField === 'string' && node.valueField.length > 0) {
            const resolvedValueField = resolveGraphReference(node.valueField, currentFrames);
            if (resolvedValueField) {
                refs.add(resolvedValueField);
            }
        }

        if (isPlainObject(node.where)) {
            walk(node.where, nextFrames);
        }
    };

    walk(ast, rowFrames);

    return {
        refs: Array.from(refs),
        serverKeys: Array.from(serverKeys),
    };
}

function readHiddenCondition(conditions: unknown): ConditionAst | ConditionAstV2 | null {
    if (!isPlainObject(conditions)) {
        return null;
    }
    const hidden = conditions.hidden;
    return isPlainObject(hidden) ? (hidden as ConditionAst | ConditionAstV2) : null;
}

/**
 * Iterative Tarjan strongly connected components algorithm.
 * Ghost nodes (`node.ghost === true`) are excluded from cycle participation.
 * Severity is `'error'` if the SCC contains any value-flow edge (pure value-flow or mixed),
 * and `'warning'` if all internal edges are condition/non-value-flow edges.
 */
export function findGraphCycles(
    nodes: readonly GraphNode[],
    edges: readonly GraphEdge[],
): GraphCycle[] {
    const activeIds = new Set<string>();
    for (const node of nodes) {
        if (!node.ghost) {
            activeIds.add(node.id);
        }
    }

    const adj = new Map<string, Set<string>>();
    const edgeKinds = new Map<string, GraphEdgeKind[]>();
    const selfLoops = new Set<string>();

    for (const id of activeIds) {
        adj.set(id, new Set<string>());
    }

    for (const edge of edges) {
        if (!activeIds.has(edge.from) || !activeIds.has(edge.to)) {
            continue;
        }
        adj.get(edge.from)?.add(edge.to);
        const key = `${edge.from}\0${edge.to}`;
        const list = edgeKinds.get(key) ?? [];
        list.push(edge.kind);
        edgeKinds.set(key, list);
        if (edge.from === edge.to) {
            selfLoops.add(edge.from);
        }
    }

    const sortedNodes = Array.from(activeIds).sort(compareCodeUnits);
    const sortedAdj = new Map<string, string[]>();
    for (const id of sortedNodes) {
        sortedAdj.set(id, Array.from(adj.get(id) ?? []).sort(compareCodeUnits));
    }

    let nextIndex = 0;
    const indices = new Map<string, number>();
    const lowlink = new Map<string, number>();
    const onStack = new Set<string>();
    const tarjanStack: string[] = [];
    const cycles: GraphCycle[] = [];

    interface Frame {
        id: string;
        neighborIndex: number;
    }

    for (const root of sortedNodes) {
        if (indices.has(root)) {
            continue;
        }

        const callStack: Frame[] = [{ id: root, neighborIndex: 0 }];
        indices.set(root, nextIndex);
        lowlink.set(root, nextIndex);
        nextIndex += 1;
        tarjanStack.push(root);
        onStack.add(root);

        while (callStack.length > 0) {
            const top = callStack[callStack.length - 1];
            if (!top) {
                break;
            }
            const neighbors = sortedAdj.get(top.id) ?? [];

            if (top.neighborIndex < neighbors.length) {
                const neighbor = neighbors[top.neighborIndex];
                top.neighborIndex += 1;
                if (neighbor === undefined) {
                    continue;
                }

                if (!indices.has(neighbor)) {
                    indices.set(neighbor, nextIndex);
                    lowlink.set(neighbor, nextIndex);
                    nextIndex += 1;
                    tarjanStack.push(neighbor);
                    onStack.add(neighbor);
                    callStack.push({ id: neighbor, neighborIndex: 0 });
                } else if (onStack.has(neighbor)) {
                    const currentLow = lowlink.get(top.id) ?? 0;
                    const neighborIdx = indices.get(neighbor) ?? 0;
                    if (neighborIdx < currentLow) {
                        lowlink.set(top.id, neighborIdx);
                    }
                }
                continue;
            }

            callStack.pop();
            const parent = callStack[callStack.length - 1];
            if (parent) {
                const parentLow = lowlink.get(parent.id) ?? 0;
                const childLow = lowlink.get(top.id) ?? 0;
                if (childLow < parentLow) {
                    lowlink.set(parent.id, childLow);
                }
            }

            if (lowlink.get(top.id) === indices.get(top.id)) {
                const component: string[] = [];
                while (tarjanStack.length > 0) {
                    const member = tarjanStack.pop();
                    if (member === undefined) {
                        break;
                    }
                    onStack.delete(member);
                    component.push(member);
                    if (member === top.id) {
                        break;
                    }
                }

                const single = component[0];
                const isCycle =
                    component.length > 1 || (component.length === 1 && single !== undefined && selfLoops.has(single));

                if (isCycle) {
                    component.sort(compareCodeUnits);
                    const memberSet = new Set(component);
                    let hasValueFlow = false;

                    for (const from of component) {
                        for (const to of sortedAdj.get(from) ?? []) {
                            if (!memberSet.has(to)) {
                                continue;
                            }
                            const kinds = edgeKinds.get(`${from}\0${to}`) ?? [];
                            if (kinds.some(isValueFlowEdgeKind)) {
                                hasValueFlow = true;
                                break;
                            }
                        }
                        if (hasValueFlow) {
                            break;
                        }
                    }

                    cycles.push({
                        nodeIds: component,
                        severity: hasValueFlow ? 'error' : 'warning',
                    });
                }
            }
        }
    }

    cycles.sort((a, b) => compareCodeUnits(a.nodeIds.join('\0'), b.nodeIds.join('\0')));
    return cycles;
}

/**
 * Builds the canonical DependencyGraph from a serialized FormSchema.
 * Handles all 14 EdgeKinds, wildcard repeater scopes, computed variables,
 * server conditions, answer piping, lookup maps, defaults, and ghost nodes.
 */
export function buildDependencyGraph(schema: FormSchema): DependencyGraph {
    const nodeMap = new Map<string, GraphNode>();
    const containerIdsByPath = new Map<string, string>();
    const edgeSet = new Set<string>();
    const edges: GraphEdge[] = [];
    const rawEdges: Array<{ from: string; to: string; kind: GraphEdgeKind }> = [];
    const serverConditions = schema.serverConditions ?? {};

    const ensureNode = (node: GraphNode): void => {
        if (!nodeMap.has(node.id)) {
            nodeMap.set(node.id, node);
        }
    };

    const recordEdge = (from: string, to: string, kind: GraphEdgeKind): void => {
        if (!from || !to) {
            return;
        }
        rawEdges.push({ from, to, kind });
    };

    const addConditionEdges = (
        ownerId: string,
        ast: ConditionAst | ConditionAstV2 | null | undefined,
        kind: GraphEdgeKind,
        rowFrames: readonly string[],
    ): void => {
        if (!ast) {
            return;
        }
        const { refs, serverKeys } = collectConditionRefs(ast, rowFrames);
        for (const ref of refs) {
            recordEdge(ref, ownerId, kind);
        }
        for (const key of serverKeys) {
            const spec = serverConditions[key];
            if (!spec || !Array.isArray(spec.dependsOn)) {
                continue;
            }
            for (const dep of spec.dependsOn) {
                const resolved = resolveGraphReference(dep, rowFrames);
                if (resolved) {
                    recordEdge(resolved, ownerId, 'server_condition');
                }
            }
        }
    };

    const addPipingEdges = (
        ownerId: string,
        texts: ReadonlyArray<string | null | undefined>,
        rowFrames: readonly string[],
    ): void => {
        for (const text of texts) {
            if (typeof text !== 'string' || !text.includes('{{')) {
                continue;
            }
            for (const ref of extractPipingReferences(text)) {
                const resolved = resolveGraphReference(ref, rowFrames);
                if (resolved) {
                    recordEdge(resolved, ownerId, 'piping');
                }
            }
        }
    };

    const addDefaultFromEdges = (
        ownerId: string,
        defaultFrom: FieldDefaultFromConfig | null | undefined,
        rowFrames: readonly string[],
    ): void => {
        if (!defaultFrom) {
            return;
        }
        if (defaultFrom.kind === 'field') {
            const resolved = resolveGraphReference(defaultFrom.source, rowFrames);
            if (resolved) {
                recordEdge(resolved, ownerId, 'default_from');
            }
            return;
        }
        for (const dep of collectFromFormulaSpec(defaultFrom, rowFrames)) {
            recordEdge(dep, ownerId, 'default_from');
        }
    };

    // Computed variables
    for (const computedVar of schema.computedVariables ?? []) {
        const varId = computedVar.name.startsWith('$')
            ? computedVar.name
            : `$${computedVar.name}`;
        ensureNode({
            id: varId,
            type: 'computed',
            label: varId,
        });
        for (const dep of collectFromFormulaSpec(computedVar, [])) {
            recordEdge(dep, varId, 'formula');
        }
    }

    const walk = (
        nodes: readonly SchemaNode[],
        rowFrames: readonly string[],
        parentContainerPath: string,
        parentContainerName: string,
    ): void => {
        const rowPrefix = rowFrames.length > 0 ? rowFrames[rowFrames.length - 1] ?? null : null;
        for (const node of nodes) {
            if (node.nodeType === 'field') {
                const nodeId = resolveWildcardPath(
                    node.path || node.name,
                    rowPrefix,
                    parentContainerPath,
                    parentContainerName,
                );
                ensureNode({
                    id: nodeId,
                    type: 'field',
                    label: node.label || nodeId,
                });

                addConditionEdges(nodeId, node.conditions.visible, 'condition.visible', rowFrames);
                addConditionEdges(nodeId, readHiddenCondition(node.conditions), 'condition.hidden', rowFrames);
                addConditionEdges(nodeId, node.conditions.disabled, 'condition.disabled', rowFrames);
                addConditionEdges(nodeId, node.conditions.readonly, 'condition.readonly', rowFrames);
                addConditionEdges(nodeId, node.conditions.required, 'condition.required', rowFrames);
                addConditionEdges(nodeId, node.conditions.fetch, 'condition.fetch', rowFrames);

                for (const override of node.overrides ?? []) {
                    addConditionEdges(nodeId, override.when, 'condition.override', rowFrames);
                }

                if (node.formula) {
                    for (const dep of collectFromFormulaSpec(node.formula, rowFrames)) {
                        recordEdge(dep, nodeId, 'formula');
                    }
                }

                const remoteDeps = node.remote?.dependsOn ?? [];
                for (const dep of remoteDeps) {
                    const resolved = resolveGraphReference(dep, rowFrames);
                    if (resolved) {
                        recordEdge(resolved, nodeId, 'remote.depends_on');
                    }
                }

                if (!node.formula && node.component !== 'calculated' && Array.isArray(node.dependsOn)) {
                    for (const dep of node.dependsOn) {
                        const resolved = resolveGraphReference(dep, rowFrames);
                        if (resolved) {
                            recordEdge(resolved, nodeId, 'remote.depends_on');
                        }
                    }
                }

                if (node.lookup) {
                    for (const dep of node.lookup.dependsOn ?? []) {
                        const resolved = resolveGraphReference(dep, rowFrames);
                        if (resolved) {
                            recordEdge(resolved, nodeId, 'remote.depends_on');
                        }
                    }
                    for (const mapped of node.lookup.mapsTo ?? []) {
                        const resolvedTarget = resolveGraphReference(mapped, rowFrames);
                        if (resolvedTarget) {
                            recordEdge(nodeId, resolvedTarget, 'lookup.maps_to');
                        }
                    }
                }

                addDefaultFromEdges(nodeId, node.defaultFrom, rowFrames);

                addPipingEdges(
                    nodeId,
                    [node.label, node.placeholder, node.hint, node.tooltip, node.prefix, node.suffix],
                    rowFrames,
                );
                continue;
            }

            if (node.nodeType === 'display') {
                const displayTexts: Array<string | null | undefined> = [];
                for (const key of DISPLAY_PIPING_KEYS) {
                    const candidate = node.props?.[key];
                    if (typeof candidate === 'string') {
                        displayTexts.push(candidate);
                    }
                }
                const hasConditions =
                    Boolean(node.conditions.visible) ||
                    Boolean(readHiddenCondition(node.conditions)) ||
                    (node.overrides?.length ?? 0) > 0;
                const hasPiping = displayTexts.some(
                    (text) => typeof text === 'string' && extractPipingReferences(text).length > 0,
                );
                if (hasConditions || hasPiping) {
                    const nodeId = resolveWildcardPath(
                        node.path || node.name,
                        rowPrefix,
                        parentContainerPath,
                        parentContainerName,
                    );
                    ensureNode({
                        id: nodeId,
                        type: 'field',
                        label: node.name || nodeId,
                    });
                    addConditionEdges(nodeId, node.conditions.visible, 'condition.visible', rowFrames);
                    addConditionEdges(nodeId, readHiddenCondition(node.conditions), 'condition.hidden', rowFrames);
                    for (const override of node.overrides ?? []) {
                        addConditionEdges(nodeId, override.when, 'condition.override', rowFrames);
                    }
                    addPipingEdges(nodeId, displayTexts, rowFrames);
                }
                continue;
            }

            // Container node
            const container: ContainerSchema = node;
            const resolvedContainerPath = resolveWildcardPath(
                container.path || container.name,
                rowPrefix,
                parentContainerPath,
                parentContainerName,
            );
            const containerId = `${CONTAINER_PREFIX}${resolvedContainerPath}`;
            containerIdsByPath.set(resolvedContainerPath, containerId);

            ensureNode({
                id: containerId,
                type: 'container',
                label: container.label || container.name || resolvedContainerPath,
            });

            addConditionEdges(containerId, container.conditions.visible, 'condition.visible', rowFrames);
            addConditionEdges(containerId, readHiddenCondition(container.conditions), 'condition.hidden', rowFrames);
            addConditionEdges(containerId, container.conditions.disabled, 'condition.disabled', rowFrames);
            addConditionEdges(containerId, container.conditions.readonly, 'condition.readonly', rowFrames);
            addPipingEdges(containerId, [container.label, container.description], rowFrames);

            if (container.countFrom?.field) {
                const resolvedSource = resolveGraphReference(container.countFrom.field, rowFrames);
                if (resolvedSource) {
                    recordEdge(resolvedSource, containerId, 'count_from');
                }
            }

            const concreteContainerPath = container.path.startsWith('$.')
                ? container.path.slice(2)
                : container.path;

            if (REPEATER_COMPONENTS.has(container.component)) {
                const nextPrefix = resolvedContainerPath ? `${resolvedContainerPath}.*` : '*';
                walk(
                    container.children ?? [],
                    [...rowFrames, nextPrefix],
                    concreteContainerPath,
                    container.name,
                );
                continue;
            }

            if (isBlockBuilderNode(container)) {
                const { dataKey } = getBlockBuilderKeys(container);
                const nextPrefix = resolvedContainerPath
                    ? `${resolvedContainerPath}.*.${dataKey}`
                    : `*.${dataKey}`;
                for (const block of getBlockDefinitions(container)) {
                    addConditionEdges(containerId, block.conditions.visible, 'condition.visible', rowFrames);
                    walk(
                        block.children ?? [],
                        [...rowFrames, nextPrefix],
                        concreteContainerPath,
                        container.name,
                    );
                }
                continue;
            }

            walk(container.children ?? [], rowFrames, parentContainerPath, parentContainerName);
        }
    };

    if (Array.isArray(schema.schema)) {
        walk(schema.schema, [], '', '');
    }

    // Resolve references to repeater/container paths and create ghost nodes for pruned references.
    const resolveEndpoint = (rawId: string): string => {
        if (nodeMap.has(rawId)) {
            return rawId;
        }
        const containerId = containerIdsByPath.get(rawId);
        if (containerId) {
            return containerId;
        }
        ensureNode({
            id: rawId,
            type: 'field',
            label: GHOST_NODE_LABEL,
            ghost: true,
        });
        return rawId;
    };

    for (const raw of rawEdges) {
        const from = resolveEndpoint(raw.from);
        const to = resolveEndpoint(raw.to);
        const edgeKey = `${from}\0${to}\0${raw.kind}`;
        if (edgeSet.has(edgeKey)) {
            continue;
        }
        edgeSet.add(edgeKey);
        edges.push({ from, to, kind: raw.kind });
    }

    const nodes = Array.from(nodeMap.values()).sort((a, b) => compareCodeUnits(a.id, b.id));
    edges.sort(
        (a, b) =>
            compareCodeUnits(a.from, b.from) ||
            compareCodeUnits(a.to, b.to) ||
            compareCodeUnits(a.kind, b.kind),
    );

    const cycles = findGraphCycles(nodes, edges);

    return { nodes, edges, cycles };
}

export interface GraphLayoutNode {
    node: GraphNode;
    x: number;
    y: number;
    layer: number;
    order: number;
}

export interface GraphLayoutEdge {
    edge: GraphEdge;
    fromX: number;
    fromY: number;
    toX: number;
    toY: number;
    isBackEdge: boolean;
}

export interface GraphLayout {
    width: number;
    height: number;
    nodeWidth: number;
    nodeHeight: number;
    nodes: GraphLayoutNode[];
    edges: GraphLayoutEdge[];
}

const DEFAULT_NODE_WIDTH = 176;
const DEFAULT_NODE_HEIGHT = 44;
const DEFAULT_LAYER_GAP_X = 72;
const DEFAULT_ROW_GAP_Y = 24;
const DEFAULT_PADDING = 28;

/**
 * Pure layered layout (longest-path layering + barycentric ordering) for SVG rendering.
 * Breaks back-edges during DFS so graphs with cycles always terminate deterministically.
 */
export function computeLayeredLayout(graph: DependencyGraph): GraphLayout {
    if (graph.nodes.length === 0) {
        return {
            width: 0,
            height: 0,
            nodeWidth: DEFAULT_NODE_WIDTH,
            nodeHeight: DEFAULT_NODE_HEIGHT,
            nodes: [],
            edges: [],
        };
    }

    const nodeById = new Map<string, GraphNode>();
    const outgoing = new Map<string, string[]>();
    const incoming = new Map<string, string[]>();

    for (const node of graph.nodes) {
        nodeById.set(node.id, node);
        outgoing.set(node.id, []);
        incoming.set(node.id, []);
    }

    const sortedNodeIds = graph.nodes.map((n) => n.id).sort(compareCodeUnits);

    // Detect back-edges deterministically with DFS so longest-path layering runs on a DAG.
    const state = new Map<string, 0 | 1 | 2>();
    const dagOut = new Map<string, string[]>();
    const dagIn = new Map<string, string[]>();
    for (const id of sortedNodeIds) {
        state.set(id, 0);
        dagOut.set(id, []);
        dagIn.set(id, []);
    }

    const seenEdgePairs = new Set<string>();
    const rawAdj = new Map<string, string[]>();
    for (const id of sortedNodeIds) {
        rawAdj.set(id, []);
    }
    for (const edge of graph.edges) {
        if (!nodeById.has(edge.from) || !nodeById.has(edge.to)) {
            continue;
        }
        outgoing.get(edge.from)?.push(edge.to);
        incoming.get(edge.to)?.push(edge.from);
        const pairKey = `${edge.from}\0${edge.to}`;
        if (!seenEdgePairs.has(pairKey)) {
            seenEdgePairs.add(pairKey);
            rawAdj.get(edge.from)?.push(edge.to);
        }
    }

    const backEdges = new Set<string>();
    for (const start of sortedNodeIds) {
        if (state.get(start) !== 0) {
            continue;
        }
        const stack: Array<{ id: string; idx: number }> = [{ id: start, idx: 0 }];
        state.set(start, 1);

        while (stack.length > 0) {
            const top = stack[stack.length - 1];
            if (!top) {
                break;
            }
            const neighbors = rawAdj.get(top.id) ?? [];
            if (top.idx < neighbors.length) {
                const next = neighbors[top.idx];
                top.idx += 1;
                if (next === undefined) {
                    continue;
                }
                const nextState = state.get(next) ?? 0;
                if (nextState === 1) {
                    backEdges.add(`${top.id}\0${next}`);
                } else {
                    dagOut.get(top.id)?.push(next);
                    dagIn.get(next)?.push(top.id);
                    if (nextState === 0) {
                        state.set(next, 1);
                        stack.push({ id: next, idx: 0 });
                    }
                }
                continue;
            }
            state.set(top.id, 2);
            stack.pop();
        }
    }

    // Kahn topological sort on DAG edges for longest-path layer assignment.
    const indegree = new Map<string, number>();
    const queue: string[] = [];
    const layerById = new Map<string, number>();

    for (const id of sortedNodeIds) {
        const deg = dagIn.get(id)?.length ?? 0;
        indegree.set(id, deg);
        layerById.set(id, 0);
        if (deg === 0) {
            queue.push(id);
        }
    }

    let head = 0;
    while (head < queue.length) {
        const current = queue[head];
        head += 1;
        if (current === undefined) {
            break;
        }
        const currentLayer = layerById.get(current) ?? 0;
        for (const next of dagOut.get(current) ?? []) {
            const candidateLayer = currentLayer + 1;
            if (candidateLayer > (layerById.get(next) ?? 0)) {
                layerById.set(next, candidateLayer);
            }
            const nextDeg = (indegree.get(next) ?? 0) - 1;
            indegree.set(next, nextDeg);
            if (nextDeg === 0) {
                queue.push(next);
            }
        }
    }

    let maxLayer = 0;
    for (const layer of layerById.values()) {
        if (layer > maxLayer) {
            maxLayer = layer;
        }
    }

    const layers: string[][] = Array.from({ length: maxLayer + 1 }, () => []);
    for (const id of sortedNodeIds) {
        const layer = layerById.get(id) ?? 0;
        layers[layer]?.push(id);
    }

    // Barycentric ordering passes to reduce edge crossings.
    const orderMap = (): Map<string, number> => {
        const map = new Map<string, number>();
        for (const layer of layers) {
            layer.forEach((id, idx) => map.set(id, idx));
        }
        return map;
    };

    const reorderLayer = (layerIdx: number, neighborLookup: (id: string) => string[]): void => {
        const layer = layers[layerIdx];
        if (!layer || layer.length <= 1) {
            return;
        }
        const positions = orderMap();
        layer.sort((a, b) => {
            const avg = (id: string): number => {
                const peers = neighborLookup(id).filter((peer) => positions.has(peer));
                if (peers.length === 0) {
                    return positions.get(id) ?? 0;
                }
                const sum = peers.reduce((acc, peer) => acc + (positions.get(peer) ?? 0), 0);
                return sum / peers.length;
            };
            const diff = avg(a) - avg(b);
            return diff !== 0 ? diff : compareCodeUnits(a, b);
        });
    };

    for (let pass = 0; pass < 2; pass += 1) {
        for (let l = 1; l <= maxLayer; l += 1) {
            reorderLayer(l, (id) => dagIn.get(id) ?? []);
        }
        for (let l = maxLayer - 1; l >= 0; l -= 1) {
            reorderLayer(l, (id) => dagOut.get(id) ?? []);
        }
    }

    const maxRows = layers.reduce((max, layer) => Math.max(max, layer.length), 1);
    const width =
        DEFAULT_PADDING * 2 +
        (maxLayer + 1) * DEFAULT_NODE_WIDTH +
        maxLayer * DEFAULT_LAYER_GAP_X;
    const height =
        DEFAULT_PADDING * 2 +
        maxRows * DEFAULT_NODE_HEIGHT +
        (maxRows - 1) * DEFAULT_ROW_GAP_Y;

    const layoutNodes: GraphLayoutNode[] = [];
    const coordsById = new Map<string, GraphLayoutNode>();

    layers.forEach((layerIds, layerIdx) => {
        const layerHeight =
            layerIds.length * DEFAULT_NODE_HEIGHT +
            Math.max(0, layerIds.length - 1) * DEFAULT_ROW_GAP_Y;
        const offsetY = (height - layerHeight) / 2;
        const x = DEFAULT_PADDING + layerIdx * (DEFAULT_NODE_WIDTH + DEFAULT_LAYER_GAP_X);

        layerIds.forEach((id, rowIdx) => {
            const node = nodeById.get(id);
            if (!node) {
                return;
            }
            const placed: GraphLayoutNode = {
                node,
                x,
                y: offsetY + rowIdx * (DEFAULT_NODE_HEIGHT + DEFAULT_ROW_GAP_Y),
                layer: layerIdx,
                order: rowIdx,
            };
            layoutNodes.push(placed);
            coordsById.set(id, placed);
        });
    });

    const layoutEdges: GraphLayoutEdge[] = [];
    for (const edge of graph.edges) {
        const source = coordsById.get(edge.from);
        const target = coordsById.get(edge.to);
        if (!source || !target) {
            continue;
        }
        const isBackEdge = backEdges.has(`${edge.from}\0${edge.to}`) || source.layer >= target.layer;
        layoutEdges.push({
            edge,
            fromX: isBackEdge ? source.x + DEFAULT_NODE_WIDTH / 2 : source.x + DEFAULT_NODE_WIDTH,
            fromY: isBackEdge ? source.y : source.y + DEFAULT_NODE_HEIGHT / 2,
            toX: isBackEdge ? target.x + DEFAULT_NODE_WIDTH / 2 : target.x,
            toY: isBackEdge ? target.y : target.y + DEFAULT_NODE_HEIGHT / 2,
            isBackEdge,
        });
    }

    return {
        width,
        height,
        nodeWidth: DEFAULT_NODE_WIDTH,
        nodeHeight: DEFAULT_NODE_HEIGHT,
        nodes: layoutNodes,
        edges: layoutEdges,
    };
}
