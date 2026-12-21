<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\DataProviders\OptionItem;
use Eidos\Forms\Fields\AbstractDisplayElement;
use Eidos\Forms\Fields\AbstractField;
use Eidos\Forms\Fields\Checkbox;
use Eidos\Forms\Fields\CheckboxGroup;
use Eidos\Forms\Fields\Combobox;
use Eidos\Forms\Fields\CurrencyInput;
use Eidos\Forms\Fields\DatePicker;
use Eidos\Forms\Fields\DateRangePicker;
use Eidos\Forms\Fields\DateTimePicker;
use Eidos\Forms\Fields\FileUpload;
use Eidos\Forms\Fields\HiddenInput;
use Eidos\Forms\Fields\MultiSelect;
use Eidos\Forms\Fields\NumberInput;
use Eidos\Forms\Fields\PasswordInput;
use Eidos\Forms\Fields\RadioGroup;
use Eidos\Forms\Fields\SegmentedControl;
use Eidos\Forms\Fields\Select;
use Eidos\Forms\Fields\TagInput;
use Eidos\Forms\Fields\Textarea;
use Eidos\Forms\Fields\TextInput;
use Eidos\Forms\Fields\TimePicker;
use Eidos\Forms\Fields\Toggle;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Layouts\AbstractContainer;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;
use ReflectionClass;
use ReflectionObject;
use Throwable;

final class GenerateTypesCommand extends Command
{
    private const MAX_OPTION_LITERALS = 100;

    protected $signature = 'form-builder:types
        {--form=* : Specific registered form key(s) or FQCN(s) to generate types for (repeatable)}
        {--all : Generate types for all forms registered in FormBuilderRegistry (default when --form is omitted)}
        {--output=resources/js/types/forms.d.ts : Destination .d.ts or .ts path inside project base_path()}
        {--stdout : Print generated TypeScript to stdout instead of writing a file}
        {--exclude-sensitive : Omit redacted/encrypted/sensitive fields from generated payload interfaces}
        {--check : Verify existing output file matches generated TypeScript without writing (exit 1 on drift/missing)}';

    protected $description = 'Generate deterministic TypeScript payload and prop definitions for Eidos forms';

    public function handle(
        FormBuilderRegistry $registry,
        Filesystem $files,
    ): int {
        $allFlag = (bool) $this->option('all');
        $stdoutFlag = (bool) $this->option('stdout');
        $checkFlag = (bool) $this->option('check');
        $excludeSensitive = (bool) $this->option('exclude-sensitive');
        $requestedForms = $this->normalizedFormOptions();

        if ($allFlag && $requestedForms !== []) {
            $this->error('Options --form and --all are mutually exclusive.');

            return self::INVALID;
        }

        if ($stdoutFlag && $checkFlag) {
            $this->error('Options --stdout and --check are mutually exclusive.');

            return self::INVALID;
        }

        $forms = $this->resolveForms($registry, $requestedForms);
        if ($forms === null) {
            return self::FAILURE;
        }

        ksort($forms);

        $collisionError = $this->checkInterfaceCollisions($forms);
        if ($collisionError !== null) {
            $this->error($collisionError);

            return self::FAILURE;
        }

        try {
            $generated = $this->generateTypeScript($forms, $excludeSensitive);
        } catch (Throwable $exception) {
            $this->error("Failed to generate TypeScript definitions: {$exception->getMessage()}");

            return self::FAILURE;
        }

        if ($stdoutFlag) {
            $this->output->write($generated);

            return self::SUCCESS;
        }

        $rawOutput = $this->option('output');
        $outputPathOption = is_string($rawOutput) ? $rawOutput : '';
        $resolvedPath = $this->resolveSafeOutputPath($outputPathOption);

        if ($resolvedPath === null) {
            return self::FAILURE;
        }

        if ($checkFlag) {
            return $this->verifyExistingFile($files, $resolvedPath, $generated);
        }

        return $this->writeFile($files, $resolvedPath, $generated);
    }

