<?php

declare(strict_types=1);

namespace Eidos\Forms\Reporting;

use Eidos\Forms\Engine\Numbers;
use Eidos\Forms\Engine\Values;

final class Csat
{
    /**
     * Percentage of valid 1-5 responses that are satisfied (4 or 5), rounded to 1 decimal.
     *
     * @param  iterable<mixed>  $values
     */
    public static function score(iterable $values): ?float
    {
        $total = 0;
        $satisfied = 0;

        foreach ($values as $value) {
            if ($value === null || $value === '' || $value === 'n/a') {
                continue;
            }

            $number = Values::toNumber($value);
            if ($number === null || floor($number) !== $number || $number < 1.0 || $number > 5.0) {
                continue;
            }

            $total++;
            if ((int) $number >= 4) {
                $satisfied++;
            }
        }

        if ($total === 0) {
            return null;
        }

        return Numbers::round(($satisfied / $total) * 100.0, 1);
    }
}
