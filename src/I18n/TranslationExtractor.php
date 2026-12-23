<?php

declare(strict_types=1);

namespace Eidos\Forms\I18n;

use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Fields\AbstractDisplayElement;
use Eidos\Forms\Fields\AbstractField;
use Eidos\Forms\Fields\AbstractOptionField;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Support\CapabilityAllowlistCollector;

/**
 * Extracts all translatable strings from a form schema using canonical `forms.{formKey}.*` keys.
 */
final class TranslationExtractor
{
    /**
     * @return array<string, array{source: string, sourceHash: string, note: string, isConsent: bool}>
     */
    public function extract(AbstractForm $form): array
    {
        $prefix = "forms.{$form->id()}.";
        /** @var array<string, array{source: string, sourceHash: string, note: string, isConsent: bool}> $entries */
        $entries = [];

        $this->walkNodes($form->schema(), $prefix, null, $entries);

        foreach ($form->actions()->getActions() as $action) {
            $actionBase = "{$prefix}actions.{$action->getName()}";
            $this->addEntry($entries, "{$actionBase}.label", $action->getLabel(), 'action label');
            $this->addEntry($entries, "{$actionBase}.loadingLabel", $action->getLoadingLabel(), 'action loading label');

            $confirm = $action->getConfirm();
            if ($confirm !== null) {
                $confirmData = $confirm->toArray();
                foreach (['title', 'description', 'confirmLabel'] as $attr) {
                    if (isset($confirmData[$attr]) && is_string($confirmData[$attr])) {
                        $this->addEntry($entries, "{$actionBase}.confirm.{$attr}", $confirmData[$attr], "action confirm {$attr}");
                    }
                }
            }
        }

        return $entries;
    }

    /**
     * Strip the `forms.{formKey}.` prefix when storing relative keys in the database store.
     */
    public static function relativeKey(string $fullKey, string $formKey): string
    {
        $prefix = "forms.{$formKey}.";

        return str_starts_with($fullKey, $prefix) ? substr($fullKey, strlen($prefix)) : $fullKey;
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, array{source: string, sourceHash: string, note: string, isConsent: bool}>  $entries
     */
    private function walkNodes(array $nodes, string $keyPrefix, ?string $pathPrefix, array &$entries): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof BlockBuilder) {
                $containerPath = CapabilityAllowlistCollector::joinPath($pathPrefix, $node->getName());
                $containerKey = "{$keyPrefix}containers.{$node->getName()}";
                $this->addEntry($entries, "{$containerKey}.heading", $node->getLabel() ?? '', 'block_builder heading');
                $this->addEntry($entries, "{$containerKey}.description", $node->getDescription() ?? '', 'block_builder description');

                foreach ($node->getBlocks() as $block) {
                    $this->walkNodes(
                        $block->getSchema(),
                        $keyPrefix,
                        "{$containerPath}.{$block->getType()}.{$node->getDataKey()}.*",
                        $entries,
                    );
                }

                continue;
            }

            if ($node instanceof Repeater) {
                $containerPath = CapabilityAllowlistCollector::joinPath($pathPrefix, $node->getName());
                $containerKey = "{$keyPrefix}containers.{$node->getName()}";
                $this->addEntry($entries, "{$containerKey}.heading", $node->getLabel() ?? '', 'repeater heading');
                $this->addEntry($entries, "{$containerKey}.description", $node->getDescription() ?? '', 'repeater description');

                // Normalize repeater child paths to `items.*.name`.
                $this->walkNodes($node->getChildren(), $keyPrefix, "{$containerPath}.*", $entries);

                continue;
            }

            if ($node instanceof ContainerContract) {
                $containerName = $node->getName();
                if ($containerName !== '') {
                    $containerKey = "{$keyPrefix}containers.{$containerName}";
                    $label = method_exists($node, 'getLabel') && is_string($node->getLabel()) ? $node->getLabel() : '';
                    $description = method_exists($node, 'getDescription') && is_string($node->getDescription()) ? $node->getDescription() : '';
                    $this->addEntry($entries, "{$containerKey}.heading", $label, 'container heading');
                    $this->addEntry($entries, "{$containerKey}.description", $description, 'container description');
                }

                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPath = $groupPrefix !== null && $groupPrefix !== ''
                    ? CapabilityAllowlistCollector::joinPath($pathPrefix, $groupPrefix)
                    : $pathPrefix;

                $this->walkNodes($node->getChildren(), $keyPrefix, $nextPath, $entries);

                continue;
            }

