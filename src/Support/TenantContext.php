<?php

declare(strict_types=1);

namespace Eidos\Forms\Support;

use Eidos\Forms\Contracts\TenantResolverContract;
use Eidos\Forms\Exceptions\InvalidTenantContextException;
use Eidos\Forms\FormBuilderRegistry;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;

final class TenantContext
{
    public const MAX_LENGTH = 64;

    private const ALLOWED_PATTERN = '/\A[A-Za-z0-9][A-Za-z0-9:._-]{0,63}\z/';

    private readonly Container $container;

    public function __construct(?Container $container = null)
    {
        $this->container = $container ?? IlluminateContainer::getInstance();
    }

    /**
     * Resolve and validate the active tenant identifier for the given request/context.
     *
     * Precedence:
     * 1. Runtime closure registered via FormBuilder::resolveTenantUsing(...)
     * 2. TenantResolverContract container binding or config('form-builder.tenancy.resolver')
     * 3. null (single-tenant mode)
     *
     * @throws InvalidTenantContextException
     */
    public function resolve(?Request $request = null, bool $enforceStrict = true): int|string|null
    {
        $request ??= $this->resolveCurrentRequest();
        $configured = false;
        $raw = null;

        $callback = $this->resolveRegistryCallback();
        if ($callback !== null) {
            $configured = true;
            $raw = $callback($request);
        } else {
            $resolver = $this->resolveContractResolver();
            $configured = ! ($resolver instanceof NullTenantResolver);
            $raw = $resolver->resolve($request);
        }

        if ($raw !== null && ! is_int($raw) && ! is_string($raw)) {
            throw new InvalidTenantContextException('The resolved tenant identifier must be an integer, string, or null.');
        }

        $normalized = self::normalize($raw);
        if ($normalized === null) {
            if ($enforceStrict && $configured && $this->isStrict()) {
                throw new InvalidTenantContextException('A valid tenant context is required for this form.');
            }

            return null;
        }

        return is_int($raw) ? $raw : $normalized;
    }

    /**
     * Resolve and normalize the active tenant identifier to a string or null.
     *
     * @throws InvalidTenantContextException
     */
    public function resolveNormalized(?Request $request = null, bool $enforceStrict = true): ?string
    {
        $resolved = $this->resolve($request, $enforceStrict);

        return $resolved !== null ? (string) $resolved : null;
    }

    public function isStrict(): bool
    {
        return $this->readConfig('form-builder.tenancy.strict', false) === true;
    }

    public function allowStatelessSignedPreviews(): bool
    {
        return $this->readConfig('form-builder.tenancy.allow_stateless_signed_previews', false) === true;
    }

    /**
     * Normalize a tenant identifier (`""` / whitespace -> `null`), enforcing `^[A-Za-z0-9][A-Za-z0-9:._-]{0,63}$` without `..` or control characters.
     *
     * @throws InvalidTenantContextException
     */
    public static function normalize(int|string|null $tenantId): ?string
    {
        if ($tenantId === null) {
            return null;
        }

        if (is_int($tenantId)) {
            $tenantId = (string) $tenantId;
        }

        if (preg_match('/[\x00-\x1F\x7F]/', $tenantId) === 1) {
            throw new InvalidTenantContextException('The tenant identifier contains invalid control characters.');
        }

        $trimmed = trim($tenantId);
        if ($trimmed === '') {
            return null;
        }

        if (strlen($trimmed) > self::MAX_LENGTH) {
            throw new InvalidTenantContextException('The tenant identifier must not exceed '.self::MAX_LENGTH.' characters.');
        }

        if (str_contains($trimmed, '..') || preg_match(self::ALLOWED_PATTERN, $trimmed) !== 1) {
            throw new InvalidTenantContextException('The tenant identifier contains invalid characters.');
        }

        return $trimmed;
    }

    /**
     * Return a traversal-safe hashed path segment (`t_{sha256_24}`) for tenant-scoped temp uploads, or null in single-tenant mode.
     *
     * @throws InvalidTenantContextException
     */
    public static function pathSegment(int|string|null $tenantId): ?string
    {
        $normalized = self::normalize($tenantId);
        if ($normalized === null) {
            return null;
        }

        return 't_'.substr(hash('sha256', $normalized), 0, 24);
    }

    /**
     * Return an opaque HMAC-derived scope key for browser local/session autosave storage, or null in single-tenant mode.
     *
     * @throws InvalidTenantContextException
     */
    public static function browserStorageScope(int|string|null $tenantId): ?string
    {
        $normalized = self::normalize($tenantId);
        if ($normalized === null) {
            return null;
        }

        $signingKey = self::resolveAppKey();

        return substr(hash_hmac('sha256', $normalized, $signingKey), 0, 16);
    }

    private function resolveRegistryCallback(): ?\Closure
    {
        if (! $this->container->bound(FormBuilderRegistry::class)) {
            return null;
        }

        return $this->container->make(FormBuilderRegistry::class)->getTenantResolverCallback();
    }

    private function resolveContractResolver(): TenantResolverContract
    {
        if ($this->container->bound(TenantResolverContract::class)) {
            return $this->container->make(TenantResolverContract::class);
        }

        $resolverClass = $this->readConfig('form-builder.tenancy.resolver', NullTenantResolver::class);
        if ($resolverClass === null || $resolverClass === '') {
            return new NullTenantResolver;
        }

        if (! is_string($resolverClass) || ! class_exists($resolverClass) || ! is_a($resolverClass, TenantResolverContract::class, true)) {
            throw new \InvalidArgumentException('Configured form-builder.tenancy.resolver must be a class-string implementing '.TenantResolverContract::class.'.');
        }

        $resolver = $this->container->make($resolverClass);
        if (! $resolver instanceof TenantResolverContract) {
            throw new \InvalidArgumentException('Configured form-builder.tenancy.resolver must implement '.TenantResolverContract::class.'.');
        }

        return $resolver;
    }

    private function resolveCurrentRequest(): ?Request
    {
        if (! $this->container->bound('request')) {
            return null;
        }

        return $this->container->make('request');
    }

    private function readConfig(string $key, mixed $default): mixed
    {
        if (! $this->container->bound('config')) {
            return $default;
        }

        return $this->container->make('config')->get($key, $default);
    }

    private static function resolveAppKey(): string
    {
        $container = IlluminateContainer::getInstance();
        $appKey = $container->bound('config')
            ? $container->make('config')->get('app.key')
            : null;
        $signingKey = is_string($appKey) ? $appKey : '';

        if ($signingKey === '') {
            throw new \RuntimeException('Application key is required to derive tenant browser storage scope.');
        }

        return $signingKey;
    }
}
