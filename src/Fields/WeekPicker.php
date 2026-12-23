<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

use Eidos\Forms\Exceptions\InvalidFieldConfigurationException;
use Eidos\Forms\Support\CalendarUnitFormatter;
use Eidos\Forms\Validation\Rules\IsoWeek;

class WeekPicker extends AbstractField
{
    protected ?string $minWeek = null;

    protected ?string $maxWeek = null;

    protected bool $showDateRange = false;

    protected int $firstDayOfWeek = 1;

    public function getComponent(): string
    {
        return 'week';
    }

    public function minWeek(?string $week): static
    {
        if ($week !== null && ! CalendarUnitFormatter::isValidIsoWeek($week)) {
            throw new InvalidFieldConfigurationException("WeekPicker [{$this->name}] minWeek [{$week}] is not a valid ISO week.");
        }

        $this->minWeek = $week;

        return $this;
    }

    public function maxWeek(?string $week): static
    {
        if ($week !== null && ! CalendarUnitFormatter::isValidIsoWeek($week)) {
            throw new InvalidFieldConfigurationException("WeekPicker [{$this->name}] maxWeek [{$week}] is not a valid ISO week.");
        }

        $this->maxWeek = $week;

        return $this;
    }

    public function showDateRange(bool $show = true): static
    {
        $this->showDateRange = $show;

        return $this;
    }

    public function firstDayOfWeek(int $day = 1): static
    {
        if ($day < 0 || $day > 6) {
            throw new InvalidFieldConfigurationException("WeekPicker [{$this->name}] firstDayOfWeek must be between 0 and 6.");
        }

        $this->firstDayOfWeek = $day;

        return $this;
    }

    public function assertValidConfiguration(): void
    {
        if ($this->minWeek !== null && $this->maxWeek !== null && strcmp($this->minWeek, $this->maxWeek) > 0) {
            throw new InvalidFieldConfigurationException(
                "WeekPicker [{$this->name}] minWeek [{$this->minWeek}] cannot be after maxWeek [{$this->maxWeek}]."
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

        if (! in_array('string', $rules, true)) {
            $rules[] = 'string';
        }

        $rules[] = new IsoWeek(
            minWeek: $this->minWeek,
            maxWeek: $this->maxWeek,
        );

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
            'week' => [
                'min' => $this->minWeek,
                'max' => $this->maxWeek,
                'showDateRange' => $this->showDateRange,
                'firstDayOfWeek' => $this->firstDayOfWeek,
            ],
        ];
    }
}
