<?php

declare(strict_types=1);

namespace Eidos\Forms\Address;

final readonly class AddressSuggestionCollection
{
    /**
     * @param  list<AddressSuggestion>  $items
     */
    public function __construct(
        public array $items = [],
    ) {}

    /**
     * @param  list<AddressSuggestion>  $items
     */
    public static function make(array $items): self
    {
        return new self($items);
    }

    public static function empty(): self
    {
        return new self([]);
    }

    /**
     * @return list<array{id: string, label: string, description: string|null, type: string}>
     */
    public function toArray(): array
    {
        return array_map(
            static fn (AddressSuggestion $suggestion): array => $suggestion->toArray(),
            $this->items,
        );
    }
}
