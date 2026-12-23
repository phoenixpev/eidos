<?php

declare(strict_types=1);

namespace Eidos\Forms\Conditions;

use Eidos\Forms\Engine\Dates;
use Eidos\Forms\Engine\EvaluationContext;
use Eidos\Forms\Engine\PortableRegex;
use Eidos\Forms\Engine\Values;
use Eidos\Forms\Enums\Operator;
use Eidos\Forms\Support\PathResolver;
use stdClass;

/**
 * Dual-version Condition evaluator (Approved Default #1):
 * - Legacy raw-array 4-arg call `evaluate($ast, $state, $frames, $variables)` preserves exact v0.3.0 v1 semantics.
 * - E10 Engine v2 call `evaluate($ast, $evaluationContext)` applies full normative E10 semantics.
 */
final class ConditionEvaluator
{
    private const MAX_REGEX_LENGTH = 256;

    private const MAX_REGEX_SUBJECT_LENGTH = 16384;

    /**
     * Evaluate a Condition AST against either legacy v1 root state array or an Engine v2 EvaluationContext.
     *
     * @param  Condition|array<string, mixed>|null  $condition
     * @param  array<string, mixed>|EvaluationContext  $state
     * @param  list<array<string, mixed>>  $frames  Outermost-to-innermost row frames (legacy v1 only).
     * @param  array<string, mixed>  $variables  Computed variable values keyed without leading `$` (legacy v1 only).
     */
    public function evaluate(
        Condition|array|null $condition,
        array|EvaluationContext $state,
        array $frames = [],
        array $variables = [],
    ): bool {
        if ($condition === null) {
            return true;
        }

        if ($state instanceof EvaluationContext) {
            return $this->evaluateV2($condition, $state);
        }

        if (is_array($condition)) {
            $condition = Condition::fromArray($condition);
        }

        return $this->evaluateV1($condition, $state, $frames, $variables);
    }

    /**
     * Explicit Engine v2 entry point.
     *
     * @param  Condition|array<string, mixed>|null  $condition
     */
    public function evaluateV2(Condition|array|null $condition, EvaluationContext $context): bool
    {
        if ($condition === null) {
            return true;
        }

        if (is_array($condition)) {
            $condition = Condition::fromArray($condition);
        }

        if ($condition->combinator === 'and') {
            foreach ($condition->children as $child) {
                if (! $this->evaluateV2($child, $context)) {
                    return false;
                }
            }

            return true;
        }

        if ($condition->combinator === 'or') {
            foreach ($condition->children as $child) {
                if ($this->evaluateV2($child, $context)) {
                    return true;
                }
            }

            return false;
        }

        if ($condition->combinator === 'not') {
            $child = $condition->children[0] ?? null;

            return ! $this->evaluateV2($child, $context);
        }

        if ($condition->combinator === 'const') {
            return $condition->constValue ?? false;
        }

        if ($condition->combinator === 'server') {
            return $context->resolveServerFlag($condition->serverKey ?? '');
        }

        if (
            $condition->combinator === 'any'
            || $condition->combinator === 'all'
            || $condition->combinator === 'none'
            || $condition->combinator === 'count'
        ) {
            return $this->evaluateQuantifier($condition, $context);
        }

        $operator = $condition->operator;
        $field = $condition->field;

        if ($operator === null || $field === null || $field === '') {
            return false;
        }

        $actual = $context->resolveEffectiveValue($field);
        $target = $condition->valueField !== null
            ? $context->resolveEffectiveValue($condition->valueField)
            : $condition->value;
        $ci = $condition->ci;

        return match ($operator) {
            Operator::Equals => Values::eq($actual, $target, $ci),
            Operator::NotEquals => ! Values::eq($actual, $target, $ci),
            Operator::In => $this->evaluateInV2($actual, $target, $ci),
            Operator::NotIn => ! $this->evaluateInV2($actual, $target, $ci),
            Operator::Gt => $this->compareNumericOrDateV2($actual, $target, $context, static fn (int $c): bool => $c > 0),
            Operator::Gte => $this->compareNumericOrDateV2($actual, $target, $context, static fn (int $c): bool => $c >= 0),
            Operator::Lt => $this->compareNumericOrDateV2($actual, $target, $context, static fn (int $c): bool => $c < 0),
            Operator::Lte => $this->compareNumericOrDateV2($actual, $target, $context, static fn (int $c): bool => $c <= 0),
            Operator::Filled => ! Values::isBlank($actual),
            Operator::Empty => Values::isBlank($actual),
            Operator::IsTrue => Values::toBool($actual) === true,
            Operator::IsFalse => Values::toBool($actual) === false,
            Operator::Contains => $this->evaluateContainsV2($actual, $target, $ci),
            Operator::NotContains => ! $this->evaluateContainsV2($actual, $target, $ci),
            Operator::StartsWith => $this->evaluateAffixV2($actual, $target, $ci, startsWith: true),
            Operator::EndsWith => $this->evaluateAffixV2($actual, $target, $ci, startsWith: false),
            Operator::Regex => $this->evaluateRegexV2($actual, $target, $condition->flags ?? '', $context),
            Operator::Before => $this->compareDatesV2($actual, $target, $context, static fn (int $c): bool => $c < 0),
            Operator::After => $this->compareDatesV2($actual, $target, $context, static fn (int $c): bool => $c > 0),
            Operator::OnOrBefore => $this->compareDatesV2($actual, $target, $context, static fn (int $c): bool => $c <= 0),
            Operator::OnOrAfter => $this->compareDatesV2($actual, $target, $context, static fn (int $c): bool => $c >= 0),
            Operator::WithinLastDays => $this->evaluateWindowDays($actual, $target, $context, future: false),
            Operator::WithinNextDays => $this->evaluateWindowDays($actual, $target, $context, future: true),
            Operator::Between => $this->evaluateBetweenV2($actual, $target, $context),
            Operator::LengthEq => $this->compareLengthV2($actual, $target, static fn (int $c): bool => $c === 0),
            Operator::LengthGt => $this->compareLengthV2($actual, $target, static fn (int $c): bool => $c > 0),
            Operator::LengthGte => $this->compareLengthV2($actual, $target, static fn (int $c): bool => $c >= 0),
            Operator::LengthLt => $this->compareLengthV2($actual, $target, static fn (int $c): bool => $c < 0),
            Operator::LengthLte => $this->compareLengthV2($actual, $target, static fn (int $c): bool => $c <= 0),
        };
    }

