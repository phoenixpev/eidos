<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

class DateRangePicker extends AbstractField
{
    /** @var list<array{label: string, start: string, end: string}|string> */
    protected array $presets = [];

    protected ?int $maxSpanDays = null;

    protected ?string $minDate = null;

    protected ?string $maxDate = null;

    protected string $format = 'Y-m-d';

    protected ?string $displayFormat = null;

    protected bool $clearable = true;

    /** @var array{start: string, end: string}|null */
    protected ?array $mappedKeys = null;

    public function getComponent(): string
    {
        return 'date-range';
    }

    /**
     * @param  list<array{label: string, start: string, end: string}|string>  $presets
     */
    public function presets(array $presets): static
    {
        $this->presets = $presets;

        return $this;
    }

    public function maxSpanDays(?int $days): static
    {
        $this->maxSpanDays = $days !== null ? max(1, $days) : null;

        return $this;
    }

    public function getMaxSpanDays(): ?int
    {
        return $this->maxSpanDays;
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

    public function clearable(bool $clearable = true): static
    {
        $this->clearable = $clearable;

        return $this;
    }

    public function mapTo(string $startKey, string $endKey): static
    {
        $this->mappedKeys = [
            'start' => $startKey,
            'end' => $endKey,
        ];

        return $this;
    }

    /**
     * @return array{start: string, end: string}|null
     */
    public function getMappedKeys(): ?array
    {
        return $this->mappedKeys;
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

        return $rules;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    protected function getComponentProps(array $context = []): array
    {
        return [
            'presets' => $this->presets,
            'maxSpanDays' => $this->maxSpanDays,
            'minDate' => $this->minDate,
            'maxDate' => $this->maxDate,
            'format' => $this->format,
            'displayFormat' => $this->displayFormat,
            'clearable' => $this->clearable,
        ];
    }
}
