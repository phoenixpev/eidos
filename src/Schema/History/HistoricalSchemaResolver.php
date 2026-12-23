<?php

declare(strict_types=1);

namespace Eidos\Forms\Schema\History;

use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Contracts\SchemaArchiveContract;
use Eidos\Forms\Events\Submissions\HistoricalSchemaMissing;
use Eidos\Forms\Events\Submissions\SubmissionDecryptionFailed;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Models\FormSubmission;
use Eidos\Forms\Support\CapabilityAllowlistCollector;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Support\Facades\Log;
use Throwable;

final class HistoricalSchemaResolver
{
    public const FALLBACK_COMPONENT = 'value-display';

    public function __construct(
        private readonly ?SchemaArchiveContract $archive = null,
        private readonly ?Container $container = null,
    ) {}

    /**
     * Resolve a View-mode historical schema representation for `$submission` scoped to `$viewer`.
     *
     * @return array{
     *     nodes: list<array<string, mixed>>,
     *     values: array<string, mixed>,
     *     meta: array{
     *         schemaHash: string,
     *         isHistoricalSchema: bool,
     *         formVersion: int,
     *         currentFormVersion: int|null,
     *         removedFields: list<string>,
     *         fallbackReason: 'missing_archive'|'unsupported_format'|null,
     *     },
     *     conditionAsts: array<string, array<string, mixed>>,
     *     formulaAsts: array<string, array<string, mixed>>,
     *     decryptionFailed: bool,
     *     formDefinitionMissing: bool,
     * }
     */
    public function forSubmission(
        FormSubmission $submission,
        ?Authenticatable $viewer = null,
        ?AbstractForm $currentForm = null,
    ): array {
        $formMissing = false;
        $resolvedForm = $currentForm;

        if ($resolvedForm === null && $submission->form_class !== null && $submission->form_class !== '') {
            if (class_exists($submission->form_class) && is_subclass_of($submission->form_class, AbstractForm::class)) {
                try {
                    $resolvedForm = $submission->form();
                } catch (Throwable) {
                    $formMissing = true;
                }
            } else {
                $formMissing = true;
            }
        }

        $currentFormVersion = $resolvedForm?->version();
        $decryptionFailed = false;
        $values = [];
        $displaySnapshot = [];

        try {
            $rawPayload = $submission->getAttribute('payload');
            if (is_array($rawPayload)) {
                /** @var array<string, mixed> $rawPayload */
                $values = $rawPayload;
            }
        } catch (DecryptException $exception) {
            $decryptionFailed = true;
            $this->logDecryptionFailure($submission, $exception);
        }

        try {
            $rawSnapshot = $submission->getAttribute('display_snapshot');
            if (is_array($rawSnapshot)) {
                $displaySnapshot = $rawSnapshot;
            }
        } catch (DecryptException $exception) {
            $decryptionFailed = true;
            $this->logDecryptionFailure($submission, $exception);
        }

        $archive = $this->resolveArchive();
        $archived = $archive->find($submission->schema_hash);

        if ($archived === null) {
            $this->handleMissingArchive($submission, 'missing_archive');

            return [
                'nodes' => [],
                'values' => $resolvedForm !== null && ! $decryptionFailed ? $submission->values($viewer) : [],
                'meta' => [
                    'schemaHash' => $submission->schema_hash,
                    'isHistoricalSchema' => false,
                    'formVersion' => $submission->form_version,
                    'currentFormVersion' => $currentFormVersion,
                    'removedFields' => [],
                    'fallbackReason' => 'missing_archive',
                ],
                'conditionAsts' => [],
                'formulaAsts' => [],
                'decryptionFailed' => $decryptionFailed,
                'formDefinitionMissing' => $formMissing,
            ];
        }

        if ($archived->formatVersion > SchemaArchive::FORMAT_VERSION) {
            $this->handleMissingArchive($submission, 'unsupported_format');

            return [
                'nodes' => [],
                'values' => $resolvedForm !== null && ! $decryptionFailed ? $submission->values($viewer) : [],
                'meta' => [
                    'schemaHash' => $submission->schema_hash,
                    'isHistoricalSchema' => false,
                    'formVersion' => $archived->formVersion,
                    'currentFormVersion' => $currentFormVersion,
                    'removedFields' => [],
                    'fallbackReason' => 'unsupported_format',
                ],
                'conditionAsts' => [],
                'formulaAsts' => [],
                'decryptionFailed' => $decryptionFailed,
                'formDefinitionMissing' => $formMissing,
            ];
        }

        $indexedCurrent = $resolvedForm !== null
            ? $this->indexCurrentNodes($resolvedForm->resolvedSchema(), null)
            : ['fields' => [], 'containers' => []];
        $currentNodesByPath = $indexedCurrent['fields'];
        $currentContainersByPath = $indexedCurrent['containers'];
        $authContext = [
            'user' => $viewer,
            'record' => null,
            'form' => $resolvedForm,
            'request' => null,
        ];

        $removedPolicy = $this->readRemovedFieldPolicy();
        $canViewRestricted = $this->canViewRestrictedHistory($submission, $viewer);
        /** @var list<string> $removedFields */
        $removedFields = [];
        /** @var array<string, mixed> $prunedValues */
        $prunedValues = [];

        $archivedNodes = isset($archived->compiledSchema['nodes']) && is_array($archived->compiledSchema['nodes'])
            ? $archived->compiledSchema['nodes']
            : [];
        $conditionAsts = isset($archived->compiledSchema['conditionAsts']) && is_array($archived->compiledSchema['conditionAsts'])
            ? $this->extractNestedArrayMap($archived->compiledSchema['conditionAsts'])
            : [];
        $formulaAsts = isset($archived->compiledSchema['formulaAsts']) && is_array($archived->compiledSchema['formulaAsts'])
            ? $this->extractNestedArrayMap($archived->compiledSchema['formulaAsts'])
            : [];

        $resolvedNodes = $this->resolveNodes(
            nodes: array_values($archivedNodes),
            currentNodesByPath: $currentNodesByPath,
            currentContainersByPath: $currentContainersByPath,
            authContext: $authContext,
            viewer: $viewer,
            removedPolicy: $removedPolicy,
            canViewRestricted: $canViewRestricted,
            displaySnapshot: $displaySnapshot,
            removedFields: $removedFields,
            rawValues: $values,
            prunedValues: $prunedValues,
            hasCurrentForm: $resolvedForm !== null,
            scopePrefix: null,
        );

        return [
            'nodes' => $resolvedNodes,
            'values' => $decryptionFailed ? [] : $prunedValues,
            'meta' => [
                'schemaHash' => $submission->schema_hash,
                'isHistoricalSchema' => true,
                'formVersion' => $archived->formVersion,
                'currentFormVersion' => $currentFormVersion,
                'removedFields' => $removedFields,
                'fallbackReason' => null,
            ],
            'conditionAsts' => $conditionAsts,
            'formulaAsts' => $formulaAsts,
            'decryptionFailed' => $decryptionFailed,
            'formDefinitionMissing' => $formMissing,
        ];
    }

