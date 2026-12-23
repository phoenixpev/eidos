<?php

declare(strict_types=1);

namespace Eidos\Forms\DevTools\Snapshot;

use Eidos\Forms\Forms\AbstractForm;
use ReflectionClass;

final class PhpStanManifestBuilder
{
    public const FORMAT_VERSION = 1;

    /**
     * @param  list<SchemaSnapshot>  $snapshots
     * @param  array<class-string, list<string>>  $subSchemas
     * @return array{
     *     formatVersion: int,
     *     forms: array<string, array<string, mixed>>,
     *     subSchemas: array<string, array<string, mixed>>,
     * }
     */
    public function build(array $snapshots, array $subSchemas = []): array
    {
        /** @var array<string, array<string, mixed>> $forms */
        $forms = [];

        foreach ($snapshots as $snapshot) {
            if ($snapshot->variant !== 'default' && isset($forms[$snapshot->formClass])) {
                // Prefer default variant entry; merge extra paths from additional variants.
                $existing = $forms[$snapshot->formClass];
                $existingPaths = is_array($existing['paths'] ?? null) ? $existing['paths'] : [];
                $variantPaths = array_keys(is_array($snapshot->content['fields'] ?? null) ? $snapshot->content['fields'] : []);
                $merged = array_values(array_unique([...$existingPaths, ...$variantPaths]));
                sort($merged);
                $existing['paths'] = $merged;
                $forms[$snapshot->formClass] = $existing;

                continue;
            }

            $forms[$snapshot->formClass] = $this->buildFormEntry($snapshot);
        }

        ksort($forms, SORT_STRING);

        /** @var array<string, array<string, mixed>> $subSchemaEntries */
        $subSchemaEntries = [];
        foreach ($subSchemas as $subClass => $paths) {
            $sortedPaths = array_values(array_unique($paths));
            sort($sortedPaths);
            $subSchemaEntries[$subClass] = [
                'paths' => $sortedPaths,
                'sourceHash' => $this->sourceHash($subClass),
            ];
        }
        ksort($subSchemaEntries, SORT_STRING);

        return [
            'formatVersion' => self::FORMAT_VERSION,
            'forms' => $forms,
            'subSchemas' => $subSchemaEntries,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildFormEntry(SchemaSnapshot $snapshot): array
    {
        $fields = is_array($snapshot->content['fields'] ?? null) ? $snapshot->content['fields'] : [];
        $paths = [];
        $savedPaths = [];
        /** @var array<string, list<string>> $repeaterChildren */
        $repeaterChildren = [];
        /** @var array<string, string> $deprecated */
        $deprecated = [];

        foreach ($fields as $path => $field) {
            if (! is_string($path) || ! is_array($field)) {
                continue;
            }

            $paths[] = $path;

            if (($field['saved'] ?? true) === true) {
                $savedPaths[] = $path;
            }

            if (is_string($field['deprecated'] ?? null) && $field['deprecated'] !== '') {
                $deprecated[$path] = $field['deprecated'];
            }

            $pos = strrpos($path, '.*.');
            if ($pos !== false) {
                $repeaterPath = substr($path, 0, $pos);
                $childName = substr($path, $pos + 3);
                if ($childName !== '') {
                    $repeaterChildren[$repeaterPath][] = $childName;
                }
            }
        }

        sort($paths);
        sort($savedPaths);
        ksort($deprecated, SORT_STRING);
        foreach ($repeaterChildren as $repPath => $children) {
            $unique = array_values(array_unique($children));
            sort($unique);
            $repeaterChildren[$repPath] = $unique;
        }
        ksort($repeaterChildren, SORT_STRING);

        $computedVariables = [];
        if (is_array($snapshot->content['computedVariables'] ?? null)) {
            foreach (array_keys($snapshot->content['computedVariables']) as $varName) {
                if (is_string($varName) && $varName !== '') {
                    $computedVariables[] = ltrim($varName, '$');
                }
            }
        }
        sort($computedVariables);

        $dynamicContainers = [];
        if (is_array($snapshot->content['dynamicContainers'] ?? null)) {
            foreach ($snapshot->content['dynamicContainers'] as $container) {
                if (is_string($container) && $container !== '') {
                    $dynamicContainers[] = $container;
                }
            }
        }
        sort($dynamicContainers);

        return [
            'computedVariables' => $computedVariables,
            'deprecated' => $deprecated,
            'dto' => $this->resolveDtoClass($snapshot->formClass),
            'dynamicContainers' => $dynamicContainers,
            'paths' => $paths,
            'repeaterChildren' => $repeaterChildren,
            'savedPaths' => $savedPaths,
            'sourceHash' => $this->sourceHash($snapshot->formClass),
        ];
    }

    private function sourceHash(string $className): ?string
    {
        if (! class_exists($className)) {
            return null;
        }

        $file = (new ReflectionClass($className))->getFileName();
        if ($file === false || ! is_file($file)) {
            return null;
        }

        $hash = sha1_file($file);

        return $hash !== false ? 'sha1:'.$hash : null;
    }

    private function resolveDtoClass(string $formClass): ?string
    {
        if (! class_exists($formClass) || ! is_subclass_of($formClass, AbstractForm::class)) {
            return null;
        }

        $reflection = new ReflectionClass($formClass);
        if (! $reflection->hasProperty('dto')) {
            return null;
        }

        $default = $reflection->getProperty('dto')->getDefaultValue();

        return is_string($default) && $default !== '' ? $default : null;
    }
}
