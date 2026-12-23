<?php

declare(strict_types=1);

namespace Eidos\Forms\Address;

final class AddressSuggestion
{
    public function __construct(
        public string $id,
        public string $label,
        public ?string $description = null,
        public string $type = 'address',
        public ?string $countryCode = null,
    ) {}

    public static function make(
        string $id,
        string $label,
        ?string $description = null,
        string $type = 'address',
        ?string $countryCode = null,
    ): self {
        return new self(
            id: $id,
            label: $label,
            description: $description,
            type: $type === 'container' ? 'container' : 'address',
            countryCode: $countryCode !== null ? strtoupper($countryCode) : null,
        );
    }

    /**
     * @return array{id: string, label: string, description: string|null, type: string}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'label' => $this->label,
            'description' => $this->description,
            'type' => $this->type,
        ];
    }
}
