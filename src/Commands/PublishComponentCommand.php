<?php

declare(strict_types=1);

namespace Eidos\Forms\Commands;

use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Throwable;

final class PublishComponentCommand extends Command
{
    public const string PACKAGE_SPECIFIER = '@eidos/laravel-forms';

    /**
     * Strict static allowlist of 52 self-contained built-in Vue components eligible for ejection.
     * Dev-only components (FormDebugInspector, FieldPlayground) and internal-helper-coupled wrappers
     * (FormModal, FormProvider, FormRenderer) are intentionally excluded.
     *
     * @var array<string, array{path: string, category: string, aliases: list<string>}>
     */
    public const array ALLOWLIST = [
        // Fields (21)
        'TextField' => ['path' => 'fields/TextField.vue', 'category' => 'fields', 'aliases' => ['text', 'TextInput']],
        'PasswordField' => ['path' => 'fields/PasswordField.vue', 'category' => 'fields', 'aliases' => ['password', 'PasswordInput']],
        'TextareaField' => ['path' => 'fields/TextareaField.vue', 'category' => 'fields', 'aliases' => ['textarea', 'Textarea']],
        'NumberField' => ['path' => 'fields/NumberField.vue', 'category' => 'fields', 'aliases' => ['number', 'NumberInput']],
        'CurrencyField' => ['path' => 'fields/CurrencyField.vue', 'category' => 'fields', 'aliases' => ['currency', 'CurrencyInput']],
        'HiddenField' => ['path' => 'fields/HiddenField.vue', 'category' => 'fields', 'aliases' => ['hidden', 'HiddenInput']],
        'SelectField' => ['path' => 'fields/SelectField.vue', 'category' => 'fields', 'aliases' => ['select', 'Select']],
        'MultiSelectField' => ['path' => 'fields/MultiSelectField.vue', 'category' => 'fields', 'aliases' => ['multi-select', 'MultiSelect']],
        'ComboboxField' => ['path' => 'fields/ComboboxField.vue', 'category' => 'fields', 'aliases' => ['combobox', 'Combobox']],
        'CheckboxField' => ['path' => 'fields/CheckboxField.vue', 'category' => 'fields', 'aliases' => ['checkbox', 'Checkbox']],
        'CheckboxGroupField' => ['path' => 'fields/CheckboxGroupField.vue', 'category' => 'fields', 'aliases' => ['checkbox-group', 'CheckboxGroup']],
        'RadioGroupField' => ['path' => 'fields/RadioGroupField.vue', 'category' => 'fields', 'aliases' => ['radio-group', 'RadioGroup']],
        'ToggleField' => ['path' => 'fields/ToggleField.vue', 'category' => 'fields', 'aliases' => ['toggle', 'Toggle']],
        'SegmentedControlField' => ['path' => 'fields/SegmentedControlField.vue', 'category' => 'fields', 'aliases' => ['segmented-control', 'SegmentedControl']],
        'TagInputField' => ['path' => 'fields/TagInputField.vue', 'category' => 'fields', 'aliases' => ['tag-input', 'TagInput']],
        'DatePickerField' => ['path' => 'fields/DatePickerField.vue', 'category' => 'fields', 'aliases' => ['date', 'DatePicker']],
        'TimePickerField' => ['path' => 'fields/TimePickerField.vue', 'category' => 'fields', 'aliases' => ['time', 'TimePicker']],
        'DateTimePickerField' => ['path' => 'fields/DateTimePickerField.vue', 'category' => 'fields', 'aliases' => ['datetime', 'DateTimePicker']],
        'DateRangePickerField' => ['path' => 'fields/DateRangePickerField.vue', 'category' => 'fields', 'aliases' => ['date-range', 'DateRangePicker']],
        'FileUploadField' => ['path' => 'fields/FileUploadField.vue', 'category' => 'fields', 'aliases' => ['file', 'FileUpload']],
        'ImageUploadField' => ['path' => 'fields/ImageUploadField.vue', 'category' => 'fields', 'aliases' => ['image', 'ImageUpload']],

        // Shared Field UI (4)
        'FieldWrapper' => ['path' => 'fields/shared/FieldWrapper.vue', 'category' => 'shared', 'aliases' => []],
        'FieldReviewBadge' => ['path' => 'fields/shared/FieldReviewBadge.vue', 'category' => 'shared', 'aliases' => []],
        'OptionTemplateRenderer' => ['path' => 'fields/shared/OptionTemplateRenderer.vue', 'category' => 'shared', 'aliases' => []],
        'RemoteOptionsFooter' => ['path' => 'fields/shared/RemoteOptionsFooter.vue', 'category' => 'shared', 'aliases' => []],

        // Display Elements (5)
        'AlertElement' => ['path' => 'fields/display/AlertElement.vue', 'category' => 'display', 'aliases' => ['alert', 'Alert']],
        'HeadingElement' => ['path' => 'fields/display/HeadingElement.vue', 'category' => 'display', 'aliases' => ['heading', 'Heading']],
        'ParagraphElement' => ['path' => 'fields/display/ParagraphElement.vue', 'category' => 'display', 'aliases' => ['paragraph', 'Paragraph']],
        'DividerElement' => ['path' => 'fields/display/DividerElement.vue', 'category' => 'display', 'aliases' => ['divider', 'Divider']],
        'SummaryElement' => ['path' => 'fields/display/SummaryElement.vue', 'category' => 'display', 'aliases' => ['summary', 'Summary']],

        // Layouts (11)
        'GridLayout' => ['path' => 'layouts/GridLayout.vue', 'category' => 'layouts', 'aliases' => ['grid', 'Grid']],
        'ColumnsLayout' => ['path' => 'layouts/ColumnsLayout.vue', 'category' => 'layouts', 'aliases' => ['columns', 'Columns']],
        'FlexLayout' => ['path' => 'layouts/FlexLayout.vue', 'category' => 'layouts', 'aliases' => ['flex', 'Flex']],
        'SectionLayout' => ['path' => 'layouts/SectionLayout.vue', 'category' => 'layouts', 'aliases' => ['section', 'Section']],
        'FieldsetLayout' => ['path' => 'layouts/FieldsetLayout.vue', 'category' => 'layouts', 'aliases' => ['fieldset', 'Fieldset']],
        'GroupLayout' => ['path' => 'layouts/GroupLayout.vue', 'category' => 'layouts', 'aliases' => ['group', 'Group']],
        'TabsLayout' => ['path' => 'layouts/TabsLayout.vue', 'category' => 'layouts', 'aliases' => ['tabs', 'Tabs']],
        'StepLayout' => ['path' => 'layouts/StepLayout.vue', 'category' => 'layouts', 'aliases' => ['step', 'Step']],
        'RepeaterLayout' => ['path' => 'layouts/RepeaterLayout.vue', 'category' => 'layouts', 'aliases' => ['repeater', 'Repeater']],
        'TableRepeaterLayout' => ['path' => 'layouts/TableRepeaterLayout.vue', 'category' => 'layouts', 'aliases' => ['table_repeater', 'table-repeater', 'TableRepeater']],
        'BlockBuilderLayout' => ['path' => 'layouts/BlockBuilderLayout.vue', 'category' => 'layouts', 'aliases' => ['block_builder', 'block-builder', 'BlockBuilder']],

        // Actions (3)
        'ActionArea' => ['path' => 'actions/ActionArea.vue', 'category' => 'actions', 'aliases' => []],
        'ActionButton' => ['path' => 'actions/ActionButton.vue', 'category' => 'actions', 'aliases' => []],
        'ConfirmModal' => ['path' => 'actions/ConfirmModal.vue', 'category' => 'actions', 'aliases' => []],

        // Core UI (7)
        'AutosaveBanner' => ['path' => 'core/AutosaveBanner.vue', 'category' => 'core', 'aliases' => []],
        'AutosaveStatus' => ['path' => 'core/AutosaveStatus.vue', 'category' => 'core', 'aliases' => []],
        'FormClosedView' => ['path' => 'core/FormClosedView.vue', 'category' => 'core', 'aliases' => []],
        'FormErrorSummary' => ['path' => 'core/FormErrorSummary.vue', 'category' => 'core', 'aliases' => []],
        'FormPresenceBanner' => ['path' => 'core/FormPresenceBanner.vue', 'category' => 'core', 'aliases' => []],
        'FormSkeleton' => ['path' => 'core/FormSkeleton.vue', 'category' => 'core', 'aliases' => []],
        'FormSpamField' => ['path' => 'core/FormSpamField.vue', 'category' => 'core', 'aliases' => []],

        // Mode Views (1)
        'FormComparisonView' => ['path' => 'modes/FormComparisonView.vue', 'category' => 'modes', 'aliases' => []],
    ];