    /**
     * @return list<string>
     */
    private function normalizedFormOptions(): array
    {
        $raw = $this->option('form');
        if (! is_array($raw)) {
            return [];
        }

        $forms = [];
        foreach ($raw as $entry) {
            if (! is_string($entry)) {
                continue;
            }

            $trimmed = trim($entry);
            if ($trimmed !== '') {
                $forms[] = $trimmed;
            }
        }

        return $forms;
    }

    /**
     * @param  list<string>  $requestedForms
     * @return array<string, AbstractForm>|null
     */
    private function resolveForms(FormBuilderRegistry $registry, array $requestedForms): ?array
    {
        /** @var array<string, AbstractForm> $forms */
        $forms = [];

        if ($requestedForms === []) {
            foreach (array_keys($registry->all()) as $key) {
                try {
                    $forms[$key] = $registry->resolve($key);
                } catch (Throwable $exception) {
                    $this->error("Failed to resolve form [{$key}]: {$exception->getMessage()}");

                    return null;
                }
            }

            return $forms;
        }

        foreach ($requestedForms as $target) {
            if ($registry->hasForm($target)) {
                try {
                    $forms[$target] = $registry->resolve($target);
                } catch (Throwable $exception) {
                    $this->error("Failed to resolve form [{$target}]: {$exception->getMessage()}");

                    return null;
                }

                continue;
            }

            if (class_exists($target) && is_subclass_of($target, AbstractForm::class)) {
                try {
                    $resolved = $this->laravel->make($target);
                    if (! $resolved instanceof AbstractForm) {
                        $this->error("Class [{$target}] did not resolve to an AbstractForm instance.");

                        return null;
                    }

                    $forms[$resolved->id()] = $resolved;
                } catch (Throwable $exception) {
                    $this->error("Failed to resolve form [{$target}]: {$exception->getMessage()}");

                    return null;
                }

                continue;
            }

            $this->error("Form [{$target}] is not registered and is not a valid AbstractForm class.");

            return null;
        }

        return $forms;
    }

    /**
     * @param  array<string, AbstractForm>  $forms
     */
    private function checkInterfaceCollisions(array $forms): ?string
    {
        /** @var array<string, string> $seen */
        $seen = [];

        foreach (array_keys($forms) as $formKey) {
            $baseName = $this->interfaceBaseName($formKey);
            $normalized = strtolower($baseName);

            if (array_key_exists($normalized, $seen)) {
                return "Interface name collision for [{$baseName}Payload]: forms [{$seen[$normalized]}] and [{$formKey}] map to the same TypeScript interface name.";
            }

            $seen[$normalized] = $formKey;
        }

        return null;
    }

