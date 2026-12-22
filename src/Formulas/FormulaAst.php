<?php

declare(strict_types=1);

namespace Eidos\Forms\Formulas;

use Eidos\Forms\Exceptions\FormulaException;

final readonly class FormulaAst
{
    public const MAX_EXPRESSION_LENGTH = 2048;

    public const MAX_AST_DEPTH = 32;

    public const MAX_FUNCTION_ARGS = 32;

    public const MAX_WILDCARD_ITEMS = 10000;

    public const MAX_CONCAT_LENGTH = 16384;

    public const MAX_CASCADE_PASSES = 10;

    /** @var list<string> */
    public const UNARY_OPS = ['-', '+', '!'];

    /** @var list<string> */
    public const BINARY_OPS = ['+', '-', '*', '/', '%', '==', '!=', '<', '<=', '>', '>=', '&&', '||'];

    /** @var list<string> */
    public const FORBIDDEN_PATH_SEGMENTS = ['__proto__', 'constructor', 'prototype'];

    /** @var array<string, array{min: int, max: int}> */
    public const FUNCTION_ARITIES = [
        'round' => ['min' => 1, 'max' => 2],
        'floor' => ['min' => 1, 'max' => 1],
        'ceil' => ['min' => 1, 'max' => 1],
        'abs' => ['min' => 1, 'max' => 1],
        'min' => ['min' => 1, 'max' => self::MAX_FUNCTION_ARGS],
        'max' => ['min' => 1, 'max' => self::MAX_FUNCTION_ARGS],
        'clamp' => ['min' => 3, 'max' => 3],
        'sum' => ['min' => 1, 'max' => self::MAX_FUNCTION_ARGS],
        'avg' => ['min' => 1, 'max' => self::MAX_FUNCTION_ARGS],
        'count' => ['min' => 1, 'max' => 1],
        'countfilled' => ['min' => 1, 'max' => self::MAX_FUNCTION_ARGS],
        'iif' => ['min' => 3, 'max' => 3],
        'coalesce' => ['min' => 1, 'max' => self::MAX_FUNCTION_ARGS],
        'ifempty' => ['min' => 2, 'max' => 2],
        'today' => ['min' => 0, 'max' => 0],
        'adddays' => ['min' => 2, 'max' => 2],
        'diffdays' => ['min' => 2, 'max' => 2],
        'concat' => ['min' => 1, 'max' => self::MAX_FUNCTION_ARGS],
        'lower' => ['min' => 1, 'max' => 1],
        'upper' => ['min' => 1, 'max' => 1],
        'len' => ['min' => 1, 'max' => 1],
    ];

    /**
     * @param  'literal'|'ref'|'var'|'unary'|'binary'|'call'  $type
     * @param  list<self>  $args
     */
    private function __construct(
        public string $type,
        public int|float|string|bool|null $value = null,
        public ?string $path = null,
        public ?string $name = null,
        public ?string $op = null,
        public ?self $arg = null,
        public ?self $left = null,
        public ?self $right = null,
        public ?string $fn = null,
        public array $args = [],
    ) {}

    public static function literal(int|float|string|bool|null $value): self
    {
        if (is_float($value)) {
            if (! is_finite($value)) {
                throw FormulaException::invalidAst('Literal numeric value must be finite.');
            }
            if ($value == 0.0) {
                $value = 0.0;
            }
        }

        return new self(type: 'literal', value: $value);
    }

    public static function ref(string $path): self
    {
        self::validatePath($path);

        return new self(type: 'ref', path: $path);
    }

    public static function v2Ref(string $path): self
    {
        return new self(type: 'ref', path: $path);
    }

    public static function variable(string $name): self
    {
        self::validateVariableName($name);

        return new self(type: 'var', name: $name);
    }

    public static function v2Variable(string $name): self
    {
        return new self(type: 'var', name: $name);
    }

    public static function unary(string $op, self $arg): self
    {
        if (! in_array($op, self::UNARY_OPS, true)) {
            throw FormulaException::invalidAst("Unsupported unary operator [{$op}].");
        }

        return new self(type: 'unary', op: $op, arg: $arg);
    }

    public static function binary(string $op, self $left, self $right): self
    {
        if (! in_array($op, self::BINARY_OPS, true)) {
            throw FormulaException::invalidAst("Unsupported binary operator [{$op}].");
        }

        return new self(type: 'binary', op: $op, left: $left, right: $right);
    }

    /**
     * @param  list<self>  $args
     */
    public static function call(string $fn, array $args): self
    {
        self::validateFunctionCall($fn, count($args));

        return new self(type: 'call', fn: $fn, args: $args);
    }

    /**
     * @param  list<self>  $args
     */
    public static function v2Call(string $fn, array $args): self
    {
        return new self(type: 'call', fn: $fn, args: $args);
    }

    /**
     * @param  array<mixed, mixed>  $ast
     */
    public static function fromArray(array $ast, int $depth = 1): self
    {
        if ($depth > self::MAX_AST_DEPTH) {
            throw FormulaException::depthExceeded(self::MAX_AST_DEPTH);
        }

        $type = $ast['type'] ?? null;
        if (! is_string($type)) {
            throw FormulaException::invalidAst('Formula AST node requires a string [type].');
        }

        return match ($type) {
            'literal' => self::literalFromArray($ast),
            'ref' => self::refFromArray($ast),
            'var' => self::varFromArray($ast),
            'unary' => self::unaryFromArray($ast, $depth),
            'binary' => self::binaryFromArray($ast, $depth),
            'call' => self::callFromArray($ast, $depth),
            default => throw FormulaException::invalidAst("Unsupported formula AST node type [{$type}]."),
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return match ($this->type) {
            'literal' => [
                'type' => 'literal',
                'value' => $this->value,
            ],
            'ref' => [
                'type' => 'ref',
                'path' => $this->path ?? '',
            ],
            'var' => [
                'type' => 'var',
                'name' => $this->name ?? '',
            ],
            'unary' => [
                'type' => 'unary',
                'op' => $this->op ?? '-',
                'arg' => $this->arg?->toArray() ?? ['type' => 'literal', 'value' => null],
            ],
            'binary' => [
                'type' => 'binary',
                'op' => $this->op ?? '+',
                'left' => $this->left?->toArray() ?? ['type' => 'literal', 'value' => null],
                'right' => $this->right?->toArray() ?? ['type' => 'literal', 'value' => null],
            ],
            'call' => [
                'type' => 'call',
                'fn' => $this->fn ?? '',
                'args' => array_map(
                    static fn (self $arg): array => $arg->toArray(),
                    $this->args,
                ),
            ],
        };
    }

    /**
     * Compute tree depth where a leaf node (literal, ref, var, zero-arg call) has depth 1.
     */
    public function depth(): int
    {
        return match ($this->type) {
            'literal', 'ref', 'var' => 1,
            'unary' => 1 + ($this->arg?->depth() ?? 0),
            'binary' => 1 + max($this->left?->depth() ?? 0, $this->right?->depth() ?? 0),
            'call' => $this->args === []
                ? 1
                : 1 + max(array_map(static fn (self $arg): int => $arg->depth(), $this->args)),
        };
    }

    /**
     * Count total AST nodes in this subtree.
     */
    public function nodeCount(): int
    {
        return match ($this->type) {
            'literal', 'ref', 'var' => 1,
            'unary' => 1 + ($this->arg?->nodeCount() ?? 0),
            'binary' => 1 + ($this->left?->nodeCount() ?? 0) + ($this->right?->nodeCount() ?? 0),
            'call' => 1 + array_sum(array_map(static fn (self $arg): int => $arg->nodeCount(), $this->args)),
        };
    }

    /**
     * Extract deduplicated field paths and computed variable names (without leading `$`).
     *
     * @return array{fields: list<string>, variables: list<string>}
     */
    public function getDependencies(): array
    {
        $fields = [];
        $seenFields = [];
        $variables = [];
        $seenVariables = [];

        $this->collectDependencies($fields, $seenFields, $variables, $seenVariables);

        return [
            'fields' => $fields,
            'variables' => $variables,
        ];
    }

    public static function validatePath(string $path): void
    {
        if ($path === '') {
            throw FormulaException::invalidPath($path, 'Path cannot be empty.');
        }

        $segmentPattern = '(?:[A-Za-z_][A-Za-z0-9_]*|[0-9]+|\*)';
        $segmentsPattern = $segmentPattern.'(?:\.'.$segmentPattern.')*';

        if (str_starts_with($path, '$.')) {
            $remainder = substr($path, 2);
            if (preg_match('/^'.$segmentsPattern.'\z/', $remainder) !== 1) {
                throw FormulaException::invalidPath($path);
            }
        } elseif (str_starts_with($path, '../')) {
            $remainder = $path;
            while (str_starts_with($remainder, '../')) {
                $remainder = substr($remainder, 3);
            }
            if (preg_match('/^'.$segmentsPattern.'\z/', $remainder) !== 1) {
                throw FormulaException::invalidPath($path);
            }
        } else {
            $rootPattern = '[A-Za-z_][A-Za-z0-9_]*(?:\.'.$segmentPattern.')*';
            if (preg_match('/^'.$rootPattern.'\z/', $path) !== 1) {
                throw FormulaException::invalidPath($path);
            }
            $remainder = $path;
        }

        foreach (explode('.', $remainder) as $segment) {
            if (in_array($segment, self::FORBIDDEN_PATH_SEGMENTS, true)) {
                throw FormulaException::invalidPath($path, "Forbidden path segment [{$segment}].");
            }
        }
    }

    public static function validateVariableName(string $name): void
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*\z/', $name) !== 1) {
            throw FormulaException::invalidPath('$'.$name, 'Invalid variable identifier.');
        }

        if (in_array($name, self::FORBIDDEN_PATH_SEGMENTS, true)) {
            throw FormulaException::invalidPath('$'.$name, "Forbidden variable name [{$name}].");
        }
    }

    public static function validateFunctionCall(string $fn, int $argCount): void
    {
        if (! array_key_exists($fn, self::FUNCTION_ARITIES)) {
            throw FormulaException::unknownFunction($fn);
        }

        $bounds = self::FUNCTION_ARITIES[$fn];
        if ($argCount > self::MAX_FUNCTION_ARGS || $argCount < $bounds['min'] || $argCount > $bounds['max']) {
            $expected = $bounds['min'] === $bounds['max']
                ? (string) $bounds['min']
                : "{$bounds['min']}..{$bounds['max']}";

            throw FormulaException::invalidArity($fn, $expected, $argCount);
        }
    }

    /**
     * @param  list<string>  $fields
     * @param  array<string, true>  $seenFields
     * @param  list<string>  $variables
     * @param  array<string, true>  $seenVariables
     */
    private function collectDependencies(
        array &$fields,
        array &$seenFields,
        array &$variables,
        array &$seenVariables,
    ): void {
        switch ($this->type) {
            case 'literal':
                return;
            case 'ref':
                $this->recordUnique($this->path, $fields, $seenFields);

                return;
            case 'var':
                $this->recordUnique($this->name, $variables, $seenVariables);

                return;
            case 'unary':
                $this->arg?->collectDependencies($fields, $seenFields, $variables, $seenVariables);

                return;
            case 'binary':
                $this->collectBinaryDependencies($fields, $seenFields, $variables, $seenVariables);

                return;
            case 'call':
                $this->collectCallDependencies($fields, $seenFields, $variables, $seenVariables);

                return;
        }
    }

    /**
     * @param  list<string>  $target
     * @param  array<string, true>  $seen
     */
    private function recordUnique(?string $item, array &$target, array &$seen): void
    {
        if ($item !== null && $item !== '' && ! isset($seen[$item])) {
            $seen[$item] = true;
            $target[] = $item;
        }
    }

    /**
     * @param  list<string>  $fields
     * @param  array<string, true>  $seenFields
     * @param  list<string>  $variables
     * @param  array<string, true>  $seenVariables
     */
    private function collectBinaryDependencies(
        array &$fields,
        array &$seenFields,
        array &$variables,
        array &$seenVariables,
    ): void {
        $this->left?->collectDependencies($fields, $seenFields, $variables, $seenVariables);
        $this->right?->collectDependencies($fields, $seenFields, $variables, $seenVariables);
    }

    /**
     * @param  list<string>  $fields
     * @param  array<string, true>  $seenFields
     * @param  list<string>  $variables
     * @param  array<string, true>  $seenVariables
     */
    private function collectCallDependencies(
        array &$fields,
        array &$seenFields,
        array &$variables,
        array &$seenVariables,
    ): void {
        if ($this->fn === 'field' && isset($this->args[0]) && $this->args[0]->type === 'literal' && is_string($this->args[0]->value)) {
            $this->recordUnique($this->args[0]->value, $fields, $seenFields);

            return;
        }

        foreach ($this->args as $arg) {
            $arg->collectDependencies($fields, $seenFields, $variables, $seenVariables);
        }
    }

    /**
     * @param  array<mixed, mixed>  $ast
     */
    private static function literalFromArray(array $ast): self
    {
        if (! array_key_exists('value', $ast)) {
            throw FormulaException::invalidAst('Literal AST node requires a [value] property.');
        }

        $value = $ast['value'];
        if (
            $value !== null
            && ! is_bool($value)
            && ! is_string($value)
            && ! is_int($value)
            && ! is_float($value)
        ) {
            throw FormulaException::invalidAst('Literal AST node [value] must be a scalar or null.');
        }

        return self::literal($value);
    }

    /**
     * @param  array<mixed, mixed>  $ast
     */
    private static function refFromArray(array $ast): self
    {
        $path = $ast['path'] ?? null;
        if (! is_string($path)) {
            throw FormulaException::invalidAst('Ref AST node requires a string [path].');
        }

        return self::ref($path);
    }

    /**
     * @param  array<mixed, mixed>  $ast
     */
    private static function varFromArray(array $ast): self
    {
        $name = $ast['name'] ?? null;
        if (! is_string($name)) {
            throw FormulaException::invalidAst('Var AST node requires a string [name].');
        }

        return self::variable($name);
    }

    /**
     * @param  array<mixed, mixed>  $ast
     */
    private static function unaryFromArray(array $ast, int $depth): self
    {
        $op = $ast['op'] ?? null;
        $arg = $ast['arg'] ?? null;

        if (! is_string($op) || ! is_array($arg)) {
            throw FormulaException::invalidAst('Unary AST node requires string [op] and array [arg].');
        }

        return self::unary($op, self::fromArray($arg, $depth + 1));
    }

    /**
     * @param  array<mixed, mixed>  $ast
     */
    private static function binaryFromArray(array $ast, int $depth): self
    {
        $op = $ast['op'] ?? null;
        $left = $ast['left'] ?? null;
        $right = $ast['right'] ?? null;

        if (! is_string($op) || ! is_array($left) || ! is_array($right)) {
            throw FormulaException::invalidAst('Binary AST node requires string [op] and array [left]/[right].');
        }

        return self::binary(
            $op,
            self::fromArray($left, $depth + 1),
            self::fromArray($right, $depth + 1),
        );
    }

    /**
     * @param  array<mixed, mixed>  $ast
     */
    private static function callFromArray(array $ast, int $depth): self
    {
        $fn = $ast['fn'] ?? null;
        $rawArgs = $ast['args'] ?? null;

        if (! is_string($fn)) {
            throw FormulaException::invalidAst('Call AST node requires a string [fn].');
        }

        if (! is_array($rawArgs) || ! array_is_list($rawArgs)) {
            throw FormulaException::invalidAst('Call AST node requires a list [args].');
        }

        self::validateFunctionCall($fn, count($rawArgs));

        $args = [];
        foreach ($rawArgs as $rawArg) {
            if (! is_array($rawArg)) {
                throw FormulaException::invalidAst('Call AST argument must be an array node.');
            }
            $args[] = self::fromArray($rawArg, $depth + 1);
        }

        return self::call($fn, $args);
    }
}
