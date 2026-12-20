<?php

declare(strict_types=1);

namespace Eidos\Forms\Persistence;

use Closure;
use Eidos\Forms\Exceptions\FormBuilderException;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use stdClass;

final class IdempotencyStore
{
    private const LOCK_SECONDS = 30;

    private const WAIT_SECONDS = 5;

    private readonly CacheRepository $cache;

    private readonly int $defaultTtlSeconds;

    public function __construct(
        ?CacheRepository $cache = null,
        int $defaultTtlSeconds = 86400,
    ) {
        $this->cache = $cache ?? Cache::store();
        $this->defaultTtlSeconds = max(1, $defaultTtlSeconds);
    }

    public function remember(string $key, Closure $callback, ?int $ttlSeconds = null): mixed
    {
        if (trim($key) === '') {
            throw new InvalidArgumentException('Idempotency key cannot be empty.');
        }

        $ttl = max(1, $ttlSeconds ?? $this->defaultTtlSeconds);
        $lockKey = "fb:idem:{$key}:lock";
        $resultKey = "fb:idem:{$key}:result";

        $store = $this->cache->getStore();
        if (! $store instanceof LockProvider) {
            throw new \RuntimeException('The configured cache store does not support atomic locks required for idempotency.');
        }

        $lock = $store->lock($lockKey, self::LOCK_SECONDS);

        try {
            $lock->block(self::WAIT_SECONDS);
        } catch (LockTimeoutException $exception) {
            throw new FormBuilderException(
                message: 'A submission with this idempotency key is already being processed. Please wait and try again.',
                errorCode: 'idempotency_lock_timeout',
                statusCode: 409,
                context: ['idempotency_key' => $key],
                previous: $exception,
            );
        }

        try {
            $missSentinel = new stdClass();
            $cached = $this->cache->get($resultKey, $missSentinel);

            if ($cached !== $missSentinel) {
                return $cached;
            }

            $result = $callback();

            $this->cache->put($resultKey, $result, $ttl);

            return $result;
        } finally {
            try {
                $lock->release();
            } catch (\Throwable) {
                // Never mask a callback or cache exception during lock release.
            }
        }
    }
}
