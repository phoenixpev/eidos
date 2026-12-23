<?php

declare(strict_types=1);

namespace Eidos\Forms\Analytics;

use Closure;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;

final class AnalyticsManager
{
    private readonly Container $container;

    private ?Closure $consentResolver = null;

    public function __construct(?Container $container = null)
    {
        $this->container = $container ?? IlluminateContainer::getInstance();
    }

    public function for(string $formClassOrKey): AnalyticsQueryBuilder
    {
        return new AnalyticsQueryBuilder($formClassOrKey, $this->container);
    }

    public function aggregator(): AnalyticsAggregator
    {
        return $this->container->bound(AnalyticsAggregator::class)
            ? $this->container->make(AnalyticsAggregator::class)
            : new AnalyticsAggregator(container: $this->container);
    }

    public function consentUsing(?Closure $callback): self
    {
        $this->consentResolver = $callback;

        return $this;
    }

    public function hasConsent(Request $request): bool
    {
        if (! $this->isEnabled()) {
            return false;
        }

        $requireConsent = $this->resolveConfig()?->get('form-builder.analytics.require_consent', true) !== false;
        if (! $requireConsent) {
            return true;
        }

        if ($this->consentResolver === null) {
            return false;
        }

        return ($this->consentResolver)($request) === true;
    }

    public function isEnabled(): bool
    {
        return $this->resolveConfig()?->get('form-builder.analytics.enabled', false) === true;
    }

    private function resolveConfig(): ?ConfigRepository
    {
        if (! $this->container->bound('config')) {
            return null;
        }

        $config = $this->container->make('config');

        return $config instanceof ConfigRepository ? $config : null;
    }
}
