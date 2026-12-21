<?php

declare(strict_types=1);

namespace Eidos\Forms\Mcp;

use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Fields\AbstractDisplayElement;
use Eidos\Forms\Fields\AbstractField;
use Eidos\Forms\Fields\AbstractOptionField;
use Eidos\Forms\Fields\MatrixField;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Support\FieldEncryption;
use Eidos\Forms\Support\PathResolver;
use ReflectionClass;

/**
 * Cohesive MCP schema inspection and payload allowlist filtering backed by a single recursive traversal.
 */
final class McpSchemaInspector
{
    /** @var list<string> */
    public const FORBIDDEN_PATH_SEGMENTS = ['__proto__', 'constructor', 'prototype'];

    /**
     * Build a recursive allowlist map strictly from effective, visible nodes.
     *
     * Sensitive/redacted/encrypted visible fields remain in this allowlist so
     * `createDraft()` can accept and encrypt them; JSON Schema and field metadata
     * omit them separately.
     *
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @return array<string, mixed>
     */
    public function collectAllowedNodeTree(array $nodes, array $authContext): array
    {
        /** @var array<string, mixed> $tree */
        $tree = [];
        $this->walk(
            nodes: $nodes,
            authContext: $authContext,
            prefix: null,
            ancestorCannotSee: false,
            ancestorCannotEdit: false,
            tree: $tree,
            onField: null,
        );

        return $tree ?? [];
    }

    /**
     * Collect metadata for visible, non-sensitive fields (including MatrixField expandable detail fields).
     *
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @return list<array{
     *     path: string,
     *     label: string,
     *     hint: string|null,
     *     component: string,
     *     required: bool,
     *     readOnly: bool,
     *     hasRemoteOptions: bool,
     *     dependsOn: list<string>,
     * }>
     */
    public function collectVisibleFieldMetadata(array $nodes, array $authContext): array
    {
        /**
         * @var list<array{
         *     path: string,
         *     label: string,
         *     hint: string|null,
         *     component: string,
         *     required: bool,
         *     readOnly: bool,
         *     hasRemoteOptions: bool,
         *     dependsOn: list<string>,
         * }> $fields
         */
        $fields = [];
        $nullTree = null;

        $this->walk(
            nodes: $nodes,
            authContext: $authContext,
            prefix: null,
            ancestorCannotSee: false,
            ancestorCannotEdit: false,
            tree: $nullTree,
            onField: function (FieldContract $field, string $path, bool $canSee, bool $canEdit) use (&$fields, $authContext): bool {
                if (! $canSee || $this->isSensitiveField($field)) {
                    return true;
                }

                $isReadonly = ! $canEdit
                    || ($field instanceof AbstractField && ($field->isReadonly() || $field->isDisabled()));

                $fields[] = [
                    'path' => $path,
                    'label' => $field instanceof AbstractField ? $field->getLabel() : $field->getName(),
                    'hint' => $field instanceof AbstractField ? $field->getHint() : null,
                    'component' => $field->getComponent(),
                    'required' => $this->isFieldRequired($field, $authContext),
                    'readOnly' => $isReadonly,
                    'hasRemoteOptions' => $field instanceof AbstractOptionField && $field->getOptionProvider() !== null,
                    'dependsOn' => $field instanceof AbstractOptionField ? $field->getDependsOn() : [],
                ];

                return true;
            },
        );

        return $fields;
    }

    /**
     * Find a visible field matching the normalized dot path for remote option queries.
     *
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @return array{field: FieldContract, path: string, canSee: bool, canEdit: bool}|null
     */
    public function findFieldForOptions(array $nodes, string $targetPath, array $authContext): ?array
    {
        /** @var array{field: FieldContract, path: string, canSee: bool, canEdit: bool}|null $match */
        $match = null;
        $nullTree = null;

        $this->walk(
            nodes: $nodes,
            authContext: $authContext,
            prefix: null,
            ancestorCannotSee: false,
            ancestorCannotEdit: false,
            tree: $nullTree,
            onField: static function (FieldContract $field, string $path, bool $canSee, bool $canEdit) use ($targetPath, &$match): bool {
                if ($path === $targetPath) {
                    $match = [
                        'field' => $field,
                        'path' => $path,
                        'canSee' => $canSee,
                        'canEdit' => $canEdit,
                    ];

                    return false;
                }

                return true;
            },
        );

        return $match;
    }

