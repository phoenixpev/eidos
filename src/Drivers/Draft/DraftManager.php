<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Draft;

use Eidos\Forms\Contracts\DraftDriverContract;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Manager;

final class DraftManager extends Manager
{
    public function getDefaultDriver(): string
    {
        $driver = $this->config->get('form-builder.drafts.driver', 'database');

        return is_string($driver) && $driver !== '' ? $driver : 'database';
    }

    public function createDatabaseDriver(): DraftDriverContract
    {
        $resolver = $this->container->make('db');
        if (! $resolver instanceof ConnectionResolverInterface) {
            throw new \RuntimeException('Database manager is not properly bound in the container.');
        }

        $table = $this->config->get('form-builder.drafts.table', 'form_drafts');
        $tableName = is_string($table) && $table !== '' ? $table : 'form_drafts';

        return new DatabaseDraftDriver(
            connection: $resolver->connection(),
            table: $tableName,
            ttlDays: $this->ttlDays(),
            container: $this->container,
        );
    }

    public function createCacheDriver(): DraftDriverContract
    {
        $cache = $this->container->make('cache.store');
        if (! $cache instanceof CacheRepository) {
            throw new \RuntimeException('Cache store is not properly bound in the container.');
        }

        return new CacheDraftDriver(
            cache: $cache,
            ttlDays: $this->ttlDays(),
            container: $this->container,
        );
    }

    public function createSessionDriver(): DraftDriverContract
    {
        $session = $this->container->make('session.store');
        if (! $session instanceof Session) {
            throw new \RuntimeException('Session store is not properly bound in the container.');
        }

        return new SessionDraftDriver(
            session: $session,
            ttlDays: $this->ttlDays(),
            container: $this->container,
        );
    }

    public function createNullDriver(): DraftDriverContract
    {
        return new NullDraftDriver();
    }

    private function ttlDays(): int
    {
        $ttl = $this->config->get('form-builder.drafts.ttl_days', 30);

        return is_int($ttl) && $ttl > 0 ? $ttl : (is_numeric($ttl) && (int) $ttl > 0 ? (int) $ttl : 30);
    }
}
