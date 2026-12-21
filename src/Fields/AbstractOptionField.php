<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

use BackedEnum;
use Eidos\Forms\Contracts\HasColor;
use Eidos\Forms\Contracts\HasDescription;
use Eidos\Forms\Contracts\HasIcon;
use Eidos\Forms\Contracts\HasLabel;
use Eidos\Forms\Contracts\OptionProviderContract;
use Eidos\Forms\DataProviders\OptionItem;
use Eidos\Forms\Enums\DependencyBehavior;
use Eidos\Forms\Enums\OptionTemplate;
use Eidos\Forms\Forms\AbstractForm;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

abstract class AbstractOptionField extends AbstractField
{
    public const DEFAULT_OTHER_SENTINEL = '__other__';

    private const ALLOWED_MODAL_SIZES = ['sm', 'md', 'lg', 'xl', '2xl', 'full'];

    private const ALLOWED_MODAL_MODES = ['modal', 'slide_over'];

    /** @var list<OptionItem> */
    protected array $options = [];

    /** @var array{sentinel: string, label: string, placeholder: string}|null */
    protected ?array $allowOther = null;

    /** @var list<string> */
    protected array $exclusiveOptions = [];

    protected bool $searchable = false;

    protected int $minChars = 0;

    protected int $debounceMs = 250;

    protected bool $clearable = true;

    /** @var OptionProviderContract|class-string<OptionProviderContract>|null */
    protected OptionProviderContract|string|null $optionProvider = null;

    protected ?string $remoteEndpoint = null;

    /** @var list<string> */
    protected array $dependsOn = [];

    protected DependencyBehavior $dependencyBehavior = DependencyBehavior::ClearAndRefetch;

    protected bool $paginated = false;

    protected int $perPage = 20;

    protected OptionTemplate $optionTemplate = OptionTemplate::Simple;

    protected ?string $waitingPlaceholder = null;

    /** @var list<OptionItem> */
    protected array $hydratedSelected = [];

    protected ?string $relationship = null;

    protected string $relationshipTitleAttribute = 'name';

    /**
     * @var array{
     *     formClass: class-string<AbstractForm>,
     *     buttonLabel: ?string,
     *     modalTitle: ?string,
     *     prefillField: ?string,
     *     modalSize: ?string,
     *     modalMode: ?string,
     * }|null
     */
    protected ?array $createOptionForm = null;

    /**
     * @param  array<int|string, mixed>|class-string<BackedEnum>  $options
     */
    public function options(array|string $options): static
    {
        if (is_string($options)) {
            $this->options = $this->normalizeEnumOptions($options);

            return $this;
        }

        $this->options = $this->normalizeOptionItems($options);

        return $this;
    }

    /**
     * @return list<OptionItem>
     */
    public function getOptions(): array
    {
        return $this->options;
    }

    public function searchable(bool $searchable = true, int $minChars = 0, int $debounceMs = 250): static
    {
        $this->searchable = $searchable;
        $this->minChars = max(0, $minChars);
        $this->debounceMs = max(0, $debounceMs);

        return $this;
    }

    public function isSearchable(): bool
    {
        return $this->searchable;
    }

    public function clearable(bool $clearable = true): static
    {
        $this->clearable = $clearable;

        return $this;
    }

    public function isClearable(): bool
    {
        return $this->clearable;
    }

    public function allowOther(
        bool|string $sentinelOrEnabled = true,
        string $label = 'Other',
        string $placeholder = 'Please specify...',
    ): static {
        if ($sentinelOrEnabled === false) {
            $this->allowOther = null;

            return $this;
        }

        $sentinel = is_string($sentinelOrEnabled)
            ? trim($sentinelOrEnabled)
            : self::DEFAULT_OTHER_SENTINEL;

        if ($sentinel === '') {
            throw new \InvalidArgumentException("Field [{$this->name}] allowOther sentinel must be a non-empty string.");
        }

        $this->allowOther = [
            'sentinel' => $sentinel,
            'label' => trim($label) !== '' ? $label : 'Other',
            'placeholder' => trim($placeholder) !== '' ? $placeholder : 'Please specify...',
        ];

        return $this;
    }

    /**
     * @return array{sentinel: string, label: string, placeholder: string}|null
     */
    public function getAllowOther(): ?array
    {
        return $this->allowOther;
    }

