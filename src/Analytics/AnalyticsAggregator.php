<?php

declare(strict_types=1);

namespace Eidos\Forms\Analytics;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Eidos\Forms\Enums\TelemetryEventType;
use Eidos\Forms\Events\Observability\AnalyticsAggregated;
use Eidos\Forms\Events\Observability\AnalyticsRawPurged;
use Eidos\Forms\Models\FormFieldMetricDaily;
use Eidos\Forms\Models\FormFunnelMetricDaily;
use Eidos\Forms\Observability\SpanAttributeSanitizer;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\ConnectionResolverInterface;
use InvalidArgumentException;

/**
 * Idempotent daily aggregator transforming raw `form_telemetry` rows into daily field
 * and funnel rollups keyed uniquely on `scope_hash`.
 *
 * Experiment exposure joins on `session_hash` using `event_type = 'experiment_exposed'`,
 * `field_path = $experimentKey`, `rule_name = $variant` — zero schema change to `form_telemetry`.
 */
final class AnalyticsAggregator
{
    private const UPSERT_CHUNK_SIZE = 500;

    private const READ_CHUNK_SIZE = 2000;

    private const PRUNE_CHUNK_SIZE = 500;

    private readonly Container $container;

    private readonly ConnectionResolverInterface $connections;

    public function __construct(
        ?ConnectionResolverInterface $connections = null,
        ?Container $container = null,
    ) {
        $this->container = $container ?? IlluminateContainer::getInstance();
        $this->connections = $connections ?? $this->container->make('db');
    }

