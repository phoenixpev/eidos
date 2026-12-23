<?php

declare(strict_types=1);

namespace Eidos\Forms\Engine;

use Eidos\Forms\Conditions\Condition;
use Eidos\Forms\Conditions\RelativeDate;
use Eidos\Forms\Enums\Operator;
use Eidos\Forms\Exceptions\InvalidConditionException;

/**
 * Validates and canonicalizes Condition ASTs according to E10 §0.10, §1, §2, §4, and §9.1.
 */
final class ConditionCompiler
{
    /** @var list<string> */
    private const COUNT_CMPS = ['equals', 'not_equals', 'gt', 'gte', 'lt', 'lte', 'between'];

    /** @var list<string> */
    private const PRESENCE_OPS = ['filled', 'empty', 'is_true', 'is_false'];

    /** @var list<string> */
    private const WINDOW_OPS = ['within_last_days', 'within_next_days'];

    /**
     * @param  Condition|array<string, mixed>  $ast
     * @param  array<string, true>|null  $repeaterPaths  Optional allowlist of template repeater paths for E_NOT_REPEATER checks.
     * @return array<string, mixed>
     */
    public function compile(
        Condition|array $ast,
        ?array $repeaterPaths = null,
        int $maxDepth = Engine::MAX_CONDITION_DEPTH,
        int $maxNodes = Engine::MAX_CONDITION_NODES,
        int $maxRegexLength = Engine::MAX_REGEX_PATTERN_LENGTH,
    ): array {
        $raw = $ast instanceof Condition ? $ast->toCanonicalArray() : $ast;
        $nodeCount = 0;

        return $this->compileNode($raw, 1, $nodeCount, $repeaterPaths, $maxDepth, $maxNodes, $maxRegexLength);
    }

    /**
     * Canonicalize key order recursively per E10 §9.1 (`op, field, cmp, value, valueField, ci, flags, where, rules, rule, key`).
     *
     * @param  array<string, mixed>  $node
     * @return array<string, mixed>
     */
    public static function orderKeys(array $node): array
    {
        $ordered = [];
        foreach (Engine::CONDITION_CANONICAL_KEY_ORDER as $key) {
            if (array_key_exists($key, $node)) {
                $ordered[$key] = $node[$key];
            }
        }

        foreach ($node as $key => $value) {
            if (! array_key_exists($key, $ordered)) {
                $ordered[$key] = $value;
            }
        }

        return $ordered;
    }

