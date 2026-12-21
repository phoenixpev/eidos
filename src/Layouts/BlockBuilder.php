<?php

declare(strict_types=1);

namespace Eidos\Forms\Layouts;

use Eidos\Forms\Contracts\BlockContract;
use Illuminate\Container\Container as IlluminateContainer;
use InvalidArgumentException;

final class BlockBuilder extends AbstractContainer
{
    public const string DEFAULT_TYPE_KEY = 'type';

    public const string DEFAULT_DATA_KEY = 'data';

    /** @var list<string> */
    private const array FORBIDDEN_KEYS = ['__proto__', 'constructor', 'prototype'];

    /** @var list<BlockContract> */
    protected array $blocks = [];

    protected string $typeKey = self::DEFAULT_TYPE_KEY;

    protected string $dataKey = self::DEFAULT_DATA_KEY;

    protected ?int $minItems = null;

    protected ?int $maxItems = null;

    protected bool $reorderable = true;

    protected bool $collapsible = false;

    protected bool $cloneable = false;

    protected ?string $addLabel = 'Add block';

    protected ?string $emptyState = null;

    protected bool $blockNumbers = false;

    private function __construct(string $name)
    {
        $this->name = $name;
    }

    public static function make(string $name): self
    {
        return new self($name);
    }

    public function getComponent(): string
    {
        return 'block_builder';
    }

    /**
     * @param  list<BlockContract|class-string<BlockContract>>  $blocks
     */
    public function blocks(array $blocks): static
    {
        $resolved = [];
        $seenTypes = [];

        foreach ($blocks as $block) {
            $instance = $this->resolveBlock($block);
            $type = $instance->getType();

            Block::assertValidType($type);

            if (isset($seenTypes[$type])) {
                throw new InvalidArgumentException("Duplicate block type [{$type}] in BlockBuilder [{$this->name}].");
            }

            $maxInstances = $instance->getMaxInstances();
            if ($maxInstances !== null && $maxInstances < 1) {
                throw new InvalidArgumentException("Block [{$type}] maxInstances must be greater than or equal to 1.");
            }

            $seenTypes[$type] = true;
            $resolved[] = $instance;
        }

        $this->blocks = $resolved;

        return $this;
    }

    /**
     * Return a shallow clone with replaced block definitions (for immutable SchemaPatcher cloning).
     *
     * @param  list<BlockContract>  $blocks
     */
    public function withBlocks(array $blocks): static
    {
        $clone = clone $this;

        return $clone->blocks($blocks);
    }

    public function typeKey(string $key): static
    {
        self::assertValidEnvelopeKey($key, 'typeKey');

        if ($key === $this->dataKey) {
            throw new InvalidArgumentException("BlockBuilder [{$this->name}] typeKey and dataKey must be distinct.");
        }

        $this->typeKey = $key;

        return $this;
    }

    public function dataKey(string $key): static
    {
        self::assertValidEnvelopeKey($key, 'dataKey');

        if ($key === $this->typeKey) {
            throw new InvalidArgumentException("BlockBuilder [{$this->name}] typeKey and dataKey must be distinct.");
        }

        $this->dataKey = $key;

        return $this;
    }

    public function minItems(?int $minItems): static
    {
        if ($minItems !== null && $minItems < 0) {
            throw new InvalidArgumentException('BlockBuilder minItems must be greater than or equal to 0.');
        }

        if ($minItems !== null && $this->maxItems !== null && $minItems > $this->maxItems) {
            throw new InvalidArgumentException('BlockBuilder minItems cannot exceed maxItems.');
        }

        $this->minItems = $minItems;

        return $this;
    }

    public function maxItems(?int $maxItems): static
    {
        if ($maxItems !== null && $maxItems < 0) {
            throw new InvalidArgumentException('BlockBuilder maxItems must be greater than or equal to 0.');
        }

        if ($maxItems !== null && $this->minItems !== null && $this->minItems > $maxItems) {
            throw new InvalidArgumentException('BlockBuilder maxItems cannot be less than minItems.');
        }

        $this->maxItems = $maxItems;

        return $this;
    }

    public function reorderable(bool $reorderable = true): static
    {
        $this->reorderable = $reorderable;

        return $this;
    }

    public function collapsible(bool $collapsible = true): static
    {
        $this->collapsible = $collapsible;

        return $this;
    }

    public function cloneable(bool $cloneable = true): static
    {
        $this->cloneable = $cloneable;

        return $this;
    }

    public function addLabel(?string $label): static
    {
        $this->addLabel = $label;

        return $this;
    }

    public function emptyState(?string $emptyState): static
    {
        $this->emptyState = $emptyState;

        return $this;
    }

    public function blockNumbers(bool $show = true): static
    {
        $this->blockNumbers = $show;

        return $this;
    }

    /**
     * @return list<BlockContract>
     */
    public function getBlocks(): array
    {
        return $this->blocks;
    }

    public function getBlock(string $type): ?BlockContract
    {
        foreach ($this->blocks as $block) {
            if ($block->getType() === $type) {
                return $block;
            }
        }

        return null;
    }

