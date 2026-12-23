<?php

declare(strict_types=1);

namespace Eidos\Forms\DevTools\Docs;

use Eidos\Forms\Contracts\ConditionDescriberContract;
use Eidos\Forms\DevTools\Snapshot\SchemaSnapshot;
use Eidos\Forms\Support\Graph\DependencyGraph;

/**
 * Builds FormDictionary models from SchemaSnapshot + DependencyGraph without importing
 * concrete print renderers (uses optional ConditionDescriberContract).
 */
final class FormDictionaryBuilder
{
    public function __construct(
        private readonly ?ConditionDescriberContract $conditionDescriber = null,
    ) {}

    public function build(SchemaSnapshot $snapshot, string $locale = 'en'): FormDictionary
    {
        $graph = DependencyGraph::fromSnapshot($snapshot);
        $rawFields = is_array($snapshot->content['fields'] ?? null) ? $snapshot->content['fields'] : [];
        ksort($rawFields, SORT_STRING);

        $schemaForDescriber = [
            'fields' => $rawFields,
            'computedVariables' => is_array($snapshot->content['computedVariables'] ?? null) ? $snapshot->content['computedVariables'] : [],
        ];

        $entries = [];
        foreach ($rawFields as $path => $field) {
            if (! is_string($path) || ! is_array($field)) {
                continue;
            }

            $entries[] = $this->buildFieldEntry($path, $field, $schemaForDescriber, $locale);
        }

        $middleware = [];
        if (is_array($snapshot->meta['middleware'] ?? null)) {
            foreach ($snapshot->meta['middleware'] as $entry) {
                if (is_string($entry) && $entry !== '') {
                    $middleware[] = $entry;
                }
            }
        }

        $computedVariables = [];
        if (is_array($snapshot->content['computedVariables'] ?? null)) {
            foreach ($snapshot->content['computedVariables'] as $name => $expr) {
                if (is_string($name) && is_string($expr)) {
                    $computedVariables[$name] = $expr;
                }
            }
        }
        ksort($computedVariables, SORT_STRING);

        return new FormDictionary(
            formKey: $snapshot->formKey,
            formClass: $snapshot->formClass,
            version: $snapshot->version,
            schemaHash: $snapshot->schemaHash,
            mode: is_string($snapshot->content['mode'] ?? null) ? $snapshot->content['mode'] : 'single_page',
            middleware: $middleware,
            profile: is_string($snapshot->meta['profile'] ?? null) ? $snapshot->meta['profile'] : null,
            fields: $entries,
            computedVariables: $computedVariables,
            graph: $graph,
        );
    }