    /**
     * Resolve historical nodes and populate `$prunedValues` strictly via allowlist copy
     * of authorized visible paths (including nested Groups, Repeaters, and BlockBuilders).
     *
     * @param  list<mixed>  $nodes
     * @param  array<string, NodeContract>  $currentNodesByPath
     * @param  array<string, NodeContract>  $currentContainersByPath
     * @param  array<string, mixed>  $authContext
     * @param  array<array-key, mixed>  $displaySnapshot
     * @param  list<string>  $removedFields
     * @param  array<int|string, mixed>  $rawValues
     * @param  array<string, mixed>  $prunedValues
     * @return list<array<string, mixed>>
     */
    private function resolveNodes(
        array $nodes,
        array $currentNodesByPath,
        array $currentContainersByPath,
        array $authContext,
        ?Authenticatable $viewer,
        string $removedPolicy,
        bool $canViewRestricted,
        array $displaySnapshot,
        array &$removedFields,
        array $rawValues,
        array &$prunedValues,
        bool $hasCurrentForm,
        ?string $scopePrefix,
    ): array {
        $resolved = [];

        foreach ($nodes as $rawNode) {
            if (! is_array($rawNode)) {
                continue;
            }

            /** @var array<string, mixed> $node */
            $node = $rawNode;
            $path = isset($node['path']) && is_string($node['path']) ? $node['path'] : '';
            $nodeType = isset($node['nodeType']) && is_string($node['nodeType']) ? $node['nodeType'] : 'field';
            $component = isset($node['component']) && is_string($node['component']) ? $node['component'] : '';
            $isSurviving = $hasCurrentForm && $path !== '' && array_key_exists($path, $currentNodesByPath);

            if ($nodeType === 'container') {
                $isSurvivingContainer = $hasCurrentForm && $path !== '' && array_key_exists($path, $currentContainersByPath);
                $currentContainer = $isSurvivingContainer ? $currentContainersByPath[$path] : null;
                $isBlockBuilder = $currentContainer instanceof BlockBuilder
                    || $component === 'block_builder'
                    || (isset($node['blocks']) && is_array($node['blocks']));
                $isRepeater = ! $isBlockBuilder && (
                    $currentContainer instanceof Repeater
                    || in_array($component, ['repeater', 'table_repeater'], true)
                );

                if ($isSurvivingContainer) {
                    if (! CapabilityAllowlistCollector::nodeCanBeSeen($currentContainer, $authContext)) {
                        continue;
                    }
                } else {
                    if (! $this->isArchivedMarkerVisible($node['canSee'] ?? false, $viewer, $canViewRestricted)) {
                        continue;
                    }

                    // Only short-circuit immediately on hide for data-owning repeating containers;
                    // layout/structural containers recurse first so surviving children are preserved (BE-1).
                    if ($removedPolicy === 'hide' && ($isBlockBuilder || $isRepeater) && $path !== '') {
                        continue;
                    }
                }

                if ($isBlockBuilder) {
                    $relativeKey = $this->relativePath($path, $scopePrefix);
                    $typeKey = $currentContainer instanceof BlockBuilder ? $currentContainer->getTypeKey() : 'type';
                    $dataKey = $currentContainer instanceof BlockBuilder ? $currentContainer->getDataKey() : 'data';
                    $rawRows = $relativeKey !== '' && isset($rawValues[$relativeKey]) && is_array($rawValues[$relativeKey])
                        ? $rawValues[$relativeKey]
                        : [];

                    $rawBlocks = isset($node['blocks']) && is_array($node['blocks']) ? array_values($node['blocks']) : [];
                    $resolvedBlocks = [];
                    /** @var array<string, array{children: list<mixed>, dataKey: string, prefix: string}> $authorizedBlocks */
                    $authorizedBlocks = [];

                    foreach ($rawBlocks as $rawBlock) {
                        if (! is_array($rawBlock)) {
                            continue;
                        }
                        /** @var array<string, mixed> $block */
                        $block = $rawBlock;
                        $blockType = isset($block['type']) && is_string($block['type']) ? $block['type'] : '';
                        if ($blockType === '') {
                            continue;
                        }

                        $blockVisible = false;
                        if ($currentContainer instanceof BlockBuilder && $currentContainer->getBlock($blockType) !== null) {
                            $blockVisible = $currentContainer->getBlock($blockType)->canBeSeen($authContext);
                        } else {
                            $blockVisible = $this->isArchivedMarkerVisible($block['canSee'] ?? false, $viewer, $canViewRestricted);
                        }

                        if (! $blockVisible) {
                            continue;
                        }

                        $blockChildren = isset($block['children']) && is_array($block['children']) ? array_values($block['children']) : [];
                        $blockPrefix = $path !== '' ? "{$path}.{$blockType}.{$dataKey}" : "{$blockType}.{$dataKey}";
                        $dummyPruned = [];
                        $block['children'] = $this->resolveNodes(
                            nodes: $blockChildren,
                            currentNodesByPath: $currentNodesByPath,
                            currentContainersByPath: $currentContainersByPath,
                            authContext: $authContext,
                            viewer: $viewer,
                            removedPolicy: $removedPolicy,
                            canViewRestricted: $canViewRestricted,
                            displaySnapshot: $displaySnapshot,
                            removedFields: $removedFields,
                            rawValues: [],
                            prunedValues: $dummyPruned,
                            hasCurrentForm: $hasCurrentForm,
                            scopePrefix: $blockPrefix,
                        );

                        $authorizedBlocks[$blockType] = [
                            'children' => $block['children'],
                            'dataKey' => $dataKey,
                            'prefix' => $blockPrefix,
                        ];
                        $resolvedBlocks[] = $block;
                    }

                    $node['blocks'] = $resolvedBlocks;

                    if ($relativeKey !== '' && $rawRows !== []) {
                        $prunedRows = [];
                        foreach ($rawRows as $rawRow) {
                            if (! is_array($rawRow)) {
                                continue;
                            }
                            $rowType = isset($rawRow[$typeKey]) && is_string($rawRow[$typeKey]) ? $rawRow[$typeKey] : '';
                            if (! isset($authorizedBlocks[$rowType])) {
                                continue;
                            }
                            $blockMeta = $authorizedBlocks[$rowType];
                            $rowData = isset($rawRow[$blockMeta['dataKey']]) && is_array($rawRow[$blockMeta['dataKey']])
                                ? $rawRow[$blockMeta['dataKey']]
                                : [];
                            $prunedRowData = [];
                            $this->copyAuthorizedValuesForResolvedNodes(
                                resolvedNodes: $blockMeta['children'],
                                currentContainersByPath: $currentContainersByPath,
                                rawScope: $rowData,
                                prunedScope: $prunedRowData,
                                scopePrefix: $blockMeta['prefix'],
                            );
                            $prunedRows[] = [
                                $typeKey => $rowType,
                                $blockMeta['dataKey'] => $prunedRowData,
                            ];
                        }
                        if ($prunedRows !== []) {
                            $prunedValues[$relativeKey] = $prunedRows;
                        }
                    }

                    $resolved[] = $node;

                    continue;
                }

                if ($isRepeater) {
                    $children = isset($node['children']) && is_array($node['children']) ? array_values($node['children']) : [];
                    $dummyPruned = [];
                    $resolvedChildren = $this->resolveNodes(
                        nodes: $children,
                        currentNodesByPath: $currentNodesByPath,
                        currentContainersByPath: $currentContainersByPath,
                        authContext: $authContext,
                        viewer: $viewer,
                        removedPolicy: $removedPolicy,
                        canViewRestricted: $canViewRestricted,
                        displaySnapshot: $displaySnapshot,
                        removedFields: $removedFields,
                        rawValues: [],
                        prunedValues: $dummyPruned,
                        hasCurrentForm: $hasCurrentForm,
                        scopePrefix: $path !== '' ? $path : $scopePrefix,
                    );
                    $node['children'] = $resolvedChildren;

                    $relativeKey = $this->relativePath($path, $scopePrefix);
                    $rawRows = $relativeKey !== '' && isset($rawValues[$relativeKey]) && is_array($rawValues[$relativeKey])
                        ? $rawValues[$relativeKey]
                        : [];

                    if ($relativeKey !== '' && $rawRows !== []) {
                        $prunedRows = [];
                        foreach ($rawRows as $rawRow) {
                            if (! is_array($rawRow)) {
                                continue;
                            }
                            $prunedRow = [];
                            $this->copyAuthorizedValuesForResolvedNodes(
                                resolvedNodes: $resolvedChildren,
                                currentContainersByPath: $currentContainersByPath,
                                rawScope: $rawRow,
                                prunedScope: $prunedRow,
                                scopePrefix: $path !== '' ? $path : $scopePrefix,
                            );
                            $prunedRows[] = $prunedRow;
                        }
                        $prunedValues[$relativeKey] = $prunedRows;
                    }

                    $resolved[] = $node;

                    continue;
                }

                $children = isset($node['children']) && is_array($node['children']) ? $node['children'] : [];
                $containerPrefix = $this->resolveRegularContainerPrefix($node, $currentContainer, $scopePrefix);
                $childRawScope = $rawValues;
                $childPrunedScope = [];
                $isScopedGroup = $containerPrefix !== $scopePrefix && $containerPrefix !== null;

                if ($isScopedGroup) {
                    $groupKey = $this->relativePath($containerPrefix, $scopePrefix);
                    $childRawScope = $groupKey !== '' && isset($rawValues[$groupKey]) && is_array($rawValues[$groupKey])
                        ? $rawValues[$groupKey]
                        : [];
                    $node['children'] = $this->resolveNodes(
                        nodes: array_values($children),
                        currentNodesByPath: $currentNodesByPath,
                        currentContainersByPath: $currentContainersByPath,
                        authContext: $authContext,
                        viewer: $viewer,
                        removedPolicy: $removedPolicy,
                        canViewRestricted: $canViewRestricted,
                        displaySnapshot: $displaySnapshot,
                        removedFields: $removedFields,
                        rawValues: $childRawScope,
                        prunedValues: $childPrunedScope,
                        hasCurrentForm: $hasCurrentForm,
                        scopePrefix: $containerPrefix,
                    );
                    if ($groupKey !== '' && $childPrunedScope !== []) {
                        $existing = isset($prunedValues[$groupKey]) && is_array($prunedValues[$groupKey]) ? $prunedValues[$groupKey] : [];
                        $prunedValues[$groupKey] = array_replace_recursive($existing, $childPrunedScope);
                    }
                } else {
                    $node['children'] = $this->resolveNodes(
                        nodes: array_values($children),
                        currentNodesByPath: $currentNodesByPath,
                        currentContainersByPath: $currentContainersByPath,
                        authContext: $authContext,
                        viewer: $viewer,
                        removedPolicy: $removedPolicy,
                        canViewRestricted: $canViewRestricted,
                        displaySnapshot: $displaySnapshot,
                        removedFields: $removedFields,
                        rawValues: $rawValues,
                        prunedValues: $prunedValues,
                        hasCurrentForm: $hasCurrentForm,
                        scopePrefix: $scopePrefix,
                    );
                }

                if (! $isSurvivingContainer && $removedPolicy === 'hide' && $node['children'] === []) {
                    continue;
                }

                $resolved[] = $node;

                continue;
            }

            if ($nodeType === 'field') {
                if ($isSurviving) {
                    $currentNode = $currentNodesByPath[$path];
                    if (! CapabilityAllowlistCollector::nodeCanBeSeen($currentNode, $authContext)) {
                        continue;
                    }
                } else {
                    if ($removedPolicy === 'hide') {
                        continue;
                    }

                    $marker = $node['canSee'] ?? false;
                    if (! $this->isArchivedMarkerVisible($marker, $viewer, $canViewRestricted)) {
                        continue;
                    }

                    if ($hasCurrentForm && $path !== '') {
                        $node['removed'] = true;
                        $node['state'] = 'removed';
                        if (! in_array($path, $removedFields, true)) {
                            $removedFields[] = $path;
                        }
                    }
                }

                // Allowlist copy of authorized visible field value.
                $relativeKey = $this->relativePath($path, $scopePrefix);
                if ($relativeKey !== '' && array_key_exists($relativeKey, $rawValues)) {
                    $prunedValues[$relativeKey] = $rawValues[$relativeKey];
                }

                $node = $this->translatePresentation($node);

                if ($path !== '' && isset($displaySnapshot[$path]) && is_array($displaySnapshot[$path])) {
                    $node['displayLabels'] = $displaySnapshot[$path];
                }

                if ($component !== '' && ! $this->isRegisteredComponent($component)) {
                    $node['fallbackComponent'] = self::FALLBACK_COMPONENT;
                }
            }

            $resolved[] = $node;
        }

        return $resolved;
    }

