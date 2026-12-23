<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Carbon\CarbonImmutable;
use Eidos\Forms\Analytics\HistogramEstimator;
use Eidos\Forms\Models\FormFieldMetricDaily;
use Eidos\Forms\Models\FormFunnelMetricDaily;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

final class DemoAnalyticsSeedCommand extends Command
{
    protected $signature = 'demo:analytics-seed
        {--days=14 : Number of daily buckets to seed (1-90)}
        {--form=onboarding-wizard-form : Form key to seed}
        {--experiment=onboarding_v2 : Experiment key to seed}
        {--tenant= : Optional tenant identifier}
        {--fresh : Delete previously seeded analytics rows for the target form first}';

    protected $description = 'Seed deterministic offline synthetic analytics and experiment rows for the Wave 4F demo.';

    public function handle(): int
    {
        $fieldTable = $this->tableName('form-builder.analytics.field_metrics_table', 'form_field_metrics_daily');
        $funnelTable = $this->tableName('form-builder.analytics.funnel_metrics_daily', 'form_funnel_metrics_daily');

        if (! Schema::hasTable($fieldTable) || ! Schema::hasTable($funnelTable)) {
            $this->error("Analytics tables [{$fieldTable}] / [{$funnelTable}] are missing. Run demo migrations first.");

            return self::FAILURE;
        }

        $days = max(1, min(90, (int) $this->option('days')));
        $rawForm = $this->option('form');
        $formKey = is_string($rawForm) && trim($rawForm) !== '' ? trim($rawForm) : 'onboarding-wizard-form';

        $rawExperiment = $this->option('experiment');
        $experimentKey = is_string($rawExperiment) && trim($rawExperiment) !== '' ? trim($rawExperiment) : 'onboarding_v2';

        $rawTenant = $this->option('tenant');
        $tenantId = TenantContext::normalize(is_string($rawTenant) ? $rawTenant : null);

        if ((bool) $this->option('fresh')) {
            FormFieldMetricDaily::query()
                ->forTenant($tenantId)
                ->where('form_key', $formKey)
                ->delete();

            FormFunnelMetricDaily::query()
                ->forTenant($tenantId)
                ->where('form_key', $formKey)
                ->delete();
        }

        $bounds = $this->dwellBucketBounds();
        $bucketCount = count($bounds) + 1;
        $today = CarbonImmutable::now('UTC')->startOfDay();

        // Include one intentionally tiny cohort (sessions < 10) to showcase privacy suppression.
        $fields = [
            ['path' => 'full_name', 'baseSessions' => 28, 'errRate' => 0.08, 'abandoned' => 1, 'dwellBucket' => 1, 'rule' => 'min'],
            ['path' => 'email', 'baseSessions' => 27, 'errRate' => 0.19, 'abandoned' => 3, 'dwellBucket' => 2, 'rule' => 'email'],
            ['path' => 'company_name', 'baseSessions' => 16, 'errRate' => 0.14, 'abandoned' => 2, 'dwellBucket' => 2, 'rule' => 'required'],
            ['path' => 'vat_number', 'baseSessions' => 14, 'errRate' => 0.25, 'abandoned' => 2, 'dwellBucket' => 3, 'rule' => 'regex'],
            ['path' => 'timezone', 'baseSessions' => 24, 'errRate' => 0.03, 'abandoned' => 0, 'dwellBucket' => 1, 'rule' => 'in'],
            ['path' => 'rare_coupon_code', 'baseSessions' => 1, 'errRate' => 0.5, 'abandoned' => 0, 'dwellBucket' => 2, 'rule' => 'exists'],
        ];

        // Cumulative share of (starts - submissions) still remaining after each step.
        // Guarantees views >= starts >= step1 >= step2 >= step3 >= step4 === submissions.
        $steps = [
            ['step' => 'account', 'position' => 1, 'remainingDropRatio' => 0.70],
            ['step' => 'company', 'position' => 2, 'remainingDropRatio' => 0.16],
            ['step' => 'preferences', 'position' => 3, 'remainingDropRatio' => 0.06],
            ['step' => 'review', 'position' => 4, 'remainingDropRatio' => 0.0],
        ];

        $fieldRows = 0;
        $funnelRows = 0;

        for ($offset = $days - 1; $offset >= 0; $offset--) {
            $date = $today->subDays($offset);
            $dateString = $date->format('Y-m-d');
            $daySeed = $this->deterministicFactor($formKey.':'.$dateString);

            foreach ($fields as $field) {
                $isTinyCohort = $field['path'] === 'rare_coupon_code';
                $sessions = $isTinyCohort
                    ? ($offset < 4 ? 1 : 0)
                    : $field['baseSessions'] + ($daySeed % 7);

                if ($sessions === 0) {
                    continue;
                }

                $errors = (int) round($sessions * $field['errRate']);
                $corrections = max(0, $errors - ($daySeed % 2));
                $histogram = $this->syntheticHistogram($bucketCount, $sessions, $field['dwellBucket']);
                $dwellMsTotal = $sessions * (($field['dwellBucket'] + 1) * 1850 + ($daySeed % 400));

                $scopeHash = FormFieldMetricDaily::computeScopeHash(
                    tenantId: $tenantId,
                    formKey: $formKey,
                    formVersion: 1,
                    fieldPath: $field['path'],
                    experimentKey: '',
                    variant: '',
                    date: $dateString,
                );

                FormFieldMetricDaily::query()->updateOrCreate(
                    ['scope_hash' => $scopeHash],
                    [
                        'tenant_id' => $tenantId,
                        'form_key' => $formKey,
                        'form_version' => 1,
                        'field_path' => $field['path'],
                        'experiment_key' => '',
                        'variant' => '',
                        'date' => $dateString,
                        'sessions' => $sessions,
                        'focus_count' => $sessions + ($daySeed % 5),
                        'changes' => max($sessions, $sessions + $corrections),
                        'errors_shown' => $errors,
                        'corrections' => $corrections,
                        'abandoned_here' => $isTinyCohort ? 0 : $field['abandoned'] + ($daySeed % 2),
                        'blank_on_submit' => $field['path'] === 'vat_number' ? 3 : 0,
                        'submitted_sessions' => max(0, $sessions - $field['abandoned']),
                        'dwell_ms_total' => $dwellMsTotal,
                        'dwell_histogram' => $histogram,
                        'error_rules' => $errors > 0 ? [$field['rule'] => $errors] : [],
                    ],
                );
                $fieldRows++;
            }

            // Whole-form + step funnel rows for baseline and experiment variants.
            $series = [
                ['experimentKey' => '', 'variant' => '', 'viewsBase' => 42, 'startRatio' => 0.84, 'submitRatio' => 0.62],
                ['experimentKey' => $experimentKey, 'variant' => 'control', 'viewsBase' => 36, 'startRatio' => 0.82, 'submitRatio' => 0.56],
                ['experimentKey' => $experimentKey, 'variant' => 'v2', 'viewsBase' => 36, 'startRatio' => 0.86, 'submitRatio' => 0.67],
            ];

            foreach ($series as $entry) {
                $views = $entry['viewsBase'] + ($daySeed % 9);
                $starts = min($views, max(0, (int) round($views * $entry['startRatio'])));
                $submissions = min($starts, max(0, (int) round($views * $entry['submitRatio'])));
                $totalDrop = $starts - $submissions;
                $durationBucket = $entry['variant'] === 'v2' ? 3 : 4;

                $formScopeHash = FormFunnelMetricDaily::computeScopeHash(
                    tenantId: $tenantId,
                    formKey: $formKey,
                    formVersion: 1,
                    experimentKey: $entry['experimentKey'],
                    variant: $entry['variant'],
                    step: FormFunnelMetricDaily::FORM_STEP,
                    date: $dateString,
                );

                FormFunnelMetricDaily::query()->updateOrCreate(
                    ['scope_hash' => $formScopeHash],
                    [
                        'tenant_id' => $tenantId,
                        'form_key' => $formKey,
                        'form_version' => 1,
                        'experiment_key' => $entry['experimentKey'],
                        'variant' => $entry['variant'],
                        'date' => $dateString,
                        'step' => FormFunnelMetricDaily::FORM_STEP,
                        'position' => 0,
                        'entered' => $views,
                        'completed' => $starts,
                        'dropped' => $submissions,
                        'duration_histogram' => $this->syntheticHistogram($bucketCount, max(1, $submissions), $durationBucket),
                    ],
                );
                $funnelRows++;

                $previousCompleted = $starts;
                foreach ($steps as $stepDef) {
                    $entered = $previousCompleted;
                    $targetCompleted = $stepDef['remainingDropRatio'] === 0.0
                        ? $submissions
                        : $submissions + (int) round($totalDrop * $stepDef['remainingDropRatio']);
                    $completed = max($submissions, min($entered, $targetCompleted));
                    $dropped = $entered - $completed;

                    $stepScopeHash = FormFunnelMetricDaily::computeScopeHash(
                        tenantId: $tenantId,
                        formKey: $formKey,
                        formVersion: 1,
                        experimentKey: $entry['experimentKey'],
                        variant: $entry['variant'],
                        step: $stepDef['step'],
                        date: $dateString,
                    );

                    FormFunnelMetricDaily::query()->updateOrCreate(
                        ['scope_hash' => $stepScopeHash],
                        [
                            'tenant_id' => $tenantId,
                            'form_key' => $formKey,
                            'form_version' => 1,
                            'experiment_key' => $entry['experimentKey'],
                            'variant' => $entry['variant'],
                            'date' => $dateString,
                            'step' => $stepDef['step'],
                            'position' => $stepDef['position'],
                            'entered' => $entered,
                            'completed' => $completed,
                            'dropped' => $dropped,
                            'duration_histogram' => $this->syntheticHistogram($bucketCount, max(1, $completed), min($bucketCount - 1, $stepDef['position'])),
                        ],
                    );
                    $funnelRows++;
                    $previousCompleted = $completed;
                }
            }
        }

        $this->info("Seeded {$fieldRows} field metric rows and {$funnelRows} funnel metric rows for [{$formKey}] (experiment: {$experimentKey}, days: {$days}).");

        return self::SUCCESS;
    }

