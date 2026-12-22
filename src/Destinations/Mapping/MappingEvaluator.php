<?php

declare(strict_types=1);

namespace Eidos\Forms\Destinations\Mapping;

use Closure;
use Eidos\Forms\Conditions\ConditionEvaluator;
use Eidos\Forms\Destinations\DestinationPayloadSnapshot;
use Eidos\Forms\Formulas\FormulaEvaluator;
use Eidos\Forms\Support\AnswerPiper;
use Eidos\Forms\Support\PathResolver;

final class MappingEvaluator
{
    public function __construct(
        private readonly FormulaEvaluator $formulaEvaluator = new FormulaEvaluator,
        private readonly ConditionEvaluator $conditionEvaluator = new ConditionEvaluator,
    ) {}

    /**
     * Evaluate a mapping definition against a payload snapshot.
     *
     * @param  array<string, Map|string>  $mapping
     * @return array<string, mixed>
     */
    public function evaluate(
        array $mapping,
        DestinationPayloadSnapshot $payload,
        bool $skipEmpty = true,
    ): array {
        $result = [];

        foreach ($mapping as $target => $rawEntry) {
            $entry = Map::normalize($rawEntry);
            $whenAst = $entry->getWhenAst();
            if ($whenAst !== null && ! $this->conditionEvaluator->evaluate($whenAst, $payload->data)) {
                continue;
            }

            $value = $this->resolveValue($entry, $payload);

            foreach ($entry->getTransforms() as $transform) {
                $value = $this->applyTransform($value, $transform['op'], $transform['args']);
            }

            if ($skipEmpty && $this->isEmpty($value)) {
                continue;
            }

            $result[$target] = $value;
        }

        return $result;
    }

    /**
     * Evaluate a single Map entry or dot-path shorthand.
     */
    public function evaluateEntry(Map|string $entry, DestinationPayloadSnapshot $payload): mixed
    {
        $map = Map::normalize($entry);
        $whenAst = $map->getWhenAst();
        if ($whenAst !== null && ! $this->conditionEvaluator->evaluate($whenAst, $payload->data)) {
            return null;
        }

        $value = $this->resolveValue($map, $payload);

        foreach ($map->getTransforms() as $transform) {
            $value = $this->applyTransform($value, $transform['op'], $transform['args']);
        }

        return $value;
    }

    private function resolveValue(Map $entry, DestinationPayloadSnapshot $payload): mixed
    {
        return match ($entry->getSource()) {
            'field' => $this->resolveField($entry->getPath() ?? '', $payload->data),
            'meta' => $payload->metaValue($entry->getPath() ?? ''),
            'constant' => $entry->getConstantValue(),
            'formula' => $this->evaluateFormula($entry->getPath() ?? '', $payload->data),
            'template' => AnswerPiper::interpolate($entry->getPath() ?? '', $payload->data),
            'callback' => $this->invokeClosure($entry->getClosure(), $payload),
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function resolveField(string $path, array $data): mixed
    {
        if ($path === '') {
            return null;
        }

        if (str_contains($path, '*')) {
            return PathResolver::resolveWildcard($data, $path);
        }

        return PathResolver::get($data, $path);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function evaluateFormula(string $expression, array $data): mixed
    {
        if (trim($expression) === '') {
            return null;
        }

        return $this->formulaEvaluator->evaluate($expression, $data);
    }

    private function invokeClosure(?Closure $closure, DestinationPayloadSnapshot $payload): mixed
    {
        if ($closure === null) {
            return null;
        }

        return $closure($payload);
    }

    /**
     * @param  list<mixed>  $args
     */
    private function applyTransform(mixed $value, string $op, array $args): mixed
    {
        return match ($op) {
            'trim' => is_string($value) ? trim($value) : $value,
            'lower' => is_string($value) ? mb_strtolower($value, 'UTF-8') : $value,
            'upper' => is_string($value) ? mb_strtoupper($value, 'UTF-8') : $value,
            'default' => $this->isEmpty($value) ? ($args[0] ?? null) : $value,
            'map' => $this->applyLookup($value, $args[0] ?? []),
            'callable' => ($args[0] ?? null) instanceof Closure ? ($args[0])($value) : $value,
            'join' => $this->applyJoin($value, is_string($args[0] ?? null) ? $args[0] : ', '),
            'first' => is_array($value) ? ($value[array_key_first($value) ?? ''] ?? null) : $value,
            'count' => is_array($value) ? count($value) : ($this->isEmpty($value) ? 0 : 1),
            'format' => ($args[0] ?? null) instanceof MapFormat ? $args[0]->apply($value) : $value,
            'truncate' => $this->applyTruncate(
                $value,
                is_int($args[0] ?? null) ? $args[0] : 0,
                is_string($args[1] ?? null) ? $args[1] : '',
            ),
            'cast' => $this->applyCast($value, is_string($args[0] ?? null) ? $args[0] : 'string'),
            default => $value,
        };
    }

    private function applyLookup(mixed $value, mixed $lookup): mixed
    {
        if (! is_array($lookup) || (! is_string($value) && ! is_int($value))) {
            return $value;
        }

        return array_key_exists($value, $lookup) ? $lookup[$value] : $value;
    }

    private function applyJoin(mixed $value, string $separator): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $parts = [];
        foreach ($value as $item) {
            if ($item === null) {
                continue;
            }

            if (is_scalar($item)) {
                $string = (string) $item;
                if ($string !== '') {
                    $parts[] = $string;
                }
            }
        }

        return implode($separator, $parts);
    }

    private function applyTruncate(mixed $value, int $length, string $suffix): mixed
    {
        if (! is_string($value) || $length < 0) {
            return $value;
        }

        if (mb_strlen($value, 'UTF-8') <= $length) {
            return $value;
        }

        if ($suffix !== '' && mb_strlen($suffix, 'UTF-8') < $length) {
            return mb_substr($value, 0, $length - mb_strlen($suffix, 'UTF-8'), 'UTF-8').$suffix;
        }

        return mb_substr($value, 0, $length, 'UTF-8');
    }

    private function applyCast(mixed $value, string $type): mixed
    {
        if ($value === null) {
            return null;
        }

        return match ($type) {
            'string' => is_scalar($value) ? (string) $value : json_encode($value, JSON_THROW_ON_ERROR),
            'int' => is_numeric($value) ? (int) $value : 0,
            'float' => is_numeric($value) ? (float) $value : 0.0,
            'bool' => filter_var($value, FILTER_VALIDATE_BOOL),
            default => $value,
        };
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
}