    /**
     * Legacy v0.3.0 v1 evaluator — preserved unmodified in behavior for baseline parity fixtures.
     *
     * @param  array<string, mixed>  $state
     * @param  list<array<string, mixed>>  $frames
     * @param  array<string, mixed>  $variables
     */
    private function evaluateV1(Condition $condition, array $state, array $frames, array $variables): bool
    {
        if ($condition->combinator === 'and') {
            foreach ($condition->children as $child) {
                if (! $this->evaluateV1($child, $state, $frames, $variables)) {
                    return false;
                }
            }

            return true;
        }

        if ($condition->combinator === 'or') {
            foreach ($condition->children as $child) {
                if ($this->evaluateV1($child, $state, $frames, $variables)) {
                    return true;
                }
            }

            return false;
        }

        if ($condition->combinator === 'not') {
            $child = $condition->children[0] ?? null;

            return $child === null ? false : ! $this->evaluateV1($child, $state, $frames, $variables);
        }

        if (
            $condition->combinator === 'const'
            || $condition->combinator === 'server'
            || $condition->combinator === 'any'
            || $condition->combinator === 'all'
            || $condition->combinator === 'none'
            || $condition->combinator === 'count'
        ) {
            return $this->evaluateV2($condition, new EvaluationContext(state: $state, computed: $variables));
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
            Operator::Equals => $this->valuesEqualV1($actual, $target),
            Operator::NotEquals => ! $this->valuesEqualV1($actual, $target),
            Operator::In => $this->evaluateInV1($actual, $target),
            Operator::NotIn => ! $this->evaluateInV1($actual, $target),
            Operator::Gt => $this->compareValuesV1($actual, $target, static fn (int $cmp): bool => $cmp > 0),
            Operator::Gte => $this->compareValuesV1($actual, $target, static fn (int $cmp): bool => $cmp >= 0),
            Operator::Lt => $this->compareValuesV1($actual, $target, static fn (int $cmp): bool => $cmp < 0),
            Operator::Lte => $this->compareValuesV1($actual, $target, static fn (int $cmp): bool => $cmp <= 0),
            Operator::Filled => ! $this->isEmptyV1($actual),
            Operator::Empty => $this->isEmptyV1($actual),
            Operator::IsTrue => in_array($actual, [true, 1, '1', 'true'], true),
            Operator::IsFalse => in_array($actual, [false, 0, '0', 'false', null], true),
            Operator::Contains => $this->evaluateContainsV1($actual, $target),
            Operator::NotContains => ! $this->evaluateContainsV1($actual, $target),
            Operator::StartsWith => is_string($actual) && is_string($target) && str_starts_with($actual, $target),
            Operator::EndsWith => is_string($actual) && is_string($target) && str_ends_with($actual, $target),
            Operator::Regex => $this->evaluateRegexV1($actual, $target),
            default => $this->evaluateV2($condition, new EvaluationContext(state: $state, computed: $variables)),
        };
    }

