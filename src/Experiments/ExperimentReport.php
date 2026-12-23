<?php

declare(strict_types=1);

namespace Eidos\Forms\Experiments;

final readonly class ExperimentReport
{
    /**
     * @param  list<array{
     *     variant: string,
     *     views: int,
     *     starts: int,
     *     submissions: int,
     *     completionRate: float|null,
     *     ci95: array{0: float, 1: float}|null,
     *     medianCompletionMs: float|null,
     * }>  $variants
     * @param  list<array{
     *     metric: 'completion'|'median_time',
     *     control: string,
     *     treatment: string,
     *     diff: float|null,
     *     ci95: array{0: float, 1: float}|null,
     *     pValue: float|null,
     *     significant: bool,
     *     warnings: list<string>,
     *     adjustedAlpha?: float,
     *     label: string,
     * }>  $comparisons
     * @param  array<string, list<array<string, mixed>>>  $funnelByVariant
     * @param  array{chiSquare: float, df: int, pValue: float, mismatch: bool}  $srm
     * @param  list<string>  $warnings
     */
    public function __construct(
        public string $key,
        public string $formKey,
        public array $variants,
        public array $comparisons,
        public array $funnelByVariant,
        public array $srm,
        public array $warnings = [],
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function variants(): array
    {
        return $this->variants;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function comparison(): ?array
    {
        return $this->comparisons[0] ?? null;
    }

    /**
     * @return array{
     *     key: string,
     *     formKey: string,
     *     variants: list<array<string, mixed>>,
     *     comparisons: list<array<string, mixed>>,
     *     funnelByVariant: array<string, list<array<string, mixed>>>,
     *     srm: array{chiSquare: float, df: int, pValue: float, mismatch: bool},
     *     warnings: list<string>,
     * }
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'formKey' => $this->formKey,
            'variants' => $this->variants,
            'comparisons' => $this->comparisons,
            'funnelByVariant' => $this->funnelByVariant,
            'srm' => $this->srm,
            'warnings' => $this->warnings,
        ];
    }
}
