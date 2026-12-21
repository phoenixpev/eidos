<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Telemetry;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Eidos\Forms\Contracts\TelemetryDriverContract;
use Eidos\Forms\Enums\TelemetryEventType;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;

final class DatabaseTelemetryDriver implements TelemetryDriverContract
{
    private const MAX_VALIDATION_FAILURES = 20;

    private const MAX_STEP_DROP_OFFS = 100;

    private const PRUNE_BATCH_SIZE = 500;

    public function __construct(
        private readonly ConnectionResolverInterface $connections,
        private readonly string $table = 'form_telemetry',
    ) {}

    public function record(TelemetryEvent $event): void
    {
        $this->table()->insert($this->formatEventRow($event));
    }

    /**
     * Persist multiple telemetry events using chunked bulk inserts.
     *
     * @param  list<TelemetryEvent>  $events
     */
    public function recordMany(array $events): void
    {
        if ($events === []) {
            return;
        }

        $rows = [];
        foreach ($events as $event) {
            $rows[] = $this->formatEventRow($event);
        }

        foreach (array_chunk($rows, self::PRUNE_BATCH_SIZE) as $chunk) {
            $this->table()->insert($chunk);
        }
    }

    /**
     * @return array{
     *     counts: array<string, int>,
     *     avgDurationMs: float|null,
     *     stepDropOffs: array<string, int>,
     *     topValidationFailures: list<array{fieldPath: string, ruleName: string, count: int}>
     * }
     *
     * @throws InvalidTenantContextException
     */
    public function summarize(string $formKey, ?string $tenantId = null, ?DateTimeInterface $since = null): array
    {
        $normalizedTenantId = TenantContext::normalize($tenantId);

        $countRows = $this->scopedQuery($formKey, $normalizedTenantId, $since)
            ->whereIn('event_type', array_column(TelemetryEventType::cases(), 'value'))
            ->select('event_type')
            ->selectRaw('COUNT(*) as aggregate_count')
            ->groupBy('event_type')
            ->get();

        /** @var array<string, int> $counts */
        $counts = [];
        foreach ($countRows as $row) {
            $eventType = $this->stringProperty($row, 'event_type');
            if ($eventType !== null && $eventType !== '') {
                $counts[$eventType] = $this->intProperty($row, 'aggregate_count');
            }
        }

        $rawAvgDuration = $this->scopedQuery($formKey, $normalizedTenantId, $since)
            ->where('event_type', TelemetryEventType::FormSubmitted->value)
            ->whereNotNull('duration_ms')
            ->avg('duration_ms');

        $avgDurationMs = is_numeric($rawAvgDuration) ? (float) $rawAvgDuration : null;

        $stepDropOffRows = $this->scopedQuery($formKey, $normalizedTenantId, $since)
            ->where('event_type', TelemetryEventType::StepDropped->value)
            ->whereNotNull('step_name')
            ->select('step_name')
            ->selectRaw('COUNT(*) as aggregate_count')
            ->groupBy('step_name')
            ->orderByDesc('aggregate_count')
            ->orderBy('step_name')
            ->limit(self::MAX_STEP_DROP_OFFS)
            ->get();

        /** @var array<string, int> $stepDropOffs */
        $stepDropOffs = [];
        foreach ($stepDropOffRows as $row) {
            $stepName = $this->stringProperty($row, 'step_name');
            if ($stepName !== null && $stepName !== '') {
                $stepDropOffs[$stepName] = $this->intProperty($row, 'aggregate_count');
            }
        }

        $validationFailureRows = $this->scopedQuery($formKey, $normalizedTenantId, $since)
            ->where('event_type', TelemetryEventType::ValidationFailed->value)
            ->whereNotNull('field_path')
            ->select(['field_path', 'rule_name'])
            ->selectRaw('COUNT(*) as aggregate_count')
            ->groupBy(['field_path', 'rule_name'])
            ->orderByDesc('aggregate_count')
            ->orderBy('field_path')
            ->orderBy('rule_name')
            ->limit(self::MAX_VALIDATION_FAILURES)
            ->get();

        /** @var list<array{fieldPath: string, ruleName: string, count: int}> $topValidationFailures */
        $topValidationFailures = [];
        foreach ($validationFailureRows as $row) {
            $fieldPath = $this->stringProperty($row, 'field_path');
            $rawRuleName = $this->stringProperty($row, 'rule_name');
            $ruleName = $rawRuleName !== null && $rawRuleName !== '' ? $rawRuleName : 'unknown';

            if ($fieldPath !== null && $fieldPath !== '') {
                $topValidationFailures[] = [
                    'fieldPath' => $fieldPath,
                    'ruleName' => $ruleName,
                    'count' => $this->intProperty($row, 'aggregate_count'),
                ];
            }
        }

        return [
            'counts' => $counts,
            'avgDurationMs' => $avgDurationMs,
            'stepDropOffs' => $stepDropOffs,
            'topValidationFailures' => $topValidationFailures,
        ];
    }

