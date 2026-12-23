<?php

declare(strict_types=1);

namespace Eidos\Forms\Conditions;

use Eidos\Forms\Collaboration\ReviewLockEnforcer;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Engine\EvaluationContext;
use Eidos\Forms\Enums\ClearWhenHidden;
use Eidos\Forms\Fields\MatrixField;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Layouts\Step;
use Eidos\Forms\Support\PathResolver;

/**
 * Enforces `ClearWhenHidden` rules and strips `canSee(false)` / `canEdit(false)` mutations.
 *
 * Optional node hooks (for WS-3b1/WS-3b2 concrete nodes beyond NodeContract):
 * - `canBeSeen(array $context = []): bool` (returns false when `canSee()` denies access)
 * - `canBeEdited(array $context = []): bool` (returns false when `canEdit()` denies edits)
 * - `getComponent(): string` (identifies `repeater` / `table_repeater` containers)
 * - `getClearWhenHidden(): ClearWhenHidden` (optional on containers)
 *
 * Row frames inside repeaters are passed via `$context['__frames']` (list of row arrays).
 */
final class HiddenStateCleaner
{
    public const CONTEXT_FRAMES_KEY = '__frames';

    public const CONTEXT_VARIABLES_KEY = '__variables';

    private const MAX_CASCADE_PASSES = 10;

    public function __construct(
        private readonly ConditionEvaluator $conditionEvaluator = new ConditionEvaluator,
        private readonly StepBranchEvaluator $stepBranchEvaluator = new StepBranchEvaluator,
    ) {}

    /**
     * Clean submitted/live state against authorization, visibility, and clearWhenHidden rules.
     *
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $originalState  Bound model values preserved when `canEdit(false)`.
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $variables  Computed variable values keyed without leading `$`.
     * @param  list<string>  $lockedPaths  Approved field paths restored from server-authoritative state.
     * @param  array<string, mixed>|null  $originalValues  Optional override original values for locked field restoration (defaults to `$originalState`).
     * @return array<string, mixed>
     */
    public function clean(
        array $nodes,
        array $state,
        array $originalState = [],
        array $context = [],
        bool $isSubmit = true,
        array $variables = [],
        array $lockedPaths = [],
        ?array $originalValues = null,
        ?EvaluationContext $evaluationContext = null,
    ): array {
        $cleaned = $this->runPasses(
            nodes: $nodes,
            state: $state,
            originalState: $originalState,
            context: $context,
            isSubmit: $isSubmit,
            variables: $variables,
            evaluationContext: $evaluationContext,
        )['cleaned'];

        if ($lockedPaths !== []) {
            $cleaned = ReviewLockEnforcer::enforceLockedValues(
                submitted: $cleaned,
                original: $originalValues ?? $originalState,
                lockedFields: $lockedPaths,
            );
        }

        return $cleaned;
    }

    /**
     * Enforce only `canSee(false)` / `canEdit(false)` guards without evaluating visibility conditions.
     *
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $originalState
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function cleanAuthorized(
        array $nodes,
        array $state,
        array $originalState = [],
        array $context = [],
    ): array {
        return $this->runPasses(
            nodes: $nodes,
            state: $state,
            originalState: $originalState,
            context: $context,
            isSubmit: false,
            variables: [],
            enforceVisibility: false,
        )['cleaned'];
    }

    /**
     * Return concrete field/container paths excluded from validation under current state.
     *
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $variables  Computed variable values keyed without leading `$`.
     * @return list<string>
     */
    public function hiddenPaths(
        array $nodes,
        array $state,
        array $context = [],
        bool $isSubmit = true,
        array $variables = [],
        ?EvaluationContext $evaluationContext = null,
    ): array {
        return $this->runPasses(
            nodes: $nodes,
            state: $state,
            originalState: [],
            context: $context,
            isSubmit: $isSubmit,
            variables: $variables,
            evaluationContext: $evaluationContext,
        )['hiddenPaths'];
    }