    private function evaluateQuantifier(Condition $condition, EvaluationContext $context): bool
    {
        $field = $condition->field ?? '';
        if ($field === '') {
            return $condition->combinator === 'all' || $condition->combinator === 'none';
        }

        $concreteRepeater = $context->toConcretePath($field);
        if ($concreteRepeater === null || $context->isPathHidden($concreteRepeater)) {
            $rows = [];
        } else {
            $rawRows = $context->resolveEffectiveValue($field);
            $rows = Values::isList($rawRows) ? $rawRows : [];
        }

        $where = $condition->where;

        if ($condition->combinator === 'any') {
            if ($where === null) {
                return false;
            }
            foreach ($rows as $index => $row) {
                $rowContext = $context->withScope("{$concreteRepeater}.{$index}", $index);
                if ($this->evaluateV2($where, $rowContext)) {
                    return true;
                }
            }

            return false;
        }

        if ($condition->combinator === 'all') {
            // Vacuous truth on empty repeater (Approved Default #5).
            if ($where === null) {
                return true;
            }
            foreach ($rows as $index => $row) {
                $rowContext = $context->withScope("{$concreteRepeater}.{$index}", $index);
                if (! $this->evaluateV2($where, $rowContext)) {
                    return false;
                }
            }

            return true;
        }

        if ($condition->combinator === 'none') {
            if ($where === null) {
                return true;
            }
            foreach ($rows as $index => $row) {
                $rowContext = $context->withScope("{$concreteRepeater}.{$index}", $index);
                if ($this->evaluateV2($where, $rowContext)) {
                    return false;
                }
            }

            return true;
        }

        // count quantifier
        $count = 0;
        if ($where === null) {
            $count = count($rows);
        } else {
            foreach ($rows as $index => $row) {
                $rowContext = $context->withScope("{$concreteRepeater}.{$index}", $index);
                if ($this->evaluateV2($where, $rowContext)) {
                    $count++;
                }
            }
        }

        $cmp = $condition->cmp ?? 'equals';
        $target = $condition->valueField !== null
            ? $context->resolveEffectiveValue($condition->valueField)
            : $condition->value;

        if ($cmp === 'between') {
            if (! is_array($target) || ! array_is_list($target) || count($target) !== 2) {
                return false;
            }

            $lo = $target[0] === null ? null : Values::toNumber($target[0]);
            $hi = $target[1] === null ? null : Values::toNumber($target[1]);
            if (($target[0] !== null && $lo === null) || ($target[1] !== null && $hi === null)) {
                return false;
            }
            if ($lo !== null && $hi !== null && $lo > $hi) {
                return false;
            }

            $n = (float) $count;
            if ($lo !== null && $n < $lo) {
                return false;
            }
            if ($hi !== null && $n > $hi) {
                return false;
            }

            return true;
        }

        $targetNum = Values::toNumber($target);
        if ($targetNum === null) {
            return false;
        }

        $n = (float) $count;

        return match ($cmp) {
            'equals' => $n === $targetNum,
            'not_equals' => $n !== $targetNum,
            'gt' => $n > $targetNum,
            'gte' => $n >= $targetNum,
            'lt' => $n < $targetNum,
            'lte' => $n <= $targetNum,
            default => false,
        };
    }

