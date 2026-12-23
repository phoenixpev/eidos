<?php

declare(strict_types=1);

namespace Eidos\Forms\Ai;

use Eidos\Forms\Enums\PiiCategory;
use Eidos\Forms\Support\PhpLiteral;
use InvalidArgumentException;

/**
 * Deterministic PHP form class code generator for validated AI blueprints.
 * All literals flow through PhpLiteral::string()/value() with zero raw interpolation.
 */
final class FormBlueprintGenerator
{
    /** @var array<string, string> */
    private const array COMPONENT_MAP = [
        'text' => 'TextInput',
        'textarea' => 'Textarea',
        'password' => 'PasswordInput',
        'number' => 'NumberInput',
        'currency' => 'CurrencyInput',
        'select' => 'Select',
        'multi-select' => 'MultiSelect',
        'combobox' => 'Combobox',
        'radio-group' => 'RadioGroup',
        'checkbox' => 'Checkbox',
        'checkbox-group' => 'CheckboxGroup',
        'toggle' => 'Toggle',
        'segmented-control' => 'SegmentedControl',
        'tag-input' => 'TagInput',
        'date' => 'DatePicker',
        'time' => 'TimePicker',
        'datetime' => 'DateTimePicker',
        'date-range' => 'DateRangePicker',
        'file' => 'FileUpload',
        'image' => 'ImageUpload',
        'hidden' => 'HiddenInput',
    ];

    /**
     * @return list<string>
     */
    public static function allowedComponents(): array
    {
        return array_keys(self::COMPONENT_MAP);
    }

    /**
     * @param  array<string, mixed>  $validatedBlueprint
     */
    public function generate(array $validatedBlueprint, string $namespace = 'App\\Forms'): string
    {
        $formName = $validatedBlueprint['formName'] ?? null;
        if (! is_string($formName) || preg_match(FormBlueprintValidator::FORM_NAME_PATTERN, $formName) !== 1) {
            throw new InvalidArgumentException('Blueprint formName must be a valid *Form class name.');
        }

        if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)*\z/', $namespace) !== 1) {
            throw new InvalidArgumentException("Invalid PHP namespace [{$namespace}].");
        }

        $fields = is_array($validatedBlueprint['fields'] ?? null) ? $validatedBlueprint['fields'] : [];
        $steps = is_array($validatedBlueprint['steps'] ?? null) ? $validatedBlueprint['steps'] : null;
        $formKey = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '-$0', $formName));

        $imports = [
            'Eidos\\Forms\\Forms\\AbstractForm',
            'Eidos\\Forms\\Forms\\FormConfig',
        ];
        $hasPiiEnum = false;
        $renderedFields = [];

        foreach ($fields as $field) {
            if (! is_array($field)) {
                continue;
            }
            $name = is_string($field['name'] ?? null) ? $field['name'] : '';
            $component = is_string($field['component'] ?? null) ? $field['component'] : 'text';
            $classShort = self::COMPONENT_MAP[$component] ?? 'TextInput';
            $imports[] = "Eidos\\Forms\\Fields\\{$classShort}";

            $chain = ["{$classShort}::make(".PhpLiteral::string($name).')'];
            if (is_string($field['label'] ?? null) && $field['label'] !== '') {
                $chain[] = '    ->label('.PhpLiteral::string($field['label']).')';
            }
            if (is_string($field['hint'] ?? null) && $field['hint'] !== '') {
                $chain[] = '    ->hint('.PhpLiteral::string($field['hint']).')';
            }
            if (is_array($field['rules'] ?? null) && $field['rules'] !== []) {
                $chain[] = '    ->rules('.PhpLiteral::value(array_values($field['rules'])).')';
            }
            if (is_array($field['options'] ?? null) && $field['options'] !== []) {
                $optionMap = [];
                foreach ($field['options'] as $opt) {
                    if (is_array($opt) && is_string($opt['value'] ?? null) && is_string($opt['label'] ?? null)) {
                        $optionMap[$opt['value']] = $opt['label'];
                    }
                }
                if ($optionMap !== []) {
                    $chain[] = '    ->options('.PhpLiteral::value($optionMap).')';
                }
            }

            $todoComment = null;
            if (is_string($field['pii'] ?? null) && $field['pii'] !== '') {
                $piiCase = enum_exists(PiiCategory::class) ? PiiCategory::tryFrom($field['pii']) : null;
                if ($piiCase !== null) {
                    $hasPiiEnum = true;
                    $chain[] = "    ->pii(PiiCategory::{$piiCase->name})";
                } else {
                    $todoComment = '// TODO: PII ('.str_replace(["\r", "\n"], '', $field['pii']).')';
                }
            }

            $code = implode("\n", $chain);
            if ($todoComment !== null) {
                $code = $todoComment."\n".$code;
            }
            $renderedFields[$name] = $code;
        }

        if ($hasPiiEnum) {
            $imports[] = PiiCategory::class;
        }
        if ($steps !== null && $steps !== []) {
            $imports[] = 'Eidos\\Forms\\Layouts\\Step';
        }

        $imports = array_values(array_unique($imports));
        sort($imports);
        $useBlock = implode("\n", array_map(static fn (string $fqcn): string => "use {$fqcn};", $imports));

        $schemaItems = [];
        if ($steps !== null && $steps !== []) {
            foreach ($steps as $step) {
                if (! is_array($step)) {
                    continue;
                }
                $stepName = is_string($step['name'] ?? null) ? $step['name'] : 'step';
                $stepLabel = is_string($step['label'] ?? null) && $step['label'] !== '' ? $step['label'] : null;
                $stepFields = is_array($step['fields'] ?? null) ? $step['fields'] : [];

                $stepChildren = [];
                foreach ($stepFields as $fName) {
                    if (is_string($fName) && isset($renderedFields[$fName])) {
                        $stepChildren[] = $this->indent($renderedFields[$fName], 16);
                    }
                }

                $stepCode = 'Step::make('.PhpLiteral::string($stepName).')';
                if ($stepLabel !== null) {
                    $stepCode .= "\n    ->label(".PhpLiteral::string($stepLabel).')';
                }
                $stepCode .= "\n    ->schema([\n".implode(",\n", $stepChildren)."\n    ])";
                $schemaItems[] = $this->indent($stepCode, 12);
            }
        } else {
            foreach ($renderedFields as $code) {
                $schemaItems[] = $this->indent($code, 12);
            }
        }

        $formKeyLiteral = PhpLiteral::string($formKey);
        $endpointLiteral = PhpLiteral::string('/'.$formKey);
        $schemaBody = implode(",\n", $schemaItems);

        return <<<PHP
<?php

declare(strict_types=1);

// Generated with AI assistance (form-builder make:form --prompt). Review before use.

namespace {$namespace};

{$useBlock}

final class {$formName} extends AbstractForm
{
    public function id(): string
    {
        return {$formKeyLiteral};
    }

    public function configure(FormConfig \$config): void
    {
        \$config->endpoint({$endpointLiteral});
    }

    public function schema(): array
    {
        return [
{$schemaBody},
        ];
    }
}

PHP;
    }

    private function indent(string $block, int $spaces): string
    {
        $pad = str_repeat(' ', $spaces);

        return implode("\n", array_map(
            static fn (string $line): string => $line === '' ? '' : $pad.$line,
            explode("\n", $block),
        ));
    }
}
