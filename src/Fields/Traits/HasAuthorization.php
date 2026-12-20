<?php

declare(strict_types=1);

namespace Eidos\Forms\Fields\Traits;

use Closure;

trait HasAuthorization
{
    protected Closure|bool $canSeeRule = true;

    protected Closure|bool $canEditRule = true;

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