    public function pruneOlderThan(int $days, ?int $maxBatches = null): int
    {
        if ($maxBatches !== null && $maxBatches < 1) {
            return 0;
        }

        $cutoff = CarbonImmutable::now('UTC')
            ->subDays(max(0, $days))
            ->toDateTimeString();

        $totalDeleted = 0;
        $batches = 0;

        while ($maxBatches === null || $batches < $maxBatches) {
            /** @var list<string> $ids */
            $ids = $this->table()
                ->where('occurred_at', '<', $cutoff)
                ->limit(self::PRUNE_BATCH_SIZE)
                ->pluck('id')
                ->filter(static fn (mixed $id): bool => is_string($id) && $id !== '')
                ->values()
                ->all();

            if ($ids === []) {
                break;
            }

            $deleted = $this->table()
                ->whereIn('id', $ids)
                ->delete();

            $totalDeleted += $deleted;
            $batches++;

            if ($deleted === 0) {
                break;
            }
        }

        return $totalDeleted;
    }

    /**
     * @return array{
     *     id: string,
     *     tenant_id: string|null,
     *     form_key: string,
     *     form_version: int,
     *     event_type: string,
     *     step_name: string|null,
     *     field_path: string|null,
     *     rule_name: string|null,
     *     duration_ms: int|null,
     *     session_hash: string|null,
     *     occurred_at: string,
     * }
     */
    private function formatEventRow(TelemetryEvent $event): array
    {
        return [
            'id' => Str::orderedUuid()->toString(),
            'tenant_id' => $event->tenantId,
            'form_key' => $event->formKey,
            'form_version' => $event->formVersion,
            'event_type' => $event->eventType->value,
            'step_name' => $event->stepName,
            'field_path' => $event->fieldPath,
            'rule_name' => $event->ruleName,
            'duration_ms' => $event->durationMs,
            'session_hash' => $event->sessionHash,
            'occurred_at' => CarbonImmutable::instance($event->occurredAt)
                ->setTimezone('UTC')
                ->toDateTimeString(),
        ];
    }

    private function table(): Builder
    {
        return $this->connections->connection()->table($this->table);
    }

    private function scopedQuery(string $formKey, ?string $normalizedTenantId, ?DateTimeInterface $since): Builder
    {
        $query = $this->table();

        if ($normalizedTenantId === null) {
            $query->whereNull('tenant_id');
        } else {
            $query->where('tenant_id', $normalizedTenantId);
        }

        $query->where('form_key', $formKey);

        if ($since !== null) {
            $query->where(
                'occurred_at',
                '>=',
                CarbonImmutable::instance($since)->setTimezone('UTC')->toDateTimeString(),
            );
        }

        return $query;
    }

    private function stringProperty(object $row, string $property): ?string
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

    private function intProperty(object $row, string $property): int
    {
        if (! property_exists($row, $property)) {
            return 0;
        }

        $value = $row->{$property};

        return is_int($value) ? $value : (is_numeric($value) ? (int) $value : 0);
    }
}
