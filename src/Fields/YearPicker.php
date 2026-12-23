<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

use Eidos\Forms\Exceptions\InvalidFieldConfigurationException;

class YearPicker extends AbstractField
{
    protected ?int $minYear = null;

    protected ?int $maxYear = null;

    protected ?int $yearsBack = null;

    protected ?int $yearsForward = null;

    protected bool $descending = false;

    public function getComponent(): string
    {
        return 'year';
    }

    public function minYear(int $year): static
    {
        $this->minYear = $year;
        $this->yearsBack = null;

        return $this;
    }

    public function maxYear(int $year): static
    {
        $this->maxYear = $year;
        $this->yearsForward = null;

        return $this;
    }

    public function yearsBack(int $years): static
    {
        $this->yearsBack = max(0, $years);
        $this->minYear = null;

        return $this;
    }

    public function yearsForward(int $years): static
    {
        $this->yearsForward = max(0, $years);
        $this->maxYear = null;

        return $this;
    }

    public function descending(bool $descending = true): static
    {
        $this->descending = $descending;

        return $this;
    }

    public function getMinYear(): int
    {
        $currentYear = (int) gmdate('Y');

        if ($this->minYear !== null) {
            return $this->minYear;
        }

        return $currentYear - ($this->yearsBack ?? 100);
    }

    public function getMaxYear(): int
    {
        $currentYear = (int) gmdate('Y');

        if ($this->maxYear !== null) {
            return $this->maxYear;
        }

        return $currentYear + ($this->yearsForward ?? 10);
    }

    public function isDescending(): bool
    {
        return $this->descending;
    }

    public function assertValidConfiguration(): void
    {
        $min = $this->getMinYear();
        $max = $this->getMaxYear();

        if ($min > $max) {
            throw new InvalidFieldConfigurationException(
                "YearPicker [{$this->name}] minYear [{$min}] cannot exceed maxYear [{$max}]."
            );
        }
    }

    /**
     * @param  array<string, mixed>  $state
     * @return list<mixed>
     */
    public function getRules(array $state): array
    {
        $this->assertValidConfiguration();

        $rules = parent::getRules($state);
        if ($this->shouldPrependNullable($rules, $state)) {
            array_unshift($rules, 'nullable');
        }

        if (! in_array('integer', $rules, true)) {
            $rules[] = 'integer';
        }

        $rules[] = "between:{$this->getMinYear()},{$this->getMaxYear()}";

        return $rules;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    protected function getComponentProps(array $context = []): array
    {
        $this->assertValidConfiguration();

        return [
            'year' => [
                'min' => $this->getMinYear(),
                'max' => $this->getMaxYear(),
                'descending' => $this->descending,
            ],
        ];
    }
}
