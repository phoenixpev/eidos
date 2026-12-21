<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Support;

use BadMethodCallException;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Cache\Repository as ConcreteCacheRepository;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Str;

/**
 * Shared best-effort per-owner cache index with short LockProvider serialization,
 * chunked getMultiple() erasure, and a per-owner erasure generation marker checked on read.
 */
final class CacheOwnerIndex
{
    public const ERASURE_GEN_KEY = '_erasureGen';

    private const GET_MULTIPLE_CHUNK_SIZE = 100;

    private const LOCK_SECONDS = 5;

    private const LOCK_WAIT_SECONDS = 2;

    private readonly int $markerTtlSeconds;

    public function __construct(
        private readonly CacheRepository $cache,
        private readonly string $prefix,
        int $markerTtlSeconds,
    ) {
        $this->markerTtlSeconds = max(1, $markerTtlSeconds);
    }

    public function currentGeneration(string $ownerKey, ?string $tenantId): ?string
    {
        $marker = $this->cache->get($this->erasureMarkerKey($ownerKey, $tenantId));

        return is_string($marker) && $marker !== '' ? $marker : null;
    }

    /**
     * @param  array<mixed, mixed>  $entry
     */
    public function isErased(array $entry, ?string $activeGeneration): bool
    {
        if ($activeGeneration === null) {
            return false;
        }

        return ($entry[self::ERASURE_GEN_KEY] ?? null) !== $activeGeneration;
    }

    public function track(
        string $ownerKey,
        ?string $tenantId,
        string $cacheKey,
        int $ttlSeconds,
        CarbonImmutable $now,
    ): void {
        $newExpiry = $now->getTimestamp() + max(1, $ttlSeconds);

        $this->withLock($ownerKey, $tenantId, function () use ($ownerKey, $tenantId, $cacheKey, $newExpiry, $now): void {
            $indexKey = $this->indexKey($ownerKey, $tenantId);
            $index = $this->readIndex($indexKey, $now);

            if (array_key_exists($cacheKey, $index) && $index[$cacheKey] >= $newExpiry) {
                return;
            }

            $index[$cacheKey] = $newExpiry;
            $this->writeIndex($indexKey, $index, $now);
        });
    }

    public function untrack(
        string $ownerKey,
        ?string $tenantId,
        string $cacheKey,
        CarbonImmutable $now,
    ): void {
        $this->withLock($ownerKey, $tenantId, function () use ($ownerKey, $tenantId, $cacheKey, $now): void {
            $indexKey = $this->indexKey($ownerKey, $tenantId);
            $index = $this->readIndex($indexKey, $now);
            if (! array_key_exists($cacheKey, $index)) {
                return;
            }

            unset($index[$cacheKey]);
            $this->writeIndex($indexKey, $index, $now);
        });
    }

    /**
     * Advance the owner's erasure marker (even if the index was evicted) and batch-delete tracked keys.
     *
     * @param  Closure(string, mixed): int  $deleteEntry
     */
    public function deleteForOwner(string $ownerKey, ?string $tenantId, Closure $deleteEntry): int
    {
        $now = CarbonImmutable::now('UTC');

        return $this->withLock($ownerKey, $tenantId, function () use ($ownerKey, $tenantId, $deleteEntry, $now): int {
            $indexKey = $this->indexKey($ownerKey, $tenantId);
            $rawIndex = $this->cache->get($indexKey);
            $maxExpiry = 0;

            /** @var list<string> $cacheKeys */
            $cacheKeys = [];
            if (is_array($rawIndex)) {
                foreach ($rawIndex as $cacheKey => $expiry) {
                    if (is_string($cacheKey) && $cacheKey !== '') {
                        $cacheKeys[] = $cacheKey;
                    }
                    if (is_int($expiry) && $expiry > $maxExpiry) {
                        $maxExpiry = $expiry;
                    }
                }
            }

            $remainingFromIndex = $maxExpiry > 0 ? $maxExpiry - $now->getTimestamp() : 0;
            $markerTtl = max($this->markerTtlSeconds, $remainingFromIndex, 1);
            $this->cache->put(
                $this->erasureMarkerKey($ownerKey, $tenantId),
                Str::uuid()->toString(),
                $markerTtl,
            );

            if ($cacheKeys === []) {
                if ($rawIndex !== null) {
                    $this->cache->forget($indexKey);
                }

                return 0;
            }

            $deleted = 0;
            foreach (array_chunk($cacheKeys, self::GET_MULTIPLE_CHUNK_SIZE) as $chunk) {
                $entries = $this->cache->getMultiple($chunk);
                foreach ($entries as $cacheKey => $raw) {
                    if (! is_string($cacheKey) || $raw === null) {
                        continue;
                    }

                    $deleted += $deleteEntry($cacheKey, $raw);
                }
            }

            $this->cache->forget($indexKey);

            return $deleted;
        });
    }

    private function ownerHash(string $ownerKey, ?string $tenantId): string
    {
        return hash('sha256', json_encode([$tenantId, $ownerKey], JSON_THROW_ON_ERROR));
    }

    private function indexKey(string $ownerKey, ?string $tenantId): string
    {
        return $this->prefix.$this->ownerHash($ownerKey, $tenantId);
    }

    private function erasureMarkerKey(string $ownerKey, ?string $tenantId): string
    {
        return $this->prefix.'erased:'.$this->ownerHash($ownerKey, $tenantId);
    }

    private function lockKey(string $ownerKey, ?string $tenantId): string
    {
        return $this->prefix.'lock:'.$this->ownerHash($ownerKey, $tenantId);
    }

    /**
     * @return array<string, int>
     */
    private function readIndex(string $indexKey, CarbonImmutable $now): array
    {
        $raw = $this->cache->get($indexKey, []);
        if (! is_array($raw) || $raw === []) {
            return [];
        }

        $nowTimestamp = $now->getTimestamp();
        $active = [];

        foreach ($raw as $cacheKey => $expiry) {
            if (! is_string($cacheKey) || $cacheKey === '' || ! is_int($expiry) || $expiry <= $nowTimestamp) {
                continue;
            }

            $active[$cacheKey] = $expiry;
        }

        return $active;
    }

    /**
     * @param  array<string, int>  $index
     */
    private function writeIndex(string $indexKey, array $index, CarbonImmutable $now): void
    {
        if ($index === []) {
            $this->cache->forget($indexKey);

            return;
        }

        $ttlSeconds = max(1, max($index) - $now->getTimestamp());
        $this->cache->put($indexKey, $index, $ttlSeconds);
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function withLock(string $ownerKey, ?string $tenantId, Closure $callback): mixed
    {
        $store = $this->cache instanceof ConcreteCacheRepository ? $this->cache->getStore() : null;
        if (! $store instanceof LockProvider) {
            return $callback();
        }

        $lock = $store->lock($this->lockKey($ownerKey, $tenantId), self::LOCK_SECONDS);

        try {
            $acquired = $lock->block(self::LOCK_WAIT_SECONDS);
        } catch (LockTimeoutException|BadMethodCallException) {
            // Best-effort fallback when locking times out or the store does not support locks.
            return $callback();
        }

        if (! $acquired) {
            return $callback();
        }

        try {
            return $callback();
        } finally {
            $lock->release();
        }
    }
}
