<?php

declare(strict_types=1);

namespace Eidos\Forms\Conditions;

use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Engine\EvaluationContext;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Layouts\Step;

final class StepBranchEvaluator
{
    public const int MAX_STEP_TRANSITIONS = 32;

    public function __construct(
        private readonly ConditionEvaluator $conditionEvaluator = new ConditionEvaluator,
    ) {}

    /**
     * Determine whether any Step container inside the schema declares jump or early-end rules.
     *
     * @param  list<NodeContract>  $nodes
     */
    public static function hasStepJumpRules(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if ($node instanceof Repeater || $node instanceof BlockBuilder) {
                continue;
            }

            if ($node instanceof Step) {
                if ($node->getJumpRules() !== []) {
                    return true;
                }

                continue;
            }

            if ($node instanceof ContainerContract && self::hasStepJumpRules($node->getChildren())) {
                return true;
            }
        }

        return false;
    }

    /**
     * Evaluate the next single-hop transition from $currentStep, keeping full parity with
     * resources/js/engine/stepNavigation.ts.
     *
     * @param  list<Step>  $visibleSteps
     * @param  list<string>  $stepHistory
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $variables
     * @param  array<string, mixed>  $context
     * @return array{kind: 'jump', target: string}
     *                                             | array{kind: 'next', target: string}
     *                                             | array{kind: 'end_early', fromStep: string, outcome: string|null, message: string|null, submitAction: string|null}
     *                                             | array{kind: 'complete'}
     */
    public function resolveNextStepTransition(
        Step $currentStep,
        array $visibleSteps,
        array $stepHistory,
        array $state,
        array $variables = [],
        array $context = [],
        ?EvaluationContext $evaluationContext = null,
    ): array {
        $currentName = $currentStep->getName();
        /** @var array<string, Step> $visibleByName */
        $visibleByName = [];
        $currentIndex = -1;

        foreach ($visibleSteps as $index => $step) {
            $name = $step->getName();
            if ($name === '') {
                continue;
            }

            if (! isset($visibleByName[$name])) {
                $visibleByName[$name] = $step;
            }

            if ($currentIndex === -1 && $name === $currentName) {
                $currentIndex = $index;
            }
        }

        $v2Context = null;
        if ($evaluationContext !== null) {
            $v2Context = $variables !== []
                ? $evaluationContext->withState($state)->withComputed($variables)
                : $evaluationContext->withState($state);
        } elseif (EvaluationContext::hasEngineV2Context($context)) {
            $v2Context = EvaluationContext::fromRuntimeContext(
                state: $state,
                context: $context,
                variables: $variables,
            );
        }

        foreach ($currentStep->getJumpRules() as $rule) {
            $matched = $v2Context !== null
                ? $this->conditionEvaluator->evaluateV2($rule['when'], $v2Context)
                : $this->conditionEvaluator->evaluate($rule['when'], $state, [], $variables);
            if (! $matched) {
                continue;
            }

            if ($rule['type'] === 'end_early') {
                return [
                    'kind' => 'end_early',
                    'fromStep' => $currentName,
                    'outcome' => $rule['outcome'],
                    'message' => $rule['message'],
                    'submitAction' => $rule['submitAction'],
                ];
            }

            $target = $rule['target'];
            if (
                ! isset($visibleByName[$target])
                || $target === $currentName
                || in_array($target, $stepHistory, true)
            ) {
                continue;
            }

            return [
                'kind' => 'jump',
                'target' => $target,
            ];
        }

        if ($currentIndex >= 0) {
            $total = count($visibleSteps);
            for ($index = $currentIndex + 1; $index < $total; $index++) {
                $candidateName = $visibleSteps[$index]->getName();
                if ($candidateName === '' || in_array($candidateName, $stepHistory, true)) {
                    continue;
                }

                return [
                    'kind' => 'next',
                    'target' => $candidateName,
                ];
            }
        }

        return ['kind' => 'complete'];
    }

    /**
     * Replay step branching rules server-side from the first visible Step.
     *
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $variables
     * @return array{
     *     reachableSteps: list<string>,
     *     skippedSteps: list<string>,
     *     earlyEndOutcome: string|null,
     * }
     */
    public function evaluate(
        array $nodes,
        array $state,
        array $context = [],
        array $variables = [],
        ?EvaluationContext $evaluationContext = null,
    ): array {
        $resolvedEvalCtx = $evaluationContext !== null
            ? ($variables !== [] ? $evaluationContext->withState($state)->withComputed($variables) : $evaluationContext->withState($state))
            : null;
        $evalContext = $resolvedEvalCtx !== null ? $resolvedEvalCtx->mergeIntoContext($context) : $context;
        if ($variables !== []) {
            $evalContext[HiddenStateCleaner::CONTEXT_VARIABLES_KEY] = $variables;
        }

        /** @var list<Step> $visibleSteps */
        $visibleSteps = [];
        $this->collectVisibleSteps(
            nodes: $nodes,
            state: $state,
            evalContext: $evalContext,
            ancestorHidden: false,
            visibleSteps: $visibleSteps,
        );

        if ($visibleSteps === []) {
            return [
                'reachableSteps' => [],
                'skippedSteps' => [],
                'earlyEndOutcome' => null,
            ];
        }

        /** @var array<string, Step> $visibleByName */
        $visibleByName = [];
        foreach ($visibleSteps as $step) {
            $name = $step->getName();
            if ($name !== '' && ! isset($visibleByName[$name])) {
                $visibleByName[$name] = $step;
            }
        }

        $currentStep = $visibleSteps[0];
        $currentName = $currentStep->getName();
        /** @var list<string> $stepHistory */
        $stepHistory = $currentName !== '' ? [$currentName] : [];
        $earlyEndOutcome = null;

        $maxHops = min(count($visibleSteps), self::MAX_STEP_TRANSITIONS);
        for ($hop = 0; $hop < $maxHops; $hop++) {
            $transition = $this->resolveNextStepTransition(
                currentStep: $currentStep,
                visibleSteps: $visibleSteps,
                stepHistory: $stepHistory,
                state: $state,
                variables: $variables,
                context: $evalContext,
                evaluationContext: $resolvedEvalCtx,
            );

            if ($transition['kind'] === 'end_early') {
                $earlyEndOutcome = $transition['outcome'];

                break;
            }

            if ($transition['kind'] === 'complete') {
                break;
            }

            $nextName = $transition['target'];
            if (in_array($nextName, $stepHistory, true) || ! isset($visibleByName[$nextName])) {
                break;
            }

            $stepHistory[] = $nextName;
            $currentStep = $visibleByName[$nextName];
        }

        /** @var array<string, true> $reachableSet */
        $reachableSet = [];
        foreach ($stepHistory as $reachableName) {
            $reachableSet[$reachableName] = true;
        }

        /** @var list<string> $skippedSteps */
        $skippedSteps = [];
        foreach (array_keys($visibleByName) as $visibleName) {
            if (! isset($reachableSet[$visibleName])) {
                $skippedSteps[] = $visibleName;
            }
        }

        return [
            'reachableSteps' => $stepHistory,
            'skippedSteps' => $skippedSteps,
            'earlyEndOutcome' => $earlyEndOutcome,
        ];
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $evalContext
     * @param  list<Step>  $visibleSteps
     */
    private function collectVisibleSteps(
        array $nodes,
        array $state,
        array $evalContext,
        bool $ancestorHidden,
        array &$visibleSteps,
    ): void {
        if ($ancestorHidden) {
            return;
        }

        foreach ($nodes as $node) {
            if ($node instanceof Repeater || $node instanceof BlockBuilder) {
                continue;
            }

            if ($node instanceof Step) {
                if ($node->canBeSeen($evalContext) && $node->isVisible($state, $evalContext)) {
                    $visibleSteps[] = $node;
                }

                continue;
            }

            if ($node instanceof ContainerContract) {
                if (method_exists($node, 'canBeSeen') && $node->canBeSeen($evalContext) === false) {
                    continue;
                }

                $isHidden = ! $node->isVisible($state, $evalContext);
                if (! $isHidden) {
                    $this->collectVisibleSteps(
                        nodes: $node->getChildren(),
                        state: $state,
                        evalContext: $evalContext,
                        ancestorHidden: false,
                        visibleSteps: $visibleSteps,
                    );
                }
            }
        }
    }
}
