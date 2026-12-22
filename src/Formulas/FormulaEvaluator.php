<?php

declare(strict_types=1);

namespace Eidos\Forms\Formulas;

use Eidos\Forms\Engine\Dates;
use Eidos\Forms\Engine\Engine;
use Eidos\Forms\Engine\EvaluationContext;
use Eidos\Forms\Engine\Numbers;
use Eidos\Forms\Engine\Values;
use Eidos\Forms\Exceptions\FormulaException;
use Eidos\Forms\Logic\FunctionRegistry;
use Eidos\Forms\Support\PathResolver;

/**
 * Dual-version Formula evaluator (Approved Default #1):
 * - Legacy `evaluate($formula, $state, $frames, $variables, $today)` preserves exact v0.3.0 v1 semantics.
 * - E10 Engine v2 `evaluate($formula, $evaluationContext)` / `evaluateV2(...)` implements E10 §5.
 */
final class FormulaEvaluator
{
    private const MAX_ADD_DAYS = 365000;

    /**
     * Boot-time custom server-only namespace resolvers (`FormulaEvaluator::namespace('quiz', ...)`).
     *
     * @var array<string, callable|string>
     */
    private static array $namespaces = [];

    public function __construct(
        private readonly FormulaParser $parser = new FormulaParser,
    ) {}

    /**
     * Register a server-only formula namespace (E10 §5.4).
     *
     * @param  callable|class-string  $resolver
     */
    public static function namespace(string $name, callable|string $resolver): void
    {
        if (preg_match('/^[a-z][a-z0-9_]*\z/', $name) !== 1) {
            throw FormulaException::invalidAst("Invalid formula namespace [{$name}].");
        }

        self::$namespaces[$name] = $resolver;
    }

    public static function resetNamespaces(): void
    {
        self::$namespaces = [];
    }

    /**
     * @return list<string>
     */
    public static function registeredNamespaces(): array
    {
        $names = array_keys(self::$namespaces);
        sort($names);

        return $names;
    }

    /**
     * Evaluate a formula AST or expression string against either legacy v1 root state or an Engine v2 EvaluationContext.
     *
     * @param  array<string, mixed>|EvaluationContext  $state
     * @param  list<array<string, mixed>>  $frames  Outermost-to-innermost row frames (legacy v1 only).
     * @param  array<string, mixed>  $variables  Computed variable values keyed without leading `$` (legacy v1 only).
     */
    public function evaluate(
        FormulaAst|string $formula,
        array|EvaluationContext $state,
        array $frames = [],
        array $variables = [],
        ?string $today = null,
    ): mixed {
        if ($state instanceof EvaluationContext) {
            return $this->evaluateV2($formula, $state);
        }

        $ast = $formula instanceof FormulaAst ? $formula : $this->parser->parse($formula);

        return $this->evaluateNode($ast, $state, $frames, $variables, $today, 1);
    }

    /**
     * Explicit E10 Engine v2 formula evaluator.
     */
    public function evaluateV2(FormulaAst|string $formula, EvaluationContext $context): mixed
    {
        $registry = $context->resolvedFunctions();
        $serverOnlyNamespaces = array_values(array_unique([
            ...Engine::SERVER_ONLY_NAMESPACES,
            ...self::registeredNamespaces(),
        ]));

        $ast = $formula instanceof FormulaAst
            ? $formula
            : $this->parser->parseV2(
                expression: $formula,
                registry: $registry,
                allowServerOnly: $context->allowServerOnly,
                lookupTables: $context->lookupTables,
                inRowScope: $context->scope !== null,
                serverOnlyNamespaces: $serverOnlyNamespaces,
            );

        $result = $this->evaluateV2Node($ast, $context, $registry, 1);

        if (is_int($result) || is_float($result)) {
            $float = (float) $result;

            return is_finite($float) ? Numbers::normalizeZero($float) : null;
        }

        return $result;
    }

    private function evaluateV2Node(
        FormulaAst $node,
        EvaluationContext $context,
        FunctionRegistry $registry,
        int $depth,
        bool $inWildcardArg = false,
    ): mixed {
        if ($depth > Engine::MAX_FORMULA_PARSE_DEPTH) {
            throw FormulaException::depthExceeded(Engine::MAX_FORMULA_PARSE_DEPTH);
        }

        return match ($node->type) {
            'literal' => $node->value,
            'ref' => $this->resolveV2Ref($node->path ?? '', $context, $inWildcardArg),
            'var' => $this->resolveV2Var($node->name ?? '', $context),
            'unary' => $this->evaluateV2Unary($node, $context, $registry, $depth),
            'binary' => $this->evaluateV2Binary($node, $context, $registry, $depth),
            'call' => $this->evaluateV2Call($node, $context, $registry, $depth, $inWildcardArg),
        };
    }

