<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

use Eidos\Forms\Fields\Traits\HasQuizScoring;

class NumberInput extends AbstractField
{
    use HasQuizScoring;

    protected int|float|null $min = null;

    protected int|float|null $max = null;

    protected int|float|string|null $step = null;

    protected bool $integer = false;

    protected ?string $autocomplete = null;

    public function getComponent(): string
    {
        return 'number';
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

    public function step(int|float|string|null $step): static
    {
        $this->step = $step;

        return $this;
    }

    public function integer(bool $integer = true): static
    {
        $this->integer = $integer;

        return $this;
    }

    public function autocomplete(?string $autocomplete): static
    {
        $this->autocomplete = $autocomplete;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $state
     * @return list<mixed>
     */
    public function getRules(array $state): array
    {
        $rules = parent::getRules($state);
        $typeRule = $this->integer ? 'integer' : 'numeric';

        if ($this->shouldPrependNullable($rules, $state)) {
            array_unshift($rules, 'nullable');
        }

        if (! in_array($typeRule, $rules, true)) {
            $rules[] = $typeRule;
        }

        if ($this->min !== null) {
            $rules[] = "min:{$this->min}";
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
            'min' => $this->min,
            'max' => $this->max,
            'step' => $this->step,
            'integer' => $this->integer,
            'autocomplete' => $this->autocomplete,
        ];
    }
}
