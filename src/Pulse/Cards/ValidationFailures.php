<?php

declare(strict_types=1);

namespace Eidos\Forms\Pulse\Cards;

final class ValidationFailures
{
    public const COMPONENT = 'form-builder.pulse.validation-failures';

    public const VIEW = 'form-builder::pulse.validation-failures';

    public const MAX_ROWS = 10;

    /**
     * Format Pulse validation failure aggregate rows, bounded to top 10 by count descending.
     *
     * @param  iterable<int|string, object>  $aggregates
     * @return list<array{formKey: string, field: string, rule: string, count: int}>
     */
    public static function formatRows(iterable $aggregates): array
    {
        $rows = [];
        foreach ($aggregates as $entry) {
            $rawKey = property_exists($entry, 'key') && is_string($entry->key) ? $entry->key : '';
            $parts = explode('|', $rawKey, 3);
            $count = property_exists($entry, 'count') && is_numeric($entry->count) ? (int) $entry->count : 0;

            $rows[] = [
                'formKey' => $parts[0] !== '' ? $parts[0] : 'unknown',
                'field' => $parts[1] ?? 'unknown',
                'rule' => $parts[2] ?? 'unknown',
                'count' => max(0, $count),
            ];
        }

        usort(
            $rows,
            static fn (array $a, array $b): int => $b['count'] <=> $a['count'] ?: strcmp($a['formKey'], $b['formKey']),
        );

        return array_slice($rows, 0, self::MAX_ROWS);
    }
}
