<?php

declare(strict_types=1);

namespace Eidos\Forms\Reporting;

final readonly class NpsBreakdown
{
    public function __construct(
        public int $total,
        public int $promoters,
        public int $passives,
        public int $detractors,
        public ?float $score,
        public int $excludedCount = 0,
    ) {}

    /**
     * @return array{
     *     total: int,
     *     promoters: int,
     *     passives: int,
     *     detractors: int,
     *     score: float|null,
     *     excludedCount: int,
     * }
     */
    public function toArray(): array
    {
        return [
            'total' => $this->total,
            'promoters' => $this->promoters,
            'passives' => $this->passives,
            'detractors' => $this->detractors,
            'score' => $this->score,
            'excludedCount' => $this->excludedCount,
        ];
    }
}
