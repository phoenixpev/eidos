<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Autosave;

use Eidos\Forms\Contracts\AutosaveDriverContract;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Manager;

final class AutosaveManager extends Manager
{
    public function getDefaultDriver(): string
    {
        $driver = $this->config->get('form-builder.autosave.driver', 'local_storage');

        return is_string($driver) && $driver !== '' ? $driver : 'local_storage';
    }

    public function createLocalStorageDriver(): AutosaveDriverContract
    {
        return new PassthroughClientAutosaveDriver('local_storage');
    }

    public function createSessionStorageDriver(): AutosaveDriverContract
    {
        return new PassthroughClientAutosaveDriver('session_storage');
    }

    public function createDatabaseDriver(): AutosaveDriverContract
    {
        $resolver = $this->container->make('db');
        if (! $resolver instanceof ConnectionResolverInterface) {
            throw new \RuntimeException('Database manager is not properly bound in the container.');
        }

        $table = $this->config->get('form-builder.autosave.table', 'form_autosaves');
        $tableName = is_string($table) && $table !== '' ? $table : 'form_autosaves';

        return new DatabaseAutosaveDriver(
            connection: $resolver->connection(),
            table: $tableName,
            ttlHours: $this->ttlHours(),
            container: $this->container,
        );
    }

    public function createCacheDriver(): AutosaveDriverContract
    {
        $cache = $this->container->make('cache.store');
        if (! $cache instanceof CacheRepository) {
            throw new \RuntimeException('Cache store is not properly bound in the container.');
        }

        return new CacheAutosaveDriver(
            cache: $cache,
            ttlHours: $this->ttlHours(),
            container: $this->container,
        );
    }

    public function createNullDriver(): AutosaveDriverContract
    {
        return new NullAutosaveDriver();
    }

    private function ttlHours(): int
    {
        $ttl = $this->config->get('form-builder.autosave.ttl_hours', 72);

        return is_int($ttl) && $ttl > 0 ? $ttl : (is_numeric($ttl) && (int) $ttl > 0 ? (int) $ttl : 72);
    }
}
