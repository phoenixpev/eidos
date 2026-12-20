<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

class DatePicker extends AbstractField
{
    protected ?string $minDate = null;

    protected ?string $maxDate = null;

    protected string $format = 'Y-m-d';

    protected ?string $displayFormat = null;

    /** @var list<string> */
    protected array $disabledDates = [];

    protected bool $clearable = true;

    public function getComponent(): string
    {
        return 'date';
    }

    public function minDate(?string $date): static
    {
        $this->minDate = $date;

        return $this;
    }

    public function maxDate(?string $date): static
    {
        $this->maxDate = $date;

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

    /**
     * @param  list<string>  $dates
     */
    public function disabledDates(array $dates): static
    {
        $this->disabledDates = $dates;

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

        if ($this->minDate !== null) {
            $rules[] = "after_or_equal:{$this->minDate}";
        }

        if ($this->maxDate !== null) {
            $rules[] = "before_or_equal:{$this->maxDate}";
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
            'minDate' => $this->minDate,
            'maxDate' => $this->maxDate,
            'format' => $this->format,
            'displayFormat' => $this->displayFormat,
            'disabledDates' => $this->disabledDates,
            'clearable' => $this->clearable,
        ];
    }
}
