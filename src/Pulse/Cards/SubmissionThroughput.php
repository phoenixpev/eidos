<?php

declare(strict_types=1);

namespace Eidos\Forms\Pulse\Cards;

final class SubmissionThroughput
{
    public const COMPONENT = 'form-builder.pulse.submission-throughput';

    public const VIEW = 'form-builder::pulse.submission-throughput';

    public const MAX_ROWS = 10;

    /**
     * Combine submission and failure aggregates into bounded per-form throughput rows.
     *
     * @param  iterable<int|string, object>  $submissions
     * @param  iterable<int|string, object>  $failures
     * @return list<array{formKey: string, count: int, failed: int, failureRate: float, avgMs: int, maxMs: int}>
     */
    public static function formatRows(iterable $submissions, iterable $failures): array
    {
        /** @var array<string, int> $failureMap */
        $failureMap = [];
        foreach ($failures as $entry) {
            $key = property_exists($entry, 'key') && is_string($entry->key) ? $entry->key : '';
            if ($key === '') {
                continue;
            }
            $count = property_exists($entry, 'count') && is_numeric($entry->count) ? (int) $entry->count : 0;
            $failureMap[$key] = max(0, $count);
        }

        /** @var array<string, array{formKey: string, count: int, failed: int, failureRate: float, avgMs: int, maxMs: int}> $byForm */
        $byForm = [];
        foreach ($submissions as $entry) {
            $key = property_exists($entry, 'key') && is_string($entry->key) ? $entry->key : '';
            if ($key === '') {
                continue;
            }
            $count = property_exists($entry, 'count') && is_numeric($entry->count) ? max(0, (int) $entry->count) : 0;
            $avg = property_exists($entry, 'avg') && is_numeric($entry->avg) ? max(0, (int) round((float) $entry->avg)) : 0;
            $max = property_exists($entry, 'max') && is_numeric($entry->max) ? max(0, (int) round((float) $entry->max)) : 0;
            $failed = $failureMap[$key] ?? 0;
            $total = $count + $failed;

            $byForm[$key] = [
                'formKey' => $key,
                'count' => $count,
                'failed' => $failed,
                'failureRate' => $total > 0 ? round(($failed / $total) * 100, 1) : 0.0,
                'avgMs' => $avg,
                'maxMs' => $max,
            ];
        }

        foreach ($failureMap as $key => $failed) {
            if (! isset($byForm[$key])) {
                $byForm[$key] = [
                    'formKey' => $key,
                    'count' => 0,
                    'failed' => $failed,
                    'failureRate' => $failed > 0 ? 100.0 : 0.0,
                    'avgMs' => 0,
                    'maxMs' => 0,
                ];
            }
        }

        $rows = array_values($byForm);
        usort(
            $rows,
            static fn (array $a, array $b): int => ($b['count'] + $b['failed']) <=> ($a['count'] + $a['failed']) ?: strcmp($a['formKey'], $b['formKey']),
        );

        return array_slice($rows, 0, self::MAX_ROWS);
    }
}
