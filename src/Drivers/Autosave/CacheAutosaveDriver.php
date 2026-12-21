<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Autosave;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Eidos\Forms\Contracts\AutosaveDriverContract;
use Eidos\Forms\Events\AutosaveSaved;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Str;

final class CacheAutosaveDriver implements AutosaveDriverContract
{
    private readonly Container $container;

    private readonly int $ttlHours;

    public function __construct(
        private readonly CacheRepository $cache,
        int $ttlHours = 72,
        ?Container $container = null,
    ) {
        $this->ttlHours = max(1, $ttlHours);
        $this->container = $container ?? IlluminateContainer::getInstance();
    }

    public function save(AutosaveKey $key, AutosavePayload $payload): AutosaveRecord
    {
        $now = CarbonImmutable::now('UTC');
        $expiresAt = $payload->expiresAt !== null
            ? CarbonImmutable::instance($payload->expiresAt)->setTimezone('UTC')
            : $now->addHours($this->ttlHours);
        $scopeHash = $key->scopeHash();

        $existing = $this->find($key);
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

        $ttlSeconds = max(1, (int) $now->diffInSeconds($expiresAt, false));
        $this->cache->put($key->cacheKey(), $record->toArray(), $ttlSeconds);
        $this->trackOwnerKey($key->ownerKey, $key->tenantIdString(), $key->cacheKey(), $ttlSeconds, $now);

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
        $raw = $this->cache->get($key->cacheKey());
        if (! is_array($raw)) {
            return null;
        }

        /** @var array<string, mixed> $raw */
        $record = AutosaveRecord::fromArray($raw);
        if (! hash_equals($key->scopeHash(), $record->scopeHash) || $record->isExpired()) {
            $this->cache->forget($key->cacheKey());
            $this->untrackOwnerKey($key->ownerKey, $key->tenantIdString(), $key->cacheKey(), CarbonImmutable::now('UTC'));

            return null;
        }

        return $record;
    }

    public function delete(AutosaveKey $key): void
    {
        $this->cache->forget($key->cacheKey());
        $this->untrackOwnerKey($key->ownerKey, $key->tenantIdString(), $key->cacheKey(), CarbonImmutable::now('UTC'));
    }

    public function deleteForOwner(string $ownerKey, ?string $tenantId = null): int
    {
        // shortcut: relies on non-atomic per-owner cache index because CacheRepository has no scan/prefix delete; concurrent saves or LRU index eviction may miss keys.
        $indexKey = $this->ownerIndexKey($ownerKey, $tenantId);
        $rawIndex = $this->cache->get($indexKey);
        if (! is_array($rawIndex) || $rawIndex === []) {
            if ($rawIndex !== null) {
                $this->cache->forget($indexKey);
            }

            return 0;
        }

        $deleted = 0;

        foreach (array_keys($rawIndex) as $cacheKey) {
            if (! is_string($cacheKey) || $cacheKey === '') {
                continue;
            }

            $raw = $this->cache->get($cacheKey);
            if (! is_array($raw)) {
                continue;
            }

            /** @var array<string, mixed> $raw */
            $record = AutosaveRecord::fromArray($raw);
            if ($record->ownerKey !== $ownerKey || $record->tenantId !== $tenantId) {
                continue;
            }

            $this->cache->forget($cacheKey);
            $deleted++;
        }

        $this->cache->forget($indexKey);

        return $deleted;
    }

    public function pruneExpired(): int
    {
        // Cache drivers rely on native TTL expiration and lazy check-on-read pruning.
        return 0;
    }

    private function ownerIndexKey(string $ownerKey, ?string $tenantId): string
    {
        return 'fb:autosave:owner:'.hash('sha256', json_encode([
            $tenantId,
            $ownerKey,
        ], JSON_THROW_ON_ERROR));
    }

    private function trackOwnerKey(string $ownerKey, ?string $tenantId, string $cacheKey, int $ttlSeconds, CarbonImmutable $now): void
    {
        $indexKey = $this->ownerIndexKey($ownerKey, $tenantId);
        $index = $this->readOwnerIndex($indexKey, $now);
        $index[$cacheKey] = $now->getTimestamp() + max(1, $ttlSeconds);
        $this->writeOwnerIndex($indexKey, $index, $now);
    }

    private function untrackOwnerKey(string $ownerKey, ?string $tenantId, string $cacheKey, CarbonImmutable $now): void
    {
        $indexKey = $this->ownerIndexKey($ownerKey, $tenantId);
        $index = $this->readOwnerIndex($indexKey, $now);
        if (! array_key_exists($cacheKey, $index)) {
            return;
        }

        unset($index[$cacheKey]);
        $this->writeOwnerIndex($indexKey, $index, $now);
    }

    /**
     * @return array<string, int>
     */
    private function readOwnerIndex(string $indexKey, CarbonImmutable $now): array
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
    private function writeOwnerIndex(string $indexKey, array $index, CarbonImmutable $now): void
    {
        if ($index === []) {
            $this->cache->forget($indexKey);

            return;
        }

        $ttlSeconds = max(1, max($index) - $now->getTimestamp());
        $this->cache->put($indexKey, $index, $ttlSeconds);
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
