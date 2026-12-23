<?php

declare(strict_types=1);

namespace Eidos\Forms\Rector\Rules;

/**
 * Pure rule specification for simplifying `->canSee(fn ($u) => $u->can('ability'))`
 * into an ability string descriptor.
 */
final class ClosureCanSeeToAbilityRule
{
    /** @var list<string> */
    public const array TARGET_METHODS = ['canSee', 'canEdit'];

    public function isTargetMethod(string $methodName): bool
    {
        return in_array($methodName, self::TARGET_METHODS, true);
    }
}