    /**
     * Recompute and idempotently upsert daily aggregates for the given UTC calendar date.
     *
     * @return array{date: string, fieldRows: int, funnelRows: int}
     */
    public function aggregateDate(DateTimeInterface|string $date): array
    {
        $day = $this->parseUtcDate($date);
        $dateString = $day->format('Y-m-d');

        if (! $this->isEnabled()) {
            return ['date' => $dateString, 'fieldRows' => 0, 'funnelRows' => 0];
        }

        $start = $day->startOfDay()->toDateTimeString();
        $end = $day->addDay()->startOfDay()->toDateTimeString();

        $telemetryTable = $this->readStringConfig('form-builder.telemetry.table', 'form_telemetry');
        $bucketBounds = $this->readBucketBounds();
        $bucketCount = count($bucketBounds) + 1;
        $connection = $this->connections->connection();

        // Pass 1: stream only bot_flagged and experiment_exposed rows to build lightweight session maps.
        /** @var array<string, true> $botSessions */
        $botSessions = [];
        /** @var array<string, array<string, string>> $sessionExposures scope+sessionHash => [experimentKey => variant] */
        $sessionExposures = [];
        $lastMetaId = '';

        while (true) {
            $metaQuery = $connection
                ->table($telemetryTable)
                ->where('occurred_at', '>=', $start)
                ->where('occurred_at', '<', $end)
                ->whereIn('event_type', ['bot_flagged', TelemetryEventType::ExperimentExposed->value])
                ->orderBy('id')
                ->limit(self::READ_CHUNK_SIZE);

            if ($lastMetaId !== '') {
                $metaQuery->where('id', '>', $lastMetaId);
            }

            /** @var list<object> $metaRows */
            $metaRows = $metaQuery->get([
                'id',
                'tenant_id',
                'form_key',
                'form_version',
                'event_type',
                'field_path',
                'rule_name',
                'session_hash',
            ])->all();

            if ($metaRows === []) {
                break;
            }

            foreach ($metaRows as $row) {
                $lastMetaId = $this->requiredString($row, 'id');
                $tenantId = TenantContext::normalize($this->nullableString($row, 'tenant_id'));
                $formKey = $this->requiredString($row, 'form_key');
                $formVersion = max(1, $this->intValue($row, 'form_version', 1));
                $sessionHash = $this->nullableString($row, 'session_hash');
                if ($sessionHash === null || $sessionHash === '') {
                    continue;
                }

                $sessionKey = $this->sessionScopeKey($tenantId, $formKey, $formVersion, $sessionHash);
                $eventType = $this->requiredString($row, 'event_type');

                if ($eventType === 'bot_flagged') {
                    $botSessions[$sessionKey] = true;

                    continue;
                }

                if ($eventType === TelemetryEventType::ExperimentExposed->value) {
                    $experimentKey = $this->nullableString($row, 'field_path');
                    $variant = $this->nullableString($row, 'rule_name');
                    if ($experimentKey !== null && $experimentKey !== '' && $variant !== null && $variant !== '') {
                        $sessionExposures[$sessionKey][$experimentKey] = $variant;
                    }
                }
            }

            if (count($metaRows) < self::READ_CHUNK_SIZE) {
                break;
            }
        }

        // Pass 2: iterate distinct (tenant_id, form_key) pairs, streaming chunks of 2,000 and freeing buckets per form.
        /** @var list<object> $formPairs */
        $formPairs = $connection
            ->table($telemetryTable)
            ->select(['tenant_id', 'form_key'])
            ->distinct()
            ->where('occurred_at', '>=', $start)
            ->where('occurred_at', '<', $end)
            ->get()
            ->all();

        if ($formPairs === []) {
            $this->dispatchAggregated($dateString, 0, 0);

            return ['date' => $dateString, 'fieldRows' => 0, 'funnelRows' => 0];
        }

        $fieldTable = $this->readStringConfig('form-builder.analytics.field_metrics_table', 'form_field_metrics_daily');
        $funnelTable = $this->readStringConfig('form-builder.analytics.funnel_metrics_table', 'form_funnel_metrics_daily');
        $now = CarbonImmutable::now('UTC')->toDateTimeString();
        $totalFieldRows = 0;
        $totalFunnelRows = 0;

        foreach ($formPairs as $pair) {
            $pairTenantId = TenantContext::normalize($this->nullableString($pair, 'tenant_id'));
            $pairFormKey = $this->requiredString($pair, 'form_key');
            if ($pairFormKey === '') {
                continue;
            }

            /** @var array<string, array{
             *     tenant_id: string|null,
             *     form_key: string,
             *     form_version: int,
             *     field_path: string,
             *     experiment_key: string,
             *     variant: string,
             *     sessions: array<string, true>,
             *     focus_count: int,
             *     changes: int,
             *     errors_shown: int,
             *     corrections: int,
             *     abandoned_here: int,
             *     blank_sessions: array<string, true>,
             *     submitted_sessions: array<string, true>,
             *     dwell_ms_total: int,
             *     dwell_histogram: list<int>,
             *     error_rules: array<string, int>,
             * }> $fieldBuckets
             */
            $fieldBuckets = [];

            /** @var array<string, array{
             *     tenant_id: string|null,
             *     form_key: string,
             *     form_version: int,
             *     experiment_key: string,
             *     variant: string,
             *     step: string,
             *     position: int,
             *     entered: array<string, true>,
             *     completed: array<string, true>,
             *     dropped: array<string, true>,
             *     duration_histogram: list<int>,
             * }> $funnelBuckets
             */
            $funnelBuckets = [];

            /** @var array<string, array<string, int>> $stepPositions scopeKey => [step => position] */
            $stepPositions = [];
            /** @var array<string, array<string, true>> $submittedSessions scopeKey => [sessionToken => true] */
            $submittedSessions = [];
            $lastRowId = '';

            while (true) {
                $chunkQuery = $connection
                    ->table($telemetryTable)
                    ->where('occurred_at', '>=', $start)
                    ->where('occurred_at', '<', $end)
                    ->where('form_key', $pairFormKey)
                    ->whereNotIn('event_type', ['bot_flagged', TelemetryEventType::ExperimentExposed->value])
                    ->orderBy('id')
                    ->limit(self::READ_CHUNK_SIZE);

                if ($pairTenantId === null) {
                    $chunkQuery->whereNull('tenant_id');
                } else {
                    $chunkQuery->where('tenant_id', $pairTenantId);
                }

                if ($lastRowId !== '') {
                    $chunkQuery->where('id', '>', $lastRowId);
                }

                /** @var list<object> $rawRows */
                $rawRows = $chunkQuery->get([
                    'id',
                    'tenant_id',
                    'form_key',
                    'form_version',
                    'event_type',
                    'step_name',
                    'field_path',
                    'rule_name',
                    'duration_ms',
                    'session_hash',
                ])->all();

                if ($rawRows === []) {
                    break;
                }

                foreach ($rawRows as $row) {
                    $rowId = $this->requiredString($row, 'id');
                    $lastRowId = $rowId;
                    $tenantId = TenantContext::normalize($this->nullableString($row, 'tenant_id'));
                    $formKey = $this->requiredString($row, 'form_key');
                    if ($formKey === '') {
                        continue;
                    }
                    $formVersion = max(1, $this->intValue($row, 'form_version', 1));
                    $eventType = $this->requiredString($row, 'event_type');
                    if ($eventType === '') {
                        continue;
                    }

                    $rawSessionHash = $this->nullableString($row, 'session_hash');
                    $sessionKey = ($rawSessionHash !== null && $rawSessionHash !== '')
                        ? $this->sessionScopeKey($tenantId, $formKey, $formVersion, $rawSessionHash)
                        : null;

                    if ($sessionKey !== null && isset($botSessions[$sessionKey])) {
                        continue;
                    }

                    $sessionToken = ($rawSessionHash !== null && $rawSessionHash !== '')
                        ? $rawSessionHash
                        : 'row:'.$rowId;

                    $slices = [['', '']];
                    if ($sessionKey !== null && isset($sessionExposures[$sessionKey])) {
                        foreach ($sessionExposures[$sessionKey] as $experimentKey => $variant) {
                            $slices[] = [$experimentKey, $variant];
                        }
                    }

                    $stepName = $this->nullableString($row, 'step_name');
                    $rawFieldPath = $this->nullableString($row, 'field_path');
                    $fieldPath = $rawFieldPath !== null ? SpanAttributeSanitizer::normalizeFieldPath($rawFieldPath) : null;
                    $ruleName = $this->nullableString($row, 'rule_name');
                    $durationMs = $this->nullableInt($row, 'duration_ms');
                    $formScopeKey = ($tenantId ?? '').'|'.$formKey.'|'.$formVersion;

                    if ($eventType === TelemetryEventType::SubmitSucceeded->value || $eventType === TelemetryEventType::FormSubmitted->value) {
                        $submittedSessions[$formScopeKey][$sessionToken] = true;
                    }

                    foreach ($slices as [$experimentKey, $variant]) {
                        $sliceTag = $formScopeKey.'|'.$experimentKey.'|'.$variant;

                        // Whole-form funnel row (`entered` = views, `completed` = starts, `dropped` = submissions).
                        if (
                            $eventType === TelemetryEventType::FormViewed->value
                            || $eventType === TelemetryEventType::FormStarted->value
                            || $eventType === TelemetryEventType::SubmitSucceeded->value
                            || $eventType === TelemetryEventType::FormSubmitted->value
                        ) {
                            $formFunnelKey = $sliceTag.'|'.FormFunnelMetricDaily::FORM_STEP;
                            if (! isset($funnelBuckets[$formFunnelKey])) {
                                $funnelBuckets[$formFunnelKey] = [
                                    'tenant_id' => $tenantId,
                                    'form_key' => $formKey,
                                    'form_version' => $formVersion,
                                    'experiment_key' => $experimentKey,
                                    'variant' => $variant,
                                    'step' => FormFunnelMetricDaily::FORM_STEP,
                                    'position' => 0,
                                    'entered' => [],
                                    'completed' => [],
                                    'dropped' => [],
                                    'duration_histogram' => HistogramEstimator::empty($bucketBounds),
                                ];
                            }

                            if ($eventType === TelemetryEventType::FormViewed->value) {
                                $funnelBuckets[$formFunnelKey]['entered'][$sessionToken] = true;
                            } elseif ($eventType === TelemetryEventType::FormStarted->value) {
                                $funnelBuckets[$formFunnelKey]['completed'][$sessionToken] = true;
                            } else {
                                $funnelBuckets[$formFunnelKey]['dropped'][$sessionToken] = true;
                                if ($durationMs !== null && $durationMs >= 0) {
                                    $idx = HistogramEstimator::bucketIndex($durationMs, $bucketBounds);
                                    $funnelBuckets[$formFunnelKey]['duration_histogram'][$idx]++;
                                }
                            }
                        }

                        // Named step funnel rows.
                        if (
                            $stepName !== null
                            && $stepName !== ''
                            && $stepName !== FormFunnelMetricDaily::FORM_STEP
                            && (
                                $eventType === TelemetryEventType::StepViewed->value
                                || $eventType === TelemetryEventType::StepCompleted->value
                                || $eventType === TelemetryEventType::StepDropped->value
                            )
                        ) {
                            if (! isset($stepPositions[$formScopeKey][$stepName])) {
                                $stepPositions[$formScopeKey][$stepName] = count($stepPositions[$formScopeKey] ?? []) + 1;
                            }

                            $stepFunnelKey = $sliceTag.'|'.$stepName;
                            if (! isset($funnelBuckets[$stepFunnelKey])) {
                                $funnelBuckets[$stepFunnelKey] = [
                                    'tenant_id' => $tenantId,
                                    'form_key' => $formKey,
                                    'form_version' => $formVersion,
                                    'experiment_key' => $experimentKey,
                                    'variant' => $variant,
                                    'step' => $stepName,
                                    'position' => $stepPositions[$formScopeKey][$stepName],
                                    'entered' => [],
                                    'completed' => [],
                                    'dropped' => [],
                                    'duration_histogram' => HistogramEstimator::empty($bucketBounds),
                                ];
                            }

                            if ($eventType === TelemetryEventType::StepViewed->value) {
                                $funnelBuckets[$stepFunnelKey]['entered'][$sessionToken] = true;
                            } elseif ($eventType === TelemetryEventType::StepCompleted->value) {
                                $funnelBuckets[$stepFunnelKey]['entered'][$sessionToken] = true;
                                $funnelBuckets[$stepFunnelKey]['completed'][$sessionToken] = true;
                                if ($durationMs !== null && $durationMs >= 0) {
                                    $idx = HistogramEstimator::bucketIndex($durationMs, $bucketBounds);
                                    $funnelBuckets[$stepFunnelKey]['duration_histogram'][$idx]++;
                                }
                            } else {
                                $funnelBuckets[$stepFunnelKey]['entered'][$sessionToken] = true;
                                $funnelBuckets[$stepFunnelKey]['dropped'][$sessionToken] = true;
                            }
                        }

                        // Field metric rows.
                        if ($fieldPath !== null && $fieldPath !== '') {
                            $fieldBucketKey = $sliceTag.'|'.$fieldPath;
                            if (! isset($fieldBuckets[$fieldBucketKey])) {
                                $fieldBuckets[$fieldBucketKey] = [
                                    'tenant_id' => $tenantId,
                                    'form_key' => $formKey,
                                    'form_version' => $formVersion,
                                    'field_path' => $fieldPath,
                                    'experiment_key' => $experimentKey,
                                    'variant' => $variant,
                                    'sessions' => [],
                                    'focus_count' => 0,
                                    'changes' => 0,
                                    'errors_shown' => 0,
                                    'corrections' => 0,
                                    'abandoned_here' => 0,
                                    'blank_sessions' => [],
                                    'submitted_sessions' => [],
                                    'dwell_ms_total' => 0,
                                    'dwell_histogram' => HistogramEstimator::empty($bucketBounds),
                                    'error_rules' => [],
                                ];
                            }

                            switch ($eventType) {
                                case TelemetryEventType::FieldFocus->value:
                                    $fieldBuckets[$fieldBucketKey]['sessions'][$sessionToken] = true;
                                    $fieldBuckets[$fieldBucketKey]['focus_count']++;
                                    break;
                                case TelemetryEventType::FieldBlur->value:
                                    $fieldBuckets[$fieldBucketKey]['sessions'][$sessionToken] = true;
                                    if ($durationMs !== null && $durationMs >= 0) {
                                        $idx = HistogramEstimator::bucketIndex($durationMs, $bucketBounds);
                                        $fieldBuckets[$fieldBucketKey]['dwell_histogram'][$idx]++;
                                        // Exclude tab-left-open outliers (> 30 min) from dwell_ms_total.
                                        if ($durationMs <= HistogramEstimator::MAX_DWELL_MS) {
                                            $fieldBuckets[$fieldBucketKey]['dwell_ms_total'] += $durationMs;
                                        }
                                    }
                                    if ($ruleName === 'blank') {
                                        $fieldBuckets[$fieldBucketKey]['blank_sessions'][$sessionToken] = true;
                                    }
                                    break;
                                case TelemetryEventType::FieldChanged->value:
                                    $fieldBuckets[$fieldBucketKey]['sessions'][$sessionToken] = true;
                                    $fieldBuckets[$fieldBucketKey]['changes']++;
                                    unset($fieldBuckets[$fieldBucketKey]['blank_sessions'][$sessionToken]);
                                    break;
                                case TelemetryEventType::FieldErrorShown->value:
                                case TelemetryEventType::ValidationFailed->value:
                                    $fieldBuckets[$fieldBucketKey]['sessions'][$sessionToken] = true;
                                    $fieldBuckets[$fieldBucketKey]['errors_shown']++;
                                    $rule = ($ruleName !== null && $ruleName !== '') ? $ruleName : 'unknown';
                                    $fieldBuckets[$fieldBucketKey]['error_rules'][$rule] = ($fieldBuckets[$fieldBucketKey]['error_rules'][$rule] ?? 0) + 1;
                                    break;
                                case TelemetryEventType::FieldCorrected->value:
                                    $fieldBuckets[$fieldBucketKey]['sessions'][$sessionToken] = true;
                                    $fieldBuckets[$fieldBucketKey]['corrections']++;
                                    break;
                                case TelemetryEventType::FormAbandoned->value:
                                    $fieldBuckets[$fieldBucketKey]['sessions'][$sessionToken] = true;
                                    $fieldBuckets[$fieldBucketKey]['abandoned_here']++;
                                    break;
                            }
                        }
                    }
                }

                if (count($rawRows) < self::READ_CHUNK_SIZE) {
                    break;
                }
            }

            // Cross-join submitted sessions onto field buckets for this form.
            foreach ($fieldBuckets as &$bucket) {
                $formScopeKey = ($bucket['tenant_id'] ?? '').'|'.$bucket['form_key'].'|'.$bucket['form_version'];
                $submitted = $submittedSessions[$formScopeKey] ?? [];
                foreach (array_keys($bucket['sessions']) as $sessionToken) {
                    if (isset($submitted[$sessionToken])) {
                        $bucket['submitted_sessions'][$sessionToken] = true;
                    }
                }
            }
            unset($bucket);

            $fieldRows = [];
            foreach ($fieldBuckets as $bucket) {
                $scopeHash = FormFieldMetricDaily::computeScopeHash(
                    tenantId: $bucket['tenant_id'],
                    formKey: $bucket['form_key'],
                    formVersion: $bucket['form_version'],
                    fieldPath: $bucket['field_path'],
                    experimentKey: $bucket['experiment_key'],
                    variant: $bucket['variant'],
                    date: $dateString,
                );

                $histogram = array_pad(array_slice($bucket['dwell_histogram'], 0, $bucketCount), $bucketCount, 0);
                arsort($bucket['error_rules']);

                $fieldRows[] = [
                    'scope_hash' => $scopeHash,
                    'tenant_id' => $bucket['tenant_id'],
                    'form_key' => mb_substr($bucket['form_key'], 0, 150, 'UTF-8'),
                    'form_version' => $bucket['form_version'],
                    'field_path' => mb_substr($bucket['field_path'], 0, 255, 'UTF-8'),
                    'experiment_key' => mb_substr($bucket['experiment_key'], 0, 100, 'UTF-8'),
                    'variant' => mb_substr($bucket['variant'], 0, 100, 'UTF-8'),
                    'date' => $dateString,
                    'sessions' => count($bucket['sessions']),
                    'focus_count' => $bucket['focus_count'],
                    'changes' => $bucket['changes'],
                    'errors_shown' => $bucket['errors_shown'],
                    'corrections' => $bucket['corrections'],
                    'abandoned_here' => $bucket['abandoned_here'],
                    'blank_on_submit' => count(array_intersect_key($bucket['blank_sessions'], $bucket['submitted_sessions'])),
                    'submitted_sessions' => count($bucket['submitted_sessions']),
                    'dwell_ms_total' => $bucket['dwell_ms_total'],
                    'dwell_histogram' => json_encode($histogram, JSON_THROW_ON_ERROR),
                    'error_rules' => json_encode($bucket['error_rules'], JSON_THROW_ON_ERROR),
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            $funnelRows = [];
            foreach ($funnelBuckets as $bucket) {
                $scopeHash = FormFunnelMetricDaily::computeScopeHash(
                    tenantId: $bucket['tenant_id'],
                    formKey: $bucket['form_key'],
                    formVersion: $bucket['form_version'],
                    experimentKey: $bucket['experiment_key'],
                    variant: $bucket['variant'],
                    step: $bucket['step'],
                    date: $dateString,
                );

                $enteredCount = count($bucket['entered']);
                $completedCount = count($bucket['completed']);
                $droppedCount = $bucket['step'] === FormFunnelMetricDaily::FORM_STEP
                    ? count($bucket['dropped'])
                    : max(count($bucket['dropped']), max(0, $enteredCount - $completedCount));

                $histogram = array_pad(array_slice($bucket['duration_histogram'], 0, $bucketCount), $bucketCount, 0);

                $funnelRows[] = [
                    'scope_hash' => $scopeHash,
                    'tenant_id' => $bucket['tenant_id'],
                    'form_key' => mb_substr($bucket['form_key'], 0, 150, 'UTF-8'),
                    'form_version' => $bucket['form_version'],
                    'experiment_key' => mb_substr($bucket['experiment_key'], 0, 100, 'UTF-8'),
                    'variant' => mb_substr($bucket['variant'], 0, 100, 'UTF-8'),
                    'date' => $dateString,
                    'step' => mb_substr($bucket['step'], 0, 150, 'UTF-8'),
                    'position' => $bucket['position'],
                    'entered' => $enteredCount,
                    'completed' => $completedCount,
                    'dropped' => $droppedCount,
                    'duration_histogram' => json_encode($histogram, JSON_THROW_ON_ERROR),
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            $connection->transaction(function () use ($connection, $fieldRows, $funnelRows, $fieldTable, $funnelTable): void {
                foreach (array_chunk($fieldRows, self::UPSERT_CHUNK_SIZE) as $chunk) {
                    $connection->table($fieldTable)->upsert(
                        $chunk,
                        ['scope_hash'],
                        [
                            'sessions',
                            'focus_count',
                            'changes',
                            'errors_shown',
                            'corrections',
                            'abandoned_here',
                            'blank_on_submit',
                            'submitted_sessions',
                            'dwell_ms_total',
                            'dwell_histogram',
                            'error_rules',
                            'updated_at',
                        ],
                    );
                }

                foreach (array_chunk($funnelRows, self::UPSERT_CHUNK_SIZE) as $chunk) {
                    $connection->table($funnelTable)->upsert(
                        $chunk,
                        ['scope_hash'],
                        [
                            'position',
                            'entered',
                            'completed',
                            'dropped',
                            'duration_histogram',
                            'updated_at',
                        ],
                    );
                }
            });

            $totalFieldRows += count($fieldRows);
            $totalFunnelRows += count($funnelRows);

            // Free per-form buckets immediately to keep memory bounded across large installs.
            unset($fieldBuckets, $funnelBuckets, $stepPositions, $submittedSessions, $fieldRows, $funnelRows);
        }

        $this->dispatchAggregated($dateString, $totalFieldRows, $totalFunnelRows);

        return [
            'date' => $dateString,
            'fieldRows' => $totalFieldRows,
            'funnelRows' => $totalFunnelRows,
        ];
    }

    /**
     * Purge raw `form_telemetry` events older than configured `raw_retention_days` (default 14).
     */
    public function purgeRawEvents(?int $retentionDays = null): int
    {
        if (! $this->isEnabled()) {
            return 0;
        }

        $days = $retentionDays ?? $this->readIntConfig('form-builder.analytics.raw_retention_days', 14);
        $days = max(0, $days);
        $cutoff = CarbonImmutable::now('UTC')->subDays($days)->startOfDay();
        $cutoffString = $cutoff->toDateTimeString();
        $telemetryTable = $this->readStringConfig('form-builder.telemetry.table', 'form_telemetry');

        $deleted = 0;
        while (true) {
            /** @var list<string> $ids */
            $ids = $this->connections->connection()
                ->table($telemetryTable)
                ->where('occurred_at', '<', $cutoffString)
                ->limit(self::PRUNE_CHUNK_SIZE)
                ->pluck('id')
                ->filter(static fn (mixed $id): bool => is_string($id) && $id !== '')
                ->values()
                ->all();

            if ($ids === []) {
                break;
            }

            $chunkDeleted = $this->connections->connection()
                ->table($telemetryTable)
                ->whereIn('id', $ids)
                ->delete();

            $deleted += $chunkDeleted;
            if ($chunkDeleted === 0) {
                break;
            }
        }

        $this->dispatchPurged($deleted, $cutoff->format('Y-m-d'));

        return $deleted;
    }

    private function parseUtcDate(DateTimeInterface|string $date): CarbonImmutable
    {
        if ($date instanceof DateTimeInterface) {
            return CarbonImmutable::instance($date)->setTimezone('UTC')->startOfDay();
        }

        $trimmed = trim($date);
        if (preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $trimmed, $matches) !== 1) {
            throw new InvalidArgumentException("Invalid analytics aggregation date [{$trimmed}]; expected Y-m-d.");
        }

        if (! checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1])) {
            throw new InvalidArgumentException("Invalid calendar date [{$trimmed}].");
        }

        $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $trimmed, 'UTC');

        return $parsed instanceof CarbonImmutable
            ? $parsed
            : throw new InvalidArgumentException("Unable to parse date [{$trimmed}].");
    }

