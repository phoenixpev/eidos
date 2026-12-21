<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields\Traits;

use Closure;

trait HasAuthorization
{
    protected Closure|bool $canSeeRule = true;

    protected Closure|bool $canEditRule = true;

    /** @var string|list<string>|null */
    protected string|array|null $featureFlag = null;

    protected bool $featureFlagNegated = false;

    public function canSee(Closure|bool $condition): static
    {
        $this->canSeeRule = $condition;

        return $this;
    }

    public function canEdit(Closure|bool $condition): static
    {
        $this->canEditRule = $condition;

        return $this;
    }

    /**
     * @param  string|array<array-key, string>  $feature
     */
    public function whenFeature(string|array $feature): static
    {
        $this->featureFlag = is_array($feature) ? array_values($feature) : $feature;
        $this->featureFlagNegated = false;

        return $this;
    }

    /**
     * @param  string|array<array-key, string>  $feature
     */
    public function unlessFeature(string|array $feature): static
    {
        $this->featureFlag = is_array($feature) ? array_values($feature) : $feature;
        $this->featureFlagNegated = true;

        return $this;
    }

    /**
     * @return string|list<string>|null
     */
    public function getFeatureFlag(): string|array|null
    {
        return $this->featureFlag;
    }

    public function isFeatureFlagNegated(): bool
    {
        return $this->featureFlagNegated;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function canBeSeen(array $context = []): bool
    {
        if ($this->canSeeRule instanceof Closure) {
            return (bool) ($this->canSeeRule)($context);
        }

        return $this->canSeeRule;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function canBeEdited(array $context = []): bool
    {
        if ($this->canEditRule instanceof Closure) {
            return (bool) ($this->canEditRule)($context);
        }

        return $this->canEditRule;
    }
}
