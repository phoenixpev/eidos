<?php

declare(strict_types=1);

namespace Eidos\Forms\Support;

use Closure;
use Countable;
use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Layouts\AbstractContainer;
use Eidos\Forms\Layouts\Block;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Repeater;
use InvalidArgumentException;
use OverflowException;

final class SchemaPatcher implements Countable
{
    public const int MAX_OPERATIONS = 256;

    /** @var list<string> */
    private const array FORBIDDEN_SEGMENTS = ['__proto__', 'constructor', 'prototype'];

    /** @var list<NodeContract> */
    private array $baseNodes;

    private bool $ignoreMissing = false;

    /**
     * @var list<
     *     array{type: 'insert_before'|'insert_after', target: string, nodes: list<NodeContract>}
     *     | array{type: 'append'|'prepend', into: string|null, nodes: list<NodeContract>}
     *     | array{type: 'modify', target: string, callback: Closure(NodeContract): mixed}
     *     | array{type: 'replace', target: string, replacement: NodeContract}
     *     | array{type: 'remove', target: string}
     *     | array{type: 'move', target: string, before: string|null, after: string|null, into: string|null}
     * >
     */
    private array $operations = [];

    /**
     * @param  list<NodeContract>  $nodes
     */
    private function __construct(array $nodes = [])
    {
        $this->baseNodes = $nodes;
    }

    /**
     * @param  list<NodeContract>  $nodes
     */
    public static function make(array $nodes = []): self
    {
        return new self($nodes);
    }

    /**
     * @param  NodeContract|list<NodeContract>  $nodes
     */
    public function insertAfter(string $target, NodeContract|array $nodes): static
    {
        return $this->queue([
            'type' => 'insert_after',
            'target' => $this->validateTarget($target),
            'nodes' => $this->normalizeNodes($nodes),
        ]);
    }

    /**
     * @param  NodeContract|list<NodeContract>  $nodes
     */
    public function insertBefore(string $target, NodeContract|array $nodes): static
    {
        return $this->queue([
            'type' => 'insert_before',
            'target' => $this->validateTarget($target),
            'nodes' => $this->normalizeNodes($nodes),
        ]);
    }

    /**
     * @param  NodeContract|list<NodeContract>  $nodes
     */
    public function append(NodeContract|array $nodes, ?string $into = null): static
    {
        return $this->queue([
            'type' => 'append',
            'into' => $into !== null ? $this->validateTarget($into, 'container target') : null,
            'nodes' => $this->normalizeNodes($nodes),
        ]);
    }

    /**
     * @param  NodeContract|list<NodeContract>  $nodes
     */
    public function prepend(NodeContract|array $nodes, ?string $into = null): static
    {
        return $this->queue([
            'type' => 'prepend',
            'into' => $into !== null ? $this->validateTarget($into, 'container target') : null,
            'nodes' => $this->normalizeNodes($nodes),
        ]);
    }

    /**
     * @param  Closure(NodeContract): (NodeContract|void)  $callback
     */
    public function modifyField(string $target, Closure $callback): static
    {
        return $this->modifyNode($target, $callback);
    }

    /**
     * @param  Closure(NodeContract): (NodeContract|void)  $callback
     */
    public function modifyNode(string $target, Closure $callback): static
    {
        return $this->queue([
            'type' => 'modify',
            'target' => $this->validateTarget($target),
            'callback' => $callback,
        ]);
    }

    public function replaceNode(string $target, NodeContract $replacement): static
    {
        return $this->queue([
            'type' => 'replace',
            'target' => $this->validateTarget($target),
            'replacement' => $replacement,
        ]);
    }

    public function removeField(string $target): static
    {
        return $this->removeNode($target);
    }

    public function removeNode(string $target): static
    {
        return $this->queue([
            'type' => 'remove',
            'target' => $this->validateTarget($target),
        ]);
    }

