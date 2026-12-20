<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

class TimePicker extends AbstractField
{
    protected ?string $minTime = null;

    protected ?string $maxTime = null;

    protected int $step = 60;

    protected bool $use24Hour = true;

    protected string $format = 'H:i';

    protected bool $clearable = true;

    public function getComponent(): string
    {
        return 'time';
    }

    public function minTime(?string $time): static
    {
        $this->minTime = $time;

        return $this;
    }

    public function maxTime(?string $time): static
    {
        $this->maxTime = $time;

        return $this;
    }

    public function step(int $seconds): static
    {
        $this->step = max(1, $seconds);

        return $this;
    }

    public function use24Hour(bool $use24Hour = true): static
    {
        $this->use24Hour = $use24Hour;

        return $this;
    }

    public function format(string $format): static
    {
        $this->format = $format;

        return $this;
    }

    public function clearable(bool $clearable = true): static
    {
        $this->clearable = $clearable;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    protected function getComponentProps(array $context = []): array
    {
        return [
            'minTime' => $this->minTime,
            'maxTime' => $this->maxTime,
            'step' => $this->step,
            'use24Hour' => $this->use24Hour,
            'format' => $this->format,
            'clearable' => $this->clearable,
        ];
    }
}