    private function resolveV2Ref(string $path, EvaluationContext $context, bool $inWildcardArg): mixed
    {
        if ($path === '') {
            return null;
        }

        if (str_contains($path, '*')) {
            if (! $inWildcardArg) {
                throw FormulaException::wildcardContext($path);
            }

            return $context->resolveEffectiveWildcard($path);
        }

        return $context->resolveEffectiveValue($path);
    }

    private function resolveV2Var(string $name, EvaluationContext $context): mixed
    {
        if ($name === '') {
            return null;
        }

        $dotPos = strpos($name, '.');
        if ($dotPos !== false) {
            $ns = substr($name, 0, $dotPos);
            $key = substr($name, $dotPos + 1);
            if ($ns !== 'context' && $ns !== 'user' && isset(self::$namespaces[$ns])) {
                $resolver = self::$namespaces[$ns];
                if (! $context->allowServerOnly) {
                    throw FormulaException::serverOnly('$'.$name);
                }
                if (is_callable($resolver)) {
                    return Values::normalize($resolver($key, $context));
                }
                if (is_string($resolver) && class_exists($resolver)) {
                    $instance = new $resolver;
                    if (is_callable($instance)) {
                        return Values::normalize($instance($key, $context));
                    }
                    $method = [$instance, 'resolve'];
                    if (is_callable($method)) {
                        return Values::normalize($method($key, $context));
                    }
                }
            }
        }

        return $context->resolveEffectiveValue('$'.$name);
    }

    private function evaluateV2Unary(
        FormulaAst $node,
        EvaluationContext $context,
        FunctionRegistry $registry,
        int $depth,
    ): mixed {
        if ($node->arg === null) {
            return null;
        }

        $val = $this->evaluateV2Node($node->arg, $context, $registry, $depth + 1);

        if ($node->op === '!') {
            return ! Values::isTruthy($val);
        }

        $num = Values::toNumber($val);
        if ($num === null) {
            return null;
        }

        return Numbers::normalizeZero(-$num);
    }

    private function evaluateV2Binary(
        FormulaAst $node,
        EvaluationContext $context,
        FunctionRegistry $registry,
        int $depth,
    ): mixed {
        $leftNode = $node->left;
        $rightNode = $node->right;
        $op = $node->op ?? '';

        if ($leftNode === null || $rightNode === null) {
            return null;
        }

        if ($op === '&&') {
            $left = $this->evaluateV2Node($leftNode, $context, $registry, $depth + 1);
            if (! Values::isTruthy($left)) {
                return false;
            }

            return Values::isTruthy($this->evaluateV2Node($rightNode, $context, $registry, $depth + 1));
        }

        if ($op === '||') {
            $left = $this->evaluateV2Node($leftNode, $context, $registry, $depth + 1);
            if (Values::isTruthy($left)) {
                return true;
            }

            return Values::isTruthy($this->evaluateV2Node($rightNode, $context, $registry, $depth + 1));
        }

        $left = $this->evaluateV2Node($leftNode, $context, $registry, $depth + 1);
        $right = $this->evaluateV2Node($rightNode, $context, $registry, $depth + 1);

        if ($op === '==') {
            return Values::eq($left, $right);
        }

        if ($op === '!=') {
            return ! Values::eq($left, $right);
        }

        $a = Values::toNumber($left);
        $b = Values::toNumber($right);

        if ($op === '<' || $op === '<=' || $op === '>' || $op === '>=') {
            if ($a === null || $b === null) {
                return false;
            }

            return match ($op) {
                '<' => $a < $b,
                '<=' => $a <= $b,
                '>' => $a > $b,
                '>=' => $a >= $b,
            };
        }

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
            default => null,
        };

        if ($result === null || ! is_finite($result)) {
            return null;
        }