    /**
     * @param  array<mixed, mixed>  $node
     * @param  array<string, true>|null  $repeaterPaths
     * @return array<string, mixed>
     */
    private function compileNode(
        array $node,
        int $depth,
        int &$nodeCount,
        ?array $repeaterPaths,
        int $maxDepth,
        int $maxNodes,
        int $maxRegexLength,
    ): array {
        if ($depth > $maxDepth) {
            throw new InvalidConditionException(
                "Condition AST exceeds maximum depth of {$maxDepth}.",
                'condition_depth_exceeded',
                'E_DEPTH',
                ['maxDepth' => $maxDepth],
            );
        }

        $nodeCount++;
        if ($nodeCount > $maxNodes) {
            throw new InvalidConditionException(
                "Condition AST exceeds maximum node count of {$maxNodes}.",
                'condition_nodes_exceeded',
                'E_DEPTH',
                ['maxNodes' => $maxNodes],
            );
        }

        // Legacy combinator syntax support: {and: [...]}, {or: [...]}, {not: {...}}
        if (array_key_exists('and', $node) && ! isset($node['op'])) {
            $children = $node['and'];
            if (! is_array($children)) {
                throw new InvalidConditionException('Condition [and] combinator must be a list of conditions.');
            }

            return $this->compileCombinator('and', $children, $depth, $nodeCount, $repeaterPaths, $maxDepth, $maxNodes, $maxRegexLength);
        }

        if (array_key_exists('or', $node) && ! isset($node['op'])) {
            $children = $node['or'];
            if (! is_array($children)) {
                throw new InvalidConditionException('Condition [or] combinator must be a list of conditions.');
            }

            return $this->compileCombinator('or', $children, $depth, $nodeCount, $repeaterPaths, $maxDepth, $maxNodes, $maxRegexLength);
        }

        if (array_key_exists('not', $node) && ! isset($node['op'])) {
            $inner = $node['not'];
            if (! is_array($inner)) {
                throw new InvalidConditionException('Condition [not] combinator must contain a condition array.');
            }

            return self::orderKeys([
                'op' => 'not',
                'rule' => $this->compileNode($inner, $depth + 1, $nodeCount, $repeaterPaths, $maxDepth, $maxNodes, $maxRegexLength),
            ]);
        }

        $op = $node['op'] ?? null;
        if (! is_string($op) || $op === '') {
            throw new InvalidConditionException('Condition node requires a string [op].');
        }

        if ($op === 'and' || $op === 'or') {
            $rules = $node['rules'] ?? null;
            if (! is_array($rules)) {
                throw new InvalidConditionException("Combinator [{$op}] requires a list [rules].");
            }

            return $this->compileCombinator($op, $rules, $depth, $nodeCount, $repeaterPaths, $maxDepth, $maxNodes, $maxRegexLength);
        }

        if ($op === 'not') {
            $rule = $node['rule'] ?? null;
            if (! is_array($rule)) {
                throw new InvalidConditionException('Combinator [not] requires a condition object [rule].');
            }

            return self::orderKeys([
                'op' => 'not',
                'rule' => $this->compileNode($rule, $depth + 1, $nodeCount, $repeaterPaths, $maxDepth, $maxNodes, $maxRegexLength),
            ]);
        }

        if ($op === 'const') {
            $value = $node['value'] ?? null;
            if (! is_bool($value)) {
                throw new InvalidConditionException('Condition [const] requires a boolean [value].');
            }

            return self::orderKeys([
                'op' => 'const',
                'value' => $value,
            ]);
        }

        if ($op === 'server') {
            $key = $node['key'] ?? null;
            if (! is_string($key) || $key === '') {
                throw new InvalidConditionException('Condition [server] requires a non-empty string [key].');
            }

            return self::orderKeys([
                'op' => 'server',
                'key' => $key,
            ]);
        }

        $field = $node['field'] ?? null;
        if (! is_string($field) || $field === '') {
            throw new InvalidConditionException("Condition [{$op}] requires a non-empty string [field].");
        }

        if ($op === 'any' || $op === 'all' || $op === 'none') {
            $this->assertRepeaterTarget($field, $repeaterPaths);
            $where = $node['where'] ?? null;
            if (! is_array($where)) {
                throw new InvalidConditionException("Quantifier [{$op}] requires a condition object [where].");
            }

            return self::orderKeys([
                'op' => $op,
                'field' => $field,
                'where' => $this->compileNode($where, $depth + 1, $nodeCount, $repeaterPaths, $maxDepth, $maxNodes, $maxRegexLength),
            ]);
        }

        if ($op === 'count') {
            return $this->compileCount($node, $field, $depth, $nodeCount, $repeaterPaths, $maxDepth, $maxNodes, $maxRegexLength);
        }

        $operator = Operator::tryFrom($op);
        if ($operator === null) {
            throw new InvalidConditionException("Unsupported condition operator [{$op}].");
        }

        $compiled = [
            'op' => $operator->value,
            'field' => $field,
        ];

        if (in_array($op, self::PRESENCE_OPS, true)) {
            return self::orderKeys($compiled);
        }

        if ($operator === Operator::Regex) {
            $pattern = $node['value'] ?? null;
            if (! is_string($pattern)) {
                throw new InvalidConditionException('Condition [regex] requires a string pattern [value].');
            }
            PortableRegex::compile($pattern, $maxRegexLength);
            $compiled['value'] = $pattern;

            if (array_key_exists('flags', $node) && $node['flags'] !== null && $node['flags'] !== '') {
                if ($node['flags'] !== 'i') {
                    throw new InvalidConditionException("Condition [regex] only supports flags 'i'.");
                }
                $compiled['flags'] = 'i';
            }

            return self::orderKeys($compiled);
        }

        if (in_array($op, self::WINDOW_OPS, true)) {
            $value = $node['value'] ?? null;
            if (! is_int($value) || $value < 0) {
                throw new InvalidConditionException("Condition [{$op}] requires a non-negative integer [value].");
            }
            $compiled['value'] = $value;

            return self::orderKeys($compiled);
        }

        $hasValue = array_key_exists('value', $node);
        $hasValueField = array_key_exists('valueField', $node) && $node['valueField'] !== null;

        if ($hasValue && $hasValueField) {
            throw new InvalidConditionException("Condition [{$op}] cannot specify both [value] and [valueField].");
        }

        if ($operator === Operator::Between) {
            $value = $node['value'] ?? null;
            if (! is_array($value) || ! array_is_list($value) || count($value) !== 2) {
                throw new InvalidConditionException('Condition [between] requires a 2-element list [lo, hi].');
            }
            $compiled['value'] = [
                $this->normalizeRelativeOperand($value[0]),
                $this->normalizeRelativeOperand($value[1]),
            ];

            return self::orderKeys($compiled);
        }

        if ($hasValueField) {
            $vf = $node['valueField'];
            if (! is_string($vf) || $vf === '') {
                throw new InvalidConditionException("Condition [{$op}] requires a non-empty string [valueField].");
            }
            $compiled['valueField'] = $vf;
        } else {
            $compiled['value'] = $this->normalizeRelativeOperand($node['value'] ?? null);
        }

        if (isset($node['ci']) && $node['ci'] === true) {
            $compiled['ci'] = true;
        }

        return self::orderKeys($compiled);
    }

