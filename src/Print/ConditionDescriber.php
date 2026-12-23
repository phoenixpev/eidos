<?php

declare(strict_types=1);

namespace Eidos\Forms\Print;

use Eidos\Forms\Contracts\ConditionDescriberContract;

/**
 * Canonical condition AST to human-readable sentence describer (plain text only, never HTML).
 */
final class ConditionDescriber implements ConditionDescriberContract
{
    private const int MAX_DEPTH = 3;

    /**
     * Translate a condition AST into a concise, localized human-readable sentence.
     *
     * @param  array<string, mixed>  $ast
     * @param  array<string, mixed>  $schema
     */
    public function describe(array $ast, array $schema, string $locale): ?string
    {
        if ($ast === []) {
            return null;
        }

        $meta = $this->indexSchema($schema);
        $clause = $this->describeNode($ast, $meta, $locale, 0);

        if ($clause === null) {
            return $this->translate(
                'form-builder::form-builder.print.answer_if_applies',
                'Answer if this applies to you.',
                [],
                $locale,
            );
        }

        if ($clause === '__server__') {
            return $this->translate(
                'form-builder::form-builder.print.office_use_conditional',
                'Office use: this question may apply depending on your other answers.',
                [],
                $locale,
            );
        }

        return $this->translate(
            'form-builder::form-builder.print.answer_only_if',
            'Answer only if :condition.',
            ['condition' => $clause],
            $locale,
        );
    }

