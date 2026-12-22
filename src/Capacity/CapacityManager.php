<?php

declare(strict_types=1);

namespace Eidos\Forms\Capacity;

use Eidos\Forms\Contracts\CapacityStoreContract;
use Eidos\Forms\Persistence\FormTransactionManager;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Manager;

final class CapacityManager extends Manager
{
    private ?FakeCapacityStore $fakeInstance = null;

    private bool $faking = false;

    public function getDefaultDriver(): string
    {
        $driver = $this->config->get('form-builder.capacity.driver', 'database');

        return is_string($driver) && $driver !== '' ? $driver : 'database';
    }

    /**
     * @param  string|null  $driver
     */
    public function driver($driver = null): CapacityStoreContract
    {
        if ($this->faking && $this->fakeInstance !== null) {
            return $this->fakeInstance;
        }

        /** @var CapacityStoreContract $resolved */
        $resolved = parent::driver($driver);

        return $resolved;
    }

    public function fake(?FakeCapacityStore $store = null): FakeCapacityStore
    {
        $fake = $store ?? new FakeCapacityStore;
        $this->fakeInstance = $fake;
        $this->faking = true;
        $this->drivers['fake'] = $fake;

        return $fake;
    }

    public function clearFake(): void
    {
        $this->faking = false;
        $this->fakeInstance?->reset();
        $this->fakeInstance = null;
        $this->forgetDrivers();
    }

    public function createDatabaseDriver(): CapacityStoreContract
    {
        $transactions = $this->container->bound(FormTransactionManager::class)
            ? $this->container->make(FormTransactionManager::class)
            : null;
        $db = $this->container->bound('db')
            ? $this->container->make('db')
            : null;

        return new DatabaseCapacityStore(
            config: $this->config,
            transactions: $transactions instanceof FormTransactionManager ? $transactions : null,
            db: $db instanceof ConnectionResolverInterface ? $db : null,
        );
    }

    public function createFakeDriver(): CapacityStoreContract
    {
        return $this->fakeInstance ?? new FakeCapacityStore;
    }
}