    /**
     * Allowlist-copy values for an already-authorized resolved subtree (used for Repeater and BlockBuilder rows).
     *
     * @param  list<array<string, mixed>>  $resolvedNodes
     * @param  array<string, NodeContract>  $currentContainersByPath
     * @param  array<int|string, mixed>  $rawScope
     * @param  array<int|string, mixed>  $prunedScope
     */
    private function copyAuthorizedValuesForResolvedNodes(
        array $resolvedNodes,
        array $currentContainersByPath,
        array $rawScope,
        array &$prunedScope,
        ?string $scopePrefix,
    ): void {
        foreach ($resolvedNodes as $node) {
            $path = isset($node['path']) && is_string($node['path']) ? $node['path'] : '';
            $nodeType = isset($node['nodeType']) && is_string($node['nodeType']) ? $node['nodeType'] : 'field';
            $component = isset($node['component']) && is_string($node['component']) ? $node['component'] : '';
            $currentNode = $path !== '' ? ($currentContainersByPath[$path] ?? null) : null;

            if ($nodeType === 'container') {
                $isBlockBuilder = $currentNode instanceof BlockBuilder
                    || $component === 'block_builder'
                    || (isset($node['blocks']) && is_array($node['blocks']));
                $isRepeater = ! $isBlockBuilder && (
                    $currentNode instanceof Repeater
                    || in_array($component, ['repeater', 'table_repeater'], true)
                );

                if ($isBlockBuilder) {
                    $relativeKey = $this->relativePath($path, $scopePrefix);
                    if ($relativeKey === '' || ! isset($rawScope[$relativeKey]) || ! is_array($rawScope[$relativeKey])) {
                        continue;
                    }

                    $typeKey = $currentNode instanceof BlockBuilder ? $currentNode->getTypeKey() : 'type';
                    $dataKey = $currentNode instanceof BlockBuilder ? $currentNode->getDataKey() : 'data';
                    $blocksByType = [];
                    foreach (($node['blocks'] ?? []) as $block) {
                        if (is_array($block) && isset($block['type']) && is_string($block['type'])) {
                            $blocksByType[$block['type']] = isset($block['children']) && is_array($block['children'])
                                ? array_values($block['children'])
                                : [];
                        }
                    }

                    $rows = [];
                    foreach ($rawScope[$relativeKey] as $rawRow) {
                        if (! is_array($rawRow)) {
                            continue;
                        }
                        $rowType = isset($rawRow[$typeKey]) && is_string($rawRow[$typeKey]) ? $rawRow[$typeKey] : '';
                        if (! isset($blocksByType[$rowType])) {
                            continue;
                        }
                        $rowData = isset($rawRow[$dataKey]) && is_array($rawRow[$dataKey]) ? $rawRow[$dataKey] : [];
                        $prunedRowData = [];
                        $blockPrefix = $path !== '' ? "{$path}.{$rowType}.{$dataKey}" : "{$rowType}.{$dataKey}";
                        $this->copyAuthorizedValuesForResolvedNodes(
                            resolvedNodes: $blocksByType[$rowType],
                            currentContainersByPath: $currentContainersByPath,
                            rawScope: $rowData,
                            prunedScope: $prunedRowData,
                            scopePrefix: $blockPrefix,
                        );
                        $rows[] = [$typeKey => $rowType, $dataKey => $prunedRowData];
                    }
                    if ($rows !== []) {
                        $prunedScope[$relativeKey] = $rows;
                    }

                    continue;
                }

                if ($isRepeater) {
                    $relativeKey = $this->relativePath($path, $scopePrefix);
                    if ($relativeKey === '' || ! isset($rawScope[$relativeKey]) || ! is_array($rawScope[$relativeKey])) {
                        continue;
                    }

                    $children = isset($node['children']) && is_array($node['children']) ? array_values($node['children']) : [];
                    $rows = [];
                    foreach ($rawScope[$relativeKey] as $rawRow) {
                        if (! is_array($rawRow)) {
                            continue;
                        }
                        $prunedRow = [];
                        $this->copyAuthorizedValuesForResolvedNodes(
                            resolvedNodes: $children,
                            currentContainersByPath: $currentContainersByPath,
                            rawScope: $rawRow,
                            prunedScope: $prunedRow,
                            scopePrefix: $path !== '' ? $path : $scopePrefix,
                        );
                        $rows[] = $prunedRow;
                    }
                    $prunedScope[$relativeKey] = $rows;

                    continue;
                }

                $children = isset($node['children']) && is_array($node['children']) ? array_values($node['children']) : [];
                $containerPrefix = $this->resolveRegularContainerPrefix($node, $currentNode, $scopePrefix);
                if ($containerPrefix !== $scopePrefix && $containerPrefix !== null) {
                    $groupKey = $this->relativePath($containerPrefix, $scopePrefix);
                    if ($groupKey === '' || ! isset($rawScope[$groupKey]) || ! is_array($rawScope[$groupKey])) {
                        continue;
                    }
                    $groupPruned = [];
                    $this->copyAuthorizedValuesForResolvedNodes(
                        resolvedNodes: $children,
                        currentContainersByPath: $currentContainersByPath,
                        rawScope: $rawScope[$groupKey],
                        prunedScope: $groupPruned,
                        scopePrefix: $containerPrefix,
                    );
                    if ($groupPruned !== []) {
                        $existing = isset($prunedScope[$groupKey]) && is_array($prunedScope[$groupKey]) ? $prunedScope[$groupKey] : [];
                        $prunedScope[$groupKey] = array_replace_recursive($existing, $groupPruned);
                    }
                } else {
                    $this->copyAuthorizedValuesForResolvedNodes(
                        resolvedNodes: $children,
                        currentContainersByPath: $currentContainersByPath,
                        rawScope: $rawScope,
                        prunedScope: $prunedScope,
                        scopePrefix: $scopePrefix,
                    );
                }

                continue;
            }

            if ($nodeType === 'field') {
                $relativeKey = $this->relativePath($path, $scopePrefix);
                if ($relativeKey !== '' && array_key_exists($relativeKey, $rawScope)) {
                    $prunedScope[$relativeKey] = $rawScope[$relativeKey];
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function resolveRegularContainerPrefix(array $node, ?NodeContract $currentContainer, ?string $scopePrefix): ?string
    {
        if ($currentContainer instanceof Group) {
            $groupPrefix = $currentContainer->getPrefix();

            return $groupPrefix !== null && $groupPrefix !== ''
                ? CapabilityAllowlistCollector::joinPath($scopePrefix, $groupPrefix)
                : $scopePrefix;
        }

        $component = isset($node['component']) && is_string($node['component']) ? $node['component'] : '';
        $path = isset($node['path']) && is_string($node['path']) ? $node['path'] : '';
        if ($component === 'group' && $path !== '' && isset($node['children']) && is_array($node['children'])) {
            $prefixWithDot = $path.'.';
            foreach ($node['children'] as $child) {
                if (is_array($child) && isset($child['path']) && is_string($child['path']) && str_starts_with($child['path'], $prefixWithDot)) {
                    return $path;
                }
            }
        }

        return $scopePrefix;
    }

    private function relativePath(string $fullPath, ?string $scopePrefix): string
    {
        if ($fullPath === '') {
            return '';
        }

        if ($scopePrefix === null || $scopePrefix === '') {
            return $fullPath;
        }

        $prefix = $scopePrefix.'.';

        return str_starts_with($fullPath, $prefix)
            ? substr($fullPath, strlen($prefix))
            : $fullPath;
    }

    private function isArchivedMarkerVisible(mixed $marker, ?Authenticatable $viewer, bool $canViewRestricted): bool
    {
        if ($marker === true) {
            return true;
        }

        if ($marker === false || ! is_array($marker)) {
            return false;
        }

        if (isset($marker['ability']) && is_string($marker['ability']) && $marker['ability'] !== '') {
            $gate = $this->resolveGate();

            return $gate !== null && $viewer !== null && $gate->forUser($viewer)->allows($marker['ability']);
        }

        if (($marker['closure'] ?? false) === true) {
            return $canViewRestricted;
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $node
     * @return array<string, mixed>
     */
    private function translatePresentation(array $node): array
    {
        $translator = $this->resolveTranslator();
        if ($translator === null) {
            return $node;
        }

        foreach (['label', 'placeholder', 'hint', 'tooltip'] as $key) {
            $langKey = $node["{$key}Key"] ?? null;
            if (! is_string($langKey) || $langKey === '') {
                continue;
            }

            if ($translator->has($langKey)) {
                $translated = $translator->get($langKey);
                if (is_string($translated) && $translated !== '' && $translated !== $langKey) {
                    $node[$key] = $translated;
                }
            }
        }

        return $node;
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @return array{fields: array<string, NodeContract>, containers: array<string, NodeContract>}
     */
    private function indexCurrentNodes(array $nodes, ?string $prefix): array
    {
        $fields = [];
        $containers = [];

        foreach ($nodes as $node) {
            if ($node instanceof BlockBuilder) {
                $containerPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                if ($containerPath !== '') {
                    $containers[$containerPath] = $node;
                }
                foreach ($node->getBlocks() as $block) {
                    $blockPrefix = "{$containerPath}.{$block->getType()}.{$node->getDataKey()}";
                    $nested = $this->indexCurrentNodes($block->getSchema(), $blockPrefix);
                    $fields = [...$fields, ...$nested['fields']];
                    $containers = [...$containers, ...$nested['containers']];
                }

                continue;
            }

            if ($node instanceof Repeater) {
                $containerPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                if ($containerPath !== '') {
                    $containers[$containerPath] = $node;
                }
                $nested = $this->indexCurrentNodes([...$node->getChildren(), ...$node->getPivotSchema()], $containerPath);
                $fields = [...$fields, ...$nested['fields']];
                $containers = [...$containers, ...$nested['containers']];

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? CapabilityAllowlistCollector::joinPath($prefix, $groupPrefix)
                    : $prefix;
                $containerPath = $groupPrefix !== null && $groupPrefix !== ''
                    ? $nextPrefix
                    : CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                if ($containerPath !== '') {
                    $containers[$containerPath] = $node;
                }
                $nested = $this->indexCurrentNodes($node->getChildren(), $nextPrefix);
                $fields = [...$fields, ...$nested['fields']];
                $containers = [...$containers, ...$nested['containers']];

                continue;
            }

            if ($node instanceof FieldContract) {
                $path = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                if ($path !== '') {
                    $fields[$path] = $node;
                }
            }
        }

        return ['fields' => $fields, 'containers' => $containers];
    }

    private function canViewRestrictedHistory(FormSubmission $submission, ?Authenticatable $viewer): bool
    {
        if ($viewer === null) {
            return false;
        }

        $gate = $this->resolveGate();
        if ($gate === null) {
            return false;
        }

        return $gate->forUser($viewer)->allows('viewRestrictedHistory', $submission);
    }

    private function isRegisteredComponent(string $component): bool
    {
        $container = $this->resolveContainer();
        $key = FormBuilderRegistry::class;
        if (! $container->bound($key)) {
            return true;
        }

        $registry = $container->make($key);
        $fields = $registry->getFields();

        return array_key_exists($component, $fields);
    }

    /**
     * @param  'missing_archive'|'unsupported_format'  $reason
     */
    private function handleMissingArchive(FormSubmission $submission, string $reason): void
    {
        $container = $this->resolveContainer();

        if ($container->bound(Dispatcher::class)) {
            $container->make(Dispatcher::class)->dispatch(new HistoricalSchemaMissing(
                submissionId: $submission->id,
                formKey: $submission->form_key,
                schemaHash: $submission->schema_hash,
                reason: $reason,
            ));
        }

        try {
            if ($container->bound('log')) {
                Log::warning('Historical schema unavailable; falling back to current form schema.', [
                    'submission_id' => $submission->id,
                    'form_key' => $submission->form_key,
                    'schema_hash' => $submission->schema_hash,
                    'reason' => $reason,
                ]);
            }
        } catch (Throwable) {
            // Logging failures must not break View-mode fallback.
        }
    }

    private function logDecryptionFailure(FormSubmission $submission, DecryptException $exception): void
    {
        $container = $this->resolveContainer();

        if ($container->bound(Dispatcher::class)) {
            $container->make(Dispatcher::class)->dispatch(new SubmissionDecryptionFailed(
                submissionId: $submission->id,
                formKey: $submission->form_key,
                tenantId: $submission->tenant_id,
                exceptionClass: $exception::class,
            ));
        }

        try {
            if ($container->bound('log')) {
                Log::warning('Submission payload decryption failed during historical rendering.', [
                    'submission_id' => $submission->id,
                    'form_key' => $submission->form_key,
                    'exception' => $exception::class,
                ]);
            }
        } catch (Throwable) {
            // Logging failures must not break rendering fallback.
        }
    }

    /**
     * @param  array<array-key, mixed>  $raw
     * @return array<string, array<string, mixed>>
     */
    private function extractNestedArrayMap(array $raw): array
    {
        $map = [];
        foreach ($raw as $key => $value) {
            if (is_string($key) && is_array($value)) {
                /** @var array<string, mixed> $value */
                $map[$key] = $value;
            }
        }

        return $map;
    }

    private function readRemovedFieldPolicy(): string
    {
        $container = $this->resolveContainer();
        if (! $container->bound('config')) {
            return 'show';
        }

        $raw = $container->make('config')->get('form-builder.schema_history.removed_field_policy', 'show');

        return $raw === 'hide' ? 'hide' : 'show';
    }

    private function resolveArchive(): SchemaArchiveContract
    {
        if ($this->archive !== null) {
            return $this->archive;
        }

        $container = $this->resolveContainer();

        return $container->bound(SchemaArchiveContract::class)
            ? $container->make(SchemaArchiveContract::class)
            : new SchemaArchive($container);
    }

    private function resolveGate(): ?GateContract
    {
        $container = $this->resolveContainer();

        return $container->bound(GateContract::class) ? $container->make(GateContract::class) : null;
    }

    private function resolveTranslator(): ?Translator
    {
        $container = $this->resolveContainer();

        return $container->bound('translator') ? $container->make('translator') : null;
    }

    private function resolveContainer(): Container
    {
        return $this->container ?? IlluminateContainer::getInstance();
    }
}