    protected $signature = 'form-builder:publish-component
        {component? : Built-in component name or alias to eject (e.g. SelectField, Select, select, FieldWrapper)}
        {--list : List all publishable built-in components and exit}
        {--path=components/forms : Target directory relative to resources/js/}
        {--force : Overwrite an existing file at the destination}';

    protected $description = 'Eject a built-in Eidos Vue component into your application with rewritten package imports';

    public function handle(Filesystem $files): int
    {
        if ((bool) $this->option('list')) {
            return $this->renderComponentList();
        }

        $rawComponent = $this->argument('component');
        if (! is_string($rawComponent) || $rawComponent === '') {
            $this->error('Specify a component name to publish or pass --list to view publishable components.');

            return self::FAILURE;
        }

        // Strict raw token validation before any alias normalization or filesystem access.
        if (preg_match('/^[A-Za-z0-9_-]+\z/', $rawComponent) !== 1) {
            $this->error("Invalid component name [{$rawComponent}]. Only letters, digits, hyphens, and underscores are allowed.");

            return self::FAILURE;
        }

        $canonicalName = $this->resolveAllowlistedName($rawComponent);
        if ($canonicalName === null) {
            $this->error("Component [{$rawComponent}] is not in the publishable allowlist. Run with --list to see supported components.");

            return self::FAILURE;
        }

        $rawPath = $this->option('path');
        $targetDir = $this->resolveSafeTargetDirectory(is_string($rawPath) ? $rawPath : '');
        if ($targetDir === null) {
            return self::FAILURE;
        }

        $sourcePath = $this->resolveSafeSourcePath(self::ALLOWLIST[$canonicalName]['path']);
        if ($sourcePath === null) {
            $this->error("Source file for component [{$canonicalName}] could not be verified inside package components directory.");

            return self::FAILURE;
        }

        $destination = $targetDir.DIRECTORY_SEPARATOR.$canonicalName.'.vue';
        $force = (bool) $this->option('force');

        if (is_link($destination)) {
            $this->error("Destination [{$destination}] is a symbolic link and cannot be overwritten.");

            return self::FAILURE;
        }

        if (is_dir($destination)) {
            $this->error("Destination [{$destination}] is a directory.");

            return self::FAILURE;
        }

        if ($files->exists($destination) && ! $force) {
            $this->error("Component [{$destination}] already exists. Re-run with --force to overwrite.");

            return self::FAILURE;
        }

        try {
            $source = $files->get($sourcePath);
            $rewritten = $this->rewriteRelativeImports($source);

            if (! $files->isDirectory($targetDir) && ! $files->makeDirectory($targetDir, 0755, true, true)) {
                $this->error("Failed to create destination directory [{$targetDir}].");

                return self::FAILURE;
            }

            if ($files->put($destination, $rewritten) === false) {
                $this->error("Failed to write component [{$destination}].");

                return self::FAILURE;
            }
        } catch (Throwable $exception) {
            $this->error("Failed to publish component [{$canonicalName}]: {$exception->getMessage()}");

            return self::FAILURE;
        }

        $this->info("Published [{$canonicalName}] to [{$destination}].");

        return self::SUCCESS;
    }

