<script setup lang="ts">
import { ToggleGroupItem, ToggleGroupRoot } from 'reka-ui';
import {
    computed,
    shallowRef,
    useId,
    useTemplateRef,
    watch,
} from 'vue';
import {
    DEFAULT_MAX_RENDERED_GRAPH_NODES,
    useDependencyGraph,
} from '../../../composables/useDependencyGraph';
import { cn } from '../../../engine/cn';
import { computeLayeredLayout, type GraphLayout } from '../../../engine/graph';
import {
    GRAPH_EDGE_KINDS,
    type DependencyGraph,
    type ExplainTrace,
    type GraphEdgeKind,
    type GraphNode,
    type GraphNodeSelectedEventPayload,
} from '../../../types/dev-tooling';
import type { FormSchema } from '../../../types/schema';

const props = withDefaults(
    defineProps<{
        schema: FormSchema;
        values?: Record<string, unknown>;
        computedVariables?: Record<string, unknown>;
        maxRenderedNodes?: number;
    }>(),
    {
        values: () => ({}),
        computedVariables: () => ({}),
        maxRenderedNodes: DEFAULT_MAX_RENDERED_GRAPH_NODES,
    },
);

const emit = defineEmits<{
    'graph-node-selected': [payload: GraphNodeSelectedEventPayload];
}>();

const headingId = useId();
const searchInputId = useId();
const arrowMarkerId = useId();
const rowRefs = useTemplateRef<HTMLTableRowElement[]>('tableRowEls');
const nodeRefs = new Map<string, SVGGElement>();
const EDGE_KIND_SET: ReadonlySet<string> = new Set<string>(GRAPH_EDGE_KINDS);

const viewMode = shallowRef<'svg' | 'list'>('svg');
const searchQuery = shallowRef('');
const activeKinds = shallowRef<readonly GraphEdgeKind[]>([...GRAPH_EDGE_KINDS]);
const focusedRowIndex = shallowRef(0);
let lastSelectedTriggerId: string | null = null;

const {
    graph,
    selectedNodeId,
    cycleByNodeId,
    isLargeGraph,
    selectNode,
    explain,
} = useDependencyGraph(() => props.schema, {
    values: () => props.values,
    computedVariables: () => props.computedVariables,
    maxRenderedNodes: () => props.maxRenderedNodes,
    onNodeSelected: (payload) => emit('graph-node-selected', payload),
});

watch(
    isLargeGraph,
    (large) => {
        if (large) {
            viewMode.value = 'list';
        }
    },
    { immediate: true },
);

const activeKindSet = computed<Set<GraphEdgeKind>>(() => new Set(activeKinds.value));

const filteredEdges = computed(() =>
    graph.value.edges.filter((edge) => activeKindSet.value.has(edge.kind)),
);

const matchingNodes = computed<GraphNode[]>(() => {
    const q = searchQuery.value.trim().toLowerCase();
    if (!q) {
        return graph.value.nodes;
    }
    return graph.value.nodes.filter(
        (node) => node.id.toLowerCase().includes(q) || node.label.toLowerCase().includes(q),
    );
});

const matchingNodeIds = computed<Set<string>>(() => new Set(matchingNodes.value.map((n) => n.id)));

const filteredGraph = computed<DependencyGraph>(() => {
    const visibleEdges = filteredEdges.value.filter(
        (edge) => matchingNodeIds.value.has(edge.from) || matchingNodeIds.value.has(edge.to),
    );
    const includedIds = new Set(matchingNodeIds.value);
    for (const edge of visibleEdges) {
        includedIds.add(edge.from);
        includedIds.add(edge.to);
    }
    const visibleNodes = graph.value.nodes.filter((node) => includedIds.has(node.id));
    return {
        nodes: visibleNodes,
        edges: visibleEdges,
        cycles: graph.value.cycles,
    };
});

// Never compute SVG layout when node count exceeds maxRenderedNodes.
const svgLayout = computed<GraphLayout | null>(() => {
    if (isLargeGraph.value || viewMode.value !== 'svg') {
        return null;
    }
    return computeLayeredLayout(filteredGraph.value);
});

interface NodeTableRow {
    node: GraphNode;
    dependsOn: string[];
    affects: string[];
    kinds: GraphEdgeKind[];
    cycleSeverity: 'error' | 'warning' | null;
}

