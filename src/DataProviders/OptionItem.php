<?php

declare(strict_types=1);

namespace Eidos\Forms\DataProviders;

final readonly class OptionItem
{
    /**
     * @param  array<string, mixed>  $meta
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
    ) {}

    /**
     * @param  array<string, mixed>  $meta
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
        );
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
    public function toArray(): array
    {
        $data = [
            'value' => $this->value,
            'label' => $this->label,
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

        return $data;
    }
}
