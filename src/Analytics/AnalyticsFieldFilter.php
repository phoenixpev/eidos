<?php

declare(strict_types=1);

namespace Eidos\Forms\Analytics;

use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Enums\PiiCategory;
use Eidos\Forms\Fields\AbstractField;
use Eidos\Forms\Fields\PasswordInput;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Observability\SpanAttributeSanitizer;
use Eidos\Forms\Support\CapabilityAllowlistCollector;

/**
 * Privacy filter enforcing automatic analytics exclusions (Health, GovernmentId, Financial PII,
 * PasswordInput, sensitive() fields), explicit `withoutAnalytics()`, and form-level `excludeFields`.
 */
final class AnalyticsFieldFilter
{
    /** @var list<string> */
    private const AUTO_EXCLUDED_PII = [
        PiiCategory::Health->value,
        PiiCategory::GovernmentId->value,
        PiiCategory::Financial->value,
    ];

    /**
     * Collect normalized field paths that must NOT be recorded in analytics telemetry.
     *
     * @param  list<string>  $extraExcluded
     * @return list<string>
     */
    public static function excludedPathsFor(AbstractForm $form, array $extraExcluded = []): array
    {
        /** @var array<string, true> $excluded */
        $excluded = [];

        foreach ($extraExcluded as $path) {
            $normalized = SpanAttributeSanitizer::normalizeFieldPath($path);
            if ($normalized !== '') {
                $excluded[$normalized] = true;
            }
        }

        foreach (self::readFormExcludedFields($form->getConfig()) as $path) {
            $normalized = SpanAttributeSanitizer::normalizeFieldPath($path);
            if ($normalized !== '') {
                $excluded[$normalized] = true;
            }
        }

        self::walkNodes($form->resolvedSchema(), null, $excluded);

        return array_keys($excluded);
    }

    /**
     * @return list<string>
     */
    private static function readFormExcludedFields(object $formConfig): array
    {
        if (! method_exists($formConfig, 'getAnalyticsExcludeFields')) {
            return [];
        }

        $configured = $formConfig->getAnalyticsExcludeFields();
        if (! is_array($configured)) {
            return [];
        }

        $paths = [];
        foreach ($configured as $path) {
            if (is_string($path)) {
                $paths[] = $path;
            }
        }

        return $paths;
    }

    /**
     * Determine whether an individual field is excluded by default or explicit configuration.
     */
    public static function isFieldExcluded(AbstractField $field): bool
    {
        if (method_exists($field, 'getAnalyticsOverride')) {
            $override = $field->getAnalyticsOverride();
            if ($override === true) {
                return false;
            }
            if ($override === false) {
                return true;
            }
        }

        if ($field instanceof PasswordInput || $field->isSensitive()) {
            return true;
        }

        foreach ($field->getPiiCategories() as $category) {
            if (in_array($category->key(), self::AUTO_EXCLUDED_PII, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, true>  $excluded
     */
    private static function walkNodes(array $nodes, ?string $prefix, array &$excluded): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof ContainerContract) {
                if ($node instanceof BlockBuilder) {
                    $containerPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                    foreach ($node->getBlocks() as $block) {
                        self::walkNodes(
                            $block->getSchema(),
                            "{$containerPath}.*.{$node->getDataKey()}",
                            $excluded,
                        );
                    }

                    continue;
                }

                if ($node instanceof Repeater) {
                    $containerPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                    self::walkNodes(
                        [...$node->getChildren(), ...$node->getPivotSchema()],
                        "{$containerPath}.*",
                        $excluded,
                    );

                    continue;
                }

                $groupPrefix = $node->getPrefix();
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? CapabilityAllowlistCollector::joinPath($prefix, $groupPrefix)
                    : $prefix;

                self::walkNodes($node->getChildren(), $nextPrefix, $excluded);

                continue;
            }

            if (! $node instanceof AbstractField) {
                continue;
            }

            if (self::isFieldExcluded($node)) {
                $path = SpanAttributeSanitizer::normalizeFieldPath(
                    CapabilityAllowlistCollector::joinPath($prefix, $node->getName()),
                );
                if ($path !== '') {
                    $excluded[$path] = true;
                }

                $explicit = SpanAttributeSanitizer::normalizeFieldPath($node->getPath());
                if ($explicit !== '') {
                    $excluded[$explicit] = true;
                }
            }
        }
    }
}
