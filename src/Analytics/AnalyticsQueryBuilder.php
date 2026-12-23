<?php

declare(strict_types=1);

namespace Eidos\Forms\Analytics;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Models\FormFieldMetricDaily;
use Eidos\Forms\Models\FormFunnelMetricDaily;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Fluent privacy-preserving query builder over daily analytics tables.
 * Enforces strict tenant isolation and `min_cohort_size` (default 10) suppression.
 */
final class AnalyticsQueryBuilder
{
    private readonly Container $container;

    private string $formKey;

    private ?int $version = null;

    private bool $allVersions = false;

    private CarbonImmutable $from;

    private CarbonImmutable $to;

    private ?string $tenantId = null;

    private string $experimentKey = '';

    private string $variant = '';

    /** @var array<string, int|null> */
    private array $effectiveVersionCache = [];

    public function __construct(string $formClassOrKey, ?Container $container = null)
    {
        $this->container = $container ?? IlluminateContainer::getInstance();
        $this->formKey = $this->resolveFormKey($formClassOrKey);
        $this->to = CarbonImmutable::now('UTC')->startOfDay();
        $this->from = $this->to->subDays(30);
    }

    public function version(?int $version): self
    {
        $this->version = $version !== null ? max(1, $version) : null;
        $this->allVersions = false;

        return $this;
    }

