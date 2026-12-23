<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Draft;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Eidos\Forms\Contracts\DraftDriverContract;
use Eidos\Forms\Drivers\Support\CacheOwnerIndex;
use Eidos\Forms\Events\DraftDeleted;
use Eidos\Forms\Events\DraftSaved;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Cache-backed draft driver.
 *
 * Erasure guarantee: `deleteForOwner()` is best-effort with an erasure marker (`database` is authoritative
 * E06 DSR erasure; `session` is current-session-only). Missed or index-evicted keys become unreadable immediately
 * on read until the erasure marker expires.
 */
final class CacheDraftDriver implements DraftDriverContract
{
    private readonly Container $container;

    private readonly int $ttlDays;

    private readonly CacheOwnerIndex $ownerIndex;

    public function __construct(
        private readonly CacheRepository $cache,
        int $ttlDays = 30,
        ?Container $container = null,
    ) {
        $this->ttlDays = max(1, $ttlDays);
        $this->container = $container ?? IlluminateContainer::getInstance();
        $this->ownerIndex = new CacheOwnerIndex($this->cache, 'fb:drafts:owner:', $this->ttlDays * 86400);
    }

    public function save(DraftKey $key, DraftPayload $payload): DraftRecord
    {
        $now = CarbonImmutable::now('UTC');
        $expiresAt = $payload->expiresAt !== null
            ? CarbonImmutable::instance($payload->expiresAt)->setTimezone('UTC')
            : $now->addDays($this->ttlDays);
        $activeGeneration = $this->ownerIndex->currentGeneration($key->ownerKey, $key->tenantIdString());

        $records = $this->readActiveBucket($key, $now, $activeGeneration, generationResolved: true);

        $draftId = $payload->draftId !== null && $payload->draftId !== ''
            ? $payload->draftId
            : Str::orderedUuid()->toString();

        $createdAt = isset($records[$draftId]) ? $records[$draftId]->createdAt : $now;

        $record = new DraftRecord(
            id: $draftId,
            formKey: $key->formKey,
            ownerKey: $key->ownerKey,
            subjectId: $key->subjectIdString(),
            tenantId: $key->tenantIdString(),
            label: $payload->label,
            version: $payload->version,
            schemaHash: $payload->schemaHash,
            lastActiveStep: $payload->lastActiveStep,
            payload: $payload->payload,
            expiresAt: $expiresAt,
            createdAt: $createdAt,
            updatedAt: $now,
        );

        $records[$draftId] = $record;
        $ttlSeconds = $this->writeBucket($key, $records, $now, $activeGeneration);
        $this->ownerIndex->track($key->ownerKey, $key->tenantIdString(), $key->cacheKey(), $ttlSeconds, $now);

        $this->dispatchEvent(new DraftSaved(
            formId: $record->formKey,
            draftId: $record->id,
            ownerKey: $record->ownerKey,
            subjectId: $key->subjectId,
            version: $record->version,
            label: $record->label,
            lastActiveStep: $record->lastActiveStep,
            updatedAt: $record->updatedAt->format(DateTimeInterface::ATOM),
            tenantId: $key->tenantId,
        ));

        return $record;
    }

    public function find(DraftKey $key, ?string $draftId = null): ?DraftRecord
    {
        $records = $this->readActiveBucket($key, CarbonImmutable::now('UTC'));
        if ($records === []) {
            return null;
        }

        if ($draftId !== null && $draftId !== '') {
            return $records[$draftId] ?? null;
        }

        $sorted = $this->sortRecords($records);

        return $sorted[0] ?? null;
    }

    /**
     * @return Collection<int, DraftRecord>
     */
    public function list(DraftKey $key): Collection
    {
        $records = $this->readActiveBucket($key, CarbonImmutable::now('UTC'));

        /** @var Collection<int, DraftRecord> $collection */
        $collection = new Collection($this->sortRecords($records));

        return $collection;
    }

    public function delete(DraftKey $key, ?string $draftId = null): void
    {
        $now = CarbonImmutable::now('UTC');
        $activeGeneration = $this->ownerIndex->currentGeneration($key->ownerKey, $key->tenantIdString());
        $records = $this->readActiveBucket($key, $now, $activeGeneration, generationResolved: true);

        if ($draftId !== null && $draftId !== '') {
            if (! array_key_exists($draftId, $records)) {
                return;
            }

            unset($records[$draftId]);
            $deletedIds = [$draftId];
        } else {
            $deletedIds = array_keys($records);
            $records = [];
        }

        if ($deletedIds === []) {
            return;
        }

        if ($records === []) {
            $this->cache->forget($key->cacheKey());
            $this->ownerIndex->untrack($key->ownerKey, $key->tenantIdString(), $key->cacheKey(), $now);
        } else {
            $ttlSeconds = $this->writeBucket($key, $records, $now, $activeGeneration);
            $this->ownerIndex->track($key->ownerKey, $key->tenantIdString(), $key->cacheKey(), $ttlSeconds, $now);
        }

        foreach ($deletedIds as $id) {
            $this->dispatchEvent(new DraftDeleted(
                formId: $key->formKey,
                draftId: $id,
                ownerKey: $key->ownerKey,
                subjectId: $key->subjectId,
                tenantId: $key->tenantId,
            ));
        }
    }

