<?php

declare(strict_types=1);

namespace Eidos\Forms\Formulas;

use Eidos\Forms\Exceptions\FormulaException;
use Eidos\Forms\Support\PathResolver;

final class FormulaEvaluator
{
    private const MAX_ADD_DAYS = 365000;

    public function __construct(
        private readonly FormulaParser $parser = new FormulaParser,
    ) {}

    /**
     * Evaluate a formula AST or expression string against root state, row frames, and computed variables.
     *
     * @param  array<string, mixed>  $state
     * @param  list<array<string, mixed>>  $frames  Outermost-to-innermost row frames (excluding root).
     * @param  array<string, mixed>  $variables  Computed variable values keyed without leading `$`.
     */
    public function evaluate(
        FormulaAst|string $formula,
        array $state,
        array $frames = [],
        array $variables = [],
        ?string $today = null,
    ): mixed {
        $ast = $formula instanceof FormulaAst ? $formula : $this->parser->parse($formula);

        return $this->evaluateNode($ast, $state, $frames, $variables, $today, 1);
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  list<array<string, mixed>>  $frames
     * @param  array<string, mixed>  $variables
     */
    private function evaluateNode(
        FormulaAst $node,
        array $state,
        array $frames,
        array $variables,
        ?string $today,
        int $depth,
    ): mixed {
        if ($depth > FormulaAst::MAX_AST_DEPTH) {
            throw FormulaException::depthExceeded(FormulaAst::MAX_AST_DEPTH);
        }

        return match ($node->type) {
            'literal' => $node->value,
            'ref' => $this->resolvePath($node->path ?? '', $state, $frames),
            'var' => $variables[$node->name ?? ''] ?? null,
            'unary' => $this->evaluateUnary($node, $state, $frames, $variables, $today, $depth),
            'binary' => $this->evaluateBinary($node, $state, $frames, $variables, $today, $depth),
            'call' => $this->evaluateCall($node, $state, $frames, $variables, $today, $depth),
        };
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  list<array<string, mixed>>  $frames
     */
    private function resolvePath(string $path, array $state, array $frames): mixed
    {
        if ($path === '') {
            return null;
        }

        if (str_contains($path, '*')) {
            return PathResolver::resolveWildcard($state, $path, $frames, FormulaAst::MAX_WILDCARD_ITEMS);
        }

        return PathResolver::resolve($state, $path, $frames);
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  list<array<string, mixed>>  $frames
     * @param  array<string, mixed>  $variables
     */
    private function evaluateUnary(
        FormulaAst $node,
        array $state,
        array $frames,
        array $variables,
        ?string $today,
        int $depth,
    ): mixed {
        $arg = $node->arg;
        if ($arg === null) {
            return null;
        }

        $value = $this->evaluateNode($arg, $state, $frames, $variables, $today, $depth + 1);

        if ($node->op === '!') {
            return ! $this->toBool($value);
        }

        $number = $this->toNumber($value);
        if ($number === null) {
            return null;
        }

        return $node->op === '-' ? $this->normalizeZero(-$number) : $number;
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  list<array<string, mixed>>  $frames
     * @param  array<string, mixed>  $variables
     */
    private function evaluateBinary(
        FormulaAst $node,
        array $state,
        array $frames,
        array $variables,
        ?string $today,
        int $depth,
    ): mixed {
        $leftNode = $node->left;
        $rightNode = $node->right;
        $op = $node->op ?? '';

        if ($leftNode === null || $rightNode === null) {
            return null;
        }

        if ($op === '&&') {
            $left = $this->evaluateNode($leftNode, $state, $frames, $variables, $today, $depth + 1);
            if (! $this->toBool($left)) {
                return false;
            }

            return $this->toBool($this->evaluateNode($rightNode, $state, $frames, $variables, $today, $depth + 1));
        }

        if ($op === '||') {
            $left = $this->evaluateNode($leftNode, $state, $frames, $variables, $today, $depth + 1);
            if ($this->toBool($left)) {
                return true;
            }

            return $this->toBool($this->evaluateNode($rightNode, $state, $frames, $variables, $today, $depth + 1));
        }

        $left = $this->evaluateNode($leftNode, $state, $frames, $variables, $today, $depth + 1);
        $right = $this->evaluateNode($rightNode, $state, $frames, $variables, $today, $depth + 1);

        if ($op === '==') {
            return $this->valuesEqual($left, $right);
        }

        if ($op === '!=') {
            return ! $this->valuesEqual($left, $right);
        }

        if ($op === '<' || $op === '<=' || $op === '>' || $op === '>=') {
            $cmp = $this->compareOrdered($left, $right);
            if ($cmp === null) {
                return false;
            }

            return match ($op) {
                '<' => $cmp < 0,
                '<=' => $cmp <= 0,
                '>' => $cmp > 0,
                '>=' => $cmp >= 0,
            };
        }

        $a = $this->toNumber($left);
        $b = $this->toNumber($right);
        if ($a === null || $b === null) {
            return null;
        }

        if (($op === '/' || $op === '%') && $b == 0.0) {
            return null;
        }

        $result = match ($op) {
            '+' => $a + $b,
            '-' => $a - $b,
            '*' => $a * $b,
            '/' => $a / $b,
            '%' => fmod($a, $b),
            default => throw FormulaException::invalidAst("Unsupported binary operator [{$op}]."),
        };

        return is_finite($result) ? $this->normalizeZero($result) : null;
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  list<array<string, mixed>>  $frames
     * @param  array<string, mixed>  $variables
     */
    private function evaluateCall(
        FormulaAst $node,
        array $state,
        array $frames,
        array $variables,
        ?string $today,
        int $depth,
    ): mixed {
        $fn = $node->fn ?? '';
        $args = $node->args;

        FormulaAst::validateFunctionCall($fn, count($args));

        // Lazy / short-circuiting functions.
        if ($fn === 'iif') {
            $condNode = $args[0] ?? null;
            $thenNode = $args[1] ?? null;
            $elseNode = $args[2] ?? null;
            if ($condNode === null || $thenNode === null || $elseNode === null) {
                throw FormulaException::invalidArity('iif', '3', count($args));
            }

            $cond = $this->evaluateNode($condNode, $state, $frames, $variables, $today, $depth + 1);
            $branch = $this->toBool($cond) ? $thenNode : $elseNode;

            return $this->evaluateNode($branch, $state, $frames, $variables, $today, $depth + 1);
        }

        if ($fn === 'coalesce') {
            foreach ($args as $arg) {
                $val = $this->evaluateNode($arg, $state, $frames, $variables, $today, $depth + 1);
                if ($val !== null && $val !== '') {
                    return $val;
                }
            }

            return null;
        }

        if ($fn === 'ifempty') {
            $targetNode = $args[0] ?? null;
            $fallbackNode = $args[1] ?? null;
            if ($targetNode === null || $fallbackNode === null) {
                throw FormulaException::invalidArity('ifempty', '2', count($args));
            }

            $val = $this->evaluateNode($targetNode, $state, $frames, $variables, $today, $depth + 1);
            if ($this->isEmpty($val)) {
                return $this->evaluateNode($fallbackNode, $state, $frames, $variables, $today, $depth + 1);
            }

            return $val;
        }

        $evaluated = [];
        foreach ($args as $arg) {
            $evaluated[] = $this->evaluateNode($arg, $state, $frames, $variables, $today, $depth + 1);
        }

        return match ($fn) {
            'round' => $this->fnRound($evaluated),
            'floor' => $this->fnUnaryMath($evaluated[0] ?? null, static fn (float $n): float => floor($n)),
            'ceil' => $this->fnUnaryMath($evaluated[0] ?? null, static fn (float $n): float => ceil($n)),
            'abs' => $this->fnUnaryMath($evaluated[0] ?? null, static fn (float $n): float => abs($n)),
            'min' => $this->fnMin($evaluated),
            'max' => $this->fnMax($evaluated),
            'clamp' => $this->fnClamp($evaluated[0] ?? null, $evaluated[1] ?? null, $evaluated[2] ?? null),
            'sum' => $this->fnSum($evaluated),
            'avg' => $this->fnAvg($evaluated),
            'count' => $this->fnCount($evaluated[0] ?? null),
            'countfilled' => $this->fnCountFilled($evaluated),
            'today' => $this->fnToday($today),
            'adddays' => $this->fnAddDays($evaluated[0] ?? null, $evaluated[1] ?? null),
            'diffdays' => $this->fnDiffDays($evaluated[0] ?? null, $evaluated[1] ?? null),
            'concat' => $this->fnConcat($evaluated),
            'lower' => $this->fnCase($evaluated[0] ?? null, 'lower'),
            'upper' => $this->fnCase($evaluated[0] ?? null, 'upper'),
            'len' => $this->fnLen($evaluated[0] ?? null),
            default => throw FormulaException::unknownFunction($fn),
        };
    }

    /**
     * @param  list<mixed>  $args
     */
    private function fnRound(array $args): ?float
    {
        $n = $this->toNumber($args[0] ?? null);
        if ($n === null) {
            return null;
        }

        $precision = 0;
        if (array_key_exists(1, $args)) {
            $p = $this->toNumber($args[1]);
            if ($p === null || floor($p) !== $p || $p < 0.0 || $p > 10.0) {
                return null;
            }
            $precision = (int) $p;
        }

        $rounded = round($n, $precision, PHP_ROUND_HALF_UP);

        return is_finite($rounded) ? $this->normalizeZero($rounded) : null;
    }

    /**
     * @param  callable(float): float  $fn
     */
    private function fnUnaryMath(mixed $value, callable $fn): ?float
    {
        $n = $this->toNumber($value);
        if ($n === null) {
            return null;
        }

        $result = $fn($n);

        return is_finite($result) ? $this->normalizeZero($result) : null;
    }

    /**
     * @param  list<mixed>  $args
     */
    private function fnMin(array $args): ?float
    {
        $numbers = $this->collectNumbers($args);
        if ($numbers === []) {
            return null;
        }

        return $this->normalizeZero(min($numbers));
    }

    /**
     * @param  list<mixed>  $args
     */
    private function fnMax(array $args): ?float
    {
        $numbers = $this->collectNumbers($args);
        if ($numbers === []) {
            return null;
        }

        return $this->normalizeZero(max($numbers));
    }

    private function fnClamp(mixed $value, mixed $loValue, mixed $hiValue): ?float
    {
        $x = $this->toNumber($value);
        $lo = $this->toNumber($loValue);
        $hi = $this->toNumber($hiValue);

        if ($x === null || $lo === null || $hi === null || $lo > $hi) {
            return null;
        }

        return $this->normalizeZero(min(max($x, $lo), $hi));
    }

    /**
     * @param  list<mixed>  $args
     */
    private function fnSum(array $args): int|float|null
    {
        $numbers = $this->collectNumbers($args);
        if ($numbers === []) {
            return 0;
        }

        $total = 0.0;
        foreach ($numbers as $n) {
            $total += $n;
        }

        return is_finite($total) ? $this->normalizeZero($total) : null;
    }

    /**
     * @param  list<mixed>  $args
     */
    private function fnAvg(array $args): ?float
    {
        $numbers = $this->collectNumbers($args);
        if ($numbers === []) {
            return null;
        }

        $total = 0.0;
        foreach ($numbers as $n) {
            $total += $n;
        }

        $avg = $total / count($numbers);

        return is_finite($avg) ? $this->normalizeZero($avg) : null;
    }

    private function fnCount(mixed $value): int
    {
        if (is_array($value) && array_is_list($value)) {
            return count($value);
        }

        if ($value === null) {
            return 0;
        }

        return 1;
    }

    /**
     * @param  list<mixed>  $args
     */
    private function fnCountFilled(array $args): int
    {
        $count = 0;

        foreach ($args as $arg) {
            if (is_array($arg) && array_is_list($arg)) {
                foreach ($arg as $element) {
                    if (! $this->isEmpty($element)) {
                        $count++;
                    }
                }
            } elseif (! $this->isEmpty($arg)) {
                $count++;
            }
        }

        return $count;
    }

    private function fnToday(?string $today): string
    {
        if ($today !== null) {
            return $today;
        }

        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d');
    }

    private function fnAddDays(mixed $dateValue, mixed $daysValue): ?string
    {
        $parsed = $this->parseIsoDate($dateValue, allowPrefix: true);
        if ($parsed === null) {
            return null;
        }

        $n = $this->toNumber($daysValue);
        if ($n === null) {
            return null;
        }

        $truncated = $n >= 0.0 ? floor($n) : ceil($n);
        if ($truncated < -self::MAX_ADD_DAYS || $truncated > self::MAX_ADD_DAYS) {
            return null;
        }

        $days = (int) $truncated;
        $dt = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
            ->setDate($parsed['year'], $parsed['month'], $parsed['day'])
            ->setTime(0, 0, 0);

        $modifier = $days >= 0 ? "+{$days} days" : "{$days} days";
        $result = $dt->modify($modifier);

        return $result !== false ? $result->format('Y-m-d') : null;
    }

    private function fnDiffDays(mixed $aValue, mixed $bValue): ?int
    {
        $a = $this->parseIsoDate($aValue, allowPrefix: false);
        $b = $this->parseIsoDate($bValue, allowPrefix: false);

        if ($a === null || $b === null) {
            return null;
        }

        $utc = new \DateTimeZone('UTC');
        $dtA = (new \DateTimeImmutable('now', $utc))
            ->setDate($a['year'], $a['month'], $a['day'])
            ->setTime(0, 0, 0);
        $dtB = (new \DateTimeImmutable('now', $utc))
            ->setDate($b['year'], $b['month'], $b['day'])
            ->setTime(0, 0, 0);

        return (int) $dtB->diff($dtA)->format('%r%a');
    }

    /**
     * @param  list<mixed>  $args
     */
    private function fnConcat(array $args): string
    {
        $result = '';
        $length = 0;

        foreach ($args as $arg) {
            if ($length >= FormulaAst::MAX_CONCAT_LENGTH) {
                break;
            }

            $piece = match (true) {
                $arg === null => '',
                is_bool($arg) => $arg ? 'true' : 'false',
                is_string($arg) => $arg,
                is_int($arg) || is_float($arg) => $this->formatNumber($arg),
                default => '',
            };

            if ($piece === '') {
                continue;
            }

            $pieceLen = mb_strlen($piece, 'UTF-8');
            $remaining = FormulaAst::MAX_CONCAT_LENGTH - $length;

            if ($pieceLen > $remaining) {
                $result .= mb_substr($piece, 0, $remaining, 'UTF-8');
                break;
            }

            $result .= $piece;
            $length += $pieceLen;
        }

        return $result;
    }

    private function fnCase(mixed $value, string $mode): ?string
    {
        if (is_string($value)) {
            return $mode === 'lower'
                ? mb_strtolower($value, 'UTF-8')
                : mb_strtoupper($value, 'UTF-8');
        }

        if ((is_int($value) || is_float($value)) && is_finite((float) $value)) {
            $str = $this->formatNumber($value);

            return $mode === 'lower'
                ? mb_strtolower($str, 'UTF-8')
                : mb_strtoupper($str, 'UTF-8');
        }

        return null;
    }

    private function fnLen(mixed $value): ?int
    {
        if (is_string($value)) {
            return mb_strlen($value, 'UTF-8');
        }

        if (is_array($value) && array_is_list($value)) {
            return count($value);
        }

        if ($value === null) {
            return 0;
        }

        return null;
    }

    /**
     * Flatten 1 level of list arguments and keep only values coercible via `toNumber()`.
     *
     * @param  list<mixed>  $args
     * @return list<float>
     */
    private function collectNumbers(array $args): array
    {
        $numbers = [];

        foreach ($args as $arg) {
            if (is_array($arg) && array_is_list($arg)) {
                foreach ($arg as $item) {
                    $n = $this->toNumber($item);
                    if ($n !== null) {
                        $numbers[] = $n;
                    }
                }
            } else {
                $n = $this->toNumber($arg);
                if ($n !== null) {
                    $numbers[] = $n;
                }
            }
        }

        return $numbers;
    }

    /**
     * @return array{year: int, month: int, day: int}|null
     */
    private function parseIsoDate(mixed $value, bool $allowPrefix): ?array
    {
        if (! is_string($value)) {
            return null;
        }

        $pattern = $allowPrefix ? '/^(\d{4})-(\d{2})-(\d{2})/' : '/^(\d{4})-(\d{2})-(\d{2})\z/';
        if (preg_match($pattern, $value, $matches) !== 1) {
            return null;
        }

        $year = (int) $matches[1];
        $month = (int) $matches[2];
        $day = (int) $matches[3];

        if (! checkdate($month, $day, $year)) {
            return null;
        }

        return ['year' => $year, 'month' => $month, 'day' => $day];
    }

    private function toNumber(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            $float = (float) $value;

            return is_finite($float) ? $this->normalizeZero($float) : null;
        }

        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '' || preg_match('/^[+-]?(?:\d+\.?\d*|\.\d+)\z/', $trimmed) !== 1) {
                return null;
            }

            $float = (float) $trimmed;

            return is_finite($float) ? $this->normalizeZero($float) : null;
        }

        return null;
    }

    private function toBool(mixed $value): bool
    {
        if ($value === null || $value === false || $value === '' || $value === []) {
            return false;
        }

        if (is_int($value) || is_float($value)) {
            $float = (float) $value;

            return is_finite($float) && $float != 0.0;
        }

        return true;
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

    private function compareOrdered(mixed $a, mixed $b): ?int
    {
        $numA = $this->toNumber($a);
        $numB = $this->toNumber($b);

        if ($numA !== null && $numB !== null) {
            return $numA <=> $numB;
        }

        if (
            is_string($a)
            && is_string($b)
            && $this->parseIsoDate($a, allowPrefix: false) !== null
            && $this->parseIsoDate($b, allowPrefix: false) !== null
        ) {
            return strcmp($a, $b);
        }

        return null;
    }

    private function isFiniteNumber(mixed $value): bool
    {
        return (is_int($value) || is_float($value)) && is_finite((float) $value);
    }

    private function normalizeZero(int|float $value): float
    {
        $float = (float) $value;

        return $float == 0.0 ? 0.0 : $float;
    }

    private function formatNumber(int|float $value): string
    {
        $float = (float) $value;
        if (! is_finite($float)) {
            return '';
        }

        return (string) $this->normalizeZero($float);
    }
}
