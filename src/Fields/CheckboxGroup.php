<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

class CheckboxGroup extends AbstractOptionField
{
    protected int $columns = 1;

    protected string $direction = 'vertical';

    protected ?int $minItems = null;

    protected ?int $maxItems = null;

    protected bool $showSelectAll = false;

    public function getComponent(): string
    {
        return 'checkbox-group';
    }

    public function columns(int $columns): static
    {
        $this->columns = max(1, min(12, $columns));

        return $this;
    }

    public function direction(string $direction): static
    {
        if (! in_array($direction, ['vertical', 'horizontal'], true)) {
            throw new \InvalidArgumentException("Invalid direction [{$direction}]. Expected 'vertical' or 'horizontal'.");
        }

        $this->direction = $direction;

        return $this;
    }

    public function minItems(?int $min): static
    {
        $this->minItems = $min !== null ? max(0, $min) : null;

        return $this;
    }

    public function maxItems(?int $max): static
    {
        $this->maxItems = $max !== null ? max(0, $max) : null;

        return $this;
    }

    public function showSelectAll(bool $show = true): static
    {
        $this->showSelectAll = $show;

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

        if (! in_array('array', $rules, true)) {
            $rules[] = 'array';
        }

        if ($this->minItems !== null) {
            $rules[] = "min:{$this->minItems}";
        }

        if ($this->maxItems !== null) {
            $rules[] = "max:{$this->maxItems}";
        }

        return $rules;
    }

    protected function validatesAgainstStaticOptions(): bool
    {
        return false;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    protected function getComponentProps(array $context = []): array
    {
        return [
            'columns' => $this->columns,
            'direction' => $this->direction,
            'minItems' => $this->minItems,
            'maxItems' => $this->maxItems,
            'showSelectAll' => $this->showSelectAll,
            'searchable' => $this->searchable,
        ];
    }
}
