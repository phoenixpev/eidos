<?php

declare(strict_types=1);

namespace Eidos\Forms\Reporting;

use Eidos\Forms\Engine\Numbers;
use Eidos\Forms\Engine\Values;

final class Ces
{
    /**
     * Mean of valid 1-7 Customer Effort Score responses, rounded to 2 decimals.
     *
     * @param  iterable<mixed>  $values
     */
    public static function mean(iterable $values): ?float
    {
        $total = 0;
        $sum = 0;

        foreach ($values as $value) {
            if ($value === null || $value === '' || $value === 'n/a') {
                continue;
            }

            $number = Values::toNumber($value);
            if ($number === null || floor($number) !== $number || $number < 1.0 || $number > 7.0) {
                continue;
            }

            $total++;
            $sum += (int) $number;
        }

        if ($total === 0) {
            return null;
        }

        return Numbers::round($sum / $total, 2);
    }
}
