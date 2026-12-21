<?php

declare(strict_types=1);

namespace Eidos\Forms\Support;

use InvalidArgumentException;

final class SchemaHasher
{
    public const MAX_DEPTH = 64;

    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

    /**
     * Compute a deterministic raw 64-char lowercase hex SHA-256 over the canonical schema payload.
     *
     * @param  list<array<string, mixed>>  $nodes
     * @param  list<array<string, mixed>>  $computedVariables
     * @param  array<string, array<string, mixed>>  $formulaAsts
     * @param  array<string, array<string, mixed>>  $conditionAsts
     * @param  array<string, mixed>|null  $configOverrides
     */
    public static function hashCanonical(
        array $nodes,
        array $computedVariables = [],
        array $formulaAsts = [],
        array $conditionAsts = [],
        ?array $configOverrides = null,
    ): string {
        if ($configOverrides !== null) {
            // Preserve the legacy conditionAsts.__config_overrides canonical slot for hash compatibility.
            $conditionAsts['__config_overrides'] = $configOverrides;
        }

        $canonical = self::canonicalize([
            'conditionAsts' => $conditionAsts,
            'computedVariables' => $computedVariables,
            'formulaAsts' => $formulaAsts,
            'nodes' => $nodes,
        ]);

        return hash('sha256', json_encode($canonical, self::JSON_FLAGS));
    }

    /**
     * Compute a deterministic raw 64-char lowercase hex SHA-256 over normalized node paths and component/node types only.
     *
     * @param  list<array<string, mixed>>  $nodes
     */
    public static function hashStructure(array $nodes): string
    {
        /** @var list<array{component: string, nodeType: string, path: string}> $entries */
        $entries = [];
        self::collectStructureEntries($nodes, '', $entries);

        usort($entries, static function (array $a, array $b): int {
            return [$a['path'], $a['nodeType'], $a['component']]
                <=> [$b['path'], $b['nodeType'], $b['component']];
        });

        return hash('sha256', json_encode($entries, self::JSON_FLAGS));
    }

    /**
     * @param  array<mixed, mixed>  $nodes
     * @param  list<array{component: string, nodeType: string, path: string}>  $entries
     */
    private static function collectStructureEntries(array $nodes, string $parentPath, array &$entries, int $depth = 0): void
    {
        if ($depth > self::MAX_DEPTH) {
            throw new InvalidArgumentException('Schema nesting depth exceeds maximum of '.self::MAX_DEPTH.'.');
        }

        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }

            $component = is_string($node['component'] ?? null) ? trim($node['component']) : '';
            $nodeType = is_string($node['nodeType'] ?? null) ? trim($node['nodeType']) : '';
            $name = is_string($node['name'] ?? null) ? trim($node['name']) : '';
            $explicitPath = is_string($node['path'] ?? null) ? trim($node['path']) : '';
            $groupPrefix = $component === 'group' ? self::readStringProp($node, 'prefix') : '';

            $path = match (true) {
                $explicitPath !== '' => $explicitPath,
                $groupPrefix !== '' => self::joinPath($parentPath, $groupPrefix),
                $name !== '' => self::joinPath($parentPath, $name),
                default => $parentPath,
            };

            $entries[] = [
                'component' => $component,
                'nodeType' => $nodeType,
                'path' => $path,
            ];

            $blocks = $node['blocks'] ?? null;
            if (is_array($blocks)) {
                $dataKey = self::readStringProp($node, 'dataKey');
                if ($dataKey === '') {
                    $dataKey = 'data';
                }

                foreach ($blocks as $block) {
                    if (! is_array($block)) {
                        continue;
                    }

                    $blockType = is_string($block['type'] ?? null) ? trim($block['type']) : '';
                    $blockPrefix = $blockType !== ''
                        ? self::joinPath(self::joinPath($path, $blockType), $dataKey)
                        : $path;

                    $blockNodes = $block['children'] ?? ($block['schema'] ?? null);
                    if (is_array($blockNodes)) {
                        self::collectStructureEntries($blockNodes, $blockPrefix, $entries, $depth + 1);
                    }
                }
            }

            if ($component === 'matrix') {
                $props = $node['props'] ?? null;
                if (is_array($props) && is_array($props['expandableDetailSchema'] ?? null)) {
                    self::collectStructureEntries($props['expandableDetailSchema'], $path, $entries, $depth + 1);
                }
            }

            $isDataScopingContainer = in_array($component, ['repeater', 'table_repeater'], true)
                || ($component === 'group' && $groupPrefix !== '');
            $childPrefix = $isDataScopingContainer ? $path : $parentPath;

            foreach (['children', 'pivotSchema'] as $nestedKey) {
                $nested = $node[$nestedKey] ?? null;
                if (is_array($nested)) {
                    self::collectStructureEntries($nested, $childPrefix, $entries, $depth + 1);
                }
            }
        }
    }

    /**
     * @param  array<mixed, mixed>  $node
     */
    private static function readStringProp(array $node, string $key): string
    {
        $top = $node[$key] ?? null;
        if (is_string($top) && trim($top) !== '') {
            return trim($top);
        }

        $props = $node['props'] ?? null;
        if (is_array($props)) {
            $nested = $props[$key] ?? null;
            if (is_string($nested) && trim($nested) !== '') {
                return trim($nested);
            }
        }

        return '';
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

    private static function canonicalize(mixed $value, int $depth = 0): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if ($depth > self::MAX_DEPTH) {
            throw new InvalidArgumentException('Schema nesting depth exceeds maximum of '.self::MAX_DEPTH.'.');
        }

        if (array_is_list($value)) {
            return array_map(static fn (mixed $item): mixed => self::canonicalize($item, $depth + 1), $value);
        }

        ksort($value, SORT_STRING);

        $sorted = [];
        foreach ($value as $key => $item) {
            $sorted[$key] = self::canonicalize($item, $depth + 1);
        }

        return $sorted;
    }
}
