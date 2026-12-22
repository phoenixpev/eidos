<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy;

use Eidos\Forms\Contracts\ContainerContract;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\NodeContract;
use Eidos\Forms\Contracts\PiiCategoryContract;
use Eidos\Forms\Fields\AbstractField;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Eidos\Forms\Layouts\BlockBuilder;
use Eidos\Forms\Layouts\Group;
use Eidos\Forms\Layouts\Repeater;
use Eidos\Forms\Privacy\Retention\RetentionPolicy;
use Eidos\Forms\Support\CapabilityAllowlistCollector;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use ReflectionClass;
use ReflectionObject;

final class PrivacyMap
{
    /** @var array<string, FormPrivacyEntry>|null */
    private ?array $forms = null;

    /** @var array<string, list<FieldPrivacyEntry>> */
    private array $fieldsByForm = [];

    private readonly Container $container;

    public function __construct(?Container $container = null)
    {
        $this->container = $container ?? IlluminateContainer::getInstance();
    }

    /**
     * @return list<FormPrivacyEntry>
     */
    public function forms(): array
    {
        $this->build();

        return array_values($this->forms ?? []);
    }

    /**
     * @return list<FieldPrivacyEntry>
     */
    public function fields(string $formKey): array
    {
        $this->build();

        return $this->fieldsByForm[$formKey] ?? [];
    }

    /**
     * @return array{forms: list<array<string, mixed>>, fields: array<string, list<array<string, mixed>>>}
     */
    public function toArray(): array
    {
        $this->build();

        $forms = [];
        foreach ($this->forms ?? [] as $entry) {
            $forms[] = $entry->toArray();
        }

        $fields = [];
        foreach ($this->fieldsByForm as $formKey => $entries) {
            $fields[$formKey] = array_map(
                static fn (FieldPrivacyEntry $entry): array => $entry->toArray(),
                $entries,
            );
        }

        return [
            'forms' => $forms,
            'fields' => $fields,
        ];
    }

    public function toMarkdown(): string
    {
        $this->build();

        $lines = [
            '# Privacy Data Map',
            '',
            '## Forms',
            '',
            '| Form Key | Purpose | Lawful Basis | Special Category Condition | Erasure | Special Fields | Retention |',
            '| :--- | :--- | :--- | :--- | :--- | :--- | :--- |',
        ];

        foreach ($this->forms ?? [] as $form) {
            $lines[] = sprintf(
                '| `%s` | %s | %s | %s | `%s` | %s | %s |',
                $this->escapeMd($form->key),
                $this->escapeMd($form->purpose ?? '-'),
                $this->escapeMd($form->lawfulBasis?->value ?? '-'),
                $this->escapeMd($form->specialCondition?->value ?? '-'),
                $form->erasure->value,
                $form->hasSpecialFields ? 'yes' : 'no',
                $form->hasRetentionPolicy ? 'yes' : 'no',
            );
        }

        foreach ($this->fieldsByForm as $formKey => $entries) {
            $lines[] = '';
            $lines[] = "## Fields: `{$formKey}`";
            $lines[] = '';
            $lines[] = '| Path | Categories | Sensitivity | Encrypted | Redacted | Masked | Retention | Subject Identifier | Destinations |';
            $lines[] = '| :--- | :--- | :--- | :--- | :--- | :--- | :--- | :--- | :--- |';

            foreach ($entries as $field) {
                $lines[] = sprintf(
                    '| `%s` | %s | %s | %s | %s | %s | %s | %s | %s |',
                    $this->escapeMd($field->path),
                    $this->escapeMd($field->categories !== [] ? implode(', ', $field->categories) : ($field->notPii ? 'not-pii' : '-')),
                    $this->escapeMd($field->sensitivity?->value ?? '-'),
                    $field->encrypted ? 'yes' : 'no',
                    $field->redacted ? 'yes' : 'no',
                    $this->escapeMd($field->masked ?? '-'),
                    $this->escapeMd($field->retention ?? '-'),
                    $this->escapeMd($field->subjectIdentifier ?? '-'),
                    $this->escapeMd($field->destinations !== [] ? implode(', ', $field->destinations) : '-'),
                );
            }
        }

        return implode("\n", $lines)."\n";
    }

