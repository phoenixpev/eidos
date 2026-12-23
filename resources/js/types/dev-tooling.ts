import type { FormSchema } from './schema';

export interface PreviewAsRequest {
    contextToken: string;
    persona?: string;
    subjectId?: string;
    values: Record<string, unknown>;
}

export interface PreviewFeatureDifference {
    viewer: unknown;
    subject: unknown;
}

export interface PreviewAsDiff {
    hiddenForSubject: string[];
    visibleOnlyForSubject: string[];
    readonlyForSubject: string[];
    featureDifferences: Record<string, PreviewFeatureDifference>;
    notes?: string[];
}

export interface PreviewAsResponse {
    schema: FormSchema;
    previewToken: string;
    diff: PreviewAsDiff;
}

export interface PreviewSubjectOption {
    id: string;
    label: string;
    description?: string;
}

export interface PreviewSubjectsResponse {
    data: PreviewSubjectOption[];
    meta: {
        has_more: boolean;
    };
}

export type PreviewTarget =
    | { persona: string; subjectId?: never }
    | { subjectId: string; persona?: never };

export interface PreviewAsChangedEventPayload {
    active: boolean;
    target: string | null;
}

export const GRAPH_EDGE_KINDS = [
    'condition.visible',
    'condition.hidden',
    'condition.disabled',
    'condition.readonly',
    'condition.required',
    'condition.fetch',
    'condition.override',
    'formula',
    'remote.depends_on',
    'lookup.maps_to',
    'default_from',
    'piping',
    'count_from',
    'server_condition',
] as const;

export type GraphEdgeKind = (typeof GRAPH_EDGE_KINDS)[number];

export const VALUE_FLOW_EDGE_KINDS: readonly GraphEdgeKind[] = [
    'formula',
    'lookup.maps_to',
    'default_from',
    'count_from',
];

export type GraphNodeType = 'field' | 'computed' | 'container';

export interface GraphNode {
    id: string;
    type: GraphNodeType;
    label: string;
    ghost?: boolean;
}

export interface GraphEdge {
    from: string;
    to: string;
    kind: GraphEdgeKind;
}

export type GraphCycleSeverity = 'error' | 'warning';

export interface GraphCycle {
    nodeIds: string[];
    severity: GraphCycleSeverity;
}

export interface DependencyGraph {
    nodes: GraphNode[];
    edges: GraphEdge[];
    cycles: GraphCycle[];
}

export interface GraphNodeSelectedEventPayload {
    nodeId: string;
}

export interface ExplainLeaf {
    field: string;
    resolvedPath: string;
    op: string;
    expected: unknown;
    actual: unknown;
    result: boolean;
    redacted: boolean;
}

export interface ExplainConditionTrace {
    kind: string;
    result: boolean;
    leaves: ExplainLeaf[];
}

export interface ExplainTrace {
    nodeId: string;
    exists: boolean;
    ghost: boolean;
    visible: boolean | null;
    disabled: boolean | null;
    readonly: boolean | null;
    required: boolean | null;
    conditions: ExplainConditionTrace[];
    upstream: GraphEdge[];
    downstream: GraphEdge[];
    cycle: GraphCycle | null;
}

export interface DevToolingEventMap {
    'preview-as-changed': [payload: PreviewAsChangedEventPayload];
    'graph-node-selected': [payload: GraphNodeSelectedEventPayload];
}

export interface DevToolingSchemaConfig {
    previewEnabled?: boolean;
    previewEndpoint?: string | null;
    previewSubjectsEndpoint?: string | null;
    previewPersonas?: PreviewSubjectOption[];
    previewAllowRealUsers?: boolean;
    graphMaxRenderedNodes?: number;
}
