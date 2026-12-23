<?php

declare(strict_types=1);

namespace Eidos\Forms\Destinations\OAuth;

use Carbon\CarbonImmutable;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Throwable;

final class OAuthStateStore
{
    private const string CACHE_PREFIX = 'fb:oauth-state:';

    private const string STATE_PATTERN = '/^[a-f0-9]{64}\z/';

    private readonly CacheRepository $cache;

    public function __construct(
        ?CacheRepository $cache = null,
    ) {
        $this->cache = $cache ?? Cache::store();
    }

    /**
     * Encrypt and store server-side OAuth state (including the raw PKCE code_verifier)
     * and return the opaque random state token sent to the provider.
     */
    public function store(OAuthStatePayload $payload, int $ttlMinutes = 10): string
    {
        $state = bin2hex(random_bytes(32));
        $ttlSeconds = max(60, min(3600, $ttlMinutes * 60));

        $json = json_encode($payload->toArray(), JSON_THROW_ON_ERROR);
        $encrypted = Crypt::encryptString($json);

        $this->cache->put(self::cacheKey($state), $encrypted, $ttlSeconds);

        return $state;
    }

    /**
     * Atomically consume a single-use OAuth state token and bind it to driver, tenant, and actor.
     *
     * Always deletes the state entry on lookup so tampered, expired, or cross-actor attempts
     * cannot be replayed or probed.
     */
    public function consume(
        string $state,
        string $expectedDriver,
        ?string $expectedTenantId,
        string $expectedUserId,
    ): ?OAuthStatePayload {
        if (! self::isValidStateFormat($state)) {
            return null;
        }

        $encrypted = $this->pullAtomically(self::cacheKey($state));
        if (! is_string($encrypted) || $encrypted === '') {
            return null;
        }

        try {
            $json = Crypt::decryptString($encrypted);
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($decoded)) {
                return null;
            }

            $payload = OAuthStatePayload::fromArray($decoded);
        } catch (DecryptException|Throwable) {
            return null;
        }

        if ($payload->expiresAt < CarbonImmutable::now('UTC')->getTimestamp()) {
            return null;
        }

        $expectedTenantScope = self::tenantScope($expectedTenantId);

        if (
            ! hash_equals($payload->driver, $expectedDriver)
            || ! hash_equals($payload->tenantScope, $expectedTenantScope)
            || ! hash_equals($payload->userId, $expectedUserId)
        ) {
            return null;
        }

        return $payload;
    }

    /**
     * Best-effort deletion of a state token (e.g. when provider returned an error query param).
     */
    public function discard(string $state): void
    {
        if (! self::isValidStateFormat($state)) {
            return;
        }

        $this->pullAtomically(self::cacheKey($state));
    }

    public static function tenantScope(?string $tenantId): string
    {
        return TenantContext::normalize($tenantId) ?? '_global';
    }

    public static function isValidStateFormat(string $state): bool
    {
        return preg_match(self::STATE_PATTERN, $state) === 1;
    }

    private static function cacheKey(string $state): string
    {
        return self::CACHE_PREFIX.hash('sha256', $state);
    }

    private function pullAtomically(string $cacheKey): mixed
    {
        $store = $this->cache->getStore();
        if ($store instanceof LockProvider) {
            try {
                return $store->lock($cacheKey.':lock', 10)->block(
                    5,
                    fn (): mixed => $this->cache->pull($cacheKey),
                );
            } catch (Throwable) {
                return null;
            }
        }

        return $this->cache->pull($cacheKey);
    }
}
