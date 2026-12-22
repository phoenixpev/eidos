<?php

declare(strict_types=1);

namespace Eidos\Forms\Engine;

use Eidos\Forms\Exceptions\ConditionCycleException;

/**
 * Compiles a deterministic topological evaluation order over field template paths (`items.*.x`).
 * Throws ConditionCycleException with the exact cycle path on any circular dependency (E10 §0.9).
 */
final class DependencyGraphCompiler
{
    /**
     * Compile evaluation order from a map of `nodePath => list<dependencyPaths>`.
     *
     * Edges mean: each dependency must be evaluated BEFORE `nodePath`.
     *
     * @param  array<string, list<string>>  $dependencies
     * @return list<string>
     *
     * @throws ConditionCycleException
     */
    public function compile(array $dependencies): array
    {
        $allNodes = [];
        foreach ($dependencies as $node => $deps) {
            $allNodes[$node] = true;
            foreach ($deps as $dep) {
                $normalized = $this->normalizeDependencyPath($dep);
                if ($normalized !== '') {
                    $allNodes[$normalized] = true;
                }
            }
        }

        $nodeList = array_keys($allNodes);
        sort($nodeList);

        /** @var array<string, 0|1|2> $state  0 = unvisited, 1 = visiting, 2 = visited */
        $state = [];
        /** @var list<string> $stack */
        $stack = [];
        /** @var list<string> $order */
        $order = [];

        foreach ($nodeList as $node) {
            if (($state[$node] ?? 0) === 0) {
                $this->visit($node, $dependencies, $state, $stack, $order);
            }
        }

        return $order;
    }

    /**
     * @param  array<string, list<string>>  $dependencies
     * @param  array<string, 0|1|2>  $state
     * @param  list<string>  $stack
     * @param  list<string>  $order
     */
    private function visit(
        string $node,
        array $dependencies,
        array &$state,
        array &$stack,
        array &$order,
    ): void {
        $state[$node] = 1;
        $stack[] = $node;

        $deps = [];
        foreach ($dependencies[$node] ?? [] as $rawDep) {
            $dep = $this->normalizeDependencyPath($rawDep);
            if ($dep !== '' && ! in_array($dep, $deps, true)) {
                $deps[] = $dep;
            }
        }
        sort($deps);

        foreach ($deps as $dep) {
            $depState = $state[$dep] ?? 0;

            if ($depState === 1) {
                $cycleStart = array_search($dep, $stack, true);
                $cycle = $cycleStart !== false
                    ? [...array_slice($stack, $cycleStart), $dep]
                    : [$node, $dep, $node];

                throw new ConditionCycleException($cycle);
            }

            if ($depState === 0) {
                $this->visit($dep, $dependencies, $state, $stack, $order);
            }
        }

        array_pop($stack);
        $state[$node] = 2;
        $order[] = $node;
    }

    private function normalizeDependencyPath(string $path): string
    {
        $trimmed = trim($path);
        if ($trimmed === '' || str_starts_with($trimmed, '$context.') || str_starts_with($trimmed, '$user.') || $trimmed === '$index') {
            return '';
        }

        return $trimmed;
    }
}
