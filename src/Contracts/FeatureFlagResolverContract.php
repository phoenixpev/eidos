<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

interface FeatureFlagResolverContract
{
    /**
     * Determine whether the named feature flag is active for the optional scope (user, tenant, or null).
     */
    public function active(string $feature, mixed $scope = null): bool;
}