    public function getTypeKey(): string
    {
        return $this->typeKey;
    }

    public function getDataKey(): string
    {
        return $this->dataKey;
    }

    public function getMinItems(): ?int
    {
        return $this->minItems;
    }

    public function getMaxItems(): ?int
    {
        return $this->maxItems;
    }

    public function isReorderable(): bool
    {
        return $this->reorderable;
    }

    public function isCollapsible(): bool
    {
        return $this->collapsible;
    }

    public function isCloneable(): bool
    {
        return $this->cloneable;
    }

    public function getAddLabel(): ?string
    {
        return $this->addLabel;
    }

    public function getEmptyState(): ?string
    {
        return $this->emptyState;
    }

    public function showsBlockNumbers(): bool
    {
        return $this->blockNumbers;
    }

    /**
     * @param  array<string, mixed>  $state
     * @return list<mixed>
     */
    public function getRules(array $state): array
    {
        $rules = parent::getRules($state);
        $auto = [];

        if ($this->minItems !== null || $this->maxItems !== null) {
            if (
                $this->minItems !== null
                && $this->minItems > 0
                && ! in_array('required', $rules, true)
                && ! in_array('nullable', $rules, true)
                && ! in_array('sometimes', $rules, true)
                && ! in_array('present', $rules, true)
            ) {
                $auto[] = 'required';
            }

            if (! in_array('array', $rules, true)) {
                $auto[] = 'array';
            }

            if ($this->minItems !== null && ! $this->hasStringRulePrefix($rules, 'min:')) {
                $auto[] = "min:{$this->minItems}";
            }

            if ($this->maxItems !== null && ! $this->hasStringRulePrefix($rules, 'max:')) {
                $auto[] = "max:{$this->maxItems}";
            }
        }

        return [...$auto, ...$rules];
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  list<array<string, mixed>>|null  $serializedChildren
     * @return array<string, mixed>
     */
    public function toArray(array $context = [], ?array $serializedChildren = null): array
    {
        $serialized = parent::toArray($context, $serializedChildren ?? []);
        $serialized['props'] = $this->buildProps($context);

        return $serialized;
    }

    /**
     * @return array<string, mixed>
     */
    protected function containerProps(): array
    {
        return $this->buildProps([]);
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function buildProps(array $context): array
    {
        return [
            'typeKey' => $this->typeKey,
            'dataKey' => $this->dataKey,
            'minItems' => $this->minItems,
            'maxItems' => $this->maxItems,
            'reorderable' => $this->reorderable,
            'collapsible' => $this->collapsible,
            'cloneable' => $this->cloneable,
            'addLabel' => $this->addLabel,
            'emptyState' => $this->emptyState,
            'blockNumbers' => $this->blockNumbers,
            'blocks' => $this->serializeBlocks($context),
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     * @return list<array{
     *     type: string,
     *     label: string,
     *     description: string|null,
     *     icon: string|null,
     *     maxInstances: int|null,
     *     conditions: array{visible: array<string, mixed>|null},
     *     children: list<array<string, mixed>>,
     * }>
     */
    private function serializeBlocks(array $context): array
    {
        $serialized = [];

        foreach ($this->blocks as $block) {
            if (! $block->canBeSeen($context)) {
                continue;
            }

            $children = [];
            foreach ($block->getSchema() as $node) {
                if (method_exists($node, 'canBeSeen') && $node->canBeSeen($context) === false) {
                    continue;
                }

                $children[] = $node->toArray($context);
            }

            $serialized[] = [
                'type' => $block->getType(),
                'label' => $block->getLabel(),
                'description' => $block->getDescription(),
                'icon' => $block->getIcon(),
                'maxInstances' => $block->getMaxInstances(),
                'conditions' => [
                    'visible' => $block->getVisibleCondition()?->toArray(),
                ],
                'children' => $children,
            ];
        }

        return $serialized;
    }

    private function resolveBlock(BlockContract|string $block): BlockContract
    {
        if ($block instanceof BlockContract) {
            return $block;
        }

        if (! class_exists($block) || ! is_a($block, BlockContract::class, true)) {
            throw new InvalidArgumentException("Block class [{$block}] must implement BlockContract.");
        }

        $instance = IlluminateContainer::getInstance()->make($block);
        if (! $instance instanceof BlockContract) {
            throw new InvalidArgumentException("Block class [{$block}] did not resolve to a BlockContract instance.");
        }

        return $instance;
    }

    private static function assertValidEnvelopeKey(string $key, string $label): void
    {
        if (
            in_array($key, self::FORBIDDEN_KEYS, true)
            || preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}\z/', $key) !== 1
        ) {
            throw new InvalidArgumentException("Invalid BlockBuilder {$label} [{$key}].");
        }
    }

    /**
     * @param  list<mixed>  $rules
     */
    private function hasStringRulePrefix(array $rules, string $prefix): bool
    {
        foreach ($rules as $rule) {
            if (is_string($rule) && str_starts_with($rule, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
