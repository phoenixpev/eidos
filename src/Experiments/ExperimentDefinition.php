<?php

declare(strict_types=1);

namespace Eidos\Forms\Experiments;

use InvalidArgumentException;

final readonly class ExperimentDefinition
{
    public const METRIC_COMPLETION = 'completion';

    public const METRIC_MEDIAN_TIME = 'median_time';

    /** @var list<string> */
    public array $variants;

    /** @var array<string, float> */
    public array $expectedSplit;

    /**
     * @param  list<string>  $variants
     * @param  array<string, float>  $expectedSplit
     * @param  'completion'|'median_time'  $primaryMetric
     */
    public function __construct(
        public string $key,
        public string $feature,
        array $variants = ['control', 'v2'],
        array $expectedSplit = [],
        public string $primaryMetric = self::METRIC_COMPLETION,
        public int $minSamplePerVariant = 400,
    ) {
        if (trim($key) === '') {
            throw new InvalidArgumentException('Experiment key must not be empty.');
        }

        if (trim($feature) === '') {
            throw new InvalidArgumentException('Experiment Pennant feature name must not be empty.');
        }

        $cleanVariants = array_values(array_unique(array_filter(
            array_map(static fn (string $v): string => trim($v), $variants),
            static fn (string $v): bool => $v !== '',
        )));

        if (count($cleanVariants) < 2) {
            throw new InvalidArgumentException("Experiment [{$key}] must define at least two distinct variants.");
        }

        $this->variants = $cleanVariants;

        if ($expectedSplit === []) {
            $equalWeight = 1.0 / count($cleanVariants);
            $split = [];
            foreach ($cleanVariants as $variant) {
                $split[$variant] = $equalWeight;
            }
            $this->expectedSplit = $split;
        } else {
            $totalWeight = 0.0;
            $split = [];
            foreach ($cleanVariants as $variant) {
                $weight = (float) ($expectedSplit[$variant] ?? 0.0);
                if ($weight <= 0.0) {
                    throw new InvalidArgumentException("Experiment [{$key}] expectedSplit weight for variant [{$variant}] must be positive.");
                }
                $split[$variant] = $weight;
                $totalWeight += $weight;
            }

            foreach ($split as $variant => $weight) {
                $split[$variant] = $weight / $totalWeight;
            }
            $this->expectedSplit = $split;
        }
    }

    public function controlVariant(): string
    {
        return $this->variants[0];
    }

    public function isKnownVariant(string $variant): bool
    {
        return in_array($variant, $this->variants, true);
    }
}