    /**
     * Re-run passes until state stabilizes (bounded by MAX_CASCADE_PASSES for cycles).
     *
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $originalState
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $variables
     * @return array{cleaned: array<string, mixed>, hiddenPaths: list<string>}
     */
    private function runPasses(
        array $nodes,
        array $state,
        array $originalState,
        array $context,
        bool $isSubmit,
        array $variables = [],
        bool $enforceVisibility = true,
        ?EvaluationContext $evaluationContext = null,
    ): array {
        $cleaned = $state;
        /** @var list<string> $allHiddenPaths */
        $allHiddenPaths = [];

        for ($pass = 0; $pass < self::MAX_CASCADE_PASSES; $pass++) {
            $snapshot = $cleaned;
            $passEvalCtx = null;
            $passContext = $context;
            if ($evaluationContext !== null) {
                $passEvalCtx = $variables !== []
                    ? $evaluationContext->withState($snapshot)->withComputed($variables)
                    : $evaluationContext->withState($snapshot);
                $passContext = $passEvalCtx->mergeIntoContext($context);
            }

            /** @var list<string> $passHiddenPaths */
            $passHiddenPaths = [];
            /** @var array<string, true> $skippedSteps */
            $skippedSteps = [];
            if ($enforceVisibility) {
                $branchResult = $this->stepBranchEvaluator->evaluate(
                    $nodes,
                    $snapshot,
                    $passContext,
                    $variables,
                    $passEvalCtx,
                );
                foreach ($branchResult['skippedSteps'] as $stepName) {
                    $skippedSteps[$stepName] = true;
                }
            }

            $this->walkNodes(
                nodes: $nodes,
                snapshot: $snapshot,
                cleaned: $cleaned,
                hiddenPaths: $passHiddenPaths,
                originalState: $originalState,
                context: $passContext,
                isSubmit: $isSubmit,
                ancestorCannotSee: false,
                ancestorCannotEdit: false,
                ancestorHidden: false,
                frames: [],
                currentPrefix: null,
                variables: $variables,
                enforceVisibility: $enforceVisibility,
                skippedSteps: $skippedSteps,
                evaluationContext: $passEvalCtx,
                rowScope: $passEvalCtx?->scope,
            );

            if ($passHiddenPaths !== []) {
                $allHiddenPaths = [...$allHiddenPaths, ...$passHiddenPaths];
            }

            if ($cleaned === $snapshot) {
                break;
            }
        }

        return [
            'cleaned' => $cleaned,
            'hiddenPaths' => array_values(array_unique($allHiddenPaths)),
        ];
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $snapshot  Immutable state snapshot for the current pass.
     * @param  array<string, mixed>  $cleaned
     * @param  list<string>  $hiddenPaths
     * @param  array<string, mixed>  $originalState
     * @param  array<string, mixed>  $context
     * @param  list<array<string, mixed>>  $frames
     * @param  array<string, mixed>  $variables
     * @param  array<string, true>  $skippedSteps
     * @param  array{rowPath: string, index: int, parent: array<string, mixed>|null}|null  $rowScope
     */
    private function walkNodes(
        array $nodes,
        array $snapshot,
        array &$cleaned,
        array &$hiddenPaths,
        array $originalState,
        array $context,
        bool $isSubmit,
        bool $ancestorCannotSee,
        bool $ancestorCannotEdit,
        bool $ancestorHidden,
        array $frames,
        ?string $currentPrefix,
        array $variables = [],
        bool $enforceVisibility = true,
        array $skippedSteps = [],
        ?EvaluationContext $evaluationContext = null,
        ?array $rowScope = null,
    ): void {
        $hasV2Context = $evaluationContext !== null || EvaluationContext::hasEngineV2Context($context);
        $evalContext = $context;
        if ($frames !== []) {
            $evalContext[self::CONTEXT_FRAMES_KEY] = $frames;
        }
        if ($variables !== []) {
            $evalContext[self::CONTEXT_VARIABLES_KEY] = $variables;
        }
        if ($hasV2Context && $rowScope !== null) {
            $evalContext['engine_scope'] = $rowScope;
        }

        foreach ($nodes as $node) {
            if ($node instanceof ContainerContract) {
                $this->walkContainer(
                    container: $node,
                    snapshot: $snapshot,
                    cleaned: $cleaned,
                    hiddenPaths: $hiddenPaths,
                    originalState: $originalState,
                    context: $context,
                    evalContext: $evalContext,
                    isSubmit: $isSubmit,
                    ancestorCannotSee: $ancestorCannotSee,
                    ancestorCannotEdit: $ancestorCannotEdit,
                    ancestorHidden: $ancestorHidden,
                    frames: $frames,
                    currentPrefix: $currentPrefix,
                    variables: $variables,
                    enforceVisibility: $enforceVisibility,
                    skippedSteps: $skippedSteps,
                    evaluationContext: $evaluationContext,
                    rowScope: $rowScope,
                );

                continue;
            }

            if ($node instanceof FieldContract) {
                $this->walkField(
                    field: $node,
                    snapshot: $snapshot,
                    cleaned: $cleaned,
                    hiddenPaths: $hiddenPaths,
                    originalState: $originalState,
                    context: $context,
                    evalContext: $evalContext,
                    isSubmit: $isSubmit,
                    ancestorCannotSee: $ancestorCannotSee,
                    ancestorCannotEdit: $ancestorCannotEdit,
                    ancestorHidden: $ancestorHidden,
                    currentPrefix: $currentPrefix,
                    enforceVisibility: $enforceVisibility,
                );

                if (
                    $node instanceof MatrixField
                    && $node->getExpandableDetailSchema() !== []
                    && ! $ancestorCannotSee
                    && $this->nodeCanBeSeen($node, $context)
                    && ! $ancestorCannotEdit
                    && $this->nodeCanBeEdited($node, $context)
                ) {
                    $matrixPath = $this->resolveFieldPath($node, $currentPrefix);
                    $rows = $matrixPath !== '' ? PathResolver::get($cleaned, $matrixPath) : null;
                    if (is_array($rows)) {
                        foreach ($rows as $index => $row) {
                            if (! is_array($row)) {
                                continue;
                            }

                            $intIndex = is_int($index) ? $index : (ctype_digit($index) ? (int) $index : 0);
                            $nextPath = "{$matrixPath}.{$index}";
                            $nextRowScope = $hasV2Context
                                ? ['rowPath' => $nextPath, 'index' => $intIndex, 'parent' => $rowScope]
                                : null;
                            $nextEvalCtx = $evaluationContext?->withScope($nextPath, $intIndex);

                            /** @var array<string, mixed> $row */
                            $this->walkNodes(
                                nodes: $node->getExpandableDetailSchema(),
                                snapshot: $snapshot,
                                cleaned: $cleaned,
                                hiddenPaths: $hiddenPaths,
                                originalState: $originalState,
                                context: $context,
                                isSubmit: $isSubmit,
                                ancestorCannotSee: false,
                                ancestorCannotEdit: false,
                                ancestorHidden: false,
                                frames: [...$frames, $row],
                                currentPrefix: $nextPath,
                                variables: $variables,
                                enforceVisibility: $enforceVisibility,
                                skippedSteps: [],
                                evaluationContext: $nextEvalCtx,
                                rowScope: $nextRowScope,
                            );
                        }
                    }
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $cleaned
     * @param  list<string>  $hiddenPaths
     * @param  array<string, mixed>  $originalState
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $evalContext
     * @param  list<array<string, mixed>>  $frames
     * @param  array<string, mixed>  $variables
     * @param  array<string, true>  $skippedSteps
     * @param  array{rowPath: string, index: int, parent: array<string, mixed>|null}|null  $rowScope
     */
    private function walkContainer(
        ContainerContract $container,
        array $snapshot,
        array &$cleaned,
        array &$hiddenPaths,
        array $originalState,
        array $context,
        array $evalContext,
        bool $isSubmit,
        bool $ancestorCannotSee,
        bool $ancestorCannotEdit,
        bool $ancestorHidden,
        array $frames,
        ?string $currentPrefix,
        array $variables = [],
        bool $enforceVisibility = true,
        array $skippedSteps = [],
        ?EvaluationContext $evaluationContext = null,
        ?array $rowScope = null,
    ): void {
        $canSee = ! $ancestorCannotSee && $this->nodeCanBeSeen($container, $context);
        $canEdit = ! $ancestorCannotEdit && $this->nodeCanBeEdited($container, $context);
        $isSkippedStep = $enforceVisibility && $container instanceof Step && isset($skippedSteps[$container->getName()]);
        $isHidden = $enforceVisibility && ($ancestorHidden || $isSkippedStep || ! $container->isVisible($snapshot, $evalContext));
        $isRepeater = $this->isRepeater($container);
        $isBlockBuilder = $container instanceof BlockBuilder;

        $ownSegment = ($isRepeater || $isBlockBuilder)
            ? $container->getName()
            : $container->getPrefix();

        $containerPath = null;
        if ($ownSegment !== null && $ownSegment !== '') {
            $containerPath = $currentPrefix !== null && $currentPrefix !== ''
                ? "{$currentPrefix}.{$ownSegment}"
                : $ownSegment;
        }

        if (! $canSee && $containerPath !== null) {
            PathResolver::forget($cleaned, $containerPath);
            $hiddenPaths[] = $containerPath;
        } elseif (! $canEdit && $containerPath !== null) {
            $this->restoreOrForget($cleaned, $originalState, $containerPath);
            $hiddenPaths[] = $containerPath;
        }

        if ($container instanceof BlockBuilder && $containerPath !== null) {
            if (! $canSee || ! $canEdit) {
                return;
            }

            if ($isHidden) {
                $policy = $this->containerClearPolicy($container);
                if ($this->shouldClear($policy, $ancestorHidden, $isSubmit)) {
                    PathResolver::forget($cleaned, $containerPath);
                    $hiddenPaths[] = $containerPath;

                    return;
                }
            }

            $rows = PathResolver::get($snapshot, $containerPath);
            if (! is_array($rows)) {
                return;
            }

            $typeKey = $container->getTypeKey();
            $dataKey = $container->getDataKey();

            $hasV2Context = $evaluationContext !== null || EvaluationContext::hasEngineV2Context($evalContext);
            $v2BlockContext = null;
            if ($enforceVisibility && $hasV2Context) {
                $v2BlockContext = $evaluationContext
                    ?? EvaluationContext::fromRuntimeContext(
                        state: $snapshot,
                        context: $evalContext,
                        frames: $frames,
                        variables: $variables,
                    );
            }

            foreach ($rows as $index => $row) {
                if (! is_array($row)) {
                    continue;
                }

                $blockType = $row[$typeKey] ?? null;
                if (! is_string($blockType)) {
                    continue;
                }

                $block = $container->getBlock($blockType);
                if ($block === null) {
                    continue;
                }

                if (! $block->canBeSeen($context)) {
                    if (array_key_exists($dataKey, $row) && $row[$dataKey] !== []) {
                        PathResolver::set($cleaned, "{$containerPath}.{$index}.{$dataKey}", []);
                        $hiddenPaths[] = "{$containerPath}.{$index}.{$dataKey}";
                    }

                    continue;
                }

                $visibleCondition = $block->getVisibleCondition();
                $blockHidden = $isHidden;
                if ($enforceVisibility && $visibleCondition !== null) {
                    $blockVisible = $v2BlockContext !== null
                        ? $this->conditionEvaluator->evaluateV2($visibleCondition, $v2BlockContext)
                        : $this->conditionEvaluator->evaluate($visibleCondition, $snapshot, $frames, $variables);
                    $blockHidden = $isHidden || ! $blockVisible;
                }
                $rawItemData = $row[$dataKey] ?? [];
                /** @var array<string, mixed> $itemData */
                $itemData = is_array($rawItemData) ? $rawItemData : [];

                $intIndex = is_int($index) ? $index : (ctype_digit($index) ? (int) $index : 0);
                $nextPath = "{$containerPath}.{$index}.{$dataKey}";
                $nextRowScope = $hasV2Context
                    ? ['rowPath' => $nextPath, 'index' => $intIndex, 'parent' => $rowScope]
                    : null;
                $nextEvalCtx = $evaluationContext?->withScope($nextPath, $intIndex);

                $this->walkNodes(
                    nodes: $block->getSchema(),
                    snapshot: $snapshot,
                    cleaned: $cleaned,
                    hiddenPaths: $hiddenPaths,
                    originalState: $originalState,
                    context: $context,
                    isSubmit: $isSubmit,
                    ancestorCannotSee: false,
                    ancestorCannotEdit: false,
                    ancestorHidden: $blockHidden,
                    frames: [...$frames, $itemData],
                    currentPrefix: $nextPath,
                    variables: $variables,
                    enforceVisibility: $enforceVisibility,
                    skippedSteps: [],
                    evaluationContext: $nextEvalCtx,
                    rowScope: $nextRowScope,
                );
            }

            return;
        }

        if ($isRepeater && $containerPath !== null) {
            if (! $canSee || ! $canEdit) {
                return;
            }

            if ($isHidden) {
                $policy = $this->containerClearPolicy($container);
                if ($this->shouldClear($policy, $ancestorHidden, $isSubmit)) {
                    PathResolver::forget($cleaned, $containerPath);
                    $hiddenPaths[] = $containerPath;

                    return;
                }
            }

            $rows = PathResolver::get($snapshot, $containerPath);
            if (! is_array($rows)) {
                return;
            }

            $repeaterNodes = $container instanceof Repeater
                ? [...$container->getChildren(), ...$container->getPivotSchema()]
                : $container->getChildren();

            $hasV2Context = $evaluationContext !== null || EvaluationContext::hasEngineV2Context($evalContext);
            foreach ($rows as $index => $row) {
                if (! is_array($row)) {
                    continue;
                }

                $intIndex = is_int($index) ? $index : (ctype_digit($index) ? (int) $index : 0);
                $nextPath = "{$containerPath}.{$index}";
                $nextRowScope = $hasV2Context
                    ? ['rowPath' => $nextPath, 'index' => $intIndex, 'parent' => $rowScope]
                    : null;
                $nextEvalCtx = $evaluationContext?->withScope($nextPath, $intIndex);

                /** @var array<string, mixed> $row */
                $this->walkNodes(
                    nodes: $repeaterNodes,
                    snapshot: $snapshot,
                    cleaned: $cleaned,
                    hiddenPaths: $hiddenPaths,
                    originalState: $originalState,
                    context: $context,
                    isSubmit: $isSubmit,
                    ancestorCannotSee: false,
                    ancestorCannotEdit: false,
                    ancestorHidden: $isHidden,
                    frames: [...$frames, $row],
                    currentPrefix: $nextPath,
                    variables: $variables,
                    enforceVisibility: $enforceVisibility,
                    skippedSteps: [],
                    evaluationContext: $nextEvalCtx,
                    rowScope: $nextRowScope,
                );
            }

            return;
        }

        $nextPrefix = $containerPath ?? $currentPrefix;

        if ($containerPath !== null && $canSee && $canEdit && $isHidden) {
            $policy = $this->containerClearPolicy($container);
            if ($this->shouldClear($policy, $ancestorHidden, $isSubmit)) {
                PathResolver::forget($cleaned, $containerPath);
                $hiddenPaths[] = $containerPath;
            }
        }

        $this->walkNodes(
            nodes: $container->getChildren(),
            snapshot: $snapshot,
            cleaned: $cleaned,
            hiddenPaths: $hiddenPaths,
            originalState: $originalState,
            context: $context,
            isSubmit: $isSubmit,
            ancestorCannotSee: ! $canSee,
            ancestorCannotEdit: ! $canEdit,
            ancestorHidden: $isHidden,
            frames: $frames,
            currentPrefix: $nextPrefix,
            variables: $variables,
            enforceVisibility: $enforceVisibility,
            skippedSteps: $skippedSteps,
            evaluationContext: $evaluationContext,
            rowScope: $rowScope,
        );
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @param  array<string, mixed>  $cleaned
     * @param  list<string>  $hiddenPaths
     * @param  array<string, mixed>  $originalState
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $evalContext
     */
    private function walkField(
        FieldContract $field,
        array $snapshot,
        array &$cleaned,
        array &$hiddenPaths,
        array $originalState,
        array $context,
        array $evalContext,
        bool $isSubmit,
        bool $ancestorCannotSee,
        bool $ancestorCannotEdit,
        bool $ancestorHidden,
        ?string $currentPrefix,
        bool $enforceVisibility = true,
    ): void {
        $path = $this->resolveFieldPath($field, $currentPrefix);
        if ($path === '') {
            return;
        }

        if ($ancestorCannotSee || ! $this->nodeCanBeSeen($field, $context)) {
            PathResolver::forget($cleaned, $path);
            $hiddenPaths[] = $path;

            return;
        }

        if ($ancestorCannotEdit || ! $this->nodeCanBeEdited($field, $context)) {
            $this->restoreOrForget($cleaned, $originalState, $path);
            $hiddenPaths[] = $path;

            return;
        }

        if (! $enforceVisibility) {
            return;
        }

        $effectivelyHidden = $ancestorHidden || ! $field->isVisible($snapshot, $evalContext);
        if (! $effectivelyHidden) {
            return;
        }

        if ($this->shouldClear($field->getClearWhenHidden(), $ancestorHidden, $isSubmit)) {
            PathResolver::forget($cleaned, $path);
            $hiddenPaths[] = $path;
        }
    }

    private function shouldClear(ClearWhenHidden $policy, bool $ancestorHidden, bool $isSubmit): bool
    {
        return match ($policy) {
            ClearWhenHidden::OnHidden => true,
            ClearWhenHidden::OnHiddenContainer => $ancestorHidden || $isSubmit,
            ClearWhenHidden::OnSubmit => $isSubmit,
            ClearWhenHidden::Never => false,
        };
    }

    /**
     * @param  array<string, mixed>  $cleaned
     * @param  array<string, mixed>  $originalState
     */
    private function restoreOrForget(array &$cleaned, array $originalState, string $path): void
    {
        if (PathResolver::exists($originalState, $path)) {
            PathResolver::set($cleaned, $path, PathResolver::get($originalState, $path));
        } else {
            PathResolver::forget($cleaned, $path);
        }
    }

    private function resolveFieldPath(FieldContract $field, ?string $currentPrefix): string
    {
        if ($currentPrefix !== null && $currentPrefix !== '') {
            return "{$currentPrefix}.".$field->getName();
        }

        $path = $field->getPath();

        return $path !== '' ? $path : $field->getName();
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function nodeCanBeSeen(NodeContract $node, array $context): bool
    {
        if (method_exists($node, 'canBeSeen')) {
            return $node->canBeSeen($context) !== false;
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function nodeCanBeEdited(NodeContract $node, array $context): bool
    {
        if (method_exists($node, 'canBeEdited')) {
            return $node->canBeEdited($context) !== false;
        }

        return true;
    }

    private function isRepeater(ContainerContract $container): bool
    {
        if (method_exists($container, 'getComponent')) {
            $component = $container->getComponent();

            return $component === 'repeater' || $component === 'table_repeater';
        }

        return false;
    }

    private function containerClearPolicy(ContainerContract $container): ClearWhenHidden
    {
        if (method_exists($container, 'getClearWhenHidden')) {
            $policy = $container->getClearWhenHidden();
            if ($policy instanceof ClearWhenHidden) {
                return $policy;
            }
        }

        return ClearWhenHidden::OnSubmit;
    }
}
