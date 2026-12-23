<?php

declare(strict_types=1);

namespace Eidos\Forms\Experiments;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Eidos\Forms\Analytics\FunnelStep;
use Eidos\Forms\Analytics\HistogramEstimator;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Models\FormFunnelMetricDaily;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Throwable;

final class ExperimentReportBuilder
{
    private readonly Container $container;

    private string $formKey = '';

    private ?int $version = null;

    private CarbonImmutable $from;

    private CarbonImmutable $to;

    private ?string $tenantId = null;

    private ?ExperimentDefinition $definition = null;

    public function __construct(
        private readonly string $experimentKey,
        private readonly ExperimentsManager $manager,
        ?Container $container = null,
    ) {
        $this->container = $container ?? IlluminateContainer::getInstance();
        $this->to = CarbonImmutable::now('UTC')->startOfDay();
        $this->from = $this->to->subDays(30);
    }

    public function for(string $formClassOrKey): self
    {
        $this->formKey = $this->resolveFormKey($formClassOrKey);

        return $this;
    }

    public function version(?int $version): self
    {
        $this->version = $version !== null ? max(1, $version) : null;

        return $this;
    }

    public function between(DateTimeInterface $from, DateTimeInterface $to): self
    {
        $this->from = CarbonImmutable::instance($from)->setTimezone('UTC')->startOfDay();
        $this->to = CarbonImmutable::instance($to)->setTimezone('UTC')->startOfDay();

        return $this;
    }

    public function tenant(int|string|null $tenantId): self
    {
        $this->tenantId = TenantContext::normalize($tenantId);

        return $this;
    }

