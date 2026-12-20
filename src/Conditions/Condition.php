<?php

declare(strict_types=1);

namespace Eidos\Forms\Conditions;

use Eidos\Forms\Enums\Operator;

final readonly class Condition
{
    private const UNARY_OPERATORS = [
        Operator::Filled,
        Operator::Empty,
        Operator::IsTrue,
        Operator::IsFalse,
    ];

    /**
     * @param list<self> $children
     */
    private function __construct(
        public ?Operator $operator = null,
        public ?string $field = null,
        public mixed $value = null,
        public ?string $combinator = null,
        public array $children = [],
    ) {}

    public static function where(string $field, Operator|string $operator, mixed $value = null): self
    {
        $op = $operator instanceof Operator ? $operator : Operator::from($operator);

        return new self(
            operator: $op,
            field: $field,
            value: $value,
        );
    }

    public static function equals(string $field, mixed $value): self
    {
        return self::where($field, Operator::Equals, $value);
    }

    public static function notEquals(string $field, mixed $value): self
    {
        return self::where($field, Operator::NotEquals, $value);
    }

    /**
     * @param list<mixed> $values
     */
    public static function in(string $field, array $values): self
    {
        return self::where($field, Operator::In, array_values($values));
    }

    /**
     * @param list<mixed> $values
     */
    public static function notIn(string $field, array $values): self
    {
        return self::where($field, Operator::NotIn, array_values($values));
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

    public static function contains(string $field, mixed $value): self
    {
        return self::where($field, Operator::Contains, $value);
    }

    public static function notContains(string $field, mixed $value): self
    {
        return self::where($field, Operator::NotContains, $value);
    }

    public static function startsWith(string $field, string $value): self
    {
        return self::where($field, Operator::StartsWith, $value);
    }

    public static function endsWith(string $field, string $value): self
    {
        return self::where($field, Operator::EndsWith, $value);
    }

    public static function regex(string $field, string $pattern): self
    {
        return self::where($field, Operator::Regex, $pattern);
    }

    public static function and(self ...$conditions): self
    {
        return new self(
            combinator: 'and',
            children: array_values($conditions),
        );
    }

    public static function or(self ...$conditions): self
    {
        return new self(
            combinator: 'or',
            children: array_values($conditions),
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
     * @param list<self> $conditions
     */
    public static function all(array $conditions): self
    {
        return new self(
            combinator: 'and',
            children: array_values($conditions),
        );
    }

    /**
     * @param list<self> $conditions
     */
    public static function any(array $conditions): self
    {
        return new self(
            combinator: 'or',
            children: array_values($conditions),
        );
    }

    /**
     * @param array<string, mixed> $ast
     */
    public static function fromArray(array $ast): self
    {
        if (array_key_exists('and', $ast)) {
            $children = $ast['and'];
            if (! is_array($children)) {
                throw new \InvalidArgumentException('Condition [and] combinator must be a list of conditions.');
            }

            return self::all(self::parseChildren($children));
        }

        if (array_key_exists('or', $ast)) {
            $children = $ast['or'];
            if (! is_array($children)) {
                throw new \InvalidArgumentException('Condition [or] combinator must be a list of conditions.');
            }

            return self::any(self::parseChildren($children));
        }

        if (array_key_exists('not', $ast)) {
            $inner = $ast['not'];
            if (! is_array($inner)) {
                throw new \InvalidArgumentException('Condition [not] combinator must contain a condition array.');
            }

            /** @var array<string, mixed> $inner */
            return self::not(self::fromArray($inner));
        }

        $op = $ast['op'] ?? null;
        $field = $ast['field'] ?? null;

        if (! is_string($op) || ! is_string($field) || $field === '') {
            throw new \InvalidArgumentException('Leaf condition requires string [op] and non-empty string [field].');
        }

        $operator = Operator::tryFrom($op);
        if ($operator === null) {
            throw new \InvalidArgumentException("Unsupported condition operator [{$op}].");
        }

        return new self(
            operator: $operator,
            field: $field,
            value: $ast['value'] ?? null,
        );
    }

    /**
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

        $operator = $this->operator ?? Operator::Equals;
        $payload = [
            'op' => $operator->value,
            'field' => $this->field ?? '',
        ];

        if (! in_array($operator, self::UNARY_OPERATORS, true)) {
            $payload['value'] = $this->value;
        }

        return $payload;
    }

    /**
     * Extract deduplicated field paths referenced by this condition tree.
     *
     * @return list<string>
     */
    public function getDependencies(): array
    {
        if ($this->combinator !== null) {
            $deps = [];
            foreach ($this->children as $child) {
                foreach ($child->getDependencies() as $dep) {
                    $deps[$dep] = true;
                }
            }

            return array_keys($deps);
        }

        return $this->field !== null && $this->field !== '' ? [$this->field] : [];
    }

    /**
     * @param array<mixed, mixed> $children
     * @return list<self>
     */
    private static function parseChildren(array $children): array
    {
        $parsed = [];
        foreach ($children as $child) {
            if (! is_array($child)) {
                throw new \InvalidArgumentException('Combinator children must be condition arrays.');
            }

            /** @var array<string, mixed> $child */
            $parsed[] = self::fromArray($child);
        }

        return $parsed;
    }
}
