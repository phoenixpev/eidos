<?php

declare(strict_types=1);

namespace Eidos\Forms\Analytics;

final readonly class FunnelStep
{
    public function __construct(
        public string $step,
        public string $label,
        public ?int $entered,
        public ?int $completed,
        public ?int $dropped,
        public ?float $dropRate,
        public ?float $medianMs,
        public bool $suppressed,
    ) {}

    /**
     * @return array{
     *     step: string,
     *     label: string,
     *     entered: int|null,
     *     completed: int|null,
     *     dropped: int|null,
     *     dropRate: float|null,
     *     medianMs: float|null,
     *     suppressed: bool,
     * }
     */
    public function toArray(): array
    {
        return [
            'step' => $this->step,
            'label' => $this->label,
            'entered' => $this->entered,
            'completed' => $this->completed,
            'dropped' => $this->dropped,
            'dropRate' => $this->dropRate,
            'medianMs' => $this->medianMs,
            'suppressed' => $this->suppressed,
        ];
    }
}
