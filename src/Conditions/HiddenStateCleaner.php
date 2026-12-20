<?php

declare(strict_types=1);

namespace Eidos\Forms\Conditions;

use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Enums\ClearWhenHidden;
use Eidos\Forms\Layouts\Repeater;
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

    /**
     * Clean submitted/live state against authorization, visibility, and clearWhenHidden rules.
     *
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $originalState  Bound model values preserved when `canEdit(false)`.
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function clean(
        array $nodes,
        array $state,
        array $originalState = [],
        array $context = [],
        bool $isSubmit = true,
    ): array {
        $cleaned = $state;
        $hiddenPaths = [];

        $this->walkNodes(
            nodes: $nodes,
            snapshot: $state,
            cleaned: $cleaned,
            hiddenPaths: $hiddenPaths,
            originalState: $originalState,
            context: $context,
            isSubmit: $isSubmit,
            ancestorCannotSee: false,
            ancestorCannotEdit: false,
            ancestorHidden: false,
            frames: [],
            currentPrefix: null,
        );

        return $cleaned;
    }

    /**
     * Return concrete field/container paths excluded from validation under current state.
     *
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $context
     * @return list<string>
     */
    public function hiddenPaths(
        array $nodes,
        array $state,
        array $context = [],
        bool $isSubmit = true,
    ): array {
        $cleaned = $state;
        $hiddenPaths = [];

        $this->walkNodes(
            nodes: $nodes,
            snapshot: $state,
            cleaned: $cleaned,
            hiddenPaths: $hiddenPaths,
            originalState: [],
            context: $context,
            isSubmit: $isSubmit,
            ancestorCannotSee: false,
            ancestorCannotEdit: false,
            ancestorHidden: false,
            frames: [],
            currentPrefix: null,
        );

        return array_values(array_unique($hiddenPaths));
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $snapshot  Immutable original state for condition evaluation.
     * @param  array<string, mixed>  $cleaned
     * @param  list<string>  $hiddenPaths
     * @param  array<string, mixed>  $originalState
     * @param  array<string, mixed>  $context
     * @param  list<array<string, mixed>>  $frames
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
    ): void {
        $evalContext = $frames === []
            ? $context
            : [...$context, self::CONTEXT_FRAMES_KEY => $frames];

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
                );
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
    ): void {
        $canSee = ! $ancestorCannotSee && $this->nodeCanBeSeen($container, $context);
        $canEdit = ! $ancestorCannotEdit && $this->nodeCanBeEdited($container, $context);
        $isHidden = $ancestorHidden || ! $container->isVisible($snapshot, $evalContext);
        $isRepeater = $this->isRepeater($container);

        $ownSegment = $isRepeater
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

            foreach ($rows as $index => $row) {
                if (! is_array($row)) {
                    continue;
                }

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
                    currentPrefix: "{$containerPath}.{$index}",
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