    public function allVersions(): self
    {
        $this->allVersions = true;
        $this->version = null;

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

    public function variant(string $experimentKey, string $variant): self
    {
        $this->experimentKey = $experimentKey;
        $this->variant = $variant;

        return $this;
    }

    /**
     * @return Collection<int, FieldMetric>
     */
    public function fields(): Collection
    {
        $minCohort = $this->minCohortSize();
        $bounds = $this->bucketBounds();
        $bucketCount = count($bounds) + 1;
        $effectiveVersion = $this->resolveEffectiveVersion();

        /** @var Builder<FormFieldMetricDaily> $query */
        $query = FormFieldMetricDaily::query()
            ->forTenant($this->tenantId)
            ->where('form_key', $this->formKey)
            ->where('experiment_key', $this->experimentKey)
            ->where('variant', $this->variant)
            ->where('date', '>=', $this->from->format('Y-m-d'))
            ->where('date', '<=', $this->to->format('Y-m-d'));

        if (! $this->allVersions && $effectiveVersion !== null) {
            $query->where('form_version', $effectiveVersion);
        }

        /** @var list<FormFieldMetricDaily> $rows */
        $rows = $query->get()->all();

        /** @var array<string, array<int, true>> $versionsByPath */
        $versionsByPath = [];
        /** @var array<int, true> $allSeenVersions */
        $allSeenVersions = [];

        /** @var array<string, array{
         *     sessions: int,
         *     focus_count: int,
         *     changes: int,
         *     errors_shown: int,
         *     corrections: int,
         *     abandoned_here: int,
         *     blank_on_submit: int,
         *     submitted_sessions: int,
         *     histogram: list<int>,
         *     error_rules: array<string, int>,
         * }> $grouped
         */
        $grouped = [];

        foreach ($rows as $row) {
            $path = $row->field_path;
            $allSeenVersions[$row->form_version] = true;
            $versionsByPath[$path][$row->form_version] = true;

            if (! isset($grouped[$path])) {
                $grouped[$path] = [
                    'sessions' => 0,
                    'focus_count' => 0,
                    'changes' => 0,
                    'errors_shown' => 0,
                    'corrections' => 0,
                    'abandoned_here' => 0,
                    'blank_on_submit' => 0,
                    'submitted_sessions' => 0,
                    'histogram' => HistogramEstimator::empty($bounds),
                    'error_rules' => [],
                ];
            }

            $grouped[$path]['sessions'] += (int) $row->sessions;
            $grouped[$path]['focus_count'] += (int) $row->focus_count;
            $grouped[$path]['changes'] += (int) $row->changes;
            $grouped[$path]['errors_shown'] += (int) $row->errors_shown;
            $grouped[$path]['corrections'] += (int) $row->corrections;
            $grouped[$path]['abandoned_here'] += (int) $row->abandoned_here;
            $grouped[$path]['blank_on_submit'] += (int) $row->blank_on_submit;
            $grouped[$path]['submitted_sessions'] += (int) $row->submitted_sessions;
            $grouped[$path]['histogram'] = HistogramEstimator::merge(
                $grouped[$path]['histogram'],
                $row->dwell_histogram ?? [],
                $bucketCount,
            );

            if (is_array($row->error_rules)) {
                foreach ($row->error_rules as $rule => $count) {
                    $ruleKey = (string) $rule;
                    $grouped[$path]['error_rules'][$ruleKey] = ($grouped[$path]['error_rules'][$ruleKey] ?? 0) + (int) $count;
                }
            }
        }

        $totalVersions = count($allSeenVersions);
        /** @var list<FieldMetric> $metrics */
        $metrics = [];

        foreach ($grouped as $path => $agg) {
            // When merging across multiple versions, include only field paths present in all versions (E12 §6).
            if ($this->allVersions && $totalVersions > 1 && count($versionsByPath[$path] ?? []) < $totalVersions) {
                continue;
            }

            $label = $this->humanizePath($path);
            if ($agg['sessions'] < $minCohort) {
                $metrics[] = new FieldMetric(
                    path: $path,
                    label: $label,
                    sessions: null,
                    medianDwellMs: null,
                    p90DwellMs: null,
                    errorRate: null,
                    correctionRate: null,
                    changeRate: null,
                    blankOnSubmitRate: null,
                    abandonedHere: null,
                    topRules: [],
                    suppressed: true,
                );

                continue;
            }

            $sessions = $agg['sessions'];
            arsort($agg['error_rules']);
            $topRules = [];
            foreach (array_slice($agg['error_rules'], 0, 5, true) as $rule => $count) {
                $topRules[] = ['rule' => $rule, 'count' => $count];
            }

            $metrics[] = new FieldMetric(
                path: $path,
                label: $label,
                sessions: $sessions,
                medianDwellMs: HistogramEstimator::percentile($agg['histogram'], $bounds, 0.5),
                p90DwellMs: HistogramEstimator::percentile($agg['histogram'], $bounds, 0.9),
                errorRate: $sessions > 0 ? round($agg['errors_shown'] / $sessions, 4) : null,
                correctionRate: $agg['errors_shown'] > 0 ? round($agg['corrections'] / $agg['errors_shown'], 4) : null,
                changeRate: $sessions > 0 ? round($agg['changes'] / $sessions, 4) : null,
                blankOnSubmitRate: $agg['submitted_sessions'] > 0 ? round($agg['blank_on_submit'] / $agg['submitted_sessions'], 4) : null,
                abandonedHere: $agg['abandoned_here'],
                topRules: $topRules,
                suppressed: false,
            );
        }

        usort($metrics, static fn (FieldMetric $a, FieldMetric $b): int => strcmp($a->path, $b->path));

        return new Collection($metrics);
    }

    /**
     * @return Collection<int, FunnelStep>
     */
    public function funnel(): Collection
    {
        $minCohort = $this->minCohortSize();
        $bounds = $this->bucketBounds();
        $bucketCount = count($bounds) + 1;
        $effectiveVersion = $this->resolveEffectiveVersion();

        /** @var Builder<FormFunnelMetricDaily> $query */
        $query = FormFunnelMetricDaily::query()
            ->forTenant($this->tenantId)
            ->where('form_key', $this->formKey)
            ->where('experiment_key', $this->experimentKey)
            ->where('variant', $this->variant)
            ->where('step', '!=', FormFunnelMetricDaily::FORM_STEP)
            ->where('date', '>=', $this->from->format('Y-m-d'))
            ->where('date', '<=', $this->to->format('Y-m-d'));

        if (! $this->allVersions && $effectiveVersion !== null) {
            $query->where('form_version', $effectiveVersion);
        }

        /** @var list<FormFunnelMetricDaily> $rows */
        $rows = $query->get()->all();

        /** @var array<string, array{position: int, entered: int, completed: int, dropped: int, histogram: list<int>}> $grouped */
        $grouped = [];
        foreach ($rows as $row) {
            $step = $row->step;
            if (! isset($grouped[$step])) {
                $grouped[$step] = [
                    'position' => (int) $row->position,
                    'entered' => 0,
                    'completed' => 0,
                    'dropped' => 0,
                    'histogram' => HistogramEstimator::empty($bounds),
                ];
            }

            $grouped[$step]['position'] = min($grouped[$step]['position'], (int) $row->position);
            $grouped[$step]['entered'] += (int) $row->entered;
            $grouped[$step]['completed'] += (int) $row->completed;
            $grouped[$step]['dropped'] += (int) $row->dropped;
            $grouped[$step]['histogram'] = HistogramEstimator::merge(
                $grouped[$step]['histogram'],
                $row->duration_histogram ?? [],
                $bucketCount,
            );
        }

        uasort($grouped, static fn (array $a, array $b): int => $a['position'] <=> $b['position']);

        /** @var list<FunnelStep> $steps */
        $steps = [];
        foreach ($grouped as $step => $agg) {
            $label = $this->humanizePath($step);
            if ($agg['entered'] < $minCohort) {
                $steps[] = new FunnelStep(
                    step: $step,
                    label: $label,
                    entered: null,
                    completed: null,
                    dropped: null,
                    dropRate: null,
                    medianMs: null,
                    suppressed: true,
                );

                continue;
            }

            $steps[] = new FunnelStep(
                step: $step,
                label: $label,
                entered: $agg['entered'],
                completed: $agg['completed'],
                dropped: $agg['dropped'],
                dropRate: $agg['entered'] > 0 ? round($agg['dropped'] / $agg['entered'], 4) : null,
                medianMs: HistogramEstimator::percentile($agg['histogram'], $bounds, 0.5),
                suppressed: false,
            );
        }

        return new Collection($steps);
    }

    /**
     * @return array{
     *     views: int,
     *     starts: int,
     *     submissions: int,
     *     completionRate: float|null,
     *     medianCompletionMs: float|null,
     * }
     */
    public function summary(): array
    {
        $minCohort = $this->minCohortSize();
        $bounds = $this->bucketBounds();
        $bucketCount = count($bounds) + 1;
        $effectiveVersion = $this->resolveEffectiveVersion();

        /** @var Builder<FormFunnelMetricDaily> $query */
        $query = FormFunnelMetricDaily::query()
            ->forTenant($this->tenantId)
            ->where('form_key', $this->formKey)
            ->where('experiment_key', $this->experimentKey)
            ->where('variant', $this->variant)
            ->where('step', FormFunnelMetricDaily::FORM_STEP)
            ->where('date', '>=', $this->from->format('Y-m-d'))
            ->where('date', '<=', $this->to->format('Y-m-d'));

        if (! $this->allVersions && $effectiveVersion !== null) {
            $query->where('form_version', $effectiveVersion);
        }

        /** @var list<FormFunnelMetricDaily> $rows */
        $rows = $query->get()->all();

        $views = 0;
        $starts = 0;
        $submissions = 0;
        $histogram = HistogramEstimator::empty($bounds);

        foreach ($rows as $row) {
            $views += (int) $row->entered;
            $starts += (int) $row->completed;
            $submissions += (int) $row->dropped;
            $histogram = HistogramEstimator::merge(
                $histogram,
                $row->duration_histogram ?? [],
                $bucketCount,
            );
        }

        $suppressed = $starts < $minCohort;

        return [
            'views' => $views,
            'starts' => $starts,
            'submissions' => $submissions,
            'completionRate' => (! $suppressed && $starts > 0) ? round($submissions / $starts, 4) : null,
            'medianCompletionMs' => $suppressed ? null : HistogramEstimator::percentile($histogram, $bounds, 0.5),
        ];
    }

    /**
     * @return list<string>
     */
    public function availableVariants(): array
    {
        /** @var list<string> $variants */
        $variants = FormFunnelMetricDaily::query()
            ->forTenant($this->tenantId)
            ->where('form_key', $this->formKey)
            ->where('variant', '!=', '')
            ->where('date', '>=', $this->from->format('Y-m-d'))
            ->where('date', '<=', $this->to->format('Y-m-d'))
            ->distinct()
            ->orderBy('variant')
            ->pluck('variant')
            ->filter(static fn (mixed $v): bool => is_string($v) && $v !== '')
            ->values()
            ->all();

        return $variants;
    }

    public function toReport(): FormAnalyticsReport
    {
        $effectiveVersion = $this->resolveEffectiveVersion() ?? 1;

        return new FormAnalyticsReport(
            formKey: $this->formKey,
            version: $effectiveVersion,
            from: $this->from->format('Y-m-d'),
            to: $this->to->format('Y-m-d'),
            summary: $this->summary(),
            fields: array_values($this->fields()->all()),
            funnel: array_values($this->funnel()->all()),
            variants: $this->availableVariants(),
            allVersions: $this->allVersions,
        );
    }

    /**
     * Export suppressed, formula-injection-neutralized CSV of aggregated field metrics.
     */
    public function toCsv(): string
    {
        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            return '';
        }

        try {
            fputcsv($handle, [
                'field_path',
                'label',
                'sessions',
                'median_dwell_ms',
                'p90_dwell_ms',
                'error_rate',
                'correction_rate',
                'change_rate',
                'blank_on_submit_rate',
                'abandoned_here',
                'suppressed',
            ], ',', '"', '');

            foreach ($this->fields() as $metric) {
                if ($metric->suppressed) {
                    fputcsv($handle, [
                        $this->safeCsvCell($metric->path),
                        $this->safeCsvCell($metric->label),
                        '—',
                        '—',
                        '—',
                        '—',
                        '—',
                        '—',
                        '—',
                        '—',
                        'true',
                    ], ',', '"', '');

                    continue;
                }

                fputcsv($handle, [
                    $this->safeCsvCell($metric->path),
                    $this->safeCsvCell($metric->label),
                    (string) ($metric->sessions ?? ''),
                    (string) ($metric->medianDwellMs ?? ''),
                    (string) ($metric->p90DwellMs ?? ''),
                    (string) ($metric->errorRate ?? ''),
                    (string) ($metric->correctionRate ?? ''),
                    (string) ($metric->changeRate ?? ''),
                    (string) ($metric->blankOnSubmitRate ?? ''),
                    (string) ($metric->abandonedHere ?? ''),
                    'false',
                ], ',', '"', '');
            }

            rewind($handle);
            $contents = stream_get_contents($handle);

            return is_string($contents) ? $contents : '';
        } finally {
            fclose($handle);
        }
    }