    public function moveField(
        string $target,
        ?string $before = null,
        ?string $after = null,
        ?string $into = null,
    ): static {
        $destinations = ($before !== null ? 1 : 0) + ($after !== null ? 1 : 0) + ($into !== null ? 1 : 0);
        if ($destinations !== 1) {
            throw new InvalidArgumentException('SchemaPatcher moveField() requires exactly one of [before], [after], or [into].');
        }

        return $this->queue([
            'type' => 'move',
            'target' => $this->validateTarget($target),
            'before' => $before !== null ? $this->validateTarget($before, 'before target') : null,
            'after' => $after !== null ? $this->validateTarget($after, 'after target') : null,
            'into' => $into !== null ? $this->validateTarget($into, 'container target') : null,
        ]);
    }

    public function ignoreMissing(bool $ignore = true): static
    {
        $this->ignoreMissing = $ignore;

        return $this;
    }

    /**
     * Apply all queued operations to a deep clone of $nodes and return a brand-new immutable node list.
     *
     * @param  list<NodeContract>|null  $nodes
     * @return list<NodeContract>
     */
    public function apply(?array $nodes = null): array
    {
        $tree = $this->cloneNodes($nodes ?? $this->baseNodes);

        foreach ($this->operations as $operation) {
            $tree = match ($operation['type']) {
                'insert_before', 'insert_after' => $this->applyInsertRelative(
                    $tree,
                    $operation['target'],
                    $this->cloneNodes($operation['nodes']),
                    after: $operation['type'] === 'insert_after',
                ),
                'append', 'prepend' => $this->applyInsertInto(
                    $tree,
                    $operation['into'],
                    $this->cloneNodes($operation['nodes']),
                    prepend: $operation['type'] === 'prepend',
                ),
                'modify' => $this->applyModify($tree, $operation['target'], $operation['callback']),
                'replace' => $this->applyReplace($tree, $operation['target'], $this->cloneNode($operation['replacement'])),
                'remove' => $this->applyRemove($tree, $operation['target']),
                'move' => $this->applyMove(
                    $tree,
                    $operation['target'],
                    $operation['before'],
                    $operation['after'],
                    $operation['into'],
                ),
            };
        }

        return $tree;
    }

    public function count(): int
    {
        return count($this->operations);
    }

    /**
     * @param  array{type: 'insert_before'|'insert_after', target: string, nodes: list<NodeContract>}
     *         | array{type: 'append'|'prepend', into: string|null, nodes: list<NodeContract>}
     *         | array{type: 'modify', target: string, callback: Closure(NodeContract): mixed}
     *         | array{type: 'replace', target: string, replacement: NodeContract}
     *         | array{type: 'remove', target: string}
     *         | array{type: 'move', target: string, before: string|null, after: string|null, into: string|null}  $operation
     */
    private function queue(array $operation): static
    {
        if (count($this->operations) >= self::MAX_OPERATIONS) {
            throw new OverflowException('SchemaPatcher cannot exceed '.self::MAX_OPERATIONS.' queued operations.');
        }

        $this->operations[] = $operation;

        return $this;
    }

    /**
     * @param  list<NodeContract>  $tree
     * @param  list<NodeContract>  $insertNodes
     * @return list<NodeContract>
     */
    private function applyInsertRelative(array $tree, string $target, array $insertNodes, bool $after): array
    {
        $path = $this->findIndexPath($tree, $target);
        if ($path === null) {
            $this->handleMissing($target);

            return $tree;
        }

        $index = array_pop($path);
        $offset = $after ? $index + 1 : $index;

        return $this->replaceListAtParent(
            $tree,
            $path,
            static function (array $list) use ($offset, $insertNodes): array {
                array_splice($list, $offset, 0, $insertNodes);

                return $list;
            },
        );
    }

