<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

class PasswordInput extends AbstractField
{
    protected bool $revealable = true;

    protected bool $showStrengthMeter = false;

    protected ?int $minLength = null;

    protected ?int $maxLength = null;

    protected ?string $autocomplete = 'current-password';

    public function __construct(string $name)
    {
        parent::__construct($name);

        $this->excludeFromAutosave(true)
            ->excludeFromDrafts(true)
            ->redacted(true)
            ->sensitive(true);
    }

    public function getComponent(): string
    {
        return 'password';
    }

    public function revealable(bool $revealable = true): static
    {
        $this->revealable = $revealable;

        return $this;
    }

    public function isRevealable(): bool
    {
        return $this->revealable;
    }

    public function showStrengthMeter(bool $show = true): static
    {
        $this->showStrengthMeter = $show;

        return $this;
    }

    public function showsStrengthMeter(): bool
    {
        return $this->showStrengthMeter;
    }

    public function minLength(?int $length): static
    {
        $this->minLength = $length !== null ? max(0, $length) : null;

        return $this;
    }

    public function maxLength(?int $length): static
    {
        $this->maxLength = $length !== null ? max(0, $length) : null;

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

        if ($this->shouldPrependNullable($rules, $state)) {
            array_unshift($rules, 'nullable');
        }

        if (! in_array('string', $rules, true)) {
            $rules[] = 'string';
        }

        if ($this->minLength !== null) {
            $rules[] = "min:{$this->minLength}";
        }

        if ($this->maxLength !== null) {
            $rules[] = "max:{$this->maxLength}";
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
            'revealable' => $this->revealable,
            'showStrengthMeter' => $this->showStrengthMeter,
            'minLength' => $this->minLength,
            'maxLength' => $this->maxLength,
            'autocomplete' => $this->autocomplete,
        ];
    }
}
