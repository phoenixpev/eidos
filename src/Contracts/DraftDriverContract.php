<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Eidos\Forms\Drivers\Draft\DraftKey;
use Eidos\Forms\Drivers\Draft\DraftPayload;
use Eidos\Forms\Drivers\Draft\DraftRecord;
use Illuminate\Support\Collection;

interface DraftDriverContract
{
    public function save(DraftKey $key, DraftPayload $payload): DraftRecord;

    public function find(DraftKey $key, ?string $draftId = null): ?DraftRecord;

    /**
     * @return Collection<int, DraftRecord>
     */
    public function list(DraftKey $key): Collection;

    public function delete(DraftKey $key, ?string $draftId = null): void;

    /**
     * Delete all drafts owned by `$ownerKey` within the normalized `$tenantId` scope.
     *
     * Guarantees vary by driver:
     * - `database`: authoritative E06 DSR erasure.
     * - `cache`: best-effort erasure with a per-owner erasure marker invalidating missed/evicted keys on read.
     * - `session`: current-session-only deletion (cannot enumerate other active sessions).
     */
    public function deleteForOwner(string $ownerKey, ?string $tenantId = null): int;

    public function pruneExpired(): int;
}
