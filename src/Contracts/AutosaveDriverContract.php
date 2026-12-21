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

    public function deleteForOwner(string $ownerKey, ?string $tenantId = null): int;

    public function pruneExpired(): int;
}
