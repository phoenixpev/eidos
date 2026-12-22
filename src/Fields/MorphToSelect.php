<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

use Closure;
use Eidos\Forms\Contracts\OptionProviderContract;
use Eidos\Forms\DataProviders\OptionContext;
use Eidos\Forms\DataProviders\OptionItem;
use Eidos\Forms\Exceptions\InvalidFieldConfigurationException;
use Eidos\Forms\Fields\MorphToSelect\Type;
use Eidos\Forms\Support\MorphReference;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

class MorphToSelect extends AbstractField
{
    private const ALLOWED_TYPE_COMPONENTS = ['select', 'segmented-control', 'radio-group'];

    /** @var list<Type> */
    protected array $types = [];

    protected ?string $relationship = null;

    protected bool $searchable = true;

    protected int $minChars = 1;

    protected string $typeSelectComponent = 'select';

    /** @var array<string, string> */
    protected array $typeAliases = [];

    protected ?OptionItem $hydratedSelected = null;

    protected ?string $remoteEndpoint = null;

    public function getComponent(): string
    {
        return 'morph-to-select';
    }

    /**
     * @param  list<Type>  $types
     */
    public function types(array $types): static
    {
        $validated = [];
        foreach ($types as $type) {
            if (! $type instanceof Type) {
                throw new InvalidFieldConfigurationException("MorphToSelect [{$this->name}] types() expects instances of MorphToSelect\\Type.");
            }
            $validated[] = $type;
        }

        $this->types = $validated;

        return $this;
    }

