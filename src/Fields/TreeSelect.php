<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

use Closure;
use Eidos\Forms\Contracts\ContextualNormalizesWireValue;
use Eidos\Forms\Contracts\TreeOptionProviderContract;
use Eidos\Forms\DataProviders\OptionItem;
use Eidos\Forms\DataProviders\TreeOptionItem;
use Eidos\Forms\Enums\TreeSelectable;
use Eidos\Forms\Enums\TreeStoreStrategy;
use Eidos\Forms\Exceptions\InvalidFieldConfigurationException;
use Eidos\Forms\Support\NormalizationContext;
use Illuminate\Container\Container;

class TreeSelect extends AbstractOptionField implements ContextualNormalizesWireValue
{
    public const DEFAULT_MAX_STATIC_NODES = 5000;

    protected bool $multiple = false;

    protected TreeSelectable $selectable = TreeSelectable::Any;

    protected bool $cascade = false;

    protected ?TreeStoreStrategy $storeStrategy = null;

    protected bool $lazy = false;

    protected int $expandToLevel = 0;

    protected bool $showPath = false;

    protected ?int $maxItems = null;

    /** @var list<TreeOptionItem> */
    protected array $treeOptions = [];

    public function getComponent(): string
    {
        return 'tree-select';
    }

    /**
     * @param  array<int|string, mixed>|class-string<\BackedEnum>  $options
     */
    public function options(array|string $options): static
    {
        if (is_string($options)) {
            parent::options($options);
            $this->treeOptions = array_map(
                static fn (OptionItem $item): TreeOptionItem => TreeOptionItem::fromOptionItem($item),
                $this->options,
            );
            $this->assertStaticNodeLimit();

            return $this;
        }

        $parsed = [];
        foreach ($options as $entry) {
            if ($entry instanceof TreeOptionItem) {
                $parsed[] = $entry;
            } elseif ($entry instanceof OptionItem) {
                $parsed[] = TreeOptionItem::fromOptionItem($entry);
            } elseif (is_array($entry)) {
                /** @var array<string, mixed> $entry */
                $parsed[] = TreeOptionItem::fromArray($entry);
            } else {
                throw new InvalidFieldConfigurationException("TreeSelect [{$this->name}] options must be TreeOptionItem, OptionItem, or node arrays.");
            }
        }

        $this->treeOptions = $parsed;
        $this->options = array_map(
            static fn (TreeOptionItem $item): OptionItem => $item->toOptionItem(),
            $this->treeOptions,
        );
        $this->assertStaticNodeLimit();

        return $this;
    }

    /**
     * @return list<TreeOptionItem>
     */
    public function getTreeOptions(): array
    {
        return $this->treeOptions;
    }

    public function multiple(bool $multiple = true): static
    {
        $this->multiple = $multiple;

        return $this;
    }

    public function isMultiple(): bool
    {
        return $this->multiple;
    }

    public function selectable(TreeSelectable|string $selectable): static
    {
        $this->selectable = is_string($selectable)
            ? TreeSelectable::from($selectable)
            : $selectable;

        return $this;
    }

    public function getSelectable(): TreeSelectable
    {
        return $this->selectable;
    }

    public function cascade(bool $cascade = true): static
    {
        $this->cascade = $cascade;

        return $this;
    }

    public function isCascade(): bool
    {
        return $this->cascade;
    }

    public function storeStrategy(TreeStoreStrategy|string $strategy): static
    {
        $this->storeStrategy = is_string($strategy)
            ? TreeStoreStrategy::from($strategy)
            : $strategy;

        return $this;
    }

    public function getStoreStrategy(): TreeStoreStrategy
    {
        if ($this->storeStrategy !== null) {
            return $this->storeStrategy;
        }

        return $this->cascade ? TreeStoreStrategy::Leaves : TreeStoreStrategy::All;
    }

    public function lazy(bool $lazy = true): static
    {
        $this->lazy = $lazy;

        return $this;
    }

    public function isLazy(): bool
    {
        return $this->lazy;
    }

