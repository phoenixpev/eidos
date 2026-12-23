<?php

declare(strict_types=1);

namespace Eidos\Forms\DevTools\Snapshot;

use Eidos\Forms\Support\SchemaHasher;
use InvalidArgumentException;
use JsonException;
use JsonSerializable;

final readonly class SchemaSnapshot implements JsonSerializable
{
    public const FORMAT = 'form-builder.snapshot';

    public const FORMAT_VERSION = 1;

    /**
     * @param  array<string, mixed>  $content
     * @param  array<string, mixed>  $meta
     */
    public function __construct(
        public string $formKey,
        public string $formClass,
        public string $variant,
        public int $version,
        public string $schemaHash,
        public array $content,
        public array $meta = [],
    ) {}

    /**
     * @return array{
     *     '$format': string,
     *     formatVersion: int,
     *     formKey: string,
     *     formClass: string,
     *     variant: string,
     *     version: int,
     *     schemaHash: string,
     *     content: array<string, mixed>,
     *     meta: array<string, mixed>,
     * }
     */
    public function toArray(): array
    {
        return [
            '$format' => self::FORMAT,
            'formatVersion' => self::FORMAT_VERSION,
            'formKey' => $this->formKey,
            'formClass' => $this->formClass,
            'variant' => $this->variant,
            'version' => $this->version,
            'schemaHash' => $this->schemaHash,
            'content' => $this->content,
            'meta' => $this->meta,
        ];
    }

    /**
     * Return the contract array shape expected by SchemaSnapshotterContract.
     *
     * @return array{
     *     formKey: string,
     *     formClass: class-string<\Eidos\Forms\Forms\AbstractForm>,
     *     variant: string,
     *     version: int,
     *     schemaHash: string,
     *     content: array<string, mixed>,
     *     meta: array<string, mixed>,
     * }
     */
    public function toContractArray(): array
    {
        /** @var class-string<\Eidos\Forms\Forms\AbstractForm> $formClass */
        $formClass = $this->formClass;

        return [
            'formKey' => $this->formKey,
            'formClass' => $formClass,
            'variant' => $this->variant,
            'version' => $this->version,
            'schemaHash' => $this->schemaHash,
            'content' => $this->content,
            'meta' => $this->meta,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    public function toCanonicalJson(): string
    {
        $normalizer = new SnapshotNormalizer;
        $ordered = [
            '$format' => self::FORMAT,
            'formatVersion' => self::FORMAT_VERSION,
            'formKey' => $this->formKey,
            'formClass' => $this->formClass,
            'variant' => $this->variant,
            'version' => $this->version,
            'schemaHash' => $this->schemaHash,
            'content' => $normalizer->sortKeysRecursive($this->content),
            'meta' => $normalizer->sortKeysRecursive($this->meta),
        ];

        $json = json_encode(
            $ordered,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        );

        return str_replace(["\r\n", "\r"], "\n", $json)."\n";
    }

    /**
     * Compare canonical content only (ignoring meta and schemaHash).
     *
     * @param  list<string>  $ignore
     */
    public function equals(self $other, array $ignore = []): bool
    {
        $normalizer = new SnapshotNormalizer;

        $left = $normalizer->stripIgnoredKeys($normalizer->sortKeysRecursive($this->content), $ignore);
        $right = $normalizer->stripIgnoredKeys($normalizer->sortKeysRecursive($other->content), $ignore);

        return json_encode($left, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
            === json_encode($right, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    public static function fromFile(string $path): self
    {
        if (! is_file($path)) {
            throw new InvalidArgumentException("Schema snapshot file [{$path}] does not exist.");
        }

        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new InvalidArgumentException("Unable to read schema snapshot file [{$path}].");
        }

        return self::fromJson($raw, $path);
    }

    public static function fromJson(string $raw, string $source = '<memory>'): self
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $raw);

        try {
            $decoded = json_decode($normalized, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException("Malformed schema snapshot JSON in [{$source}]: {$exception->getMessage()}", previous: $exception);
        }

        if (! is_array($decoded)) {
            throw new InvalidArgumentException("Schema snapshot in [{$source}] must decode to an object.");
        }

        if (isset($decoded['$format']) && $decoded['$format'] !== self::FORMAT) {
            throw new InvalidArgumentException("Unsupported schema snapshot format in [{$source}].");
        }

        $formatVersion = $decoded['formatVersion'] ?? self::FORMAT_VERSION;
        if (! is_int($formatVersion) || $formatVersion !== self::FORMAT_VERSION) {
            throw new InvalidArgumentException("Unsupported schema snapshot formatVersion in [{$source}].");
        }

        $formKey = $decoded['formKey'] ?? null;
        $formClass = $decoded['formClass'] ?? null;
        $variant = $decoded['variant'] ?? 'default';
        $version = $decoded['version'] ?? 1;
        $schemaHash = $decoded['schemaHash'] ?? '';
        $content = $decoded['content'] ?? null;
        $meta = $decoded['meta'] ?? [];

        if (! is_string($formKey) || $formKey === '') {
            throw new InvalidArgumentException("Schema snapshot in [{$source}] is missing a valid [formKey].");
        }

        if (! is_string($formClass) || $formClass === '') {
            throw new InvalidArgumentException("Schema snapshot in [{$source}] is missing a valid [formClass].");
        }

        if (! is_string($variant) || $variant === '') {
            $variant = 'default';
        }

        if (! is_int($version)) {
            throw new InvalidArgumentException("Schema snapshot in [{$source}] is missing an integer [version].");
        }

        if (! is_string($schemaHash)) {
            throw new InvalidArgumentException("Schema snapshot in [{$source}] has an invalid [schemaHash].");
        }

        if (! is_array($content)) {
            throw new InvalidArgumentException("Schema snapshot in [{$source}] is missing a valid [content] object.");
        }

        /** @var array<string, mixed> $contentMap */
        $contentMap = $content;
        /** @var array<string, mixed> $metaMap */
        $metaMap = is_array($meta) ? $meta : [];

        return new self(
            formKey: $formKey,
            formClass: $formClass,
            variant: $variant,
            version: $version,
            schemaHash: $schemaHash,
            content: $contentMap,
            meta: $metaMap,
        );
    }

    /**
     * Build a snapshot from a compiled static schema archive record (e.g. E01 form_schema_versions).
     *
     * @param  array<string, mixed>  $compiled
     */
    public static function fromCompiledSchema(array $compiled, string $formClass, string $variant = 'default'): self
    {
        if (isset($compiled['content']) && is_array($compiled['content'])) {
            $formKey = is_string($compiled['formKey'] ?? null) && $compiled['formKey'] !== ''
                ? $compiled['formKey']
                : (is_string($compiled['id'] ?? null) ? $compiled['id'] : 'unknown');
            $version = is_int($compiled['version'] ?? null) ? $compiled['version'] : 1;
            $hash = is_string($compiled['schemaHash'] ?? null) ? $compiled['schemaHash'] : '';
            /** @var array<string, mixed> $content */
            $content = $compiled['content'];
            /** @var array<string, mixed> $meta */
            $meta = is_array($compiled['meta'] ?? null) ? $compiled['meta'] : [];

            return new self(
                formKey: $formKey,
                formClass: $formClass,
                variant: is_string($compiled['variant'] ?? null) && $compiled['variant'] !== '' ? $compiled['variant'] : $variant,
                version: $version,
                schemaHash: $hash,
                content: $content,
                meta: $meta,
            );
        }

        $formKey = is_string($compiled['id'] ?? null) && $compiled['id'] !== ''
            ? $compiled['id']
            : (is_string($compiled['formKey'] ?? null) ? $compiled['formKey'] : 'unknown');
        $version = is_int($compiled['version'] ?? null) ? $compiled['version'] : 1;
        $rawNodes = is_array($compiled['nodes'] ?? null)
            ? $compiled['nodes']
            : (is_array($compiled['schema'] ?? null) ? $compiled['schema'] : []);
        $computedVariables = is_array($compiled['computedVariables'] ?? null) ? $compiled['computedVariables'] : [];
        $formulaAsts = is_array($compiled['formulaAsts'] ?? null) ? $compiled['formulaAsts'] : [];
        $conditionAsts = is_array($compiled['conditionAsts'] ?? null) ? $compiled['conditionAsts'] : [];

        /** @var array<string, array<string, mixed>> $fields */
        $fields = [];
        /** @var list<array<string, mixed>> $tree */
        $tree = [];
        self::extractFromCompiledNodes($rawNodes, '', null, $fields, $tree);

        ksort($fields, SORT_STRING);

        $schemaHash = is_string($compiled['schemaHash'] ?? null) && $compiled['schemaHash'] !== ''
            ? $compiled['schemaHash']
            : SchemaHasher::hashCanonical(
                nodes: array_values(array_filter($rawNodes, 'is_array')),
                computedVariables: array_values(array_filter($computedVariables, 'is_array')),
                formulaAsts: $formulaAsts,
                conditionAsts: $conditionAsts,
            );

        $normalizedVars = [];
        foreach ($computedVariables as $key => $entry) {
            if (is_string($key) && is_string($entry)) {
                $normalizedVars[$key] = $entry;
            } elseif (is_array($entry) && is_string($entry['name'] ?? null) && is_string($entry['expression'] ?? null)) {
                $normalizedVars[$entry['name']] = $entry['expression'];
            }
        }
        ksort($normalizedVars, SORT_STRING);

        $mode = is_string($compiled['mode'] ?? null) ? $compiled['mode'] : 'single_page';
        $actions = is_array($compiled['actions'] ?? null) ? array_values($compiled['actions']) : [];
        $dynamicContainers = is_array($compiled['dynamicContainers'] ?? null) ? array_values($compiled['dynamicContainers']) : [];

        return new self(
            formKey: $formKey,
            formClass: $formClass,
            variant: $variant,
            version: $version,
            schemaHash: $schemaHash,
            content: [
                'actions' => $actions,
                'computedVariables' => $normalizedVars,
                'dynamicContainers' => $dynamicContainers,
                'fields' => $fields,
                'mode' => $mode,
                'tree' => $tree,
            ],
            meta: [
                'source' => 'compiled_schema',
            ],
        );
    }

    /**
     * @param  array<mixed, mixed>  $nodes
     * @param  array<string, array<string, mixed>>  $fields
     * @param  list<array<string, mixed>>  $tree
     */
    private static function extractFromCompiledNodes(
        array $nodes,
        string $prefix,
        ?string $parent,
        array &$fields,
        array &$tree,
    ): void {
        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }

            $nodeType = is_string($node['nodeType'] ?? null) ? $node['nodeType'] : '';
            $component = is_string($node['component'] ?? null) ? $node['component'] : '';
            $name = is_string($node['name'] ?? null) ? $node['name'] : '';
            $explicitPath = is_string($node['path'] ?? null) ? $node['path'] : '';
            $props = is_array($node['props'] ?? null) ? $node['props'] : [];

            if ($nodeType === 'container' || is_array($node['children'] ?? null) || is_array($node['blocks'] ?? null)) {
                $isRepeater = in_array($component, ['repeater', 'table_repeater'], true);
                $groupPrefix = $component === 'group' && is_string($props['prefix'] ?? null) ? $props['prefix'] : '';
                $containerPath = $explicitPath !== ''
                    ? $explicitPath
                    : ($groupPrefix !== '' ? self::joinPath($prefix, $groupPrefix) : ($name !== '' ? self::joinPath($prefix, $name) : $prefix));
                $childPrefix = $isRepeater
                    ? $containerPath.'.*'
                    : ($component === 'group' && $groupPrefix !== '' ? $containerPath : $prefix);

                /** @var list<array<string, mixed>> $childTree */
                $childTree = [];
                if (is_array($node['children'] ?? null)) {
                    self::extractFromCompiledNodes($node['children'], $childPrefix, $name !== '' ? $name : $parent, $fields, $childTree);
                }

                $treeEntry = [
                    'type' => $component !== '' ? $component : 'container',
                    'name' => $name,
                    'children' => $childTree,
                ];
                if (is_array($node['conditions'] ?? null) && $node['conditions'] !== []) {
                    $treeEntry['conditions'] = $node['conditions'];
                }
                $tree[] = $treeEntry;

                continue;
            }

            if ($nodeType === 'display') {
                continue;
            }

            $path = $explicitPath !== '' ? $explicitPath : self::joinPath($prefix, $name);
            if ($path === '') {
                continue;
            }

            $fields[$path] = [
                'aliasFrom' => is_array($node['aliases'] ?? null) ? array_values($node['aliases']) : [],
                'authorization' => [
                    'canEdit' => null,
                    'canSee' => null,
                    'feature' => $node['feature'] ?? null,
                ],
                'cast' => is_string($node['cast'] ?? null) ? $node['cast'] : null,
                'class' => is_string($node['class'] ?? null) ? $node['class'] : '',
                'component' => $component,
                'conditions' => is_array($node['conditions'] ?? null) ? $node['conditions'] : [],
                'dependsOn' => is_array($node['dependsOn'] ?? null) ? array_values($node['dependsOn']) : [],
                'deprecated' => is_string($node['deprecated'] ?? null) ? $node['deprecated'] : null,
                'hint' => is_string($node['hint'] ?? null) ? $node['hint'] : null,
                'label' => is_string($node['label'] ?? null) ? $node['label'] : $name,
                'multiple' => (bool) ($node['multiple'] ?? false),
                'options' => is_array($node['options'] ?? null) ? $node['options'] : null,
                'parent' => $parent,
                'requiredWhen' => is_array($node['conditions'] ?? null) ? ($node['conditions']['required'] ?? null) : null,
                'rules' => is_array($node['rules'] ?? null) ? array_values($node['rules']) : [],
                'saved' => (bool) ($node['saved'] ?? true),
                'security' => is_array($node['security'] ?? null) ? $node['security'] : [
                    'encrypted' => (bool) ($node['encrypted'] ?? false),
                    'excludeFromAutosave' => (bool) ($node['excludeFromAutosave'] ?? false),
                    'excludeFromDrafts' => (bool) ($node['excludeFromDrafts'] ?? false),
                    'pii' => $node['pii'] ?? null,
                    'redacted' => (bool) ($node['redacted'] ?? false),
                    'sensitive' => (bool) ($node['sensitive'] ?? false),
                ],
            ];

            $tree[] = ['type' => 'field', 'name' => $path];
        }
    }

    private static function joinPath(string $prefix, string $segment): string
    {
        if ($prefix === '') {
            return $segment;
        }

        if ($segment === '') {
            return $prefix;
        }

        return $prefix.'.'.$segment;
    }
}