    /**
     * Strip internal keys, encryption markers, and prototype-pollution path segments recursively.
     *
     * @param  array<string, mixed>  $values
     * @param  list<string>  $internalKeys
     * @return array<string, mixed>
     */
    public function stripInternalKeysAndMarkers(array $values, array $internalKeys): array
    {
        $withoutInternal = PathResolver::forgetAtPaths($values, $internalKeys);
        $stripped = FieldEncryption::stripMarkers($withoutInternal);
        if (! is_array($stripped)) {
            return [];
        }

        return $this->onlyStringKeys($this->stripForbiddenKeysRecursive($stripped));
    }

    /**
     * Strip undeclared top-level and nested object/repeater/matrix/block keys.
     *
     * Pass `$dropInvalidBlockRows: true` for option dependencies so unauthorized
     * or malformed rows never reach option providers; keep `false` for `createDraft()`
     * so validation reports invalid-type errors.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $allowedTree
     * @return array<string, mixed>
     */
    public function filterDataByAllowedTree(array $data, array $allowedTree, bool $dropInvalidBlockRows = false): array
    {
        /** @var array<string, mixed> $filtered */
        $filtered = [];

        foreach ($data as $key => $value) {
            if (! array_key_exists($key, $allowedTree)) {
                continue;
            }

            $entry = $allowedTree[$key];
            if (! is_array($entry)) {
                continue;
            }

            $kind = $entry['kind'] ?? null;
            if ($kind === 'object' && is_array($value) && is_array($entry['children'] ?? null)) {
                $filtered[$key] = $this->filterDataByAllowedTree(
                    $this->onlyStringKeys($value),
                    $entry['children'],
                    $dropInvalidBlockRows,
                );

                continue;
            }

            if (($kind === 'repeater' || $kind === 'matrix') && is_array($value) && is_array($entry['children'] ?? null)) {
                $rows = [];
                foreach ($value as $rowKey => $row) {
                    if (is_array($row)) {
                        $rows[$rowKey] = $this->filterDataByAllowedTree(
                            $this->onlyStringKeys($row),
                            $entry['children'],
                            $dropInvalidBlockRows,
                        );
                    } elseif (! $dropInvalidBlockRows) {
                        $rows[$rowKey] = $row;
                    }
                }
                $filtered[$key] = $rows;

                continue;
            }

            if ($kind === 'block_builder' && is_array($value) && is_array($entry['blocks'] ?? null)) {
                $typeKey = is_string($entry['typeKey'] ?? null) ? $entry['typeKey'] : 'type';
                $dataKey = is_string($entry['dataKey'] ?? null) ? $entry['dataKey'] : 'data';
                $rows = [];
                foreach ($value as $rowKey => $row) {
                    if (! is_array($row)) {
                        if (! $dropInvalidBlockRows) {
                            $rows[$rowKey] = $row;
                        }

                        continue;
                    }

                    $blockType = $row[$typeKey] ?? null;
                    if (! is_string($blockType) || ! array_key_exists($blockType, $entry['blocks'])) {
                        if (! $dropInvalidBlockRows) {
                            $rows[$rowKey] = $row;
                        }

                        continue;
                    }

                    $cleanRow = [$typeKey => $blockType];
                    $rawItemData = $row[$dataKey] ?? null;
                    if (is_array($rawItemData) && is_array($entry['blocks'][$blockType])) {
                        $cleanRow[$dataKey] = $this->filterDataByAllowedTree(
                            $this->onlyStringKeys($rawItemData),
                            $entry['blocks'][$blockType],
                            $dropInvalidBlockRows,
                        );
                    } elseif (array_key_exists($dataKey, $row) && ! $dropInvalidBlockRows) {
                        $cleanRow[$dataKey] = $rawItemData;
                    }

                    if ($dropInvalidBlockRows) {
                        $rows[] = $cleanRow;
                    } else {
                        $rows[$rowKey] = $cleanRow;
                    }
                }
                $filtered[$key] = $rows;

                continue;
            }

            $filtered[$key] = $value;
        }

        return $filtered;
    }

