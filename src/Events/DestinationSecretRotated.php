<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Carbon\CarbonImmutable;
use Eidos\Forms\Destinations\Models\FormDestinationEndpoint;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class DestinationSecretRotated implements ShouldDispatchAfterCommit
{
    public function __construct(
        public FormDestinationEndpoint $endpoint,
        public CarbonImmutable $previousExpiresAt,
    ) {}

    /**
     * @return array<string, string|null>
     */
    public function toArray(): array
    {
        return [
            'endpoint_id' => $this->endpoint->id,
            'endpoint_key' => $this->endpoint->key,
            'driver' => $this->endpoint->driver,
            'url_host' => $this->endpoint->url_host,
            'tenant_id' => $this->endpoint->tenant_id,
            'previous_expires_at' => $this->previousExpiresAt->toIso8601String(),
        ];
    }
}
