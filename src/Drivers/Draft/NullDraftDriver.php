<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Draft;

use Carbon\CarbonImmutable;
use Eidos\Forms\Contracts\DraftDriverContract;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

final class NullDraftDriver implements DraftDriverContract
{
    public function save(DraftKey $key, DraftPayload $payload): DraftRecord
    {
        $now = CarbonImmutable::now('UTC');

        return new DraftRecord(
            id: $payload->draftId !== null && $payload->draftId !== ''
                ? $payload->draftId
                : Str::orderedUuid()->toString(),
            formKey: $key->formKey,
            ownerKey: $key->ownerKey,
            subjectId: $key->subjectIdString(),
            tenantId: $key->tenantIdString(),
            label: $payload->label,
            version: $payload->version,
            schemaHash: $payload->schemaHash,
            lastActiveStep: $payload->lastActiveStep,
            payload: $payload->payload,
            expiresAt: $payload->expiresAt !== null
                ? CarbonImmutable::instance($payload->expiresAt)->setTimezone('UTC')
                : null,
            createdAt: $now,
            updatedAt: $now,
        );
    }

    public function find(DraftKey $key, ?string $draftId = null): ?DraftRecord
    {
        return null;
    }

    /**
     * @return Collection<int, DraftRecord>
     */
    public function list(DraftKey $key): Collection
    {
        /** @var Collection<int, DraftRecord> $empty */
        $empty = new Collection;

        return $empty;
    }

    public function delete(DraftKey $key, ?string $draftId = null): void {}

    public function deleteForOwner(string $ownerKey, ?string $tenantId = null): int
    {
        return 0;
    }

    public function pruneExpired(): int
    {
        return 0;
    }
}