    /**
     * @param  array<string, AbstractForm>  $forms
     */
    private function generateTypeScript(array $forms, bool $excludeSensitive): string
    {
        $lines = [
            '/* eslint-disable */',
            '// Auto-generated by `php artisan form-builder:types`. Do not edit manually.',
            '',
        ];

        if ($forms === []) {
            $lines[] = 'export interface FormPayloadMap {}';
            $lines[] = '';
            $lines[] = 'export type RegisteredFormId = never;';

            return implode("\n", $lines)."\n";
        }

        $usesDateRange = false;
        $usesUploadedFile = false;
        $formBlocks = [];
        $payloadMapLines = [];

        foreach ($forms as $formKey => $form) {
            $baseName = $this->interfaceBaseName($formKey);
            $payloadInterface = "{$baseName}Payload";
            $propsInterface = "{$baseName}Props";

            $shape = [];
            $this->collectObjectShape(
                nodes: $form->resolvedSchema(),
                shape: $shape,
                excludeSensitive: $excludeSensitive,
                ancestorConditional: false,
                ancestorReadonly: false,
                usesDateRange: $usesDateRange,
                usesUploadedFile: $usesUploadedFile,
            );

            $interfaceLines = ["export interface {$payloadInterface} {"];
            $interfaceLines = [...$interfaceLines, ...$this->renderObjectProperties($shape, 1)];
            $interfaceLines[] = '}';
            $interfaceLines[] = '';
            $interfaceLines[] = "export interface {$propsInterface} {";
            $interfaceLines[] = '    schema: FormSchema;';
            $interfaceLines[] = '}';

            $formBlocks[] = implode("\n", $interfaceLines);
            $payloadMapLines[] = '    '.$this->formatPropertyKey($formKey).": {$payloadInterface};";
        }

        $imports = ['FormSchema'];
        if ($usesDateRange) {
            $imports[] = 'DateRangeValue';
        }
        if ($usesUploadedFile) {
            $imports[] = 'UploadedFilePayload';
        }
        sort($imports);

        $lines[] = 'import type {';
        foreach ($imports as $symbol) {
            $lines[] = "    {$symbol},";
        }
        $lines[] = "} from '@eidos/laravel-forms';";
        $lines[] = '';

        foreach ($formBlocks as $block) {
            $lines[] = $block;
            $lines[] = '';
        }

        $lines[] = 'export interface FormPayloadMap {';
        foreach ($payloadMapLines as $mapLine) {
            $lines[] = $mapLine;
        }
        $lines[] = '}';
        $lines[] = '';
        $lines[] = 'export type RegisteredFormId = keyof FormPayloadMap;';
        $lines[] = '';
        $lines[] = 'export type FormPayload<TId extends RegisteredFormId> = FormPayloadMap[TId];';

        return implode("\n", $lines)."\n";
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, array{kind: 'leaf', type: string, optional: bool, sensitive: bool, deprecated: string|null}|array{kind: 'object', optional: bool, children: array<string, mixed>}>  $shape
     */
    private function collectObjectShape(
        array $nodes,
        array &$shape,
        bool $excludeSensitive,
        bool $ancestorConditional,
        bool $ancestorReadonly,
        bool &$usesDateRange,
        bool &$usesUploadedFile,
    ): void {
        foreach ($nodes as $node) {
            if ($this->isStaticallyHiddenByAuth($node)) {
                continue;
            }

            if ($node instanceof AbstractDisplayElement) {
                continue;
            }

            if ($node instanceof ContainerContract) {
                $nodeConditional = $ancestorConditional || $this->hasVisibilityCondition($node);
                $nodeReadonly = $ancestorReadonly || ($node instanceof AbstractContainer && $node->isReadonly());

                if ($node instanceof BlockBuilder) {
                    $name = $node->getName();
                    if ($name === '' || in_array($name, AbstractForm::INTERNAL_KEYS, true)) {
                        continue;
                    }

                    $typeKey = $this->formatPropertyKey($node->getTypeKey());
                    $dataKey = $this->formatPropertyKey($node->getDataKey());
                    $minItems = $node->getMinItems();
                    $optional = $nodeConditional || $nodeReadonly || $minItems === null || $minItems === 0;

                    $shape[$name] = [
                        'kind' => 'leaf',
                        'type' => "Array<{ {$typeKey}: string; {$dataKey}: Record<string, unknown> }>",
                        'optional' => $optional,
                        'sensitive' => false,
                        'deprecated' => null,
                    ];

                    continue;
                }

                if ($node instanceof Repeater) {
                    $name = $node->getName();
                    if ($name === '' || in_array($name, AbstractForm::INTERNAL_KEYS, true)) {
                        continue;
                    }

                    $rowShape = [];
                    $this->collectObjectShape(
                        nodes: [...$node->getChildren(), ...$node->getPivotSchema()],
                        shape: $rowShape,
                        excludeSensitive: $excludeSensitive,
                        ancestorConditional: false,
                        ancestorReadonly: $nodeReadonly,
                        usesDateRange: $usesDateRange,
                        usesUploadedFile: $usesUploadedFile,
                    );

                    $minItems = $node->getMinItems();
                    $optional = $nodeConditional || $nodeReadonly || $minItems === null || $minItems === 0;
                    $rowType = $rowShape === []
                        ? 'Record<string, unknown>'
                        : "{\n".implode("\n", $this->renderObjectProperties($rowShape, 2))."\n    }";

                    $shape[$name] = [
                        'kind' => 'leaf',
                        'type' => "Array<{$rowType}>",
                        'optional' => $optional,
                        'sensitive' => false,
                        'deprecated' => null,
                    ];

                    continue;
                }

                if ($node instanceof Group && $node->getPrefix() !== null && $node->getPrefix() !== '') {
                    $prefix = $node->getPrefix();
                    if (in_array($prefix, AbstractForm::INTERNAL_KEYS, true)) {
                        continue;
                    }

                    $existing = $shape[$prefix] ?? null;
                    /** @var array<string, array{kind: 'leaf', type: string, optional: bool, sensitive: bool, deprecated: string|null}|array{kind: 'object', optional: bool, children: array<string, mixed>}> $children */
                    $children = is_array($existing) && $existing['kind'] === 'object'
                        ? $existing['children']
                        : [];

                    $this->collectObjectShape(
                        nodes: $node->getChildren(),
                        shape: $children,
                        excludeSensitive: $excludeSensitive,
                        ancestorConditional: $nodeConditional,
                        ancestorReadonly: $nodeReadonly,
                        usesDateRange: $usesDateRange,
                        usesUploadedFile: $usesUploadedFile,
                    );

                    if ($children !== []) {
                        $shape[$prefix] = [
                            'kind' => 'object',
                            'optional' => $nodeConditional,
                            'children' => $children,
                        ];
                    }

                    continue;
                }

                $this->collectObjectShape(
                    nodes: $node->getChildren(),
                    shape: $shape,
                    excludeSensitive: $excludeSensitive,
                    ancestorConditional: $nodeConditional,
                    ancestorReadonly: $nodeReadonly,
                    usesDateRange: $usesDateRange,
                    usesUploadedFile: $usesUploadedFile,
                );

                continue;
            }

            if (! $node instanceof FieldContract) {
                continue;
            }

            $name = $node->getName();
            if ($name === '' || in_array($name, AbstractForm::INTERNAL_KEYS, true)) {
                continue;
            }

            $isSensitive = $node->isRedacted() || $node->isEncrypted() || $node->isSensitive();
            if ($isSensitive && $excludeSensitive) {
                continue;
            }

            $tsType = $this->resolveFieldType($node, $usesDateRange, $usesUploadedFile);
            $isOptional = $this->isFieldOptional($node, $ancestorConditional, $ancestorReadonly);
            $deprecated = $node instanceof AbstractField ? $node->getDeprecated() : null;

            $shape[$name] = [
                'kind' => 'leaf',
                'type' => $tsType,
                'optional' => $isOptional,
                'sensitive' => $isSensitive,
                'deprecated' => $deprecated,
            ];
        }
    }

    /**
     * @param  array<string, array{kind: 'leaf', type: string, optional: bool, sensitive: bool, deprecated: string|null}|array{kind: 'object', optional: bool, children: array<string, mixed>}>  $shape
     * @return list<string>
     */
    private function renderObjectProperties(array $shape, int $indentLevel): array
    {
        $indent = str_repeat('    ', $indentLevel);
        $lines = [];

        foreach ($shape as $key => $entry) {
            $propName = $this->formatPropertyKey($key);

            if ($entry['kind'] === 'object') {
                /** @var array<string, array{kind: 'leaf', type: string, optional: bool, sensitive: bool, deprecated: string|null}|array{kind: 'object', optional: bool, children: array<string, mixed>}> $children */
                $children = $entry['children'];
                $optionalMarker = $entry['optional'] ? '?' : '';
                $nullSuffix = $entry['optional'] ? ' | null' : '';
                $lines[] = "{$indent}{$propName}{$optionalMarker}: {";
                $lines = [...$lines, ...$this->renderObjectProperties($children, $indentLevel + 1)];
                $lines[] = "{$indent}}{$nullSuffix};";

                continue;
            }

            if ($entry['sensitive']) {
                $lines[] = "{$indent}/** @sensitive */";
            }

            if ($entry['deprecated'] !== null) {
                $docText = $this->sanitizeJsDoc($entry['deprecated']);
                $lines[] = "{$indent}/** @deprecated {$docText} */";
            }

            $type = $entry['type'];
            if ($entry['optional']) {
                $renderedType = $type === 'unknown' ? 'unknown' : "{$type} | null";
                $lines[] = "{$indent}{$propName}?: {$renderedType};";
            } else {
                $lines[] = "{$indent}{$propName}: {$type};";
            }
        }

        return $lines;
    }

    private function resolveFieldType(
        FieldContract $field,
        bool &$usesDateRange,
        bool &$usesUploadedFile,
    ): string {
        if (
            $field instanceof TextInput
            || $field instanceof PasswordInput
            || $field instanceof Textarea
            || $field instanceof DatePicker
            || $field instanceof TimePicker
            || $field instanceof DateTimePicker
        ) {
            return 'string';
        }

        if ($field instanceof NumberInput || $field instanceof CurrencyInput) {
            return 'number';
        }

        if ($field instanceof HiddenInput) {
            return $this->inferHiddenInputType($field);
        }

        if ($field instanceof Select || $field instanceof RadioGroup || $field instanceof SegmentedControl) {
            if ($field->getOptionProvider() !== null || $field->getOptions() === []) {
                return 'string | number';
            }

            return $this->optionLiteralUnion($field->getOptions());
        }

        if ($field instanceof Combobox) {
            $baseType = ($field->allowsCustom() || $field->getOptionProvider() !== null || $field->getOptions() === [])
                ? 'string | number'
                : $this->optionLiteralUnion($field->getOptions());

            return $field->isMultiple() ? "Array<{$baseType}>" : $baseType;
        }

        if ($field instanceof MultiSelect || $field instanceof CheckboxGroup) {
            $baseType = ($field->getOptionProvider() !== null || $field->getOptions() === [])
                ? 'string | number'
                : $this->optionLiteralUnion($field->getOptions());

            return "Array<{$baseType}>";
        }

        if ($field instanceof TagInput) {
            return 'string[]';
        }

        if ($field instanceof Checkbox) {
            return $this->resolveCheckboxType($field);
        }

        if ($field instanceof Toggle) {
            return 'boolean';
        }

        if ($field instanceof DateRangePicker) {
            $usesDateRange = true;

            return 'DateRangeValue';
        }

        if ($field instanceof FileUpload) {
            if ($field->getUploadMode() === 'direct') {
                $itemType = 'File | string';
            } else {
                $usesUploadedFile = true;
                $itemType = 'string | UploadedFilePayload';
            }

            return $field->isMultiple() ? "Array<{$itemType}>" : $itemType;
        }

        return 'unknown';
    }

    private function inferHiddenInputType(HiddenInput $field): string
    {
        foreach ($field->getRules([]) as $rule) {
            if (! is_string($rule)) {
                continue;
            }

            $normalized = strtolower(trim($rule));
            if ($normalized === 'integer' || $normalized === 'numeric') {
                return 'number';
            }

            if ($normalized === 'boolean' || $normalized === 'bool') {
                return 'boolean';
            }

            if ($normalized === 'array') {
                return 'unknown[]';
            }
        }

        return 'string';
    }

    /**
     * @param  list<OptionItem>  $options
     */
    private function optionLiteralUnion(array $options): string
    {
        $literals = [];
        $seen = [];

        foreach ($options as $option) {
            $literal = is_int($option->value)
                ? (string) $option->value
                : $this->quoteString($option->value);

            if (isset($seen[$literal])) {
                continue;
            }

            $seen[$literal] = true;
            $literals[] = $literal;

            if (count($literals) > self::MAX_OPTION_LITERALS) {
                return 'string | number';
            }
        }

        return $literals !== [] ? implode(' | ', $literals) : 'string | number';
    }

    private function resolveCheckboxType(Checkbox $field): string
    {
        $checked = $this->readProperty($field, 'checkedValue');
        $unchecked = $this->readProperty($field, 'uncheckedValue');

        if (is_bool($checked) && is_bool($unchecked)) {
            return 'boolean';
        }

        if (
            (is_string($checked) || is_int($checked) || is_float($checked) || is_bool($checked) || $checked === null)
            && (is_string($unchecked) || is_int($unchecked) || is_float($unchecked) || is_bool($unchecked) || $unchecked === null)
        ) {
            $left = $this->scalarToTsLiteral($checked);
            $right = $this->scalarToTsLiteral($unchecked);

            return $left === $right ? $left : "{$left} | {$right}";
        }

        return 'boolean';
    }

    private function scalarToTsLiteral(string|int|float|bool|null $value): string
    {
        return match (true) {
            $value === null => 'null',
            is_bool($value) => $value ? 'true' : 'false',
            is_int($value), is_float($value) => (string) $value,
            default => $this->quoteString($value),
        };
    }

    private function isFieldOptional(
        FieldContract $field,
        bool $ancestorConditional,
        bool $ancestorReadonly,
    ): bool {
        if ($ancestorConditional || $ancestorReadonly) {
            return true;
        }

        if ($field instanceof AbstractField && $field->isReadonly()) {
            return true;
        }

        if ($field instanceof AbstractField && $field->getFormula() !== null) {
            return true;
        }

        if ($this->hasVisibilityCondition($field)) {
            return true;
        }

        $isRequired = $this->readProperty($field, 'required') === true;
        $rules = $this->readProperty($field, 'rules');

        if (is_array($rules)) {
            foreach ($rules as $rule) {
                if (! is_string($rule)) {
                    continue;
                }

                $normalized = strtolower(trim($rule));
                if ($normalized === 'nullable') {
                    return true;
                }

                if ($normalized === 'required') {
                    $isRequired = true;
                }
            }
        }

        return ! $isRequired;
    }

    private function isStaticallyHiddenByAuth(NodeContract $node): bool
    {
        return $this->readProperty($node, 'canSee') === false
            || $this->readProperty($node, 'canSeeRule') === false;
    }

    private function hasVisibilityCondition(NodeContract $node): bool
    {
        $visible = $this->readProperty($node, 'visibleCondition');
        $hidden = $this->readProperty($node, 'hiddenCondition');

        return $visible !== null || $hidden !== null;
    }

    private function resolveSafeOutputPath(string $rawOutput): ?string
    {
        if ($rawOutput === '' || trim($rawOutput) === '') {
            $this->error('Output path cannot be empty.');

            return null;
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $rawOutput) === 1) {
            $this->error('Output path contains invalid control characters.');

            return null;
        }

        $normalized = str_replace('\\', '/', $rawOutput);
        if (preg_match('#(^|/)\.\.(/|$)#', $normalized) === 1) {
            $this->error("Unsafe output path [{$rawOutput}]: parent directory traversal (..) is not allowed.");

            return null;
        }

        if (preg_match('/(\.d\.ts|\.ts)$/i', $normalized) !== 1) {
            $this->error("Invalid output path [{$rawOutput}]: destination must end with .d.ts or .ts.");

            return null;
        }

        $basePath = $this->laravel->basePath();
        $realBase = realpath($basePath);
        if ($realBase === false) {
            $this->error("Unable to resolve project base path [{$basePath}].");

            return null;
        }

        $isAbsolute = str_starts_with($normalized, '/')
            || preg_match('/^[A-Za-z]:\//', $normalized) === 1;

        $candidate = $isAbsolute
            ? str_replace('/', DIRECTORY_SEPARATOR, $normalized)
            : $basePath.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, ltrim($normalized, '/'));

