<?php

declare(strict_types=1);

namespace Eidos\Forms\Conditions;

use Eidos\Forms\Enums\Operator;

/**
 * Helper passed to repeater quantifier closures (`any`, `all`, `none`, `count`).
 * Prefixes row-local field names with `$.`.
 */
final readonly class ConditionScope
{
    public function where(string $field, Operator|string $op, mixed $value = null, bool $ci = false): Condition
    {
        return Condition::where($this->path($field), $op, $value, $ci);
    }

    public function whereField(string $field, Operator|string $op, string $otherPath, bool $ci = false): Condition
    {
        return Condition::whereField($this->path($field), $op, $otherPath, $ci);
    }

    public function path(string $field): string
    {
        if (str_starts_with($field, '$.') || str_starts_with($field, '../') || str_starts_with($field, '$')) {
            return $field;
        }

        return '$.'.$field;
    }
}