    public function definition(ExperimentDefinition $definition): self
    {
        $this->definition = $definition;

        return $this;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function variants(): array
    {
        return $this->build()->variants();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function comparison(): ?array
    {
        return $this->build()->comparison();
    }

    public function build(): ExperimentReport
    {
        $config = $this->resolveConfig();
        $alpha = $this->readFloatConfig($config, 'form-builder.experiments.alpha', 0.05);
        $srmAlpha = $this->readFloatConfig($config, 'form-builder.experiments.srm_alpha', 0.001);
        $defaultMinSample = max(1, $this->readIntConfig($config, 'form-builder.experiments.default_min_sample_per_variant', 400));

        $definition = $this->definition ?? $this->manager->definition($this->formKey, $this->experimentKey);
        $minSample = $definition !== null ? max(1, $definition->minSamplePerVariant) : $defaultMinSample;

        $variantNames = $this->discoverVariantNames($definition);
        $expectedSplit = $definition !== null
            ? $definition->expectedSplit
            : $this->equalSplit($variantNames);

        /** @var list<array{
         *     variant: string,
         *     views: int,
         *     starts: int,
         *     submissions: int,
         *     completionRate: float|null,
         *     ci95: array{0: float, 1: float}|null,
         *     medianCompletionMs: float|null,
         * }> $variantRows
         */
        $variantRows = [];
        /** @var array<string, list<array<string, mixed>>> $funnelByVariant */
        $funnelByVariant = [];
        /** @var array<string, int> $observedViews */
        $observedViews = [];
        /** @var array<string, array{starts: int, submissions: int}> $countsByVariant */
        $countsByVariant = [];

        $fromDate = $this->from->format('Y-m-d');
        $toDate = $this->to->format('Y-m-d');
        $minCohort = max(1, $this->readIntConfig($config, 'form-builder.analytics.min_cohort_size', 10));
        $bounds = $this->readBucketBounds($config);
        $bucketCount = count($bounds) + 1;

        /** @var array<string, array{views: int, starts: int, submissions: int, histogram: list<int>}> $summaryByVariant */
        $summaryByVariant = [];
        /** @var array<string, array<string, array{position: int, entered: int, completed: int, dropped: int, histogram: list<int>}>> $stepsByVariant */
        $stepsByVariant = [];

        if ($variantNames !== []) {
            $batchQuery = FormFunnelMetricDaily::query()
                ->forTenant($this->tenantId)
                ->where('form_key', $this->formKey)
                ->where('experiment_key', $this->experimentKey)
                ->whereIn('variant', $variantNames)
                ->where('date', '>=', $fromDate)
                ->where('date', '<=', $toDate);

            if ($this->version !== null) {
                $batchQuery->where('form_version', $this->version);
            }
            // When $this->version === null, aggregate across all form versions (allVersions semantics).

            /** @var list<FormFunnelMetricDaily> $rows */
            $rows = $batchQuery->get()->all();

            foreach ($rows as $row) {
                $v = $row->variant;
                if ($row->step === FormFunnelMetricDaily::FORM_STEP) {
                    if (! isset($summaryByVariant[$v])) {
                        $summaryByVariant[$v] = [
                            'views' => 0,
                            'starts' => 0,
                            'submissions' => 0,
                            'histogram' => HistogramEstimator::empty($bounds),
                        ];
                    }
                    $summaryByVariant[$v]['views'] += (int) $row->entered;
                    $summaryByVariant[$v]['starts'] += (int) $row->completed;
                    $summaryByVariant[$v]['submissions'] += (int) $row->dropped;
                    $summaryByVariant[$v]['histogram'] = HistogramEstimator::merge(
                        $summaryByVariant[$v]['histogram'],
                        $row->duration_histogram ?? [],
                        $bucketCount,
                    );

                    continue;
                }

                $step = $row->step;
                if (! isset($stepsByVariant[$v][$step])) {
                    $stepsByVariant[$v][$step] = [
                        'position' => (int) $row->position,
                        'entered' => 0,
                        'completed' => 0,
                        'dropped' => 0,
                        'histogram' => HistogramEstimator::empty($bounds),
                    ];
                }
                $stepsByVariant[$v][$step]['position'] = min($stepsByVariant[$v][$step]['position'], (int) $row->position);
                $stepsByVariant[$v][$step]['entered'] += (int) $row->entered;
                $stepsByVariant[$v][$step]['completed'] += (int) $row->completed;
                $stepsByVariant[$v][$step]['dropped'] += (int) $row->dropped;
                $stepsByVariant[$v][$step]['histogram'] = HistogramEstimator::merge(
                    $stepsByVariant[$v][$step]['histogram'],
                    $row->duration_histogram ?? [],
                    $bucketCount,
                );
            }
        }

        foreach ($variantNames as $variantName) {
            $agg = $summaryByVariant[$variantName] ?? [
                'views' => 0,
                'starts' => 0,
                'submissions' => 0,
                'histogram' => HistogramEstimator::empty($bounds),
            ];
            $suppressed = $agg['starts'] < $minCohort;
            $completionRate = (! $suppressed && $agg['starts'] > 0)
                ? round($agg['submissions'] / $agg['starts'], 4)
                : null;
            $medianCompletionMs = $suppressed
                ? null
                : HistogramEstimator::percentile($agg['histogram'], $bounds, 0.5);

            $observedViews[$variantName] = $agg['views'];
            $countsByVariant[$variantName] = [
                'starts' => $agg['starts'],
                'submissions' => $agg['submissions'],
            ];

            $ci95 = $completionRate !== null
                ? ExperimentStatistics::proportionCi95($agg['submissions'], $agg['starts'])
                : null;

            $variantRows[] = [
                'variant' => $variantName,
                'views' => $agg['views'],
                'starts' => $agg['starts'],
                'submissions' => $agg['submissions'],
                'completionRate' => $completionRate,
                'ci95' => $ci95,
                'medianCompletionMs' => $medianCompletionMs,
            ];

            $groupedSteps = $stepsByVariant[$variantName] ?? [];
            uasort($groupedSteps, static fn (array $a, array $b): int => $a['position'] <=> $b['position']);
            $variantSteps = [];
            foreach ($groupedSteps as $stepName => $stepAgg) {
                $label = ucfirst(trim(str_replace(['.*.', '_', '.'], [' ', ' ', ' / '], $stepName)));
                if ($stepAgg['entered'] < $minCohort) {
                    $variantSteps[] = (new FunnelStep(
                        step: $stepName,
                        label: $label,
                        entered: null,
                        completed: null,
                        dropped: null,
                        dropRate: null,
                        medianMs: null,
                        suppressed: true,
                    ))->toArray();

                    continue;
                }

                $variantSteps[] = (new FunnelStep(
                    step: $stepName,
                    label: $label,
                    entered: $stepAgg['entered'],
                    completed: $stepAgg['completed'],
                    dropped: $stepAgg['dropped'],
                    dropRate: $stepAgg['entered'] > 0 ? round($stepAgg['dropped'] / $stepAgg['entered'], 4) : null,
                    medianMs: HistogramEstimator::percentile($stepAgg['histogram'], $bounds, 0.5),
                    suppressed: false,
                ))->toArray();
            }

            $funnelByVariant[$variantName] = $variantSteps;
        }

        $srm = ExperimentStatistics::sampleRatioMismatch($observedViews, $expectedSplit, $srmAlpha);

        /** @var list<string> $baseWarnings */
        $baseWarnings = [
            'Peeking warning: repeated looks inflate false positives; decide the sample size in advance.',
            'Novelty effects may temporarily skew variant conversion rates.',
            'Analytics consent filtering may bias the measured population.',
        ];

        if ($srm['mismatch']) {
            array_unshift(
                $baseWarnings,
                'Sample ratio mismatch — assignment or tracking may be broken; do not trust results.',
            );
        }

        if ($this->spansMultipleVersions()) {
            $baseWarnings[] = 'This date range spans multiple form versions; split reports by version to avoid confounding.';
        }

        $activeVariants = array_values(array_filter(
            $variantRows,
            static fn (array $row): bool => $row['views'] > 0 || $row['starts'] > 0 || $row['submissions'] > 0,
        ));

        if (count($activeVariants) < 2) {
            $baseWarnings[] = 'Insufficient data: at least two variants require observations before comparisons can be computed.';

            return new ExperimentReport(
                key: $this->experimentKey,
                formKey: $this->formKey,
                variants: $variantRows,
                comparisons: [],
                funnelByVariant: $funnelByVariant,
                srm: $srm,
                warnings: $baseWarnings,
            );
        }

        $control = $definition !== null ? $definition->controlVariant() : $variantNames[0];
        $treatments = array_values(array_filter(
            $variantNames,
            static fn (string $v): bool => $v !== $control,
        ));

        $adjustedAlpha = ExperimentStatistics::bonferroniAlpha($alpha, count($treatments));
        if (count($treatments) > 1) {
            $baseWarnings[] = sprintf(
                'Multiple comparisons: Bonferroni-adjusted alpha %.4f applied across %d pairwise comparisons against [%s].',
                $adjustedAlpha,
                count($treatments),
                $control,
            );
        }

        $comparisons = [];
        $controlCounts = $countsByVariant[$control] ?? ['starts' => 0, 'submissions' => 0];

        foreach ($treatments as $treatment) {
            $treatmentCounts = $countsByVariant[$treatment] ?? ['starts' => 0, 'submissions' => 0];
            $test = ExperimentStatistics::twoProportionZTest(
                x1: $controlCounts['submissions'],
                n1: $controlCounts['starts'],
                x2: $treatmentCounts['submissions'],
                n2: $treatmentCounts['starts'],
                alpha: $adjustedAlpha,
            );

            $sampleTooSmall = $controlCounts['starts'] < $minSample || $treatmentCounts['starts'] < $minSample;
            $significant = $test['significant'] && ! $sampleTooSmall && ! $srm['mismatch'];
            $compWarnings = $baseWarnings;

            if ($sampleTooSmall) {
                $compWarnings[] = "Minimum sample of {$minSample} starts per variant has not been reached.";
            }

            $comparisons[] = [
                'metric' => ExperimentDefinition::METRIC_COMPLETION,
                'control' => $control,
                'treatment' => $treatment,
                'diff' => $test['diff'],
                'ci95' => $test['ci95'],
                'pValue' => $test['pValue'],
                'significant' => $significant,
                'adjustedAlpha' => $adjustedAlpha,
                'warnings' => $compWarnings,
                'label' => $significant
                    ? sprintf('Statistically significant at %d%%', (int) round((1.0 - $adjustedAlpha) * 100))
                    : 'Directional only',
            ];
        }

        return new ExperimentReport(
            key: $this->experimentKey,
            formKey: $this->formKey,
            variants: $variantRows,
            comparisons: $comparisons,
            funnelByVariant: $funnelByVariant,
            srm: $srm,
            warnings: $baseWarnings,
        );
    }

    /**
     * @return list<string>
     */
    private function discoverVariantNames(?ExperimentDefinition $definition): array
    {
        if ($definition !== null) {
            return $definition->variants;
        }

        /** @var list<string> $observed */
        $observed = FormFunnelMetricDaily::query()
            ->forTenant($this->tenantId)
            ->where('form_key', $this->formKey)
            ->where('experiment_key', $this->experimentKey)
            ->where('variant', '!=', '')
            ->where('date', '>=', $this->from->format('Y-m-d'))
            ->where('date', '<=', $this->to->format('Y-m-d'))
            ->distinct()
            ->orderBy('variant')
            ->pluck('variant')
            ->filter(static fn (mixed $v): bool => is_string($v) && $v !== '')
            ->values()
            ->all();

        return $observed;
    }

    /**
     * @param  list<string>  $variants
     * @return array<string, float>
     */
    private function equalSplit(array $variants): array
    {
        if ($variants === []) {
            return [];
        }

        $weight = 1.0 / count($variants);
        $split = [];
        foreach ($variants as $variant) {
            $split[$variant] = $weight;
        }

        return $split;
    }

    private function spansMultipleVersions(): bool
    {
        if ($this->version !== null) {
            return false;
        }

        $count = FormFunnelMetricDaily::query()
            ->forTenant($this->tenantId)
            ->where('form_key', $this->formKey)
            ->where('experiment_key', $this->experimentKey)
            ->where('date', '>=', $this->from->format('Y-m-d'))
            ->where('date', '<=', $this->to->format('Y-m-d'))
            ->distinct()
            ->count('form_version');

        return $count > 1;
    }

    private function resolveFormKey(string $formClassOrKey): string
    {
        if (class_exists($formClassOrKey) && is_subclass_of($formClassOrKey, AbstractForm::class)) {
            try {
                $form = $this->container->make($formClassOrKey);
                if ($form instanceof AbstractForm && $form->id() !== '') {
                    return $form->id();
                }
            } catch (Throwable) {
                // Fall through to raw key.
            }
        }

        if ($this->container->bound(FormBuilderRegistry::class)) {
            $registry = $this->container->make(FormBuilderRegistry::class);
            if ($registry->hasForm($formClassOrKey)) {
                return $formClassOrKey;
            }
        }

        return $formClassOrKey;
    }

    private function resolveConfig(): ?ConfigRepository
    {
        if (! $this->container->bound('config')) {
            return null;
        }

        return $this->container->make('config');
    }

    private function readFloatConfig(?ConfigRepository $config, string $key, float $default): float
    {
        $raw = $config?->get($key, $default);

        return is_float($raw) || is_int($raw) ? (float) $raw : (is_numeric($raw) ? (float) $raw : $default);
    }

    private function readIntConfig(?ConfigRepository $config, string $key, int $default): int
    {
        $raw = $config?->get($key, $default);

        return is_int($raw) ? $raw : (is_numeric($raw) ? (int) $raw : $default);
    }

    /**
     * @return list<int>
     */
    private function readBucketBounds(?ConfigRepository $config): array
    {
        $raw = $config?->get('form-builder.analytics.dwell_buckets_ms', HistogramEstimator::DEFAULT_BUCKETS_MS);
        if (! is_array($raw) || $raw === []) {
            return HistogramEstimator::DEFAULT_BUCKETS_MS;
        }

        /** @var list<int> $bounds */
        $bounds = [];
        foreach ($raw as $entry) {
            if (is_int($entry) && $entry > 0) {
                $bounds[] = $entry;
            }
        }

        sort($bounds);

        return $bounds !== [] ? array_values(array_unique($bounds)) : HistogramEstimator::DEFAULT_BUCKETS_MS;
    }
}
