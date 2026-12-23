<?php

declare(strict_types=1);

namespace Eidos\Forms\Analytics;

final class HistogramEstimator
{
    /** @var list<int> */
    public const DEFAULT_BUCKETS_MS = [1000, 3000, 10000, 30000, 60000, 180000];

    public const MAX_DWELL_MS = 1_800_000;

    /**
     * Return bucket index for a duration value; the overflow bucket sits at `count($upperBounds)`.
     *
     * @param  list<int>  $upperBounds
     */
    public static function bucketIndex(int $durationMs, array $upperBounds): int
    {
        $clamped = max(0, min(self::MAX_DWELL_MS, $durationMs));
        if ($durationMs > self::MAX_DWELL_MS) {
            return count($upperBounds);
        }

        foreach ($upperBounds as $index => $upperBound) {
            if ($clamped <= $upperBound) {
                return $index;
            }
        }

        return count($upperBounds);
    }

    /**
     * @param  list<int>  $upperBounds
     * @return list<int>
     */
    public static function empty(array $upperBounds): array
    {
        return array_fill(0, count($upperBounds) + 1, 0);
    }

    /**
     * Sum two histograms element-wise.
     *
     * @param  list<int>  $a
     * @param  list<int>  $b
     * @return list<int>
     */
    public static function merge(array $a, array $b, int $expectedLength): array
    {
        $result = array_fill(0, $expectedLength, 0);
        for ($i = 0; $i < $expectedLength; $i++) {
            $result[$i] = max(0, (int) ($a[$i] ?? 0)) + max(0, (int) ($b[$i] ?? 0));
        }

        return $result;
    }

    /**
     * Estimate a percentile (e.g. 0.5 for median, 0.9 for p90) using linear interpolation within the bucket.
     *
     * @param  list<int>  $counts
     * @param  list<int>  $upperBounds
     */
    public static function percentile(array $counts, array $upperBounds, float $quantile): ?float
    {
        $total = 0;
        foreach ($counts as $count) {
            $total += max(0, $count);
        }

        if ($total === 0) {
            return null;
        }

        $q = max(0.0, min(1.0, $quantile));
        $target = $total * $q;
        $cumulative = 0;
        $lowerBound = 0.0;
        $bucketCountTotal = count($upperBounds) + 1;

        for ($i = 0; $i < $bucketCountTotal; $i++) {
            $count = max(0, (int) ($counts[$i] ?? 0));
            $upperBound = $i < count($upperBounds)
                ? (float) $upperBounds[$i]
                : (float) max($lowerBound, self::MAX_DWELL_MS);

            if ($cumulative + $count >= $target && $count > 0) {
                $fraction = ($target - $cumulative) / $count;

                return round($lowerBound + ($fraction * ($upperBound - $lowerBound)), 1);
            }

            $cumulative += $count;
            $lowerBound = $upperBound;
        }

        return $upperBounds !== [] ? (float) end($upperBounds) : null;
    }
}
