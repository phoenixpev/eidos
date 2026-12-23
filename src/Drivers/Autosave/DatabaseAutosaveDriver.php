<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Autosave;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Eidos\Forms\Contracts\AutosaveDriverContract;
use Eidos\Forms\Events\AutosaveSaved;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;

final class DatabaseAutosaveDriver implements AutosaveDriverContract
{
    private readonly Container $container;

    private readonly int $ttlHours;

    public function __construct(
        private readonly ConnectionInterface $connection,
        private readonly string $table = 'form_autosaves',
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
        $generatedId = Str::orderedUuid()->toString();
        $encodedPayload = json_encode($payload->payload, JSON_THROW_ON_ERROR);

        $this->connection->table($this->table)->upsert(
            [[
                'id' => $generatedId,
                'scope_hash' => $scopeHash,
                'tenant_id' => $key->tenantIdString(),
                'form_key' => $key->formKey,
                'owner_key' => $key->ownerKey,
                'subject_id' => $key->subjectIdString(),
                'version' => $payload->version,
                'last_active_step' => $payload->lastActiveStep,
                'client_tab_id' => $payload->clientTabId,
                'payload' => $encodedPayload,
                'expires_at' => $expiresAt->toDateTimeString(),
                'created_at' => $now->toDateTimeString(),
                'updated_at' => $now->toDateTimeString(),
            ]],
            ['scope_hash'],
            ['version', 'last_active_step', 'client_tab_id', 'payload', 'expires_at', 'updated_at'],
        );

        $persistedId = $this->connection->table($this->table)
            ->where('scope_hash', $scopeHash)
            ->value('id');

        $record = new AutosaveRecord(
            id: is_string($persistedId) && $persistedId !== '' ? $persistedId : $generatedId,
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

        $this->dispatchEvent(new AutosaveSaved(
            formId: $record->formKey,
            ownerKey: $record->ownerKey,
            subjectId: $key->subjectId,
            version: $record->version,
            lastActiveStep: $record->lastActiveStep,
            savedAt: $record->savedAt->format(DateTimeInterface::ATOM),
            driver: 'database',
            tenantId: $key->tenantId,
        ));

        return $record;
    }

    public function find(AutosaveKey $key): ?AutosaveRecord
    {
        $now = CarbonImmutable::now('UTC')->toDateTimeString();

        $row = $this->connection->table($this->table)
            ->where('scope_hash', $key->scopeHash())
            ->where(static function (Builder $nested) use ($now): void {
                $nested->whereNull('expires_at')
                    ->orWhere('expires_at', '>', $now);
            })
            ->first();

        if ($row === null) {
            return null;
        }

        return $this->hydrateRow($row);
    }

    public function delete(AutosaveKey $key): void
    {
        $this->connection->table($this->table)
            ->where('scope_hash', $key->scopeHash())
            ->delete();
    }

    /**
     * Authoritative E06 DSR erasure for all autosaves owned by `$ownerKey` within the normalized `$tenantId` scope.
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
        return $this->connection->table($this->table)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', CarbonImmutable::now('UTC')->toDateTimeString())
            ->delete();
    }

    private function hydrateRow(object $row): AutosaveRecord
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

        $rawVersion = property_exists($row, 'version') ? $row->version : 1;

        return new AutosaveRecord(
            id: $this->stringProperty($row, 'id') ?? '',
            scopeHash: $this->stringProperty($row, 'scope_hash') ?? '',
            formKey: $this->stringProperty($row, 'form_key') ?? '',
            ownerKey: $this->stringProperty($row, 'owner_key') ?? '',
            subjectId: $this->stringProperty($row, 'subject_id'),
            tenantId: $this->stringProperty($row, 'tenant_id'),
            version: is_int($rawVersion) ? $rawVersion : (is_numeric($rawVersion) ? (int) $rawVersion : 1),
            lastActiveStep: $this->stringProperty($row, 'last_active_step'),
            clientTabId: $this->stringProperty($row, 'client_tab_id'),
            payload: $payload,
            expiresAt: $this->parseUtc(property_exists($row, 'expires_at') ? $row->expires_at : null),
            savedAt: $this->parseUtc(property_exists($row, 'updated_at') ? $row->updated_at : null) ?? CarbonImmutable::now('UTC'),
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
