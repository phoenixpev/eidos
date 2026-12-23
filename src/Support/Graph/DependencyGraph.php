<?php

declare(strict_types=1);

namespace Eidos\Forms\Support\Graph;

use Eidos\Forms\DevTools\Snapshot\SchemaSnapshot;
use Eidos\Forms\Exceptions\FormulaException;
use Eidos\Forms\Formulas\FormulaParser;

/**
 * Canonical dependency graph with Tarjan SCC cycle detection.
 *
 * Mirrors the TypeScript `buildDependencyGraph()` implementation so PHP and JS
 * produce byte-identical node/edge/cycle output on shared fixture corpora.
 */
final class DependencyGraph
{
    private const GHOST_LABEL = 'not visible to you';

    /** @var list<string> */
    private const RESERVED_PREFIXES = [
        '$context.',
        '$user.',
        '$submission.',
        '$quiz.',
        '$score',
    ];

    /** @var list<GraphNode> */
    private readonly array $nodes;

    /** @var list<GraphEdge> */
    private readonly array $edges;

    /** @var list<GraphCycle> */
    private readonly array $cycles;

    /**
     * @param  list<GraphNode>  $nodes
     * @param  list<GraphEdge>  $edges
     * @param  list<GraphCycle>|null  $cycles
     */
    public function __construct(
        array $nodes,
        array $edges,
        ?array $cycles = null,
    ) {
        $sortedNodes = $nodes;
        usort($sortedNodes, static fn (GraphNode $a, GraphNode $b): int => strcmp($a->id, $b->id));

        $sortedEdges = $edges;
        usort($sortedEdges, static function (GraphEdge $a, GraphEdge $b): int {
            return strcmp($a->from, $b->from)
                ?: strcmp($a->to, $b->to)
                ?: strcmp($a->kind->value, $b->kind->value);
        });

        $this->nodes = $sortedNodes;
        $this->edges = $sortedEdges;
        $this->cycles = $cycles ?? $this->detectCycles();
    }

