<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields\Options;

use BackedEnum;
use Eidos\Forms\Contracts\HasColor;
use Eidos\Forms\Contracts\HasDescription;
use Eidos\Forms\Contracts\HasIcon;
use Eidos\Forms\Contracts\HasLabel;
use Eidos\Forms\DataProviders\OptionItem;
use Illuminate\Support\Str;
use JsonSerializable;

final class Option implements JsonSerializable
{
    private ?string $description = null;

    private ?string $group = null;

    private ?string $icon = null;

    private ?string $color = null;

    /** @var array<string, mixed> */
    private array $meta = [];

    private bool $disabled = false;

    private bool $exclusive = false;

    private ?int $capacity = null;

    private bool $hasExplicitCapacity = false;

    private bool $correct = false;

    private bool $pinned = false;

    /** @var list<string> */
    private array $tags = [];

    private function __construct(
        private readonly string|int $value,
        private readonly string $label,
    ) {}

    public static function make(string|int|BackedEnum $value, ?string $label = null): self
    {
        if ($value instanceof BackedEnum) {
            $resolvedLabel = $label ?? (
                $value instanceof HasLabel
                    ? $value->getLabel()
                    : (method_exists($value, 'label')
                        ? (string) $value->label()
                        : Str::headline($value->name))
            );

            $option = new self($value->value, $resolvedLabel);

            if ($value instanceof HasDescription) {
                $option->description = $value->getDescription();
            }
            if ($value instanceof HasIcon) {
                $option->icon = $value->getIcon();
            }
            if ($value instanceof HasColor) {
                $option->color = $value->getColor();
            }

            return $option;
        }

        return new self($value, $label ?? (string) $value);
    }

    public function description(string $text): self
    {
        $this->description = $text;

        return $this;
    }

    public function group(string $group): self
    {
        $this->group = $group;

        return $this;
    }

    public function icon(string|BackedEnum $icon): self
    {
        $this->icon = $icon instanceof BackedEnum ? (string) $icon->value : $icon;

        return $this;
    }

    public function color(string $color): self
    {
        $this->color = $color;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    public function meta(array $meta): self
    {
        $this->meta = $meta;

        return $this;
    }

    public function disabled(bool $disabled = true): self
    {
        $this->disabled = $disabled;

        return $this;
    }

    public function exclusive(bool $exclusive = true): self
    {
        $this->exclusive = $exclusive;

        return $this;
    }

    public function capacity(?int $capacity): self
    {
        if ($capacity !== null && $capacity < 0) {
            throw new \InvalidArgumentException("Option [{$this->value}] capacity must be non-negative or null.");
        }

        $this->capacity = $capacity;
        $this->hasExplicitCapacity = true;

        return $this;
    }

    /**
     * Server-only answer key marker. Never serialized to JSON or client schemas.
     */
    public function correct(bool $correct = true): self
    {
        $this->correct = $correct;

        return $this;
    }

    public function pinned(bool $pinned = true): self
    {
        $this->pinned = $pinned;

        return $this;
    }

    public function tag(string ...$tags): self
    {
        foreach ($tags as $tag) {
            $trimmed = trim($tag);
            if ($trimmed !== '' && ! in_array($trimmed, $this->tags, true)) {
                $this->tags[] = $trimmed;
            }
        }

        return $this;
    }

    public function getValue(): string|int
    {
        return $this->value;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function getGroup(): ?string
    {
        return $this->group;
    }

    public function getIcon(): ?string
    {
        return $this->icon;
    }

    public function getColor(): ?string
    {
        return $this->color;
    }

    /**
     * @return array<string, mixed>
     */
    public function getMeta(): array
    {
        return $this->meta;
    }

    public function isDisabled(): bool
    {
        return $this->disabled;
    }

    public function isExclusive(): bool
    {
        return $this->exclusive;
    }

    public function getCapacity(): ?int
    {
        return $this->capacity;
    }

    public function hasExplicitCapacity(): bool
    {
        return $this->hasExplicitCapacity;
    }

    public function isCorrect(): bool
    {
        return $this->correct;
    }

    public function isPinned(): bool
    {
        return $this->pinned;
    }

    /**
     * @return list<string>
     */
    public function getTags(): array
    {
        return $this->tags;
    }

    public function toOptionItem(): OptionItem
    {
        return new OptionItem(
            value: $this->value,
            label: $this->label,
            description: $this->description,
            group: $this->group,
            disabled: $this->disabled,
            meta: $this->meta,
            icon: $this->icon,
            color: $this->color,
        );
    }

    /**
     * Serialize public option metadata ONLY (never leaks correct/capacity/internal flags).
     *
     * @return array{
     *     value: string|int,
     *     label: string,
     *     description?: string,
     *     group?: string,
     *     disabled?: bool,
     *     meta?: array<string, mixed>,
     *     icon?: string,
     *     color?: string,
     * }
     */
    public function toArray(): array
    {
        return $this->toOptionItem()->toArray();
    }

    /**
     * @return array{
     *     value: string|int,
     *     label: string,
     *     description?: string,
     *     group?: string,
     *     disabled?: bool,
     *     meta?: array<string, mixed>,
     *     icon?: string,
     *     color?: string,
     * }
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
