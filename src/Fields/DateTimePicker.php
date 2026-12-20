<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

class DateTimePicker extends AbstractField
{
    protected ?string $minDateTime = null;

    protected ?string $maxDateTime = null;

    protected string $format = 'Y-m-d\TH:i';

    protected ?string $displayFormat = null;

    protected bool $use24Hour = true;

    protected int $step = 60;

    protected bool $clearable = true;

    public function getComponent(): string
    {
        return 'datetime';
    }

    public function minDateTime(?string $dateTime): static
    {
        $this->minDateTime = $dateTime;

        return $this;
    }

    public function maxDateTime(?string $dateTime): static
    {
        $this->maxDateTime = $dateTime;

        return $this;
    }

    public function format(string $format): static
    {
        $this->format = $format;

        return $this;
    }

    public function getFormat(): string
    {
        return $this->format;
    }

    public function displayFormat(?string $format): static
    {
        $this->displayFormat = $format;

        return $this;
    }

    public function use24Hour(bool $use24Hour = true): static
    {
        $this->use24Hour = $use24Hour;

        return $this;
    }

    public function step(int $seconds): static
    {
        $this->step = max(1, $seconds);

        return $this;
    }

    public function clearable(bool $clearable = true): static
    {
        $this->clearable = $clearable;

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

        if (! in_array('date', $rules, true)) {
            $rules[] = 'date';
        }

        if ($this->minDateTime !== null) {
            $rules[] = "after_or_equal:{$this->minDateTime}";
        }

        if ($this->maxDateTime !== null) {
            $rules[] = "before_or_equal:{$this->maxDateTime}";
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
            'minDateTime' => $this->minDateTime,
            'maxDateTime' => $this->maxDateTime,
            'format' => $this->format,
            'displayFormat' => $this->displayFormat,
            'use24Hour' => $this->use24Hour,
            'step' => $this->step,
            'clearable' => $this->clearable,
            'timezone' => $this->timezone,
        ];
    }
}