    public function expandToLevel(int $level): static
    {
        $this->expandToLevel = max(0, $level);

        return $this;
    }

    public function getExpandToLevel(): int
    {
        return $this->expandToLevel;
    }

    public function showPath(bool $showPath = true): static
    {
        $this->showPath = $showPath;

        return $this;
    }

    public function shouldShowPath(): bool
    {
        return $this->showPath;
    }

    public function maxItems(?int $max): static
    {
        $this->maxItems = $max !== null ? max(1, $max) : null;

        return $this;
    }

    public function getMaxItems(): ?int
    {
        return $this->maxItems;
    }

    public function assertValidConfiguration(): void
    {
        if ($this->cascade && ! $this->multiple) {
            throw new InvalidFieldConfigurationException(
                "TreeSelect [{$this->name}] requires multiple() when cascade() is enabled."
            );
        }

        if ($this->lazy && $this->cascade && $this->getStoreStrategy() !== TreeStoreStrategy::Ancestors) {
            throw new InvalidFieldConfigurationException(
                "TreeSelect [{$this->name}] with lazy() and cascade() requires storeStrategy(TreeStoreStrategy::Ancestors)."
            );
        }

        if ($this->lazy && $this->optionProvider !== null) {
            if (is_string($this->optionProvider) && ! is_a($this->optionProvider, TreeOptionProviderContract::class, true)) {
                throw new InvalidFieldConfigurationException(
                    "TreeSelect [{$this->name}] lazy() provider [{$this->optionProvider}] must implement TreeOptionProviderContract."
                );
            }

            if (is_object($this->optionProvider) && ! ($this->optionProvider instanceof TreeOptionProviderContract)) {
                throw new InvalidFieldConfigurationException(
                    "TreeSelect [{$this->name}] lazy() provider must implement TreeOptionProviderContract."
                );
            }
        }

        $this->assertStaticNodeLimit();
    }

    public function normalizeWireValueWithContext(mixed $wire, NormalizationContext $context): mixed
    {
        $this->assertValidConfiguration();

        if ($wire === null || $wire === '') {
            return $this->multiple ? [] : null;
        }

        if (! $this->multiple) {
            return $wire;
        }

        if (! is_array($wire)) {
            return $wire;
        }

        /** @var list<int|string> $submitted */
        $submitted = [];
        /** @var array<string, true> $seen */
        $seen = [];
        foreach ($wire as $item) {
            if (! is_int($item) && ! is_string($item)) {
                return $wire;
            }

            $key = $this->nodeKey($item);
            if (! isset($seen[$key])) {
                $seen[$key] = true;
                $submitted[] = $item;
            }
        }

        if (! $this->cascade) {
            return $submitted;
        }

        if ($this->optionProvider !== null || $this->treeOptions === []) {
            return $submitted;
        }

        return $this->normalizeStaticCascade($submitted, $this->getStoreStrategy());
    }

    public function toWireValue(mixed $canonical, NormalizationContext $context): mixed
    {
        return $canonical;
    }

