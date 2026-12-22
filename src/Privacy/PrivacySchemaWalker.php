<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy;

use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Contracts\PiiCategoryContract;
use Eidos\Forms\Fields\MatrixField;
use Eidos\Forms\Layouts\AbstractContainer;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Privacy\Masking\MaskStrategy;
use Eidos\Forms\Privacy\Masking\RevealReason;
use Eidos\Forms\Privacy\Retention\RetentionPolicy;
use Eidos\Forms\Support\CapabilityAllowlistCollector;

/**
 * Shared recursive schema traversal propagating container `pii()` / `notPii()`
 * inheritance across Group, Grid, Section, Tabs, Step, BlockBuilder, Repeater,
 * and pivot schemas, returning typed resolved privacy metadata per field.
 */
final class PrivacySchemaWalker
{
    /**
     * Walk form schema nodes and return typed resolved privacy metadata for each field.
     *
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $formDefaults
     * @param  list<PiiCategoryContract>  $inheritedCategories
     * @return list<array{
     *     path: string,
     *     field: FieldContract,
     *     inheritedCategories: list<PiiCategoryContract>,
     *     resolved: array{
     *         categories: list<PiiCategoryContract>,
     *         sensitivity: Sensitivity|null,
     *         encrypted: bool,
     *         redacted: bool,
     *         sensitive: bool,
     *         excludeFromAutosave: bool,
     *         excludeFromDrafts: bool,
     *         excludeFromPartialCapture: bool,
     *         excludeFromTelemetryValues: bool,
     *         excludeFromTelemetryTiming: bool,
     *         destinations: bool,
     *         masked: MaskStrategy|null,
     *         revealable: bool,
     *         revealAbility: string|null,
     *         revealReason: RevealReason,
     *         remaskAfter: int,
     *         retention: RetentionPolicy|null,
     *         offlineAllowed: bool,
     *     },
     * }>
     */
    public static function walk(
        array $nodes,
        PrivacyDefaultsResolver $resolver,
        array $formDefaults = [],
        ?string $prefix = null,
        array $inheritedCategories = [],
    ): array {
        $results = [];
        self::collect($nodes, $resolver, $formDefaults, $prefix, $inheritedCategories, $results);

        return $results;
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $formDefaults
     * @param  list<PiiCategoryContract>  $inheritedCategories
     * @param  list<array{
     *     path: string,
     *     field: FieldContract,
     *     inheritedCategories: list<PiiCategoryContract>,
     *     resolved: array{
     *         categories: list<PiiCategoryContract>,
     *         sensitivity: Sensitivity|null,
     *         encrypted: bool,
     *         redacted: bool,
     *         sensitive: bool,
     *         excludeFromAutosave: bool,
     *         excludeFromDrafts: bool,
     *         excludeFromPartialCapture: bool,
     *         excludeFromTelemetryValues: bool,
     *         excludeFromTelemetryTiming: bool,
     *         destinations: bool,
     *         masked: MaskStrategy|null,
     *         revealable: bool,
     *         revealAbility: string|null,
     *         revealReason: RevealReason,
     *         remaskAfter: int,
     *         retention: RetentionPolicy|null,
     *         offlineAllowed: bool,
     *     },
     * }>  $results
     */
    private static function collect(
        array $nodes,
        PrivacyDefaultsResolver $resolver,
        array $formDefaults,
        ?string $prefix,
        array $inheritedCategories,
        array &$results,
    ): void {
        foreach ($nodes as $node) {
            $nextInherited = $inheritedCategories;
            if ($node instanceof AbstractContainer) {
                if ($node->isNotPii()) {
                    $nextInherited = [];
                } elseif ($node->getPiiCategories() !== []) {
                    $nextInherited = $node->getPiiCategories();
                }
            }

            if ($node instanceof BlockBuilder) {
                $containerPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                foreach ($node->getBlocks() as $block) {
                    self::collect(
                        nodes: $block->getSchema(),
                        resolver: $resolver,
                        formDefaults: $formDefaults,
                        prefix: "{$containerPath}.*.{$node->getDataKey()}",
                        inheritedCategories: $nextInherited,
                        results: $results,
                    );
                }

                continue;
            }

            if ($node instanceof Repeater) {
                $containerPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                self::collect(
                    nodes: [...$node->getChildren(), ...$node->getPivotSchema()],
                    resolver: $resolver,
                    formDefaults: $formDefaults,
                    prefix: "{$containerPath}.*",
                    inheritedCategories: $nextInherited,
                    results: $results,
                );

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? CapabilityAllowlistCollector::joinPath($prefix, $groupPrefix)
                    : $prefix;

                self::collect(
                    nodes: $node->getChildren(),
                    resolver: $resolver,
                    formDefaults: $formDefaults,
                    prefix: $nextPrefix,
                    inheritedCategories: $nextInherited,
                    results: $results,
                );

                continue;
            }

            if (! $node instanceof FieldContract) {
                continue;
            }

            $path = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
            $results[] = [
                'path' => $path,
                'field' => $node,
                'inheritedCategories' => $inheritedCategories,
                'resolved' => $resolver->resolve($node, $formDefaults, $inheritedCategories),
            ];

            if ($node instanceof MatrixField && $node->getExpandableDetailSchema() !== []) {
                $detailInherited = $node->isNotPii()
                    ? []
                    : ($node->getPiiCategories() !== [] ? $node->getPiiCategories() : $inheritedCategories);

                self::collect(
                    nodes: $node->getExpandableDetailSchema(),
                    resolver: $resolver,
                    formDefaults: $formDefaults,
                    prefix: "{$path}.*",
                    inheritedCategories: $detailInherited,
                    results: $results,
                );
            }
        }
    }
}