    private function renderComponentList(): int
    {
        $rows = [];
        foreach (self::ALLOWLIST as $name => $meta) {
            $rows[] = [
                $name,
                $meta['category'],
                $meta['aliases'] === [] ? '-' : implode(', ', $meta['aliases']),
            ];
        }

        $this->table(['Component', 'Category', 'Aliases'], $rows);

        return self::SUCCESS;
    }

    private function resolveAllowlistedName(string $rawComponent): ?string
    {
        $needle = strtolower($rawComponent);
        $compactNeedle = str_replace(['-', '_'], '', $needle);

        foreach (self::ALLOWLIST as $canonical => $meta) {
            $candidates = [$canonical, ...$meta['aliases']];
            foreach ($candidates as $candidate) {
                if (strtolower($candidate) === $needle) {
                    return $canonical;
                }
            }
        }

        foreach (self::ALLOWLIST as $canonical => $meta) {
            $candidates = [$canonical, ...$meta['aliases']];
            foreach ($candidates as $candidate) {
                if (str_replace(['-', '_'], '', strtolower($candidate)) === $compactNeedle) {
                    return $canonical;
                }
            }
        }

        return null;
    }

    private function resolveSafeSourcePath(string $relativePath): ?string
    {
        $componentsRoot = __DIR__.'/../../resources/js/components';
        $realRoot = realpath($componentsRoot);
        if ($realRoot === false) {
            return null;
        }

        $candidate = $realRoot.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
        if (! file_exists($candidate) || is_link($candidate) || is_dir($candidate)) {
            return null;
        }

        $realSource = realpath($candidate);
        if ($realSource === false || ! str_starts_with($realSource, $realRoot.DIRECTORY_SEPARATOR)) {
            return null;
        }

        return $realSource;
    }

