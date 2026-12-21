<?php

declare(strict_types=1);

namespace Eidos\Forms\Layouts;

use Closure;
use Eidos\Forms\Conditions\Condition;
use Eidos\Forms\Contracts\BlockContract;
use Eidos\Forms\Contracts\NodeContract;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class Block implements BlockContract
{
    /** @var list<string> */
    private const array FORBIDDEN_TYPES = ['__proto__', 'constructor', 'prototype'];

    private string $type;

    private string $label;

    private ?string $description = null;

    private ?string $icon = null;

    private ?int $maxInstances = null;

    private ?Condition $visibleCondition = null;

    private ?Condition $hiddenCondition = null;

    private bool|Closure $canSee = true;

    /** @var string|list<string>|null */
    private string|array|null $featureFlag = null;

    private bool $featureFlagNegated = false;

    /** @var list<NodeContract> */
    private array $nodes = [];

    private function __construct(string $type, ?string $label = null)
    {
        self::assertValidType($type);

        $this->type = $type;
        $this->label = $label !== null && $label !== '' ? $label : Str::headline($type);
    }

    public static function make(string $type, ?string $label = null): self
    {
        return new self($type, $label);
    }

    public static function assertValidType(string $type): void
    {
        if (
            in_array($type, self::FORBIDDEN_TYPES, true)
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}\z/', $type) !== 1
        ) {
            throw new InvalidArgumentException("Invalid block type [{$type}].");
        }
    }

    public function label(string $label): static
    {
        $this->label = $label;

        return $this;
    }

    public function description(?string $description): static
    {
        $this->description = $description;

        return $this;
    }

    public function icon(?string $icon): static
    {
        $this->icon = $icon;

        return $this;
    }

    public function maxInstances(?int $max): static
    {
        if ($max !== null && $max < 1) {
            throw new InvalidArgumentException('Block maxInstances must be greater than or equal to 1.');
        }

        $this->maxInstances = $max;

        return $this;
    }

    /**
     * @param  Condition|array<string, mixed>|null  $condition
     */
    public function visibleWhen(Condition|array|null $condition): static
    {
        $this->visibleCondition = is_array($condition) ? Condition::fromArray($condition) : $condition;

        return $this;
    }

    /**
     * @param  Condition|array<string, mixed>|null  $condition
     */
    public function hiddenWhen(Condition|array|null $condition): static
    {
        $this->hiddenCondition = is_array($condition) ? Condition::fromArray($condition) : $condition;

        return $this;
    }

    public function canSee(bool|Closure $condition): static
    {
        $this->canSee = $condition;

        return $this;
    }

    /**
     * @param  string|array<array-key, string>  $feature
     */
    public function whenFeature(string|array $feature): static
    {
        $this->featureFlag = is_array($feature) ? array_values($feature) : $feature;
        $this->featureFlagNegated = false;

        return $this;
    }

    /**
     * @param  string|array<array-key, string>  $feature
     */
    public function unlessFeature(string|array $feature): static
    {
        $this->featureFlag = is_array($feature) ? array_values($feature) : $feature;
        $this->featureFlagNegated = true;

        return $this;
    }

    /**
     * @return string|list<string>|null
     */
    public function getFeatureFlag(): string|array|null
    {
        return $this->featureFlag;
    }

    public function isFeatureFlagNegated(): bool
    {
        return $this->featureFlagNegated;
    }

    /**
     * @param  list<NodeContract>  $nodes
     */
    public function schema(array $nodes): static
    {
        $this->nodes = $nodes;

        return $this;
    }

    /**
     * Return a shallow clone with replaced schema nodes (for immutable SchemaPatcher cloning).
     *
     * @param  list<NodeContract>  $nodes
     */
    public function withSchema(array $nodes): static
    {
        $clone = clone $this;
        $clone->nodes = $nodes;

        return $clone;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function getIcon(): ?string
    {
        return $this->icon;
    }

    public function getMaxInstances(): ?int
    {
        return $this->maxInstances;
    }

    public function getVisibleCondition(): ?Condition
    {
        $parts = [];

        if ($this->visibleCondition !== null) {
            $parts[] = $this->visibleCondition;
        }

        if ($this->hiddenCondition !== null) {
            $parts[] = Condition::not($this->hiddenCondition);
        }

        if ($parts === []) {
            return null;
        }

        if (count($parts) === 1) {
            return $parts[0];
        }

        return Condition::all($parts);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function canBeSeen(array $context = []): bool
    {
        if (is_bool($this->canSee)) {
            return $this->canSee;
        }

        return (bool) ($this->canSee)($context);
    }

    /**
     * @return list<NodeContract>
     */
    public function getSchema(): array
    {
        return $this->nodes;
    }
}
