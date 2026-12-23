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
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

final class DatabaseDraftDriver implements DraftDriverContract
{
    private readonly Container $container;

    private readonly int $ttlDays;

    public function __construct(
        private readonly ConnectionInterface $connection,
        private readonly string $table = 'form_drafts',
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
        $encodedPayload = json_encode($payload->payload, JSON_THROW_ON_ERROR);

        $existingRow = null;
        $draftId = null;

        if ($payload->draftId !== null && $payload->draftId !== '') {
            $existingRow = $this->applyScope($this->connection->table($this->table), $key)
                ->where('id', $payload->draftId)
                ->first();

            if ($existingRow !== null) {
                $draftId = $payload->draftId;
            } else {
                $takenElsewhere = $this->connection->table($this->table)
                    ->where('id', $payload->draftId)
                    ->exists();

                $draftId = $takenElsewhere ? Str::orderedUuid()->toString() : $payload->draftId;
            }
        } else {
            $draftId = Str::orderedUuid()->toString();
        }

        if ($existingRow !== null) {
            $this->applyScope($this->connection->table($this->table), $key)
                ->where('id', $draftId)
                ->update([
                    'label' => $payload->label,
                    'version' => $payload->version,
                    'schema_hash' => $payload->schemaHash,
                    'last_active_step' => $payload->lastActiveStep,
                    'payload' => $encodedPayload,
                    'expires_at' => $expiresAt->toDateTimeString(),
                    'updated_at' => $now->toDateTimeString(),
                ]);

            $createdAt = $this->parseUtc(property_exists($existingRow, 'created_at') ? $existingRow->created_at : null) ?? $now;
        } else {
            $insertRow = [
                'id' => $draftId,
                'tenant_id' => $key->tenantIdString(),
                'form_key' => $key->formKey,
                'owner_key' => $key->ownerKey,
                'subject_id' => $key->subjectIdString(),
                'label' => $payload->label,
                'version' => $payload->version,
                'schema_hash' => $payload->schemaHash,
                'last_active_step' => $payload->lastActiveStep,
                'payload' => $encodedPayload,
                'expires_at' => $expiresAt->toDateTimeString(),
                'created_at' => $now->toDateTimeString(),
                'updated_at' => $now->toDateTimeString(),
            ];

            $createdAt = $now;

            try {
                $this->connection->table($this->table)->insert($insertRow);
            } catch (QueryException $exception) {
                if (! $this->isUniqueConstraintViolation($exception)) {
                    throw $exception;
                }

                $collidingRow = $this->applyScope($this->connection->table($this->table), $key)
                    ->where('id', $draftId)
                    ->first();

                if ($collidingRow !== null) {
                    $this->applyScope($this->connection->table($this->table), $key)
                        ->where('id', $draftId)
                        ->update([
                            'label' => $payload->label,
                            'version' => $payload->version,
                            'schema_hash' => $payload->schemaHash,
                            'last_active_step' => $payload->lastActiveStep,
                            'payload' => $encodedPayload,
                            'expires_at' => $expiresAt->toDateTimeString(),
                            'updated_at' => $now->toDateTimeString(),
                        ]);

                    $createdAt = $this->parseUtc(property_exists($collidingRow, 'created_at') ? $collidingRow->created_at : null) ?? $now;
                } else {
                    $draftId = Str::orderedUuid()->toString();
                    $insertRow['id'] = $draftId;
                    $this->connection->table($this->table)->insert($insertRow);
                }
            }
        }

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
        $query = $this->applyNotExpired(
            $this->applyScope($this->connection->table($this->table), $key),
        );

        if ($draftId !== null && $draftId !== '') {
            $query->where('id', $draftId);
        } else {
            $query->orderByDesc('updated_at')->orderByDesc('created_at');
        }

        $row = $query->first();
        if ($row === null) {
            return null;
        }

        return $this->hydrateRow($row);
    }

    /**
     * @return Collection<int, DraftRecord>
     */
    public function list(DraftKey $key): Collection
    {
        $rows = $this->applyNotExpired(
            $this->applyScope($this->connection->table($this->table), $key),
        )
            ->select([
                'id',
                'tenant_id',
                'form_key',
                'owner_key',
                'subject_id',
                'label',
                'version',
                'schema_hash',
                'last_active_step',
                'expires_at',
                'created_at',
                'updated_at',
            ])
            ->orderByDesc('updated_at')
            ->orderByDesc('created_at')
            ->get();

        /** @var Collection<int, DraftRecord> $records */
        $records = $rows
            ->map(fn (object $row): DraftRecord => $this->hydrateRow($row))
            ->values();

        return $records;
    }

