<?php

declare(strict_types=1);

namespace Eidos\Forms\Drivers\Draft;

use Eidos\Forms\Contracts\DraftDriverContract;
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

        return new CacheDraftDriver(
            cache: $cache,
            ttlDays: $this->ttlDays(),
            container: $this->container,
        );
    }

    public function createSessionDriver(): DraftDriverContract
    {
        $session = $this->container->make('session.store');

        return new SessionDraftDriver(
            session: $session,
            ttlDays: $this->ttlDays(),
            container: $this->container,
        );
    }

    public function createNullDriver(): DraftDriverContract
    {
        return new NullDraftDriver;
    }

    private function ttlDays(): int
    {
        $ttl = $this->config->get('form-builder.drafts.ttl_days', 30);

        return is_int($ttl) && $ttl > 0 ? $ttl : (is_numeric($ttl) && (int) $ttl > 0 ? (int) $ttl : 30);
    }
}