    /**
     * @param  list<string|int>  $values
     */
    public function exclusiveOptions(array $values): static
    {
        $normalized = [];
        foreach ($values as $value) {
            $stringValue = is_int($value) ? (string) $value : trim($value);
            if ($stringValue !== '' && ! in_array($stringValue, $normalized, true)) {
                $normalized[] = $stringValue;
            }
        }

        $this->exclusiveOptions = $normalized;

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getExclusiveOptions(): array
    {
        return $this->exclusiveOptions;
    }

    public function shouldValidateStaticOptions(): bool
    {
        return $this->validatesAgainstStaticOptions();
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function toArray(array $context = []): array
    {
        $schema = parent::toArray($context);
        if ($this->allowOther === null && $this->exclusiveOptions === []) {
            return $schema;
        }

        $props = isset($schema['props']) && is_array($schema['props']) ? $schema['props'] : [];
        if ($this->allowOther !== null) {
            $props['allowOther'] = [
                'sentinel' => $this->allowOther['sentinel'],
                'label' => $this->resolveLocalized($this->allowOther['label']) ?? $this->allowOther['label'],
                'placeholder' => $this->resolveLocalized($this->allowOther['placeholder']) ?? $this->allowOther['placeholder'],
            ];
        }

        if ($this->exclusiveOptions !== []) {
            $props['exclusiveOptions'] = $this->exclusiveOptions;
        }

        $schema['props'] = $props;

        return $schema;
    }

    /**
     * @param  OptionProviderContract|class-string<OptionProviderContract>  $provider
     */
    public function remoteOptions(OptionProviderContract|string $provider): static
    {
        if (is_string($provider)) {
            $this->optionProvider = $this->assertOptionProviderClass($provider);

            return $this;
        }

        $this->optionProvider = $provider;

        return $this;
    }

    /**
     * @return OptionProviderContract|class-string<OptionProviderContract>|null
     */
    public function getOptionProvider(): OptionProviderContract|string|null
    {
        return $this->optionProvider;
    }

    public function remoteEndpoint(?string $endpoint): static
    {
        $this->remoteEndpoint = $endpoint;

        return $this;
    }

    /**
     * @param  list<string>|string  $fields
     */
    public function dependsOn(array|string $fields): static
    {
        $list = is_array($fields) ? $fields : [$fields];
        $normalized = [];

        foreach ($list as $field) {
            if ($field !== '' && ! in_array($field, $normalized, true)) {
                $normalized[] = $field;
            }
        }

        $this->dependsOn = $normalized;

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getDependsOn(): array
    {
        return $this->dependsOn;
    }

    public function onDependencyChange(DependencyBehavior|string $behavior): static
    {
        $this->dependencyBehavior = is_string($behavior)
            ? DependencyBehavior::from($behavior)
            : $behavior;

        return $this;
    }

    public function getDependencyBehavior(): DependencyBehavior
    {
        return $this->dependencyBehavior;
    }

    public function paginated(bool $paginated = true, int $perPage = 20): static
    {
        $this->paginated = $paginated;
        $this->perPage = max(1, $perPage);

        return $this;
    }

    public function isPaginated(): bool
    {
        return $this->paginated;
    }

    public function getPerPage(): int
    {
        return $this->perPage;
    }

    public function optionTemplate(OptionTemplate|string $template): static
    {
        $this->optionTemplate = is_string($template)
            ? OptionTemplate::from($template)
            : $template;

        return $this;
    }

    public function getOptionTemplate(): OptionTemplate
    {
        return $this->optionTemplate;
    }

    public function waitingPlaceholder(?string $placeholder): static
    {
        $this->waitingPlaceholder = $placeholder;

        return $this;
    }

    public function getWaitingPlaceholder(): ?string
    {
        return $this->waitingPlaceholder;
    }

    /**
     * @param  list<OptionItem|array<string, mixed>>  $items
     */
    public function hydratedSelected(array $items): static
    {
        $this->hydratedSelected = $this->normalizeOptionItems($items);

        return $this;
    }

    /**
     * @return list<OptionItem>
     */
    public function getHydratedSelected(): array
    {
        return $this->hydratedSelected;
    }

    public function relationship(string $name, string $titleAttribute = 'name'): static
    {
        $this->relationship = $name;
        $this->relationshipTitleAttribute = $titleAttribute;

        return $this;
    }

    public function getRelationship(): ?string
    {
        return $this->relationship;
    }

    public function getRelationshipTitleAttribute(): string
    {
        return $this->relationshipTitleAttribute;
    }

    /**
     * @param  class-string<AbstractForm>  $formClass
     */
    public function createOptionForm(
        string $formClass,
        ?string $buttonLabel = null,
        ?string $modalTitle = null,
        ?string $prefillField = null,
        ?string $modalSize = null,
        ?string $modalMode = null,
    ): static {
        if (! class_exists($formClass) || ! is_subclass_of($formClass, AbstractForm::class)) {
            throw new \InvalidArgumentException("Create option form [{$formClass}] must be a subclass of AbstractForm.");
        }

        $normalizedModalSize = null;
        if ($modalSize !== null) {
            $candidateSize = strtolower(trim($modalSize));
            if (! in_array($candidateSize, self::ALLOWED_MODAL_SIZES, true)) {
                throw new \InvalidArgumentException("Invalid modal size [{$modalSize}].");
            }
            $normalizedModalSize = $candidateSize;
        }

        $normalizedModalMode = null;
        if ($modalMode !== null) {
            $candidateMode = strtolower(trim($modalMode));
            if (! in_array($candidateMode, self::ALLOWED_MODAL_MODES, true)) {
                throw new \InvalidArgumentException("Invalid modal mode [{$modalMode}].");
            }
            $normalizedModalMode = $candidateMode;
        }

        $normalizedPrefillField = null;
        if ($prefillField !== null) {
            $normalizedPrefillField = $this->validateSafeFieldPath(
                $prefillField,
                'createOptionForm prefillField',
                allowVariable: false,
                allowRelative: false,
            );
        }

        $this->createOptionForm = [
            'formClass' => $formClass,
            'buttonLabel' => $buttonLabel,
            'modalTitle' => $modalTitle,
            'prefillField' => $normalizedPrefillField,
            'modalSize' => $normalizedModalSize,
            'modalMode' => $normalizedModalMode,
        ];

        return $this;
    }

    /**
     * @return array{
     *     formClass: class-string<AbstractForm>,
     *     buttonLabel: ?string,
     *     modalTitle: ?string,
     *     prefillField: ?string,
     *     modalSize: ?string,
     *     modalMode: ?string,
     * }|null
     */
    public function getCreateOptionForm(): ?array
    {
        return $this->createOptionForm;
    }

    /**
     * @param  array<string, mixed>  $state
     * @return list<mixed>
     */
    public function getRules(array $state): array
    {
        $rules = parent::getRules($state);

        if ($this->validatesAgainstStaticOptions() && $this->optionProvider === null && $this->options !== []) {
            if ($this->shouldPrependNullable($rules, $state)) {
                array_unshift($rules, 'nullable');
            }

            if ($this->allowOther === null) {
                $values = array_map(
                    static fn (OptionItem $item): string|int => $item->value,
                    $this->options,
                );
                $rules[] = Rule::in($values);
            }
        }

        return $rules;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>|null
     */
    public function getRemoteConfig(array $context = []): ?array
    {
        if ($this->optionProvider === null) {
            return null;
        }

        $path = isset($context['path']) && is_string($context['path']) && $context['path'] !== ''
            ? $context['path']
            : $this->getPath();

        $endpoint = $this->resolveRemoteEndpoint($context, $path);
        $hydrated = $this->hydratedSelected;

        if (isset($context['hydratedSelected']) && is_array($context['hydratedSelected'])) {
            $hydrated = $this->normalizeOptionItems($context['hydratedSelected']);
        }

        return [
            'endpoint' => $endpoint,
            'dependsOn' => $this->dependsOn,
            'dependencyBehavior' => $this->dependencyBehavior->value,
            'searchable' => $this->searchable,
            'minChars' => $this->minChars,
            'debounceMs' => $this->debounceMs,
            'paginated' => $this->paginated,
            'perPage' => $this->perPage,
            'optionTemplate' => $this->optionTemplate->value,
            'waitingPlaceholder' => $this->resolveLocalized($this->waitingPlaceholder),
            'hydratedSelected' => array_map(
                static fn (OptionItem $item): array => $item->toArray(),
                $hydrated,
            ),
        ];
    }

    protected function validatesAgainstStaticOptions(): bool
    {
        return true;
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function serializeOptions(): array
    {
        return array_map(
            static fn (OptionItem $item): array => $item->toArray(),
            $this->options,
        );
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function resolveRemoteEndpoint(array $context, string $path): string
    {
        if ($this->remoteEndpoint !== null && $this->remoteEndpoint !== '') {
            return $this->remoteEndpoint;
        }

        if (isset($context['remoteEndpoint']) && is_string($context['remoteEndpoint']) && $context['remoteEndpoint'] !== '') {
            return $context['remoteEndpoint'];
        }

        if (isset($context['formId']) && is_string($context['formId']) && $context['formId'] !== '') {
            $prefix = isset($context['routePrefix']) && is_string($context['routePrefix']) && $context['routePrefix'] !== ''
                ? trim($context['routePrefix'], '/')
                : '_form-builder';

            return "/{$prefix}/{$context['formId']}/fields/{$path}/options";
        }

        return '';
    }

    /**
     * @return class-string<OptionProviderContract>
     */
    private function assertOptionProviderClass(string $provider): string
    {
        if (! is_a($provider, OptionProviderContract::class, true)) {
            throw new \InvalidArgumentException("Option provider [{$provider}] must implement OptionProviderContract.");
        }

        return $provider;
    }

    /**
     * @return list<OptionItem>
     */
    private function normalizeEnumOptions(string $enumClass): array
    {
        if (! enum_exists($enumClass) || ! is_subclass_of($enumClass, BackedEnum::class)) {
            throw new \InvalidArgumentException("Option enum [{$enumClass}] must be a BackedEnum class.");
        }

        $items = [];
        foreach ($enumClass::cases() as $case) {
            $label = $case instanceof HasLabel
                ? $case->getLabel()
                : (method_exists($case, 'label')
                    ? (string) $case->label()
                    : Str::headline($case->name));

            $items[] = new OptionItem(
                value: $case->value,
                label: $label,
                description: $case instanceof HasDescription ? $case->getDescription() : null,
                icon: $case instanceof HasIcon ? $case->getIcon() : null,
                color: $case instanceof HasColor ? $case->getColor() : null,
            );
        }

        return $items;
    }

    /**
     * @param  array<int|string, mixed>  $raw
     * @return list<OptionItem>
     */
    private function normalizeOptionItems(array $raw): array
    {
        $items = [];
        $isList = array_is_list($raw);

        foreach ($raw as $key => $entry) {
            if ($entry instanceof OptionItem) {
                $items[] = $entry;

                continue;
            }

            if (is_array($entry) && array_key_exists('value', $entry) && array_key_exists('label', $entry)) {
                $value = $entry['value'];
                $label = $entry['label'];

                if (! is_string($value) && ! is_int($value)) {
                    throw new \InvalidArgumentException('OptionItem value must be a string or integer.');
                }

                $description = isset($entry['description']) && is_string($entry['description'])
                    ? $entry['description']
                    : null;
                $group = isset($entry['group']) && is_string($entry['group'])
                    ? $entry['group']
                    : null;
                $disabled = (bool) ($entry['disabled'] ?? false);
                /** @var array<string, mixed> $meta */
                $meta = isset($entry['meta']) && is_array($entry['meta'])
                    ? $entry['meta']
                    : [];
                $icon = isset($entry['icon']) && is_string($entry['icon'])
                    ? $entry['icon']
                    : null;
                $color = isset($entry['color']) && is_string($entry['color'])
                    ? $entry['color']
                    : null;

                $items[] = new OptionItem(
                    value: $value,
                    label: is_string($label) ? $label : (is_scalar($label) ? (string) $label : ''),
                    description: $description,
                    group: $group,
                    disabled: $disabled,
                    meta: $meta,
                    icon: $icon,
                    color: $color,
                );

                continue;
            }

            if ($isList && (is_string($entry) || is_int($entry))) {
                $items[] = new OptionItem(value: $entry, label: (string) $entry);

                continue;
            }

            $items[] = new OptionItem(
                value: $key,
                label: is_string($entry) ? $entry : (is_scalar($entry) ? (string) $entry : ''),
            );
        }

        return $items;
    }
}