    /**
     * @param  array<string, mixed>  $field
     * @param  array<string, mixed>  $schema
     */
    private function buildFieldEntry(string $path, array $field, array $schema, string $locale): FieldEntry
    {
        $label = is_string($field['label'] ?? null) && $field['label'] !== '' ? $field['label'] : $path;
        $component = is_string($field['component'] ?? null) ? $field['component'] : '—';
        $cast = is_string($field['cast'] ?? null) && $field['cast'] !== '' ? $this->classBasename($field['cast']) : '—';
        $typeCast = ($field['multiple'] ?? false) === true ? "{$component}[] / {$cast}" : ($cast !== '—' ? $cast : '—');

        $rawRules = is_array($field['rules'] ?? null) ? $field['rules'] : [];
        $hasRequired = false;
        $humanRules = [];
        foreach ($rawRules as $rule) {
            if (is_string($rule)) {
                if ($rule === 'required') {
                    $hasRequired = true;
                }
                $humanRules[] = $this->humanizeRule($rule);
            } elseif (is_array($rule) && is_string($rule['$rule'] ?? null)) {
                $humanRules[] = $this->classBasename($rule['$rule']);
            } elseif (is_array($rule) && is_string($rule['$dynamic'] ?? null)) {
                $humanRules[] = 'Custom rule (closure)';
            }
        }

        $requiredText = $hasRequired
            ? 'Yes'
            : (($field['requiredWhen'] ?? null) !== null ? 'Conditional' : 'No');

        $conditions = $this->describeConditions(
            is_array($field['conditions'] ?? null) ? $field['conditions'] : [],
            $schema,
            $locale,
        );

        $options = $this->describeOptions($field['options'] ?? null);

        $security = is_array($field['security'] ?? null) ? $field['security'] : [];
        $piiList = is_array($security['pii'] ?? null) ? array_values(array_filter($security['pii'], 'is_string')) : [];
        $pii = $piiList !== [] ? implode(', ', $piiList) : '—';
        $encrypted = ($security['encrypted'] ?? false) === true ? 'Yes' : 'No';
        $redacted = ($security['redacted'] ?? false) === true;
        $sensitive = ($security['sensitive'] ?? false) === true;
        $redactedSensitive = match (true) {
            $redacted && $sensitive => 'Redacted, Sensitive',
            $redacted => 'Redacted',
            $sensitive => 'Sensitive',
            default => 'No',
        };
        $autosave = ($security['excludeFromAutosave'] ?? false) === true ? 'No autosave' : 'Autosave';
        $drafts = ($security['excludeFromDrafts'] ?? false) === true ? 'No drafts' : 'Drafts';
        $retention = is_string($security['retention'] ?? null) && $security['retention'] !== '' ? $security['retention'] : '—';

        $auth = is_array($field['authorization'] ?? null) ? $field['authorization'] : [];
        $visibilityPolicy = $this->describePolicy($auth['canSee'] ?? null);
        $editPolicy = $this->describePolicy($auth['canEdit'] ?? null);
        $feature = $this->describeFeature($auth['feature'] ?? null);

        $notes = [];
        if (is_string($field['deprecated'] ?? null) && $field['deprecated'] !== '') {
            $notes[] = 'Deprecated: '.$field['deprecated'];
        }
        $aliases = is_array($field['aliasFrom'] ?? null) ? array_values(array_filter($field['aliasFrom'], 'is_string')) : [];
        if ($aliases !== []) {
            $notes[] = 'aliasFrom: '.implode(', ', $aliases);
        }
        if (($field['saved'] ?? true) === false) {
            $notes[] = 'saved(false)';
        }
        if (is_string($field['clearWhenHidden'] ?? null) && $field['clearWhenHidden'] !== '') {
            $notes[] = 'clearWhenHidden: '.$field['clearWhenHidden'];
        }
        if (($encrypted === 'Yes' || $redacted || $sensitive) && array_key_exists('default', $field) && $field['default'] !== null) {
            $notes[] = 'default: [redacted]';
        }

        return new FieldEntry(
            path: $path,
            label: $label,
            component: $component,
            typeCast: $typeCast,
            required: $requiredText,
            rules: $humanRules !== [] ? implode(', ', $humanRules) : '—',
            conditions: $conditions !== '' ? $conditions : '—',
            options: $options,
            pii: $pii,
            encrypted: $encrypted,
            redactedSensitive: $redactedSensitive,
            autosaveDrafts: "{$autosave} / {$drafts}",
            retention: $retention,
            visibilityPolicy: $visibilityPolicy,
            editPolicy: $editPolicy,
            feature: $feature,
            notes: $notes !== [] ? implode('; ', $notes) : '—',
        );
    }

    /**
     * @param  array<mixed, mixed>  $conditions
     * @param  array<string, mixed>  $schema
     */
    private function describeConditions(array $conditions, array $schema, string $locale): string
    {
        $parts = [];
        foreach (['visible', 'hidden', 'disabled', 'readonly', 'required', 'fetch'] as $key) {
            $ast = $conditions[$key] ?? null;
            if (! is_array($ast)) {
                continue;
            }

            if (isset($ast['$dynamic'])) {
                $parts[] = ucfirst($key).' when custom closure';

                continue;
            }

            /** @var array<string, mixed> $astMap */
            $astMap = $ast;
            $described = $this->conditionDescriber?->describe($astMap, $schema, $locale);
            if (! is_string($described) || trim($described) === '') {
                $described = $this->fallbackDescribeAst($astMap, $schema, 0);
            }

            $parts[] = ucfirst($key).' when '.$described;
        }

        return implode('; ', $parts);
    }