    /**
     * Build a dependency graph from a canonical SchemaSnapshot or its array representation.
     *
     * @param  SchemaSnapshot|array<string, mixed>  $snapshot
     */
    public static function fromSnapshot(SchemaSnapshot|array $snapshot): self
    {
        $content = $snapshot instanceof SchemaSnapshot
            ? $snapshot->content
            : (is_array($snapshot['content'] ?? null) ? $snapshot['content'] : $snapshot);

        /** @var array<string, GraphNode> $nodes */
        $nodes = [];
        /** @var array<string, GraphEdge> $edgeMap */
        $edgeMap = [];
        $parser = new FormulaParser;

        $computedVariables = is_array($content['computedVariables'] ?? null) ? $content['computedVariables'] : [];
        foreach ($computedVariables as $varName => $definition) {
            $name = null;

            if (is_string($varName) && $varName !== '') {
                $name = ltrim($varName, '$');
            } elseif (is_array($definition) && is_string($definition['name'] ?? null)) {
                $name = ltrim($definition['name'], '$');
            }

            if ($name === null || $name === '') {
                continue;
            }

            $nodeId = '$'.$name;
            $nodes[$nodeId] = new GraphNode(id: $nodeId, type: 'computed', label: $nodeId);
        }

        $fields = is_array($content['fields'] ?? null) ? $content['fields'] : [];
        foreach ($fields as $path => $field) {
            if (! is_string($path) || $path === '' || ! is_array($field)) {
                continue;
            }

            $label = is_string($field['label'] ?? null) && $field['label'] !== ''
                ? $field['label']
                : $path;

            $nodes[$path] = new GraphNode(id: $path, type: 'field', label: $label);
        }

        $tree = is_array($content['tree'] ?? null) ? $content['tree'] : [];
        self::collectContainerNodes($tree, $nodes, $edgeMap);

        // Extract computed variable formula edges.
        foreach ($computedVariables as $varName => $definition) {
            $name = null;
            $expression = null;

            if (is_string($varName) && $varName !== '') {
                $name = ltrim($varName, '$');
                if (is_string($definition)) {
                    $expression = $definition;
                } elseif (is_array($definition) && is_string($definition['expression'] ?? null)) {
                    $expression = $definition['expression'];
                }
            } elseif (is_array($definition) && is_string($definition['name'] ?? null)) {
                $name = ltrim($definition['name'], '$');
                $expression = is_string($definition['expression'] ?? null) ? $definition['expression'] : null;
            }

            if ($name === null || $name === '' || $expression === null || $expression === '') {
                continue;
            }

            $targetId = '$'.$name;
            self::addFormulaDependencies($expression, $targetId, null, EdgeKind::Formula, $parser, $nodes, $edgeMap);
        }

        // Extract field-level edges.
        foreach ($fields as $path => $field) {
            if (! is_string($path) || $path === '' || ! is_array($field)) {
                continue;
            }

            $repeaterPrefix = self::enclosingRepeaterPrefix($path);

            $conditions = is_array($field['conditions'] ?? null) ? $field['conditions'] : [];
            self::addConditionMapEdges($conditions, $path, $repeaterPrefix, $nodes, $edgeMap);

            $formula = $field['formula'] ?? null;
            if (is_string($formula) && $formula !== '') {
                self::addFormulaDependencies($formula, $path, $repeaterPrefix, EdgeKind::Formula, $parser, $nodes, $edgeMap);
            } elseif (is_array($formula) && is_string($formula['expression'] ?? null) && $formula['expression'] !== '') {
                self::addFormulaDependencies($formula['expression'], $path, $repeaterPrefix, EdgeKind::Formula, $parser, $nodes, $edgeMap);
            }

            $defaultFrom = $field['defaultFrom'] ?? null;
            if (is_string($defaultFrom) && $defaultFrom !== '') {
                $source = self::normalizeRef($defaultFrom, $repeaterPrefix);
                if ($source !== null) {
                    self::addEdge($edgeMap, $nodes, $source, $path, EdgeKind::DefaultFrom);
                }
            } elseif (is_array($defaultFrom)) {
                $kind = $defaultFrom['kind'] ?? null;
                if ($kind === 'field' && is_string($defaultFrom['source'] ?? null) && $defaultFrom['source'] !== '') {
                    $source = self::normalizeRef($defaultFrom['source'], $repeaterPrefix);
                    if ($source !== null) {
                        self::addEdge($edgeMap, $nodes, $source, $path, EdgeKind::DefaultFrom);
                    }
                } elseif ($kind === 'formula' && is_string($defaultFrom['expression'] ?? null) && $defaultFrom['expression'] !== '') {
                    self::addFormulaDependencies($defaultFrom['expression'], $path, $repeaterPrefix, EdgeKind::DefaultFrom, $parser, $nodes, $edgeMap);
                }
            }

            $dependsOn = is_array($field['dependsOn'] ?? null) ? $field['dependsOn'] : [];
            foreach ($dependsOn as $dep) {
                if (! is_string($dep) || $dep === '') {
                    continue;
                }
                $source = self::normalizeRef($dep, $repeaterPrefix);
                if ($source !== null) {
                    self::addEdge($edgeMap, $nodes, $source, $path, EdgeKind::DependsOn);
                }
            }

            $lookup = is_array($field['lookup'] ?? null) ? $field['lookup'] : null;
            if ($lookup !== null) {
                $mapsTo = is_array($lookup['mapsTo'] ?? null) ? $lookup['mapsTo'] : [];
                foreach ($mapsTo as $target) {
                    if (! is_string($target) || $target === '') {
                        continue;
                    }
                    $resolvedTarget = self::normalizeRef($target, $repeaterPrefix);
                    if ($resolvedTarget !== null) {
                        self::addEdge($edgeMap, $nodes, $path, $resolvedTarget, EdgeKind::LookupMapsTo);
                    }
                }

                $lookupDeps = is_array($lookup['dependsOn'] ?? null) ? $lookup['dependsOn'] : [];
                foreach ($lookupDeps as $dep) {
                    if (! is_string($dep) || $dep === '') {
                        continue;
                    }
                    $source = self::normalizeRef($dep, $repeaterPrefix);
                    if ($source !== null) {
                        self::addEdge($edgeMap, $nodes, $source, $path, EdgeKind::DependsOn);
                    }
                }
            }

            $countFrom = $field['countFrom'] ?? null;
            if (is_string($countFrom) && $countFrom !== '') {
                $source = self::normalizeRef($countFrom, $repeaterPrefix);
                if ($source !== null) {
                    self::addEdge($edgeMap, $nodes, $source, $path, EdgeKind::CountFrom);
                }
            } elseif (is_array($countFrom) && is_string($countFrom['field'] ?? null) && $countFrom['field'] !== '') {
                $source = self::normalizeRef($countFrom['field'], $repeaterPrefix);
                if ($source !== null) {
                    self::addEdge($edgeMap, $nodes, $source, $path, EdgeKind::CountFrom);
                }
            }

            $serverConditions = is_array($field['serverConditions'] ?? null) ? $field['serverConditions'] : [];
            foreach ($serverConditions as $serverCond) {
                if (! is_array($serverCond)) {
                    continue;
                }
                $serverDeps = is_array($serverCond['dependsOn'] ?? null) ? $serverCond['dependsOn'] : [];
                foreach ($serverDeps as $dep) {
                    if (! is_string($dep) || $dep === '') {
                        continue;
                    }
                    $source = self::normalizeRef($dep, $repeaterPrefix);
                    if ($source !== null) {
                        self::addEdge($edgeMap, $nodes, $source, $path, EdgeKind::ServerCondition);
                    }
                }
            }

            $pipingRefs = is_array($field['piping'] ?? null) ? $field['piping'] : [];
            foreach ($pipingRefs as $ref) {
                if (! is_string($ref) || $ref === '') {
                    continue;
                }
                $source = self::normalizeRef($ref, $repeaterPrefix);
                if ($source !== null) {
                    self::addEdge($edgeMap, $nodes, $source, $path, EdgeKind::Piping);
                }
            }

            foreach (['label', 'hint', 'placeholder', 'description', 'content'] as $textKey) {
                $text = $field[$textKey] ?? null;
                if (is_string($text) && str_contains($text, '{{')) {
                    foreach (self::extractPipingRefs($text) as $ref) {
                        $source = self::normalizeRef($ref, $repeaterPrefix);
                        if ($source !== null) {
                            self::addEdge($edgeMap, $nodes, $source, $path, EdgeKind::Piping);
                        }
                    }
                }
            }
        }

        return new self(
            nodes: array_values($nodes),
            edges: array_values($edgeMap),
        );
    }