        if (is_link($candidate)) {
            $this->error("Unsafe output path [{$rawOutput}]: destination cannot be a symbolic link.");

            return null;
        }

        if (is_dir($candidate)) {
            $this->error("Invalid output path [{$rawOutput}]: destination is a directory.");

            return null;
        }

        $realBaseNormalized = rtrim($realBase, DIRECTORY_SEPARATOR);
        $basePathNormalized = rtrim(str_replace('/', DIRECTORY_SEPARATOR, $basePath), DIRECTORY_SEPARATOR);

        // Walk every intermediate directory segment from dirname($candidate) up to $realBase, rejecting live or dangling symlinks.
        $probe = dirname($candidate);
        $nearestExisting = null;

        while (true) {
            if ($probe === $realBaseNormalized || $probe === $basePathNormalized) {
                if ($nearestExisting === null && file_exists($probe)) {
                    $nearestExisting = $probe;
                }
                break;
            }

            if (is_link($probe)) {
                $this->error("Unsafe output path [{$rawOutput}]: destination chain contains a symbolic link.");

                return null;
            }

            if ($nearestExisting === null && file_exists($probe)) {
                $nearestExisting = $probe;
            }

            $parent = dirname($probe);
            if ($parent === $probe) {
                break;
            }

            $probe = $parent;
        }