    /**
     * @param  list<NodeContract>  $tree
     * @param  list<NodeContract>  $insertNodes
     * @return list<NodeContract>
     */
    private function applyInsertInto(array $tree, ?string $into, array $insertNodes, bool $prepend): array
    {
        if ($into === null) {
            return $prepend ? [...$insertNodes, ...$tree] : [...$tree, ...$insertNodes];
        }

        $containerPath = $this->findIndexPath($tree, $into);
        if ($containerPath === null) {
            $this->handleMissing($into);

            return $tree;
        }

        $container = $this->getNodeAtPath($tree, $containerPath);
        if (! $container instanceof AbstractContainer || $container instanceof BlockBuilder) {
            throw new InvalidArgumentException("SchemaPatcher target [{$into}] is not a mutable container node.");
        }

        return $this->replaceListAtParent(
            $tree,
            $containerPath,
            static fn (array $list): array => $prepend ? [...$insertNodes, ...$list] : [...$list, ...$insertNodes],
        );
    }

    /**
     * @param  list<NodeContract>  $tree
     * @param  Closure(NodeContract): mixed  $callback
     * @return list<NodeContract>
     */
    private function applyModify(array $tree, string $target, Closure $callback): array
    {
        $path = $this->findIndexPath($tree, $target);
        if ($path === null) {
            $this->handleMissing($target);

            return $tree;
        }

        $index = array_pop($path);

        return $this->replaceListAtParent(
            $tree,
            $path,
            static function (array $list) use ($index, $callback): array {
                $current = $list[$index];
                $result = $callback($current);

                if ($result instanceof NodeContract) {
                    $list[$index] = $result;
                }

                return array_values($list);
            },
        );
    }

    /**
     * @param  list<NodeContract>  $tree
     * @return list<NodeContract>
     */
    private function applyReplace(array $tree, string $target, NodeContract $replacement): array
    {
        $path = $this->findIndexPath($tree, $target);
        if ($path === null) {
            $this->handleMissing($target);

            return $tree;
        }

        $index = array_pop($path);

        return $this->replaceListAtParent(
            $tree,
            $path,
            static function (array $list) use ($index, $replacement): array {
                $list[$index] = $replacement;

                return array_values($list);
            },
        );
    }

    /**
     * @param  list<NodeContract>  $tree
     * @return list<NodeContract>
     */
    private function applyRemove(array $tree, string $target): array
    {
        $path = $this->findIndexPath($tree, $target);
        if ($path === null) {
            $this->handleMissing($target);

            return $tree;
        }

        return $this->removeAtIndexPath($tree, $path);
    }

    /**
     * @param  list<NodeContract>  $tree
     * @return list<NodeContract>
     */
    private function applyMove(
        array $tree,
        string $target,
        ?string $before,
        ?string $after,
        ?string $into,
    ): array {
        $sourcePath = $this->findIndexPath($tree, $target);
        if ($sourcePath === null) {
            $this->handleMissing($target);

            return $tree;
        }

        $destTarget = $before ?? $after ?? $into;
        if ($destTarget === null) {
            throw new InvalidArgumentException('SchemaPatcher moveField() requires exactly one of [before], [after], or [into].');
        }

        $destPath = $this->findIndexPath($tree, $destTarget);
        if ($destPath === null) {
            $this->handleMissing($destTarget);

            return $tree;
        }

        if ($into !== null) {
            if ($this->isSameOrDescendantPath($sourcePath, $destPath)) {
                throw new InvalidArgumentException("SchemaPatcher cannot move container [{$target}] into itself or its descendant [{$into}].");
            }

            $destNode = $this->getNodeAtPath($tree, $destPath);
            if (! $destNode instanceof AbstractContainer || $destNode instanceof BlockBuilder) {
                throw new InvalidArgumentException("SchemaPatcher destination [{$into}] is not a mutable container node.");
            }
        } else {
            if ($sourcePath === $destPath) {
                return $tree;
            }

            if ($this->isStrictDescendantPath($sourcePath, $destPath)) {
                throw new InvalidArgumentException("SchemaPatcher cannot move container [{$target}] relative to its own descendant [{$destTarget}].");
            }
        }

        $movedNode = $this->getNodeAtPath($tree, $sourcePath);
        $withoutSource = $this->removeAtIndexPath($tree, $sourcePath);
        $adjustedDestPath = $this->adjustIndexPathAfterRemoval($destPath, $sourcePath);

        if ($into !== null) {
            return $this->replaceListAtParent(
                $withoutSource,
                $adjustedDestPath,
                static fn (array $list): array => [...$list, $movedNode],
            );
        }

        $destIndex = array_pop($adjustedDestPath);
        $offset = $after !== null ? $destIndex + 1 : $destIndex;

        return $this->replaceListAtParent(
            $withoutSource,
            $adjustedDestPath,
            static function (array $list) use ($offset, $movedNode): array {
                array_splice($list, $offset, 0, [$movedNode]);

                return $list;
            },
        );
    }

