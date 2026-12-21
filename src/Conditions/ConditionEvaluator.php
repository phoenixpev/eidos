<?php

declare(strict_types=1);

namespace Eidos\Forms\Conditions;

use Eidos\Forms\Enums\Operator;
use Eidos\Forms\Support\PathResolver;

final class ConditionEvaluator
{
    private const MAX_REGEX_LENGTH = 256;

    private const MAX_REGEX_SUBJECT_LENGTH = 16384;

    /**
     * Evaluate a Condition AST against root form state and optional repeater row frames.
     *
     * @param  Condition|array<string, mixed>|null  $condition
     * @param  array<string, mixed>  $state
     * @param  list<array<string, mixed>>  $frames  Outermost-to-innermost row frames (excluding root).
     * @param  array<string, mixed>  $variables  Computed variable values keyed without leading `$`.
     */
    public function evaluate(Condition|array|null $condition, array $state, array $frames = [], array $variables = []): bool
    {
        if ($condition === null) {
            return true;
        }

        if (is_array($condition)) {
            $condition = Condition::fromArray($condition);
        }

        if ($condition->combinator === 'and') {
            foreach ($condition->children as $child) {
                if (! $this->evaluate($child, $state, $frames, $variables)) {
                    return false;
                }
            }

            return true;
        }

        if ($condition->combinator === 'or') {
            foreach ($condition->children as $child) {
                if ($this->evaluate($child, $state, $frames, $variables)) {
                    return true;
                }
            }

            return false;
        }

        if ($condition->combinator === 'not') {
            $child = $condition->children[0] ?? null;

            return ! $this->evaluate($child, $state, $frames, $variables);
        }

        $operator = $condition->operator;
        $field = $condition->field;

        if ($operator === null || $field === null || $field === '') {
            return false;
        }

        if (preg_match('/^\$([A-Za-z_][A-Za-z0-9_]*)\z/', $field, $matches) === 1) {
            $actual = $variables[$matches[1]] ?? null;
        } else {
            $actual = PathResolver::resolve($state, $field, $frames);
        }
        $target = $condition->value;

        return match ($operator) {
            Operator::Equals => $this->valuesEqual($actual, $target),
            Operator::NotEquals => ! $this->valuesEqual($actual, $target),
            Operator::In => $this->evaluateIn($actual, $target),
            Operator::NotIn => ! $this->evaluateIn($actual, $target),
            Operator::Gt => $this->compareValues($actual, $target, static fn (int $cmp): bool => $cmp > 0),
            Operator::Gte => $this->compareValues($actual, $target, static fn (int $cmp): bool => $cmp >= 0),
            Operator::Lt => $this->compareValues($actual, $target, static fn (int $cmp): bool => $cmp < 0),
            Operator::Lte => $this->compareValues($actual, $target, static fn (int $cmp): bool => $cmp <= 0),
            Operator::Filled => ! $this->isEmpty($actual),
            Operator::Empty => $this->isEmpty($actual),
            Operator::IsTrue => in_array($actual, [true, 1, '1', 'true'], true),
            Operator::IsFalse => in_array($actual, [false, 0, '0', 'false', null], true),
            Operator::Contains => $this->evaluateContains($actual, $target),
            Operator::NotContains => ! $this->evaluateContains($actual, $target),
            Operator::StartsWith => is_string($actual) && is_string($target) && str_starts_with($actual, $target),
            Operator::EndsWith => is_string($actual) && is_string($target) && str_ends_with($actual, $target),
            Operator::Regex => $this->evaluateRegex($actual, $target),
        };
    }

    private function valuesEqual(mixed $a, mixed $b): bool
    {
        if ($a === null && $b === null) {
            return true;
        }

        if ($a === null || $b === null) {
            return false;
        }

        if (is_bool($a) || is_bool($b)) {
            return is_bool($a) && is_bool($b) && $a === $b;
        }

        if ($this->isFiniteNumber($a) && $this->isFiniteNumber($b)) {
            return (float) $a === (float) $b;
        }

        return $a === $b;
    }

    private function evaluateIn(mixed $actual, mixed $target): bool
    {
        if (! is_array($target) || is_array($actual)) {
            return false;
        }

        foreach ($target as $item) {
            if ($this->valuesEqual($actual, $item)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  callable(int): bool  $predicate
     */
    private function compareValues(mixed $actual, mixed $target, callable $predicate): bool
    {
        $cmp = $this->compare($actual, $target);

        return $cmp !== null && $predicate($cmp);
    }

    private function compare(mixed $actual, mixed $target): ?int
    {
        if ($this->isNumericComparable($actual) && $this->isNumericComparable($target)) {
            /** @var int|float|string $actual */
            /** @var int|float|string $target */
            return (float) $actual <=> (float) $target;
        }

        if ($this->isIsoDate($actual) && $this->isIsoDate($target)) {
            /** @var string $actual */
            /** @var string $target */
            return strcmp($actual, $target);
        }

        return null;
    }

    private function isEmpty(mixed $value): bool
    {
        if ($value === null) {
            return true;
        }

        if (is_string($value)) {
            return trim($value) === '';
        }

        if (is_array($value)) {
            return $value === [];
        }

        return false;
    }

    private function evaluateContains(mixed $actual, mixed $target): bool
    {
        if (is_array($actual)) {
            foreach ($actual as $item) {
                if ($this->valuesEqual($item, $target)) {
                    return true;
                }
            }

            return false;
        }

        if (is_string($actual) && is_string($target)) {
            return str_contains($actual, $target);
        }

        return false;
    }

    private function evaluateRegex(mixed $actual, mixed $target): bool
    {
        if (! is_string($actual) || ! is_string($target)) {
            return false;
        }

        if (strlen($target) > self::MAX_REGEX_LENGTH || strlen($actual) > self::MAX_REGEX_SUBJECT_LENGTH) {
            return false;
        }

        $escaped = preg_replace('/(?<!\\\\)\//', '\/', $target);
        if (! is_string($escaped)) {
            return false;
        }

        $pattern = '/'.$escaped.'/u';
        $matched = false;

        set_error_handler(static fn (): bool => true);
        try {
            $result = preg_match($pattern, $actual);
            if ($result === 1 && preg_last_error() === PREG_NO_ERROR) {
                $matched = true;
            }
        } finally {
            restore_error_handler();
        }

        return $matched;
    }

    private function isFiniteNumber(mixed $value): bool
    {
        return (is_int($value) || is_float($value)) && is_finite((float) $value);
    }

    private function isNumericComparable(mixed $value): bool
    {
        if (is_int($value) || is_float($value)) {
            return is_finite((float) $value);
        }

        if (is_string($value)) {
            $trimmed = trim($value);

            return $trimmed !== '' && is_numeric($trimmed) && is_finite((float) $trimmed);
        }

        return false;
    }

    private function isIsoDate(mixed $value): bool
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1;
    }
}
