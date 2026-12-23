<?php

declare(strict_types=1);

namespace Eidos\Forms\Ai;

use Eidos\Forms\Enums\PiiCategory;

/**
 * Strict allowlist validator for AI-scaffolded form blueprints (zero unknown keys, zero eval).
 */
final class FormBlueprintValidator
{
    public const string FORM_NAME_PATTERN = '/\A[A-Z][A-Za-z0-9]{0,60}Form\z/';

    public const string FIELD_NAME_PATTERN = '/\A[a-z][a-z0-9_]{0,63}\z/';

    public const string RULE_PATTERN = '/\A[a-z_]+(:[A-Za-z0-9_,.\-]+)?\z/';

    public const string OPTION_VALUE_PATTERN = '/\A[A-Za-z0-9_\-]{1,64}\z/';

    /** @var list<string> */
    public const array DEFAULT_ALLOWED_RULES = [
        'required',
        'nullable',
        'string',
        'email',
        'url',
        'integer',
        'numeric',
        'boolean',
        'date',
        'min',
        'max',
        'between',
        'in',
        'size',
        'digits',
        'digits_between',
        'accepted',
    ];

    /** @var list<string> */
    private const array ROOT_KEYS = ['formName', 'mode', 'steps', 'fields'];

    /** @var list<string> */
    private const array FIELD_KEYS = ['name', 'component', 'type', 'label', 'hint', 'rules', 'options', 'pii'];

    /** @var list<string> */
    private const array STEP_KEYS = ['name', 'label', 'fields'];

    /** @var list<string> */
    private const array OPTION_KEYS = ['value', 'label'];

    /** @var list<string> */
    private const array FORBIDDEN_NAMES = ['__proto__', 'constructor', 'prototype'];

