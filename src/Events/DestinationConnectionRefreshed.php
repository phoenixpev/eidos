<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Eidos\Forms\Destinations\Models\FormDestinationConnection;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class DestinationConnectionRefreshed implements ShouldDispatchAfterCommit
{
    public function __construct(
        public FormDestinationConnection $connection,
    ) {}

    /**
     * @return array<string, string|null>
     */
    public function toArray(): array
    {
        return [
            'connection_id' => $this->connection->id,
            'connection_key' => $this->connection->key,
            'driver' => $this->connection->driver,
            'auth_type' => $this->connection->auth_type,
            'tenant_id' => $this->connection->tenant_id,
            'status' => $this->connection->status,
            'token_expires_at' => $this->connection->token_expires_at?->toIso8601String(),
        ];
    }
}
