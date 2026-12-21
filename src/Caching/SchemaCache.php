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
        $prefix = $this->resolvePrefix();
        $formClassHash = hash('sha256', $formClass);
        $generation = $this->readGeneration($formClass);

        $digest = hash('sha256', "{$formClassHash}:{$generation}:{$version}:{$locale}:{$driverFingerprint}");

        return "{$prefix}{$digest}";
    }

    public function get(string $formClass, int $version, string $locale, string $driverFingerprint): ?CompiledSchemaBlueprint
    {
        if (! $this->isEnabled()) {
            return null;
        }

        $cacheKey = $this->key($formClass, $version, $locale, $driverFingerprint);
        $store = $this->resolveStore();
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

    public function put(CompiledSchemaBlueprint $blueprint, ?int $ttlSeconds = null): bool
    {
        if (! $this->isEnabled()) {
            return false;
        }

        $payload = $blueprint->toArray();
        if (CompiledSchemaBlueprint::hasForbiddenRuntimeData($payload)) {
            throw new InvalidArgumentException('CompiledSchemaBlueprint cannot contain user-specific or runtime authorization data.');
        }

        $cacheKey = $this->key(
            $blueprint->formClass,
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
    ): CompiledSchemaBlueprint {
        if (! $this->isEnabled()) {
            return $compiler();
        }

        $cached = $this->get($formClass, $version, $locale, $driverFingerprint);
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

        $this->put($compiled, $ttlSeconds);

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