            if ($node instanceof AbstractDisplayElement) {
                $raw = $node->toArray([]);
                $body = $raw['props']['content'] ?? ($raw['props']['body'] ?? null);
                if (is_string($body) && $body !== '') {
                    $this->addEntry($entries, "{$keyPrefix}display.{$node->getName()}.body", $body, "display {$node->getComponent()}");
                }

                continue;
            }

            if (! $node instanceof FieldContract) {
                continue;
            }

            $fieldPath = $pathPrefix !== null && $pathPrefix !== ''
                ? CapabilityAllowlistCollector::joinPath($pathPrefix, $node->getName())
                : ($node->getPath() !== '' ? $node->getPath() : $node->getName());
            if ($fieldPath === '') {
                continue;
            }

            $isConsent = method_exists($node, 'capturesConsentSnapshot') && $node->capturesConsentSnapshot() === true;
            $fieldKey = "{$keyPrefix}fields.{$fieldPath}";
            $component = $node->getComponent();

            if ($node instanceof AbstractField) {
                $this->addTextWithFallbacks($entries, "{$fieldKey}.label", $node->getLabel(), "{$component} label", $isConsent);
                $this->addTextWithFallbacks($entries, "{$fieldKey}.hint", $node->getHint() ?? '', "{$component} hint", $isConsent);
                $this->addEntry($entries, "{$fieldKey}.placeholder", $node->getPlaceholder() ?? '', "{$component} placeholder", $isConsent);
                $this->addEntry($entries, "{$fieldKey}.tooltip", $node->getTooltip() ?? '', "{$component} tooltip", $isConsent);
                $this->addEntry($entries, "{$fieldKey}.prefix", $node->getPrefix() ?? '', "{$component} prefix", $isConsent);
                $this->addEntry($entries, "{$fieldKey}.suffix", $node->getSuffix() ?? '', "{$component} suffix", $isConsent);
            }

            if ($node instanceof AbstractOptionField && $node->getOptionProvider() === null) {
                foreach ($node->getOptions() as $option) {
                    $this->addEntry(
                        $entries,
                        "{$fieldKey}.options.{$option->value}",
                        $option->label,
                        "{$component} option",
                        $isConsent,
                    );
                }
            }

            foreach ($node->getValidationMessages() as $rule => $message) {
                $this->addEntry($entries, "{$fieldKey}.messages.{$rule}", $message, "{$component} message ({$rule})", $isConsent);
            }
        }
    }

    /**
     * @param  array<string, array{source: string, sourceHash: string, note: string, isConsent: bool}>  $entries
     */
    private function addTextWithFallbacks(
        array &$entries,
        string $key,
        string $text,
        string $note,
        bool $isConsent = false,
    ): void {
        $this->addEntry($entries, $key, $text, $note, $isConsent);

        if (! str_contains($text, 'fallback')) {
            return;
        }

        if (preg_match_all('/\{\{[^}]*fallback\s*:\s*["\']([^"\']*)["\'][^}]*\}\}/', $text, $matches) > 0) {
            foreach ($matches[1] as $index => $fallbackText) {
                $this->addEntry($entries, "{$key}.fallbacks.{$index}", $fallbackText, "{$note} piping fallback", $isConsent);
            }
        }
    }

    /**
     * @param  array<string, array{source: string, sourceHash: string, note: string, isConsent: bool}>  $entries
     */
    private function addEntry(
        array &$entries,
        string $key,
        string $source,
        string $note,
        bool $isConsent = false,
    ): void {
        if ($source === '') {
            return;
        }

        $entries[$key] = [
            'source' => $source,
            'sourceHash' => hash('sha256', $source),
            'note' => $note,
            'isConsent' => $isConsent,
        ];
    }
}
