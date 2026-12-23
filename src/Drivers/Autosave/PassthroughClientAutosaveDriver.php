<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Autosave;

use Eidos\Forms\Contracts\AutosaveDriverContract;

/**
 * Server-side placeholder for browser-backed autosave drivers (`local_storage`, `session_storage`).
 */
final class PassthroughClientAutosaveDriver implements AutosaveDriverContract
{
    public function __construct(
        private readonly string $storageDriver = 'local_storage',
    ) {}

    public function getStorageDriver(): string
    {
        return $this->storageDriver;
    }

    public function save(AutosaveKey $key, AutosavePayload $payload): ?AutosaveRecord
    {
        return null;
    }

    public function find(AutosaveKey $key): ?AutosaveRecord
    {
        return null;
    }

    public function delete(AutosaveKey $key): void {}

    public function deleteForOwner(string $ownerKey, ?string $tenantId = null): int
    {
        return 0;
    }

    public function pruneExpired(): int
    {
        return 0;
    }
}
