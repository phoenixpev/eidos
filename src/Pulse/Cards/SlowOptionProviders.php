<?php

declare(strict_types=1);

namespace Eidos\Forms\Pulse\Cards;

final class SlowOptionProviders
{
    public const COMPONENT = 'form-builder.pulse.slow-option-providers';

    public const VIEW = 'form-builder::pulse.slow-option-providers';

    public const MAX_ROWS = 10;

    /**
     * Format Pulse aggregate rows for display, bounded to top 10 by avg/max descending.
     *
     * @param  iterable<int|string, object>  $aggregates
     * @return list<array{provider: string, target: string, avgMs: int, maxMs: int, count: int}>
     */
    public static function formatRows(iterable $aggregates): array
    {
        $rows = [];
        foreach ($aggregates as $entry) {
            $rawKey = property_exists($entry, 'key') && is_string($entry->key) ? $entry->key : '';
            $parts = explode('|', $rawKey, 2);
            $provider = $parts[0] !== '' ? $parts[0] : 'unknown';
            $target = $parts[1] ?? '';

            $avg = property_exists($entry, 'avg') && is_numeric($entry->avg) ? (int) round((float) $entry->avg) : 0;
            $max = property_exists($entry, 'max') && is_numeric($entry->max) ? (int) round((float) $entry->max) : 0;
            $count = property_exists($entry, 'count') && is_numeric($entry->count) ? (int) $entry->count : 0;

            $rows[] = [
                'provider' => $provider,
                'target' => $target,
                'avgMs' => max(0, $avg),
                'maxMs' => max(0, $max),
                'count' => max(0, $count),
            ];
        }

        usort(
            $rows,
            static fn (array $a, array $b): int => $b['avgMs'] <=> $a['avgMs'] ?: $b['maxMs'] <=> $a['maxMs'] ?: $b['count'] <=> $a['count'],
        );

        return array_slice($rows, 0, self::MAX_ROWS);
    }
}