    /**
     * @param  array<mixed, mixed>  $blueprint
     * @param  list<string>  $allowedComponents
     * @param  list<string>|null  $allowedRules
     * @return array{valid: bool, errors: list<string>, blueprint: array<string, mixed>|null}
     */
    public function validate(
        array $blueprint,
        array $allowedComponents,
        ?array $allowedRules = null,
        bool $allowRegex = false,
        ?string $overrideFormName = null,
    ): array {
        $errors = [];
        $effectiveRules = $allowedRules ?? self::DEFAULT_ALLOWED_RULES;

        foreach (array_keys($blueprint) as $key) {
            if (! is_string($key) || ! in_array($key, self::ROOT_KEYS, true)) {
                $errors[] = 'Unknown root blueprint key ['.var_export($key, true).'].';
            }
        }

        $formName = $overrideFormName ?? ($blueprint['formName'] ?? null);
        if (! is_string($formName) || preg_match(self::FORM_NAME_PATTERN, $formName) !== 1) {
            $errors[] = 'formName must match ^[A-Z][A-Za-z0-9]{0,60}Form$.';
        }

        $mode = $blueprint['mode'] ?? 'single_page';
        if (! is_string($mode) || ! in_array($mode, ['single_page', 'multi_step'], true)) {
            $errors[] = 'mode must be either "single_page" or "multi_step".';
        }

        $rawFields = $blueprint['fields'] ?? null;
        if (! is_array($rawFields) || ! array_is_list($rawFields) || $rawFields === []) {
            $errors[] = 'fields must be a non-empty list.';

            return ['valid' => false, 'errors' => $errors, 'blueprint' => null];
        }

        if (count($rawFields) > 100) {
            $errors[] = 'fields may not contain more than 100 items.';
        }

        $validPiiValues = array_map(static fn (PiiCategory $c): string => $c->value, PiiCategory::cases());
        $declaredFieldNames = [];
        $normalizedFields = [];

        foreach ($rawFields as $index => $rawField) {
            if (! is_array($rawField)) {
                $errors[] = "fields[{$index}] must be an object.";

                continue;
            }

            foreach (array_keys($rawField) as $key) {
                if (! is_string($key) || ! in_array($key, self::FIELD_KEYS, true)) {
                    $errors[] = 'Unknown key ['.var_export($key, true)."] in fields[{$index}].";
                }
            }

            $name = $rawField['name'] ?? null;
            if (is_string($name) && str_starts_with($name, '_fb_')) {
                $errors[] = "fields[{$index}].name must not use the reserved _fb_ prefix.";
                $name = null;
            } elseif (
                ! is_string($name)
                || preg_match(self::FIELD_NAME_PATTERN, $name) !== 1
                || in_array($name, self::FORBIDDEN_NAMES, true)
            ) {
                $errors[] = "fields[{$index}].name must be snake_case matching ^[a-z][a-z0-9_]{0,63}$.";
                $name = null;
            } elseif (isset($declaredFieldNames[$name])) {
                $errors[] = "Duplicate field name [{$name}] in blueprint.";
            } else {
                $declaredFieldNames[$name] = true;
            }

            $component = $rawField['component'] ?? null;
            if (! is_string($component) || ! in_array($component, $allowedComponents, true)) {
                $errors[] = "fields[{$index}].component is missing or not in allowed_components.";
            }

            $type = $rawField['type'] ?? null;
            if ($type !== null && (! is_string($type) || preg_match('/\A[a-z][a-z0-9_-]{0,31}\z/', $type) !== 1)) {
                $errors[] = "fields[{$index}].type must be a simple lowercase identifier or null.";
            }

            $label = $this->sanitizeShortText($rawField['label'] ?? null, "fields[{$index}].label", $errors, required: true);
            $hint = $this->sanitizeShortText($rawField['hint'] ?? null, "fields[{$index}].hint", $errors, required: false);

            $rules = [];
            $rawRules = $rawField['rules'] ?? [];
            if (! is_array($rawRules) || ! array_is_list($rawRules)) {
                $errors[] = "fields[{$index}].rules must be a list of strings.";
            } else {
                foreach ($rawRules as $ruleIndex => $rawRule) {
                    if (! is_string($rawRule)) {
                        $errors[] = "fields[{$index}].rules[{$ruleIndex}] must be a string.";

                        continue;
                    }

                    $ruleName = strtolower(explode(':', $rawRule, 2)[0]);
                    if ($ruleName === 'regex') {
                        if (! $allowRegex) {
                            $errors[] = "fields[{$index}].rules[{$ruleIndex}] uses [regex] which is blocked without --allow-regex.";

                            continue;
                        }
                        $rules[] = $rawRule;

                        continue;
                    }

                    if (preg_match(self::RULE_PATTERN, $rawRule) !== 1 || ! in_array($ruleName, $effectiveRules, true)) {
                        $errors[] = "fields[{$index}].rules[{$ruleIndex}] [{$rawRule}] is invalid or not in allowed_rules.";

                        continue;
                    }

                    $rules[] = $rawRule;
                }
            }

            $options = null;
            $rawOptions = $rawField['options'] ?? null;
            if ($rawOptions !== null) {
                if (! is_array($rawOptions) || ! array_is_list($rawOptions)) {
                    $errors[] = "fields[{$index}].options must be a list or null.";
                } elseif (count($rawOptions) > 100) {
                    $errors[] = "fields[{$index}].options may not exceed 100 items.";
                } else {
                    $options = [];
                    foreach ($rawOptions as $optIndex => $rawOption) {
                        if (! is_array($rawOption)) {
                            $errors[] = "fields[{$index}].options[{$optIndex}] must be an object.";

                            continue;
                        }
                        foreach (array_keys($rawOption) as $optKey) {
                            if (! is_string($optKey) || ! in_array($optKey, self::OPTION_KEYS, true)) {
                                $errors[] = "Unknown key in fields[{$index}].options[{$optIndex}].";
                            }
                        }

                        $optValue = $rawOption['value'] ?? null;
                        if (! is_string($optValue) || preg_match(self::OPTION_VALUE_PATTERN, $optValue) !== 1) {
                            $errors[] = "fields[{$index}].options[{$optIndex}].value must match ^[A-Za-z0-9_\\-]{1,64}$.";
                        }

                        $optLabel = $this->sanitizeShortText($rawOption['label'] ?? null, "fields[{$index}].options[{$optIndex}].label", $errors, required: true);
                        $options[] = [
                            'value' => is_string($optValue) ? $optValue : '',
                            'label' => $optLabel ?? '',
                        ];
                    }
                }
            }

            $pii = $rawField['pii'] ?? null;
            if ($pii !== null && (! is_string($pii) || ! in_array($pii, $validPiiValues, true))) {
                $piiDesc = is_string($pii) ? $pii : get_debug_type($pii);
                $errors[] = "fields[{$index}].pii [{$piiDesc}] is not a valid PiiCategory value.";
            }

            $normalizedFields[] = [
                'name' => $name ?? '',
                'component' => is_string($component) ? $component : '',
                'type' => is_string($type) ? $type : null,
                'label' => $label ?? '',
                'hint' => $hint,
                'rules' => $rules,
                'options' => $options,
                'pii' => is_string($pii) ? $pii : null,
            ];
        }

        $normalizedSteps = null;
        $rawSteps = $blueprint['steps'] ?? null;
        if ($rawSteps !== null) {
            if (! is_array($rawSteps) || ! array_is_list($rawSteps)) {
                $errors[] = 'steps must be a list or null.';
            } else {
                $normalizedSteps = [];
                foreach ($rawSteps as $stepIndex => $rawStep) {
                    if (! is_array($rawStep)) {
                        $errors[] = "steps[{$stepIndex}] must be an object.";

                        continue;
                    }
                    foreach (array_keys($rawStep) as $stepKey) {
                        if (! is_string($stepKey) || ! in_array($stepKey, self::STEP_KEYS, true)) {
                            $errors[] = "Unknown key in steps[{$stepIndex}].";
                        }
                    }

                    $stepName = $rawStep['name'] ?? null;
                    if (! is_string($stepName) || preg_match(self::FIELD_NAME_PATTERN, $stepName) !== 1) {
                        $errors[] = "steps[{$stepIndex}].name must match ^[a-z][a-z0-9_]{0,63}$.";
                    }

                    $stepLabel = $this->sanitizeShortText($rawStep['label'] ?? null, "steps[{$stepIndex}].label", $errors, required: false);

                    $stepFields = [];
                    if (! is_array($rawStep['fields'] ?? null) || ! array_is_list($rawStep['fields'])) {
                        $errors[] = "steps[{$stepIndex}].fields must be a list of declared field names.";
                    } else {
                        foreach ($rawStep['fields'] as $fieldName) {
                            if (! is_string($fieldName) || ! isset($declaredFieldNames[$fieldName])) {
                                $errors[] = "steps[{$stepIndex}].fields references undeclared field [".var_export($fieldName, true).'].';

                                continue;
                            }
                            $stepFields[] = $fieldName;
                        }
                    }

                    $normalizedSteps[] = [
                        'name' => is_string($stepName) ? $stepName : '',
                        'label' => $stepLabel,
                        'fields' => $stepFields,
                    ];
                }
            }
        }

        if ($errors !== []) {
            return [
                'valid' => false,
                'errors' => $errors,
                'blueprint' => null,
            ];
        }

        return [
            'valid' => true,
            'errors' => [],
            'blueprint' => [
                'formName' => (string) $formName,
                'mode' => (string) $mode,
                'steps' => $normalizedSteps,
                'fields' => $normalizedFields,
            ],
        ];
    }

    /**
     * @param  list<string>  $errors
     */
    private function sanitizeShortText(mixed $value, string $field, array &$errors, bool $required): ?string
    {
        if ($value === null) {
            if ($required) {
                $errors[] = "{$field} is required.";
            }

            return null;
        }

        if (! is_string($value)) {
            $errors[] = "{$field} must be a string.";

            return null;
        }

        $stripped = preg_replace('/[\x00-\x1F\x7F]/', '', $value) ?? '';
        $trimmed = trim($stripped);

        if ($required && $trimmed === '') {
            $errors[] = "{$field} must not be empty.";

            return null;
        }

        if (mb_strlen($trimmed, 'UTF-8') > 200) {
            $errors[] = "{$field} must not exceed 200 characters.";

            return null;
        }

        return $trimmed === '' ? null : $trimmed;
    }
}