const ghostNodeIds = computed<Set<string>>(() => {
    const set = new Set<string>();
    for (const node of graph.value.nodes) {
        if (node.ghost === true) {
            set.add(node.id);
        }
    }
    return set;
});

const adjacency = computed(() => {
    const upstream = new Map<string, { ids: Set<string>; kinds: Set<GraphEdgeKind> }>();
    const downstream = new Map<string, { ids: Set<string>; kinds: Set<GraphEdgeKind> }>();
    for (const edge of filteredEdges.value) {
        let up = upstream.get(edge.to);
        if (!up) {
            up = { ids: new Set(), kinds: new Set() };
            upstream.set(edge.to, up);
        }
        up.ids.add(edge.from);
        up.kinds.add(edge.kind);

        let down = downstream.get(edge.from);
        if (!down) {
            down = { ids: new Set(), kinds: new Set() };
            downstream.set(edge.from, down);
        }
        down.ids.add(edge.to);
        down.kinds.add(edge.kind);
    }
    return { upstream, downstream };
});

const tableRows = computed<NodeTableRow[]>(() => {
    const { upstream, downstream } = adjacency.value;
    return matchingNodes.value.map((node) => {
        const up = upstream.get(node.id);
        const down = downstream.get(node.id);
        const kindsSet = new Set<GraphEdgeKind>();
        if (up) {
            for (const kind of up.kinds) {
                kindsSet.add(kind);
            }
        }
        if (down) {
            for (const kind of down.kinds) {
                kindsSet.add(kind);
            }
        }
        return {
            node,
            dependsOn: up ? Array.from(up.ids).sort() : [],
            affects: down ? Array.from(down.ids).sort() : [],
            kinds: Array.from(kindsSet).sort(),
            cycleSeverity: cycleByNodeId.value.get(node.id)?.severity ?? null,
        };
    });
});

watch(tableRows, (rows) => {
    if (rows.length === 0) {
        focusedRowIndex.value = 0;
    } else if (focusedRowIndex.value >= rows.length) {
        focusedRowIndex.value = rows.length - 1;
    }
});

const highlightedNeighbors = computed<Set<string>>(() => {
    const selected = selectedNodeId.value;
    const set = new Set<string>();
    if (!selected) {
        return set;
    }
    set.add(selected);
    const up = adjacency.value.upstream.get(selected);
    if (up) {
        for (const id of up.ids) {
            set.add(id);
        }
    }
    const down = adjacency.value.downstream.get(selected);
    if (down) {
        for (const id of down.ids) {
            set.add(id);
        }
    }
    return set;
});

const selectedExplain = computed<ExplainTrace | null>(() =>
    selectedNodeId.value ? explain(selectedNodeId.value) : null,
);

function handleKindFilterUpdate(value: unknown): void {
    if (!Array.isArray(value)) {
        return;
    }
    const valid = value.filter(
        (item): item is GraphEdgeKind => typeof item === 'string' && EDGE_KIND_SET.has(item),
    );
    activeKinds.value = valid;
}

function selectAllKinds(): void {
    activeKinds.value = [...GRAPH_EDGE_KINDS];
}

function clearAllKinds(): void {
    activeKinds.value = [];
}

function nodeCycleState(nodeId: string): 'cycle-error' | 'cycle-warning' | undefined {
    const cycle = cycleByNodeId.value.get(nodeId);
    if (!cycle) {
        return undefined;
    }
    return cycle.severity === 'error' ? 'cycle-error' : 'cycle-warning';
}

function nodeFillClass(node: GraphNode): string {
    if (node.ghost) {
        return 'fill-fb-surface-muted stroke-fb-muted';
    }
    const cycle = cycleByNodeId.value.get(node.id);
    if (cycle?.severity === 'error') {
        return 'fill-fb-danger/15 stroke-fb-danger';
    }
    if (cycle?.severity === 'warning') {
        return 'fill-fb-warning/20 stroke-fb-warning';
    }
    if (node.type === 'computed') {
        return 'fill-fb-primary/15 stroke-fb-primary';
    }
    if (node.type === 'container') {
        return 'fill-fb-surface-muted stroke-fb-border';
    }
    return 'fill-fb-surface stroke-fb-border';
}

