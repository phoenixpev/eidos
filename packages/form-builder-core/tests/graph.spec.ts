// @vitest-environment node
import { readdirSync, readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { describe, expect, it } from 'vitest';
import {
    GRAPH_EDGE_KINDS,
    buildDependencyGraph,
    computeLayeredLayout,
    extractPipingReferences,
    findGraphCycles,
    isValueFlowEdgeKind,
    type DependencyGraph,
    type FormSchemaLike,
    type GraphEdge,
    type GraphNode,
} from '../src';

interface GraphFixtureFile {
    name: string;
    description: string;
    schema: FormSchemaLike;
    expected: DependencyGraph;
}

const FIXTURES_DIR = resolve(
    dirname(fileURLToPath(import.meta.url)),
    '../../../tests/Fixtures/graph',
);

const fixtureFiles = readdirSync(FIXTURES_DIR)
    .filter((file) => file.endsWith('.json'))
    .sort();

function loadFixture(filename: string): GraphFixtureFile {
    const raw = readFileSync(resolve(FIXTURES_DIR, filename), 'utf8');
    return JSON.parse(raw) as GraphFixtureFile;
}

describe('buildDependencyGraph (pure Node parity fixtures)', () => {
    it('discovers and validates all 10 graph fixtures', () => {
        expect(fixtureFiles).toHaveLength(10);
    });

    for (const filename of fixtureFiles) {
        it(`matches fixture ${filename}`, () => {
            const fixture = loadFixture(filename);
            const graph = buildDependencyGraph(fixture.schema);

            expect(graph).toEqual(fixture.expected);
        });
    }

    it('covers all 14 canonical GraphEdgeKinds in all-edge-kinds.json', () => {
        const fixture = loadFixture('all-edge-kinds.json');
        const graph = buildDependencyGraph(fixture.schema);
        const kinds = new Set(graph.edges.map((edge) => edge.kind));

        expect(GRAPH_EDGE_KINDS).toHaveLength(14);
        expect(kinds.size).toBe(14);
        expect(kinds).toEqual(new Set(GRAPH_EDGE_KINDS));
    });

    it('classifies value-flow edge kinds strictly', () => {
        const valueFlowKinds = GRAPH_EDGE_KINDS.filter((kind) => isValueFlowEdgeKind(kind));
        expect(valueFlowKinds.sort()).toEqual([
            'count_from',
            'default_from',
            'formula',
            'lookup.maps_to',
        ]);
    });

    it('classifies Tarjan SCC severities accurately and excludes ghost nodes from cycles', () => {
        const valueFlow = buildDependencyGraph(loadFixture('value-flow-cycle.json').schema);
        expect(valueFlow.cycles).toEqual([{ nodeIds: ['discount', 'total'], severity: 'error' }]);

        const mixed = buildDependencyGraph(loadFixture('mixed-cycle.json').schema);
        expect(mixed.cycles).toEqual([{ nodeIds: ['apply_tax', 'net_amount'], severity: 'error' }]);

        const selfLoop = buildDependencyGraph(loadFixture('self-loop.json').schema);
        expect(selfLoop.cycles).toEqual([{ nodeIds: ['running_total'], severity: 'error' }]);

        const condOnly = buildDependencyGraph(loadFixture('condition-only-cycle.json').schema);
        expect(condOnly.cycles).toEqual([{ nodeIds: ['alpha', 'beta'], severity: 'warning' }]);

        const ghostFixture = buildDependencyGraph(loadFixture('lookup-cascade.json').schema);
        const ghostNode = ghostFixture.nodes.find((node) => node.id === 'hidden_region');
        expect(ghostNode).toEqual({
            id: 'hidden_region',
            type: 'field',
            label: 'not visible to you',
            ghost: true,
        });

        // A cycle routed through a ghost node must NOT be reported.
        const nodes: GraphNode[] = [
            { id: 'a', type: 'field', label: 'A' },
            { id: 'secret', type: 'field', label: 'not visible to you', ghost: true },
            { id: 'b', type: 'field', label: 'B' },
        ];
        const edges: GraphEdge[] = [
            { from: 'a', to: 'secret', kind: 'formula' },
            { from: 'secret', to: 'b', kind: 'formula' },
            { from: 'b', to: 'a', kind: 'formula' },
        ];
        expect(findGraphCycles(nodes, edges)).toEqual([]);
    });

    it('extracts piping references while respecting escapes, filters, and external vars', () => {
        const template =
            'Hello {{ customer.name | fallback: "Guest" }} \\{{ ignored }} {{ $context.tenant }} {{ $user.email }} {{ $index }} {{ $total }}';
        expect(extractPipingReferences(template)).toEqual(['customer.name', '$total']);
        expect(extractPipingReferences('')).toEqual([]);
        expect(extractPipingReferences('No placeholders here')).toEqual([]);
    });

    it('computes deterministic layered layouts for empty, acyclic, and cyclic graphs', () => {
        expect(computeLayeredLayout({ nodes: [], edges: [], cycles: [] })).toEqual({
            width: 0,
            height: 0,
            nodeWidth: 176,
            nodeHeight: 44,
            nodes: [],
            edges: [],
        });

        const diamond = buildDependencyGraph(loadFixture('diamond.json').schema);
        const diamondLayout = computeLayeredLayout(diamond);
        expect(diamondLayout.nodes).toHaveLength(diamond.nodes.length);
        expect(diamondLayout.edges).toHaveLength(diamond.edges.length);
        expect(diamondLayout.edges.every((edge) => !edge.isBackEdge)).toBe(true);

        const cyclic = buildDependencyGraph(loadFixture('value-flow-cycle.json').schema);
        const cyclicLayout = computeLayeredLayout(cyclic);
        expect(cyclicLayout.nodes).toHaveLength(2);
        expect(cyclicLayout.edges.some((edge) => edge.isBackEdge)).toBe(true);
    });
});
