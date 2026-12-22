<?php

declare(strict_types=1);

namespace Eidos\Forms\Conditions;

use Closure;
use Eidos\Forms\Engine\ConditionCompiler;
use Eidos\Forms\Engine\PortableRegex;
use Eidos\Forms\Enums\Operator;
use Eidos\Forms\Exceptions\InvalidConditionException;
use JsonSerializable;

final readonly class Condition implements JsonSerializable
{
    /** @var list<Operator> */
    private const UNARY_OPERATORS = [
        Operator::Filled,
        Operator::Empty,
        Operator::IsTrue,
        Operator::IsFalse,
    ];

    /** @var list<string> */
    private const COUNT_CMPS = ['equals', 'not_equals', 'gt', 'gte', 'lt', 'lte', 'between'];

    /**
     * @param  list<self>  $children
     */
    private function __construct(
        public ?Operator $operator = null,
        public ?string $field = null,
        public mixed $value = null,
        public ?string $combinator = null,
        public array $children = [],
        public bool $ci = false,
        public ?string $valueField = null,
        public ?string $flags = null,
        public ?string $cmp = null,
        public ?self $where = null,
        public ?string $serverKey = null,
        public ?bool $constValue = null,
    ) {}

    public static function where(string $field, Operator|string $operator, mixed $value = null, bool $ci = false): self
    {
        $op = $operator instanceof Operator ? $operator : Operator::tryFrom($operator);
        if ($op === null) {
            throw new InvalidConditionException("Unsupported condition operator [{$operator}].");
        }

        return new self(
            operator: $op,
            field: $field,
            value: $value instanceof RelativeDate ? $value->toArray() : $value,
            ci: $ci,
        );
    }

    public static function whereField(string $field, Operator|string $operator, string $otherPath, bool $ci = false): self
    {
        $op = $operator instanceof Operator ? $operator : Operator::tryFrom($operator);
        if ($op === null) {
            throw new InvalidConditionException("Unsupported condition operator [{$operator}].");
        }

        return new self(
            operator: $op,
            field: $field,
            ci: $ci,
            valueField: $otherPath,
        );
    }

    public static function equals(string $field, mixed $value, bool $ci = false): self
    {
        return self::where($field, Operator::Equals, $value, $ci);
    }

    public static function notEquals(string $field, mixed $value, bool $ci = false): self
    {
        return self::where($field, Operator::NotEquals, $value, $ci);
    }

    /**
     * @param  list<mixed>  $values
     */
    public static function in(string $field, array $values, bool $ci = false): self
    {
        return self::where($field, Operator::In, $values, $ci);
    }

    /**
     * @param  list<mixed>  $values
     */
    public static function notIn(string $field, array $values, bool $ci = false): self
    {
        return self::where($field, Operator::NotIn, $values, $ci);
    }

    public static function gt(string $field, mixed $value): self
    {
        return self::where($field, Operator::Gt, $value);
    }

    public static function gte(string $field, mixed $value): self
    {
        return self::where($field, Operator::Gte, $value);
    }

    public static function lt(string $field, mixed $value): self
    {
        return self::where($field, Operator::Lt, $value);
    }

    public static function lte(string $field, mixed $value): self
    {
        return self::where($field, Operator::Lte, $value);
    }

    public static function filled(string $field): self
    {
        return self::where($field, Operator::Filled);
    }

    public static function empty(string $field): self
    {
        return self::where($field, Operator::Empty);
    }

    public static function isTrue(string $field): self
    {
        return self::where($field, Operator::IsTrue);
    }

    public static function isFalse(string $field): self
    {
        return self::where($field, Operator::IsFalse);
    }

    public static function contains(string $field, mixed $value, bool $ci = false): self
    {
        return self::where($field, Operator::Contains, $value, $ci);
    }

    public static function notContains(string $field, mixed $value, bool $ci = false): self
    {
        return self::where($field, Operator::NotContains, $value, $ci);
    }

    public static function startsWith(string $field, string $value, bool $ci = false): self
    {
        return self::where($field, Operator::StartsWith, $value, $ci);
    }

    public static function endsWith(string $field, string $value, bool $ci = false): self
    {
        return self::where($field, Operator::EndsWith, $value, $ci);
    }

    public static function regex(string $field, string $pattern, bool $caseInsensitive = false): self
    {
        PortableRegex::compile($pattern);

        return new self(
            operator: Operator::Regex,
            field: $field,
            value: $pattern,
            flags: $caseInsensitive ? 'i' : null,
        );
    }

    public static function server(string $key): self
    {
        if ($key === '') {
            throw new InvalidConditionException('Server condition key cannot be empty.');
        }

        return new self(
            combinator: 'server',
            serverKey: $key,
        );
    }

    public static function always(): self
    {
        return new self(
            combinator: 'const',
            constValue: true,
        );
    }

    public static function never(): self
    {
        return new self(
            combinator: 'const',
            constValue: false,
        );
    }

    /**
     * Variadic (`Condition::and($a, $b)`) or single array (`Condition::and([$a, $b])`).
     *
     * @param  self|list<self>  ...$conditions
     */
    public static function and(self|array ...$conditions): self
    {
        return new self(
            combinator: 'and',
            children: self::normalizeCombinatorArgs($conditions, 'and'),
        );
    }

    /**
     * Variadic (`Condition::or($a, $b)`) or single array (`Condition::or([$a, $b])`).
     *
     * @param  self|list<self>  ...$conditions
     */
    public static function or(self|array ...$conditions): self
    {
        return new self(
            combinator: 'or',
            children: self::normalizeCombinatorArgs($conditions, 'or'),
        );
    }

    public static function not(self $condition): self
    {
        return new self(
            combinator: 'not',
            children: [$condition],
        );
    }

    /**
     * Overloaded by first argument type (Approved Default #1):
     * - `array`: legacy v0.3.0 combinator alias for `Condition::and([...])`
     * - `string`: E10 repeater quantifier `all(repeaterPath, whereOrOp, value)`
     *
     * @param  list<self>|string  $conditionsOrRepeaterPath
     * @param  (Closure(ConditionScope): self)|self|Operator|string|null  $whereOrOp
     */
    public static function all(
        array|string $conditionsOrRepeaterPath,
        Closure|self|Operator|string|null $whereOrOp = null,
        mixed $value = null,
    ): self {
        if (is_array($conditionsOrRepeaterPath)) {
            return new self(
                combinator: 'and',
                children: array_values($conditionsOrRepeaterPath),
            );
        }

        return self::buildQuantifier('all', $conditionsOrRepeaterPath, $whereOrOp, $value);
    }

    /**
     * Overloaded by first argument type (Approved Default #1):
     * - `array`: legacy v0.3.0 combinator alias for `Condition::or([...])`
     * - `string`: E10 repeater quantifier `any(repeaterPath, whereOrOp, value)`
     *
     * @param  list<self>|string  $conditionsOrRepeaterPath
     * @param  (Closure(ConditionScope): self)|self|Operator|string|null  $whereOrOp
     */
    public static function any(
        array|string $conditionsOrRepeaterPath,
        Closure|self|Operator|string|null $whereOrOp = null,
        mixed $value = null,
    ): self {
        if (is_array($conditionsOrRepeaterPath)) {
            return new self(
                combinator: 'or',
                children: array_values($conditionsOrRepeaterPath),
            );
        }

        return self::buildQuantifier('any', $conditionsOrRepeaterPath, $whereOrOp, $value);
    }

    /**
     * E10 repeater quantifier `none(repeaterPath, whereOrOp, value)`.
     *
     * @param  (Closure(ConditionScope): self)|self|Operator|string  $whereOrOp
     */
    public static function none(
        string $repeaterPath,
        Closure|self|Operator|string $whereOrOp,
        mixed $value = null,
    ): self {
        return self::buildQuantifier('none', $repeaterPath, $whereOrOp, $value);
    }

    /**
     * E10 repeater quantifier `count(repeaterPath, cmp, value, where?)`.
     *
     * @param  int|array{0: int|float|null, 1: int|float|null}  $value
     * @param  (Closure(ConditionScope): self)|self|null  $where
     */
    public static function count(
        string $repeaterPath,
        Operator|string $cmp,
        int|array $value,
        Closure|self|null $where = null,
    ): self {
        $cmpValue = $cmp instanceof Operator ? $cmp->value : $cmp;
        if (! in_array($cmpValue, self::COUNT_CMPS, true)) {
            throw new InvalidConditionException("Unsupported count comparator [{$cmpValue}].");
        }

        if ($cmpValue === 'between' && (! is_array($value) || ! array_is_list($value) || count($value) !== 2)) {
            throw new InvalidConditionException('Count [between] requires a 2-element list [lo, hi].');
        }

        $whereNode = self::resolveOptionalWhere($where);

        return new self(
            field: $repeaterPath,
            value: $value,
            combinator: 'count',
            cmp: $cmpValue,
            where: $whereNode,
        );
    }

    /**
     * E10 repeater quantifier `countField(repeaterPath, cmp, valueField, where?)`.
     *
     * @param  (Closure(ConditionScope): self)|self|null  $where
     */
    public static function countField(
        string $repeaterPath,
        Operator|string $cmp,
        string $valueField,
        Closure|self|null $where = null,
    ): self {
        $cmpValue = $cmp instanceof Operator ? $cmp->value : $cmp;
        if (! in_array($cmpValue, self::COUNT_CMPS, true) || $cmpValue === 'between') {
            throw new InvalidConditionException("Unsupported countField comparator [{$cmpValue}].");
        }

        $whereNode = self::resolveOptionalWhere($where);

        return new self(
            field: $repeaterPath,
            combinator: 'count',
            valueField: $valueField,
            cmp: $cmpValue,
            where: $whereNode,
        );
    }

    public function andWhere(string $path, Operator|string $op, mixed $value = null, bool $ci = false): self
    {
        $leaf = self::where($path, $op, $value, $ci);

        if ($this->combinator === 'and') {
            return new self(
                combinator: 'and',
                children: [...$this->children, $leaf],
            );
        }

        return self::and($this, $leaf);
    }

    public function orWhere(string $path, Operator|string $op, mixed $value = null, bool $ci = false): self
    {
        $leaf = self::where($path, $op, $value, $ci);

        if ($this->combinator === 'or') {
            return new self(
                combinator: 'or',
                children: [...$this->children, $leaf],
            );
        }

        return self::or($this, $leaf);
    }

    /**
     * Parse BOTH legacy `{and/or/not}` AND E10 `{op:'and'|'or'|'not'|'const'|'server'|'any'|'all'|'none'|'count', ...}` ASTs.
     *
     * @param  array<string, mixed>  $ast
     */
    public static function fromArray(array $ast): self
    {
        if (array_key_exists('and', $ast) && ! isset($ast['op'])) {
            $children = $ast['and'];
            if (! is_array($children)) {
                throw new InvalidConditionException('Condition [and] combinator must be a list of conditions.');
            }

            return new self(combinator: 'and', children: self::parseChildren($children));
        }

        if (array_key_exists('or', $ast) && ! isset($ast['op'])) {
            $children = $ast['or'];
            if (! is_array($children)) {
                throw new InvalidConditionException('Condition [or] combinator must be a list of conditions.');
            }

            return new self(combinator: 'or', children: self::parseChildren($children));
        }

        if (array_key_exists('not', $ast) && ! isset($ast['op'])) {
            $inner = $ast['not'];
            if (! is_array($inner)) {
                throw new InvalidConditionException('Condition [not] combinator must contain a condition array.');
            }

            /** @var array<string, mixed> $inner */
            return self::not(self::fromArray($inner));
        }

        $op = $ast['op'] ?? null;
        if (! is_string($op) || $op === '') {
            throw new InvalidConditionException('Leaf condition requires string [op] and non-empty string [field].');
        }

        if ($op === 'and' || $op === 'or') {
            $rules = $ast['rules'] ?? null;
            if (! is_array($rules)) {
                throw new InvalidConditionException("Condition [{$op}] combinator requires a list [rules].");
            }

            return new self(combinator: $op, children: self::parseChildren($rules));
        }

        if ($op === 'not') {
            $rule = $ast['rule'] ?? null;
            if (! is_array($rule)) {
                throw new InvalidConditionException('Condition [not] combinator requires a condition array [rule].');
            }

            /** @var array<string, mixed> $rule */
            return self::not(self::fromArray($rule));
        }

        if ($op === 'const') {
            $value = $ast['value'] ?? null;
            if (! is_bool($value)) {
                throw new InvalidConditionException('Condition [const] requires a boolean [value].');
            }

            return new self(combinator: 'const', constValue: $value);
        }

        if ($op === 'server') {
            $key = $ast['key'] ?? null;
            if (! is_string($key) || $key === '') {
                throw new InvalidConditionException('Condition [server] requires a non-empty string [key].');
            }

            return new self(combinator: 'server', serverKey: $key);
        }

        $field = $ast['field'] ?? null;
        if (! is_string($field) || $field === '') {
            throw new InvalidConditionException('Leaf condition requires string [op] and non-empty string [field].');
        }

        if ($op === 'any' || $op === 'all' || $op === 'none') {
            $where = $ast['where'] ?? null;
            if (! is_array($where)) {
                throw new InvalidConditionException("Quantifier [{$op}] requires a condition array [where].");
            }

            /** @var array<string, mixed> $where */
            return new self(
                field: $field,
                combinator: $op,
                where: self::fromArray($where),
            );
        }

        if ($op === 'count') {
            $cmp = $ast['cmp'] ?? null;
            if (! is_string($cmp) || ! in_array($cmp, self::COUNT_CMPS, true)) {
                throw new InvalidConditionException('Quantifier [count] requires a valid string [cmp].');
            }

            $where = null;
            if (isset($ast['where']) && $ast['where'] !== null) {
                if (! is_array($ast['where'])) {
                    throw new InvalidConditionException('Quantifier [count] [where] must be a condition array.');
                }
                /** @var array<string, mixed> $whereArr */
                $whereArr = $ast['where'];
                $where = self::fromArray($whereArr);
            }

            $valueField = isset($ast['valueField']) && is_string($ast['valueField']) && $ast['valueField'] !== ''
                ? $ast['valueField']
                : null;

            return new self(
                field: $field,
                value: $valueField !== null ? null : ($ast['value'] ?? null),
                combinator: 'count',
                valueField: $valueField,
                cmp: $cmp,
                where: $where,
            );
        }

        $operator = Operator::tryFrom($op);
        if ($operator === null) {
            throw new InvalidConditionException("Unsupported condition operator [{$op}].");
        }

        $valueField = isset($ast['valueField']) && is_string($ast['valueField']) && $ast['valueField'] !== ''
            ? $ast['valueField']
            : null;
        $ci = isset($ast['ci']) && $ast['ci'] === true;
        $flags = isset($ast['flags']) && is_string($ast['flags']) && $ast['flags'] !== ''
            ? $ast['flags']
            : null;
        $value = $valueField !== null ? null : ($ast['value'] ?? null);
        if ($value instanceof RelativeDate) {
            $value = $value->toArray();
        }

        return new self(
            operator: $operator,
            field: $field,
            value: $value,
            ci: $ci,
            valueField: $valueField,
            flags: $flags,
        );
    }

    /**
     * Backwards-compatible v0.3.0 array representation (`{and/or/not}` for combinators;
     * E10 keys for new v2 nodes).
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        if ($this->combinator === 'and' || $this->combinator === 'or') {
            return [
                $this->combinator => array_map(
                    static fn (self $child): array => $child->toArray(),
                    $this->children,
                ),
            ];
        }

        if ($this->combinator === 'not') {
            $child = $this->children[0] ?? null;

            return [
                'not' => $child?->toArray() ?? ['and' => []],
            ];
        }

        return $this->toCanonicalArray();
    }

    /**
     * E10 §9.1 canonical AST array with `{op:'and'|'or'|'not', ...}` and canonical key order.
     *
     * @return array<string, mixed>
     */
    public function toCanonicalArray(): array
    {
        if ($this->combinator === 'and' || $this->combinator === 'or') {
            return ConditionCompiler::orderKeys([
                'op' => $this->combinator,
                'rules' => array_map(
                    static fn (self $child): array => $child->toCanonicalArray(),
                    $this->children,
                ),
            ]);
        }

        if ($this->combinator === 'not') {
            $child = $this->children[0] ?? null;

            return ConditionCompiler::orderKeys([
                'op' => 'not',
                'rule' => $child?->toCanonicalArray() ?? ['op' => 'and', 'rules' => []],
            ]);
        }

        if ($this->combinator === 'const') {
            return ConditionCompiler::orderKeys([
                'op' => 'const',
                'value' => $this->constValue ?? false,
            ]);
        }

        if ($this->combinator === 'server') {
            return ConditionCompiler::orderKeys([
                'op' => 'server',
                'key' => $this->serverKey ?? '',
            ]);
        }

        if ($this->combinator === 'any' || $this->combinator === 'all' || $this->combinator === 'none') {
            return ConditionCompiler::orderKeys([
                'op' => $this->combinator,
                'field' => $this->field ?? '',
                'where' => $this->where?->toCanonicalArray() ?? ['op' => 'const', 'value' => true],
            ]);
        }

        if ($this->combinator === 'count') {
            $payload = [
                'op' => 'count',
                'field' => $this->field ?? '',
                'cmp' => $this->cmp ?? 'equals',
            ];

            if ($this->valueField !== null) {
                $payload['valueField'] = $this->valueField;
            } else {
                $payload['value'] = $this->value;
            }

            if ($this->where !== null) {
                $payload['where'] = $this->where->toCanonicalArray();
            }

            return ConditionCompiler::orderKeys($payload);
        }

        $operator = $this->operator ?? Operator::Equals;
        $payload = [
            'op' => $operator->value,
            'field' => $this->field ?? '',
        ];

        if (! in_array($operator, self::UNARY_OPERATORS, true)) {
            if ($this->valueField !== null) {
                $payload['valueField'] = $this->valueField;
            } else {
                $payload['value'] = $this->value instanceof RelativeDate ? $this->value->toArray() : $this->value;
            }
        }

        if ($this->ci) {
            $payload['ci'] = true;
        }

        if ($this->flags !== null && $this->flags !== '') {
            $payload['flags'] = $this->flags;
        }

        return ConditionCompiler::orderKeys($payload);
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toCanonicalArray();
    }

    /**
     * Extract deduplicated field paths referenced by this condition tree.
     *
     * @return list<string>
     */
    public function getDependencies(): array
    {
        $deps = [];
        $this->collectDependencies($deps);

        return array_keys($deps);
    }

    /**
     * @param  array<string, true>  $deps
     */
    private function collectDependencies(array &$deps): void
    {
        if ($this->combinator === 'and' || $this->combinator === 'or' || $this->combinator === 'not') {
            foreach ($this->children as $child) {
                $child->collectDependencies($deps);
            }

            return;
        }

        if ($this->combinator === 'const' || $this->combinator === 'server') {
            return;
        }

        if ($this->field !== null && $this->field !== '') {
            $deps[$this->field] = true;
        }

        if ($this->valueField !== null && $this->valueField !== '') {
            $deps[$this->valueField] = true;
        }

        if ($this->where !== null) {
            $whereDeps = [];
            $this->where->collectDependencies($whereDeps);
            $repeater = $this->field ?? '';
            foreach (array_keys($whereDeps) as $dep) {
                if (str_starts_with($dep, '$.') && $repeater !== '') {
                    $deps[$repeater.'.*.'.substr($dep, 2)] = true;
                } elseif (str_starts_with($dep, '../')) {
                    $deps[substr($dep, 3)] = true;
                } elseif ($dep !== '$index') {
                    $deps[$dep] = true;
                }
            }
        }
    }

    /**
     * @param  array<int, self|list<self>>  $conditions
     * @return list<self>
     */
    private static function normalizeCombinatorArgs(array $conditions, string $name): array
    {
        if (count($conditions) === 1 && is_array($conditions[0])) {
            $list = [];
            foreach ($conditions[0] as $item) {
                if (! $item instanceof self) {
                    throw new InvalidConditionException("Condition::{$name}() array elements must be Condition instances.");
                }
                $list[] = $item;
            }

            return $list;
        }

        $list = [];
        foreach ($conditions as $item) {
            if (! $item instanceof self) {
                throw new InvalidConditionException("Condition::{$name}() accepts Condition instances or a single list of Conditions.");
            }
            $list[] = $item;
        }

        return $list;
    }

    /**
     * @param  'any'|'all'|'none'  $quantifier
     * @param  (Closure(ConditionScope): self)|self|Operator|string|null  $whereOrOp
     */
    private static function buildQuantifier(
        string $quantifier,
        string $repeaterPath,
        Closure|self|Operator|string|null $whereOrOp,
        mixed $value,
    ): self {
        if ($whereOrOp instanceof Closure) {
            $where = $whereOrOp(new ConditionScope);
            if (! $where instanceof self) {
                throw new InvalidConditionException("Quantifier [{$quantifier}] closure must return a Condition instance.");
            }

            return new self(
                field: $repeaterPath,
                combinator: $quantifier,
                where: $where,
            );
        }

        if ($whereOrOp instanceof self) {
            return new self(
                field: $repeaterPath,
                combinator: $quantifier,
                where: $whereOrOp,
            );
        }

        if ($whereOrOp instanceof Operator || is_string($whereOrOp)) {
            $wildcardCount = substr_count($repeaterPath, '*');
            if ($wildcardCount > 1) {
                throw new InvalidConditionException('Nested wildcards require explicit Condition::any/all/none nesting.');
            }
            if ($wildcardCount === 0 || ! str_contains($repeaterPath, '.*.')) {
                throw new InvalidConditionException("Quantifier shorthand [{$repeaterPath}] must contain a single [.*.] segment.");
            }

            [$base, $rowField] = explode('.*.', $repeaterPath, 2);
            if ($base === '' || $rowField === '') {
                throw new InvalidConditionException("Invalid quantifier shorthand path [{$repeaterPath}].");
            }

            return new self(
                field: $base,
                combinator: $quantifier,
                where: self::where('$.'.$rowField, $whereOrOp, $value),
            );
        }

        throw new InvalidConditionException("Quantifier [{$quantifier}] requires a where closure, Condition, or operator shorthand.");
    }

    /**
     * @param  (Closure(ConditionScope): self)|self|null  $where
     */
    private static function resolveOptionalWhere(Closure|self|null $where): ?self
    {
        if ($where === null || $where instanceof self) {
            return $where;
        }

        $result = $where(new ConditionScope);
        if (! $result instanceof self) {
            throw new InvalidConditionException('Quantifier [count] where closure must return a Condition instance.');
        }

        return $result;
    }

    /**
     * @param  array<mixed, mixed>  $children
     * @return list<self>
     */
    private static function parseChildren(array $children): array
    {
        $parsed = [];
        foreach ($children as $child) {
            if (! is_array($child)) {
                throw new InvalidConditionException('Combinator children must be condition arrays.');
            }

            /** @var array<string, mixed> $child */
            $parsed[] = self::fromArray($child);
        }

        return $parsed;
    }
}
