<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

class CurrencyInput extends AbstractField
{
    protected string $currency = 'USD';

    protected int|float|null $min = null;

    protected int|float|null $max = null;

    protected int $precision = 2;

    protected bool $allowNegative = false;

    public function getComponent(): string
    {
        return 'currency';
    }

    public function currency(string $code): static
    {
        $this->currency = strtoupper($code);

        return $this;
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }

    public function min(int|float|null $min): static
    {
        $this->min = $min;

        return $this;
    }

    public function max(int|float|null $max): static
    {
        $this->max = $max;

        return $this;
    }

    public function precision(int $precision): static
    {
        $this->precision = max(0, $precision);

        return $this;
    }

    public function allowNegative(bool $allow = true): static
    {
        $this->allowNegative = $allow;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $state
     * @return list<mixed>
     */
    public function getRules(array $state): array
    {
        $rules = parent::getRules($state);

        if ($this->shouldPrependNullable($rules, $state)) {
            array_unshift($rules, 'nullable');
        }

        if (! in_array('numeric', $rules, true)) {
            $rules[] = 'numeric';
        }

        if ($this->min !== null) {
            $rules[] = "min:{$this->min}";
        } elseif (! $this->allowNegative) {
            $rules[] = 'min:0';
        }

        if ($this->max !== null) {
            $rules[] = "max:{$this->max}";
        }

        return $rules;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    protected function getComponentProps(array $context = []): array
    {
        return [
            'currency' => $this->currency,
            'locale' => $this->locale,
            'min' => $this->min,
            'max' => $this->max,
            'precision' => $this->precision,
            'allowNegative' => $this->allowNegative,
        ];
    }
}
