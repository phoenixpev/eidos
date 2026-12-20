<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

class Combobox extends AbstractOptionField
{
    protected bool $allowCustom = false;

    protected bool $multiple = false;

    protected ?string $emptyMessage = null;

    public function __construct(string $name)
    {
        parent::__construct($name);

        $this->searchable(true);
    }

    public function getComponent(): string
    {
        return 'combobox';
    }

    public function allowCustom(bool $allow = true): static
    {
        $this->allowCustom = $allow;

        return $this;
    }

    public function allowsCustom(): bool
    {
        return $this->allowCustom;
    }

    public function multiple(bool $multiple = true): static
    {
        $this->multiple = $multiple;

        return $this;
    }

    public function isMultiple(): bool
    {
        return $this->multiple;
    }

    public function emptyMessage(?string $message): static
    {
        $this->emptyMessage = $message;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $state
     * @return list<mixed>
     */
    public function getRules(array $state): array
    {
        $rules = parent::getRules($state);

        if ($this->multiple) {
            if ($this->shouldPrependNullable($rules, $state)) {
                array_unshift($rules, 'nullable');
            }

            if (! in_array('array', $rules, true)) {
                $rules[] = 'array';
            }
        }

        return $rules;
    }

    protected function validatesAgainstStaticOptions(): bool
    {
        return ! $this->allowCustom && ! $this->multiple;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    protected function getComponentProps(array $context = []): array
    {
        return [
            'searchable' => $this->searchable,
            'clearable' => $this->clearable,
            'allowCustom' => $this->allowCustom,
            'multiple' => $this->multiple,
            'emptyMessage' => $this->resolveLocalized($this->emptyMessage),
        ];
    }
}