    /**
     * @return list<int>
     */
    private function dwellBucketBounds(): array
    {
        $configured = config('form-builder.analytics.dwell_buckets_ms', HistogramEstimator::DEFAULT_BUCKETS_MS);
        if (! is_array($configured) || $configured === []) {
            return HistogramEstimator::DEFAULT_BUCKETS_MS;
        }

        $bounds = [];
        foreach ($configured as $entry) {
            if (is_int($entry) && $entry > 0) {
                $bounds[] = $entry;
            }
        }

        return $bounds !== [] ? $bounds : HistogramEstimator::DEFAULT_BUCKETS_MS;
    }

    /**
     * @return list<int>
     */
    private function syntheticHistogram(int $bucketCount, int $total, int $peakBucket): array
    {
        $histogram = array_fill(0, max(1, $bucketCount), 0);
        if ($total <= 0) {
            return $histogram;
        }

        $peak = max(0, min($bucketCount - 1, $peakBucket));
        $primary = (int) round($total * 0.55);
        $before = $peak > 0 ? (int) round($total * 0.25) : 0;
        $after = max(0, $total - $primary - $before);

        $histogram[$peak] += $primary;
        if ($peak > 0) {
            $histogram[$peak - 1] += $before;
        }
        $nextIndex = min($bucketCount - 1, $peak + 1);
        $histogram[$nextIndex] += $after;

        return $histogram;
    }

    private function deterministicFactor(string $seed): int
    {
        return abs(crc32($seed));
    }

    private function tableName(string $configKey, string $default): string
    {
        $value = config($configKey, $default);

        return is_string($value) && trim($value) !== '' ? trim($value) : $default;
    }
}
