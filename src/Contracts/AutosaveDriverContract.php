<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Eidos\Forms\Drivers\Autosave\AutosaveKey;
use Eidos\Forms\Drivers\Autosave\AutosavePayload;
use Eidos\Forms\Drivers\Autosave\AutosaveRecord;

interface AutosaveDriverContract
{
    public function save(AutosaveKey $key, AutosavePayload $payload): ?AutosaveRecord;

    public function find(AutosaveKey $key): ?AutosaveRecord;

    public function delete(AutosaveKey $key): void;

    /**
     * Delete all autosaves owned by `$ownerKey` within the normalized `$tenantId` scope.
     *
     * Guarantees vary by driver:
     * - `database`: authoritative E06 DSR erasure.
     * - `cache`: best-effort erasure with a per-owner erasure marker invalidating missed/evicted keys on read.
     * - `session`: current-session-only deletion (cannot enumerate other active sessions).
     */
    public function deleteForOwner(string $ownerKey, ?string $tenantId = null): int;

    public function pruneExpired(): int;
}
