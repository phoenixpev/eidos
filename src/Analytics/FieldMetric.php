<?php

declare(strict_types=1);

namespace Eidos\Forms\Analytics;

final readonly class FieldMetric
{
    /**
     * @param  list<array{rule: string, count: int}>  $topRules
     */
    public function __construct(
        public string $path,
        public string $label,
        public ?int $sessions,
        public ?float $medianDwellMs,
        public ?float $p90DwellMs,
        public ?float $errorRate,
        public ?float $correctionRate,
        public ?float $changeRate,
        public ?float $blankOnSubmitRate,
        public ?int $abandonedHere,
        public array $topRules,
        public bool $suppressed,
    ) {}

    /**
     * @return array{
     *     path: string,
     *     label: string,
     *     sessions: int|null,
     *     medianDwellMs: float|null,
     *     p90DwellMs: float|null,
     *     errorRate: float|null,
     *     correctionRate: float|null,
     *     changeRate: float|null,
     *     blankOnSubmitRate: float|null,
     *     abandonedHere: int|null,
     *     topRules: list<array{rule: string, count: int}>,
     *     suppressed: bool,
     * }
     */
    public function toArray(): array
    {
        return [
            'path' => $this->path,
            'label' => $this->label,
            'sessions' => $this->sessions,
            'medianDwellMs' => $this->medianDwellMs,
            'p90DwellMs' => $this->p90DwellMs,
            'errorRate' => $this->errorRate,
            'correctionRate' => $this->correctionRate,
            'changeRate' => $this->changeRate,
            'blankOnSubmitRate' => $this->blankOnSubmitRate,
            'abandonedHere' => $this->abandonedHere,
            'topRules' => $this->topRules,
            'suppressed' => $this->suppressed,
        ];
    }
}
