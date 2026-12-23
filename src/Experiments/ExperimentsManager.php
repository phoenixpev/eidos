<?php

declare(strict_types=1);

namespace Eidos\Forms\Experiments;

use Closure;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;

final class ExperimentsManager
{
    private readonly Container $container;

    private ?Closure $scopeResolver = null;

    /** @var array<string, array<string, ExperimentDefinition>> */
    private array $definitions = [];

    public function __construct(?Container $container = null)
    {
        $this->container = $container ?? IlluminateContainer::getInstance();
    }

    public function report(string $experimentKey): ExperimentReportBuilder
    {
        return new ExperimentReportBuilder($experimentKey, $this, $this->container);
    }

    public function experimentScopeUsing(?Closure $callback): self
    {
        $this->scopeResolver = $callback;

        return $this;
    }

    public function resolveScope(Request $request): mixed
    {
        if ($this->scopeResolver !== null) {
            return ($this->scopeResolver)($request);
        }

        return $request->user() ?? GuestExperimentScope::fromRequest($request);
    }

    public function registerDefinition(string $formKey, ExperimentDefinition $definition): self
    {
        $this->definitions[$formKey][$definition->key] = $definition;

        return $this;
    }

    public function definition(string $formKey, string $experimentKey): ?ExperimentDefinition
    {
        return $this->definitions[$formKey][$experimentKey] ?? null;
    }

    /**
     * @return array<string, ExperimentDefinition>
     */
    public function definitionsFor(string $formKey): array
    {
        return $this->definitions[$formKey] ?? [];
    }
}