    /**
     * Describe a step jump or early-end rule as a plain-text paper routing instruction.
     *
     * @param  array<string, mixed>  $rule
     * @param  array<string, mixed>  $schema
     */
    public function describeJumpRule(array $rule, array $schema, string $locale): ?string
    {
        $when = $rule['when'] ?? null;
        if (! is_array($when)) {
            return null;
        }

        /** @var array<string, mixed> $when */
        $meta = $this->indexSchema($schema);
        $clause = $this->describeNode($when, $meta, $locale, 0);

        if ($clause === null || $clause === '__server__') {
            return $this->translate(
                'form-builder::form-builder.print.office_use_conditional',
                'Office use: this question may apply depending on your other answers.',
                [],
                $locale,
            );
        }

        $type = $rule['type'] ?? '';
        if ($type === 'end_early') {
            return $this->translate(
                'form-builder::form-builder.print.if_end_early',
                'If :condition, stop and proceed to the end of this form.',
                ['condition' => $clause],
                $locale,
            );
        }

        $target = isset($rule['target']) && is_string($rule['target']) ? $rule['target'] : '';
        $targetLabel = $meta['steps'][$target] ?? $target;

        return $this->translate(
            'form-builder::form-builder.print.if_goto',
            'If :condition, go to :target.',
            ['condition' => $clause, 'target' => $targetLabel],
            $locale,
        );
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array{
     *     fields: array<string, array{label: string, number: string|null, options: array<string, string>}>,
     *     steps: array<string, string>,
     * }  $meta
     */
    private function describeNode(array $node, array $meta, string $locale, int $depth): ?string
    {
        if ($depth > self::MAX_DEPTH) {
            return null;
        }

        // Legacy combinators: {and: [...]}, {or: [...]}, {not: {...}}
        if (array_key_exists('and', $node) && ! isset($node['op'])) {
            return is_array($node['and'])
                ? $this->describeList($node['and'], 'and', $meta, $locale, $depth)
                : null;
        }

        if (array_key_exists('or', $node) && ! isset($node['op'])) {
            return is_array($node['or'])
                ? $this->describeList($node['or'], 'or', $meta, $locale, $depth)
                : null;
        }

        if (array_key_exists('not', $node) && ! isset($node['op'])) {
            if (! is_array($node['not'])) {
                return null;
            }

            /** @var array<string, mixed> $inner */
            $inner = $node['not'];
            $innerText = $this->describeNode($inner, $meta, $locale, $depth + 1);
            if ($innerText === null || $innerText === '__server__') {
                return $innerText;
            }

            return $this->translate(
                'form-builder::form-builder.print.not_condition',
                'not (:condition)',
                ['condition' => $innerText],
                $locale,
            );
        }

        $op = $node['op'] ?? null;
        if (! is_string($op) || $op === '') {
            return null;
        }

        if ($op === 'and' || $op === 'or') {
            $rules = $node['rules'] ?? null;

            return is_array($rules)
                ? $this->describeList($rules, $op, $meta, $locale, $depth)
                : null;
        }

        if ($op === 'not') {
            $rule = $node['rule'] ?? null;
            if (! is_array($rule)) {
                return null;
            }

            /** @var array<string, mixed> $rule */
            $innerText = $this->describeNode($rule, $meta, $locale, $depth + 1);
            if ($innerText === null || $innerText === '__server__') {
                return $innerText;
            }

            return $this->translate(
                'form-builder::form-builder.print.not_condition',
                'not (:condition)',
                ['condition' => $innerText],
                $locale,
            );
        }

        if ($op === 'server') {
            return '__server__';
        }

        if (in_array($op, ['const', 'regex', 'any', 'all', 'none', 'count'], true)) {
            return null;
        }

        $field = $node['field'] ?? null;
        if (! is_string($field) || $field === '') {
            return null;
        }

        // Computed variables ($risk_score, $context.*, $user.*) map to office-use guidance.
        if (str_starts_with($field, '$') && ! str_starts_with($field, '$.')) {
            return '__server__';
        }

        $fieldInfo = $meta['fields'][$field] ?? null;
        $fieldRef = $this->formatFieldReference($field, $fieldInfo, $locale);
        $valueField = isset($node['valueField']) && is_string($node['valueField']) && $node['valueField'] !== ''
            ? $node['valueField']
            : null;
        $rawValue = $node['value'] ?? null;

        if ($valueField !== null) {
            if (str_starts_with($valueField, '$') && ! str_starts_with($valueField, '$.')) {
                return '__server__';
            }

            $valueText = $this->formatFieldReference($valueField, $meta['fields'][$valueField] ?? null, $locale);
        } else {
            $valueText = $this->formatValue($rawValue, $fieldInfo['options'] ?? []);
        }

        return match ($op) {
            'equals' => $this->translate('form-builder::form-builder.print.op_equals', ':field is :value', ['field' => $fieldRef, 'value' => $valueText], $locale),
            'not_equals' => $this->translate('form-builder::form-builder.print.op_not_equals', ':field is not :value', ['field' => $fieldRef, 'value' => $valueText], $locale),
            'in' => $this->translate('form-builder::form-builder.print.op_in', ':field is one of :value', ['field' => $fieldRef, 'value' => $valueText], $locale),
            'not_in' => $this->translate('form-builder::form-builder.print.op_not_in', ':field is not one of :value', ['field' => $fieldRef, 'value' => $valueText], $locale),
            'gt' => $this->translate('form-builder::form-builder.print.op_gt', ':field is greater than :value', ['field' => $fieldRef, 'value' => $valueText], $locale),
            'gte' => $this->translate('form-builder::form-builder.print.op_gte', ':field is at least :value', ['field' => $fieldRef, 'value' => $valueText], $locale),
            'lt' => $this->translate('form-builder::form-builder.print.op_lt', ':field is less than :value', ['field' => $fieldRef, 'value' => $valueText], $locale),
            'lte' => $this->translate('form-builder::form-builder.print.op_lte', ':field is at most :value', ['field' => $fieldRef, 'value' => $valueText], $locale),
            'filled' => $this->translate('form-builder::form-builder.print.op_filled', ':field is answered', ['field' => $fieldRef], $locale),
            'empty' => $this->translate('form-builder::form-builder.print.op_empty', ':field is left blank', ['field' => $fieldRef], $locale),
            'is_true' => $this->translate('form-builder::form-builder.print.op_is_true', ':field is selected', ['field' => $fieldRef], $locale),
            'is_false' => $this->translate('form-builder::form-builder.print.op_is_false', ':field is not selected', ['field' => $fieldRef], $locale),
            'contains' => $this->translate('form-builder::form-builder.print.op_contains', ':field includes :value', ['field' => $fieldRef, 'value' => $valueText], $locale),
            'not_contains' => $this->translate('form-builder::form-builder.print.op_not_contains', ':field does not include :value', ['field' => $fieldRef, 'value' => $valueText], $locale),
            'starts_with' => $this->translate('form-builder::form-builder.print.op_starts_with', ':field starts with :value', ['field' => $fieldRef, 'value' => $valueText], $locale),
            'ends_with' => $this->translate('form-builder::form-builder.print.op_ends_with', ':field ends with :value', ['field' => $fieldRef, 'value' => $valueText], $locale),
            'before' => $this->translate('form-builder::form-builder.print.op_before', ':field is before :value', ['field' => $fieldRef, 'value' => $valueText], $locale),
            'after' => $this->translate('form-builder::form-builder.print.op_after', ':field is after :value', ['field' => $fieldRef, 'value' => $valueText], $locale),
            'on_or_before' => $this->translate('form-builder::form-builder.print.op_on_or_before', ':field is on or before :value', ['field' => $fieldRef, 'value' => $valueText], $locale),
            'on_or_after' => $this->translate('form-builder::form-builder.print.op_on_or_after', ':field is on or after :value', ['field' => $fieldRef, 'value' => $valueText], $locale),
            'within_last_days' => $this->translate('form-builder::form-builder.print.op_within_last_days', ':field is within the last :value days', ['field' => $fieldRef, 'value' => $valueText], $locale),
            'within_next_days' => $this->translate('form-builder::form-builder.print.op_within_next_days', ':field is within the next :value days', ['field' => $fieldRef, 'value' => $valueText], $locale),
            'between' => $this->describeBetween($fieldRef, $rawValue, $locale),
            'length_eq' => $this->translate('form-builder::form-builder.print.op_length_eq', ':field has length :value', ['field' => $fieldRef, 'value' => $valueText], $locale),
            'length_gt' => $this->translate('form-builder::form-builder.print.op_length_gt', ':field has length greater than :value', ['field' => $fieldRef, 'value' => $valueText], $locale),
            'length_gte' => $this->translate('form-builder::form-builder.print.op_length_gte', ':field has length at least :value', ['field' => $fieldRef, 'value' => $valueText], $locale),
            'length_lt' => $this->translate('form-builder::form-builder.print.op_length_lt', ':field has length less than :value', ['field' => $fieldRef, 'value' => $valueText], $locale),
            'length_lte' => $this->translate('form-builder::form-builder.print.op_length_lte', ':field has length at most :value', ['field' => $fieldRef, 'value' => $valueText], $locale),
            default => null,
        };
    }

    /**
     * @param  array<mixed, mixed>  $items
     * @param  array{
     *     fields: array<string, array{label: string, number: string|null, options: array<string, string>}>,
     *     steps: array<string, string>,
     * }  $meta
     */
    private function describeList(array $items, string $combinator, array $meta, string $locale, int $depth): ?string
    {
        if ($items === []) {
            return null;
        }

        $parts = [];
        foreach ($items as $item) {
            if (! is_array($item)) {
                return null;
            }

            /** @var array<string, mixed> $item */
            $described = $this->describeNode($item, $meta, $locale, $depth + 1);
            if ($described === null || $described === '__server__') {
                return $described;
            }

            $parts[] = $described;
        }

        $glue = $combinator === 'or'
            ? ' '.$this->translate('form-builder::form-builder.print.or', 'or', [], $locale).' '
            : ' '.$this->translate('form-builder::form-builder.print.and', 'and', [], $locale).' ';

        return implode($glue, $parts);
    }

    private function describeBetween(string $fieldRef, mixed $rawValue, string $locale): ?string
    {
        if (! is_array($rawValue) || ! array_is_list($rawValue) || count($rawValue) !== 2) {
            return null;
        }

        return $this->translate(
            'form-builder::form-builder.print.op_between',
            ':field is between :min and :max',
            [
                'field' => $fieldRef,
                'min' => $this->scalarToString($rawValue[0]),
                'max' => $this->scalarToString($rawValue[1]),
            ],
            $locale,
        );
    }

    /**
     * @param  array{label: string, number: string|null, options: array<string, string>}|null  $fieldInfo
     */
    private function formatFieldReference(string $path, ?array $fieldInfo, string $locale): string
    {
        $label = $fieldInfo !== null && $fieldInfo['label'] !== '' ? $fieldInfo['label'] : $path;
        $number = $fieldInfo['number'] ?? null;

        if ($number !== null && $number !== '') {
            return $this->translate(
                'form-builder::form-builder.print.question_ref',
                "':label' (question :number)",
                ['label' => $label, 'number' => $number],
                $locale,
            );
        }

        return "'{$label}'";
    }

    /**
     * @param  array<string, string>  $optionsMap
     */
    private function formatValue(mixed $value, array $optionsMap): string
    {
        if (is_array($value)) {
            $labels = [];
            foreach ($value as $item) {
                $key = $this->scalarToString($item);
                $labels[] = "'".($optionsMap[$key] ?? $key)."'";
            }

            return implode(', ', $labels);
        }

        $key = $this->scalarToString($value);

        return "'".($optionsMap[$key] ?? $key)."'";
    }

    private function scalarToString(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'Yes' : 'No';
        }

        if (is_string($value) || is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return '';
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return array{
     *     fields: array<string, array{label: string, number: string|null, options: array<string, string>}>,
     *     steps: array<string, string>,
     * }
     */
    private function indexSchema(array $schema): array
    {
        $fields = [];
        $steps = [];
        $nodes = $schema['nodes'] ?? $schema['schema'] ?? [];
        if (is_array($nodes)) {
            $this->walkSchemaNodes($nodes, $fields, $steps);
        }

        return [
            'fields' => $fields,
            'steps' => $steps,
        ];
    }

    /**
     * @param  array<mixed, mixed>  $nodes
     * @param  array<string, array{label: string, number: string|null, options: array<string, string>}>  $fields
     * @param  array<string, string>  $steps
     */
    private function walkSchemaNodes(array $nodes, array &$fields, array &$steps): void
    {
        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }

            $component = isset($node['component']) && is_string($node['component']) ? $node['component'] : '';
            $name = isset($node['name']) && is_string($node['name']) ? $node['name'] : '';
            $path = isset($node['path']) && is_string($node['path']) && $node['path'] !== '' ? $node['path'] : $name;
            $label = isset($node['label']) && is_string($node['label']) ? $node['label'] : $name;
            $number = null;
            if (isset($node['number']) && (is_string($node['number']) || is_int($node['number']))) {
                $number = (string) $node['number'];
            } elseif (isset($node['questionNumber']) && (is_string($node['questionNumber']) || is_int($node['questionNumber']))) {
                $number = (string) $node['questionNumber'];
            }

            if (in_array($component, ['step', 'task'], true) && $name !== '') {
                $steps[$name] = $label !== '' ? $label : $name;
            }

            if ($path !== '') {
                $optionsMap = [];
                $rawOptions = $node['options'] ?? ($node['props']['options'] ?? []);
                if (is_array($rawOptions)) {
                    foreach ($rawOptions as $option) {
                        if (is_array($option) && isset($option['value']) && (is_string($option['value']) || is_int($option['value']))) {
                            $optLabel = isset($option['label']) && is_string($option['label'])
                                ? $option['label']
                                : (string) $option['value'];
                            $optionsMap[(string) $option['value']] = $optLabel;
                        }
                    }
                }

                $fields[$path] = [
                    'label' => $label,
                    'number' => $number,
                    'options' => $optionsMap,
                ];
            }

            if (isset($node['children']) && is_array($node['children'])) {
                $this->walkSchemaNodes($node['children'], $fields, $steps);
            }
        }
    }

    /**
     * @param  array<string, string>  $replace
     */
    private function translate(string $key, string $fallback, array $replace, string $locale): string
    {
        if (function_exists('trans')) {
            $translated = trans($key, $replace, $locale);
            if (is_string($translated) && $translated !== '' && $translated !== $key) {
                return $translated;
            }
        }

        $result = $fallback;
        foreach ($replace as $placeholder => $value) {
            $result = str_replace(':'.$placeholder, $value, $result);
        }

        return $result;
    }
}