    private function resolveEffectiveVersion(): ?int
    {
        if ($this->allVersions) {
            return null;
        }

        if ($this->version !== null) {
            return $this->version;
        }

        $fromDate = $this->from->format('Y-m-d');
        $toDate = $this->to->format('Y-m-d');
        $cacheKey = ($this->tenantId ?? '').'|'.$fromDate.'|'.$toDate;
        if (array_key_exists($cacheKey, $this->effectiveVersionCache)) {
            return $this->effectiveVersionCache[$cacheKey];
        }

        $latest = FormFunnelMetricDaily::query()
            ->forTenant($this->tenantId)
            ->where('form_key', $this->formKey)
            ->where('date', '>=', $fromDate)
            ->where('date', '<=', $toDate)
            ->max('form_version');

        if (is_numeric($latest) && (int) $latest > 0) {
            return $this->effectiveVersionCache[$cacheKey] = (int) $latest;
        }

        $latestField = FormFieldMetricDaily::query()
            ->forTenant($this->tenantId)
            ->where('form_key', $this->formKey)
            ->where('date', '>=', $fromDate)
            ->where('date', '<=', $toDate)
            ->max('form_version');

        return $this->effectiveVersionCache[$cacheKey] = (is_numeric($latestField) && (int) $latestField > 0 ? (int) $latestField : null);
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
                // Fall through to raw string.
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

    private function minCohortSize(): int
    {
        $config = $this->resolveConfig();
        $raw = $config?->get('form-builder.analytics.min_cohort_size', 10);
        $size = is_int($raw) ? $raw : (is_numeric($raw) ? (int) $raw : 10);

        return max(1, $size);
    }

    /**
     * @return list<int>
     */
    private function bucketBounds(): array
    {
        $config = $this->resolveConfig();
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

    private function safeCsvCell(string $value): string
    {
        if ($value === '') {
            return '';
        }

        $firstChar = $value[0];
        if (in_array($firstChar, ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$value;
        }

        return $value;
    }

    private function humanizePath(string $path): string
    {
        $cleaned = str_replace(['.*.', '_', '.'], [' ', ' ', ' / '], $path);

        return ucfirst(trim($cleaned));
    }

    private function resolveConfig(): ?ConfigRepository
    {
        if (! $this->container->bound('config')) {
            return null;
        }

        return $this->container->make('config');
    }
}
