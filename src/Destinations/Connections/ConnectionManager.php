<?php

declare(strict_types=1);

namespace Eidos\Forms\Destinations\Connections;

use Closure;
use Eidos\Forms\Contracts\ConnectionProviderContract;
use Eidos\Forms\Destinations\Models\FormDestinationConnection;
use Eidos\Forms\Events\DestinationConnectionNeedsReauth;
use Eidos\Forms\Events\DestinationConnectionRevoked;
use Eidos\Forms\Support\ScopeHash;
use Eidos\Forms\Support\TenantContext;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Event;
use InvalidArgumentException;

final class ConnectionManager
{
    /** @var array<string, ConnectionProviderContract> */
    private array $instances = [];

    /** @var array<string, Closure(Container): ConnectionProviderContract> */
    private array $customCreators = [];

    public function __construct(
        private readonly Container $container,
    ) {}

    /**
     * @param  Closure(Container): ConnectionProviderContract  $creator
     */
    public function extend(string $driver, Closure $creator): self
    {
        if (trim($driver) === '') {
            throw new InvalidArgumentException('Connection provider driver name cannot be empty.');
        }

        $this->customCreators[$driver] = $creator;
        unset($this->instances[$driver]);

        return $this;
    }

    /**
     * @throws InvalidArgumentException
     */
    public function provider(string $driver): ConnectionProviderContract
    {
        if (isset($this->instances[$driver])) {
            return $this->instances[$driver];
        }

        if (isset($this->customCreators[$driver])) {
            $provider = ($this->customCreators[$driver])($this->container);
            $this->instances[$driver] = $provider;

            return $provider;
        }

        $provider = match ($driver) {
            'google' => $this->container->make(GoogleConnectionProvider::class),
            'hubspot' => $this->container->make(HubSpotConnectionProvider::class),
            'salesforce' => $this->container->make(SalesforceConnectionProvider::class),
            default => throw new InvalidArgumentException("Connection provider [{$driver}] is not registered."),
        };

        $this->instances[$driver] = $provider;

        return $provider;
    }

    public function resolveModel(string $key, ?string $tenantId = null): ?FormDestinationConnection
    {
        $normalizedTenant = TenantContext::normalize($tenantId);
        $scopeHash = ScopeHash::make($normalizedTenant, 'connection', $key, null);

        /** @var FormDestinationConnection|null $existing */
        $existing = FormDestinationConnection::query()
            ->where('scope_hash', $scopeHash)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $configured = $this->readConfiguredConnection($key);
        if ($configured === null) {
            return null;
        }

        $driver = is_string($configured['driver'] ?? null) ? $configured['driver'] : '';
        if ($driver === '') {
            return null;
        }

        $authType = is_string($configured['auth_type'] ?? null) ? $configured['auth_type'] : 'service_account';
        $meta = is_array($configured['meta'] ?? null) ? $configured['meta'] : [];

        if (is_string($configured['client_email'] ?? null) && ! isset($meta['service_account_email'])) {
            $meta['service_account_email'] = $configured['client_email'];
        }

        /** @var FormDestinationConnection $created */
        $created = FormDestinationConnection::query()->firstOrCreate(
            ['scope_hash' => $scopeHash],
            [
                'tenant_id' => $normalizedTenant,
                'key' => $key,
                'driver' => $driver,
                'source' => 'config',
                'label' => is_string($configured['label'] ?? null) ? $configured['label'] : null,
                'auth_type' => $authType,
                'meta' => $meta !== [] ? $meta : null,
                'status' => 'active',
            ],
        );

        return $created;
    }

    public function credentialsFor(string $key, ?string $tenantId = null): ?ConnectionCredentials
    {
        $model = $this->resolveModel($key, $tenantId);
        if ($model === null) {
            return null;
        }

        return $this->provider($model->driver)->credentials($model);
    }

    public function refreshFor(
        FormDestinationConnection $connection,
        bool $force = false,
        ?string $rejectedToken = null,
    ): FormDestinationConnection {
        $provider = $this->provider($connection->driver);
        if ($provider instanceof GoogleConnectionProvider) {
            return $provider->refresh($connection, $force, $rejectedToken);
        }

        return $provider->refresh($connection);
    }

    public function markNeedsReauth(FormDestinationConnection $connection, string $errorCode = 'auth_failed'): void
    {
        $connection->status = 'needs_reauth';
        $connection->last_error_code = mb_substr($errorCode, 0, 64, 'UTF-8');
        $connection->save();

        Event::dispatch(new DestinationConnectionNeedsReauth($connection, $errorCode));
    }

    public function revoke(FormDestinationConnection $connection): FormDestinationConnection
    {
        if ($this->hasProvider($connection->driver)) {
            $this->provider($connection->driver)->revoke($connection);
        }

        $connection->status = 'revoked';
        $connection->access_token = null;
        $connection->refresh_token = null;
        $connection->token_expires_at = null;
        $connection->save();

        $connection->endpoints()->update([
            'enabled' => false,
            'health' => 'disabled',
            'disabled_reason' => 'provider_revoked',
        ]);

        Event::dispatch(new DestinationConnectionRevoked($connection));

        return $connection;
    }

    public function hasProvider(string $driver): bool
    {
        return in_array($driver, ['google', 'hubspot', 'salesforce'], true)
            || isset($this->customCreators[$driver]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readConfiguredConnection(string $key): ?array
    {
        if (! $this->container->bound('config')) {
            return null;
        }

        $configured = $this->container->make('config')->get("form-builder.integrations.connections.{$key}");

        return is_array($configured) ? $configured : null;
    }
}
