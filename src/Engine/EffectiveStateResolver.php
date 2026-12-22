<?php

declare(strict_types=1);

namespace Eidos\Forms\Engine;

use Eidos\Forms\Conditions\Condition;
use Eidos\Forms\Conditions\ConditionEvaluator;

/**
 * Evaluates node visibility in topological order to enforce the E10 §0.9 effective-value rule:
 * hidden or pruned fields always evaluate to `null` regardless of `clearWhenHidden`.
 */
final class EffectiveStateResolver
{
    public function __construct(
        private readonly ConditionEvaluator $conditionEvaluator = new ConditionEvaluator,
        private readonly DependencyGraphCompiler $graphCompiler = new DependencyGraphCompiler,
    ) {}

    /**
     * @param  array<string, Condition|array<string, mixed>|bool|null>  $visibilityRules  Keyed by concrete/template path.
     * @param  array<string, string>  $parentMap  Optional `childPath => parentPath`.
     * @param  list<string>  $prunedPaths  Paths hidden by `canSee` / `whenFeature` / question pool.
     * @return array{context: EvaluationContext, visible: array<string, bool>, hiddenPaths: list<string>}
     */
    public function resolve(
        array $visibilityRules,
        EvaluationContext $baseContext,
        array $parentMap = [],
        array $prunedPaths = [],
    ): array {
        $dependencies = [];
        foreach ($visibilityRules as $path => $rule) {
            $deps = [];
            if (isset($parentMap[$path])) {
                $deps[] = $parentMap[$path];
            }
            if ($rule instanceof Condition) {
                $deps = [...$deps, ...$rule->getDependencies()];
            } elseif (is_array($rule)) {
                $deps = [...$deps, ...Condition::fromArray($rule)->getDependencies()];
            }
            $dependencies[$path] = $deps;
        }

        $order = $this->graphCompiler->compile($dependencies);
        $hiddenSet = [];
        foreach ($prunedPaths as $pruned) {
            $hiddenSet[$pruned] = true;
        }

        $visible = [];
        $currentContext = $baseContext->withHidden(array_keys($hiddenSet));

        foreach ($order as $path) {
            if (isset($hiddenSet[$path])) {
                $visible[$path] = false;

                continue;
            }

            $parent = $parentMap[$path] ?? null;
            if ($parent !== null && isset($hiddenSet[$parent])) {
                $hiddenSet[$path] = true;
                $visible[$path] = false;
                $currentContext = $currentContext->withHidden(array_keys($hiddenSet));

                continue;
            }

            if (! array_key_exists($path, $visibilityRules)) {
                $visible[$path] = true;

                continue;
            }

            $rule = $visibilityRules[$path];
            $isVisible = match (true) {
                $rule === null => true,
                is_bool($rule) => $rule,
                default => $this->conditionEvaluator->evaluate($rule, $currentContext),
            };

            $visible[$path] = $isVisible;
            if (! $isVisible) {
                $hiddenSet[$path] = true;
                $currentContext = $currentContext->withHidden(array_keys($hiddenSet));
            }
        }

        $hiddenPaths = array_keys($hiddenSet);
        sort($hiddenPaths);

        return [
            'context' => $currentContext,
            'visible' => $visible,
            'hiddenPaths' => $hiddenPaths,
        ];
    }
}