    /**
     * @param  array<string, mixed>  $state
     * @return list<mixed>
     */
    public function getRules(array $state): array
    {
        $this->assertValidConfiguration();

        $rules = AbstractField::getRules($state);

        if ($this->shouldPrependNullable($rules, $state)) {
            array_unshift($rules, 'nullable');
        }

        if ($this->multiple) {
            if (! in_array('array', $rules, true)) {
                $rules[] = 'array';
            }
            if ($this->maxItems !== null) {
                $rules[] = "max:{$this->maxItems}";
            }
        }

        if ($this->optionProvider === null && $this->treeOptions !== []) {
            $index = $this->buildNodeIndex();
            $selectableMode = $this->selectable;
            $multiple = $this->multiple;

            $rules[] = function (string $attribute, mixed $value, Closure $fail) use ($index, $selectableMode, $multiple): void {
                $values = $multiple ? (is_array($value) ? $value : []) : [$value];

                foreach ($values as $entry) {
                    if (! is_int($entry) && ! is_string($entry)) {
                        $fail($this->translate('form-builder::validation.tree.invalid', 'Select a valid option.'));

                        return;
                    }

                    $key = $this->nodeKey($entry);
                    if (! isset($index[$key])) {
                        $fail($this->translate('form-builder::validation.tree.invalid', 'Select a valid option.'));

                        return;
                    }

                    $nodeInfo = $index[$key];
                    if (! $nodeInfo['selectable'] || ($selectableMode === TreeSelectable::LeafOnly && $nodeInfo['hasChildren'])) {
                        $fail($this->translate('form-builder::validation.tree.not_selectable', 'This option cannot be selected.'));

                        return;
                    }
                }
            };
        }

        return $rules;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function toArray(array $context = []): array
    {
        $this->assertValidConfiguration();

        $schema = parent::toArray($context);
        $treeMeta = [
            'multiple' => $this->multiple,
            'selectable' => $this->selectable->value,
            'cascade' => $this->cascade,
            'storeStrategy' => $this->getStoreStrategy()->value,
            'lazy' => $this->lazy,
            'expandToLevel' => $this->expandToLevel,
            'showPath' => $this->showPath,
            'maxItems' => $this->maxItems,
        ];

        $props = isset($schema['props']) && is_array($schema['props']) ? $schema['props'] : [];
        $props['tree'] = $treeMeta;
        $schema['props'] = $props;
        $schema['tree'] = $treeMeta;

        return $schema;
    }

    protected function validatesAgainstStaticOptions(): bool
    {
        return false;
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function serializeOptions(): array
    {
        return array_map(
            static fn (TreeOptionItem $item): array => $item->toArray(),
            $this->treeOptions,
        );
    }

    /**
     * @param  list<int|string>  $submitted
     * @return list<int|string>
     */
    private function normalizeStaticCascade(array $submitted, TreeStoreStrategy $strategy): array
    {
        $index = $this->buildNodeIndex();
        /** @var array<string, true> $selectedKeys */
        $selectedKeys = [];

        foreach ($submitted as $val) {
            $key = $this->nodeKey($val);
            if (! isset($index[$key])) {
                // Keep unknown values so validation rejects them explicitly.
                return $submitted;
            }
            $selectedKeys[$key] = true;
        }

        // Expand every selected node to all of its descendants to compute full selected closure.
        /** @var array<string, true> $closure */
        $closure = [];
        foreach (array_keys($selectedKeys) as $key) {
            $this->expandNode($key, $index, $closure);
        }

        // Determine for each node whether its entire subtree is selected.
        /** @var array<string, bool> $allSelected */
        $allSelected = [];
        foreach (array_keys($index) as $key) {
            $this->isSubtreeFull($key, $index, $closure, $allSelected);
        }

        $output = [];
        if ($strategy === TreeStoreStrategy::Leaves) {
            foreach ($index as $key => $node) {
                if ($node['childKeys'] === [] && isset($closure[$key])) {
                    $output[] = $node['value'];
                }
            }

            return $output;
        }

        if ($strategy === TreeStoreStrategy::All) {
            foreach ($index as $key => $node) {
                if (isset($closure[$key]) || ($allSelected[$key] ?? false)) {
                    $output[] = $node['value'];
                }
            }

            return $output;
        }

        // Ancestors: keep only the top-most nodes whose entire subtrees are selected.
        foreach ($index as $key => $node) {
            if (! ($allSelected[$key] ?? false)) {
                continue;
            }

            $parentKey = $node['parentKey'];
            if ($parentKey !== null && ($allSelected[$parentKey] ?? false)) {
                continue;
            }

            $output[] = $node['value'];
        }

        return $output;
    }

    /**
     * @param  array<string, array{value: int|string, parentKey: ?string, childKeys: list<string>, hasChildren: bool, selectable: bool}>  $index
     * @param  array<string, true>  $closure
     */
    private function expandNode(string $key, array $index, array &$closure): void
    {
        if (isset($closure[$key])) {
            return;
        }

        $closure[$key] = true;
        foreach ($index[$key]['childKeys'] as $childKey) {
            $this->expandNode($childKey, $index, $closure);
        }
    }

    /**
     * @param  array<string, array{value: int|string, parentKey: ?string, childKeys: list<string>, hasChildren: bool, selectable: bool}>  $index
     * @param  array<string, true>  $closure
     * @param  array<string, bool>  $allSelected
     */
    private function isSubtreeFull(string $key, array $index, array $closure, array &$allSelected): bool
    {
        if (array_key_exists($key, $allSelected)) {
            return $allSelected[$key];
        }

        $node = $index[$key];
        if ($node['childKeys'] === []) {
            $allSelected[$key] = isset($closure[$key]);

            return $allSelected[$key];
        }

        $full = true;
        foreach ($node['childKeys'] as $childKey) {
            if (! $this->isSubtreeFull($childKey, $index, $closure, $allSelected)) {
                $full = false;
            }
        }

        $allSelected[$key] = $full;

        return $full;
    }

    /**
     * Build a pre-order index of static tree nodes.
     *
     * @return array<string, array{value: int|string, parentKey: ?string, childKeys: list<string>, hasChildren: bool, selectable: bool}>
     */
    private function buildNodeIndex(): array
    {
        $index = [];
        $this->walkNodes($this->treeOptions, null, $index);

        return $index;
    }

    /**
     * @param  list<TreeOptionItem>  $nodes
     * @param  array<string, array{value: int|string, parentKey: ?string, childKeys: list<string>, hasChildren: bool, selectable: bool}>  $index
     * @return list<string>
     */
    private function walkNodes(array $nodes, ?string $parentKey, array &$index): array
    {
        $keys = [];
        foreach ($nodes as $node) {
            $key = $this->nodeKey($node->value);
            $keys[] = $key;
            $children = $node->children ?? [];
            $index[$key] = [
                'value' => $node->value,
                'parentKey' => $parentKey,
                'childKeys' => [],
                'hasChildren' => $node->hasChildren || $children !== [],
                'selectable' => $node->selectable,
            ];

            if ($children !== []) {
                $childKeys = $this->walkNodes($children, $key, $index);
                $index[$key] = [
                    'value' => $node->value,
                    'parentKey' => $parentKey,
                    'childKeys' => $childKeys,
                    'hasChildren' => true,
                    'selectable' => $node->selectable,
                ];
            }
        }

        return $keys;
    }

    private function assertStaticNodeLimit(): void
    {
        $limit = $this->maxStaticNodes();
        $count = $this->countNodes($this->treeOptions);
        if ($count > $limit) {
            throw new InvalidFieldConfigurationException(
                "TreeSelect [{$this->name}] contains {$count} static nodes, exceeding max_static_nodes ({$limit}). Use remoteOptions() with lazy() instead."
            );
        }
    }

    /**
     * @param  list<TreeOptionItem>  $nodes
     */
    private function countNodes(array $nodes): int
    {
        $total = 0;
        foreach ($nodes as $node) {
            $total++;
            if ($node->children !== null) {
                $total += $this->countNodes($node->children);
            }
        }

        return $total;
    }

    private function nodeKey(int|string $value): string
    {
        return is_int($value) ? "i:{$value}" : "s:{$value}";
    }

    private function maxStaticNodes(): int
    {
        try {
            $container = Container::getInstance();
            if (! $container->bound('config')) {
                return self::DEFAULT_MAX_STATIC_NODES;
            }

            $value = $container->make('config')->get('form-builder.tree_select.max_static_nodes', self::DEFAULT_MAX_STATIC_NODES);

            return is_int($value) && $value > 0 ? $value : self::DEFAULT_MAX_STATIC_NODES;
        } catch (\Throwable) {
            return self::DEFAULT_MAX_STATIC_NODES;
        }
    }

    private function translate(string $key, string $fallback): string
    {
        try {
            if (function_exists('trans')) {
                $translated = trans($key);
                if (is_string($translated) && $translated !== '' && $translated !== $key) {
                    return $translated;
                }
            }
        } catch (\Throwable) {
            // Fall back outside Laravel translator bootstrap.
        }

        return $fallback;
    }
}