function edgeStrokeClass(from: string, to: string, ghostTarget: boolean): string {
    const selected = selectedNodeId.value;
    if (selected && (from === selected || to === selected)) {
        return 'stroke-fb-primary stroke-[2]';
    }
    if (ghostTarget) {
        return 'stroke-fb-muted';
    }
    return 'stroke-fb-border';
}

function isGhostNode(id: string): boolean {
    return ghostNodeIds.value.has(id);
}

function setNodeRef(id: string, el: unknown): void {
    if (el instanceof SVGGElement) {
        nodeRefs.set(id, el);
    } else if (el === null) {
        nodeRefs.delete(id);
    }
}

function handleSelectNode(nodeId: string, rowIndex?: number): void {
    lastSelectedTriggerId = nodeId;
    if (rowIndex !== undefined) {
        focusedRowIndex.value = rowIndex;
    }
    selectNode(nodeId);
}

function handleClearSelection(): void {
    const restoreId = lastSelectedTriggerId ?? selectedNodeId.value;
    selectNode(null);
    if (!restoreId) {
        return;
    }
    const rowIdx = tableRows.value.findIndex((row) => row.node.id === restoreId);
    if (rowIdx >= 0) {
        focusedRowIndex.value = rowIdx;
    }
    const svgNode = viewMode.value === 'svg' ? nodeRefs.get(restoreId) : undefined;
    if (svgNode && svgNode.isConnected) {
        svgNode.focus();
        return;
    }
    if (rowIdx >= 0) {
        rowRefs.value?.[rowIdx]?.focus();
    }
}

function shortLabel(text: string, max = 22): string {
    return text.length > max ? `${text.slice(0, max - 1)}…` : text;
}

function handleNodeKeydown(event: KeyboardEvent, nodeId: string): void {
    if (event.key === 'Enter' || event.key === ' ') {
        event.preventDefault();
        handleSelectNode(nodeId);
    }
}

function handleRowKeydown(event: KeyboardEvent, index: number, nodeId: string): void {
    if (event.key === 'Enter' || event.key === ' ') {
        event.preventDefault();
        handleSelectNode(nodeId, index);
        return;
    }

    const total = tableRows.value.length;
    if (total === 0) {
        return;
    }

    let targetIndex: number | null = null;
    if (event.key === 'ArrowDown') {
        targetIndex = Math.min(total - 1, index + 1);
    } else if (event.key === 'ArrowUp') {
        targetIndex = Math.max(0, index - 1);
    } else if (event.key === 'Home') {
        targetIndex = 0;
    } else if (event.key === 'End') {
        targetIndex = total - 1;
    }

    if (targetIndex !== null) {
        event.preventDefault();
        focusedRowIndex.value = targetIndex;
        rowRefs.value?.[targetIndex]?.focus();
    }
}

