<?php

declare(strict_types=1);

namespace Eidos\Forms\Events;

use Eidos\Forms\Destinations\Models\FormWebhookDelivery;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class DestinationDeliveryReplayed implements ShouldDispatchAfterCommit
{
    public function __construct(
        public FormWebhookDelivery $original,
        public FormWebhookDelivery $replay,
        public ?Authenticatable $actor = null,
    ) {}

    /**
     * @return array<string, int|string|null>
     */
    public function toArray(): array
    {
        $actorId = $this->actor?->getAuthIdentifier();

        return [
            'original_delivery_id' => $this->original->id,
            'replay_delivery_id' => $this->replay->id,
            'replay_seq' => $this->replay->replay_seq,
            'endpoint_id' => $this->replay->endpoint_id,
            'endpoint_key' => $this->replay->endpoint_key,
            'driver' => $this->replay->driver,
            'form_key' => $this->replay->form_key,
            'tenant_id' => $this->replay->tenant_id,
            'actor_id' => is_scalar($actorId) ? (string) $actorId : null,
        ];
    }
}
