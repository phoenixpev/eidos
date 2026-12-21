<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Draft;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Eidos\Forms\Contracts\DraftDriverContract;
use Eidos\Forms\Events\DraftDeleted;
use Eidos\Forms\Events\DraftSaved;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

final class CacheDraftDriver implements DraftDriverContract
{
    private readonly Container $container;

    private readonly int $ttlDays;

    public function __construct(
        private readonly CacheRepository $cache,
        int $ttlDays = 30,
        ?Container $container = null,
    ) {
        $this->ttlDays = max(1, $ttlDays);
        $this->container = $container ?? IlluminateContainer::getInstance();
    }

    public function save(DraftKey $key, DraftPayload $payload): DraftRecord
    {
        $now = CarbonImmutable::now('UTC');
        $expiresAt = $payload->expiresAt !== null
            ? CarbonImmutable::instance($payload->expiresAt)->setTimezone('UTC')
            : $now->addDays($this->ttlDays);

        $records = $this->readActiveBucket($key, $now);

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
        $this->writeBucket($key, $records, $now);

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
        $records = $this->readActiveBucket($key, $now);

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
        } else {
            $this->writeBucket($key, $records, $now);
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

    public function pruneExpired(): int
    {
        // Cache drivers rely on native TTL expiration and lazy per-scope pruning.
        return 0;
    }

    /**
     * @return array<string, DraftRecord>
     */
    private function readActiveBucket(DraftKey $key, CarbonImmutable $now): array
    {
        $raw = $this->cache->get($key->cacheKey(), []);
        if (! is_array($raw) || $raw === []) {
            return [];
        }

        /** @var non-empty-array<int|string, mixed> $raw */
        $active = [];
        $pruned = false;

        foreach ($raw as $id => $entry) {
            if (! is_array($entry)) {
                $pruned = true;

                continue;
            }

            $idKey = (string) $id;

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
            } else {
                $this->writeBucket($key, $active, $now);
            }
        }

        return $active;
    }

    /**
     * @param  array<string, DraftRecord>  $records
     */
    private function writeBucket(DraftKey $key, array $records, CarbonImmutable $now): void
    {
        $serialized = [];
        $latestExpiry = $now->addDays($this->ttlDays);
        $hasExpiry = false;

        foreach ($records as $id => $record) {
            $serialized[$id] = $record->toArray();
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