function formatTraceValue(value: unknown): string {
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

function edgePath(fromX: number, fromY: number, toX: number, toY: number, isBackEdge: boolean): string {
    if (isBackEdge) {
        const arcY = Math.min(fromY, toY) - 28;
        return `M ${fromX} ${fromY} C ${fromX} ${arcY}, ${toX} ${arcY}, ${toX} ${toY}`;
    }
    const midX = (fromX + toX) / 2;
    return `M ${fromX} ${fromY} C ${midX} ${fromY}, ${midX} ${toY}, ${toX} ${toY}`;
}
</script>

<template>
    <section
        :aria-labelledby="headingId"
        data-slot="dependency-graph"
        class="space-y-3 text-xs text-fb-foreground"
    >
        <!-- Header & Controls -->
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div class="min-w-0">
                <h3 :id="headingId" class="text-xs font-semibold">
                    Dependency Graph
                </h3>
                <p class="text-[11px] text-fb-muted">
                    {{ graph.nodes.length }} node(s) · {{ graph.edges.length }} edge(s) · {{ graph.cycles.length }} cycle(s)
                </p>
            </div>
            <div class="flex items-center gap-1.5" role="group" aria-label="Graph view mode">
                <button
                    type="button"
                    :disabled="isLargeGraph"
                    :aria-pressed="viewMode === 'svg'"
                    :class="
                        cn(
                            'fb-touch-target rounded-[var(--radius-fb-input)] border px-2.5 py-1 text-[11px] font-medium motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring disabled:cursor-not-allowed disabled:opacity-50',
                            viewMode === 'svg'
                                ? 'border-fb-primary bg-fb-primary/15 text-fb-primary'
                                : 'border-fb-border bg-fb-surface text-fb-muted hover:text-fb-foreground',
                        )
                    "
                    @click="viewMode = 'svg'"
                >
                    Diagram
                </button>
                <button
                    type="button"
                    :aria-pressed="viewMode === 'list'"
                    :class="
                        cn(
                            'fb-touch-target rounded-[var(--radius-fb-input)] border px-2.5 py-1 text-[11px] font-medium motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring',
                            viewMode === 'list'
                                ? 'border-fb-primary bg-fb-primary/15 text-fb-primary'
                                : 'border-fb-border bg-fb-surface text-fb-muted hover:text-fb-foreground',
                        )
                    "
                    @click="viewMode = 'list'"
                >
                    List
                </button>
            </div>
        </div>

        <p
            v-if="isLargeGraph"
            role="status"
            class="rounded-[var(--radius-fb-input)] border border-fb-warning/50 bg-fb-warning/10 px-2.5 py-1.5 text-[11px] text-fb-foreground"
        >
            Diagram disabled above {{ maxRenderedNodes }} nodes; showing accessible list view only.
        </p>

        <!-- Cycle summary -->
        <div v-if="graph.cycles.length > 0" class="space-y-1">
            <p
                v-for="(cycle, idx) in graph.cycles"
                :key="`cycle-${idx}-${cycle.nodeIds.join('|')}`"
                :role="cycle.severity === 'error' ? 'alert' : 'status'"
                :data-state="cycle.severity === 'error' ? 'cycle-error' : 'cycle-warning'"
                :class="
                    cn(
                        'rounded-[var(--radius-fb-input)] border px-2.5 py-1.5 text-[11px]',
                        cycle.severity === 'error'
                            ? 'border-fb-danger/50 bg-fb-danger/10 text-fb-danger'
                            : 'border-fb-warning/50 bg-fb-warning/15 text-fb-foreground',
                    )
                "
            >
                <span class="font-semibold">
                    {{ cycle.severity === 'error' ? '! Value-flow cycle (error):' : '△ Condition cycle (warning):' }}
                </span>
                <span class="ms-1 font-mono">{{ cycle.nodeIds.join(' ↔ ') }}</span>
            </p>
        </div>

        <!-- Search & Edge-Kind Filter -->
        <div class="space-y-2">
            <div class="flex flex-wrap items-center gap-2">
                <label :for="searchInputId" class="sr-only">Filter nodes by path or label</label>
                <input
                    :id="searchInputId"
                    v-model="searchQuery"
                    type="search"
                    placeholder="Filter by path or label…"
                    class="min-w-[12rem] flex-1 rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface px-2.5 py-1.5 text-xs text-fb-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                />
                <button
                    type="button"
                    class="fb-touch-target rounded-[var(--radius-fb-input)] border border-fb-border px-2 py-1 text-[11px] text-fb-muted hover:text-fb-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                    @click="selectAllKinds"
                >
                    All edges
                </button>
                <button
                    type="button"
                    class="fb-touch-target rounded-[var(--radius-fb-input)] border border-fb-border px-2 py-1 text-[11px] text-fb-muted hover:text-fb-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                    @click="clearAllKinds"
                >
                    None
                </button>
            </div>

            <ToggleGroupRoot
                type="multiple"
                :model-value="[...activeKinds]"
                aria-label="Filter dependency edge kinds"
                class="flex flex-wrap gap-1"
                @update:model-value="handleKindFilterUpdate"
            >
                <ToggleGroupItem
                    v-for="kind in GRAPH_EDGE_KINDS"
                    :key="kind"
                    :value="kind"
                    class="fb-touch-target inline-flex items-center justify-center rounded border border-fb-border-subtle bg-fb-surface px-1.5 py-0.5 font-mono text-[10px] text-fb-muted motion-safe:transition-colors hover:text-fb-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring data-[state=on]:border-fb-primary data-[state=on]:bg-fb-primary/15 data-[state=on]:text-fb-primary"
                >
                    {{ kind }}
                </ToggleGroupItem>
            </ToggleGroupRoot>
        </div>

        <!-- Empty state -->
        <p
            v-if="graph.nodes.length === 0"
            class="rounded-[var(--radius-fb-input)] border border-fb-border-subtle bg-fb-surface-muted/40 px-3 py-6 text-center text-xs text-fb-muted"
        >
            No fields or dependencies found in this schema.
        </p>

        <template v-else>
            <!-- SVG Diagram View -->
            <div
                v-if="viewMode === 'svg' && svgLayout"
                class="overflow-auto rounded-[var(--radius-fb-input)] border border-fb-border-subtle bg-fb-surface-muted/30 p-2"
            >
                <svg
                    role="group"
                    :aria-label="`Dependency graph diagram with ${svgLayout.nodes.length} nodes and ${svgLayout.edges.length} edges`"
                    :viewBox="`0 0 ${svgLayout.width} ${svgLayout.height}`"
                    :width="svgLayout.width"
                    :height="svgLayout.height"
                    class="max-w-none"
                >
                    <title>Form dependency graph</title>
                    <desc>Layered diagram of field, computed variable, and container dependencies. Use the list table below for full tabular navigation.</desc>
                    <defs>
                        <marker
                            :id="arrowMarkerId"
                            viewBox="0 0 10 10"
                            refX="9"
                            refY="5"
                            markerWidth="6"
                            markerHeight="6"
                            orient="auto-start-reverse"
                        >
                            <path d="M 0 1 L 10 5 L 0 9 z" class="fill-current text-fb-muted" />
                        </marker>
                    </defs>

                    <g>
                        <path
                            v-for="(item, idx) in svgLayout.edges"
                            :key="`edge-${idx}-${item.edge.from}-${item.edge.to}-${item.edge.kind}`"
                            :d="edgePath(item.fromX, item.fromY, item.toX, item.toY, item.isBackEdge)"
                            fill="none"
                            :stroke-dasharray="isGhostNode(item.edge.from) || isGhostNode(item.edge.to) ? '4 3' : item.isBackEdge ? '6 3' : undefined"
                            :marker-end="`url(#${arrowMarkerId})`"
                            :class="
                                cn(
                                    'stroke-[1.25]',
                                    edgeStrokeClass(
                                        item.edge.from,
                                        item.edge.to,
                                        isGhostNode(item.edge.from) || isGhostNode(item.edge.to),
                                    ),
                                    selectedNodeId &&
                                        item.edge.from !== selectedNodeId &&
                                        item.edge.to !== selectedNodeId
                                        ? 'opacity-30'
                                        : 'opacity-90',
                                )
                            "
                        >
                            <title>{{ item.edge.from }} → {{ item.edge.to }} ({{ item.edge.kind }})</title>
                        </path>
                    </g>

                    <g>
                        <g
                            v-for="placed in svgLayout.nodes"
                            :ref="(el) => setNodeRef(placed.node.id, el)"
                            :key="placed.node.id"
                            :transform="`translate(${placed.x}, ${placed.y})`"
                            role="button"
                            tabindex="0"
                            :aria-pressed="selectedNodeId === placed.node.id"
                            :aria-label="`${placed.node.id} (${placed.node.type})${placed.node.ghost ? ', not visible to you' : ''}${nodeCycleState(placed.node.id) === 'cycle-error' ? ', value-flow cycle error' : nodeCycleState(placed.node.id) === 'cycle-warning' ? ', condition cycle warning' : ''}`"
                            :data-state="nodeCycleState(placed.node.id)"
                            :class="
                                cn(
                                    'group cursor-pointer focus:outline-none',
                                    selectedNodeId && !highlightedNeighbors.has(placed.node.id)
                                        ? 'opacity-40'
                                        : 'opacity-100',
                                )
                            "
                            @click="handleSelectNode(placed.node.id)"
                            @keydown="handleNodeKeydown($event, placed.node.id)"
                        >
                            <rect
                                :width="svgLayout.nodeWidth"
                                :height="svgLayout.nodeHeight"
                                rx="6"
                                :stroke-dasharray="placed.node.ghost ? '4 3' : undefined"
                                :stroke-width="
                                    selectedNodeId === placed.node.id ||
                                    nodeCycleState(placed.node.id)
                                        ? 2
                                        : 1
                                "
                                :class="
                                    cn(
                                        nodeFillClass(placed.node),
                                        'group-focus-visible:stroke-fb-ring group-focus-visible:stroke-[3]',
                                    )
                                "
                            />
                            <text
                                x="10"
                                y="18"
                                class="fill-fb-foreground font-mono text-[10px] font-semibold"
                            >
                                {{ shortLabel(placed.node.id) }}
                            </text>
                            <text
                                x="10"
                                y="33"
                                class="fill-fb-muted text-[9px]"
                            >
                                {{ placed.node.ghost ? 'not visible to you' : shortLabel(placed.node.label, 24) }}
                            </text>
                            <!-- Non-color cycle marker -->
                            <text
                                v-if="nodeCycleState(placed.node.id) === 'cycle-error'"
                                :x="svgLayout.nodeWidth - 16"
                                y="18"
                                aria-hidden="true"
                                class="fill-fb-danger text-[12px] font-bold"
                            >
                                !
                            </text>
                            <text
                                v-else-if="nodeCycleState(placed.node.id) === 'cycle-warning'"
                                :x="svgLayout.nodeWidth - 16"
                                y="18"
                                aria-hidden="true"
                                class="fill-fb-warning text-[11px] font-bold"
                            >
                                △
                            </text>
                        </g>
                    </g>
                </svg>
            </div>

            <!-- Accessible List / Table Fallback (always rendered for screen readers and keyboard nav) -->
            <div class="overflow-x-auto rounded-[var(--radius-fb-input)] border border-fb-border-subtle">
                <table role="grid" class="w-full border-collapse text-start text-[11px]" aria-label="Dependency graph table">
                    <caption class="sr-only">
                        Nodes, upstream dependencies, downstream dependents, and edge kinds. Use arrow keys and Enter to inspect a node.
                    </caption>
                    <thead class="bg-fb-surface-muted text-fb-muted">
                        <tr role="row">
                            <th scope="col" role="columnheader" class="px-2.5 py-1.5 text-start font-semibold">Node</th>
                            <th scope="col" role="columnheader" class="px-2.5 py-1.5 text-start font-semibold">Depends on</th>
                            <th scope="col" role="columnheader" class="px-2.5 py-1.5 text-start font-semibold">Affects</th>
                            <th scope="col" role="columnheader" class="px-2.5 py-1.5 text-start font-semibold">Kinds</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-fb-border-subtle">
                        <tr v-if="tableRows.length === 0" role="row">
                            <td colspan="4" role="gridcell" class="px-2.5 py-4 text-center text-fb-muted">
                                No nodes match the current search filter.
                            </td>
                        </tr>
                        <tr
                            v-for="(row, idx) in tableRows"
                            :key="row.node.id"
                            ref="tableRowEls"
                            role="row"
                            :tabindex="idx === focusedRowIndex ? 0 : -1"
                            :aria-selected="selectedNodeId === row.node.id"
                            :data-state="
                                row.cycleSeverity === 'error'
                                    ? 'cycle-error'
                                    : row.cycleSeverity === 'warning'
                                      ? 'cycle-warning'
                                      : undefined
                            "
                            :class="
                                cn(
                                    'cursor-pointer motion-safe:transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-fb-ring',
                                    selectedNodeId === row.node.id
                                        ? 'bg-fb-primary/10'
                                        : 'hover:bg-fb-surface-muted/50',
                                )
                            "
                            @click="handleSelectNode(row.node.id, idx)"
                            @focus="focusedRowIndex = idx"
                            @keydown="handleRowKeydown($event, idx, row.node.id)"
                        >
                            <td role="gridcell" class="px-2.5 py-1.5 font-mono font-medium text-fb-foreground">
                                <span>{{ row.node.id }}</span>
                                <span
                                    v-if="row.node.ghost"
                                    class="ms-1.5 rounded bg-fb-surface-muted px-1 py-0.5 text-[10px] font-normal text-fb-muted"
                                >
                                    not visible to you
                                </span>
                                <span
                                    v-else-if="row.cycleSeverity === 'error'"
                                    class="ms-1.5 rounded bg-fb-danger/15 px-1 py-0.5 text-[10px] font-semibold text-fb-danger"
                                >
                                    ! cycle error
                                </span>
                                <span
                                    v-else-if="row.cycleSeverity === 'warning'"
                                    class="ms-1.5 rounded bg-fb-warning/20 px-1 py-0.5 text-[10px] font-semibold text-fb-foreground"
                                >
                                    △ cycle warning
                                </span>
                            </td>
                            <td role="gridcell" class="px-2.5 py-1.5 font-mono text-fb-muted">
                                {{ row.dependsOn.length > 0 ? row.dependsOn.join(', ') : '—' }}
                            </td>
                            <td role="gridcell" class="px-2.5 py-1.5 font-mono text-fb-muted">
                                {{ row.affects.length > 0 ? row.affects.join(', ') : '—' }}
                            </td>
                            <td role="gridcell" class="px-2.5 py-1.5 font-mono text-fb-muted">
                                {{ row.kinds.length > 0 ? row.kinds.join(', ') : '—' }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <!-- Live Explain Trace ("Why is this hidden?") -->
            <div
                v-if="selectedExplain"
                data-slot="graph-explain"
                class="space-y-2 rounded-[var(--radius-fb-input)] border border-fb-border bg-fb-surface p-2.5"
            >
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h4 class="font-mono text-[11px] font-semibold text-fb-foreground">
                        Why is "{{ selectedExplain.nodeId }}" in this state?
                    </h4>
                    <button
                        type="button"
                        class="fb-touch-target rounded px-1.5 py-0.5 text-[10px] text-fb-muted hover:text-fb-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-fb-ring"
                        @click="handleClearSelection"
                    >
                        Clear
                    </button>
                </div>

                <p v-if="selectedExplain.ghost" class="text-[11px] text-fb-muted">
                    Referenced node is not visible to you (pruned from the compiled schema).
                </p>

                <template v-else>
                    <dl class="flex flex-wrap gap-2 text-[10px]">
                        <div class="rounded border border-fb-border-subtle bg-fb-surface-muted/50 px-2 py-0.5">
                            <dt class="inline text-fb-muted">visible: </dt>
                            <dd class="inline font-semibold">{{ selectedExplain.visible ?? '—' }}</dd>
                        </div>
                        <div class="rounded border border-fb-border-subtle bg-fb-surface-muted/50 px-2 py-0.5">
                            <dt class="inline text-fb-muted">disabled: </dt>
                            <dd class="inline font-semibold">{{ selectedExplain.disabled ?? '—' }}</dd>
                        </div>
                        <div class="rounded border border-fb-border-subtle bg-fb-surface-muted/50 px-2 py-0.5">
                            <dt class="inline text-fb-muted">readonly: </dt>
                            <dd class="inline font-semibold">{{ selectedExplain.readonly ?? '—' }}</dd>
                        </div>
                        <div class="rounded border border-fb-border-subtle bg-fb-surface-muted/50 px-2 py-0.5">
                            <dt class="inline text-fb-muted">required: </dt>
                            <dd class="inline font-semibold">{{ selectedExplain.required ?? '—' }}</dd>
                        </div>
                    </dl>

                    <p v-if="selectedExplain.conditions.length === 0" class="text-[11px] text-fb-muted">
                        No conditional rules attached to this node.
                    </p>

                    <ul v-else class="space-y-1.5">
                        <li
                            v-for="trace in selectedExplain.conditions"
                            :key="trace.kind"
                            class="space-y-1 rounded border border-fb-border-subtle bg-fb-surface-muted/30 p-2"
                        >
                            <p class="flex items-center justify-between text-[11px]">
                                <span class="font-mono font-semibold">{{ trace.kind }}</span>
                                <span :class="trace.result ? 'font-semibold text-fb-success' : 'font-semibold text-fb-danger'">
                                    {{ trace.result ? '✓ true' : '✗ false' }}
                                </span>
                            </p>
                            <ul class="space-y-0.5 font-mono text-[10px] text-fb-muted">
                                <li
                                    v-for="(leaf, leafIdx) in trace.leaves"
                                    :key="`${trace.kind}-leaf-${leafIdx}`"
                                    class="flex flex-wrap items-center gap-x-1.5"
                                >
                                    <span :class="leaf.result ? 'text-fb-success' : 'text-fb-danger'">
                                        {{ leaf.result ? '✓' : '✗' }}
                                    </span>
                                    <span class="text-fb-foreground">{{ leaf.field }}</span>
                                    <span>{{ leaf.op }}</span>
                                    <span>expected={{ formatTraceValue(leaf.expected) }}</span>
                                    <span>actual={{ formatTraceValue(leaf.actual) }}</span>
                                </li>
                            </ul>
                        </li>
                    </ul>
                </template>
            </div>
        </template>
    </section>
</template>
