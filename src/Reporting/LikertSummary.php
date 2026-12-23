<?php

declare(strict_types=1);

namespace Eidos\Forms\Reporting;

final readonly class LikertSummary
{
    /**
     * @param  array<int, int>  $distribution
     */
    public function __construct(
        public int $n,
        public ?float $mean,
        public ?float $median,
        public array $distribution,
        public ?float $topBox,
        public ?float $bottomBox,
        public int $excludedCount = 0,
    ) {}

    /**
     * @return array{
     *     n: int,
     *     mean: float|null,
     *     median: float|null,
     *     distribution: array<int, int>,
     *     topBox: float|null,
     *     bottomBox: float|null,
     *     excludedCount: int,
     * }
     */
    public function toArray(): array
    {
        return [
            'n' => $this->n,
            'mean' => $this->mean,
            'median' => $this->median,
            'distribution' => $this->distribution,
            'topBox' => $this->topBox,
            'bottomBox' => $this->bottomBox,
            'excludedCount' => $this->excludedCount,
        ];
    }
}
