<?php

declare(strict_types=1);

namespace Eidos\Forms\Persistence;

use Eidos\Forms\Contracts\IdempotencyStoreContract;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

final class CacheIdempotencyStore implements IdempotencyStoreContract
{
    private readonly CacheRepository $cache;

    private readonly int $ttlSeconds;

    private readonly int $lockSeconds;

    public function __construct(
        ?CacheRepository $cache = null,
        int $ttlSeconds = 86400,
        int $lockSeconds = 30,
    ) {
        $this->cache = $cache ?? Cache::store();
        $this->ttlSeconds = max(1, $ttlSeconds);
        $this->lockSeconds = max(1, $lockSeconds);
    }

    public function claim(IdempotencyKey $key, string $fingerprint): IdempotencyClaim
    {
        $store = $this->cache->getStore();
        if (! $store instanceof LockProvider) {
            throw new RuntimeException('The configured cache store does not support atomic locks required for idempotency.');
        }

        $prefix = $key->cachePrefix();
        $lock = $store->lock("{$prefix}:lock", $this->lockSeconds);

        try {
            $lock->block(5);
        } catch (LockTimeoutException) {
            return IdempotencyClaim::inProgress();
        }

        try {
            $stateKey = "{$prefix}:state";
            $existing = $this->cache->get($stateKey);

            if (is_array($existing)) {
                $storedFingerprint = $existing['fingerprint'] ?? '';
                if (! is_string($storedFingerprint) || ! hash_equals($storedFingerprint, $fingerprint)) {
                    return IdempotencyClaim::mismatch();
                }

                $status = $existing['status'] ?? 'processing';
                if ($status === 'completed' && is_array($existing['response'] ?? null)) {
                    $response = StoredResponse::fromArray($existing['response']);

                    return IdempotencyClaim::completed($response, $response->submissionId);
                }

                $lockedUntil = $existing['locked_until'] ?? 0;
                if (is_int($lockedUntil) && $lockedUntil > time()) {
                    return IdempotencyClaim::inProgress();
                }
            }

            $this->cache->put($stateKey, [
                'status' => 'processing',
                'fingerprint' => $fingerprint,
                'locked_until' => time() + $this->lockSeconds,
            ], $this->ttlSeconds);

            return IdempotencyClaim::claimed();
        } finally {
            try {
                $lock->release();
            } catch (\Throwable) {
                // Do not mask claim result during lock release.
            }
        }
    }

    public function complete(IdempotencyKey $key, StoredResponse $response, ?string $submissionId = null): void
    {
        $prefix = $key->cachePrefix();
        $stateKey = "{$prefix}:state";
        $existing = $this->cache->get($stateKey);
        $fingerprint = is_array($existing) && is_string($existing['fingerprint'] ?? null)
            ? $existing['fingerprint']
            : '';

        $resolvedSubmissionId = $submissionId ?? $response->submissionId;
        $stored = new StoredResponse(
            status: $response->status,
            body: $response->body,
            submissionId: $resolvedSubmissionId,
        );

        $this->cache->put($stateKey, [
            'status' => 'completed',
            'fingerprint' => $fingerprint,
            'response' => $stored->toArray(),
            'locked_until' => null,
        ], $this->ttlSeconds);
    }

    public function release(IdempotencyKey $key): void
    {
        $this->cache->forget($key->cachePrefix().':state');
    }
}
