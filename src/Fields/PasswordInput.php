<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields;

use Eidos\Forms\Privacy\Masking\RevealReason;

class PasswordInput extends AbstractField
{
    protected ?bool $revealable = true;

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

    public function revealable(
        bool|string|null $ability = true,
        RevealReason|string|null $reason = null,
        ?int $remaskAfter = null,
    ): static {
        if (is_bool($ability) && $reason === null && $remaskAfter === null) {
            $this->revealable = $ability;
            $this->markExplicitPrivacyAttribute('revealable');

            return $this;
        }

        return parent::revealable($ability, $reason, $remaskAfter);
    }

    public function isRevealable(): bool
    {
        return $this->revealable ?? true;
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
            'revealable' => $this->isRevealable(),
            'showStrengthMeter' => $this->showStrengthMeter,
            'minLength' => $this->minLength,
            'maxLength' => $this->maxLength,
            'autocomplete' => $this->autocomplete,
        ];
    }
}
