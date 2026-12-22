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

    /** @var (Closure(FieldContract, Sensitivity, list<PiiCategoryContract>): array<string, mixed>)|null */
    private ?Closure $defaultsResolverCallback = null;

    /** @var array<string, Closure(string): string> */
    private array $customNormalisers = [];

    /** @var (Closure(mixed, mixed, string, list<PiiCategoryContract>): bool)|null */
    private ?Closure $revealAuthorizer = null;

    /**
     * @param  Container|null  $container  Retained for backwards compatibility; collaborators resolve from the active container instance.
     */
    public function __construct(?Container $container = null)
    {
        // Ignore boot-time container capture so collaborators resolve from the active Octane sandbox.
        unset($container);

        foreach (PiiCategory::cases() as $case) {
            $this->categories[$case->key()] = $case;
        }
    }

    /**
     * Register a custom backed enum implementing `PiiCategoryContract`.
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
        $this->defaultsResolverCallback = $callback;

        $container = IlluminateContainer::getInstance();
        if ($container->resolved(PrivacyDefaultsResolver::class)) {
            $this->applyDefaultsResolverHooks($container->make(PrivacyDefaultsResolver::class));
        }

        return $this;
    }

    /**
     * @param  Closure(string): string  $callback
     */
    public function normaliseIdentifierUsing(string $type, Closure $callback): self
    {
        $normalizedType = strtolower(trim($type));
        $this->customNormalisers[$normalizedType] = $callback;

        $container = IlluminateContainer::getInstance();
        if ($container->resolved(SubjectNormalizer::class)) {
            $container->make(SubjectNormalizer::class)->registerNormaliser($normalizedType, $callback);
        }

        return $this;
    }

    /**
     * @param  (Closure(mixed, mixed, string, list<PiiCategoryContract>): bool)|null  $callback
     */
    public function authorizeRevealUsing(?Closure $callback): self
    {
        $this->revealAuthorizer = $callback;

        $container = IlluminateContainer::getInstance();
        if ($container->resolved(RevealService::class)) {
            $this->applyRevealHooks($container->make(RevealService::class));
        }

        return $this;
    }

    /**
     * Replay the singleton-stored defaults resolver hook onto a scoped resolver instance.
     */
    public function applyDefaultsResolverHooks(PrivacyDefaultsResolver $resolver): void
    {
        $resolver->resolveDefaultsUsing($this->defaultsResolverCallback);
    }

    /**
     * Replay singleton-stored custom identifier normalisers onto a scoped normalizer instance.
     */
    public function applyNormalizerHooks(SubjectNormalizer $normalizer): void
    {
        foreach ($this->customNormalisers as $type => $callback) {
            $normalizer->registerNormaliser($type, $callback);
        }
    }

    /**
     * Replay the singleton-stored reveal authorizer hook onto a scoped reveal service instance.
     */
    public function applyRevealHooks(RevealService $reveal): void
    {
        $reveal->authorizeRevealUsing($this->revealAuthorizer);
    }

    public function map(): PrivacyMap
    {
        return new PrivacyMap(IlluminateContainer::getInstance());
    }

    public function defaultsResolver(): PrivacyDefaultsResolver
    {
        $resolver = IlluminateContainer::getInstance()->make(PrivacyDefaultsResolver::class);
        if ($this->defaultsResolverCallback !== null) {
            $this->applyDefaultsResolverHooks($resolver);
        }

        return $resolver;
    }

    public function legalHolds(): LegalHoldService
    {
        return IlluminateContainer::getInstance()->make(LegalHoldService::class);
    }

    public function retention(): RetentionRunner
    {
        return IlluminateContainer::getInstance()->make(RetentionRunner::class);
    }

    public function requests(): DsrService
    {
        return IlluminateContainer::getInstance()->make(DsrService::class);
    }

    public function indexer(): SubjectIndexer
    {
        return IlluminateContainer::getInstance()->make(SubjectIndexer::class);
    }

    public function normalizer(): SubjectNormalizer
    {
        $normalizer = IlluminateContainer::getInstance()->make(SubjectNormalizer::class);
        if ($this->customNormalisers !== []) {
            $this->applyNormalizerHooks($normalizer);
        }

        return $normalizer;
    }

    public function reveal(): RevealService
    {
        $reveal = IlluminateContainer::getInstance()->make(RevealService::class);
        if ($this->revealAuthorizer !== null) {
            $this->applyRevealHooks($reveal);
        }

        return $reveal;
    }
}
