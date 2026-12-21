<?php

declare(strict_types=1);

namespace Eidos\Forms\Support;

use Eidos\Forms\Contracts\FeatureFlagResolverContract;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;

final class PennantFeatureFlagResolver implements FeatureFlagResolverContract
{
    private const PENNANT_FEATURE_CLASS = 'Laravel\\Pennant\\Feature';

    public function __construct(
        private readonly ?Container $container = null,
    ) {}

    public function active(string $feature, mixed $scope = null): bool
    {
        if (trim($feature) === '') {
            return false;
        }

        $pennantClass = $this->pennantClass();
        if (class_exists($pennantClass)) {
            return $this->resolveViaPennant($pennantClass, $feature, $scope);
        }

        return $this->resolveFromConfig($feature);
    }

    /**
     * @param  class-string  $pennantClass
     */
    private function resolveViaPennant(string $pennantClass, string $feature, mixed $scope): bool
    {
        if ($scope === null || (is_string($scope) && trim($scope) === '')) {
            $activeCallable = [$pennantClass, 'active'];

            return is_callable($activeCallable) && $activeCallable($feature) === true;
        }

        if (! is_object($scope) && ! is_string($scope) && ! is_int($scope)) {
            return false;
        }

        $forCallable = [$pennantClass, 'for'];
        if (! is_callable($forCallable)) {
            return false;
        }

        $scoped = $forCallable($scope);
        if (! is_object($scoped)) {
            return false;
        }

        $activeCallable = [$scoped, 'active'];

        return is_callable($activeCallable) && $activeCallable($feature) === true;
    }

    private function resolveFromConfig(string $feature): bool
    {
        $flags = $this->readConfig('form-builder.features.flags', []);
        if (! is_array($flags) || ! array_key_exists($feature, $flags)) {
            return false;
        }

        return $flags[$feature] === true;
    }

    private function readConfig(string $key, mixed $default): mixed
    {
        $container = $this->container ?? IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return $default;
        }

        return $container->make('config')->get($key, $default);
    }

    // Returned as plain string so PHPStan does not report class.notFound without laravel/pennant.
    private function pennantClass(): string
    {
        return self::PENNANT_FEATURE_CLASS;
    }
}
