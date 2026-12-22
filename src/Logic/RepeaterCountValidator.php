<?php

declare(strict_types=1);

namespace Eidos\Forms\Logic;

use Eidos\Forms\Engine\Values;

/**
 * Computes and validates repeater row count against `countFrom` source field (E10 §7).
 */
final class RepeaterCountValidator
{
    /**
     * Target count = clamp(floor(toNumber(effective(source))), minItems, maxItems).
     * Non-numeric, null, or negative source gives minItems.
     */
    public function targetCount(mixed $effectiveSource, ?int $minItems = 0, ?int $maxItems = null): int
    {
        $min = max(0, $minItems ?? 0);
        $num = Values::toNumber($effectiveSource);

        if ($num === null || $num < 0.0) {
            return $min;
        }

        $target = (int) floor($num);
        if ($target < $min) {
            return $min;
        }

        if ($maxItems !== null && $target > $maxItems) {
            return max($min, $maxItems);
        }

        return $target;
    }

    /**
     * Return a composite validation error message key & params when row count diverges from target,
     * or null when valid.
     *
     * @param  list<mixed>|null  $rows
     * @return array{messageKey: string, expected: int, actual: int}|null
     */
    public function validate(mixed $rows, mixed $effectiveSource, ?int $minItems = 0, ?int $maxItems = null): ?array
    {
        $expected = $this->targetCount($effectiveSource, $minItems, $maxItems);
        $actual = is_array($rows) && array_is_list($rows) ? count($rows) : 0;

        if ($actual !== $expected) {
            return [
                'messageKey' => 'form-builder::logic.repeater_count_mismatch',
                'expected' => $expected,
                'actual' => $actual,
            ];
        }

        return null;
    }
}
