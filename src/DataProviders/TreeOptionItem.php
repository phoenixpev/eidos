<?php

declare(strict_types=1);

namespace Eidos\Forms\DataProviders;

final readonly class TreeOptionItem
{
    /**
     * @param  array<string, mixed>  $meta
     * @param  list<TreeOptionItem>|null  $children
     * @param  list<array{value: int|string, label: string}>|null  $path
     */
    public function __construct(
        public string|int $value,
        public string $label,
        public ?string $description = null,
        public ?string $group = null,
        public bool $disabled = false,
        public array $meta = [],
        public ?string $icon = null,
        public ?string $color = null,
        public bool $hasChildren = false,
        public bool $selectable = true,
        public ?array $children = null,
        public ?array $path = null,
    ) {}

    /**
     * @param  array<string, mixed>  $meta
     * @param  list<TreeOptionItem>|null  $children
     * @param  list<array{value: int|string, label: string}>|null  $path
     */
    public static function make(
        string|int $value,
        string $label,
        ?string $description = null,
        ?string $group = null,
        bool $disabled = false,
        array $meta = [],
        ?string $icon = null,
        ?string $color = null,
        bool $hasChildren = false,
        bool $selectable = true,
        ?array $children = null,
        ?array $path = null,
    ): self {
        return new self(
            value: $value,
            label: $label,
            description: $description,
            group: $group,
            disabled: $disabled,
            meta: $meta,
            icon: $icon,
            color: $color,
            hasChildren: $hasChildren,
            selectable: $selectable,
            children: $children,
            path: $path,
        );
    }

    /**
     * Adapt to an OptionItem for OptionCollection compatibility while preserving tree fields in meta.
     */
    public function toOptionItem(): OptionItem
    {
        $meta = $this->meta;
        $meta['hasChildren'] = $this->hasChildren || ($this->children !== null && $this->children !== []);
        $meta['selectable'] = $this->selectable;

        if ($this->children !== null) {
            $meta['children'] = array_map(
                static fn (self $child): array => $child->toArray(),
                $this->children,
            );
        }

        if ($this->path !== null) {
            $meta['path'] = $this->path;
        }

        return new OptionItem(
            value: $this->value,
            label: $this->label,
            description: $this->description,
            group: $this->group,
            disabled: $this->disabled,
            meta: $meta,
            icon: $this->icon,
            color: $this->color,
        );
    }

    public static function fromOptionItem(OptionItem $item): self
    {
        $meta = $item->meta;
        $hasChildren = isset($meta['hasChildren']) ? (bool) $meta['hasChildren'] : false;
        $selectable = array_key_exists('selectable', $meta) ? (bool) $meta['selectable'] : true;

        $children = null;
        if (isset($meta['children']) && is_array($meta['children'])) {
            $children = [];
            foreach ($meta['children'] as $child) {
                if ($child instanceof self) {
                    $children[] = $child;
                } elseif (is_array($child)) {
                    /** @var array<string, mixed> $child */
                    $children[] = self::fromArray($child);
                }
            }
        }

        $path = null;
        if (isset($meta['path']) && is_array($meta['path'])) {
            $path = [];
            foreach ($meta['path'] as $segment) {
                if (
                    is_array($segment)
                    && array_key_exists('value', $segment)
                    && (is_int($segment['value']) || is_string($segment['value']))
                    && isset($segment['label'])
                    && is_string($segment['label'])
                ) {
                    $path[] = ['value' => $segment['value'], 'label' => $segment['label']];
                }
            }
        }

        unset($meta['hasChildren'], $meta['selectable'], $meta['children'], $meta['path']);

        return new self(
            value: $item->value,
            label: $item->label,
            description: $item->description,
            group: $item->group,
            disabled: $item->disabled,
            meta: $meta,
            icon: $item->icon,
            color: $item->color,
            hasChildren: $hasChildren || ($children !== null && $children !== []),
            selectable: $selectable,
            children: $children,
            path: $path,
        );
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    public static function fromArray(array $entry): self
    {
        $value = $entry['value'] ?? null;
        if (! is_int($value) && ! is_string($value)) {
            throw new \InvalidArgumentException('TreeOptionItem value must be a string or integer.');
        }

        $rawLabel = $entry['label'] ?? '';
        $label = is_string($rawLabel) ? $rawLabel : (is_scalar($rawLabel) ? (string) $rawLabel : '');
        $description = isset($entry['description']) && is_string($entry['description']) ? $entry['description'] : null;
        $group = isset($entry['group']) && is_string($entry['group']) ? $entry['group'] : null;
        $disabled = (bool) ($entry['disabled'] ?? false);
        /** @var array<string, mixed> $meta */
        $meta = isset($entry['meta']) && is_array($entry['meta']) ? $entry['meta'] : [];
        $icon = isset($entry['icon']) && is_string($entry['icon']) ? $entry['icon'] : null;
        $color = isset($entry['color']) && is_string($entry['color']) ? $entry['color'] : null;
        $selectable = array_key_exists('selectable', $entry) ? (bool) $entry['selectable'] : true;

        $children = null;
        if (isset($entry['children']) && is_array($entry['children'])) {
            $children = [];
            foreach ($entry['children'] as $child) {
                if ($child instanceof self) {
                    $children[] = $child;
                } elseif (is_array($child)) {
                    /** @var array<string, mixed> $child */
                    $children[] = self::fromArray($child);
                }
            }
        }

        $hasChildren = array_key_exists('hasChildren', $entry)
            ? (bool) $entry['hasChildren']
            : ($children !== null && $children !== []);

        $path = null;
        if (isset($entry['path']) && is_array($entry['path'])) {
            $path = [];
            foreach ($entry['path'] as $segment) {
                if (
                    is_array($segment)
                    && array_key_exists('value', $segment)
                    && (is_int($segment['value']) || is_string($segment['value']))
                    && isset($segment['label'])
                    && is_string($segment['label'])
                ) {
                    $path[] = ['value' => $segment['value'], 'label' => $segment['label']];
                }
            }
        }

        return new self(
            value: $value,
            label: $label,
            description: $description,
            group: $group,
            disabled: $disabled,
            meta: $meta,
            icon: $icon,
            color: $color,
            hasChildren: $hasChildren,
            selectable: $selectable,
            children: $children,
            path: $path,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = [
            'value' => $this->value,
            'label' => $this->label,
            'hasChildren' => $this->hasChildren || ($this->children !== null && $this->children !== []),
            'selectable' => $this->selectable,
        ];

        if ($this->description !== null) {
            $data['description'] = $this->description;
        }

        if ($this->group !== null) {
            $data['group'] = $this->group;
        }

        if ($this->disabled) {
            $data['disabled'] = true;
        }

        if ($this->meta !== []) {
            $data['meta'] = $this->meta;
        }

        if ($this->icon !== null) {
            $data['icon'] = $this->icon;
        }

        if ($this->color !== null) {
            $data['color'] = $this->color;
        }

        if ($this->children !== null) {
            $data['children'] = array_map(
                static fn (self $child): array => $child->toArray(),
                $this->children,
            );
        }

        if ($this->path !== null) {
            $data['path'] = $this->path;
        }

        return $data;
    }
}
