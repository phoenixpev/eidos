<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy;

use Eidos\Forms\Contracts\PiiCategoryContract;
use Eidos\Forms\Fields\AbstractField;
use Eidos\Forms\FormBuilderRegistry;
use Eidos\Forms\Forms\AbstractForm;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use ReflectionClass;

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
                $this->escapeMd($form->lawfulBasis->value ?? '-'),
                $this->escapeMd($form->specialCondition->value ?? '-'),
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
                    $this->escapeMd($field->sensitivity->value ?? '-'),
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
            $privacyConfig = $config->getPrivacyConfig();
            $formDefaults = $config->getPrivacyDefaults();
            $retentionPolicies = $config->getRetentionPolicies();
            $destinationNames = array_map(
                static fn (array $dest): string => $dest['driver'],
                $config->getDestinations(),
            );

            $fieldEntries = [];
            $hasSpecialFields = false;

            foreach (PrivacySchemaWalker::walk($form->resolvedSchema(), $resolver, $formDefaults) as $walked) {
                $node = $walked['field'];
                $resolved = $walked['resolved'];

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

                $fieldEntries[] = new FieldPrivacyEntry(
                    path: $walked['path'],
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

            $this->fieldsByForm[$formKey] = $fieldEntries;
            $this->forms[$formKey] = new FormPrivacyEntry(
                key: $formKey,
                class: $formClass,
                purpose: $privacyConfig?->purpose,
                lawfulBasis: $privacyConfig?->lawfulBasis,
                specialCondition: $privacyConfig?->specialCategoryCondition,
                erasure: $privacyConfig->erasure ?? ErasureStrategy::Delete,
                controller: $privacyConfig?->controller,
                hasSpecialFields: $hasSpecialFields,
                hasRetentionPolicy: $retentionPolicies !== [],
            );
        }
    }

    private function escapeMd(string $value): string
    {
        return str_replace(['|', "\r", "\n"], ['\\|', ' ', ' '], $value);
    }
}