    /**
     * @param  array<mixed, mixed>  $children
     * @param  array<string, true>|null  $repeaterPaths
     * @return array<string, mixed>
     */
    private function compileCombinator(
        string $op,
        array $children,
        int $depth,
        int &$nodeCount,
        ?array $repeaterPaths,
        int $maxDepth,
        int $maxNodes,
        int $maxRegexLength,
    ): array {
        $compiledRules = [];
        foreach ($children as $child) {
            if (! is_array($child)) {
                throw new InvalidConditionException("Combinator [{$op}] children must be condition arrays.");
            }
            $compiledRules[] = $this->compileNode($child, $depth + 1, $nodeCount, $repeaterPaths, $maxDepth, $maxNodes, $maxRegexLength);
        }

        return self::orderKeys([
            'op' => $op,
            'rules' => $compiledRules,
        ]);
    }

    /**
     * @param  array<mixed, mixed>  $node
     * @param  array<string, true>|null  $repeaterPaths
     * @return array<string, mixed>
     */
    private function compileCount(
        array $node,
        string $field,
        int $depth,
        int &$nodeCount,
        ?array $repeaterPaths,
        int $maxDepth,
        int $maxNodes,
        int $maxRegexLength,
    ): array {
        $this->assertRepeaterTarget($field, $repeaterPaths);

        $cmp = $node['cmp'] ?? null;
        if (! is_string($cmp) || ! in_array($cmp, self::COUNT_CMPS, true)) {
            throw new InvalidConditionException('Quantifier [count] requires [cmp] in {equals, not_equals, gt, gte, lt, lte, between}.');
        }

        $compiled = [
            'op' => 'count',
            'field' => $field,
            'cmp' => $cmp,
        ];

        $hasValueField = array_key_exists('valueField', $node) && $node['valueField'] !== null;
        $hasValue = array_key_exists('value', $node);

        if ($hasValue && $hasValueField) {
            throw new InvalidConditionException('Quantifier [count] cannot specify both [value] and [valueField].');
        }

        if ($cmp === 'between') {
            $value = $node['value'] ?? null;
            if (! is_array($value) || ! array_is_list($value) || count($value) !== 2) {
                throw new InvalidConditionException('Quantifier [count] with [between] requires a 2-element list [lo, hi].');
            }
            $compiled['value'] = [$value[0], $value[1]];
        } elseif ($hasValueField) {
            $vf = $node['valueField'];
            if (! is_string($vf) || $vf === '') {
                throw new InvalidConditionException('Quantifier [count] requires a non-empty string [valueField].');
            }
            $compiled['valueField'] = $vf;
        } elseif ($hasValue) {
            $compiled['value'] = $node['value'];
        } else {
            throw new InvalidConditionException('Quantifier [count] requires [value] or [valueField].');
        }

        if (isset($node['where'])) {
            if (! is_array($node['where'])) {
                throw new InvalidConditionException('Quantifier [count] [where] must be a condition object.');
            }
            $compiled['where'] = $this->compileNode($node['where'], $depth + 1, $nodeCount, $repeaterPaths, $maxDepth, $maxNodes, $maxRegexLength);
        }

        return self::orderKeys($compiled);
    }

    /**
     * @param  array<string, true>|null  $repeaterPaths
     */
    private function assertRepeaterTarget(string $field, ?array $repeaterPaths): void
    {
        if ($repeaterPaths === null) {
            return;
        }

        if (! isset($repeaterPaths[$field])) {
            throw new InvalidConditionException(
                "Quantifier target [{$field}] is not a repeater field.",
                'E_NOT_REPEATER',
                null,
                ['field' => $field],
            );
        }
    }

    private function normalizeRelativeOperand(mixed $value): mixed
    {
        if ($value instanceof RelativeDate) {
            return $value->toArray();
        }

        if (is_array($value) && isset($value['relative'])) {
            $rel = $value['relative'];
            if ($rel === 'today') {
                $offset = $value['offsetDays'] ?? 0;
                if (! is_int($offset)) {
                    throw new InvalidConditionException('RelativeDate [today] offsetDays must be an integer.');
                }

                return ['relative' => 'today', 'offsetDays' => $offset];
            }
            if ($rel === 'now') {
                $offset = $value['offsetMinutes'] ?? 0;
                if (! is_int($offset)) {
                    throw new InvalidConditionException('RelativeDate [now] offsetMinutes must be an integer.');
                }

                return ['relative' => 'now', 'offsetMinutes' => $offset];
            }

            throw new InvalidConditionException('RelativeDate [relative] must be [today] or [now].');
        }

        return $value;
    }
}