    private function build(): void
    {
        if ($this->forms !== null) {
            return;
        }

        $this->forms = [];
        $this->fieldsByForm = [];

        if (! $this->container->bound(FormBuilderRegistry::class)) {
            return;
        }

        $registry = $this->container->make(FormBuilderRegistry::class);
        $resolver = $this->container->bound(PrivacyDefaultsResolver::class)
            ? $this->container->make(PrivacyDefaultsResolver::class)
            : new PrivacyDefaultsResolver($this->container);

        foreach ($registry->all() as $formKey => $formClass) {
            if (! class_exists($formClass) || ! is_subclass_of($formClass, AbstractForm::class)) {
                continue;
            }

            if (! (new ReflectionClass($formClass))->isInstantiable()) {
                continue;
            }

            $form = $this->container->make($formClass);
            if (! $form instanceof AbstractForm) {
                continue;
            }

            $config = $form->getConfig();
            $privacyConfig = self::extractPrivacyConfig($config);
            $formDefaults = self::extractFormPrivacyDefaults($config);
            $retentionPolicies = self::extractRetentionPolicies($config);
            $destinationNames = array_values(array_map(
                static fn (array $dest): string => $dest['driver'],
                $config->getDestinations(),
            ));

            $fieldEntries = [];
            $hasSpecialFields = false;

            $this->walkNodes(
                nodes: $form->resolvedSchema(),
                resolver: $resolver,
                formDefaults: $formDefaults,
                destinationNames: $destinationNames,
                prefix: null,
                inheritedCategories: [],
                entries: $fieldEntries,
                hasSpecialFields: $hasSpecialFields,
            );

            $this->fieldsByForm[$formKey] = $fieldEntries;
            $this->forms[$formKey] = new FormPrivacyEntry(
                key: $formKey,
                class: $formClass,
                purpose: $privacyConfig?->purpose,
                lawfulBasis: $privacyConfig?->lawfulBasis,
                specialCondition: $privacyConfig?->specialCategoryCondition,
                erasure: $privacyConfig?->erasure ?? ErasureStrategy::Delete,
                controller: $privacyConfig?->controller,
                hasSpecialFields: $hasSpecialFields,
                hasRetentionPolicy: $retentionPolicies !== [],
            );
        }
    }

