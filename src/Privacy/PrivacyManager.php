<?php

declare(strict_types=1);

namespace Eidos\Forms\Privacy;

use BackedEnum;
use Closure;
use Eidos\Forms\Contracts\FieldContract;
use Eidos\Forms\Contracts\PiiCategoryContract;
use Eidos\Forms\Contracts\RetainableResourceContract;
use Eidos\Forms\Contracts\SubjectDataResourceContract;
use Eidos\Forms\Enums\PiiCategory;
use Eidos\Forms\Privacy\Dsr\DsrService;
use Eidos\Forms\Privacy\Dsr\SubjectIndexer;
use Eidos\Forms\Privacy\Dsr\SubjectNormalizer;
use Eidos\Forms\Privacy\Masking\RevealService;
use Eidos\Forms\Privacy\Retention\LegalHoldService;
use Eidos\Forms\Privacy\Retention\RetentionRunner;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;

final class PrivacyManager
{
    /** @var array<string, PiiCategoryContract> */
    private array $categories = [];

    /** @var array<string, RetainableResourceContract> */
    private array $retainableResources = [];

    /** @var array<string, SubjectDataResourceContract> */
    private array $subjectResources = [];

    /** @var array<string, Closure(mixed): mixed> */
    private array $anonymisers = [];

    private readonly Container $container;

    public function __construct(?Container $container = null)
    {
        $this->container = $container ?? IlluminateContainer::getInstance();

        foreach (PiiCategory::cases() as $case) {
            $this->categories[$case->key()] = $case;
        }
    }

    /**
     * Register a custom backed enum implementing `PiiCategoryContract`.
     *
     * @param  class-string<BackedEnum&PiiCategoryContract>  $enumClass
     */
    public function registerCategories(string $enumClass): self
    {
        if (! enum_exists($enumClass) || ! is_a($enumClass, BackedEnum::class, true) || ! is_a($enumClass, PiiCategoryContract::class, true)) {
            throw new InvalidArgumentException("Custom PII category class [{$enumClass}] must be a backed enum implementing ".PiiCategoryContract::class.'.');
        }

        foreach ($enumClass::cases() as $case) {
            $this->categories[$case->key()] = $case;
        }

        return $this;
    }

    public function resolveCategory(string $key): PiiCategoryContract
    {
        $normalized = trim($key);
        if (isset($this->categories[$normalized])) {
            return $this->categories[$normalized];
        }

        throw new InvalidArgumentException("Unknown PII category [{$key}]. Register custom category enums via Privacy::registerCategories().");
    }

    /**
     * @return array<string, PiiCategoryContract>
     */
    public function categories(): array
    {
        return $this->categories;
    }

    public function registerResource(RetainableResourceContract|SubjectDataResourceContract $resource): self
    {
        if ($resource instanceof RetainableResourceContract) {
            $this->retainableResources[$resource->name()] = $resource;
        }

        if ($resource instanceof SubjectDataResourceContract) {
            $this->subjectResources[$resource->name()] = $resource;
        }

        return $this;
    }

    /**
     * @return array<string, RetainableResourceContract>
     */
    public function retainableResources(): array
    {
        return $this->retainableResources;
    }

    public function retainableResource(string $name): ?RetainableResourceContract
    {
        return $this->retainableResources[$name] ?? null;
    }

    /**
     * @return array<string, SubjectDataResourceContract>
     */
    public function subjectResources(): array
    {
        return $this->subjectResources;
    }

    public function subjectResource(string $name): ?SubjectDataResourceContract
    {
        return $this->subjectResources[$name] ?? null;
    }

    /**
     * @param  Closure(mixed): mixed  $callback
     */
    public function anonymiseUsing(PiiCategoryContract $category, Closure $callback): self
    {
        $this->anonymisers[$category->key()] = $callback;

        return $this;
    }

    /**
     * @return (Closure(mixed): mixed)|null
     */
    public function getAnonymiserForCategory(PiiCategoryContract|string $category): ?Closure
    {
        $key = $category instanceof PiiCategoryContract ? $category->key() : $category;

        return $this->anonymisers[$key] ?? null;
    }

    /**
     * @param  (Closure(FieldContract, Sensitivity, list<PiiCategoryContract>): array<string, mixed>)|null  $callback
     */
    public function resolveDefaultsUsing(?Closure $callback): self
    {
        $this->defaultsResolver()->resolveDefaultsUsing($callback);

        return $this;
    }

    /**
     * @param  Closure(string): string  $callback
     */
    public function normaliseIdentifierUsing(string $type, Closure $callback): self
    {
        $this->normalizer()->registerNormaliser($type, $callback);

        return $this;
    }

    /**
     * @param  (Closure(mixed, mixed, string, list<PiiCategoryContract>): bool)|null  $callback
     */
    public function authorizeRevealUsing(?Closure $callback): self
    {
        $this->reveal()->authorizeRevealUsing($callback);

        return $this;
    }

    public function map(): PrivacyMap
    {
        return new PrivacyMap($this->container);
    }

    public function defaultsResolver(): PrivacyDefaultsResolver
    {
        return $this->container->make(PrivacyDefaultsResolver::class);
    }

    public function legalHolds(): LegalHoldService
    {
        return $this->container->make(LegalHoldService::class);
    }

    public function retention(): RetentionRunner
    {
        return $this->container->make(RetentionRunner::class);
    }

    public function requests(): DsrService
    {
        return $this->container->make(DsrService::class);
    }

    public function indexer(): SubjectIndexer
    {
        return $this->container->make(SubjectIndexer::class);
    }

    public function normalizer(): SubjectNormalizer
    {
        return $this->container->make(SubjectNormalizer::class);
    }

    public function reveal(): RevealService
    {
        return $this->container->make(RevealService::class);
    }
}