    /**
     * Best-effort owner erasure with a per-owner erasure marker invalidating missed/evicted keys on read.
     */
    public function deleteForOwner(string $ownerKey, ?string $tenantId = null): int
    {
        $normalizedTenant = TenantContext::normalize($tenantId);
        $now = CarbonImmutable::now('UTC');

        return $this->ownerIndex->deleteForOwner(
            $ownerKey,
            $normalizedTenant,
            function (string $cacheKey, mixed $raw) use ($ownerKey, $normalizedTenant, $now): int {
                if (! is_array($raw)) {
                    return 0;
                }

                $remaining = [];
                $bucketDeleted = 0;

                foreach ($raw as $id => $entry) {
                    if (! is_array($entry)) {
                        $remaining[(string) $id] = $entry;

                        continue;
                    }

                    /** @var array<string, mixed> $entry */
                    $record = DraftRecord::fromArray($entry);
                    if ($record->ownerKey === $ownerKey && $record->tenantId === $normalizedTenant) {
                        $bucketDeleted++;

                        continue;
                    }

                    $remaining[(string) $id] = $entry;
                }

                if ($bucketDeleted > 0) {
                    if ($remaining === []) {
                        $this->cache->forget($cacheKey);
                    } else {
                        $this->cache->put($cacheKey, $remaining, $this->remainingTtlSeconds($remaining, $now));
                    }
                }

                return $bucketDeleted;
            },
        );
    }

    public function pruneExpired(): int
    {
        // Cache drivers rely on native TTL expiration and lazy per-scope pruning.
        return 0;
    }

    /**
     * @return array<string, DraftRecord>
     */
    private function readActiveBucket(
        DraftKey $key,
        CarbonImmutable $now,
        ?string $activeGeneration = null,
        bool $generationResolved = false,
    ): array {
        $raw = $this->cache->get($key->cacheKey(), []);
        if (! is_array($raw) || $raw === []) {
            return [];
        }

        $generation = $generationResolved
            ? $activeGeneration
            : $this->ownerIndex->currentGeneration($key->ownerKey, $key->tenantIdString());

        /** @var non-empty-array<int|string, mixed> $raw */
        $active = [];
        $pruned = false;

        foreach ($raw as $id => $entry) {
            if (! is_array($entry)) {
                $pruned = true;

                continue;
            }

            $idKey = (string) $id;

            if ($this->ownerIndex->isErased($entry, $generation)) {
                $pruned = true;

                continue;
            }

            /** @var array<string, mixed> $entry */
            $record = DraftRecord::fromArray($entry);
            if (! $record->matchesScope($key) || $record->isExpired($now)) {
                $pruned = true;

                continue;
            }

            $active[$idKey] = $record;
        }

        if ($pruned) {
            if ($active === []) {
                $this->cache->forget($key->cacheKey());
                $this->ownerIndex->untrack($key->ownerKey, $key->tenantIdString(), $key->cacheKey(), $now);
            } else {
                $ttlSeconds = $this->writeBucket($key, $active, $now, $generation);
                $this->ownerIndex->track($key->ownerKey, $key->tenantIdString(), $key->cacheKey(), $ttlSeconds, $now);
            }
        }

        return $active;
    }

    /**
     * @param  array<string, DraftRecord>  $records
     */
    private function writeBucket(DraftKey $key, array $records, CarbonImmutable $now, ?string $activeGeneration = null): int
    {
        $serialized = [];
        $latestExpiry = $now->addDays($this->ttlDays);
        $hasExpiry = false;

        foreach ($records as $id => $record) {
            $entry = $record->toArray();
            if ($activeGeneration !== null) {
                $entry[CacheOwnerIndex::ERASURE_GEN_KEY] = $activeGeneration;
            }
            $serialized[$id] = $entry;
            if ($record->expiresAt !== null) {
                $expiry = $record->expiresAt->setTimezone('UTC');
                if (! $hasExpiry || $expiry->greaterThan($latestExpiry)) {
                    $latestExpiry = $expiry;
                }
                $hasExpiry = true;
            }
        }

        $ttlSeconds = max(1, (int) $now->diffInSeconds($latestExpiry, false));
        $this->cache->put($key->cacheKey(), $serialized, $ttlSeconds);

        return $ttlSeconds;
    }

    /**
     * @param  array<string, mixed>  $entries
     */
    private function remainingTtlSeconds(array $entries, CarbonImmutable $now): int
    {
        $latestExpiry = $now->addDays($this->ttlDays);
        $hasExpiry = false;

        foreach ($entries as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            /** @var array<string, mixed> $entry */
            $expiresAt = DraftRecord::fromArray($entry)->expiresAt;
            if ($expiresAt !== null) {
                $expiry = $expiresAt->setTimezone('UTC');
                if (! $hasExpiry || $expiry->greaterThan($latestExpiry)) {
                    $latestExpiry = $expiry;
                }
                $hasExpiry = true;
            }
        }

        return max(1, (int) $now->diffInSeconds($latestExpiry, false));
    }

    /**
     * @param  array<string, DraftRecord>  $records
     * @return list<DraftRecord>
     */
    private function sortRecords(array $records): array
    {
        $list = array_values($records);
        usort($list, static function (DraftRecord $a, DraftRecord $b): int {
            $updatedCmp = $b->updatedAt <=> $a->updatedAt;
            if ($updatedCmp !== 0) {
                return $updatedCmp;
            }

            return $b->createdAt <=> $a->createdAt;
        });

        return $list;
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
