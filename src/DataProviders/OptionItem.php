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
    ): self {
        return new self(
            value: $value,
            label: $label,
            description: $description,
            group: $group,
            disabled: $disabled,
            meta: $meta,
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

        return $data;
    }
}
