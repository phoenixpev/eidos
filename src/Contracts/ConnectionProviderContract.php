<?php

declare(strict_types=1);

namespace Eidos\Forms\Contracts;

use Eidos\Forms\Destinations\Connections\ConnectionCredentials;
use Eidos\Forms\Destinations\Models\FormDestinationConnection;

interface ConnectionProviderContract
{
    public function driver(): string;

    /**
     * Resolve active credentials for the connection, refreshing under lock if needed.
     */
    public function credentials(FormDestinationConnection $connection): ConnectionCredentials;

    /**
     * Refresh the connection tokens (must be race-safe under Cache::lock).
     */
    public function refresh(FormDestinationConnection $connection): FormDestinationConnection;

    /**
     * @param  array<string, mixed>  $state
     */
    public function authorizationUrl(array $state): string;

    /**
     * @param  array<string, mixed>  $state
     */
    public function exchangeCode(string $code, array $state): FormDestinationConnection;

    public function revoke(FormDestinationConnection $connection): void;
}
