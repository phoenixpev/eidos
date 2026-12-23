<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Autosave;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Eidos\Forms\Contracts\AutosaveDriverContract;
use Eidos\Forms\Drivers\Support\CacheOwnerIndex;
use Eidos\Forms\Events\AutosaveSaved;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Str;

/**
 * Cache-backed autosave driver.
 *
 * Erasure guarantee: `deleteForOwner()` is best-effort with an erasure marker (`database` is authoritative
 * E06 DSR erasure; `session` is current-session-only). Missed or index-evicted keys become unreadable immediately
 * on read until the erasure marker expires.
 */
final class CacheAutosaveDriver implements AutosaveDriverContract
{
    private readonly Container $container;

    private readonly int $ttlHours;

    private readonly CacheOwnerIndex $ownerIndex;

    public function __construct(
        private readonly CacheRepository $cache,
        int $ttlHours = 72,
        ?Container $container = null,
    ) {
        $this->ttlHours = max(1, $ttlHours);
        $this->container = $container ?? IlluminateContainer::getInstance();
        $this->ownerIndex = new CacheOwnerIndex($this->cache, 'fb:autosave:owner:', $this->ttlHours * 3600);
    }

    public function save(AutosaveKey $key, AutosavePayload $payload): AutosaveRecord
    {
        $now = CarbonImmutable::now('UTC');
        $expiresAt = $payload->expiresAt !== null
            ? CarbonImmutable::instance($payload->expiresAt)->setTimezone('UTC')
            : $now->addHours($this->ttlHours);
        $scopeHash = $key->scopeHash();
        $activeGeneration = $this->ownerIndex->currentGeneration($key->ownerKey, $key->tenantIdString());

        $existing = $this->findWithGeneration($key, $activeGeneration);
        $id = $existing !== null && $existing->id !== ''
            ? $existing->id
            : Str::orderedUuid()->toString();

        $record = new AutosaveRecord(
            id: $id,
            scopeHash: $scopeHash,
            formKey: $key->formKey,
            ownerKey: $key->ownerKey,
            subjectId: $key->subjectIdString(),
            tenantId: $key->tenantIdString(),
            version: $payload->version,
            lastActiveStep: $payload->lastActiveStep,
            clientTabId: $payload->clientTabId,
            payload: $payload->payload,
            expiresAt: $expiresAt,
            savedAt: $now,
        );

        $entry = $record->toArray();
        if ($activeGeneration !== null) {
            $entry[CacheOwnerIndex::ERASURE_GEN_KEY] = $activeGeneration;
        }

        $ttlSeconds = max(1, (int) $now->diffInSeconds($expiresAt, false));
        $this->cache->put($key->cacheKey(), $entry, $ttlSeconds);
        $this->ownerIndex->track($key->ownerKey, $key->tenantIdString(), $key->cacheKey(), $ttlSeconds, $now);

        $this->dispatchEvent(new AutosaveSaved(
            formId: $record->formKey,
            ownerKey: $record->ownerKey,
            subjectId: $key->subjectId,
            version: $record->version,
            lastActiveStep: $record->lastActiveStep,
            savedAt: $record->savedAt->format(DateTimeInterface::ATOM),
            driver: 'cache',
            tenantId: $key->tenantId,
        ));

        return $record;
    }

    public function find(AutosaveKey $key): ?AutosaveRecord
    {
        return $this->findWithGeneration($key, generationResolved: false);
    }

    public function delete(AutosaveKey $key): void
    {
        $this->cache->forget($key->cacheKey());
        $this->ownerIndex->untrack($key->ownerKey, $key->tenantIdString(), $key->cacheKey(), CarbonImmutable::now('UTC'));
    }

    /**
     * Best-effort owner erasure with a per-owner erasure marker invalidating missed/evicted keys on read.
     */
    public function deleteForOwner(string $ownerKey, ?string $tenantId = null): int
    {
        $normalizedTenant = TenantContext::normalize($tenantId);

        return $this->ownerIndex->deleteForOwner(
            $ownerKey,
            $normalizedTenant,
            function (string $cacheKey, mixed $raw) use ($ownerKey, $normalizedTenant): int {
                if (! is_array($raw)) {
                    return 0;
                }

                /** @var array<string, mixed> $raw */
                $record = AutosaveRecord::fromArray($raw);
                if ($record->ownerKey !== $ownerKey || $record->tenantId !== $normalizedTenant) {
                    return 0;
                }

                $this->cache->forget($cacheKey);

                return 1;
            },
        );
    }

    public function pruneExpired(): int
    {
        // Cache drivers rely on native TTL expiration and lazy check-on-read pruning.
        return 0;
    }

    private function findWithGeneration(
        AutosaveKey $key,
        ?string $activeGeneration = null,
        bool $generationResolved = true,
    ): ?AutosaveRecord {
        $raw = $this->cache->get($key->cacheKey());
        if (! is_array($raw)) {
            return null;
        }

        $generation = $generationResolved
            ? $activeGeneration
            : $this->ownerIndex->currentGeneration($key->ownerKey, $key->tenantIdString());

        if ($this->ownerIndex->isErased($raw, $generation)) {
            $this->cache->forget($key->cacheKey());
            $this->ownerIndex->untrack($key->ownerKey, $key->tenantIdString(), $key->cacheKey(), CarbonImmutable::now('UTC'));

            return null;
        }

        /** @var array<string, mixed> $raw */
        $record = AutosaveRecord::fromArray($raw);
        if (! hash_equals($key->scopeHash(), $record->scopeHash) || $record->isExpired()) {
            $this->cache->forget($key->cacheKey());
            $this->ownerIndex->untrack($key->ownerKey, $key->tenantIdString(), $key->cacheKey(), CarbonImmutable::now('UTC'));

            return null;
        }

        return $record;
    }

    private function dispatchEvent(object $event): void
    {
        if (! $this->container->bound('events')) {
            return;
        }

        $dispatcher = $this->container->make('events');
        $dispatcher->dispatch($event);
    }
}
