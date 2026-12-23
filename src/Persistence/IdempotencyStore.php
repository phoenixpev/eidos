<?php

declare(strict_types=1);

namespace Eidos\Forms\Persistence;

use Closure;
use Eidos\Forms\Exceptions\FormBuilderException;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use stdClass;

final class IdempotencyStore
{
    private const DEFAULT_LOCK_SECONDS = 30;

    private const DEFAULT_WAIT_SECONDS = 5;

    private readonly CacheRepository $cache;

    private readonly int $defaultTtlSeconds;

    private readonly int $lockSeconds;

    private readonly int $waitSeconds;

    public function __construct(
        ?CacheRepository $cache = null,
        int $defaultTtlSeconds = 86400,
        ?int $lockSeconds = null,
        ?int $waitSeconds = null,
    ) {
        $this->cache = $cache ?? Cache::store();
        $this->defaultTtlSeconds = max(1, $defaultTtlSeconds);
        $this->lockSeconds = max(
            1,
            $lockSeconds ?? $this->readConfigInt('form-builder.security.idempotency_lock_seconds', self::DEFAULT_LOCK_SECONDS),
        );
        $this->waitSeconds = max(
            0,
            $waitSeconds ?? $this->readConfigInt('form-builder.security.idempotency_wait_seconds', self::DEFAULT_WAIT_SECONDS),
        );
    }

    public static function cachePrefix(string $key, int|string|null $tenantId = null): string
    {
        $normalizedTenantId = TenantContext::normalize($tenantId);

        return $normalizedTenantId !== null
            ? 'fb:idem:'.substr(hash('sha256', $normalizedTenantId), 0, 24).":{$key}"
            : "fb:idem:{$key}";
    }

    public function forget(string $key, int|string|null $tenantId = null): void
    {
        if (trim($key) === '') {
            return;
        }

        $this->cache->forget(self::cachePrefix($key, $tenantId).':result');
    }

    public function remember(string $key, Closure $callback, ?int $ttlSeconds = null, int|string|null $tenantId = null): mixed
    {
        if (trim($key) === '') {
            throw new InvalidArgumentException('Idempotency key cannot be empty.');
        }

        $ttl = max(1, $ttlSeconds ?? $this->defaultTtlSeconds);
        $scopedPrefix = self::cachePrefix($key, $tenantId);
        $lockKey = "{$scopedPrefix}:lock";
        $resultKey = "{$scopedPrefix}:result";

        $store = $this->cache->getStore();
        if (! $store instanceof LockProvider) {
            throw new \RuntimeException('The configured cache store does not support atomic locks required for idempotency.');
        }

        $lock = $store->lock($lockKey, $this->lockSeconds);

        try {
            $lock->block($this->waitSeconds);
        } catch (LockTimeoutException $exception) {
            throw new FormBuilderException(
                message: 'A submission with this idempotency key is already being processed. Please wait and try again.',
                errorCode: 'idempotency_lock_timeout',
                statusCode: 409,
                context: ['idempotency_key_hash' => hash('sha256', $key)],
                previous: $exception,
            );
        }

        try {
            $missSentinel = new stdClass;
            $cached = $this->cache->get($resultKey, $missSentinel);

            if ($cached !== $missSentinel) {
                return $cached;
            }

            $result = $callback();

            $stored = $this->cache->put($resultKey, $result, $ttl);
            if (! $stored) {
                $this->logWarning('Failed to persist idempotency replay payload in cache.', [
                    'idempotency_key_hash' => hash('sha256', $key),
                    'ttl_seconds' => $ttl,
                ]);
            }

            return $result;
        } finally {
            try {
                $lock->release();
            } catch (\Throwable) {
                // Never mask a callback or cache exception during lock release.
            }
        }
    }

    private function readConfigInt(string $key, int $default): int
    {
        $container = IlluminateContainer::getInstance();
        if (! $container->bound('config')) {
            return $default;
        }

        $raw = $container->make('config')->get($key, $default);

        return is_int($raw) ? $raw : (is_numeric($raw) ? (int) $raw : $default);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function logWarning(string $message, array $context): void
    {
        try {
            if (IlluminateContainer::getInstance()->bound('log')) {
                Log::warning($message, $context);
            }
        } catch (\Throwable) {
            // Logging failure must never break idempotent response delivery.
        }
    }
}