    /**
     * Deterministic fallback condition describer when no ConditionDescriberContract binding is installed.
     *
     * @param  array<string, mixed>  $ast
     * @param  array<string, mixed>  $schema
     */
    private function fallbackDescribeAst(array $ast, array $schema, int $depth): string
    {
        $op = is_string($ast['op'] ?? null) ? $ast['op'] : '';

        if ($op === 'and' || $op === 'or') {
            $rules = $ast['rules'] ?? $ast['children'] ?? [];
            if (! is_array($rules) || $rules === []) {
                return $op === 'and' ? 'always' : 'never';
            }

            $subParts = [];
            foreach ($rules as $rule) {
                if (is_array($rule)) {
                    /** @var array<string, mixed> $rule */
                    $subParts[] = $this->fallbackDescribeAst($rule, $schema, $depth + 1);
                }
            }

            $joined = implode(' '.strtoupper($op).' ', $subParts);

            return $depth > 0 && count($subParts) > 1 ? "({$joined})" : $joined;
        }

        if ($op === 'not') {
            $child = $ast['rule'] ?? $ast['condition'] ?? null;
            if (is_array($child)) {
                /** @var array<string, mixed> $child */
                return 'NOT ('.$this->fallbackDescribeAst($child, $schema, $depth + 1).')';
            }

            return 'NOT (—)';
        }

        if ($op === 'const') {
            return ($ast['value'] ?? false) === true ? 'always' : 'never';
        }

        if ($op === 'server') {
            $key = is_string($ast['key'] ?? null) ? $ast['key'] : 'server';

            return "server check `{$key}` passes";
        }

        $field = is_string($ast['field'] ?? null) ? $ast['field'] : '';
        $fieldLabel = $field;
        if ($field !== '' && is_array($schema['fields'][$field] ?? null) && is_string($schema['fields'][$field]['label'] ?? null)) {
            $fieldLabel = '*'.$schema['fields'][$field]['label']."* (`{$field}`)";
        } elseif ($field !== '') {
            $fieldLabel = "`{$field}`";
        }

        if (in_array($op, ['any', 'all', 'none'], true)) {
            $where = is_array($ast['where'] ?? null) ? $this->fallbackDescribeAst($ast['where'], $schema, $depth + 1) : 'true';

            return "{$op} item in {$fieldLabel} matches ({$where})";
        }

        $opPhrase = match ($op) {
            'equals' => 'equals',
            'not_equals' => 'does not equal',
            'in' => 'is one of',
            'not_in' => 'is not one of',
            'gt' => 'is greater than',
            'gte' => 'is at least',
            'lt' => 'is less than',
            'lte' => 'is at most',
            'filled' => 'is filled',
            'empty' => 'is empty',
            'is_true' => 'is true',
            'is_false' => 'is false',
            'contains' => 'contains',
            'not_contains' => 'does not contain',
            'starts_with' => 'starts with',
            'ends_with' => 'ends with',
            'regex' => 'matches pattern',
            'between' => 'is between',
            'before' => 'is before',
            'after' => 'is after',
            'on_or_before' => 'is on or before',
            'on_or_after' => 'is on or after',
            'within_last_days' => 'is within last days',
            'within_next_days' => 'is within next days',
            'length_eq' => 'has length equal to',
            'length_gt' => 'has length greater than',
            'length_gte' => 'has length at least',
            'length_lt' => 'has length less than',
            'length_lte' => 'has length at most',
            'count' => 'count '.(is_string($ast['cmp'] ?? null) ? $ast['cmp'] : 'equals'),
            default => $op !== '' ? $op : 'matches',
        };

        if (in_array($op, ['filled', 'empty', 'is_true', 'is_false'], true)) {
            return "{$fieldLabel} {$opPhrase}";
        }

        if (is_string($ast['valueField'] ?? null) && $ast['valueField'] !== '') {
            return "{$fieldLabel} {$opPhrase} `{$ast['valueField']}`";
        }

        $value = $ast['value'] ?? null;
        $formattedValue = is_array($value)
            ? json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            : (is_bool($value) ? ($value ? 'true' : 'false') : (is_scalar($value) ? (string) $value : 'null'));

        return "{$fieldLabel} {$opPhrase} `{$formattedValue}`";
    }

    private function humanizeRule(string $rule): string
    {
        if ($rule === 'required') {
            return 'Required';
        }
        if (str_starts_with($rule, 'max:')) {
            return 'Max '.substr($rule, 4);
        }
        if (str_starts_with($rule, 'min:')) {
            return 'Min '.substr($rule, 4);
        }

        return $rule;
    }

    private function describeOptions(mixed $options): string
    {
        if (! is_array($options)) {
            return '—';
        }

        if (is_string($options['provider'] ?? null) && $options['provider'] !== '') {
            return 'Provider: '.$this->classBasename($options['provider']);
        }

        if (is_string($options['$enum'] ?? null) && $options['$enum'] !== '') {
            return 'Enum: '.$this->classBasename($options['$enum']);
        }

        if (is_array($options['static'] ?? null)) {
            $values = [];
            foreach ($options['static'] as $item) {
                if (is_scalar($item)) {
                    $values[] = (string) $item;
                }
            }

            return $values !== [] ? 'Static: '.implode(', ', $values) : 'Static (empty)';
        }

        return '—';
    }

    private function describePolicy(mixed $policy): string
    {
        if ($policy === null || $policy === true) {
            return '—';
        }

        if ($policy === false) {
            return 'Denied (false)';
        }

        if (is_string($policy)) {
            return $policy;
        }

        if (is_array($policy) && ($policy['$dynamic'] ?? null) === 'closure') {
            return 'Custom rule (closure)';
        }

        return 'Custom rule';
    }

    private function describeFeature(mixed $feature): string
    {
        if (is_string($feature) && $feature !== '') {
            return $feature;
        }

        if (is_array($feature)) {
            $names = array_values(array_filter($feature, 'is_string'));

            return $names !== [] ? implode(', ', $names) : '—';
        }

        return '—';
    }

    private function classBasename(string $fqcn): string
    {
        $pos = strrpos($fqcn, '\\');

        return $pos !== false ? substr($fqcn, $pos + 1) : $fqcn;
    }
}
