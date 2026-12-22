<?php

declare(strict_types=1);

namespace Eidos\Forms\Reporting;

use Eidos\Forms\Engine\Numbers;
use Eidos\Forms\Engine\Values;

final class Likert
{
    /**
     * @param  iterable<mixed>  $values
     */
    public static function summary(iterable $values, ReportingMeta $meta): LikertSummary
    {
        $min = $meta->min;
        $max = $meta->max;

        /** @var array<int, int> $distribution */
        $distribution = [];
        for ($i = $min; $i <= $max; $i++) {
            $distribution[$i] = 0;
        }

        /** @var list<int> $scored */
        $scored = [];
        $excludedCount = 0;

        foreach ($values as $value) {
            if ($value === null || $value === '' || self::isExcluded($value, $meta->exclude)) {
                $excludedCount++;

                continue;
            }

            $number = Values::toNumber($value);
            if ($number === null || floor($number) !== $number) {
                continue;
            }

            $int = (int) $number;
            if ($int < $min || $int > $max) {
                continue;
            }

            $effective = $meta->reverseScored ? ($min + $max - $int) : $int;
            $scored[] = $effective;
            $distribution[$effective] = ($distribution[$effective] ?? 0) + 1;
        }

        $n = count($scored);
        if ($n === 0) {
            return new LikertSummary(
                n: 0,
                mean: null,
                median: null,
                distribution: $distribution,
                topBox: null,
                bottomBox: null,
                excludedCount: $excludedCount,
            );
        }

        sort($scored);
        $mean = Numbers::round(array_sum($scored) / $n, 2);

        $mid = intdiv($n, 2);
        $median = $n % 2 === 1
            ? (float) $scored[$mid]
            : Numbers::round(($scored[$mid - 1] + $scored[$mid]) / 2.0, 2);

        $span = $max - $min + 1;
        $boxSize = $span >= 7 ? 3 : ($span >= 4 ? 2 : 1);
        $topThreshold = $max - $boxSize + 1;
        $bottomThreshold = $min + $boxSize - 1;

        $topCount = 0;
        $bottomCount = 0;
        foreach ($scored as $score) {
            if ($score >= $topThreshold) {
                $topCount++;
            }
            if ($score <= $bottomThreshold) {
                $bottomCount++;
            }
        }

        return new LikertSummary(
            n: $n,
            mean: $mean,
            median: $median,
            distribution: $distribution,
            topBox: Numbers::round(($topCount / $n) * 100.0, 1),
            bottomBox: Numbers::round(($bottomCount / $n) * 100.0, 1),
            excludedCount: $excludedCount,
        );
    }

    /**
     * @param  list<string|int>  $exclude
     */
    private static function isExcluded(mixed $value, array $exclude): bool
    {
        foreach ($exclude as $entry) {
            if ($value === $entry) {
                return true;
            }
            if ((is_string($value) || is_int($value)) && (string) $value === (string) $entry) {
                return true;
            }
        }

        return false;
    }
}
