<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Eidos\Forms\Destinations\Models\FormDestinationEndpoint;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class DestinationEndpointCircuitOpened implements ShouldDispatchAfterCommit
{
    public function __construct(
        public FormDestinationEndpoint $endpoint,
        public string $reason,
    ) {}

    /**
     * @return array<string, int|string|null>
     */
    public function toArray(): array
    {
        return [
            'endpoint_id' => $this->endpoint->id,
            'endpoint_key' => $this->endpoint->key,
            'driver' => $this->endpoint->driver,
            'url_host' => $this->endpoint->url_host,
            'tenant_id' => $this->endpoint->tenant_id,
            'health' => $this->endpoint->health->value,
            'consecutive_failures' => $this->endpoint->consecutive_failures,
            'circuit_opened_at' => $this->endpoint->circuit_opened_at?->toIso8601String(),
            'reason' => $this->reason,
        ];
    }
}