    /**
     * Build a dependency graph from a serialized runtime FormSchema array (matches TS buildDependencyGraph).
     *
     * @param  array<string, mixed>  $schema
     */
    public static function fromSchema(array $schema): self
    {
        /** @var array<string, GraphNode> $nodes */
        $nodes = [];
        /** @var array<string, GraphEdge> $edgeMap */
        $edgeMap = [];
        $parser = new FormulaParser;

        $computedVariables = is_array($schema['computedVariables'] ?? null) ? $schema['computedVariables'] : [];
        foreach ($computedVariables as $entry) {
            if (! is_array($entry) || ! is_string($entry['name'] ?? null) || $entry['name'] === '') {
                continue;
            }
            $nodeId = '$'.ltrim($entry['name'], '$');
            $nodes[$nodeId] = new GraphNode(id: $nodeId, type: 'computed', label: $nodeId);
        }

        $serverConditions = is_array($schema['serverConditions'] ?? null) ? $schema['serverConditions'] : [];
        $rawNodes = is_array($schema['schema'] ?? null) ? $schema['schema'] : [];
        self::walkRuntimeNodes($rawNodes, '', null, $parser, $nodes, $edgeMap, $serverConditions);

        foreach ($computedVariables as $entry) {
            if (! is_array($entry) || ! is_string($entry['name'] ?? null) || $entry['name'] === '') {
                continue;
            }
            $targetId = '$'.ltrim($entry['name'], '$');
            $deps = is_array($entry['dependencies'] ?? null) ? $entry['dependencies'] : null;
            if ($deps !== null) {
                $depFields = is_array($deps['fields'] ?? null) ? $deps['fields'] : [];
                $depVars = is_array($deps['variables'] ?? null) ? $deps['variables'] : [];
                foreach ($depFields as $dep) {
                    if (is_string($dep) && $dep !== '') {
                        $source = self::normalizeRef($dep, null);
                        if ($source !== null) {
                            self::addEdge($edgeMap, $nodes, $source, $targetId, EdgeKind::Formula);
                        }
                    }
                }
                foreach ($depVars as $var) {
                    if (is_string($var) && $var !== '') {
                        self::addEdge($edgeMap, $nodes, '$'.ltrim($var, '$'), $targetId, EdgeKind::Formula);
                    }
                }
            } elseif (is_string($entry['expression'] ?? null) && $entry['expression'] !== '') {
                self::addFormulaDependencies($entry['expression'], $targetId, null, EdgeKind::Formula, $parser, $nodes, $edgeMap);
            }
        }

        return new self(
            nodes: array_values($nodes),
            edges: array_values($edgeMap),
        );
    }

    /**
     * @return list<GraphNode>
     */
    public function nodes(): array
    {
        return $this->nodes;
    }

    /**
     * @return list<GraphEdge>
     */
    public function edges(): array
    {
        return $this->edges;
    }

    /**
     * @return list<GraphCycle>
     */
    public function cycles(): array
    {
        return $this->cycles;
    }

    public function hasErrorCycles(): bool
    {
        foreach ($this->cycles as $cycle) {
            if ($cycle->severity === 'error') {
                return true;
            }
        }

        return false;
    }