    public function delete(DraftKey $key, ?string $draftId = null): void
    {
        $query = $this->applyScope($this->connection->table($this->table), $key);

        if ($draftId !== null && $draftId !== '') {
            $query->where('id', $draftId);
        }

        /** @var list<string> $deletedIds */
        $deletedIds = $query->pluck('id')
            ->filter(static fn (mixed $id): bool => is_string($id) && $id !== '')
            ->values()
            ->all();

        if ($deletedIds === []) {
            return;
        }

        $this->applyScope($this->connection->table($this->table), $key)
            ->whereIn('id', $deletedIds)
            ->delete();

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
     * Authoritative E06 DSR erasure for all drafts owned by `$ownerKey` within the normalized `$tenantId` scope.
     */
    public function deleteForOwner(string $ownerKey, ?string $tenantId = null): int
    {
        $normalizedTenant = TenantContext::normalize($tenantId);
        $query = $this->connection->table($this->table)
            ->where('owner_key', $ownerKey);

        if ($normalizedTenant === null) {
            $query->whereNull('tenant_id');
        } else {
            $query->where('tenant_id', $normalizedTenant);
        }

        return $query->delete();
    }

    public function pruneExpired(): int
    {
        $now = CarbonImmutable::now('UTC')->toDateTimeString();
        $totalDeleted = 0;

        while (true) {
            /** @var list<string> $ids */
            $ids = $this->connection->table($this->table)
                ->whereNotNull('expires_at')
                ->where('expires_at', '<=', $now)
                ->limit(1000)
                ->pluck('id')
                ->filter(static fn (mixed $id): bool => is_string($id) && $id !== '')
                ->values()
                ->all();

            if ($ids === []) {
                break;
            }

            $deleted = $this->connection->table($this->table)
                ->whereIn('id', $ids)
                ->delete();

            $totalDeleted += $deleted;

            if ($deleted === 0) {
                break;
            }
        }

        return $totalDeleted;
    }

    private function isUniqueConstraintViolation(QueryException $exception): bool
    {
        if ($exception instanceof UniqueConstraintViolationException) {
            return true;
        }

        $sqlState = (string) $exception->getCode();

        return in_array($sqlState, ['23000', '23505'], true);
    }

    private function applyScope(Builder $query, DraftKey $key): Builder
    {
        $tenantId = $key->tenantIdString();
        if ($tenantId === null) {
            $query->whereNull('tenant_id');
        } else {
            $query->where('tenant_id', $tenantId);
        }

        $query->where('form_key', $key->formKey)
            ->where('owner_key', $key->ownerKey);

        $subjectId = $key->subjectIdString();
        if ($subjectId === null) {
            $query->whereNull('subject_id');
        } else {
            $query->where('subject_id', $subjectId);
        }

        return $query;
    }

    private function applyNotExpired(Builder $query): Builder
    {
        $now = CarbonImmutable::now('UTC')->toDateTimeString();

        return $query->where(static function (Builder $nested) use ($now): void {
            $nested->whereNull('expires_at')
                ->orWhere('expires_at', '>', $now);
        });
    }

    private function hydrateRow(object $row): DraftRecord
    {
        $rawPayload = property_exists($row, 'payload') ? $row->payload : '{}';
        $payload = [];

        if (is_string($rawPayload) && $rawPayload !== '') {
            $decoded = json_decode($rawPayload, true);
            if (is_array($decoded)) {
                /** @var array<string, mixed> $decoded */
                $payload = $decoded;
            }
        } elseif (is_array($rawPayload)) {
            /** @var array<string, mixed> $rawPayload */
            $payload = $rawPayload;
        }

        $now = CarbonImmutable::now('UTC');
        $rawVersion = property_exists($row, 'version') ? $row->version : 1;

        return new DraftRecord(
            id: $this->stringProperty($row, 'id') ?? '',
            formKey: $this->stringProperty($row, 'form_key') ?? '',
            ownerKey: $this->stringProperty($row, 'owner_key') ?? '',
            subjectId: $this->stringProperty($row, 'subject_id'),
            tenantId: $this->stringProperty($row, 'tenant_id'),
            label: $this->stringProperty($row, 'label'),
            version: is_int($rawVersion) ? $rawVersion : (is_numeric($rawVersion) ? (int) $rawVersion : 1),
            schemaHash: $this->stringProperty($row, 'schema_hash'),
            lastActiveStep: $this->stringProperty($row, 'last_active_step'),
            payload: $payload,
            expiresAt: $this->parseUtc(property_exists($row, 'expires_at') ? $row->expires_at : null),
            createdAt: $this->parseUtc(property_exists($row, 'created_at') ? $row->created_at : null) ?? $now,
            updatedAt: $this->parseUtc(property_exists($row, 'updated_at') ? $row->updated_at : null) ?? $now,
        );
    }

    private function stringProperty(object $row, string $property): ?string
    {
        if (! property_exists($row, $property)) {
            return null;
        }

        $value = $row->{$property};
        if ($value === null) {
            return null;
        }

        return is_string($value) ? $value : (is_scalar($value) ? (string) $value : null);
    }

    private function parseUtc(mixed $value): ?CarbonImmutable
    {
        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->setTimezone('UTC');
        }

        if (is_string($value) && $value !== '') {
            return CarbonImmutable::parse($value, 'UTC')->setTimezone('UTC');
        }

        return null;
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