    /**
     * Single recursive traversal covering BlockBuilder, Repeater, MatrixField, ContainerContract/Group, and FieldContract.
     *
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $authContext
     * @param  array<string, mixed>|null  $tree
     * @param  (callable(FieldContract, string, bool, bool): bool)|null  $onField
     * @return bool False when `$onField` stopped traversal early.
     */
    private function walk(
        array $nodes,
        array $authContext,
        ?string $prefix,
        bool $ancestorCannotSee,
        bool $ancestorCannotEdit,
        ?array &$tree,
        ?callable $onField,
    ): bool {
        foreach ($nodes as $node) {
            if ($node instanceof AbstractDisplayElement) {
                continue;
            }

            $nodeCanSee = ! $ancestorCannotSee && $this->nodeCanBeSeen($node, $authContext);
            if (! $nodeCanSee) {
                continue;
            }

            $nodeCanEdit = ! $ancestorCannotEdit && $this->nodeCanBeEdited($node, $authContext);

            if ($node instanceof BlockBuilder) {
                $name = $node->getName();
                if ($name === '' || $this->isDisallowedKey($name)) {
                    continue;
                }

                $blockCanEdit = $nodeCanEdit && ! $node->isReadonly();
                $blockPrefix = $this->joinPath($prefix, $name).'.*.'.$node->getDataKey();
                /** @var array<string, array<string, mixed>> $blocks */
                $blocks = [];

                foreach ($node->getBlocks() as $block) {
                    if (! $block->canBeSeen($authContext)) {
                        continue;
                    }

                    $blockTree = $tree !== null ? [] : null;
                    $keepGoing = $this->walk(
                        nodes: $block->getSchema(),
                        authContext: $authContext,
                        prefix: $blockPrefix,
                        ancestorCannotSee: false,
                        ancestorCannotEdit: ! $blockCanEdit,
                        tree: $blockTree,
                        onField: $onField,
                    );

                    if ($tree !== null && is_array($blockTree)) {
                        $blocks[$block->getType()] = $blockTree;
                    }

                    if (! $keepGoing) {
                        return false;
                    }
                }

                if ($tree !== null) {
                    $tree[$name] = [
                        'kind' => 'block_builder',
                        'typeKey' => $node->getTypeKey(),
                        'dataKey' => $node->getDataKey(),
                        'blocks' => $blocks,
                    ];
                }

                continue;
            }

            if ($node instanceof Repeater) {
                $name = $node->getName();
                if ($name === '' || $this->isDisallowedKey($name)) {
                    continue;
                }

                $repeaterCanEdit = $nodeCanEdit && ! $node->isReadonly();
                $repeaterPrefix = $this->joinPath($prefix, $name).'.*';
                $childrenTree = $tree !== null ? [] : null;

                $keepGoing = $this->walk(
                    nodes: [...$node->getChildren(), ...$node->getPivotSchema()],
                    authContext: $authContext,
                    prefix: $repeaterPrefix,
                    ancestorCannotSee: false,
                    ancestorCannotEdit: ! $repeaterCanEdit,
                    tree: $childrenTree,
                    onField: $onField,
                );

                if ($tree !== null && is_array($childrenTree)) {
                    $tree[$name] = [
                        'kind' => 'repeater',
                        'children' => $childrenTree,
                    ];
                }

                if (! $keepGoing) {
                    return false;
                }

                continue;
            }

            if ($node instanceof MatrixField) {
                $name = $node->getName();
                if ($name === '' || $this->isDisallowedKey($name)) {
                    continue;
                }

                // Do not expose metadata or query options inside a sensitive matrix.
                if ($tree === null && $this->isSensitiveField($node)) {
                    continue;
                }

                $matrixPath = $this->joinPath($prefix, $name);
                $matrixCanEdit = $nodeCanEdit && ! $node->isReadonly();

                if ($onField !== null && ! $onField($node, $matrixPath, true, $matrixCanEdit)) {
                    return false;
                }

                $detailNodes = $node->getExpandableDetailSchema();
                $detailTree = $tree !== null ? [] : null;

                if ($detailNodes !== []) {
                    $keepGoing = $this->walk(
                        nodes: $detailNodes,
                        authContext: $authContext,
                        prefix: "{$matrixPath}.*",
                        ancestorCannotSee: false,
                        ancestorCannotEdit: ! $matrixCanEdit,
                        tree: $detailTree,
                        onField: $onField,
                    );

                    if (! $keepGoing) {
                        return false;
                    }
                }

                if ($tree !== null) {
                    /** @var array<string, true> $hiddenDetails */
                    $hiddenDetails = [];
                    foreach ($detailNodes as $detailNode) {
                        if (! $this->nodeCanBeSeen($detailNode, $authContext)) {
                            $hiddenDetails[$detailNode->getName()] = true;
                        }
                    }

                    /** @var array<string, mixed> $rowAllowed */
                    $rowAllowed = [];
                    foreach ([...$this->extractMatrixMetaKeys(), ...$this->extractMatrixColumnKeys($node)] as $allowedKey) {
                        if (! isset($hiddenDetails[$allowedKey])) {
                            $rowAllowed[$allowedKey] = ['kind' => 'field'];
                        }
                    }

                    if (is_array($detailTree)) {
                        $rowAllowed = $this->mergeAllowedMaps($rowAllowed, $detailTree);
                    }

                    $tree[$name] = [
                        'kind' => 'matrix',
                        'children' => $rowAllowed,
                    ];
                }

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                if ($groupPrefix !== null && $groupPrefix !== '') {
                    $segments = array_values(array_filter(
                        explode('.', $groupPrefix),
                        static fn (string $segment): bool => $segment !== '',
                    ));
                    if ($segments === [] || $this->containsDisallowedSegment($segments)) {
                        continue;
                    }

                    $nextPrefix = $this->joinPath($prefix, $groupPrefix);
                    $childTree = $tree !== null ? [] : null;

                    $keepGoing = $this->walk(
                        nodes: $node->getChildren(),
                        authContext: $authContext,
                        prefix: $nextPrefix,
                        ancestorCannotSee: false,
                        ancestorCannotEdit: ! $nodeCanEdit,
                        tree: $childTree,
                        onField: $onField,
                    );

                    if ($tree !== null && is_array($childTree)) {
                        $this->mergePrefixedObjectTree($tree, $segments, $childTree);
                    }

                    if (! $keepGoing) {
                        return false;
                    }

                    continue;
                }

                $keepGoing = $this->walk(
                    nodes: $node->getChildren(),
                    authContext: $authContext,
                    prefix: $prefix,
                    ancestorCannotSee: false,
                    ancestorCannotEdit: ! $nodeCanEdit,
                    tree: $tree,
                    onField: $onField,
                );

                if (! $keepGoing) {
                    return false;
                }

                continue;
            }

            if ($node instanceof FieldContract) {
                $name = $node->getName();
                if ($name === '' || $this->isDisallowedKey($name)) {
                    continue;
                }

                if ($onField !== null && ! $onField($node, $this->joinPath($prefix, $name), true, $nodeCanEdit)) {
                    return false;
                }

                if ($tree !== null) {
                    $tree[$name] = ['kind' => 'field'];
                }
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $authContext
     */
    private function isFieldRequired(FieldContract $field, array $authContext): bool
    {
        if ($field instanceof AbstractField && $field->isRequired([], $authContext)) {
            return true;
        }

        foreach ($field->getRules([]) as $rule) {
            if (is_string($rule) && strtolower(trim($rule)) === 'required') {
                return true;
            }
        }

        return false;
    }

    private function isSensitiveField(FieldContract $field): bool
    {
        return $field->isSensitive() || $field->isRedacted() || $field->isEncrypted();
    }

    /**
     * @return list<string>
     */
    private function extractMatrixColumnKeys(MatrixField $matrix): array
    {
        $reflection = new ReflectionClass(MatrixField::class);
        $rawColumns = $reflection->getProperty('columns')->getValue($matrix);
        if (! is_array($rawColumns)) {
            return [];
        }

        $keys = [];
        foreach ($rawColumns as $column) {
            if (! is_array($column)) {
                continue;
            }

            $key = $column['key'] ?? null;
            if (is_string($key) && $key !== '' && ! $this->isDisallowedKey($key) && ! in_array($key, $keys, true)) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    /**
     * Read MatrixField::ALLOWED_ROW_META_KEYS via Reflection since the constant is private.
     *
     * @return list<string>
     */
    private function extractMatrixMetaKeys(): array
    {
        $reflection = new ReflectionClass(MatrixField::class);
        $rawMetaKeys = $reflection->getConstant('ALLOWED_ROW_META_KEYS');
        if (! is_array($rawMetaKeys)) {
            return [];
        }

        $keys = [];
        foreach ($rawMetaKeys as $key) {
            if (is_string($key) && $key !== '' && ! $this->isDisallowedKey($key)) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    /**
     * @param  array<string, mixed>  $target
     * @param  list<string>  $segments
     * @param  array<string, mixed>  $children
     */
    private function mergePrefixedObjectTree(array &$target, array $segments, array $children): void
    {
        $segment = array_shift($segments);
        if ($segment === null || $segment === '') {
            return;
        }

        $existing = $target[$segment] ?? null;
        /** @var array<string, mixed> $existingChildren */
        $existingChildren = is_array($existing) && ($existing['kind'] ?? null) === 'object' && is_array($existing['children'] ?? null)
            ? $existing['children']
            : [];

        if ($segments !== []) {
            $this->mergePrefixedObjectTree($existingChildren, $segments, $children);
        } else {
            $existingChildren = $this->mergeAllowedMaps($existingChildren, $children);
        }

        $target[$segment] = [
            'kind' => 'object',
            'children' => $existingChildren,
        ];
    }

    /**
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $overlay
     * @return array<string, mixed>
     */
    private function mergeAllowedMaps(array $base, array $overlay): array
    {
        foreach ($overlay as $key => $entry) {
            if (
                isset($base[$key])
                && is_array($base[$key])
                && is_array($entry)
                && ($base[$key]['kind'] ?? null) === 'object'
                && ($entry['kind'] ?? null) === 'object'
                && is_array($base[$key]['children'] ?? null)
                && is_array($entry['children'] ?? null)
            ) {
                $base[$key] = [
                    'kind' => 'object',
                    'children' => $this->mergeAllowedMaps($base[$key]['children'], $entry['children']),
                ];

                continue;
            }

            $base[$key] = $entry;
        }

        return $base;
    }

    /**
     * @param  array<int|string, mixed>  $data
     * @return array<int|string, mixed>
     */
    private function stripForbiddenKeysRecursive(array $data): array
    {
        $wasList = array_is_list($data);
        $result = [];

        foreach ($data as $key => $value) {
            if (is_string($key) && in_array($key, self::FORBIDDEN_PATH_SEGMENTS, true)) {
                continue;
            }

            if (is_array($value)) {
                $value = $this->stripForbiddenKeysRecursive($value);
            }

            if ($wasList) {
                $result[] = $value;
            } else {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    private function isDisallowedKey(string $key): bool
    {
        return in_array($key, AbstractForm::INTERNAL_KEYS, true)
            || in_array($key, self::FORBIDDEN_PATH_SEGMENTS, true);
    }

    /**
     * @param  list<string>  $segments
     */
    private function containsDisallowedSegment(array $segments): bool
    {
        foreach ($segments as $segment) {
            if ($this->isDisallowedKey($segment)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int|string, mixed>  $data
     * @return array<string, mixed>
     */
    private function onlyStringKeys(array $data): array
    {
        /** @var array<string, mixed> $result */
        $result = [];
        foreach ($data as $key => $value) {
            if (is_string($key)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    private function joinPath(?string $prefix, string $segment): string
    {
        if ($prefix === null || $prefix === '') {
            return $segment;
        }

        return "{$prefix}.{$segment}";
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function nodeCanBeSeen(NodeContract $node, array $context): bool
    {
        if (method_exists($node, 'canBeSeen')) {
            return $node->canBeSeen($context) !== false;
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function nodeCanBeEdited(NodeContract $node, array $context): bool
    {
        if (method_exists($node, 'canBeEdited')) {
            return $node->canBeEdited($context) !== false;
        }

        return true;
    }
}
