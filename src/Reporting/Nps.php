<?php

declare(strict_types=1);

namespace Eidos\Forms\Reporting;

use Eidos\Forms\Engine\Numbers;
use Eidos\Forms\Engine\Values;

final class Nps
{
    /**
     * @param  iterable<mixed>  $values
     */
    public static function score(iterable $values): ?float
    {
        return self::breakdown($values)->score;
    }

    /**
     * @param  iterable<mixed>  $values
     */
    public static function breakdown(iterable $values): NpsBreakdown
    {
        $promoters = 0;
        $passives = 0;
        $detractors = 0;
        $excluded = 0;

        foreach ($values as $value) {
            if ($value === null || $value === '' || $value === 'n/a') {
                $excluded++;

                continue;
            }

            $number = Values::toNumber($value);
            if ($number === null || floor($number) !== $number || $number < 0.0 || $number > 10.0) {
                continue;
            }

            $int = (int) $number;
            if ($int >= 9) {
                $promoters++;
            } elseif ($int >= 7) {
                $passives++;
            } else {
                $detractors++;
            }
        }

        $total = $promoters + $passives + $detractors;
        $score = $total > 0
            ? Numbers::round((($promoters - $detractors) / $total) * 100.0, 1)
            : null;

        return new NpsBreakdown(
            total: $total,
            promoters: $promoters,
            passives: $passives,
            detractors: $detractors,
            score: $score,
            excludedCount: $excluded,
        );
    }
}
