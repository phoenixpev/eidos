<?php

declare(strict_types=1);

namespace Eidos\Forms\Pulse\Cards;

final class BotVerdicts
{
    public const COMPONENT = 'form-builder.pulse.bot-verdicts';

    public const VIEW = 'form-builder::pulse.bot-verdicts';

    public const MAX_ROWS = 10;

    /**
     * Format verdict counts per detector/endpoint/decision plus score-bucket distribution.
     *
     * @param  iterable<int|string, object>  $verdicts
     * @param  iterable<int|string, object>  $scoreBuckets
     * @return array{
     *     verdicts: list<array{detector: string, endpoint: string, decision: string, count: int}>,
     *     buckets: list<array{detector: string, bucket: string, count: int}>,
     * }
     */
    public static function formatRows(iterable $verdicts, iterable $scoreBuckets = []): array
    {
        $verdictRows = [];
        foreach ($verdicts as $entry) {
            $rawKey = property_exists($entry, 'key') && is_string($entry->key) ? $entry->key : '';
            $parts = explode('|', $rawKey, 3);
            $count = property_exists($entry, 'count') && is_numeric($entry->count) ? max(0, (int) $entry->count) : 0;

            $verdictRows[] = [
                'detector' => $parts[0] !== '' ? $parts[0] : 'unknown',
                'endpoint' => $parts[1] ?? 'unknown',
                'decision' => $parts[2] ?? 'unknown',
                'count' => $count,
            ];
        }

        usort(
            $verdictRows,
            static fn (array $a, array $b): int => $b['count'] <=> $a['count'] ?: strcmp($a['detector'], $b['detector']),
        );

        $bucketRows = [];
        foreach ($scoreBuckets as $entry) {
            $rawKey = property_exists($entry, 'key') && is_string($entry->key) ? $entry->key : '';
            $parts = explode('|', $rawKey, 2);
            $count = property_exists($entry, 'count') && is_numeric($entry->count) ? max(0, (int) $entry->count) : 0;

            $bucketRows[] = [
                'detector' => $parts[0] !== '' ? $parts[0] : 'unknown',
                'bucket' => $parts[1] ?? 'unknown',
                'count' => $count,
            ];
        }

        usort(
            $bucketRows,
            static fn (array $a, array $b): int => strcmp($a['detector'], $b['detector']) ?: strcmp($a['bucket'], $b['bucket']),
        );

        return [
            'verdicts' => array_slice($verdictRows, 0, self::MAX_ROWS),
            'buckets' => array_slice($bucketRows, 0, self::MAX_ROWS),
        ];
    }
}