    /**
     * @return list<Type>
     */
    public function getTypes(): array
    {
        return $this->types;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return list<Type>
     */
    public function getVisibleTypes(array $context = []): array
    {
        $visible = [];
        foreach ($this->types as $type) {
            if ($type->canBeSeen($context)) {
                $visible[] = $type;
            }
        }

        return $visible;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function resolveType(string $typeKey, array $context = [], bool $onlyVisible = true): ?Type
    {
        $canonical = $this->canonicalizeType($typeKey);
        $pool = $onlyVisible ? $this->getVisibleTypes($context) : $this->types;

        foreach ($pool as $type) {
            if ($type->getMorphKey() === $canonical) {
                return $type;
            }
        }

        return null;
    }

    public function relationship(string $name): static
    {
        $this->relationship = $name;

        return $this;
    }

    public function getRelationship(): ?string
    {
        return $this->relationship;
    }

    public function searchable(bool $searchable = true, int $minChars = 1): static
    {
        $this->searchable = $searchable;
        $this->minChars = max(0, $minChars);

        return $this;
    }

    public function typeSelectComponent(string $component): static
    {
        if (! in_array($component, self::ALLOWED_TYPE_COMPONENTS, true)) {
            throw new InvalidFieldConfigurationException(
                "MorphToSelect [{$this->name}] typeSelectComponent must be one of: ".implode(', ', self::ALLOWED_TYPE_COMPONENTS).'.'
            );
        }

        $this->typeSelectComponent = $component;

        return $this;
    }

    public function getTypeSelectComponent(): string
    {
        return $this->typeSelectComponent;
    }

    /**
     * Map legacy stored morph type names to canonical morph keys on hydrate.
     *
     * @param  array<string, string>  $aliases
     */
    public function typeAliases(array $aliases): static
    {
        $this->typeAliases = $aliases;

        return $this;
    }

    /**
     * @return array<string, string>
     */
    public function getTypeAliases(): array
    {
        return $this->typeAliases;
    }

    public function canonicalizeType(string $rawType): string
    {
        return $this->typeAliases[$rawType] ?? $rawType;
    }

    public function hydratedSelected(?OptionItem $item): static
    {
        $this->hydratedSelected = $item;

        return $this;
    }

    public function remoteEndpoint(?string $endpoint): static
    {
        $this->remoteEndpoint = $endpoint;

        return $this;
    }

    /**
     * Wrap a normalized { type, id } value in a lazy MorphReference scoped to declared visible types.
     *
     * @param  array<string, mixed>  $context
     */
    public function toMorphReference(mixed $value, array $context = []): ?MorphReference
    {
        if (! is_array($value) || ! isset($value['type']) || ! is_string($value['type']) || ! array_key_exists('id', $value)) {
            return null;
        }

        $id = $value['id'];
        if (! is_int($id) && ! is_string($id)) {
            return null;
        }

        $canonicalType = $this->canonicalizeType($value['type']);
        $type = $this->resolveType($canonicalType, $context, onlyVisible: true);
        if ($type === null) {
            return null;
        }

        $modelClass = $type->getModelClass();
        $resolver = static function () use ($modelClass, $id): ?Model {
            $found = $modelClass::query()->find($id);

            return $found instanceof Model ? $found : null;
        };

        return MorphReference::make(
            type: $canonicalType,
            id: $id,
            resolver: $resolver,
        );
    }

    /**
     * @param  array<string, mixed>  $state
     * @return list<mixed>
     */
    public function getRules(array $state): array
    {
        return $this->getRulesForContext($state, []);
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $context
     * @return list<mixed>
     */
    public function getRulesForContext(array $state, array $context = []): array
    {
        $rules = parent::getRules($state);
        if ($this->shouldPrependNullable($rules, $state)) {
            array_unshift($rules, 'nullable');
        }

        $rules[] = function (string $attribute, mixed $value, Closure $fail) use ($context): void {
            if ($value === null || $value === '') {
                return;
            }

            if (! is_array($value) || ! isset($value['type']) || ! is_string($value['type']) || ! array_key_exists('id', $value)) {
                $fail($this->translate('form-builder::validation.morph.invalid_type', 'Select a valid type and record.'));

                return;
            }

            $id = $value['id'];
            if ((! is_int($id) && ! is_string($id)) || $id === '') {
                $fail($this->translate('form-builder::validation.morph.invalid_type', 'Select a valid record.'));

                return;
            }

            $type = $this->resolveType($value['type'], $context, onlyVisible: true);
            if ($type === null) {
                $fail($this->translate('form-builder::validation.morph.invalid_type', 'The selected type is not valid.'));

                return;
            }

            $provider = $this->resolveProviderInstance($type->getProvider());
            if ($provider === null) {
                $fail($this->translate('form-builder::validation.morph.invalid_type', 'The selected type provider is unavailable.'));

                return;
            }

            $optionContext = new OptionContext(
                formId: isset($context['formId']) && is_string($context['formId']) ? $context['formId'] : null,
                fieldPath: isset($context['path']) && is_string($context['path']) ? $context['path'] : $this->getPath(),
                ownerKey: isset($context['ownerKey']) && is_string($context['ownerKey']) ? $context['ownerKey'] : null,
                subjectId: isset($context['subjectId']) && (is_int($context['subjectId']) || is_string($context['subjectId'])) ? $context['subjectId'] : null,
                tenantId: isset($context['tenantId']) && (is_int($context['tenantId']) || is_string($context['tenantId'])) ? $context['tenantId'] : null,
                user: isset($context['user']) && $context['user'] instanceof Authenticatable ? $context['user'] : null,
                locale: isset($context['locale']) && is_string($context['locale']) ? $context['locale'] : null,
            );

            if (! $provider->validateValues([$id], $optionContext)) {
                $fail($this->translate('form-builder::validation.in', 'The selected option is invalid.'));
            }
        };

        return $rules;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function toArray(array $context = []): array
    {
        $schema = parent::toArray($context);
        $morph = $this->buildMorphPayload($context);
        $props = isset($schema['props']) && is_array($schema['props']) ? $schema['props'] : [];
        $props['morph'] = $morph;
        $schema['props'] = $props;
        $schema['morph'] = $morph;

        return $schema;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function buildMorphPayload(array $context): array
    {
        $visible = [];
        foreach ($this->getVisibleTypes($context) as $type) {
            $visible[] = $type->toArray();
        }

        $path = isset($context['path']) && is_string($context['path']) && $context['path'] !== ''
            ? $context['path']
            : $this->getPath();

        $hydrated = $this->hydratedSelected?->toArray();
        if (isset($context['hydratedSelected']) && $context['hydratedSelected'] instanceof OptionItem) {
            $hydrated = $context['hydratedSelected']->toArray();
        }

        return [
            'types' => $visible,
            'typeSelectComponent' => $this->typeSelectComponent,
            'searchable' => $this->searchable,
            'minChars' => $this->minChars,
            'endpoint' => $this->resolveEndpoint($context, $path),
            'hydratedSelected' => $hydrated,
            'typeAliases' => $this->typeAliases,
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function resolveEndpoint(array $context, string $path): string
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
     * @param  OptionProviderContract|class-string<OptionProviderContract>  $provider
     */
    private function resolveProviderInstance(OptionProviderContract|string $provider): ?OptionProviderContract
    {
        if ($provider instanceof OptionProviderContract) {
            return $provider;
        }

        try {
            $resolved = Container::getInstance()->make($provider);

            return $resolved instanceof OptionProviderContract ? $resolved : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function translate(string $key, string $fallback): string
    {
        try {
            if (function_exists('trans')) {
                $translated = trans($key);
                if (is_string($translated) && $translated !== '' && $translated !== $key) {
                    return $translated;
                }
            }
        } catch (\Throwable) {
            // Fall back cleanly outside Laravel translator context.
        }

        return $fallback;
    }
}