        if ($nearestExisting === null) {
            $this->error("Unsafe output path [{$rawOutput}]: unable to locate existing parent directory inside project root.");

            return null;
        }

        if (! is_dir($nearestExisting)) {
            $this->error("Invalid output path [{$rawOutput}]: parent path [{$nearestExisting}] is not a directory.");

            return null;
        }

        $realAncestor = realpath($nearestExisting);
        if (
            $realAncestor === false
            || ($realAncestor !== $realBase && ! str_starts_with($realAncestor, $realBase.DIRECTORY_SEPARATOR))
        ) {
            $this->error("Unsafe output path [{$rawOutput}]: destination resolves outside project base_path().");

            return null;
        }

        return $candidate;
    }

    private function verifyExistingFile(Filesystem $files, string $path, string $expected): int
    {
        if (! $files->exists($path)) {
            $this->error("Type definitions file [{$path}] does not exist. Run `php artisan form-builder:types` to generate it.");

            return self::FAILURE;
        }

        try {
            $actual = $files->get($path);
        } catch (Throwable $exception) {
            $this->error("Failed to read [{$path}]: {$exception->getMessage()}");

            return self::FAILURE;
        }

        $normalizedActual = str_replace("\r\n", "\n", $actual);
        if ($normalizedActual !== $expected) {
            $this->error("Type definitions drift detected in [{$path}]. Run `php artisan form-builder:types` to regenerate.");

            return self::FAILURE;
        }

        $this->info("Type definitions in [{$path}] are up to date.");

        return self::SUCCESS;
    }

    private function writeFile(Filesystem $files, string $path, string $content): int
    {
        try {
            $directory = dirname($path);
            if (! $files->isDirectory($directory) && ! $files->makeDirectory($directory, 0755, true, true)) {
                $this->error("Failed to create output directory [{$directory}].");

                return self::FAILURE;
            }

            if ($files->put($path, $content) === false) {
                $this->error("Failed to write output file [{$path}].");

                return self::FAILURE;
            }
        } catch (Throwable $exception) {
            $this->error("Failed to write output file [{$path}]: {$exception->getMessage()}");

            return self::FAILURE;
        }

        $this->info("Generated TypeScript definitions at [{$path}].");

        return self::SUCCESS;
    }

    private function interfaceBaseName(string $formKey): string
    {
        $sanitized = preg_replace('/[^A-Za-z0-9]+/', '_', $formKey) ?? $formKey;
        $studly = Str::studly(trim($sanitized, '_'));

        if ($studly === '') {
            return 'Form';
        }

        if (preg_match('/^[0-9]/', $studly) === 1) {
            return 'Form'.$studly;
        }

        return $studly;
    }

    private function formatPropertyKey(string $key): string
    {
        if (preg_match('/^[A-Za-z_$][A-Za-z0-9_$]*\z/', $key) === 1) {
            return $key;
        }

        return $this->quoteString($key);
    }

    private function quoteString(string $value): string
    {
        return "'".str_replace(['\\', "'", "\n", "\r"], ['\\\\', "\\'", '\\n', '\\r'], $value)."'";
    }

    private function sanitizeJsDoc(string $message): string
    {
        $singleLine = preg_replace('/\s+/', ' ', trim($message)) ?? trim($message);

        return str_replace('*/', '*\/', $singleLine);
    }

    private function readProperty(object $object, string $property): mixed
    {
        $reflection = new ReflectionObject($object);

        while (true) {
            if ($reflection->hasProperty($property)) {
                return $reflection->getProperty($property)->getValue($object);
            }

            $parent = $reflection->getParentClass();
            if ($parent === false) {
                return null;
            }

            $reflection = new ReflectionClass($parent->getName());
        }
    }
}