    /**
     * @param  list<NodeContract>  $tree
     * @param  non-empty-list<int>  $path
     * @return list<NodeContract>
     */
    private function removeAtIndexPath(array $tree, array $path): array
    {
        $index = array_pop($path);

        return $this->replaceListAtParent(
            $tree,
            $path,
            static function (array $list) use ($index): array {
                array_splice($list, $index, 1);

                return $list;
            },
        );
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  list<int>  $parentPath
     * @param  Closure(list<NodeContract>): list<NodeContract>  $transform
     * @return list<NodeContract>
     */
    private function replaceListAtParent(array $nodes, array $parentPath, Closure $transform): array
    {
        if ($parentPath === []) {
            return $transform($nodes);
        }

        $index = array_shift($parentPath);
        $container = $nodes[$index];

        if (! $container instanceof AbstractContainer) {
            throw new InvalidArgumentException("SchemaPatcher container [{$container->getName()}] is not a mutable container node.");
        }

        $updatedChildren = $this->replaceListAtParent($container->getChildren(), $parentPath, $transform);
        $nodes[$index] = $container->withChildren($updatedChildren);

        return array_values($nodes);
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @return non-empty-list<int>|null
     */
    private function findIndexPath(array $nodes, string $target, string $ancestorPrefix = ''): ?array
    {
        $hasDot = str_contains($target, '.');

        foreach ($nodes as $index => $node) {
            $effectivePath = $this->nodeEffectivePath($node, $ancestorPrefix);
            $matches = $hasDot
                ? $effectivePath === $target
                : ($effectivePath === $target || $node->getName() === $target);

            if ($matches) {
                return [$index];
            }

            if ($node instanceof ContainerContract) {
                $nested = $this->findIndexPath(
                    $node->getChildren(),
                    $target,
                    $this->childPrefix($node, $ancestorPrefix),
                );

                if ($nested !== null) {
                    return [$index, ...$nested];
                }
            }
        }

        return null;
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  non-empty-list<int>  $indexPath
     */
    private function getNodeAtPath(array $nodes, array $indexPath): NodeContract
    {
        $currentList = $nodes;
        $lastOffset = count($indexPath) - 1;

        foreach ($indexPath as $offset => $index) {
            $node = $currentList[$index];

            if ($offset === $lastOffset) {
                return $node;
            }

            if (! $node instanceof ContainerContract) {
                throw new InvalidArgumentException("SchemaPatcher node [{$node->getName()}] is not a container.");
            }

            $currentList = $node->getChildren();
        }

        throw new InvalidArgumentException('SchemaPatcher index path cannot be empty.');
    }

    /**
     * @param  non-empty-list<int>  $ancestor
     * @param  non-empty-list<int>  $candidate
     */
    private function isSameOrDescendantPath(array $ancestor, array $candidate): bool
    {
        if (count($candidate) < count($ancestor)) {
            return false;
        }

        foreach ($ancestor as $offset => $index) {
            if ($candidate[$offset] !== $index) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  non-empty-list<int>  $ancestor
     * @param  non-empty-list<int>  $candidate
     */
    private function isStrictDescendantPath(array $ancestor, array $candidate): bool
    {
        return count($candidate) > count($ancestor) && $this->isSameOrDescendantPath($ancestor, $candidate);
    }

    /**
     * Adjust a destination index path after removing a non-ancestor source node from the tree.
     *
     * @param  non-empty-list<int>  $destPath
     * @param  non-empty-list<int>  $sourcePath
     * @return non-empty-list<int>
     */
    private function adjustIndexPathAfterRemoval(array $destPath, array $sourcePath): array
    {
        $sourceParentLength = count($sourcePath) - 1;
        $sourceIndex = $sourcePath[$sourceParentLength];

        if (count($destPath) <= $sourceParentLength) {
            return $destPath;
        }

        for ($offset = 0; $offset < $sourceParentLength; $offset++) {
            if ($destPath[$offset] !== $sourcePath[$offset]) {
                return $destPath;
            }
        }

        if ($destPath[$sourceParentLength] > $sourceIndex) {
            $destPath[$sourceParentLength]--;
        }

        return $destPath;
    }

    private function nodeEffectivePath(NodeContract $node, string $ancestorPrefix): string
    {
        $name = $node->getName();
        if ($name === '' && $node instanceof ContainerContract) {
            $prefix = $node->getPrefix();
            if ($prefix !== null && $prefix !== '') {
                return $ancestorPrefix === '' ? $prefix : "{$ancestorPrefix}.{$prefix}";
            }
        }

        if ($ancestorPrefix === '') {
            return $name;
        }

        return $name === '' ? $ancestorPrefix : "{$ancestorPrefix}.{$name}";
    }

    private function childPrefix(ContainerContract $container, string $ancestorPrefix): string
    {
        $prefix = $container->getPrefix();
        if ($prefix === null || $prefix === '') {
            return $ancestorPrefix;
        }

        return $ancestorPrefix === '' ? $prefix : "{$ancestorPrefix}.{$prefix}";
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @return list<NodeContract>
     */
    private function cloneNodes(array $nodes): array
    {
        $cloned = [];
        foreach ($nodes as $node) {
            $cloned[] = $this->cloneNode($node);
        }

        return $cloned;
    }

    private function cloneNode(NodeContract $node): NodeContract
    {
        if ($node instanceof AbstractContainer) {
            $cloned = $node->withChildren($this->cloneNodes($node->getChildren()));

            if ($cloned instanceof Repeater && $cloned->getPivotSchema() !== []) {
                $cloned->pivotSchema($this->cloneNodes($cloned->getPivotSchema()));
            }

            if ($cloned instanceof BlockBuilder && $cloned->getBlocks() !== []) {
                $clonedBlocks = [];
                foreach ($cloned->getBlocks() as $block) {
                    $clonedBlocks[] = $block instanceof Block
                        ? $block->withSchema($this->cloneNodes($block->getSchema()))
                        : clone $block;
                }

                return $cloned->withBlocks($clonedBlocks);
            }

            return $cloned;
        }

        return clone $node;
    }

    /**
     * @param  NodeContract|list<NodeContract>  $nodes
     * @return list<NodeContract>
     */
    private function normalizeNodes(NodeContract|array $nodes): array
    {
        if ($nodes instanceof NodeContract) {
            return [$nodes];
        }

        return $nodes;
    }

    private function validateTarget(string $target, string $label = 'target'): string
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $target) === 1) {
            throw new InvalidArgumentException("SchemaPatcher {$label} [{$target}] contains control characters.");
        }

        $trimmed = trim($target);
        if ($trimmed === '') {
            throw new InvalidArgumentException("SchemaPatcher {$label} must be a non-empty string.");
        }

        foreach (explode('.', $trimmed) as $segment) {
            if ($segment === '' || in_array($segment, self::FORBIDDEN_SEGMENTS, true)) {
                throw new InvalidArgumentException("SchemaPatcher {$label} [{$target}] contains an invalid or forbidden segment [{$segment}].");
            }
        }

        return $trimmed;
    }

    private function handleMissing(string $target): void
    {
        if (! $this->ignoreMissing) {
            throw new InvalidArgumentException("SchemaPatcher target [{$target}] was not found.");
        }
    }
}
