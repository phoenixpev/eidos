<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Draft;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Eidos\Forms\Contracts\DraftDriverContract;
use Eidos\Forms\Events\DraftDeleted;
use Eidos\Forms\Events\DraftSaved;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Session-backed draft driver.
 *
 * Erasure guarantee: `deleteForOwner()` is current-session-only (`database` is authoritative E06 DSR erasure;
 * `cache` is best-effort with an erasure marker).
 */
final class SessionDraftDriver implements DraftDriverContract
{
    private const SESSION_ROOT = 'form_builder.drafts';

    private readonly Container $container;

    private readonly int $ttlDays;

    public function __construct(
        private readonly Session $session,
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
        $this->writeBucket($key, $records);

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
        $records = $this->readActiveBucket($key, CarbonImmutable::now('UTC'));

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
            $this->session->forget($this->bucketPath($key));
        } else {
            $this->writeBucket($key, $records);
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
     * Current-session-only erasure for drafts owned by `$ownerKey` within the normalized `$tenantId` scope.
     */
    public function deleteForOwner(string $ownerKey, ?string $tenantId = null): int
    {
        $normalizedTenant = TenantContext::normalize($tenantId);
        $root = $this->session->get(self::SESSION_ROOT, []);
        if (! is_array($root) || $root === []) {
            return 0;
        }

        $deleted = 0;

        foreach ($root as $scopeHash => $bucket) {
            if (! is_array($bucket)) {
                continue;
            }

            $bucketChanged = false;

            foreach ($bucket as $draftId => $entry) {
                if (! is_array($entry)) {
                    continue;
                }

                /** @var array<string, mixed> $entry */
                $record = DraftRecord::fromArray($entry);
                if ($record->ownerKey === $ownerKey && $record->tenantId === $normalizedTenant) {
                    unset($bucket[$draftId]);
                    $bucketChanged = true;
                    $deleted++;
                }
            }

            if ($bucketChanged) {
                if ($bucket === []) {
                    unset($root[$scopeHash]);
                } else {
                    $root[$scopeHash] = $bucket;
                }
            }
        }

        if ($deleted > 0) {
            if ($root === []) {
                $this->session->forget(self::SESSION_ROOT);
            } else {
                $this->session->put(self::SESSION_ROOT, $root);
            }
        }

        return $deleted;
    }

    public function pruneExpired(): int
    {
        $root = $this->session->get(self::SESSION_ROOT, []);
        if (! is_array($root) || $root === []) {
            return 0;
        }

        $now = CarbonImmutable::now('UTC');
        $prunedCount = 0;

        foreach ($root as $scopeHash => $bucket) {
            if (! is_array($bucket)) {
                unset($root[$scopeHash]);

                continue;
            }

            foreach ($bucket as $draftId => $entry) {
                if (! is_array($entry)) {
                    unset($bucket[$draftId]);
                    $prunedCount++;

                    continue;
                }

                /** @var array<string, mixed> $entry */
                $record = DraftRecord::fromArray($entry);
                if ($record->isExpired($now)) {
                    unset($bucket[$draftId]);
                    $prunedCount++;
                }
            }

            if ($bucket === []) {
                unset($root[$scopeHash]);
            } else {
                $root[$scopeHash] = $bucket;
            }
        }

        if ($prunedCount > 0) {
            if ($root === []) {
                $this->session->forget(self::SESSION_ROOT);
            } else {
                $this->session->put(self::SESSION_ROOT, $root);
            }
        }

        return $prunedCount;
    }

    /**
     * @return array<string, DraftRecord>
     */
    private function readActiveBucket(DraftKey $key, CarbonImmutable $now): array
    {
        $raw = $this->session->get($this->bucketPath($key), []);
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
                $this->session->forget($this->bucketPath($key));
            } else {
                $this->writeBucket($key, $active);
            }
        }

        return $active;
    }

    /**
     * @param  array<string, DraftRecord>  $records
     */
    private function writeBucket(DraftKey $key, array $records): void
    {
        $serialized = [];
        foreach ($records as $id => $record) {
            $serialized[$id] = $record->toArray();
        }

        $this->session->put($this->bucketPath($key), $serialized);
    }

    private function bucketPath(DraftKey $key): string
    {
        return self::SESSION_ROOT.'.'.$key->scopeHash();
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
