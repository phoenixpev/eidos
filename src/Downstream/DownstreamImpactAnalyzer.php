<?php

declare(strict_types=1);

namespace Eidos\Forms\Downstream;

use Eidos\Forms\Conditions\StepBranchEvaluator;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Enums\ClearWhenHidden;
use Eidos\Forms\Enums\DependencyBehavior;
use Eidos\Forms\Fields\AbstractField;
use Eidos\Forms\Fields\AbstractOptionField;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Layouts\Step;
use Eidos\Forms\Layouts\Task;
use Eidos\Forms\Support\CapabilityAllowlistCollector;
use Eidos\Forms\Support\PathResolver;

/**
 * Pure server-side dry-run mirror of `computeDownstreamImpact` (never exposes field values).
 */
final class DownstreamImpactAnalyzer
{
    private const int MAX_PASSES = 10;

    public function __construct(
        private readonly StepBranchEvaluator $stepBranchEvaluator = new StepBranchEvaluator,
    ) {}

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $currentState
     * @param  array<string, mixed>  $context
     * @param  list<string>  $visitedSteps
     * @return array{
     *     items: list<array{path: string, label: string, step?: string, reason: string}>,
     *     serverDependent: bool,
     * }
     */
    public function analyze(
        array $nodes,
        array $currentState,
        string $sourcePath,
        mixed $nextValue,
        array $context = [],
        DownstreamScope $scope = DownstreamScope::LaterSteps,
        bool $includeStrippedOnSubmit = true,
        array $visitedSteps = [],
    ): array {
        $nextState = $currentState;
        PathResolver::set($nextState, $sourcePath, $nextValue);

        $beforeSkipped = $this->skippedStepLookup($nodes, $currentState, $context);
        $beforeMeta = [];
        $this->collectSnapshot($nodes, $currentState, $context, null, null, false, $beforeSkipped, $beforeMeta);

        $sourceStep = $beforeMeta[$sourcePath]['step'] ?? null;
        $visitedLookup = array_fill_keys($visitedSteps, true);

        /** @var array<string, array{path: string, label: string, step?: string, reason: string}> $impacted */
        $impacted = [];
        /** @var array<string, true> $changedPaths */
        $changedPaths = [$sourcePath => true];
        $serverDependent = false;

        for ($pass = 0; $pass < self::MAX_PASSES; $pass++) {
            $passBeforeCount = count($impacted);
            $afterSkipped = $this->skippedStepLookup($nodes, $nextState, $context);
            $afterMeta = [];
            $this->collectSnapshot($nodes, $nextState, $context, null, null, false, $afterSkipped, $afterMeta);

            foreach ($afterMeta as $path => $meta) {
                if ($meta['hasServerCondition'] && $this->referencesAnyPath($meta['serverDependsOn'], $changedPaths)) {
                    $serverDependent = true;
                }

                if ($path === $sourcePath) {
                    continue;
                }

                if ($scope === DownstreamScope::LaterSteps && $sourceStep !== null && $meta['step'] === $sourceStep) {
                    continue;
                }

                $wasVisible = $beforeMeta[$path]['visible'] ?? false;
                $isVisible = $meta['visible'];

                if ($wasVisible && ! $isVisible) {
                    $reason = $this->classifyHiddenReason(
                        policy: $meta['clearPolicy'],
                        ancestorHidden: $meta['ancestorHidden'],
                        step: $meta['step'],
                        scope: $scope,
                        includeStrippedOnSubmit: $includeStrippedOnSubmit,
                        visitedLookup: $visitedLookup,
                    );

                    if ($reason !== null && $this->hasUserEnteredValue($currentState, $path, $meta['default'], $meta['hasDefault'])) {
                        $this->recordItem($impacted, $path, $meta['label'], $meta['step'], $reason);

                        if ($reason !== 'stripped_on_submit') {
                            PathResolver::forget($nextState, $path);
                            $changedPaths[$path] = true;
                        }
                    }

                    continue;
                }

                if (
                    $meta['clearDependencyOnChange']
                    && $this->referencesAnyPath($meta['dependsOn'], $changedPaths)
                    && $this->hasUserEnteredValue($currentState, $path, $meta['default'], $meta['hasDefault'])
                ) {
                    $this->recordItem($impacted, $path, $meta['label'], $meta['step'], 'dependency_cleared');
                    PathResolver::forget($nextState, $path);
                    $changedPaths[$path] = true;
                }

                if ($meta['countFrom'] !== null && isset($changedPaths[$meta['countFrom']])) {
                    $targetCount = $this->toNonNegativeInt(PathResolver::get($nextState, $meta['countFrom']));
                    $existingRows = PathResolver::get($currentState, $path);
                    if ($targetCount !== null && is_array($existingRows) && array_is_list($existingRows)) {
                        $rowCount = count($existingRows);
                        if ($targetCount < $rowCount) {
                            $shrunk = array_slice($existingRows, 0, $targetCount);
                            PathResolver::set($nextState, $path, $shrunk);
                            $changedPaths[$path] = true;

                            for ($index = $targetCount; $index < $rowCount; $index++) {
                                if ($this->isEmptyRow($existingRows[$index])) {
                                    continue;
                                }

                                $itemPath = "{$path}.{$index}";
                                $itemLabel = "{$meta['label']} ".($index + 1);
                                $this->recordItem($impacted, $itemPath, $itemLabel, $meta['step'], 'repeater_shrink');
                            }
                        }
                    }
                }
            }

            if (count($impacted) === $passBeforeCount) {
                break;
            }
        }

        return [
            'items' => array_values($impacted),
            'serverDependent' => $serverDependent,
        ];
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $context
     * @return array<string, true>
     */
    private function skippedStepLookup(array $nodes, array $state, array $context): array
    {
        $branchResult = $this->stepBranchEvaluator->evaluate($nodes, $state, $context);
        $skipped = [];
        foreach ($branchResult['skippedSteps'] as $stepName) {
            $skipped[$stepName] = true;
        }

        return $skipped;
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $context
     * @param  array<string, true>  $skippedSteps
     * @param  array<string, array{
     *     label: string,
     *     step: string|null,
     *     visible: bool,
     *     ancestorHidden: bool,
     *     clearPolicy: ClearWhenHidden,
     *     default: mixed,
     *     hasDefault: bool,
     *     dependsOn: list<string>,
     *     clearDependencyOnChange: bool,
     *     countFrom: string|null,
     *     hasServerCondition: bool,
     *     serverDependsOn: list<string>,
     * }>  $meta
     */
    private function collectSnapshot(
        array $nodes,
        array $state,
        array $context,
        ?string $prefix,
        ?string $currentStep,
        bool $ancestorHidden,
        array $skippedSteps,
        array &$meta,
    ): void {
        foreach ($nodes as $node) {
            if (! CapabilityAllowlistCollector::nodeCanBeSeen($node, $context)) {
                continue;
            }

            $isSkipped = ($node instanceof Step || $node instanceof Task) && isset($skippedSteps[$node->getName()]);
            $nodeVisible = ! $ancestorHidden && ! $isSkipped && $node->isVisible($state, $context);

            [$hasServer, $serverDeps] = $this->readServerConditionMeta($node);

            if ($node instanceof BlockBuilder) {
                $path = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                $meta[$path] = [
                    'label' => $node->getLabel() ?? $node->getName(),
                    'step' => $currentStep,
                    'visible' => $nodeVisible,
                    'ancestorHidden' => $ancestorHidden,
                    'clearPolicy' => $node->getClearWhenHidden(),
                    'default' => null,
                    'hasDefault' => false,
                    'dependsOn' => [],
                    'clearDependencyOnChange' => false,
                    'countFrom' => null,
                    'hasServerCondition' => $hasServer,
                    'serverDependsOn' => $serverDeps,
                ];

                foreach ($node->getBlocks() as $block) {
                    if (! $block->canBeSeen($context)) {
                        continue;
                    }

                    $this->collectSnapshot(
                        $block->getSchema(),
                        $state,
                        $context,
                        "{$path}.{$block->getType()}.{$node->getDataKey()}",
                        $currentStep,
                        ! $nodeVisible,
                        $skippedSteps,
                        $meta,
                    );
                }

                continue;
            }

            if ($node instanceof Repeater) {
                $path = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                $meta[$path] = [
                    'label' => $node->getLabel() ?? $node->getName(),
                    'step' => $currentStep,
                    'visible' => $nodeVisible,
                    'ancestorHidden' => $ancestorHidden,
                    'clearPolicy' => $node->getClearWhenHidden(),
                    'default' => null,
                    'hasDefault' => false,
                    'dependsOn' => [],
                    'clearDependencyOnChange' => false,
                    'countFrom' => $this->readCountFrom($node),
                    'hasServerCondition' => $hasServer,
                    'serverDependsOn' => $serverDeps,
                ];

                $this->collectSnapshot(
                    $node->getChildren(),
                    $state,
                    $context,
                    $path,
                    $currentStep,
                    ! $nodeVisible,
                    $skippedSteps,
                    $meta,
                );

                continue;
            }

            if ($node instanceof ContainerContract) {
                $nextStep = ($node instanceof Step || $node instanceof Task)
                    ? $node->getName()
                    : $currentStep;
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? CapabilityAllowlistCollector::joinPath($prefix, $groupPrefix)
                    : $prefix;

                $this->collectSnapshot(
                    $node->getChildren(),
                    $state,
                    $context,
                    $nextPrefix,
                    $nextStep,
                    ! $nodeVisible,
                    $skippedSteps,
                    $meta,
                );

                continue;
            }

            if (! $node instanceof FieldContract) {
                continue;
            }

            $path = $prefix !== null && $prefix !== ''
                ? CapabilityAllowlistCollector::joinPath($prefix, $node->getName())
                : ($node->getPath() !== '' ? $node->getPath() : $node->getName());

            if ($path === '') {
                continue;
            }

            $label = $node instanceof AbstractField ? $node->getLabel() : $node->getName();
            $hasDefault = $node instanceof AbstractField && $node->hasDefault();
            $default = $hasDefault && $node instanceof AbstractField ? $node->getDefault() : null;
            $dependsOn = $node instanceof AbstractOptionField ? $node->getDependsOn() : [];
            $clearDependencyOnChange = $node instanceof AbstractOptionField
                && $node->getDependencyBehavior() === DependencyBehavior::ClearAndRefetch;

            $meta[$path] = [
                'label' => $label,
                'step' => $currentStep,
                'visible' => $nodeVisible,
                'ancestorHidden' => $ancestorHidden,
                'clearPolicy' => $node->getClearWhenHidden(),
                'default' => $default,
                'hasDefault' => $hasDefault,
                'dependsOn' => $dependsOn,
                'clearDependencyOnChange' => $clearDependencyOnChange,
                'countFrom' => null,
                'hasServerCondition' => $hasServer,
                'serverDependsOn' => $serverDeps,
            ];
        }
    }

    /**
     * @param  array<string, true>  $visitedLookup
     */
    private function classifyHiddenReason(
        ClearWhenHidden $policy,
        bool $ancestorHidden,
        ?string $step,
        DownstreamScope $scope,
        bool $includeStrippedOnSubmit,
        array $visitedLookup,
    ): ?string {
        return match ($policy) {
            ClearWhenHidden::OnHidden => 'hidden_cleared',
            ClearWhenHidden::OnHiddenContainer => $ancestorHidden ? 'container_hidden_cleared' : null,
            ClearWhenHidden::OnSubmit => $includeStrippedOnSubmit && (
                ($step !== null && isset($visitedLookup[$step]))
                || ($visitedLookup === [] && $scope === DownstreamScope::All)
            )
                ? 'stripped_on_submit'
                : null,
            ClearWhenHidden::Never => null,
        };
    }

    /**
     * @param  array<string, mixed>  $currentState
     */
    private function hasUserEnteredValue(array $currentState, string $path, mixed $default, bool $hasDefault): bool
    {
        if (! PathResolver::exists($currentState, $path)) {
            return false;
        }

        $value = PathResolver::get($currentState, $path);
        if ($value === null || $value === '' || $value === []) {
            return false;
        }

        if ($hasDefault && $value === $default) {
            return false;
        }

        return true;
    }

    private function isEmptyRow(mixed $row): bool
    {
        if (! is_array($row) || $row === []) {
            return true;
        }

        foreach ($row as $value) {
            if ($value !== null && $value !== '' && $value !== []) {
                return false;
            }
        }

        return true;
    }

    private function toNonNegativeInt(mixed $value): ?int
    {
        if (is_int($value) && $value >= 0) {
            return $value;
        }

        if (is_string($value) && ctype_digit(trim($value))) {
            return (int) trim($value);
        }

        return null;
    }

    /**
     * @param  list<string>  $candidates
     * @param  array<string, true>  $changedPaths
     */
    private function referencesAnyPath(array $candidates, array $changedPaths): bool
    {
        foreach ($candidates as $candidate) {
            if (isset($changedPaths[$candidate])) {
                return true;
            }
        }

        return false;
    }

    private function readCountFrom(object $node): ?string
    {
        if (! method_exists($node, 'getCountFrom')) {
            return null;
        }

        $value = $node->getCountFrom();

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /**
     * @return array{0: bool, 1: list<string>}
     */
    private function readServerConditionMeta(object $node): array
    {
        if (! method_exists($node, 'getServerConditions')) {
            return [false, []];
        }

        $defs = $node->getServerConditions();
        if (! is_array($defs) || $defs === []) {
            return [false, []];
        }

        $deps = [];
        foreach ($defs as $def) {
            if (is_object($def) && property_exists($def, 'dependsOn') && is_array($def->dependsOn)) {
                foreach ($def->dependsOn as $dep) {
                    if (is_string($dep) && $dep !== '') {
                        $deps[] = $dep;
                    }
                }
            }
        }

        return [true, array_values(array_unique($deps))];
    }

    /**
     * @param  array<string, array{path: string, label: string, step?: string, reason: string}>  $impacted
     */
    private function recordItem(array &$impacted, string $path, string $label, ?string $step, string $reason): void
    {
        if (isset($impacted[$path])) {
            return;
        }

        $item = [
            'path' => $path,
            'label' => $label,
            'reason' => $reason,
        ];

        if ($step !== null) {
            $item['step'] = $step;
        }

        $impacted[$path] = $item;
    }
}