    private function resolveSafeTargetDirectory(string $rawPath): ?string
    {
        if ($rawPath === '' || preg_match('/^[A-Za-z0-9_\/-]+\z/', $rawPath) !== 1) {
            $this->error("Unsafe target path [{$rawPath}]. Use a relative directory under resources/js/ containing only letters, digits, _, -, and /.");

            return null;
        }

        if (str_starts_with($rawPath, '/')) {
            $this->error("Unsafe target path [{$rawPath}]. Absolute paths are not allowed.");

            return null;
        }

        $segments = explode('/', rtrim($rawPath, '/'));
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                $this->error("Unsafe target path [{$rawPath}]. Empty, '.', and '..' segments are not allowed.");

                return null;
            }
        }

        $resourcesRoot = $this->laravel->resourcePath();
        $jsRoot = $this->laravel->resourcePath('js');
        $realResourcesRoot = realpath($resourcesRoot);
        $realJsRoot = realpath($jsRoot);
        $anchorRoot = $realJsRoot !== false ? $realJsRoot : $realResourcesRoot;

        if ($anchorRoot === false) {
            $this->error("Unable to resolve resources directory [{$resourcesRoot}].");

            return null;
        }

        if (is_link($jsRoot)) {
            $this->error("Unsafe target path [{$rawPath}]: resources/js cannot be a symbolic link.");

            return null;
        }

        $targetDir = $jsRoot.DIRECTORY_SEPARATOR.implode(DIRECTORY_SEPARATOR, $segments);

        // Reject symlinks anywhere along the target chain and verify the nearest existing ancestor stays inside anchorRoot.
        $current = $jsRoot;
        foreach ($segments as $segment) {
            $current .= DIRECTORY_SEPARATOR.$segment;
            if (is_link($current)) {
                $this->error("Unsafe target path [{$rawPath}]: destination chain contains a symbolic link.");

                return null;
            }

            if (file_exists($current) && ! is_dir($current)) {
                $this->error("Invalid target path [{$rawPath}]: [{$current}] exists and is not a directory.");

                return null;
            }
        }

        $probe = $targetDir;
        while (! file_exists($probe)) {
            $parent = dirname($probe);
            if ($parent === $probe) {
                $this->error("Unsafe target path [{$rawPath}]: unable to resolve parent directory.");

                return null;
            }
            $probe = $parent;
        }

        $realAncestor = realpath($probe);
        if (
            $realAncestor === false
            || ($realAncestor !== $anchorRoot && ! str_starts_with($realAncestor, $anchorRoot.DIRECTORY_SEPARATOR))
        ) {
            $this->error("Unsafe target path [{$rawPath}]: destination resolves outside resources/js/.");

            return null;
        }

        return $targetDir;
    }

    private function rewriteRelativeImports(string $content): string
    {
        $rewritten = preg_replace_callback(
            '/(<script\b[^>]*>)(.*?)(<\/script>)/is',
            fn (array $matches): string => $matches[1].$this->rewriteScriptImports($matches[2]).$matches[3],
            $content,
        );

        return is_string($rewritten) ? $rewritten : $content;
    }

    private function rewriteScriptImports(string $script): string
    {
        // Default + named import: import Foo, { Bar, type Baz } from './Foo.vue';
        $script = preg_replace_callback(
            '/(\bimport\s+)(type\s+)?([A-Za-z_$][A-Za-z0-9_$]*)\s*,\s*\{([^}]*)\}(\s+from\s+)([\'"])(\.\.?\/[^\'"]+)\6/s',
            static function (array $m): string {
                $parts = array_filter(
                    array_map('trim', explode(',', $m[4])),
                    static fn (string $part): bool => $part !== '',
                );
                $combined = implode(', ', [$m[3], ...$parts]);

                return $m[1].$m[2].'{ '.$combined.' }'.$m[5]."'".self::PACKAGE_SPECIFIER."'";
            },
            $script,
        ) ?? $script;

        // Default-only import: import FieldWrapper from './shared/FieldWrapper.vue';
        $script = preg_replace_callback(
            '/(\bimport\s+)(type\s+)?([A-Za-z_$][A-Za-z0-9_$]*)(\s+from\s+)([\'"])(\.\.?\/[^\'"]+)\5/s',
            static fn (array $m): string => $m[1].$m[2].'{ '.$m[3].' }'.$m[4]."'".self::PACKAGE_SPECIFIER."'",
            $script,
        ) ?? $script;

        // Named or type-named import / re-export: import { cn } from '../../engine/cn';
        $script = preg_replace_callback(
            '/(\b(?:import|export)\s+(?:type\s+)?\{[^}]*\}\s+from\s+)([\'"])(\.\.?\/[^\'"]+)\2/s',
            static fn (array $m): string => $m[1]."'".self::PACKAGE_SPECIFIER."'",
            $script,
        ) ?? $script;

        // Namespace import: import * as Utils from './utils';
        $script = preg_replace_callback(
            '/(\bimport\s+(?:type\s+)?\*\s+as\s+[A-Za-z_$][A-Za-z0-9_$]*\s+from\s+)([\'"])(\.\.?\/[^\'"]+)\2/s',
            static fn (array $m): string => $m[1]."'".self::PACKAGE_SPECIFIER."'",
            $script,
        ) ?? $script;

        // Side-effect relative import: import './styles.css';
        $script = preg_replace_callback(
            '/^([ \t]*import\s+)([\'"])(\.\.?\/[^\'"]+)\2/m',
            static fn (array $m): string => $m[1]."'".self::PACKAGE_SPECIFIER."'",
            $script,
        ) ?? $script;

        return $script;
    }
}