        return Numbers::normalizeZero($result);
    }

    private function evaluateV2Call(
        FormulaAst $node,
        EvaluationContext $context,
        FunctionRegistry $registry,
        int $depth,
        bool $parentInWildcardArg,
    ): mixed {
        $rawFn = $node->fn ?? '';
        $args = $node->args;
        $fn = $registry->validateCall($rawFn, count($args), $context->allowServerOnly);

        // Lazy / special compile-time functions
        if ($fn === 'iif') {
            $condNode = $args[0] ?? null;
            $thenNode = $args[1] ?? null;
            $elseNode = $args[2] ?? null;
            if ($condNode === null || $thenNode === null || $elseNode === null) {
                throw FormulaException::invalidArity('iif', '3', count($args));
            }
            $cond = $this->evaluateV2Node($condNode, $context, $registry, $depth + 1);
            $branch = Values::isTruthy($cond) ? $thenNode : $elseNode;

            return $this->evaluateV2Node($branch, $context, $registry, $depth + 1);
        }

        if ($fn === 'coalesce') {
            foreach ($args as $arg) {
                $val = $this->evaluateV2Node($arg, $context, $registry, $depth + 1);
                if (! Values::isBlank($val)) {
                    return $val;
                }
            }

            return null;
        }

        if ($fn === 'field') {
            $arg0 = $args[0] ?? null;
            if ($arg0 === null || $arg0->type !== 'literal' || ! is_string($arg0->value) || $arg0->value === '') {
                return null;
            }
            $path = $arg0->value;
            if (str_contains($path, '*')) {
                return $parentInWildcardArg ? $context->resolveEffectiveWildcard($path) : null;
            }
            if (str_starts_with($path, '$') && ! str_starts_with($path, '$.')) {
                return $this->resolveV2Var(substr($path, 1), $context);
            }

            return $context->resolveEffectiveValue($path);
        }

        if ($fn === 'lookup' || $fn === 'lookup_range') {
            return $this->evaluateV2Lookup($fn, $args, $context, $registry, $depth);
        }

        $allowWildcard = $registry->allowsWildcardArgs($fn);
        $evaluated = [];
        foreach ($args as $arg) {
            $evaluated[] = $this->evaluateV2Node($arg, $context, $registry, $depth + 1, $allowWildcard);
        }

        if (! $registry->isBuiltin($fn)) {
            return Values::normalize($registry->invokeCustom($fn, $evaluated));
        }

        return match ($fn) {
            'round' => $this->v2Round($evaluated),
            'floor' => $this->v2UnaryMath($evaluated[0] ?? null, static fn (float $n): float => floor($n)),
            'ceil' => $this->v2UnaryMath($evaluated[0] ?? null, static fn (float $n): float => ceil($n)),
            'abs' => $this->v2UnaryMath($evaluated[0] ?? null, static fn (float $n): float => abs($n)),
            'min' => $this->v2Min($evaluated),
            'max' => $this->v2Max($evaluated),
            'sum' => $this->v2Sum($evaluated),
            'avg' => $this->v2Avg($evaluated),
            'count' => $this->v2Count($evaluated[0] ?? null),
            'countFilled' => $this->v2CountFilled($evaluated[0] ?? null),
            'today' => Dates::formatDateFromDays(Dates::epochMsToLocalDays($context->nowMs, $context->timezone)),
            'now' => Dates::formatUtcIsoMs($context->nowMs),
            'addDays' => $this->v2AddDays($evaluated[0] ?? null, $evaluated[1] ?? null, $context),
            'diffDays' => $this->v2DiffDays($evaluated[0] ?? null, $evaluated[1] ?? null, $context),
            'diffYears' => $this->v2DiffYears($evaluated[0] ?? null, $evaluated[1] ?? null, $context),
            'concat' => $this->v2Concat($evaluated),
            'upper' => $this->v2Case($evaluated[0] ?? null, upper: true),
            'lower' => $this->v2Case($evaluated[0] ?? null, upper: false),
            'trim' => $this->v2Trim($evaluated[0] ?? null),
            'len' => $this->v2Len($evaluated[0] ?? null),
            'substr' => $this->v2Substr($evaluated),
            'format_number' => $this->v2FormatNumber($evaluated, $context),
            'format_date' => $this->v2FormatDate($evaluated, $context),
            default => null,
        };
    }

    /**
     * @param  list<FormulaAst>  $args
     */
    private function evaluateV2Lookup(
        string $fn,
        array $args,
        EvaluationContext $context,
        FunctionRegistry $registry,
        int $depth,
    ): mixed {
        $arg0 = $args[0] ?? null;
        $arg1 = $args[1] ?? null;
        if ($arg0 === null || $arg0->type !== 'literal' || ! is_string($arg0->value) || $arg0->value === '') {
            throw FormulaException::unknownTable('');
        }
        if ($arg1 === null) {
            throw FormulaException::invalidArity($fn, '2..3', count($args));
        }

        $tableName = $arg0->value;
        $table = $context->lookupTables[$tableName] ?? null;
        if ($table === null) {
            throw FormulaException::unknownTable($tableName);
        }

        if (! $context->allowServerOnly && $table->isServerOnly()) {
            throw FormulaException::serverOnly("lookup({$tableName})");
        }

        if ($fn === 'lookup_range' && $table->getType() !== 'ranges') {
            throw FormulaException::tableOrder($tableName);
        }

        $key = $this->evaluateV2Node($arg1, $context, $registry, $depth + 1);
        $hasDefault = array_key_exists(2, $args);

        if ($fn === 'lookup') {
            if ($key === null || is_array($key)) {
                return $hasDefault ? $this->evaluateV2Node($args[2], $context, $registry, $depth + 1) : $table->getDefault();
            }

            $sentinel = new \stdClass;
            $found = $table->lookup($key, $sentinel, true);
            if ($found === $sentinel) {
                return $hasDefault ? $this->evaluateV2Node($args[2], $context, $registry, $depth + 1) : $table->getDefault();
            }

            return $found;
        }

        $sentinel = new \stdClass;
        $found = $table->lookupRange($key, $sentinel, true);
        if ($found === $sentinel) {
            return $hasDefault ? $this->evaluateV2Node($args[2], $context, $registry, $depth + 1) : $table->getDefault();
        }

        return $found;
    }

    /**
     * @param  list<mixed>  $args
     */
    private function v2Round(array $args): ?float
    {
        $x = Values::toNumber($args[0] ?? null);
        if ($x === null) {
            return null;
        }

        $p = 0.0;
        if (array_key_exists(1, $args)) {
            $parsedP = Values::toNumber($args[1]);
            if ($parsedP === null) {
                return null;
            }
            $p = $parsedP;
        }

        return Numbers::round($x, $p);
    }

    /**
     * @param  callable(float): float  $fn
     */
    private function v2UnaryMath(mixed $value, callable $fn): ?float
    {
        $n = Values::toNumber($value);
        if ($n === null) {
            return null;
        }

        $result = $fn($n);

        return is_finite($result) ? Numbers::normalizeZero($result) : null;
    }

    /**
     * @param  list<mixed>  $args
     */
    private function v2Min(array $args): ?float
    {
        $numbers = $this->collectV2Numbers($args);

        return $numbers === [] ? null : Numbers::normalizeZero(min($numbers));
    }

    /**
     * @param  list<mixed>  $args
     */
    private function v2Max(array $args): ?float
    {
        $numbers = $this->collectV2Numbers($args);

        return $numbers === [] ? null : Numbers::normalizeZero(max($numbers));
    }

    /**
     * @param  list<mixed>  $args
     */
    private function v2Sum(array $args): ?float
    {
        $numbers = $this->collectV2Numbers($args);
        if ($numbers === []) {
            return 0.0;
        }

        $total = 0.0;
        foreach ($numbers as $n) {
            $total += $n;
        }

        return is_finite($total) ? Numbers::normalizeZero($total) : null;
    }

    /**
     * @param  list<mixed>  $args
     */
    private function v2Avg(array $args): ?float
    {
        $numbers = $this->collectV2Numbers($args);
        if ($numbers === []) {
            return null;
        }

        $total = 0.0;
        foreach ($numbers as $n) {
            $total += $n;
        }

        $avg = $total / count($numbers);

        return is_finite($avg) ? Numbers::normalizeZero($avg) : null;
    }

    private function v2Count(mixed $value): float
    {
        if (is_array($value) && array_is_list($value)) {
            return (float) count($value);
        }

        if ($value === null) {
            return 0.0;
        }

        return 1.0;
    }

    private function v2CountFilled(mixed $value): float
    {
        if (is_array($value) && array_is_list($value)) {
            $count = 0;
            foreach ($value as $item) {
                if (! Values::isBlank($item)) {
                    $count++;
                }
            }

            return (float) $count;
        }

        return Values::isBlank($value) ? 0.0 : 1.0;
    }

    private function v2AddDays(mixed $d, mixed $n, EvaluationContext $context): ?string
    {
        $days = Values::toNumber($n);
        if ($days === null) {
            return null;
        }

        return Dates::addDays($d, $days, $context->timezone, $context->nowMs);
    }

    private function v2DiffDays(mixed $a, mixed $b, EvaluationContext $context): ?float
    {
        $diff = Dates::diffDays($a, $b, $context->timezone, $context->nowMs);

        return $diff === null ? null : Numbers::normalizeZero((float) $diff);
    }

    private function v2DiffYears(mixed $a, mixed $b, EvaluationContext $context): ?float
    {
        $diff = Dates::diffYears($a, $b, $context->timezone, $context->nowMs);

        return $diff === null ? null : Numbers::normalizeZero((float) $diff);
    }

    /**
     * @param  list<mixed>  $args
     */
    private function v2Concat(array $args): string
    {
        $result = '';
        $length = 0;

        foreach ($args as $arg) {
            if ($length >= FormulaAst::MAX_CONCAT_LENGTH) {
                break;
            }

            $piece = Values::canonicalString($arg);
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

    private function v2Case(mixed $value, bool $upper): ?string
    {
        if ($value === null) {
            return null;
        }

        $str = is_string($value) ? $value : Values::canonicalString($value);

        return $upper ? mb_strtoupper($str, 'UTF-8') : mb_strtolower($str, 'UTF-8');
    }

    private function v2Trim(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $str = is_string($value) ? $value : Values::canonicalString($value);

        return Values::trimString($str);
    }

    private function v2Len(mixed $value): ?float
    {
        if ($value === null) {
            return 0.0;
        }

        if (is_bool($value)) {
            return null;
        }

        if (is_string($value)) {
            return (float) mb_strlen($value, 'UTF-8');
        }

        if (is_int($value) || is_float($value)) {
            return (float) mb_strlen(Numbers::toCanonicalString($value), 'UTF-8');
        }

        if (is_array($value)) {
            return (float) count($value);
        }

        return null;
    }

    /**
     * @param  list<mixed>  $args
     */
    private function v2Substr(array $args): ?string
    {
        $raw = $args[0] ?? null;
        if ($raw === null) {
            return null;
        }

        $str = is_string($raw) ? $raw : Values::canonicalString($raw);
        $startNum = Values::toNumber($args[1] ?? null);
        if ($startNum === null) {
            return null;
        }

        $start = (int) ($startNum >= 0.0 ? floor($startNum) : ceil($startNum));

        if (array_key_exists(2, $args)) {
            $lenNum = Values::toNumber($args[2]);
            if ($lenNum === null) {
                return null;
            }
            $length = (int) ($lenNum >= 0.0 ? floor($lenNum) : ceil($lenNum));

            return mb_substr($str, $start, $length, 'UTF-8');
        }

        return mb_substr($str, $start, null, 'UTF-8');
    }

    /**
     * @param  list<mixed>  $args
     */
    private function v2FormatNumber(array $args, EvaluationContext $context): ?string
    {
        $x = Values::toNumber($args[0] ?? null);
        if ($x === null) {
            return null;
        }

        $decimals = 0.0;
        if (array_key_exists(1, $args) && $args[1] !== null) {
            $parsedDec = Values::toNumber($args[1]);
            if ($parsedDec === null) {
                return null;
            }
            $decimals = $parsedDec;
        }

        $locale = array_key_exists(2, $args) && is_string($args[2]) && $args[2] !== ''
            ? $args[2]
            : $context->locale;

        return Numbers::format($x, $decimals, $locale, $context->resolvedLocaleData());
    }

    /**
     * @param  list<mixed>  $args
     */
    private function v2FormatDate(array $args, EvaluationContext $context): ?string
    {
        $d = $args[0] ?? null;
        if ($d === null) {
            return null;
        }

        $pattern = 'yyyy-MM-dd';
        if (array_key_exists(1, $args) && $args[1] !== null) {
            if (! is_string($args[1])) {
                return null;
            }
            $pattern = $args[1];
        }

        $locale = array_key_exists(2, $args) && is_string($args[2]) && $args[2] !== ''
            ? $args[2]
            : $context->locale;

        return Dates::formatDate(
            value: $d,
            pattern: $pattern,
            locale: $locale,
            timezone: $context->timezone,
            nowMs: $context->nowMs,
            localeData: $context->resolvedLocaleData(),
        );
    }

    /**
     * @param  list<mixed>  $args
     * @return list<float>
     */
    private function collectV2Numbers(array $args): array
    {
        $numbers = [];

        foreach ($args as $arg) {
            if (is_array($arg) && array_is_list($arg)) {
                foreach ($arg as $item) {
                    $n = Values::toNumber($item);
                    if ($n !== null) {
                        $numbers[] = $n;
                    }
                }
            } else {
                $n = Values::toNumber($arg);
                if ($n !== null) {
                    $numbers[] = $n;
                }
            }
        }

        return $numbers;
    }

    /**
     * Legacy v0.3.0 v1 evaluator — preserved unmodified in behavior for baseline parity fixtures.
     *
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

        $interval = new \DateInterval('P'.abs($days).'D');
        $result = $days >= 0 ? $dt->add($interval) : $dt->sub($interval);

        return $result->format('Y-m-d');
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
