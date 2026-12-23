<?php

declare(strict_types=1);

namespace Eidos\Forms\Experiments;

use Eidos\Forms\Events\Observability\ExperimentVariantResolved;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Resolves experiment variants once per render via optional Laravel Pennant (`Feature::for($scope)->value($feature)`).
 * Unknown values fall back to `control` and log a warning containing only the experiment key (zero identifiers).
 */
final class ExperimentResolver
{
    private const PENNANT_FEATURE_CLASS = 'Laravel\\Pennant\\Feature';

    private readonly Container $container;

    public function __construct(?Container $container = null)
    {
        $this->container = $container ?? IlluminateContainer::getInstance();
    }

    public function resolve(ExperimentDefinition $definition, mixed $scope): string
    {
        if (! $this->isEnabled()) {
            return $definition->controlVariant();
        }

        $raw = $this->resolveViaPennant($definition->feature, $scope);
        $variant = $this->normalizeVariant($definition, $raw);
        $scopeType = $this->classifyScopeType($scope);

        $this->dispatchResolved($definition->key, $variant, $scopeType);

        return $variant;
    }

    /**
     * @param  list<ExperimentDefinition>  $definitions
     */
    public function resolveAll(array $definitions, mixed $scope): ExperimentContext
    {
        $enabled = $this->isEnabled();
        $resolved = [];
        foreach ($definitions as $definition) {
            $resolved[$definition->key] = $enabled
                ? $this->resolve($definition, $scope)
                : $definition->controlVariant();
        }

        return new ExperimentContext($resolved);
    }

    private function isEnabled(): bool
    {
        return $this->resolveConfig()?->get('form-builder.experiments.enabled', false) === true;
    }

    private function resolveViaPennant(string $feature, mixed $scope): mixed
    {
        $pennantClass = self::PENNANT_FEATURE_CLASS;
        if (! class_exists($pennantClass)) {
            return null;
        }

        try {
            if ($scope === null || (is_string($scope) && trim($scope) === '')) {
                $callable = [$pennantClass, 'value'];

                return is_callable($callable) ? $callable($feature) : null;
            }

            $forCallable = [$pennantClass, 'for'];
            if (! is_callable($forCallable)) {
                return null;
            }

            $scoped = $forCallable($scope);
            if (! is_object($scoped)) {
                return null;
            }

            $valueCallable = [$scoped, 'value'];

            return is_callable($valueCallable) ? $valueCallable($feature) : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function normalizeVariant(ExperimentDefinition $definition, mixed $raw): string
    {
        $control = $definition->controlVariant();

        if ($raw === null || $raw === false) {
            return $control;
        }

        if ($raw === true) {
            return $definition->variants[1] ?? $control;
        }

        if (is_string($raw)) {
            $trimmed = trim($raw);
            if ($definition->isKnownVariant($trimmed)) {
                return $trimmed;
            }

            $this->logUnknownVariant($definition->key);

            return $control;
        }

        $this->logUnknownVariant($definition->key);

        return $control;
    }

    /**
     * @return 'user'|'guest'|'session'
     */
    private function classifyScopeType(mixed $scope): string
    {
        if ($scope instanceof GuestExperimentScope) {
            return $scope->scopeType;
        }

        if ($scope instanceof Authenticatable) {
            return 'user';
        }

        return 'guest';
    }

    private function logUnknownVariant(string $experimentKey): void
    {
        try {
            if (! $this->container->bound('log')) {
                return;
            }

            Log::warning('Experiment resolved an unknown variant; falling back to control.', [
                'experiment_key' => $experimentKey,
            ]);
        } catch (Throwable) {
            // Never fail render on logging errors.
        }
    }

    /**
     * @param  'user'|'guest'|'session'  $scopeType
     */
    private function dispatchResolved(string $key, string $variant, string $scopeType): void
    {
        $config = $this->resolveConfig();
        if ($config !== null && $config->get('form-builder.observability.events', true) !== true) {
            return;
        }

        if (! $this->container->bound('events')) {
            return;
        }

        $this->container->make('events')->dispatch(new ExperimentVariantResolved($key, $variant, $scopeType));
    }

    private function resolveConfig(): ?ConfigRepository
    {
        if (! $this->container->bound('config')) {
            return null;
        }

        return $this->container->make('config');
    }
}
