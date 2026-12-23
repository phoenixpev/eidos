<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields\MorphToSelect;

use Closure;
use Eidos\Forms\Contracts\OptionProviderContract;
use Eidos\Forms\DataProviders\EloquentOptionProvider;
use Eidos\Forms\Exceptions\InvalidFieldConfigurationException;
use Eidos\Forms\Forms\AbstractForm;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use ReflectionClass;
use ReflectionFunction;
use ReflectionNamedType;

final class Type
{
    private ?string $label = null;

    private ?string $icon = null;

    /** @var OptionProviderContract|class-string<OptionProviderContract>|null */
    private OptionProviderContract|string|null $provider = null;

    private ?string $titleAttribute = null;

    private Closure|bool $canSeeRule = true;

    private bool $searchable = true;

    private int $minChars = 1;

    /** @var array{formClass: class-string<AbstractForm>, buttonLabel: ?string, modalTitle: ?string}|null */
    private ?array $createOptionForm = null;

    /**
     * @param  class-string<Model>  $modelClass
     */
    public function __construct(
        private readonly string $modelClass,
    ) {
        if (! class_exists($this->modelClass) || ! is_subclass_of($this->modelClass, Model::class)) {
            throw new InvalidFieldConfigurationException("MorphToSelect Type model [{$this->modelClass}] must be an Eloquent Model.");
        }

        if (! (new ReflectionClass($this->modelClass))->isInstantiable()) {
            throw new InvalidFieldConfigurationException("MorphToSelect Type model [{$this->modelClass}] must be instantiable.");
        }
    }

    /**
     * @param  class-string<Model>  $modelClass
     */
    public static function make(string $modelClass): self
    {
        return new self($modelClass);
    }

    public function label(string $label): self
    {
        $this->label = $label;

        return $this;
    }

    public function icon(?string $icon): self
    {
        $this->icon = $icon;

        return $this;
    }

    /**
     * @param  OptionProviderContract|class-string<OptionProviderContract>  $provider
     */
    public function provider(OptionProviderContract|string $provider): self
    {
        if (is_string($provider) && (! class_exists($provider) || ! (new ReflectionClass($provider))->implementsInterface(OptionProviderContract::class))) {
            throw new InvalidFieldConfigurationException("MorphToSelect Type provider [{$provider}] must implement OptionProviderContract.");
        }

        $this->provider = $provider;

        return $this;
    }

    public function titleAttribute(string $attribute): self
    {
        $this->titleAttribute = $attribute;
        $this->provider = EloquentOptionProvider::for($this->modelClass)
            ->searchIn([$attribute])
            ->labelUsing($attribute);

        return $this;
    }

    public function canSee(Closure|bool $condition): self
    {
        $this->canSeeRule = $condition;

        return $this;
    }

    public function searchable(bool $searchable = true, int $minChars = 1): self
    {
        $this->searchable = $searchable;
        $this->minChars = max(0, $minChars);

        return $this;
    }

    /**
     * @param  class-string<AbstractForm>  $formClass
     */
    public function createOptionForm(
        string $formClass,
        ?string $buttonLabel = null,
        ?string $modalTitle = null,
    ): self {
        if (! class_exists($formClass) || ! is_subclass_of($formClass, AbstractForm::class)) {
            throw new InvalidFieldConfigurationException("Create option form [{$formClass}] must extend AbstractForm.");
        }

        $this->createOptionForm = [
            'formClass' => $formClass,
            'buttonLabel' => $buttonLabel,
            'modalTitle' => $modalTitle,
        ];

        return $this;
    }

    /**
     * @return class-string<Model>
     */
    public function getModelClass(): string
    {
        return $this->modelClass;
    }

    public function getMorphKey(): string
    {
        return (new $this->modelClass)->getMorphClass();
    }

    public function getLabel(): string
    {
        return $this->label ?? Str::headline(class_basename($this->modelClass));
    }

    public function getIcon(): ?string
    {
        return $this->icon;
    }

    public function getTitleAttribute(): ?string
    {
        return $this->titleAttribute;
    }

    /**
     * @return OptionProviderContract|class-string<OptionProviderContract>
     */
    public function getProvider(): OptionProviderContract|string
    {
        if ($this->provider !== null) {
            return $this->provider;
        }

        $keyName = (new $this->modelClass)->getKeyName();

        return EloquentOptionProvider::for($this->modelClass)->labelUsing($keyName);
    }

    public function isSearchable(): bool
    {
        return $this->searchable;
    }

    public function getMinChars(): int
    {
        return $this->minChars;
    }

    /**
     * @return array{formClass: class-string<AbstractForm>, buttonLabel: ?string, modalTitle: ?string}|null
     */
    public function getCreateOptionForm(): ?array
    {
        return $this->createOptionForm;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function canBeSeen(array $context = []): bool
    {
        if (! ($this->canSeeRule instanceof Closure)) {
            return $this->canSeeRule;
        }

        $reflection = new ReflectionFunction($this->canSeeRule);
        $params = $reflection->getParameters();
        if ($params !== []) {
            $firstType = $params[0]->getType();
            if ($firstType instanceof ReflectionNamedType && $firstType->getName() === 'array') {
                return (bool) ($this->canSeeRule)($context);
            }
        }

        $user = $context['user'] ?? null;

        return (bool) ($this->canSeeRule)($user);
    }

    /**
     * @return array{key: string, label: string, icon?: string, searchable: bool, minChars: int}
     */
    public function toArray(): array
    {
        $data = [
            'key' => $this->getMorphKey(),
            'label' => $this->getLabel(),
            'searchable' => $this->searchable,
            'minChars' => $this->minChars,
        ];

        if ($this->icon !== null) {
            $data['icon'] = $this->icon;
        }

        return $data;
    }
}
