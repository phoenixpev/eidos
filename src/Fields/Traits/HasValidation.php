<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields\Traits;

use Eidos\Forms\Enums\ErrorDisplayStrategy;
use Eidos\Forms\Enums\ErrorPlacement;
use Eidos\Forms\Enums\ValidationMode;

trait HasValidation
{
    protected bool $required = false;

    /** @var list<mixed> */
    protected array $rules = [];

    /** @var array<string, string> */
    protected array $validationMessages = [];

    protected ?string $validationAttribute = null;

    protected bool $bail = false;

    protected bool $forceAllRules = false;

    protected ?ValidationMode $validateOn = null;

    protected ?int $validationDebounceMs = null;

    protected ?ErrorDisplayStrategy $errorDisplayStrategy = null;

    protected ?ErrorPlacement $errorPlacement = null;

    public function required(bool $required = true): static
    {
        $this->required = $required;

        return $this;
    }

    public function nullable(): static
    {
        return $this->rule('nullable');
    }

    /**
     * @param string|list<mixed> $rules
     */
    public function rules(string|array $rules): static
    {
        $parsed = is_string($rules)
            ? array_values(array_filter(explode('|', $rules), static fn (string $rule): bool => $rule !== ''))
            : $rules;

        foreach ($parsed as $rule) {
            $this->rule($rule);
        }

        return $this;
    }

    public function rule(mixed $rule): static
    {
        if (is_string($rule) && in_array($rule, $this->rules, true)) {
            return $this;
        }

        $this->rules[] = $rule;

        return $this;
    }

    /**
     * @param array<string, mixed> $state
     * @return list<mixed>
     */
    public function getRules(array $state): array
    {
        $compiled = $this->rules;

        if ($this->required && ! in_array('required', $compiled, true)) {
            array_unshift($compiled, 'required');
        }

        return array_values($compiled);
    }

    /**
     * @param array<string, string> $messages
     */
    public function messages(array $messages): static
    {
        foreach ($messages as $rule => $message) {
            $this->validationMessages[$rule] = $message;
        }

        return $this;
    }

    /**
     * @param array<string, string> $messages
     */
    public function validationMessages(array $messages): static
    {
        return $this->messages($messages);
    }

    /**
     * @return array<string, string>
     */
    public function getValidationMessages(): array
    {
        return $this->validationMessages;
    }

    public function validationAttribute(?string $attribute): static
    {
        $this->validationAttribute = $attribute;

        return $this;
    }

    public function getValidationAttribute(): ?string
    {
        return $this->validationAttribute;
    }

    public function bail(bool $bail = true): static
    {
        $this->bail = $bail;

        return $this;
    }

    public function shouldBail(): bool
    {
        return $this->bail;
    }

    public function forceAllRules(bool $force = true): static
    {
        $this->forceAllRules = $force;

        return $this;
    }

    public function shouldForceAllRules(): bool
    {
        return $this->forceAllRules;
    }

    public function validateOn(ValidationMode|string|null $mode): static
    {
        $this->validateOn = is_string($mode) ? ValidationMode::from($mode) : $mode;

        return $this;
    }

    public function getValidateOn(): ?ValidationMode
    {
        return $this->validateOn;
    }

    public function validationDebounce(?int $ms): static
    {
        $this->validationDebounceMs = $ms !== null ? max(0, $ms) : null;

        return $this;
    }

    public function getValidationDebounceMs(): ?int
    {
        return $this->validationDebounceMs;
    }

    public function errorDisplay(
        ErrorDisplayStrategy|string $strategy,
        ErrorPlacement|string $placement = ErrorPlacement::Inline,
    ): static {
        $this->errorDisplayStrategy = is_string($strategy)
            ? ErrorDisplayStrategy::from($strategy)
            : $strategy;
        $this->errorPlacement = is_string($placement)
            ? ErrorPlacement::from($placement)
            : $placement;

        return $this;
    }

    /**
     * @return array{strategy: string, placement: string}|null
     */
    public function getErrorDisplay(): ?array
    {
        if ($this->errorDisplayStrategy === null && $this->errorPlacement === null) {
            return null;
        }

        return [
            'strategy' => ($this->errorDisplayStrategy ?? ErrorDisplayStrategy::First)->value,
            'placement' => ($this->errorPlacement ?? ErrorPlacement::Inline)->value,
        ];
    }
}