    private function evaluateInV2(mixed $actual, mixed $target, bool $ci): bool
    {
        if (! is_array($target) || ! array_is_list($target) || is_array($actual) || $actual instanceof stdClass) {
            return false;
        }

        foreach ($target as $item) {
            if (Values::eq($actual, $item, $ci)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  callable(int): bool  $predicate
     */
    private function compareNumericOrDateV2(mixed $actual, mixed $target, EvaluationContext $context, callable $predicate): bool
    {
        $numA = Values::toNumber($actual);
        $numB = Values::toNumber($target);
        if ($numA !== null && $numB !== null) {
            return $predicate($numA <=> $numB);
        }

        $dateA = Dates::parse($actual, $context->timezone, $context->nowMs);
        $dateB = Dates::parse($target, $context->timezone, $context->nowMs);
        if ($dateA !== null && $dateB !== null) {
            $cmp = Dates::compare($dateA, $dateB, $context->timezone);

            return $cmp !== null && $predicate($cmp);
        }

        return false;
    }

    /**
     * @param  callable(int): bool  $predicate
     */
    private function compareDatesV2(mixed $actual, mixed $target, EvaluationContext $context, callable $predicate): bool
    {
        $dateA = Dates::parse($actual, $context->timezone, $context->nowMs);
        $dateB = Dates::parse($target, $context->timezone, $context->nowMs);
        if ($dateA === null || $dateB === null) {
            return false;
        }

        $cmp = Dates::compare($dateA, $dateB, $context->timezone);

        return $cmp !== null && $predicate($cmp);
    }

    private function evaluateWindowDays(mixed $actual, mixed $target, EvaluationContext $context, bool $future): bool
    {
        $nNum = Values::toNumber($target);
        if ($nNum === null || floor($nNum) !== $nNum || $nNum < 0.0) {
            return false;
        }

        $fieldDays = Dates::toLocalDays($actual, $context->timezone, $context->nowMs);
        if ($fieldDays === null) {
            return false;
        }

        $todayDays = Dates::epochMsToLocalDays($context->nowMs, $context->timezone);
        $n = (int) $nNum;

        return $future
            ? ($fieldDays >= $todayDays && $fieldDays <= $todayDays + $n)
            : ($fieldDays >= $todayDays - $n && $fieldDays <= $todayDays);
    }

    private function evaluateBetweenV2(mixed $actual, mixed $target, EvaluationContext $context): bool
    {
        if (! is_array($target) || ! array_is_list($target) || count($target) !== 2) {
            return false;
        }

        [$rawLo, $rawHi] = $target;

        // Numeric mode first (if field is numeric and every non-null bound is numeric).
        $numActual = Values::toNumber($actual);
        if ($numActual !== null) {
            $numLo = $rawLo === null ? null : Values::toNumber($rawLo);
            $numHi = $rawHi === null ? null : Values::toNumber($rawHi);
            $loOk = $rawLo === null || $numLo !== null;
            $hiOk = $rawHi === null || $numHi !== null;

            if ($loOk && $hiOk) {
                if ($numLo !== null && $numHi !== null && $numLo > $numHi) {
                    return false;
                }
                if ($numLo !== null && $numActual < $numLo) {
                    return false;
                }
                if ($numHi !== null && $numActual > $numHi) {
                    return false;
                }

                return true;
            }
        }

        // Date mode if field is valid date and every non-null bound is valid date.
        $dateActual = Dates::parse($actual, $context->timezone, $context->nowMs);
        if ($dateActual === null) {
            return false;
        }

        $dateLo = $rawLo === null ? null : Dates::parse($rawLo, $context->timezone, $context->nowMs);
        $dateHi = $rawHi === null ? null : Dates::parse($rawHi, $context->timezone, $context->nowMs);
        if (($rawLo !== null && $dateLo === null) || ($rawHi !== null && $dateHi === null)) {
            return false;
        }

        if ($dateLo !== null && $dateHi !== null) {
            $boundCmp = Dates::compare($dateLo, $dateHi, $context->timezone);
            if ($boundCmp === null || $boundCmp > 0) {
                return false;
            }
        }

        if ($dateLo !== null) {
            $loCmp = Dates::compare($dateActual, $dateLo, $context->timezone);
            if ($loCmp === null || $loCmp < 0) {
                return false;
            }
        }

        if ($dateHi !== null) {
            $hiCmp = Dates::compare($dateActual, $dateHi, $context->timezone);
            if ($hiCmp === null || $hiCmp > 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  callable(int): bool  $predicate
     */
    private function compareLengthV2(mixed $actual, mixed $target, callable $predicate): bool
    {
        $len = Values::length($actual);
        $targetNum = Values::toNumber($target);
        if ($len === null || $targetNum === null) {
            return false;
        }

        return $predicate((float) $len <=> $targetNum);
    }

    private function evaluateContainsV2(mixed $actual, mixed $target, bool $ci): bool
    {
        if (Values::isList($actual)) {
            /** @var list<mixed> $actual */
            foreach ($actual as $item) {
                if (Values::eq($item, $target, $ci)) {
                    return true;
                }
            }

            return false;
        }

        if (! is_string($actual) || ! $this->isScalarOperandV2($target)) {
            return false;
        }

        $haystack = $actual;
        $needle = Values::canonicalString($target);

        if ($ci) {
            $haystack = mb_strtolower($haystack, 'UTF-8');
            $needle = mb_strtolower($needle, 'UTF-8');
        }

        return $needle === '' || str_contains($haystack, $needle);
    }

    private function evaluateAffixV2(mixed $actual, mixed $target, bool $ci, bool $startsWith): bool
    {
        if (! is_string($actual) || ! $this->isScalarOperandV2($target)) {
            return false;
        }

        $haystack = $actual;
        $needle = Values::canonicalString($target);

        if ($ci) {
            $haystack = mb_strtolower($haystack, 'UTF-8');
            $needle = mb_strtolower($needle, 'UTF-8');
        }

        return $startsWith
            ? str_starts_with($haystack, $needle)
            : str_ends_with($haystack, $needle);
    }

    private function isScalarOperandV2(mixed $value): bool
    {
        return is_string($value)
            || is_bool($value)
            || ((is_int($value) || is_float($value)) && is_finite((float) $value));
    }

    private function evaluateRegexV2(mixed $actual, mixed $target, string $flags, EvaluationContext $context): bool
    {
        if (! is_string($actual) || ! is_string($target)) {
            return false;
        }

        return PortableRegex::matches(
            pattern: $target,
            subject: $actual,
            flags: $flags,
            maxPatternLength: $context->maxRegexPatternLength,
            maxSubjectLength: $context->maxRegexSubjectLength,
            logger: $context->logger,
        );
    }

    private function valuesEqualV1(mixed $a, mixed $b): bool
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

        if ($this->isFiniteNumberV1($a) && $this->isFiniteNumberV1($b)) {
            return (float) $a === (float) $b;
        }

        return $a === $b;
    }

    private function evaluateInV1(mixed $actual, mixed $target): bool
    {
        if (! is_array($target) || is_array($actual)) {
            return false;
        }

        foreach ($target as $item) {
            if ($this->valuesEqualV1($actual, $item)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  callable(int): bool  $predicate
     */
    private function compareValuesV1(mixed $actual, mixed $target, callable $predicate): bool
    {
        $cmp = $this->compareV1($actual, $target);

        return $cmp !== null && $predicate($cmp);
    }

    private function compareV1(mixed $actual, mixed $target): ?int
    {
        if ($this->isNumericComparableV1($actual) && $this->isNumericComparableV1($target)) {
            /** @var int|float|string $actual */
            /** @var int|float|string $target */
            return (float) $actual <=> (float) $target;
        }

        if ($this->isIsoDateV1($actual) && $this->isIsoDateV1($target)) {
            /** @var string $actual */
            /** @var string $target */
            return strcmp($actual, $target);
        }

        return null;
    }

    private function isEmptyV1(mixed $value): bool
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

    private function evaluateContainsV1(mixed $actual, mixed $target): bool
    {
        if (is_array($actual)) {
            foreach ($actual as $item) {
                if ($this->valuesEqualV1($item, $target)) {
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

    private function evaluateRegexV1(mixed $actual, mixed $target): bool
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

    private function isFiniteNumberV1(mixed $value): bool
    {
        return (is_int($value) || is_float($value)) && is_finite((float) $value);
    }

    private function isNumericComparableV1(mixed $value): bool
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

    private function isIsoDateV1(mixed $value): bool
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1;
    }
}
