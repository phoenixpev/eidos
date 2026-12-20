<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Autosave;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Eidos\Forms\Contracts\AutosaveDriverContract;
use Eidos\Forms\Events\AutosaveSaved;
use Illuminate\Container\Container as IlluminateContainer;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Str;

final class CacheAutosaveDriver implements AutosaveDriverContract
{
    private readonly Container $container;

    private readonly int $ttlHours;

    public function __construct(
        private readonly CacheRepository $cache,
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

        $existing = $this->find($key);
        $id = $existing !== null && $existing->id !== ''
            ? $existing->id
            : Str::orderedUuid()->toString();

        $record = new AutosaveRecord(
            id: $id,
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

        $ttlSeconds = max(1, (int) $now->diffInSeconds($expiresAt, false));
        $this->cache->put($key->cacheKey(), $record->toArray(), $ttlSeconds);

        $this->dispatchEvent(new AutosaveSaved(
            formId: $record->formKey,
            ownerKey: $record->ownerKey,
            subjectId: $key->subjectId,
            version: $record->version,
            lastActiveStep: $record->lastActiveStep,
            savedAt: $record->savedAt->format(DateTimeInterface::ATOM),
            driver: 'cache',
        ));

        return $record;
    }

    public function find(AutosaveKey $key): ?AutosaveRecord
    {
        $raw = $this->cache->get($key->cacheKey());
        if (! is_array($raw)) {
            return null;
        }

        /** @var array<string, mixed> $raw */
        $record = AutosaveRecord::fromArray($raw);
        if (! hash_equals($key->scopeHash(), $record->scopeHash) || $record->isExpired()) {
            $this->cache->forget($key->cacheKey());

            return null;
        }

        return $record;
    }

    public function delete(AutosaveKey $key): void
    {
        $this->cache->forget($key->cacheKey());
    }

    public function pruneExpired(): int
    {
        // Cache drivers rely on native TTL expiration and lazy check-on-read pruning.
        return 0;
    }

    private function dispatchEvent(object $event): void
    {
        if (! $this->container->bound('events')) {
            return;
        }

        $dispatcher = $this->container->make('events');
        if (is_object($dispatcher) && method_exists($dispatcher, 'dispatch')) {
            $dispatcher->dispatch($event);
        }
    }
}
