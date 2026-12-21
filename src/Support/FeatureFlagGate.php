<?php

declare(strict_types=1);

namespace Eidos\Forms\Support;

use Eidos\Forms\Contracts\FeatureFlagResolverContract;

final class FeatureFlagGate
{
    public function __construct(
        private readonly FeatureFlagResolverContract $resolver,
    ) {}

    /**
     * Evaluate whether a node or action is allowed under the given feature flag(s).
     *
     * For arrays, ALL features must be active. When `$negated` is true (`unlessFeature`),
     * the match result is negated. Passing `null` or `[]` applies no feature restriction.
     *
     * @param  string|array<array-key, mixed>|null  $feature
     */
    public function allows(string|array|null $feature, bool $negated = false, mixed $scope = null): bool
    {
        if ($feature === null || $feature === []) {
            return true;
        }

        $features = is_string($feature) ? [$feature] : $feature;
        $allActive = true;

        foreach ($features as $name) {
            if (! is_string($name) || trim($name) === '') {
                $allActive = false;
                break;
            }

            if (! $this->resolver->active($name, $scope)) {
                $allActive = false;
                break;
            }
        }

        return $negated ? ! $allActive : $allActive;
    }
}
