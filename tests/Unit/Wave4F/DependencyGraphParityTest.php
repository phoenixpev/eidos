<?php

declare(strict_types=1);

use Eidos\Forms\Support\Graph\DependencyGraph;
use Eidos\Forms\Support\Graph\EdgeKind;
use Eidos\Forms\Support\Graph\GraphEdge;
use Eidos\Forms\Support\Graph\GraphNode;

/**
 * @return array<string, array{0: string}>
 */
function loadW4FGraphFixtureDataset(): array
{
    $files = glob(__DIR__.'/../../Fixtures/graph/*.json');
    if (! is_array($files)) {
        return [];
    }

    sort($files);
    $dataset = [];
    foreach ($files as $file) {
        $dataset[basename($file, '.json')] = [$file];
    }

    return $dataset;
}

it('includes all 10 canonical graph parity fixture files', function (): void {
    $files = glob(__DIR__.'/../../Fixtures/graph/*.json');
    expect($files)->toBeArray()->toHaveCount(10);
});

it('matches every canonical graph parity fixture exactly via DependencyGraph::fromSchema()', function (string $fixturePath): void {
    $raw = file_get_contents($fixturePath);
    expect($raw)->toBeString();

    /** @var array{name: string, schema: array<string, mixed>, expected: array<string, mixed>} $fixture */
    $fixture = json_decode((string) $raw, true, 512, JSON_THROW_ON_ERROR);
    $actual = DependencyGraph::fromSchema($fixture['schema'])->toArray();

    expect($actual)->toBe($fixture['expected']);
})->with(loadW4FGraphFixtureDataset());

it('builds all 14 EdgeKind values, detects Tarjan SCC cycles, and excludes ghost nodes via DependencyGraph::fromSnapshot()', function (): void {
    $snapshot = [
        'content' => [
            'computedVariables' => [
                'derived' => 'source + 1',
            ],
            'fields' => [
                'source' => ['label' => 'Source'],
                'mapped' => ['label' => 'Mapped'],
                'target' => [
                    'label' => 'Target {{ source }}',
                    'conditions' => [
                        'visible' => ['op' => 'filled', 'field' => 'source'],
                        'hidden' => ['op' => 'equals', 'field' => 'source', 'value' => 'h'],
                        'disabled' => ['op' => 'equals', 'field' => 'source', 'value' => 'd'],
                        'readonly' => ['op' => 'equals', 'field' => 'source', 'value' => 'r'],
                        'required' => ['op' => 'equals', 'field' => 'source', 'value' => 'q'],
                        'fetch' => ['op' => 'filled', 'field' => 'source'],
                        'override' => [['when' => ['op' => 'equals', 'field' => 'source', 'value' => 'o']]],
                    ],
                    'dependsOn' => ['source'],
                    'defaultFrom' => 'source',
                    'lookup' => ['mapsTo' => ['mapped'], 'dependsOn' => ['source']],
                    'countFrom' => 'source',
                    'serverConditions' => [['dependsOn' => ['source']]],
                    'piping' => ['source'],
                ],
            ],
            'tree' => [],
        ],
    ];

    $graph = DependencyGraph::fromSnapshot($snapshot);
    $kinds = array_values(array_unique(array_map(
        static fn (GraphEdge $edge): string => $edge->kind->value,
        $graph->edges(),
    )));
    sort($kinds);

    $expectedKinds = array_map(static fn (EdgeKind $k): string => $k->value, EdgeKind::cases());
    sort($expectedKinds);

    expect($expectedKinds)->toHaveCount(14);
    expect($kinds)->toBe($expectedKinds);
    expect($graph->cycles())->toBe([]);
    expect($graph->hasErrorCycles())->toBeFalse();

    // Tarjan SCC: value-flow cycle => error, condition-only cycle => warning, ghost node excluded from cycles.
    $cyclicGraph = new DependencyGraph(
        nodes: [
            new GraphNode('a', 'field', 'A'),
            new GraphNode('b', 'field', 'B'),
            new GraphNode('c', 'field', 'C'),
            new GraphNode('d', 'field', 'D'),
            new GraphNode('ghost', 'field', 'not visible to you', ghost: true),
            new GraphNode('live', 'field', 'Live'),
        ],
        edges: [
            new GraphEdge('a', 'b', EdgeKind::Formula),
            new GraphEdge('b', 'a', EdgeKind::DefaultFrom),
            new GraphEdge('c', 'd', EdgeKind::Visible),
            new GraphEdge('d', 'c', EdgeKind::Disabled),
            new GraphEdge('ghost', 'live', EdgeKind::Formula),
            new GraphEdge('live', 'ghost', EdgeKind::Formula),
        ],
    );

    expect($cyclicGraph->hasErrorCycles())->toBeTrue();
    expect($cyclicGraph->cycles())->toHaveCount(2);
    expect($cyclicGraph->toArray()['cycles'])->toBe([
        ['nodeIds' => ['a', 'b'], 'severity' => 'error'],
        ['nodeIds' => ['c', 'd'], 'severity' => 'warning'],
    ]);
});
