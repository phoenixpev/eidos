<?php

declare(strict_types=1);

namespace Eidos\Forms\DataProviders;

final readonly class OptionCollection
{
    /**
     * @param  list<OptionItem>  $items
     */
    public function __construct(
        public array $items,
        public int $currentPage = 1,
        public int $perPage = 20,
        public bool $hasMore = false,
        public ?int $total = null,
    ) {}

    /**
     * @param  list<OptionItem>  $items
     */
    public static function make(
        array $items,
        int $currentPage = 1,
        int $perPage = 20,
        bool $hasMore = false,
        ?int $total = null,
    ): self {
        return new self(
            items: $items,
            currentPage: $currentPage,
            perPage: $perPage,
            hasMore: $hasMore,
            total: $total,
        );
    }

    public static function empty(int $perPage = 20): self
    {
        return new self(
            items: [],
            currentPage: 1,
            perPage: $perPage,
            hasMore: false,
            total: 0,
        );
    }

    /**
     * @return array{
     *     data: list<array{
     *         value: string|int,
     *         label: string,
     *         description?: string,
     *         group?: string,
     *         disabled?: bool,
     *         meta?: array<string, mixed>,
     *         icon?: string,
     *         color?: string,
     *     }>,
     *     meta: array{
     *         current_page: int,
     *         per_page: int,
     *         has_more: bool,
     *         total: int|null,
     *     },
     * }
     */
    public function toArray(): array
    {
        return [
            'data' => array_map(
                static fn (OptionItem $item): array => $item->toArray(),
                $this->items,
            ),
            'meta' => [
                'current_page' => $this->currentPage,
                'per_page' => $this->perPage,
                'has_more' => $this->hasMore,
                'total' => $this->total,
            ],
        ];
    }
}