    public function toMermaid(int $maxNodes = 150): ?string
    {
        if (count($this->nodes) > $maxNodes) {
            return null;
        }

        $nodeIds = [];
        $index = 0;
        foreach ($this->nodes as $node) {
            $nodeIds[$node->id] = 'n'.$index;
            $index++;
        }

        $lines = ['flowchart LR'];
        foreach ($this->nodes as $node) {
            $mermaidId = $nodeIds[$node->id];
            $safeLabel = self::escapeMermaidLabel($node->label);

            $lines[] = match ($node->type) {
                'computed' => sprintf('    %s{{"%s"}}', $mermaidId, $safeLabel),
                'container' => sprintf('    %s["%s"]', $mermaidId, $safeLabel),
                default => sprintf('    %s(["%s"])', $mermaidId, $safeLabel),
            };
        }

        foreach ($this->edges as $edge) {
            $fromId = $nodeIds[$edge->from] ?? null;
            $toId = $nodeIds[$edge->to] ?? null;
            if ($fromId === null || $toId === null) {
                continue;
            }

            $edgeLabel = self::escapeMermaidLabel($edge->kind->value);
            $lines[] = sprintf('    %s -->|" %s "| %s', $fromId, $edgeLabel, $toId);
        }

        foreach ($this->cycles as $cycle) {
            $className = $cycle->severity === 'error' ? 'cycleError' : 'cycleWarning';
            foreach ($cycle->nodeIds as $id) {
                if (isset($nodeIds[$id])) {
                    $lines[] = sprintf('    class %s %s', $nodeIds[$id], $className);
                }
            }
        }

        if ($this->cycles !== []) {
            $lines[] = '    classDef cycleError stroke:#dc2626,stroke-width:2px';
            $lines[] = '    classDef cycleWarning stroke:#d97706,stroke-width:2px,stroke-dasharray:4 2';
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * @return array{
     *     nodes: list<array{id: string, type: 'field'|'computed'|'container', label: string, ghost?: true}>,
     *     edges: list<array{from: string, to: string, kind: string}>,
     *     cycles: list<array{nodeIds: list<string>, severity: 'error'|'warning'}>,
     * }
     */
    public function toArray(): array
    {
        return [
            'nodes' => array_map(static fn (GraphNode $n): array => $n->toArray(), $this->nodes),
            'edges' => array_map(static fn (GraphEdge $e): array => $e->toArray(), $this->edges),
            'cycles' => array_map(static fn (GraphCycle $c): array => $c->toArray(), $this->cycles),
        ];
    }

    /**
     * Tarjan's strongly connected components algorithm.
     *
     * Ghost nodes (missing/pruned references) never participate in cycles.
     *
     * @return list<GraphCycle>
     */
    private function detectCycles(): array
    {
        /** @var array<string, true> $ghostIds */
        $ghostIds = [];
        /** @var list<string> $allIds */
        $allIds = [];
        foreach ($this->nodes as $node) {
            if ($node->ghost) {
                $ghostIds[$node->id] = true;

                continue;
            }
            $allIds[] = $node->id;
        }

        /** @var array<string, list<string>> $adjacency */
        $adjacency = [];
        /** @var array<string, list<GraphEdge>> $edgeLookup */
        $edgeLookup = [];

        foreach ($this->edges as $edge) {
            if (isset($ghostIds[$edge->from]) || isset($ghostIds[$edge->to])) {
                continue;
            }

            $adjacency[$edge->from][] = $edge->to;
            $edgeLookup[$edge->from][] = $edge;
        }

        foreach ($adjacency as $from => $targets) {
            $unique = array_values(array_unique($targets));
            sort($unique);
            $adjacency[$from] = $unique;
        }

        $nextIndex = 0;
        /** @var array<string, int> $indices */
        $indices = [];
        /** @var array<string, int> $lowlink */
        $lowlink = [];
        /** @var list<string> $stack */
        $stack = [];
        /** @var array<string, true> $onStack */
        $onStack = [];
        /** @var list<list<string>> $sccs */
        $sccs = [];

        $strongConnect = static function (string $nodeId) use (
            &$strongConnect,
            &$nextIndex,
            &$indices,
            &$lowlink,
            &$stack,
            &$onStack,
            &$sccs,
            $adjacency,
        ): void {
            $indices[$nodeId] = $nextIndex;
            $lowlink[$nodeId] = $nextIndex;
            $nextIndex++;
            $stack[] = $nodeId;
            $onStack[$nodeId] = true;

            foreach ($adjacency[$nodeId] ?? [] as $neighbor) {
                if (! isset($indices[$neighbor])) {
                    $strongConnect($neighbor);
                    $lowlink[$nodeId] = min($lowlink[$nodeId], $lowlink[$neighbor]);
                } elseif (isset($onStack[$neighbor])) {
                    $lowlink[$nodeId] = min($lowlink[$nodeId], $indices[$neighbor]);
                }
            }

            if ($lowlink[$nodeId] === $indices[$nodeId]) {
                /** @var list<string> $component */
                $component = [];
                while (true) {
                    $member = array_pop($stack);
                    if ($member === null) {
                        break;
                    }
                    unset($onStack[$member]);
                    $component[] = $member;
                    if ($member === $nodeId) {
                        break;
                    }
                }

                $sccs[] = $component;
            }
        };

        foreach ($allIds as $id) {
            if (! isset($indices[$id])) {
                $strongConnect($id);
            }
        }

        /** @var list<GraphCycle> $cycles */
        $cycles = [];

        foreach ($sccs as $component) {
            $size = count($component);
            if ($size === 0) {
                continue;
            }

            if ($size === 1) {
                $only = $component[0];
                $hasSelfLoop = false;
                $hasValueFlow = false;

                foreach ($edgeLookup[$only] ?? [] as $edge) {
                    if ($edge->to === $only) {
                        $hasSelfLoop = true;
                        if ($edge->kind->isValueFlow()) {
                            $hasValueFlow = true;
                        }
                    }
                }

                if (! $hasSelfLoop) {
                    continue;
                }

                $cycles[] = new GraphCycle(
                    nodeIds: [$only],
                    severity: $hasValueFlow ? 'error' : 'warning',
                );

                continue;
            }

            sort($component);
            $memberSet = array_fill_keys($component, true);
            $hasValueFlow = false;

            foreach ($component as $member) {
                foreach ($edgeLookup[$member] ?? [] as $edge) {
                    if (isset($memberSet[$edge->to]) && $edge->kind->isValueFlow()) {
                        $hasValueFlow = true;
                        break 2;
                    }
                }
            }

            $cycles[] = new GraphCycle(
                nodeIds: $component,
                severity: $hasValueFlow ? 'error' : 'warning',
            );
        }

        usort($cycles, static function (GraphCycle $a, GraphCycle $b): int {
            return strcmp(implode("\0", $a->nodeIds), implode("\0", $b->nodeIds));
        });

        return $cycles;
    }

    /**
     * @param  array<mixed, mixed>  $tree
     * @param  array<string, GraphNode>  $nodes
     * @param  array<string, GraphEdge>  $edgeMap
     */
    private static function collectContainerNodes(
        array $tree,
        array &$nodes,
        array &$edgeMap,
        ?string $repeaterPrefix = null,
    ): void {
        foreach ($tree as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $type = is_string($entry['type'] ?? null) ? $entry['type'] : '';
            $name = is_string($entry['name'] ?? null) ? $entry['name'] : '';
            $conditions = is_array($entry['conditions'] ?? null) ? $entry['conditions'] : [];

            $nextRepeaterPrefix = $repeaterPrefix;
            if ($name !== '' && in_array($type, ['repeater', 'table_repeater'], true)) {
                $nextRepeaterPrefix = $repeaterPrefix !== null && $repeaterPrefix !== ''
                    ? $repeaterPrefix.'.*.'.$name
                    : $name;
            }

            if ($name !== '' && $conditions !== []) {
                $containerId = 'container:'.$name;
                $label = is_string($entry['label'] ?? null) && $entry['label'] !== ''
                    ? $entry['label']
                    : $name;

                if (! isset($nodes[$containerId])) {
                    $nodes[$containerId] = new GraphNode(id: $containerId, type: 'container', label: $label);
                }

                self::addConditionMapEdges($conditions, $containerId, $repeaterPrefix, $nodes, $edgeMap);
            }

            $children = is_array($entry['children'] ?? null) ? $entry['children'] : [];
            if ($children !== []) {
                self::collectContainerNodes($children, $nodes, $edgeMap, $nextRepeaterPrefix);
            }
        }
    }

    /**
     * @param  array<mixed, mixed>  $rawNodes
     * @param  array<string, GraphNode>  $nodes
     * @param  array<string, GraphEdge>  $edgeMap
     * @param  array<mixed, mixed>  $serverConditions
     */
    private static function walkRuntimeNodes(
        array $rawNodes,
        string $prefix,
        ?string $repeaterPrefix,
        FormulaParser $parser,
        array &$nodes,
        array &$edgeMap,
        array $serverConditions = [],
    ): void {
        foreach ($rawNodes as $node) {
            if (! is_array($node)) {
                continue;
            }

            $nodeType = is_string($node['nodeType'] ?? null) ? $node['nodeType'] : '';
            $component = is_string($node['component'] ?? null) ? $node['component'] : '';
            $name = is_string($node['name'] ?? null) ? $node['name'] : '';
            $explicitPath = is_string($node['path'] ?? null) ? $node['path'] : '';
            $props = is_array($node['props'] ?? null) ? $node['props'] : [];

            $isContainer = $nodeType === 'container' || is_array($node['children'] ?? null) || is_array($node['blocks'] ?? null);

            if ($isContainer) {
                $groupPrefix = $component === 'group' && is_string($props['prefix'] ?? null) ? $props['prefix'] : '';
                $containerPath = $explicitPath !== ''
                    ? $explicitPath
                    : ($groupPrefix !== '' ? self::joinPath($prefix, $groupPrefix) : ($name !== '' ? self::joinPath($prefix, $name) : $prefix));

                $conditions = is_array($node['conditions'] ?? null) ? $node['conditions'] : [];
                $countFrom = $node['countFrom'] ?? null;
                $countFromField = null;
                if (is_string($countFrom) && $countFrom !== '') {
                    $countFromField = $countFrom;
                } elseif (is_array($countFrom) && is_string($countFrom['field'] ?? null) && $countFrom['field'] !== '') {
                    $countFromField = $countFrom['field'];
                }

                if ($name !== '' && ($conditions !== [] || $countFromField !== null)) {
                    $containerId = 'container:'.$name;
                    $label = is_string($node['label'] ?? null) && $node['label'] !== '' ? $node['label'] : $name;
                    $nodes[$containerId] = new GraphNode(id: $containerId, type: 'container', label: $label);
                    self::addConditionMapEdges($conditions, $containerId, $repeaterPrefix, $nodes, $edgeMap, $serverConditions);
                    if ($countFromField !== null) {
                        $source = self::normalizeRef($countFromField, $repeaterPrefix);
                        if ($source !== null) {
                            self::addEdge($edgeMap, $nodes, $source, $containerId, EdgeKind::CountFrom);
                        }
                    }
                }

                $isRepeater = in_array($component, ['repeater', 'table_repeater'], true);
                $childPrefix = $isRepeater
                    ? $containerPath.'.*'
                    : ($component === 'group' && $groupPrefix !== '' ? $containerPath : $prefix);
                $nextRepeaterPrefix = $isRepeater ? $containerPath : $repeaterPrefix;

                if (is_array($node['children'] ?? null)) {
                    self::walkRuntimeNodes($node['children'], $childPrefix, $nextRepeaterPrefix, $parser, $nodes, $edgeMap, $serverConditions);
                }
                if (is_array($node['pivotSchema'] ?? null)) {
                    self::walkRuntimeNodes($node['pivotSchema'], $childPrefix, $nextRepeaterPrefix, $parser, $nodes, $edgeMap, $serverConditions);
                }
                if (is_array($node['blocks'] ?? null)) {
                    foreach ($node['blocks'] as $block) {
                        if (is_array($block) && is_array($block['schema'] ?? null)) {
                            self::walkRuntimeNodes($block['schema'], $containerPath.'.*', $containerPath, $parser, $nodes, $edgeMap, $serverConditions);
                        }
                    }
                }

                continue;
            }

            if ($nodeType === 'display') {
                continue;
            }

            if ($explicitPath !== '') {
                $trimmedExplicit = str_starts_with($explicitPath, '$.') ? substr($explicitPath, 2) : $explicitPath;
                if ($trimmedExplicit === '') {
                    $fieldPath = self::joinPath($prefix, $name);
                } elseif ($prefix !== '' && $repeaterPrefix !== null) {
                    $rowPrefix = $repeaterPrefix.'.*';
                    $groupSuffix = str_starts_with($prefix, $rowPrefix.'.')
                        ? substr($prefix, strlen($rowPrefix) + 1)
                        : '';
                    if ($trimmedExplicit === $prefix || str_starts_with($trimmedExplicit, $prefix.'.')) {
                        $fieldPath = $trimmedExplicit;
                    } elseif ($trimmedExplicit === $rowPrefix || str_starts_with($trimmedExplicit, $rowPrefix.'.')) {
                        $fieldPath = $trimmedExplicit;
                    } elseif ($groupSuffix !== '' && str_starts_with($trimmedExplicit, $groupSuffix.'.')) {
                        $fieldPath = self::joinPath($rowPrefix, $trimmedExplicit);
                    } elseif (str_starts_with($trimmedExplicit, $repeaterPrefix.'.')) {
                        $fieldPath = self::joinPath($rowPrefix, substr($trimmedExplicit, strlen($repeaterPrefix) + 1));
                    } else {
                        $fieldPath = self::joinPath($prefix, $trimmedExplicit);
                    }
                } else {
                    $fieldPath = $trimmedExplicit;
                }
            } else {
                $fieldPath = self::joinPath($prefix, $name);
            }

            if ($fieldPath === '') {
                continue;
            }

            $label = is_string($node['label'] ?? null) && $node['label'] !== '' ? $node['label'] : $fieldPath;
            $nodes[$fieldPath] = new GraphNode(id: $fieldPath, type: 'field', label: $label);

            $conditions = is_array($node['conditions'] ?? null) ? $node['conditions'] : [];
            self::addConditionMapEdges($conditions, $fieldPath, $repeaterPrefix, $nodes, $edgeMap, $serverConditions);

            $overrides = is_array($node['overrides'] ?? null) ? $node['overrides'] : [];
            foreach ($overrides as $override) {
                if (is_array($override) && is_array($override['when'] ?? null)) {
                    self::collectConditionAstEdges($override['when'], $fieldPath, EdgeKind::Override, $repeaterPrefix, $nodes, $edgeMap, $serverConditions);
                }
            }

            $formula = $node['formula'] ?? null;
            if (is_string($formula) && $formula !== '') {
                self::addFormulaDependencies($formula, $fieldPath, $repeaterPrefix, EdgeKind::Formula, $parser, $nodes, $edgeMap);
            } elseif (is_array($formula)) {
                $deps = is_array($formula['dependencies'] ?? null) ? $formula['dependencies'] : null;
                if ($deps !== null) {
                    foreach (is_array($deps['fields'] ?? null) ? $deps['fields'] : [] as $dep) {
                        if (is_string($dep) && $dep !== '') {
                            $source = self::normalizeRef($dep, $repeaterPrefix);
                            if ($source !== null) {
                                self::addEdge($edgeMap, $nodes, $source, $fieldPath, EdgeKind::Formula);
                            }
                        }
                    }
                    foreach (is_array($deps['variables'] ?? null) ? $deps['variables'] : [] as $var) {
                        if (is_string($var) && $var !== '') {
                            self::addEdge($edgeMap, $nodes, '$'.ltrim($var, '$'), $fieldPath, EdgeKind::Formula);
                        }
                    }
                } elseif (is_string($formula['expression'] ?? null) && $formula['expression'] !== '') {
                    self::addFormulaDependencies($formula['expression'], $fieldPath, $repeaterPrefix, EdgeKind::Formula, $parser, $nodes, $edgeMap);
                }
            }

            $defaultFrom = is_array($node['defaultFrom'] ?? null) ? $node['defaultFrom'] : null;
            if ($defaultFrom !== null) {
                $kind = $defaultFrom['kind'] ?? null;
                if ($kind === 'field' && is_string($defaultFrom['source'] ?? null) && $defaultFrom['source'] !== '') {
                    $source = self::normalizeRef($defaultFrom['source'], $repeaterPrefix);
                    if ($source !== null) {
                        self::addEdge($edgeMap, $nodes, $source, $fieldPath, EdgeKind::DefaultFrom);
                    }
                } elseif ($kind === 'formula' && is_string($defaultFrom['expression'] ?? null) && $defaultFrom['expression'] !== '') {
                    self::addFormulaDependencies($defaultFrom['expression'], $fieldPath, $repeaterPrefix, EdgeKind::DefaultFrom, $parser, $nodes, $edgeMap);
                }
            }

            $remote = is_array($node['remote'] ?? null) ? $node['remote'] : null;
            if ($remote !== null && is_array($remote['dependsOn'] ?? null)) {
                foreach ($remote['dependsOn'] as $dep) {
                    if (is_string($dep) && $dep !== '') {
                        $source = self::normalizeRef($dep, $repeaterPrefix);
                        if ($source !== null) {
                            self::addEdge($edgeMap, $nodes, $source, $fieldPath, EdgeKind::DependsOn);
                        }
                    }
                }
            }

            $lookup = is_array($node['lookup'] ?? null) ? $node['lookup'] : null;
            if ($lookup !== null) {
                foreach (is_array($lookup['mapsTo'] ?? null) ? $lookup['mapsTo'] : [] as $target) {
                    if (is_string($target) && $target !== '') {
                        $resolvedTarget = self::normalizeRef($target, $repeaterPrefix);
                        if ($resolvedTarget !== null) {
                            self::addEdge($edgeMap, $nodes, $fieldPath, $resolvedTarget, EdgeKind::LookupMapsTo);
                        }
                    }
                }
                foreach (is_array($lookup['dependsOn'] ?? null) ? $lookup['dependsOn'] : [] as $dep) {
                    if (is_string($dep) && $dep !== '') {
                        $source = self::normalizeRef($dep, $repeaterPrefix);
                        if ($source !== null) {
                            self::addEdge($edgeMap, $nodes, $source, $fieldPath, EdgeKind::DependsOn);
                        }
                    }
                }
            }

            foreach (['label', 'hint', 'placeholder', 'description'] as $textKey) {
                $text = $node[$textKey] ?? null;
                if (is_string($text) && str_contains($text, '{{')) {
                    foreach (self::extractPipingRefs($text) as $ref) {
                        $source = self::normalizeRef($ref, $repeaterPrefix);
                        if ($source !== null) {
                            self::addEdge($edgeMap, $nodes, $source, $fieldPath, EdgeKind::Piping);
                        }
                    }
                }
            }
        }
    }

    /**
     * @param  array<mixed, mixed>  $conditions
     * @param  array<string, GraphNode>  $nodes
     * @param  array<string, GraphEdge>  $edgeMap
     * @param  array<mixed, mixed>  $serverConditions
     */
    private static function addConditionMapEdges(
        array $conditions,
        string $targetId,
        ?string $repeaterPrefix,
        array &$nodes,
        array &$edgeMap,
        array $serverConditions = [],
    ): void {
        $kindMap = [
            'visible' => EdgeKind::Visible,
            'hidden' => EdgeKind::Hidden,
            'disabled' => EdgeKind::Disabled,
            'readonly' => EdgeKind::Readonly,
            'required' => EdgeKind::Required,
            'fetch' => EdgeKind::Fetch,
            'override' => EdgeKind::Override,
        ];

        foreach ($conditions as $key => $ast) {
            if (! is_string($key) || ! isset($kindMap[$key])) {
                continue;
            }

            $edgeKind = $kindMap[$key];
            if ($key === 'override' && is_array($ast) && array_is_list($ast)) {
                foreach ($ast as $entry) {
                    if (is_array($entry) && is_array($entry['when'] ?? null)) {
                        self::collectConditionAstEdges($entry['when'], $targetId, $edgeKind, $repeaterPrefix, $nodes, $edgeMap, $serverConditions);
                    }
                }

                continue;
            }

            if (is_array($ast)) {
                self::collectConditionAstEdges($ast, $targetId, $edgeKind, $repeaterPrefix, $nodes, $edgeMap, $serverConditions);
            }
        }
    }

    /**
     * @param  array<mixed, mixed>  $ast
     * @param  array<string, GraphNode>  $nodes
     * @param  array<string, GraphEdge>  $edgeMap
     * @param  array<mixed, mixed>  $serverConditions
     */
    private static function collectConditionAstEdges(
        array $ast,
        string $targetId,
        EdgeKind $edgeKind,
        ?string $repeaterPrefix,
        array &$nodes,
        array &$edgeMap,
        array $serverConditions = [],
    ): void {
        $op = is_string($ast['op'] ?? null) ? $ast['op'] : '';

        if ($op === 'const') {
            return;
        }

        if ($op === 'server') {
            $serverKey = is_string($ast['key'] ?? null) ? $ast['key'] : '';
            if ($serverKey !== '' && isset($serverConditions[$serverKey]) && is_array($serverConditions[$serverKey])) {
                $dependsOn = is_array($serverConditions[$serverKey]['dependsOn'] ?? null)
                    ? $serverConditions[$serverKey]['dependsOn']
                    : [];
                foreach ($dependsOn as $dep) {
                    if (is_string($dep) && $dep !== '') {
                        $source = self::normalizeRef($dep, $repeaterPrefix);
                        if ($source !== null) {
                            self::addEdge($edgeMap, $nodes, $source, $targetId, EdgeKind::ServerCondition);
                        }
                    }
                }
            }

            return;
        }

        if ($op === 'and' || $op === 'or') {
            $children = $ast['rules'] ?? $ast['children'] ?? null;
            if (is_array($children)) {
                foreach ($children as $child) {
                    if (is_array($child)) {
                        self::collectConditionAstEdges($child, $targetId, $edgeKind, $repeaterPrefix, $nodes, $edgeMap, $serverConditions);
                    }
                }
            }

            return;
        }

        if ($op === 'not') {
            $child = $ast['rule'] ?? $ast['condition'] ?? null;
            if (is_array($child)) {
                self::collectConditionAstEdges($child, $targetId, $edgeKind, $repeaterPrefix, $nodes, $edgeMap, $serverConditions);
            }

            return;
        }

        if (in_array($op, ['any', 'all', 'none'], true)) {
            $repeater = is_string($ast['field'] ?? null) ? $ast['field'] : null;
            if ($repeater !== null && $repeater !== '') {
                $source = self::normalizeRef($repeater, $repeaterPrefix);
                if ($source !== null) {
                    self::addEdge($edgeMap, $nodes, $source, $targetId, $edgeKind);
                }
            }
            if (is_array($ast['where'] ?? null)) {
                self::collectConditionAstEdges($ast['where'], $targetId, $edgeKind, $repeater ?? $repeaterPrefix, $nodes, $edgeMap, $serverConditions);
            }

            return;
        }

        if ($op === 'count') {
            $repeater = is_string($ast['field'] ?? null) ? $ast['field'] : null;
            if ($repeater !== null && $repeater !== '') {
                $source = self::normalizeRef($repeater, $repeaterPrefix);
                if ($source !== null) {
                    self::addEdge($edgeMap, $nodes, $source, $targetId, $edgeKind);
                }
            }
            if (is_string($ast['valueField'] ?? null) && $ast['valueField'] !== '') {
                $vf = self::normalizeRef($ast['valueField'], $repeaterPrefix);
                if ($vf !== null) {
                    self::addEdge($edgeMap, $nodes, $vf, $targetId, $edgeKind);
                }
            }
            if (is_array($ast['where'] ?? null)) {
                self::collectConditionAstEdges($ast['where'], $targetId, $edgeKind, $repeater ?? $repeaterPrefix, $nodes, $edgeMap, $serverConditions);
            }

            return;
        }

        $field = $ast['field'] ?? null;
        if (is_string($field) && $field !== '') {
            $source = self::normalizeRef($field, $repeaterPrefix);
            if ($source !== null) {
                self::addEdge($edgeMap, $nodes, $source, $targetId, $edgeKind);
            }
        }

        $valueField = $ast['valueField'] ?? null;
        if (is_string($valueField) && $valueField !== '') {
            $source = self::normalizeRef($valueField, $repeaterPrefix);
            if ($source !== null) {
                self::addEdge($edgeMap, $nodes, $source, $targetId, $edgeKind);
            }
        }
    }

    /**
     * @param  array<string, GraphNode>  $nodes
     * @param  array<string, GraphEdge>  $edgeMap
     */
    private static function addFormulaDependencies(
        string $expression,
        string $targetId,
        ?string $repeaterPrefix,
        EdgeKind $edgeKind,
        FormulaParser $parser,
        array &$nodes,
        array &$edgeMap,
    ): void {
        $ast = null;
        try {
            $ast = $parser->parse($expression);
        } catch (FormulaException) {
            try {
                $ast = $parser->parseV2($expression);
            } catch (FormulaException) {
                return;
            }
        }

        $deps = $ast->getDependencies();
        foreach ($deps['fields'] as $fieldRef) {
            $source = self::normalizeRef($fieldRef, $repeaterPrefix);
            if ($source !== null) {
                self::addEdge($edgeMap, $nodes, $source, $targetId, $edgeKind);
            }
        }

        foreach ($deps['variables'] as $varName) {
            $source = self::normalizeRef('$'.ltrim($varName, '$'), $repeaterPrefix);
            if ($source !== null) {
                self::addEdge($edgeMap, $nodes, $source, $targetId, $edgeKind);
            }
        }
    }

    /**
     * @param  array<string, GraphEdge>  $edgeMap
     * @param  array<string, GraphNode>  $nodes
     */
    private static function addEdge(
        array &$edgeMap,
        array &$nodes,
        string $from,
        string $to,
        EdgeKind $kind,
    ): void {
        if ($from === '' || $to === '') {
            return;
        }

        if (! isset($nodes[$from])) {
            $nodes[$from] = new GraphNode(
                id: $from,
                type: str_starts_with($from, '$') ? 'computed' : (str_starts_with($from, 'container:') ? 'container' : 'field'),
                label: self::GHOST_LABEL,
                ghost: true,
            );
        }

        $key = $from."\0".$to."\0".$kind->value;
        $edgeMap[$key] = new GraphEdge(from: $from, to: $to, kind: $kind);
    }

    /**
     * Extract piping target references (`{{ path | filter }}`) skipping escaped `\{{`.
     *
     * @return list<string>
     */
    private static function extractPipingRefs(string $template): array
    {
        $refs = [];
        $offset = 0;

        while (($open = strpos($template, '{{', $offset)) !== false) {
            if ($open > 0 && $template[$open - 1] === '\\') {
                $offset = $open + 2;

                continue;
            }

            $close = strpos($template, '}}', $open + 2);
            if ($close === false) {
                break;
            }

            $inner = trim(substr($template, $open + 2, $close - ($open + 2)));
            $parts = explode('|', $inner, 2);
            $target = trim($parts[0]);

            if ($target !== '' && (
                preg_match('/^\$[A-Za-z_][A-Za-z0-9_]*\z/', $target) === 1
                || preg_match('/^(?:\$\.|(?:\.\.\/)+)?[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*\z/', $target) === 1
            )) {
                $refs[] = $target;
            }

            $offset = $close + 2;
        }

        return $refs;
    }

    private static function normalizeRef(string $ref, ?string $repeaterPrefix): ?string
    {
        $trimmed = trim($ref);
        if ($trimmed === '' || $trimmed === '$index') {
            return null;
        }

        foreach (self::RESERVED_PREFIXES as $prefix) {
            if ($trimmed === $prefix || str_starts_with($trimmed, $prefix)) {
                return null;
            }
        }

        if (str_starts_with($trimmed, '$.')) {
            $relative = substr($trimmed, 2);
            if ($relative === '') {
                return null;
            }

            return ($repeaterPrefix !== null && $repeaterPrefix !== '')
                ? $repeaterPrefix.'.*.'.$relative
                : $relative;
        }

        if (str_starts_with($trimmed, '../')) {
            $remainder = $trimmed;
            $parentParts = ($repeaterPrefix !== null && $repeaterPrefix !== '')
                ? explode('.*.', $repeaterPrefix)
                : [];

            while (str_starts_with($remainder, '../')) {
                $remainder = substr($remainder, 3);
                array_pop($parentParts);
            }

            if ($remainder === '') {
                return null;
            }

            return $parentParts !== []
                ? implode('.*.', $parentParts).'.*.'.$remainder
                : $remainder;
        }

        return preg_replace('/(?<=\.)\d+(?=\.|\z)/', '*', $trimmed) ?? $trimmed;
    }

    private static function enclosingRepeaterPrefix(string $path): ?string
    {
        $pos = strrpos($path, '.*.');

        return $pos !== false ? substr($path, 0, $pos) : null;
    }

    private static function joinPath(string $prefix, string $segment): string
    {
        if ($prefix === '') {
            return $segment;
        }

        if ($segment === '') {
            return $prefix;
        }

        return $prefix.'.'.$segment;
    }

    private static function escapeMermaidLabel(string $label): string
    {
        return str_replace(
            ['\\', '"', '[', ']', '{', '}', '<', '>', '|', "\r", "\n"],
            ['/', "'", '(', ')', '(', ')', '&lt;', '&gt;', '/', ' ', ' '],
            $label,
        );
    }
}