    /**
     * @param  list<NodeContract>  $nodes
     * @param  array<string, mixed>  $formDefaults
     * @param  list<string>  $destinationNames
     * @param  list<PiiCategoryContract>  $inheritedCategories
     * @param  list<FieldPrivacyEntry>  $entries
     */
    private function walkNodes(
        array $nodes,
        PrivacyDefaultsResolver $resolver,
        array $formDefaults,
        array $destinationNames,
        ?string $prefix,
        array $inheritedCategories,
        array &$entries,
        bool &$hasSpecialFields,
    ): void {
        foreach ($nodes as $node) {
            $nodeCategories = $this->extractNodeCategories($node);
            $effectiveInherited = $nodeCategories !== [] ? $nodeCategories : $inheritedCategories;

            if ($node instanceof BlockBuilder) {
                $containerPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                foreach ($node->getBlocks() as $block) {
                    $this->walkNodes(
                        nodes: $block->getSchema(),
                        resolver: $resolver,
                        formDefaults: $formDefaults,
                        destinationNames: $destinationNames,
                        prefix: "{$containerPath}.*.{$node->getDataKey()}",
                        inheritedCategories: $effectiveInherited,
                        entries: $entries,
                        hasSpecialFields: $hasSpecialFields,
                    );
                }

                continue;
            }

            if ($node instanceof Repeater) {
                $containerPath = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
                $this->walkNodes(
                    nodes: [...$node->getChildren(), ...$node->getPivotSchema()],
                    resolver: $resolver,
                    formDefaults: $formDefaults,
                    destinationNames: $destinationNames,
                    prefix: "{$containerPath}.*",
                    inheritedCategories: $effectiveInherited,
                    entries: $entries,
                    hasSpecialFields: $hasSpecialFields,
                );

                continue;
            }

            if ($node instanceof ContainerContract) {
                $groupPrefix = $node instanceof Group ? $node->getPrefix() : null;
                $nextPrefix = $groupPrefix !== null && $groupPrefix !== ''
                    ? CapabilityAllowlistCollector::joinPath($prefix, $groupPrefix)
                    : $prefix;

                $this->walkNodes(
                    nodes: $node->getChildren(),
                    resolver: $resolver,
                    formDefaults: $formDefaults,
                    destinationNames: $destinationNames,
                    prefix: $nextPrefix,
                    inheritedCategories: $effectiveInherited,
                    entries: $entries,
                    hasSpecialFields: $hasSpecialFields,
                );

                continue;
            }

            if (! $node instanceof FieldContract) {
                continue;
            }

            $path = CapabilityAllowlistCollector::joinPath($prefix, $node->getName());
            $resolved = $resolver->resolve($node, $formDefaults, $inheritedCategories);

            if ($resolved['sensitivity'] === Sensitivity::Special) {
                $hasSpecialFields = true;
            }

            $categories = array_map(
                static fn (PiiCategoryContract $cat): string => $cat->key(),
                $resolved['categories'],
            );

            $subjectIdType = $node instanceof AbstractField ? $node->getSubjectIdentifierType() : null;
            $notPii = $node instanceof AbstractField && $node->isNotPii();
            $retention = $resolved['retention'];

            $entries[] = new FieldPrivacyEntry(
                path: $path,
                categories: $categories,
                sensitivity: $resolved['sensitivity'],
                encrypted: $resolved['encrypted'],
                redacted: $resolved['redacted'],
                masked: $resolved['masked']?->describe(),
                retention: $retention?->describe(),
                subjectIdentifier: $subjectIdType,
                destinations: $resolved['destinations'] ? $destinationNames : [],
                notPii: $notPii,
            );
        }
    }

    /**
     * @return list<PiiCategoryContract>
     */
    private function extractNodeCategories(NodeContract $node): array
    {
        if (! $node instanceof ContainerContract) {
            return [];
        }

        $reflection = new ReflectionObject($node);
        if (! $reflection->hasMethod('getPiiCategories')) {
            return [];
        }

        $raw = $reflection->getMethod('getPiiCategories')->invoke($node);
        if (! is_array($raw)) {
            return [];
        }

        $categories = [];
        foreach ($raw as $item) {
            if ($item instanceof PiiCategoryContract) {
                $categories[] = $item;
            }
        }

        return $categories;
    }

    private static function extractPrivacyConfig(object $config): ?PrivacyConfig
    {
        $reflection = new ReflectionObject($config);
        if (! $reflection->hasMethod('getPrivacyConfig')) {
            return null;
        }

        $raw = $reflection->getMethod('getPrivacyConfig')->invoke($config);

        return $raw instanceof PrivacyConfig ? $raw : null;
    }

    /**
     * @return array<string, mixed>
     */
    private static function extractFormPrivacyDefaults(object $config): array
    {
        $reflection = new ReflectionObject($config);
        if (! $reflection->hasMethod('getPrivacyDefaults')) {
            return [];
        }

        $raw = $reflection->getMethod('getPrivacyDefaults')->invoke($config);
        if (! is_array($raw)) {
            return [];
        }

        /** @var array<string, mixed> $defaults */
        $defaults = $raw;

        return $defaults;
    }

    /**
     * @return list<RetentionPolicy>
     */
    private static function extractRetentionPolicies(object $config): array
    {
        $reflection = new ReflectionObject($config);
        if (! $reflection->hasMethod('getRetentionPolicies')) {
            return [];
        }

        $raw = $reflection->getMethod('getRetentionPolicies')->invoke($config);
        if (! is_array($raw)) {
            return [];
        }

        $policies = [];
        foreach ($raw as $item) {
            if ($item instanceof RetentionPolicy) {
                $policies[] = $item;
            }
        }

        return $policies;
    }

    private function escapeMd(string $value): string
    {
        return str_replace(['|', "\r", "\n"], ['\\|', ' ', ' '], $value);
    }
}
