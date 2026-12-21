<?php

declare(strict_types=1);

namespace Eidos\Forms\Caching;

use Closure;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Octane-safe cache wrapper storing only static CompiledSchemaBlueprint entries.
 */
final class SchemaCache
{
    public const DEFAULT_TTL = 3600;

    public const DEFAULT_PREFIX = 'fb:schema:';

    public function __construct(
        private readonly CacheFactory $cacheFactory,
        private readonly ?ConfigRepository $config = null,
        private readonly ?bool $enabled = null,
        private readonly ?string $store = null,
        private readonly ?int $ttl = null,
        private readonly ?string $prefix = null,
    ) {}

    public function isEnabled(): bool
    {
        if ($this->enabled !== null) {
            return $this->enabled;
        }

        return $this->config?->get('form-builder.cache.enabled', false) === true;
    }

    public function key(string $formClass, int $version, string $locale, string $driverFingerprint): string
    {
        return $this->keyWithGeneration(
            $formClass,
            $this->readGeneration($formClass),
            $version,
            $locale,
            $driverFingerprint,
        );
    }

    public function get(string $formClass, int $version, string $locale, string $driverFingerprint): ?CompiledSchemaBlueprint
    {
        if (! $this->isEnabled()) {
            return null;
        }

        $store = $this->resolveStore();
        $cacheKey = $this->key($formClass, $version, $locale, $driverFingerprint);

        return $this->readEntry($store, $cacheKey, $formClass, $version, $locale, $driverFingerprint);
    }

    public function put(
        CompiledSchemaBlueprint $blueprint,
        ?int $ttlSeconds = null,
        ?string $generation = null,
        bool $forceEnabled = false,
    ): bool {
        if (! $forceEnabled && ! $this->isEnabled()) {
            return false;
        }

        $payload = $blueprint->toArray();
        if (CompiledSchemaBlueprint::hasForbiddenRuntimeData($payload)) {
            throw new InvalidArgumentException('CompiledSchemaBlueprint cannot contain user-specific or runtime authorization data.');
        }

        $resolvedGeneration = $generation ?? $this->readGeneration($blueprint->formClass);
        $cacheKey = $this->keyWithGeneration(
            $blueprint->formClass,
            $resolvedGeneration,
            $blueprint->version,
            $blueprint->locale,
            $blueprint->driverFingerprint,
        );

        $ttl = max(1, $ttlSeconds ?? $this->resolveTtl());

        return $this->resolveStore()->put($cacheKey, $payload, $ttl);
    }

    /**
     * @param  Closure(): CompiledSchemaBlueprint  $compiler
     */
    public function remember(
        string $formClass,
        int $version,
        string $locale,
        string $driverFingerprint,
        Closure $compiler,
        ?int $ttlSeconds = null,
        bool $forceEnabled = false,
    ): CompiledSchemaBlueprint {
        if (! $forceEnabled && ! $this->isEnabled()) {
            return $compiler();
        }

        // Capture generation once before compiling to avoid a 3rd cache GET and prevent writing stale output under a newer generation.
        $generation = $this->readGeneration($formClass);
        $store = $this->resolveStore();
        $cacheKey = $this->keyWithGeneration($formClass, $generation, $version, $locale, $driverFingerprint);

        $cached = $this->readEntry($store, $cacheKey, $formClass, $version, $locale, $driverFingerprint);
        if ($cached !== null) {
            return $cached;
        }

        $compiled = $compiler();

        if (
            $compiled->formClass !== $formClass
            || $compiled->version !== $version
            || $compiled->locale !== $locale
            || $compiled->driverFingerprint !== $driverFingerprint
        ) {
            throw new InvalidArgumentException('Compiled schema blueprint metadata does not match requested cache coordinates.');
        }

        $this->put($compiled, $ttlSeconds, $generation, $forceEnabled);

        return $compiled;
    }

    public function forget(string $formClass, int $version, string $locale, string $driverFingerprint): bool
    {
        return $this->resolveStore()->forget(
            $this->key($formClass, $version, $locale, $driverFingerprint),
        );
    }

    /**
     * Invalidate all cached versions, locales, and driver fingerprints for a form class across all cache stores.
     */
    public function invalidateForm(string $formClass): void
    {
        $this->resolveStore()->forever(
            $this->generationKey($formClass),
            Str::uuid()->toString(),
        );
    }

    private function keyWithGeneration(
        string $formClass,
        string $generation,
        int $version,
        string $locale,
        string $driverFingerprint,
    ): string {
        $prefix = $this->resolvePrefix();
        $formClassHash = hash('sha256', $formClass);
        $digest = hash('sha256', "{$formClassHash}:{$generation}:{$version}:{$locale}:{$driverFingerprint}");

        return "{$prefix}{$digest}";
    }

    private function readEntry(
        CacheRepository $store,
        string $cacheKey,
        string $formClass,
        int $version,
        string $locale,
        string $driverFingerprint,
    ): ?CompiledSchemaBlueprint {
        $raw = $store->get($cacheKey);
        if ($raw === null) {
            return null;
        }

        $blueprint = $this->hydrateBlueprint($raw);
        if (
            $blueprint === null
            || $blueprint->formClass !== $formClass
            || $blueprint->version !== $version
            || $blueprint->locale !== $locale
            || $blueprint->driverFingerprint !== $driverFingerprint
        ) {
            $store->forget($cacheKey);

            return null;
        }

        return $blueprint;
    }

    private function hydrateBlueprint(mixed $raw): ?CompiledSchemaBlueprint
    {
        if ($raw instanceof CompiledSchemaBlueprint) {
            return CompiledSchemaBlueprint::hasForbiddenRuntimeData($raw->toArray())
                ? null
                : $raw;
        }

        if (is_array($raw)) {
            return CompiledSchemaBlueprint::fromArray($raw);
        }

        return null;
    }

    private function readGeneration(string $formClass): string
    {
        $generation = $this->resolveStore()->get($this->generationKey($formClass));

        return is_string($generation) && $generation !== '' ? $generation : '0';
    }

    private function generationKey(string $formClass): string
    {
        return $this->resolvePrefix().'gen:'.hash('sha256', $formClass);
    }

    private function resolveStore(): CacheRepository
    {
        $storeName = $this->store;
        if ($storeName === null) {
            $configured = $this->config?->get('form-builder.cache.store');
            $storeName = is_string($configured) && $configured !== '' ? $configured : null;
        }

        return $this->cacheFactory->store($storeName);
    }

    private function resolveTtl(): int
    {
        if ($this->ttl !== null) {
            return max(1, $this->ttl);
        }

        $configured = $this->config?->get('form-builder.cache.ttl', self::DEFAULT_TTL);

        if (is_int($configured) && $configured > 0) {
            return $configured;
        }

        if (is_numeric($configured) && (int) $configured > 0) {
            return (int) $configured;
        }

        return self::DEFAULT_TTL;
    }

    private function resolvePrefix(): string
    {
        if ($this->prefix !== null) {
            return $this->prefix;
        }

        $configured = $this->config?->get('form-builder.cache.prefix', self::DEFAULT_PREFIX);

        return is_string($configured) ? $configured : self::DEFAULT_PREFIX;
    }
}