    private function sessionScopeKey(?string $tenantId, string $formKey, int $formVersion, string $sessionHash): string
    {
        return ($tenantId ?? '').'|'.$formKey.'|'.$formVersion.'|'.$sessionHash;
    }

    /**
     * @return list<int>
     */
    private function readBucketBounds(): array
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

    private function dispatchAggregated(string $date, int $fieldRows, int $funnelRows): void
    {
        if (! $this->container->bound('events')) {
            return;
        }

        $this->container->make('events')->dispatch(new AnalyticsAggregated($date, $fieldRows, $funnelRows));
    }

    private function dispatchPurged(int $deletedCount, string $cutoffDate): void
    {
        if (! $this->container->bound('events')) {
            return;
        }

        $this->container->make('events')->dispatch(new AnalyticsRawPurged($deletedCount, $cutoffDate));
    }

    private function requiredString(object $row, string $property): string
    {
        return $this->nullableString($row, $property) ?? '';
    }

    private function nullableString(object $row, string $property): ?string
    {
        if (! property_exists($row, $property)) {
            return null;
        }

        $value = $row->{$property};
        if ($value === null) {
            return null;
        }

        return is_string($value) ? $value : (is_scalar($value) ? (string) $value : null);
    }

    private function nullableInt(object $row, string $property): ?int
    {
        if (! property_exists($row, $property)) {
            return null;
        }

        $value = $row->{$property};
        if ($value === null) {
            return null;
        }

        return is_int($value) ? $value : (is_numeric($value) ? (int) $value : null);
    }

    private function intValue(object $row, string $property, int $default = 0): int
    {
        return $this->nullableInt($row, $property) ?? $default;
    }

    private function readStringConfig(string $key, string $default): string
    {
        $raw = $this->resolveConfig()?->get($key, $default);

        return is_string($raw) && trim($raw) !== '' ? trim($raw) : $default;
    }

    private function readIntConfig(string $key, int $default): int
    {
        $raw = $this->resolveConfig()?->get($key, $default);

        return is_int($raw) ? $raw : (is_numeric($raw) ? (int) $raw : $default);
    }

    private function resolveConfig(): ?ConfigRepository
    {
        if (! $this->container->bound('config')) {
            return null;
        }

        return $this->container->make('config');
    }

    private function isEnabled(): bool
    {
        return $this->resolveConfig()?->get('form-builder.analytics.enabled', false) === true;
    }
}
